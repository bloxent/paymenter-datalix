<?php

namespace Paymenter\Extensions\Servers\Datalix;

use App\Attributes\ExtensionMeta;
use App\Classes\Extension\Server;
use App\Events\Service\Updated;
use App\Helpers\ExtensionHelper;
use App\Models\Product;
use App\Models\Service;
use Exception;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\View;
use Illuminate\Support\HtmlString;
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Datalix\Models\Machine;
use Paymenter\Extensions\Servers\Datalix\Livewire\Machine as Page;

#[ExtensionMeta(
    name: 'Datalix',
    description: 'Sell servers, game servers, storage and Nextcloud of Datalix under your own name.',
    version: '0.9.0',
    author: 'Bloxent by Zrzur',
    url: 'https://github.com/bloxent/paymenter-datalix',
    icon: 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCAxMjggMTI4IiBmaWxsPSJub25lIj48cmVjdCB4PSIxMCIgeT0iNDAiIHdpZHRoPSI1MiIgaGVpZ2h0PSI3NiIgcng9IjEyIiBmaWxsPSIjOEU4N0UwIi8+PHJlY3QgeD0iMjIiIHk9IjU0IiB3aWR0aD0iMjgiIGhlaWdodD0iNyIgcng9IjMuNSIgZmlsbD0iI0VBRTZGQyIvPjxyZWN0IHg9IjIyIiB5PSI2OCIgd2lkdGg9IjI4IiBoZWlnaHQ9IjciIHJ4PSIzLjUiIGZpbGw9IiNFQUU2RkMiLz48Y2lyY2xlIGN4PSIzNiIgY3k9Ijk4IiByPSI3IiBmaWxsPSIjRjJBQjYyIi8+PHJlY3QgeD0iNjgiIHk9IjY2IiB3aWR0aD0iNTAiIGhlaWdodD0iNTAiIHJ4PSIxMiIgZmlsbD0iIzU3NTE5OSIvPjxyZWN0IHg9IjgwIiB5PSI4MCIgd2lkdGg9IjI2IiBoZWlnaHQ9IjciIHJ4PSIzLjUiIGZpbGw9IiM4RTg3RTAiLz48Y2lyY2xlIGN4PSI5MyIgY3k9IjEwMSIgcj0iNS41IiBmaWxsPSIjRjJBQjYyIi8+PHBhdGggZD0iTTY2IDI2SDEwOE05NCAxMkwxMDkgMjZMOTQgNDAiIHN0cm9rZT0iI0YyQUI2MiIgc3Ryb2tlLXdpZHRoPSIxMCIgc3Ryb2tlLWxpbmVjYXA9InJvdW5kIiBzdHJva2UtbGluZWpvaW49InJvdW5kIiBmaWxsPSJub25lIi8+PC9zdmc+',
)]
class Datalix extends Server
{
    private const string PATH = 'extensions/Servers/Datalix/database/migrations';

    public const array KINDS = ['kvm' => 'kvmpackage', 's3' => 'objectstoragepackage', 'nextcloud' => 'nextcloudpackage'];

    public function getConfig($values = []): array
    {
        return [
            ['name' => 'apikey', 'type' => 'password', 'label' => 'API key', 'required' => true, 'encrypted' => true, 'description' => 'Datalix customer area, API. It opens every server you rent there: give it to nobody. Orders are paid from the credit of that account.'],
            ['name' => 'userid', 'type' => 'text', 'label' => 'Your user id at Datalix', 'required' => false, 'description' => 'Only to show your credit in the admin area. May stay empty.'],
            ['name' => 'grace', 'type' => 'number', 'label' => 'Extra days at Datalix', 'default' => 0, 'min_value' => 0, 'max_value' => 14, 'required' => false, 'description' => 'Datalix deletes a server 3 to 5 days after its time ran out. Extra days keep the server of somebody who pays late. You pay for them.'],
            ['name' => 'by', 'type' => 'placeholder', 'label' => new HtmlString('Bloxent by Zrzur. What was tried and what not stands in the <a class="text-primary-600" href="https://github.com/bloxent/paymenter-datalix" target="_blank" rel="noopener">description</a>.')],
        ];
    }

    public function boot(): void
    {
        View::addNamespace('datalix', __DIR__.'/resources/views');
        Lang::addNamespace('datalix', __DIR__.'/lang');
        Livewire::component('datalix.machine', Page::class);
        Gate::policy(Machine::class, MachinePolicy::class);
        // A renewal in Paymenter only moves a date. Here it reaches Datalix.
        Event::listen(Updated::class, function (Updated $event): void {
            if ($event->service->wasChanged(['expires_at', 'status'])) {
                Machine::of($event->service)?->later();
            }
        });
        if (app()->runningInConsole()) {
            Schedule::call(fn () => Keeper::sweep())->name('datalix-keeper')->everyFifteenMinutes()->withoutOverlapping(20)->onOneServer();
        }
    }

    public function installed(): void
    {
        ExtensionHelper::runMigrations(self::PATH);
    }

    public function upgraded($old = null): void
    {
        ExtensionHelper::runMigrations(self::PATH);
    }

    public function api(): Api
    {
        return new Api((string) $this->config('apikey'));
    }

    public function testConfig(): bool|string
    {
        try {
            $this->api()->get('reseller/packet/list');

            return true;
        } catch (Exception $e) {
            return $e->getMessage();
        }
    }

    /** A list of Datalix, kept for ten minutes: it may be asked only 20 times in two minutes. */
    private function kept(string $path): array
    {
        return Cache::remember('datalix:'.sha1($path.$this->config('apikey')), 600, fn () => $this->api()->get($path));
    }

    /** @return array<string, array<string, mixed>> the packages of a kind by their id */
    private function packages(string $kind): array
    {
        return collect($this->kept('reseller/packet/list'))->where('type', self::KINDS[$kind] ?? '')->keyBy('id')->all();
    }

    public function getProductConfig($values = []): array
    {
        $kind = $values['kind'] ?? 'kvm';
        $fields = [['name' => 'kind', 'type' => 'select', 'label' => 'What you sell', 'default' => 'kvm', 'required' => true, 'live' => true, 'options' => ['kvm' => 'KVM server', 'game' => 'Game server', 's3' => 'Object storage', 'nextcloud' => 'Nextcloud']]];
        if ($kind === 'game') {
            $games = collect($this->kept('gameserver/all'))->keyBy('id');
            $sold = collect($this->kept('reseller/gameserver'))->pluck('id');
            $fields[] = ['name' => 'game', 'type' => 'select', 'label' => 'Game', 'required' => true, 'live' => true, 'options' => $games->only($sold)->sortBy('displayname')->map(fn ($g) => $g['displayname'])->all()];
            if (Api::id($values['game'] ?? null)) {
                $fields[] = ['name' => 'package', 'type' => 'select', 'label' => 'Size', 'required' => true, 'options' => collect($this->kept('reseller/gameserver/packages/'.$values['game']))->mapWithKeys(fn ($p) => [$p['id'] => $this->size($p)])->all()];
            }

            return $fields;
        }
        $fields[] = ['name' => 'package', 'type' => 'select', 'label' => 'Package', 'required' => true, 'live' => true, 'options' => array_map(fn ($p) => $this->line($kind, $p), $this->packages($kind))];
        if ($kind === 'kvm') {
            $fields[] = ['name' => 'ipcount', 'type' => 'number', 'label' => 'IPv4 addresses', 'default' => 1, 'min_value' => 0, 'max_value' => 16, 'required' => true];
            $fields[] = ['name' => 'trafficcount', 'type' => 'number', 'label' => 'Shares of traffic', 'default' => 1, 'min_value' => 1, 'max_value' => 50, 'required' => true];
            $fields[] = ['name' => 'domain', 'type' => 'text', 'label' => 'Your domain for host names', 'required' => false, 'placeholder' => 'servers.example.com', 'description' => 'A server is then called s12.servers.example.com. Left empty, the name of Datalix can be seen by customers.'];
        } elseif ($kind === 's3') {
            $fields[] = ['name' => 'tbcount', 'type' => 'number', 'label' => 'Terabytes', 'default' => 1, 'min_value' => 1, 'max_value' => 100, 'required' => true];
        }

        return $fields;
    }

    private function line(string $kind, array $p): string
    {
        $parts = [$p['displayname'] ?? $p['id']];
        if ($kind === 'kvm') {
            $parts[] = ($p['cores'] ?? '?').' cores';
            $parts[] = round(($p['memory'] ?? 0) / 1024, 1).' GB';
            $parts[] = $p['locationname'] ?? $p['city'] ?? null;
        }
        $parts[] = isset($p['price']) ? number_format((float) $p['price'], 2).' EUR a month' : null;
        $parts[] = (int) ($p['minterm'] ?? 0) > 30 ? 'at least '.(int) $p['minterm'].' days' : null;
        $parts[] = (($p['active'] ?? 1) == 0 || ($p['soldout'] ?? 0) == 1) ? 'sold out' : null;

        return implode(', ', array_filter($parts));
    }

    private function size(array $p): string
    {
        return implode(', ', array_filter([($p['memory'] ?? 0) ? round($p['memory'] / 1024, 1).' GB' : null, ($p['slots'] ?? 0) ? $p['slots'].' players' : null, isset($p['priceperunit']) ? number_format((float) $p['priceperunit'], 2).' EUR' : null])) ?: $p['id'];
    }

    public function getCheckoutConfig(Product $product, $values = [], $settings = []): array
    {
        return match ($settings['kind'] ?? 'kvm') {
            'kvm' => [['name' => 'os', 'type' => 'select', 'label' => __('datalix::t.system'), 'required' => true, 'options' => collect(Api::id($settings['package'] ?? null) ? $this->kept('kvmserver/packet/'.$settings['package'].'/os') : [])->pluck('displayname', 'id')->all()]],
            'game' => [['name' => 'version', 'type' => 'select', 'label' => __('datalix::t.version'), 'required' => true, 'options' => collect(collect($this->kept('gameserver/all'))->firstWhere('id', $settings['game'] ?? null)['versions'] ?? [])->pluck('version', 'id')->all()]],
            'nextcloud' => [['name' => 'domain', 'type' => 'text', 'label' => __('datalix::t.domain'), 'required' => true, 'validation' => 'regex:/^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/i', 'description' => __('datalix::t.domain_help', ['ip' => '5.253.247.2'])]],
            default => [],
        };
    }

    /** Orders once and only once, see Keeper. */
    public function createServer(Service $service, $settings, $properties): array
    {
        $machine = Keeper::order($service, $settings, $properties);

        return ['datalix_id' => $machine->datalix_id];
    }

    /** Datalix has no way to lock a server: it is stopped, our page closes, and it is not paid for any longer. */
    public function suspendServer(Service $service, $settings, $properties): bool
    {
        $machine = $this->machine($service);
        $machine->update(['held' => true, 'wake' => false]);
        if ($machine->runs()) {
            $this->api()->post($machine->path('shutdown'));
        }

        return true;
    }

    /** Paid again: Keeper first makes it last, then it starts. */
    public function unsuspendServer(Service $service, $settings, $properties): bool
    {
        $machine = $this->machine($service);
        $machine->update(['held' => false, 'wake' => $machine->runs()]);
        $machine->later(5);

        return true;
    }

    /** Nothing can be deleted early at Datalix. It stops, is not paid for any longer, and Datalix deletes it when its time is over. */
    public function terminateServer(Service $service, $settings, $properties): bool
    {
        $machine = $this->machine($service);
        foreach (['autorenew/credit', 'autorenew/payment'] as $path) {
            try {
                $this->api()->delete($machine->path($path));
            } catch (Refused) {
                // It was off already.
            }
        }
        if ($machine->runs()) {
            try {
                $this->api()->post($machine->path('stop'));
            } catch (Refused $e) {
                if ($e->status !== 404) {
                    throw $e;
                }
            }
        }
        $machine->update(['state' => Machine::ENDED, 'held' => true, 'wake' => false]);

        return true;
    }

    public function getActions(Service $service, $settings = [], $properties = []): array
    {
        return Machine::of($service) ? [['type' => 'view', 'name' => 'machine', 'label' => __('datalix::t.server')]] : [];
    }

    public function getView(Service $service, $settings, $properties, $view)
    {
        return view('datalix::view', ['service' => $service]);
    }

    private function machine(Service $service): Machine
    {
        $machine = Machine::of($service);
        if (! $machine?->datalix_id) {
            throw new Exception('This service has no server at Datalix yet.');
        }

        return $machine;
    }
}
