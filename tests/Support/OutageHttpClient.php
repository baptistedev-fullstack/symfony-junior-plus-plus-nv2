<?php

namespace App\Tests\Support;

use Symfony\Component\HttpClient\DecoratorTrait;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\Response\ResponseStream;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

/**
 * Coupe une source dans un test rejoué : les appels vers son hôte reçoivent la réponse imposée, sans toucher l'enregistrement.
 *
 * Garde aussi la liste des appels reçus. À remettre à zéro dans tearDown() avec forgetCuts() : le nom reset() est celui du service, que le noyau appelle entre deux requêtes.
 */
final class OutageHttpClient implements HttpClientInterface
{
    use DecoratorTrait;

    /** @var array<string, callable> */
    private static array $cuts = [];

    /** @var list<string> */
    private static array $requests = [];

    /**
     * Les appels reçus depuis le dernier forgetCuts(), sous la forme « GET https://… », qu'ils soient rejoués, coupés ou réels :
     * un test s'en sert pour prouver qu'un code n'appelle la source qu'une fois.
     *
     * @return list<string>
     */
    public static function requests(): array
    {
        return self::$requests;
    }

    /**
     * @param callable(string, string, array<mixed>): ResponseInterface $response fabrique de la réponse, comme celle de MockHttpClient
     */
    public static function cut(string $host, callable $response): void
    {
        self::$cuts[$host] = $response;
    }

    public static function forgetCuts(): void
    {
        self::$cuts = [];
        self::$requests = [];
    }

    /**
     * @param array<string, mixed> $options
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        self::$requests[] = $method.' '.$url;

        $host = parse_url($url, PHP_URL_HOST);

        if (is_string($host) && isset(self::$cuts[$host])) {
            return (new MockHttpClient(self::$cuts[$host]))->request($method, $url, $options);
        }

        return $this->client->request($method, $url, $options);
    }

    public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
    {
        if ($responses instanceof ResponseInterface) {
            $responses = [$responses];
        }

        $cut = $real = [];
        foreach ($responses as $response) {
            if ($response instanceof MockResponse) {
                $cut[] = $response;
            } else {
                $real[] = $response;
            }
        }

        return new ResponseStream((function () use ($cut, $real, $timeout) {
            if ([] !== $cut) {
                yield from (new MockHttpClient())->stream($cut, $timeout);
            }
            if ([] !== $real) {
                yield from $this->client->stream($real, $timeout);
            }
        })());
    }
}
