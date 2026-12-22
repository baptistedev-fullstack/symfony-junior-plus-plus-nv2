<?php

namespace App\Weather;

use App\City\City;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Le dernier relevé de chaque source et de chaque ville, resservi quand la source tombe en panne.
 *
 * Un cache en panne (Redis coupé) ne casse jamais une comparaison : l'écriture est perdue, la lecture ne trouve rien.
 */
final readonly class LastReadingStore
{
    /** 6 h, comptées depuis l'heure du relevé. */
    public const int MAX_AGE_SECONDS = 21600;

    public function __construct(
        #[Autowire(service: 'weather.last')]
        private CacheItemPoolInterface $cache,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function save(string $sourceKey, City $city, Reading $reading): void
    {
        try {
            $item = $this->cache->getItem(self::key($sourceKey, $city));
            $item->set([
                'temperature' => $reading->temperatureCelsius,
                'humidity' => $reading->humidityPercent,
                'wind' => $reading->windKmh,
                'observedAt' => $reading->observedAt->getTimestamp(),
            ]);
            $item->expiresAfter(self::MAX_AGE_SECONDS);
            $this->cache->save($item);
        } catch (\LogicException $e) {
            throw $e;
        } catch (\Exception $e) {
            $this->logger->warning('Dernier relevé non enregistré : {source}', ['source' => $sourceKey, 'exception' => $e::class]);
        }
    }

    /**
     * Le dernier relevé de la source, ou null s'il manque, s'il est illisible ou s'il a plus de 6 h.
     * L'âge se compte depuis l'heure du relevé, pas depuis son enregistrement. Un relevé en avance (âge négatif) est valable.
     */
    public function find(string $sourceKey, City $city): ?Reading
    {
        try {
            $item = $this->cache->getItem(self::key($sourceKey, $city));
            $data = $item->isHit() ? $item->get() : null;
        } catch (\LogicException $e) {
            throw $e;
        } catch (\Exception $e) {
            $this->logger->warning('Dernier relevé non lu : {source}', ['source' => $sourceKey, 'exception' => $e::class]);

            return null;
        }

        $temperature = is_array($data) ? ($data['temperature'] ?? null) : null;
        $humidity = is_array($data) ? ($data['humidity'] ?? null) : null;
        $wind = is_array($data) ? ($data['wind'] ?? null) : null;
        $observedAt = is_array($data) ? ($data['observedAt'] ?? null) : null;
        if (!(is_int($temperature) || is_float($temperature))
            || !is_finite($temperature)
            || !(null === $humidity || is_int($humidity))
            || !(null === $wind || is_int($wind) || is_float($wind))
            || !is_int($observedAt)
        ) {
            return null;
        }

        if ($this->clock->now()->getTimestamp() - $observedAt > self::MAX_AGE_SECONDS) {
            return null;
        }

        return new Reading(
            (float) $temperature,
            $humidity,
            null === $wind ? null : (float) $wind,
            new \DateTimeImmutable('@'.$observedAt),
        );
    }

    /**
     * Un relevé de plus de 6 h n'est ni affiché ni gardé : même limite que pour le dernier relevé.
     */
    public function isTooOld(Reading $reading): bool
    {
        return $this->clock->now()->getTimestamp() - $reading->observedAt->getTimestamp() > self::MAX_AGE_SECONDS;
    }

    private static function key(string $sourceKey, City $city): string
    {
        return sprintf('last.%s.%d', $sourceKey, $city->id);
    }
}
