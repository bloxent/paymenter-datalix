<?php

namespace Paymenter\Extensions\Servers\Datalix\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Paymenter\Extensions\Servers\Datalix\Keeper;
use Paymenter\Extensions\Servers\Datalix\Models\Machine;

class Keep implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 100;

    public function __construct(public int $id) {}

    public function handle(): void
    {
        if ($machine = Machine::find($this->id)) {
            Keeper::keep($machine);
        }
    }
}
