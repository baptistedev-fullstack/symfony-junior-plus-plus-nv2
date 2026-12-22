<?php

namespace App\Tests\Support;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Pages météo : le quota du limiteur est vidé avant chaque test, et les sources coupées sont rétablies après.
 */
abstract class WeatherWebTestCase extends WebTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Le limiteur de test est sur disque (voir config/packages/cache.yaml) : sans cela, un test hériterait du quota du précédent.
        static::getContainer()->get('test.rate_limiter_cache')->clear();
        static::ensureKernelShutdown();
    }

    protected function tearDown(): void
    {
        OutageHttpClient::forgetCuts();

        parent::tearDown();
    }
}
