<?php

namespace App\Weather;

final readonly class Comparison
{
    /**
     * @param list<SourceResult> $results dans l'ordre d'affichage des sources
     */
    public function __construct(public array $results)
    {
    }

    /**
     * L'écart entre la température la plus haute et la plus basse des relevés frais ; null à moins de deux.
     * Un ancien relevé ne compte pas : il ne dit rien de l'instant présent.
     */
    public function temperatureGap(): ?float
    {
        $temperatures = [];
        foreach ($this->results as $result) {
            if (SourceStatus::Fresh === $result->status && null !== $result->reading) {
                $temperatures[] = $result->reading->temperatureCelsius;
            }
        }

        return count($temperatures) < 2 ? null : max($temperatures) - min($temperatures);
    }
}
