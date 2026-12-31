<?php

namespace Paymenter\Extensions\Servers\Datalix\Admin\Resources\MachineResource\Pages;

use App\Models\Server;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Facades\Cache;
use Paymenter\Extensions\Servers\Datalix\Admin\Resources\MachineResource;
use Paymenter\Extensions\Servers\Datalix\Api;

class ListMachines extends ListRecords
{
    protected static string $resource = MachineResource::class;

    /** The credit of the account, when the owner gave their user id. Nothing else of that answer is kept. */
    public function getSubheading(): ?string
    {
        $said = [];
        foreach (Server::where('extension', 'Datalix')->with('settings')->get() as $one) {
            $settings = $one->settings->pluck('value', 'key');
            if (Api::id($settings['userid'] ?? null)) {
                $credit = Cache::remember("datalix:credit:{$one->id}", 300, function () use ($settings) {
                    try {
                        return (new Api((string) $settings['apikey']))->get("user/{$settings['userid']}/dashboard")['credit'] ?? false;
                    } catch (\Exception) {
                        return false;
                    }
                });
                $said[] = $credit === false ? "{$one->name}: no answer about the credit." : "{$one->name}: ".number_format((float) $credit, 2).' EUR of credit at Datalix.';
            }
        }

        return $said ? implode(' ', $said) : null;
    }
}
