<?php

namespace App\Enum;

enum TransferStatus: string
{
    case Success = 'success';
    case Error = 'error';
    /** Datei bewusst nicht übertragen (z. B. existiert bereits und Überschreiben ist aus) */
    case Skipped = 'skipped';
    /** Lauf ohne Dateiübertragung: Verbindung war erfolgreich, es gab aber nichts zu übertragen */
    case Run = 'run';
}
