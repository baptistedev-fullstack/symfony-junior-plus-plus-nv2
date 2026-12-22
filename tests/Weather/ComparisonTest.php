<?php

namespace App\Tests\Weather;

use App\Weather\Comparison;
use App\Weather\Reading;
use App\Weather\SourceResult;
use App\Weather\SourceStatus;
use PHPUnit\Framework\TestCase;

final class ComparisonTest extends TestCase
{
    public function testGapIgnoresStaleReadings(): void
    {
        $comparison = new Comparison([
            $this->resultOf(SourceStatus::Fresh, 7.0),
            $this->resultOf(SourceStatus::Fresh, 8.5),
            $this->resultOf(SourceStatus::Stale, 20.0),
        ]);

        self::assertSame(1.5, $comparison->temperatureGap());
    }

    public function testGapNeedsTwoFreshReadings(): void
    {
        self::assertNull((new Comparison([]))->temperatureGap());
        self::assertNull((new Comparison([$this->resultOf(SourceStatus::Fresh, 7.0)]))->temperatureGap());
        self::assertNull((new Comparison([
            $this->resultOf(SourceStatus::Fresh, 7.0),
            $this->resultOf(SourceStatus::Stale, 20.0),
            $this->resultOf(SourceStatus::Unavailable, null),
        ]))->temperatureGap());
    }

    public function testGapUsesTheHighestAndTheLowest(): void
    {
        $comparison = new Comparison([
            $this->resultOf(SourceStatus::Fresh, -2.0),
            $this->resultOf(SourceStatus::Fresh, 3.0),
            $this->resultOf(SourceStatus::Fresh, 1.0),
        ]);

        self::assertSame(5.0, $comparison->temperatureGap());
    }

    public function testAnUnavailableSourceCannotCarryAReading(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->resultOf(SourceStatus::Unavailable, 5.0);
    }

    public function testAReadingIsRequiredUnlessUnavailable(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->resultOf(SourceStatus::Stale, null);
    }

    private function resultOf(SourceStatus $status, ?float $temperature): SourceResult
    {
        $reading = null === $temperature ? null : new Reading($temperature, 50, 10.0, new \DateTimeImmutable('2026-12-22 10:00 UTC'));

        return new SourceResult('Source', $status, $reading);
    }
}
