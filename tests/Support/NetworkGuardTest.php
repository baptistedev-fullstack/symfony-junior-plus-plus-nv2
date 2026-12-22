<?php

namespace App\Tests\Support;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class NetworkGuardTest extends KernelTestCase
{
    protected function tearDown(): void
    {
        OutageHttpClient::forgetCuts();

        parent::tearDown();
    }

    public function testAnUnrecordedCallIsRefused(): void
    {
        // La suite peut tourner avec SYMFONY_HTTP_RECORDER=missing pour enregistrer : ici, on veut le cas ordinaire.
        $previous = [$_SERVER['SYMFONY_HTTP_RECORDER'] ?? null, getenv('SYMFONY_HTTP_RECORDER')];
        unset($_SERVER['SYMFONY_HTTP_RECORDER']);
        putenv('SYMFONY_HTTP_RECORDER');

        try {
            /** @var HttpClientInterface $client */
            $client = self::getContainer()->get('test.geocoding.client');

            $this->expectException(\LogicException::class);
            $this->expectExceptionMessage('Appel réseau interdit en test : GET https://geocoding-api.open-meteo.com/v1/search');

            $client->request('GET', '/v1/search?name=Lyon');
        } finally {
            if (null !== $previous[0]) {
                $_SERVER['SYMFONY_HTTP_RECORDER'] = $previous[0];
            }
            if (false !== $previous[1]) {
                putenv('SYMFONY_HTTP_RECORDER='.$previous[1]);
            }
        }
    }

    public function testOnlyTheLocalLoopbackIsAllowed(): void
    {
        $previous = [$_SERVER['SYMFONY_HTTP_RECORDER'] ?? null, getenv('SYMFONY_HTTP_RECORDER')];
        unset($_SERVER['SYMFONY_HTTP_RECORDER']);
        putenv('SYMFONY_HTTP_RECORDER');

        try {
            $guard = new NetworkGuardHttpClient(new MockHttpClient(new MockResponse('ok')));

            self::assertSame('ok', $guard->request('GET', 'http://127.0.0.1:8123/v1/forecast')->getContent());

            foreach (['https://api.open-meteo.com/v1/forecast', 'http://localhost:8123/', 'http://127.0.0.1.example.com/', 'http://[::1]:8123/', 'http://example.com/127.0.0.1', 'http://127.0.0.2/'] as $url) {
                try {
                    $guard->request('GET', $url);
                    self::fail('Appel réseau accepté : '.$url);
                } catch (\LogicException $e) {
                    self::assertStringContainsString('Appel réseau interdit en test', $e->getMessage());
                }
            }
        } finally {
            if (null !== $previous[0]) {
                $_SERVER['SYMFONY_HTTP_RECORDER'] = $previous[0];
            }
            if (false !== $previous[1]) {
                putenv('SYMFONY_HTTP_RECORDER='.$previous[1]);
            }
        }
    }
}
