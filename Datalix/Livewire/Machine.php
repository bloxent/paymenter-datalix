<?php

namespace Paymenter\Extensions\Servers\Datalix\Livewire;

use App\Livewire\Component;
use App\Models\Service;
use Illuminate\Support\Facades\Cache;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Paymenter\Extensions\Servers\Datalix\Api;
use Paymenter\Extensions\Servers\Datalix\Models\Machine as Row;
use Paymenter\Extensions\Servers\Datalix\Refused;
use Paymenter\Extensions\Servers\Datalix\Unsure;

/** The server on the customer's service page. Everything goes through the shop: the browser never talks to Datalix and never sees the key. */
class Machine extends Component
{
    private const array SWITCHES = ['start', 'restart', 'shutdown', 'stop'];

    #[Locked]
    public int $id;

    public ?string $password = null;

    public string $os = '';

    public bool $sure = false;

    /** @var array<string, string> */
    public array $names = [];

    public function mount(Service $service): void
    {
        $this->id = $service->id;
        $this->row();
    }

    /** The server of this service, looked up again on every request. */
    private function row(): Row
    {
        $service = Service::findOrFail($this->id);
        $this->authorize('view', $service);
        $row = Row::of($service);
        abort_unless($row && $row->datalix_id && $row->state === Row::RUNNING && $service->status === Service::STATUS_ACTIVE && ! $row->held, 404);

        return $row;
    }

    /** What everybody who looks may ask for together, so that many open pages are one question. */
    private function kept(Row $row, string $path, int $seconds): array
    {
        return Cache::remember("datalix:{$row->datalix_id}:$path", $seconds, fn () => $row->api()->get($row->path($path)));
    }

    /** @return array<string, mixed>|null null when Datalix does not answer */
    #[Computed]
    public function server(): ?array
    {
        $row = $this->row();
        try {
            // The password stays out of the cache.
            $all = Cache::remember("datalix:{$row->datalix_id}:all", 60, function () use ($row) {
                $all = $row->api()->get("service/{$row->datalix_id}");
                unset($all['product']['password']);

                return $all;
            });
            $state = $row->runs() ? $this->kept($row, 'status', 6)['status'] ?? null : null;
            $ip = $row->runs() ? $this->kept($row, 'ip', 300) : [];
        } catch (Refused|Unsure) {
            return null;
        }
        $product = $all['product'] ?? [];

        return ['kind' => $row->kind, 'state' => is_string($state) ? $state : null, 'user' => $product['user'] ?? null, 'cores' => $product['cores'] ?? null, 'memory' => $product['memory'] ?? null, 'disk' => $product['disk'] ?? null,
            'domain' => $row->what['domain'] ?? null, 'until' => date('Y-m-d', (int) ($all['service']['expire_at'] ?? time())),
            'ipv4' => array_values(array_filter($ip['ipv4'] ?? [], fn ($one) => filter_var($one['ip'] ?? null, FILTER_VALIDATE_IP))), 'ipv6' => array_values($ip['ipv6'] ?? [])];
    }

    /** @return array<string, string> systems this server can be set up with again */
    #[Computed]
    public function systems(): array
    {
        $row = $this->row();
        if ($row->kind !== 'kvm') {
            return [];
        }
        try {
            $list = $this->kept($row, 'os', 600);

            return collect($list['os'] ?? $list)->filter(fn ($one) => is_array($one) && Api::id($one['id'] ?? null))->pluck('displayname', 'id')->all();
        } catch (Refused|Unsure) {
            return [];
        }
    }

    public function press(string $switch): void
    {
        $row = $this->row();
        if (! in_array($switch, self::SWITCHES, true) || ! $row->runs()) {
            return;
        }
        $this->does($row, $switch, [], __("datalix::t.did_$switch"));
    }

    public function reveal(): void
    {
        if ($this->password !== null) {
            $this->password = null;

            return;
        }
        $row = $this->row();
        try {
            $this->password = (string) ($row->api()->get("service/{$row->datalix_id}")['product']['password'] ?? '');
        } catch (Refused|Unsure $e) {
            $this->sorry($e);
        }
    }

    public function renew(): void
    {
        $row = $this->row();
        if ($row->kind === 'kvm') {
            $this->password = null;
            $this->does($row, 'resetpassword', [], __('datalix::t.did_password'));
        }
    }

    /** Sets the name an address answers with. Only addresses of this server. */
    public function name(string $ip): void
    {
        $row = $this->row();
        $mine = array_column($this->server['ipv4'] ?? [], 'ip');
        $name = strtolower(trim($this->names[str_replace('.', '_', $ip)] ?? '', " .\t"));
        if ($row->kind !== 'kvm' || ! in_array($ip, $mine, true)) {
            return;
        }
        if (! preg_match('/^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/', $name)) {
            $this->notify(__('datalix::t.bad_name'), 'error');

            return;
        }
        $this->does($row, "ip/$ip/rdns", ['rdns' => $name], __('datalix::t.did_name'));
        Cache::forget("datalix:{$row->datalix_id}:ip");
    }

    public function again(): void
    {
        $row = $this->row();
        if ($row->kind !== 'kvm' || ! $this->sure || ! array_key_exists($this->os, $this->systems)) {
            $this->notify(__('datalix::t.choose'), 'error');

            return;
        }
        $this->does($row, 'reinstall', ['os' => $this->os], __('datalix::t.did_reinstall'));
        $this->reset('sure', 'os', 'password');
    }

    private function does(Row $row, string $path, array $data, string $said): void
    {
        if (! \RateLimiter::attempt("datalix:{$row->id}:$path", 6, fn () => true, 60)) {
            $this->notify(__('datalix::t.slow'), 'error');

            return;
        }
        try {
            $row->api()->post($row->path($path), $data);
            Cache::forget("datalix:{$row->datalix_id}:status");
            unset($this->server);
            $this->notify($said);
        } catch (Refused|Unsure $e) {
            $this->sorry($e);
        }
    }

    /** The customer reads plain words, the owner the cause in the log. */
    private function sorry(\Exception $e): void
    {
        report($e);
        $this->notify(__($e instanceof Refused && $e->status === 429 ? 'datalix::t.slow' : 'datalix::t.sorry'), 'error');
    }

    public function render()
    {
        return view('datalix::machine');
    }
}
