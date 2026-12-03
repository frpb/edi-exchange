<?php

namespace App\Message;

/**
 * Verarbeitet eine einzelne EDI-Verbindung (läuft asynchron im Messenger-Worker).
 */
final class ProcessEdiConnection
{
    public function __construct(
        public readonly int $connectionId,
        /** true = unabhängig vom Intervall ausführen (z. B. "Jetzt ausführen" in der Oberfläche) */
        public readonly bool $force = false,
    ) {
    }
}
