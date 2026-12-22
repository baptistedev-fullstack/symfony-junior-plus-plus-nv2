<?php

namespace App\Weather;

/**
 * Pourquoi une source n'a pas donné de relevé, et si une seconde tentative a une chance de réussir.
 */
final readonly class SourceFailure
{
    public function __construct(
        public string $reason,
        /** Vrai pour une erreur 5xx ou de transport ; faux pour une 429, une autre 4xx ou un contenu illisible. */
        public bool $retryable,
    ) {
    }
}
