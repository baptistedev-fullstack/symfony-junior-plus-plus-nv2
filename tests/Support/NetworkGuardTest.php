<?php

namespace App\Tests\Support;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class NetworkGuardTest extends KernelTestCase
{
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
}
