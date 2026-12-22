<?php

namespace App\Weather;

use App\City\City;
use App\Weather\Source\WeatherSource;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\AsyncResponse;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Symfony\Contracts\Cache\TagAwareCacheInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Interroge les sources en parallèle et remplace une source en panne par son dernier relevé valable.
 */
final class WeatherComparator
{
    /**
     * Échéance commune, depuis le départ des requêtes : la page doit répondre en moins de 4 s.
     * Le client HTTP ne relance une requête (500, 429 et son « Retry-After ») que lorsqu'on lit sa réponse :
     * lues l'une après l'autre, les nouvelles tentatives s'additionneraient bien au-delà de « max_duration ».
     */
    private const float DEADLINE_SECONDS = 3.5;

    /** Durée d'écoute d'une réponse à chaque tour : les trois sont écoutées à tour de rôle, sans boucle active. */
    private const float LISTEN_SECONDS = 0.05;

    private ?RetryableHttpClient $streamer = null;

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
     * Une source qui n'a pas fini à l'échéance commune est annulée et comptée en panne ; les autres ne l'attendent pas.
     * Une LogicException (le garde-fou réseau des tests, une erreur de programmation) passe, lui, au travers.
     */
    public function compare(City $city): Comparison
    {
        /** @var array<int, ResponseInterface|ExceptionInterface> $started la réponse de chaque source, ou l'exception de son départ */
        $started = [];
        try {
            $startedAt = hrtime(true);
            // Toutes les requêtes partent avant la première lecture.
            foreach ($this->sources as $index => $source) {
                try {
                    $started[$index] = $source->request($city);
                } catch (ExceptionInterface $e) {
                    $started[$index] = $e;
                }
            }

            $this->await($started, $startedAt);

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

        if ($started instanceof ResponseInterface && true === $started->getInfo('canceled')) {
            $reason = 'échéance dépassée';
        } elseif ($started instanceof ResponseInterface) {
            try {
                // Lu avec getContent() : un code d'erreur lève ici, et ne reste pas à signaler à la destruction de la réponse.
                $reading = $source->parse($started->getContent());
                if ($this->lastReadings->isTooOld($reading)) {
                    throw new UnreadableResponse('Le relevé a plus de 6 h.');
                }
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
        } catch (\LogicException $e) {
            throw $e;
        } catch (\Exception $e) {
            $this->logger->warning('Cache HTTP non invalidé : {source}', ['source' => $sourceKey, 'exception' => $e::class]);
        }
    }

    /**
     * Écoute les réponses à tour de rôle jusqu'à ce qu'elles soient toutes finies ou que l'échéance passe,
     * puis annule celles qui ne sont pas arrivées. Une réponse finie, en succès comme en erreur, se lit ensuite sans attendre.
     *
     * @param array<int, ResponseInterface|ExceptionInterface> $started
     */
    private function await(array $started, int $startedAt): void
    {
        // Une réponse qui n'est pas asynchrone (un relevé resservi par le cache HTTP) est déjà complète : rien à attendre.
        $pending = array_filter($started, static fn ($r) => $r instanceof AsyncResponse);
        $deadline = $startedAt + (int) (self::DEADLINE_SECONDS * 1e9);

        while ([] !== $pending && hrtime(true) < $deadline) {
            foreach ($pending as $index => $response) {
                try {
                    // Un seul client à la fois : AsyncResponse::stream() refuse de mélanger les clients de plusieurs sources.
                    foreach ($this->streamer()->stream($response, self::LISTEN_SECONDS) as $chunk) {
                        if ($chunk->isTimeout()) {
                            break;
                        }
                        if ($chunk->isLast() || hrtime(true) >= $deadline) {
                            unset($pending[$index]);
                            break;
                        }
                    }
                } catch (ExceptionInterface) {
                    // Terminée en erreur de transport : la lecture la signalera.
                    unset($pending[$index]);
                }
            }
        }

        foreach ($pending as $response) {
            $response->cancel();
        }
    }

    /**
     * AsyncResponse::stream() est statique et lit le client de chaque réponse : le client qui l'appelle n'est qu'un passe-plat.
     */
    private function streamer(): RetryableHttpClient
    {
        return $this->streamer ??= new RetryableHttpClient(new MockHttpClient());
    }
}
