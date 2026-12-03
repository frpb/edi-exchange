<?php

namespace App\Enum;

/**
 * Was nach einem erfolgreichen Download mit der Datei auf dem SFTP-Server passiert.
 */
enum RemoteAfterDownload: string
{
    case Delete = 'delete';
    case MoveToSave = 'move_to_save';

    public function label(): string
    {
        return match ($this) {
            self::Delete => 'Auf dem Server löschen',
            self::MoveToSave => 'Auf dem Server in Unterverzeichnis "save" verschieben',
        };
    }
}
