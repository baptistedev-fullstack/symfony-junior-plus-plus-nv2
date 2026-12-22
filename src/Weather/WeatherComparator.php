<?php

namespace App\Weather;

use App\City\City;
use App\Weather\Source\WeatherSource;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\TagAwareCacheInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Interroge les sources en parallèle et remplace une source en panne par son dernier relevé valable.
 */
final readonly class WeatherComparator
{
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
     * Un LogicException (le garde-fou réseau des tests, une erreur de programmation) passe, lui, au travers.
     */
    public function compare(City $city): Comparison
    {
        /** @var array<int, ResponseInterface|ExceptionInterface> $started la réponse de chaque source, ou l'exception de son départ */
        $started = [];
        try {
            // Toutes les requêtes partent avant la première lecture : « max_duration » borne alors le total, pas chaque source.
            foreach ($this->sources as $index => $source) {
                try {
                    $started[$index] = $source->request($city);
                } catch (ExceptionInterface $e) {
                    $started[$index] = $e;
                }
            }

            $results = [];
            foreach ($this->sources as $index => $source) {
                $results[] = $this->resultOf($source, $city, $started[$index]);
            }

            return new Comparison($results);
        } finally {
            // Une réponse laissée sans lecture (une autre source a levé une exception) ne doit pas échouer plus tard, à sa destruction.
            foreach ($started as $response) {
                if ($response instanceof ResponseInterface) {
                    $response->cancel();
                }
            }
        }
    }

    private function resultOf(WeatherSource $source, City $city, ResponseInterface|ExceptionInterface $started): SourceResult
    {
        $key = $source->getKey();

        if ($started instanceof ResponseInterface) {
            try {
                // Lu avec getContent() : un code d'erreur lève ici, et ne reste pas à signaler à la destruction de la réponse.
                $reading = $source->parse($started->getContent());
                $this->lastReadings->save($key, $city, $reading);

                return new SourceResult($source->getLabel(), SourceStatus::Fresh, $reading);
            } catch (HttpExceptionInterface $e) {
                // Une erreur 4xx/5xx qui porte « Expires » ou « max-age » peut avoir été gardée : la source rétablie serait ignorée.
                $this->forget($key, $city);
                $reason = 'HTTP '.$e->getResponse()->getStatusCode();
            } catch (UnreadableResponse $e) {
                // Un 200 illisible a été gardé lui aussi.
                $this->forget($key, $city);
                $reason = $e->getMessage();
            } catch (ExceptionInterface $e) {
                $reason = $e::class;
            }
        } else {
            $reason = $started::class;
        }

        // Ni coordonnées ni URL dans le journal : le message d'une exception du client HTTP les contient.
        $this->logger->warning('Source météo en panne : {source} ({reason})', ['source' => $key, 'reason' => $reason]);

        $last = $this->lastReadings->find($key, $city);

        return null === $last
            ? new SourceResult($source->getLabel(), SourceStatus::Unavailable, null)
            : new SourceResult($source->getLabel(), SourceStatus::Stale, $last);
    }

    private function forget(string $sourceKey, City $city): void
    {
        try {
            $this->httpCache->invalidateTags([CacheTag::for($sourceKey, $city)]);
        } catch (\Exception $e) {
            $this->logger->warning('Cache HTTP non invalidé : {source}', ['source' => $sourceKey, 'exception' => $e::class]);
        }
    }
}
