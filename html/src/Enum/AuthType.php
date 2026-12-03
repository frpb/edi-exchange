<?php

namespace App\Enum;

enum AuthType: string
{
    case Password = 'password';
    case PrivateKey = 'key';

    public function label(): string
    {
        return match ($this) {
            self::Password => 'Passwort',
            self::PrivateKey => 'Private Key',
        };
    }
}
