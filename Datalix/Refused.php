<?php

namespace Paymenter\Extensions\Servers\Datalix;

use Exception;

/** Datalix said no. Nothing was ordered and nothing paid. */
final class Refused extends Exception
{
    public function __construct(public readonly string $reason, public readonly int $status, public readonly string $trace = '')
    {
        parent::__construct(match (true) {
            $reason === 'creditlimitreached' => 'The credit at Datalix is not enough.',
            $reason === 'packetsoldout' => 'This package is sold out at Datalix.',
            $reason === 'notaxcountry' => 'Your Datalix account has no country for its bills yet.',
            $reason === 'orderExternalIdNoService' => 'Datalix knows this order but made no server for it. Look at it in your Datalix account.',
            $status === 401 => 'Datalix does not know this API key.',
            $status === 403 => 'This API key may not do that.',
            $status === 429 => 'Asked too often, Datalix wants a short pause.',
            default => "Datalix refused: $reason.",
        }.($trace ? " ($trace)" : ''));
    }

    /** Worth trying again by itself: it can change without anybody touching the order. */
    public function passes(): bool
    {
        return $this->status === 429 || in_array($this->reason, ['creditlimitreached', 'packetsoldout', 'gameservercreatefailed'], true);
    }
}
