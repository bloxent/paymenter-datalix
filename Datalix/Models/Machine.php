<?php

namespace Paymenter\Extensions\Servers\Datalix\Models;

use App\Helpers\ExtensionHelper;
use App\Models\Service;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Paymenter\Extensions\Servers\Datalix\Api;
use Paymenter\Extensions\Servers\Datalix\Jobs\Keep;

/** One server at Datalix and the service it belongs to. */
class Machine extends Model
{
    public const string ORDERING = 'ordering';

    public const string RUNNING = 'running';

    public const string STUCK = 'stuck';

    public const string ENDED = 'ended';

    public const string GONE = 'gone';

    protected $table = 'ext_datalix_machines';

    protected $guarded = ['id'];

    protected $attributes = ['tries' => 0, 'held' => false, 'wake' => false];

    protected $casts = ['what' => 'array', 'held' => 'boolean', 'wake' => 'boolean', 'seen_until' => 'datetime', 'sent_until' => 'datetime', 'sent_at' => 'datetime'];

    public static function of(Service $service): ?self
    {
        return $service->product?->server?->extension === 'Datalix' ? self::where('service_id', $service->id)->latest('attempt')->first() : null;
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    /** Has a switch: storage and Nextcloud have none. */
    public function runs(): bool
    {
        return in_array($this->kind, ['kvm', 'game'], true);
    }

    public function path(string $rest): string
    {
        return "service/{$this->datalix_id}/$rest";
    }

    /** @return array<string, mixed> of the connection this server was ordered with */
    public function settings(): array
    {
        return ExtensionHelper::settingsToArray($this->service->product->server->settings);
    }

    public function api(): Api
    {
        return new Api((string) ($this->settings()['apikey'] ?? ''));
    }

    public function later(int $seconds = 30): void
    {
        Keep::dispatch($this->id)->delay($seconds)->afterCommit();
    }
}
