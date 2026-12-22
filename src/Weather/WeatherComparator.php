<?php

namespace App\Weather;

use App\City\City;
use App\Weather\Source\WeatherSource;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\TagAwareCacheInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Interroge les sources en parallèle et remplace une source en panne par son dernier relevé valable.
 *
 * Deux vagues. La première lance les trois requêtes, puis les lit dans l'ordre : « max_duration » court depuis le départ de
 * chacune et borne donc l'ensemble. La seconde, seulement si la première a été rapide, relance une fois, toutes en parallèle,
 * les sources tombées en 5xx ou en erreur de transport.
 */
final readonly class WeatherComparator
{
    /** Durée totale visée : la page répond en moins de 4 s. */
    private const float TOTAL_SECONDS = 3.5;

    /** La seconde vague n'a lieu que si la première a pris moins que cela. */
    private const float RETRY_WINDOW_SECONDS = 1.5;

    /** Pause unique avant la seconde vague, en microsecondes. */
    private const int RETRY_PAUSE_MICROSECONDS = 200_000;

    /**
     * @param list<WeatherSource> $sources dans l'ordre d'affichage (voir config/services.yaml)
     */
    public function __construct(
        private array $sources,
        private LastReadingStore $lastReadings,
        #[Autowire(service: 'weather.http')]
        private TagAwareCacheInterface $httpCache,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Ne lance jamais d'exception à cause d'une source : une panne devient un relevé ancien ou « indisponible ».
     * Une LogicException (le garde-fou réseau des tests, une erreur de programmation) passe, elle, au travers.
     */
    public function compare(City $city): Comparison
    {
        /** @var list<ResponseInterface> $responses */
        $responses = [];
        try {
            $startedAt = hrtime(true);
            $outcomes = $this->wave($this->sources, $city, null, $responses);

            $retry = array_filter($outcomes, static fn ($o) => $o instanceof SourceFailure && $o->retryable);
            if ([] !== $retry && self::elapsed($startedAt) < self::RETRY_WINDOW_SECONDS) {
                usleep(self::RETRY_PAUSE_MICROSECONDS);
                $again = $this->wave(array_intersect_key($this->sources, $retry), $city, self::TOTAL_SECONDS - self::elapsed($startedAt), $responses);
                $outcomes = $again + $outcomes;
            }

            $results = [];
            foreach ($this->sources as $index => $source) {
                $results[] = $this->resultOf($source, $city, $outcomes[$index]);
            }

            return new Comparison($results);
        } finally {
            // Une réponse laissée sans lecture (une autre source a levé une exception) ne doit pas échouer plus tard, à sa destruction.
            foreach ($responses as $response) {
                $response->cancel();
            }
        }
    }

    /**
     * Lance les requêtes des sources données, puis lit leurs réponses dans l'ordre.
     *
     * @param array<int, WeatherSource> $sources
     * @param list<ResponseInterface>   $responses toutes les réponses lancées, à annuler à la fin
     *
     * @return array<int, Reading|SourceFailure>
     */
    private function wave(array $sources, City $city, ?float $maxDuration, array &$responses): array
    {
        $started = [];
        foreach ($sources as $index => $source) {
            try {
                $started[$index] = $source->request($city, $maxDuration);
                $responses[] = $started[$index];
            } catch (ExceptionInterface $e) {
                $started[$index] = new SourceFailure($e::class, $e instanceof TransportExceptionInterface);
            }
        }

        $outcomes = [];
        foreach ($sources as $index => $source) {
            $outcomes[$index] = $started[$index] instanceof SourceFailure ? $started[$index] : $this->read($source, $city, $started[$index]);
        }

        return $outcomes;
    }

    private function read(WeatherSource $source, City $city, ResponseInterface $response): Reading|SourceFailure
    {
        $key = $source->getKey();

        try {
            // Lu avec getContent() : un code d'erreur lève ici, et ne reste pas à signaler à la destruction de la réponse.
            $reading = $source->parse($response->getContent());
            if ($this->lastReadings->isTooOld($reading)) {
                throw new UnreadableResponse('Le relevé a plus de 6 h.');
            }
            $this->lastReadings->save($key, $city, $reading);

            return $reading;
        } catch (HttpExceptionInterface $e) {
            // Une erreur qui porte « Expires » ou « max-age » pourrait être gardée : la source rétablie serait ignorée,
            // y compris par la seconde vague.
            $this->forget($key, $city);
            $status = $e->getResponse()->getStatusCode();

            return new SourceFailure('HTTP '.$status, $status >= 500);
        } catch (UnreadableResponse $e) {
            // Un 200 illisible a été gardé lui aussi.
            $this->forget($key, $city);

            return new SourceFailure($e->getMessage(), false);
        } catch (TransportExceptionInterface $e) {
            return new SourceFailure($e::class, true);
        } catch (ExceptionInterface $e) {
            return new SourceFailure($e::class, false);
        }
    }

    private function resultOf(WeatherSource $source, City $city, Reading|SourceFailure $outcome): SourceResult
    {
        if ($outcome instanceof Reading) {
            return new SourceResult($source->getLabel(), SourceStatus::Fresh, $outcome);
        }

        // Ni coordonnées ni URL dans le journal : le message d'une exception du client HTTP les contient.
        $this->logger->warning('Source météo en panne : {source} ({reason})', ['source' => $source->getKey(), 'reason' => $outcome->reason]);

        $last = $this->lastReadings->find($source->getKey(), $city);

        return null === $last
            ? new SourceResult($source->getLabel(), SourceStatus::Unavailable, null)
            : new SourceResult($source->getLabel(), SourceStatus::Stale, $last);
    }

    private function forget(string $sourceKey, City $city): void
    {
        try {
            $this->httpCache->invalidateTags([CacheTag::for($sourceKey, $city)]);
        } catch (\LogicException $e) {
            throw $e;
        } catch (\Exception $e) {
            $this->logger->warning('Cache HTTP non invalidé : {source}', ['source' => $sourceKey, 'exception' => $e::class]);
        }
    }

    private static function elapsed(int $startedAt): float
    {
        return (hrtime(true) - $startedAt) / 1e9;
    }
}
