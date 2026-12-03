<?php

namespace App\Enum;

enum Direction: string
{
    /** Remote -> lokal (Download) */
    case Inbound = 'inbound';
    /** Lokal -> Remote (Upload) */
    case Outbound = 'outbound';

    public function label(): string
    {
        return match ($this) {
            self::Inbound => 'Eingehend (Download)',
            self::Outbound => 'Ausgehend (Upload)',
        };
    }
}
