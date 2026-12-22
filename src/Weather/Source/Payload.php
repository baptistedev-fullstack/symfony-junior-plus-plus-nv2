<?php

namespace App\Weather\Source;

use App\Weather\UnreadableResponse;

/**
 * Outils communs aux sources : lecture prudente d'un corps JSON et mise en forme des coordonnées.
 */
final class Payload
{
    /**
     * @return array<mixed>
     *
     * @throws UnreadableResponse
     */
    public static function object(string $body): array
    {
        try {
            $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new UnreadableResponse('Le corps reçu n\'est pas du JSON.', previous: $e);
        }

        if (!is_array($data)) {
            throw new UnreadableResponse('Le corps reçu n\'est pas un objet JSON.');
        }

        return $data;
    }

    /**
     * L'option « max_duration » d'une requête, ou rien : sans valeur, la configuration du client s'applique.
     *
     * @return array{max_duration?: float}
     */
    public static function maxDuration(?float $seconds): array
    {
        return null === $seconds ? [] : ['max_duration' => $seconds];
    }

    /**
     * Un nombre, écrit en JSON ou en chaîne numérique (wttr.in) ; null pour tout le reste, y compris INF.
     */
    public static function number(mixed $value): ?float
    {
        if (!is_int($value) && !is_float($value) && !(is_string($value) && is_numeric($value))) {
            return null;
        }

        $number = (float) $value;

        return is_finite($number) ? $number : null;
    }

    /**
     * Une température en °C, plausible sur Terre (-90 à 60, bornes comprises) ; null sinon.
     */
    public static function temperature(mixed $value): ?float
    {
        $number = self::number($value);

        return null !== $number && $number >= -90.0 && $number <= 60.0 ? $number : null;
    }

    /**
     * Une humidité de 0 à 100 %, arrondie ; null si elle est absente ou hors plage.
     * La plage est contrôlée avant la conversion en entier : (int) 1e30 est un avertissement PHP.
     */
    public static function humidity(mixed $value): ?int
    {
        $number = self::number($value);

        return null !== $number && $number >= 0.0 && $number <= 100.0 ? (int) round($number) : null;
    }

    /**
     * Un vent en km/h, de 0 à 500 (bornes comprises) ; null si absent ou hors plage.
     */
    public static function wind(?float $kmh): ?float
    {
        return null !== $kmh && $kmh >= 0.0 && $kmh <= 500.0 ? $kmh : null;
    }

    /**
     * Une date ISO 8601 (« 2026-12-22T01:15 », avec ou sans secondes, avec « Z » ou un décalage) ; sans décalage écrit, c'est de l'UTC.
     * Null pour tout le reste : « tomorrow » ou « 2026-02-31T00:00 » ne passent pas.
     */
    public static function time(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || 1 !== preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?(Z|[+-]\d{2}:\d{2})?$/', $value)) {
            return null;
        }

        try {
            $time = new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }

        return false === \DateTimeImmutable::getLastErrors() ? $time : null;
    }

    /**
     * Coordonnée arrondie à 2 décimales, avec un point, quelle que soit la locale.
     */
    public static function coordinate(float $degrees): string
    {
        return number_format(round($degrees, 2), 2, '.', '');
    }
}
