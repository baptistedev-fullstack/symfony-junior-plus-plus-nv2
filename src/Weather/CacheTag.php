<?php

namespace App\Weather;

use App\City\City;

/**
 * L'étiquette des réponses HTTP d'une source pour une ville : « weather-{clé}-{id} ».
 * Les sources la posent, le comparateur l'invalide ; elle n'est écrite qu'ici.
 */
final class CacheTag
{
    public static function for(string $sourceKey, City $city): string
    {
        return sprintf('weather-%s-%d', $sourceKey, $city->id);
    }
}
