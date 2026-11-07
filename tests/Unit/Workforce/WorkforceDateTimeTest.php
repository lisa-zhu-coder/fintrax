<?php

namespace Tests\Unit\Workforce;

use App\Support\Workforce\WorkforceDateTime;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class WorkforceDateTimeTest extends TestCase
{
    public function test_madrid_winter_1553_stores_and_displays_correctly(): void
    {
        // 7/11/2026 Europe/Madrid = UTC+1 → 15:53 local = 14:53 UTC
        $utc = CarbonImmutable::parse('2026-11-07T14:53:37Z');
        $this->assertSame('14:53', $utc->format('H:i'));
        $this->assertSame('15:53', WorkforceDateTime::formatLocal($utc, 'H:i', 'Europe/Madrid'));
        $this->assertSame('2026-11-07T14:53:37Z', WorkforceDateTime::toIsoUtc($utc));
    }

    public function test_naive_utc_string_is_not_shown_as_local_without_conversion(): void
    {
        // Simula lectura Eloquent: naive UTC en BD
        $raw = '2026-11-07 14:53:37';
        $this->assertSame('15:53', WorkforceDateTime::formatLocal($raw, 'H:i', 'Europe/Madrid'));
        // Bug histórico: format() sin timezone mostraría 14:53
        $this->assertNotSame('14:53', WorkforceDateTime::formatLocal($raw, 'H:i', 'Europe/Madrid'));
    }

    public function test_summer_time_utc_plus_two(): void
    {
        // 15/07/2026 Madrid UTC+2 → 15:53 local = 13:53 UTC
        $utc = '2026-07-15T13:53:00Z';
        $this->assertSame('15:53', WorkforceDateTime::formatLocal($utc, 'H:i', 'Europe/Madrid'));
    }

    public function test_march_dst_spring_forward(): void
    {
        // 2026-03-29 02:00 → 03:00 en España; 01:30 UTC = 02:30 CET antes del cambio
        // Tras el cambio, 01:30 UTC = 03:30 CEST
        $before = WorkforceDateTime::formatLocal('2026-03-29T00:30:00Z', 'H:i', 'Europe/Madrid');
        $after = WorkforceDateTime::formatLocal('2026-03-29T01:30:00Z', 'H:i', 'Europe/Madrid');
        $this->assertSame('01:30', $before);
        $this->assertSame('03:30', $after);
    }

    public function test_october_dst_fall_back_repeated_hour(): void
    {
        // 2026-10-25: a las 03:00 vuelve a 02:00. Ambos instantes UTC distintos.
        $first = WorkforceDateTime::formatLocal('2026-10-25T00:30:00Z', 'Y-m-d H:i P', 'Europe/Madrid');
        $second = WorkforceDateTime::formatLocal('2026-10-25T01:30:00Z', 'Y-m-d H:i P', 'Europe/Madrid');
        $this->assertStringContainsString('02:30', $first);
        $this->assertStringContainsString('02:30', $second);
        $this->assertNotSame($first, $second);
    }

    public function test_civil_planned_overnight_label(): void
    {
        $label = WorkforceDateTime::formatCivilInterval(
            '2026-11-07 15:50:00',
            '2026-11-08 15:05:00',
            'Europe/Madrid'
        );
        $this->assertSame('15:50–15:05 (+1d)', $label);
    }

    public function test_proposal_civil_converts_to_utc_in_winter(): void
    {
        $utc = WorkforceDateTime::proposalToUtc('2026-11-07T15:53:00', 'Europe/Madrid');
        $this->assertNotNull($utc);
        $this->assertSame('14:53', $utc->format('H:i'));
    }

    public function test_midnight_crossing_local_interval(): void
    {
        $label = WorkforceDateTime::formatLocalInterval(
            '2026-11-07T22:00:00Z',
            '2026-11-08T02:00:00Z',
            'Europe/Madrid'
        );
        $this->assertSame('23:00–03:00 (+1d)', $label);
    }
}
