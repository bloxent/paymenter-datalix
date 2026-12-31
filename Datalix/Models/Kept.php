<?php

namespace Paymenter\Extensions\Servers\Datalix\Models;

use Closure;
use Illuminate\Database\Eloquent\Model;

/** Small things that must never change once they exist. */
class Kept extends Model
{
    protected $table = 'ext_datalix_kept';

    protected $primaryKey = 'name';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $guarded = [];

    public static function remember(string $name, Closure $make): string
    {
        self::insertOrIgnore(['name' => $name, 'value' => $make()]);

        return self::findOrFail($name)->value;
    }
}
