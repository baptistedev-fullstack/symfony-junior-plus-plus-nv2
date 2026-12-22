<?php

namespace App\Tests\City;

use App\City\City;
use App\City\CityDirectory;
use App\City\CityDirectoryUnavailable;
use App\Tests\Support\OutageHttpClient;
use Symfony\Bridge\PhpUnit\Attribute\UseRecord;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\Response\MockResponse;

final class CityDirectoryTest extends KernelTestCase
{
    protected function tearDown(): void
    {
        OutageHttpClient::reset();

        parent::tearDown();
    }

    #[UseRecord]
    public function testSearchReturnsHomonyms(): void
    {
        $cities = $this->directory()->search('Saint-Denis');

        self::assertGreaterThan(1, count($cities));

        $reunion = array_values(array_filter($cities, static fn (City $city): bool => 935264 === $city->id));
        self::assertCount(1, $reunion);
        self::assertSame('Indian/Reunion', $reunion[0]->timezone);
        self::assertSame('Réunion', $reunion[0]->region);
    }

    #[UseRecord]
    public function testUnknownNameGivesAnEmptyList(): void
    {
        self::assertSame([], $this->directory()->search('xqzzyx'));
    }

    public function testShortNameMakesNoRequest(): void
    {
        // Sans #[UseRecord] : le garde-fou refuserait le moindre appel.
        self::assertSame([], $this->directory()->search('a'));
        self::assertSame([], $this->directory()->search('  '));
        self::assertSame([], $this->directory()->search(' b '));
        self::assertSame([], OutageHttpClient::requests());
    }

    #[UseRecord]
    public function testSameCityWrittenDifferentlyIsFetchedOnce(): void
    {
        $first = $this->directory()->search('Lyon');
        $second = $this->directory()->search('  LYON ');

        self::assertNotSame([], $first);
        self::assertEquals($first, $second);
        self::assertSame(
            ['GET https://geocoding-api.open-meteo.com/v1/search?name=lyon&count=5&language=fr'],
            OutageHttpClient::requests(),
        );
    }

    #[UseRecord]
    public function testGetReturnsACity(): void
    {
        $city = $this->directory()->get(2996944);

        self::assertInstanceOf(City::class, $city);
        self::assertSame(2996944, $city->id);
        self::assertSame('Lyon', $city->name);
        self::assertSame('Europe/Paris', $city->timezone);
    }

    #[UseRecord]
    public function testUnknownIdReturnsNull(): void
    {
        self::assertNull($this->directory()->get(1));
    }

    #[UseRecord('CityDirectoryTest/testSameCityWrittenDifferentlyIsFetchedOnce.har')]
    public function testOutageThrowsAndIsNotCached(): void
    {
        OutageHttpClient::cut('geocoding-api.open-meteo.com', static fn (): MockResponse => new MockResponse('', ['error' => 'panne']));

        try {
            $this->directory()->search('Lyon');
            self::fail('Le géocodage coupé doit lever CityDirectoryUnavailable.');
        } catch (CityDirectoryUnavailable) {
        }

        OutageHttpClient::reset();

        self::assertNotSame([], $this->directory()->search('Lyon'));
    }

    private function directory(): CityDirectory
    {
        $directory = self::getContainer()->get('test.city_directory');
        self::assertInstanceOf(CityDirectory::class, $directory);

        return $directory;
    }
}
