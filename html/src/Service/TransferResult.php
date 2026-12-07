<?php

namespace App\Service;

final class TransferResult
{
    public int $downloaded = 0;
    public int $uploaded = 0;
    public int $skipped = 0;
    /** @var list<string> */
    public array $errors = [];

    public function isSuccess(): bool
    {
        return [] === $this->errors;
    }

    public function summary(): string
    {
        $text = sprintf('%d Datei(en) empfangen, %d Datei(en) gesendet', $this->downloaded, $this->uploaded);
        if ($this->skipped > 0) {
            $text .= sprintf(', %d übersprungen (existiert bereits)', $this->skipped);
        }
        if (!$this->isSuccess()) {
            $text .= sprintf(', %d Fehler: %s', \count($this->errors), implode(' | ', \array_slice($this->errors, 0, 5)));
        }

        return $text;
    }
}
