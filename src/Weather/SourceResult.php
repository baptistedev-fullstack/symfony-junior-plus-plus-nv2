<?php

namespace App\Weather;

final readonly class SourceResult
{
    public function __construct(
        public string $label,
        public SourceStatus $status,
        public ?Reading $reading,
    ) {
        if (SourceStatus::Unavailable === $status && null !== $reading) {
            throw new \InvalidArgumentException('Une source indisponible n\'a pas de relevé.');
        }
        if (SourceStatus::Unavailable !== $status && null === $reading) {
            throw new \InvalidArgumentException('Un relevé frais ou ancien doit être fourni.');
        }
    }
}
