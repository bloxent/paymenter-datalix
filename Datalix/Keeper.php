<?php

namespace Paymenter\Extensions\Servers\Datalix;

use App\Helpers\NotificationHelper;
use App\Models\Service;
use Exception;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Paymenter\Extensions\Servers\Datalix\Models\Machine;

/**
 * Everything that costs money. Two rules: an order carries a name of its own, so Datalix makes one server however often it is sent;
 * a renewal has no such name, so the end date is written down before, and after a silence it is read again instead of paying again.
 */
final class Keeper
{
    private const int DAY = 86400;

    /** The least and the most days Datalix takes, and how long a silence lasts before a renewal may be sent once more. */
    private const int LEAST = 15;

    private const int MOST = 360;

    private const int SILENCE = 600;

    public static function order(Service $service, array $settings, array $properties): Machine
    {
        if ((int) $service->quantity > 1) {
            throw new Exception('One service is one server at Datalix. Turn off "allow quantity" for this product.');
        }
        $machine = Machine::of($service);
        if ($machine?->state === Machine::RUNNING) {
            return $machine;
        }
        if (! $machine || $machine->state === Machine::ENDED) {
            $attempt = ($machine?->attempt ?? 0) + 1;
            [$kind, $path, $what] = self::plan($service, $settings, $properties);
            $machine = Machine::create(['service_id' => $service->id, 'attempt' => $attempt, 'kind' => $kind, 'path' => $path, 'what' => $what, 'state' => Machine::ORDERING, 'external_id' => self::shop().'-'.$service->id.'-'.$attempt]);
        }
        for ($try = 1; ; $try++) {
            try {
                self::place($machine);

                return $machine->refresh();
            } catch (Unsure|Refused $e) {
                // At most two orders in 30 seconds. The keeper goes on with it later in any case.
                if ($try === 2 || ($e instanceof Refused && $e->status !== 429)) {
                    throw $e;
                }
                Sleep::for((int) config('datalix.pause', 16))->seconds();
            }
        }
    }

    /** @return array{string, string, array<string, string|int>} kind, address and content of the order */
    private static function plan(Service $service, array $settings, array $properties): array
    {
        $end = $service->calculateNextDueDate();
        if (! $end) {
            throw new Exception('Datalix rents by time. This product needs a price that repeats, not a single payment.');
        }
        $kind = $settings['kind'] ?? 'kvm';
        $package = $kind === 'game' ? ($settings['game'] ?? null) : ($settings['package'] ?? null);
        if (! Api::id($package) || ! Api::id($settings['package'] ?? null)) {
            throw new Exception('Choose the package of Datalix in the settings of the product.');
        }
        $what = match ($kind) {
            'kvm' => array_filter(['os' => self::chosen($properties, 'os'), 'ipcount' => (int) ($settings['ipcount'] ?? 1), 'trafficcount' => max(1, (int) ($settings['trafficcount'] ?? 1)),
                'hostname' => self::host($service, (string) ($settings['domain'] ?? ''))], fn ($one) => $one !== null),
            'game' => ['package' => $settings['package'], 'version' => self::chosen($properties, 'version')],
            's3' => ['tbcount' => max(1, (int) ($settings['tbcount'] ?? 1))],
            'nextcloud' => ['domain' => strtolower(trim((string) ($properties['domain'] ?? '')))],
            default => throw new Exception('Unknown kind of product.'),
        };
        $days = (int) ceil(($end->copy()->endOfDay()->timestamp - now()->timestamp) / self::DAY);

        return [$kind, "reseller/order/$kind".($kind === 'game' ? 'server' : '')."/$package", $what + ['days' => min(self::MOST, max(30, $days))]];
    }

    private static function chosen(array $properties, string $key): string
    {
        return Api::id($properties[$key] ?? null) ? $properties[$key] : throw new Exception("The order says nothing about: $key.");
    }

    private static function host(Service $service, string $domain): ?string
    {
        $domain = strtolower(trim($domain, " .\t"));

        return preg_match('/^(?=.{3,50}$)[a-z0-9-]+(\.[a-z0-9-]+)+$/', $domain) && ! str_contains($domain, 'datalix') ? "s{$service->id}.$domain" : null;
    }

    /** A name of this shop, so that two shops with one Datalix account never mean the same order. */
    private static function shop(): string
    {
        return Models\Kept::remember('shop', fn () => 'bx'.strtolower(Str::random(10)));
    }

    /** Sends the order. The same one again brings the same server. */
    public static function place(Machine $machine): void
    {
        $lock = Cache::lock("datalix:{$machine->id}", 60);
        if (! $lock->get()) {
            throw new Unsure('This order is being sent at the moment.');
        }
        try {
            $machine->refresh();
            if ($machine->state === Machine::RUNNING) {
                return;
            }
            $machine->update(['tries' => $machine->tries + 1, 'sent_at' => now()]);
            try {
                $answer = $machine->api()->post($machine->path, $machine->what + ['externalid' => $machine->external_id]);
                if (! Api::id($answer['id'] ?? null)) {
                    throw new Unsure('Datalix took the order but named no server.');
                }
                $machine->update(['datalix_id' => $answer['id'], 'state' => Machine::RUNNING, 'tries' => 0, 'note' => null, 'seen_until' => now()->addDays((int) $machine->what['days'])]);
            } catch (Refused $e) {
                $machine->update(['note' => $e->reason, 'state' => $e->passes() ? Machine::ORDERING : Machine::STUCK]);
                throw $e;
            } catch (Unsure $e) {
                $machine->update(['note' => 'silence']);
                throw $e;
            }
        } finally {
            $lock->release();
        }
    }

    /** Makes a server last as long as it is paid for in the shop, and no longer. */
    public static function keep(Machine $machine): void
    {
        $lock = Cache::lock("datalix:{$machine->id}", 90);
        if (! $lock->get()) {
            return;
        }
        try {
            $machine->refresh();
            $service = $machine->service;
            if ($machine->state !== Machine::RUNNING || ! $service) {
                return;
            }
            $api = $machine->api();
            [$seen, $least] = self::look($api, $machine);
            if ($machine->sent_until) {
                // A renewal whose answer never came. The date tells what happened.
                if ($seen <= $machine->sent_until->timestamp) {
                    if ($machine->sent_at->timestamp > now()->timestamp - self::SILENCE) {
                        return;
                    }
                    if ($machine->tries >= 2) {
                        $machine->update(['state' => Machine::STUCK, 'note' => 'silence']);
                        report(new Exception("Datalix server {$machine->datalix_id} could not be renewed. Look at it in the admin area."));

                        return;
                    }
                }
                $machine->update(['sent_until' => null, 'tries' => $seen > $machine->sent_until->timestamp ? 0 : $machine->tries]);
            }
            $machine->update(['seen_until' => date('Y-m-d H:i:s', $seen)]);
            if ($service->status === Service::STATUS_ACTIVE && $service->expires_at) {
                $seen = self::extend($api, $machine, $seen, $service->expires_at->copy()->endOfDay()->timestamp + self::DAY * self::grace($machine), $least);
            }
            if ($machine->wake && $service->status === Service::STATUS_ACTIVE && $seen > now()->timestamp) {
                $api->post($machine->path('start'));
                $machine->update(['wake' => false]);
            }
        } catch (Refused $e) {
            if ($e->status === 404) {
                $machine->update(['state' => Machine::GONE, 'note' => 'gone']);
                report(new Exception("Datalix server {$machine->datalix_id} does not exist any longer."));
            } else {
                $machine->update(['note' => $e->reason]);
                if ($e->status !== 429) {
                    report($e);
                }
            }
        } catch (Unsure) {
            // The next round looks again.
        } finally {
            $lock->release();
        }
    }

    private static function extend(Api $api, Machine $machine, int $seen, int $wish, int $least): int
    {
        $from = max($seen, now()->timestamp);
        $gap = (int) ceil(($wish - $from) / self::DAY);
        // Less than the smallest share: it waits until it is needed, so that nobody pays for days too early.
        if ($wish <= $seen || ($gap < $least && $seen > now()->timestamp + 2 * self::DAY)) {
            $machine->update(['note' => null, 'tries' => 0]);

            return $seen;
        }
        $days = min(max($gap, $least), self::MOST);
        $machine->update(['sent_until' => date('Y-m-d H:i:s', $seen), 'sent_at' => now(), 'tries' => $machine->tries + 1]);
        try {
            $api->post("reseller/extend/service/{$machine->datalix_id}", ['days' => $days]);
        } catch (Refused $e) {
            $machine->update(['sent_until' => null, 'tries' => 0]);
            throw $e;
        }
        [$now] = self::look($api, $machine);
        if ($now > $seen) {
            $machine->update(['sent_until' => null, 'tries' => 0, 'note' => null, 'seen_until' => date('Y-m-d H:i:s', $now)]);
        }

        return $now;
    }

    /** @return array{int, int} until when it is paid at Datalix, and the smallest number of days it can be renewed for */
    private static function look(Api $api, Machine $machine): array
    {
        $service = $api->get("service/{$machine->datalix_id}")['service'] ?? [];
        if ((int) ($service['deletedone'] ?? 0) === 1) {
            throw new Refused('gone', 404);
        }
        $end = (int) ($service['expire_at'] ?? 0);
        if ($end < 1) {
            throw new Unsure('Datalix named no end date.');
        }

        return [$end, max(self::LEAST, (int) ($service['minterm'] ?? 0))];
    }

    private static function grace(Machine $machine): int
    {
        return max(0, min(14, (int) ($machine->settings()['grace'] ?? 0)));
    }

    /** Every quarter of an hour: orders that hang, renewals that are due, answers that never came. */
    public static function sweep(): void
    {
        Machine::where('state', Machine::ORDERING)->where('sent_at', '<', now()->subMinutes(5))->where('tries', '<', 60)->oldest('sent_at')->limit(4)->get()->each(function (Machine $machine): void {
            try {
                self::place($machine);
                $machine->refresh();
                if ($machine->service?->status === Service::STATUS_ACTIVE) {
                    NotificationHelper::serverCreatedNotification($machine->service->user, $machine->service, []);
                }
            } catch (Refused|Unsure) {
                // Written down in the list already.
            }
        });
        Machine::where('state', Machine::RUNNING)->with('service')->orderBy('seen_until')->lazy()
            ->filter(fn (Machine $one) => $one->sent_until || $one->wake || ! $one->seen_until || self::due($one))->take(20)->each(fn (Machine $one) => self::keep($one));
    }

    private static function due(Machine $one): bool
    {
        $service = $one->service;

        return $service?->status === Service::STATUS_ACTIVE && $service->expires_at && $one->seen_until->lt($service->expires_at->copy()->endOfDay()->addDays(self::grace($one)))
            && ($one->seen_until->lt(now()->addDays(2)) || $one->seen_until->diffInDays($service->expires_at) >= self::LEAST);
    }
}
