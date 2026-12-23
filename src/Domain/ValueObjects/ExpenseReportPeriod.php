<?php declare(strict_types=1);

namespace Budgetcontrol\Stats\Domain\ValueObjects;

use Carbon\CarbonImmutable;
use DateTimeZone;
use InvalidArgumentException;

final class ExpenseReportPeriod
{
    public readonly bool $monthly;
    public readonly CarbonImmutable $start;
    public readonly CarbonImmutable $end;
    public readonly CarbonImmutable $previousStart;
    public readonly CarbonImmutable $previousEnd;
    /** @var list<CarbonImmutable> */
    public readonly array $bucketEnds;
    /** Current cutoff in civil UTC, shared by the period and the year chart. */
    public readonly CarbonImmutable $now;
    public readonly int $year;
    public readonly CarbonImmutable $yearStart;
    public readonly CarbonImmutable $yearEnd;
    /** @var list<CarbonImmutable> Twelve month ends of the selected year, clamped to the cutoff. */
    public readonly array $yearBucketEnds;

    public function __construct(public readonly string $period, string $timezone)
    {
        if (!preg_match('/\A[1-9][0-9]{3}(?:-(?:0[1-9]|1[0-2]))?\z/', $period)
            || (int) substr($period, 0, 4) < 1001
            || !in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            throw new InvalidArgumentException('Provide a year or month and a valid timezone');
        }

        $this->monthly = strlen($period) === 7;
        // Entries store civil dates without an offset. Only the current cutoff needs the device timezone.
        $now = CarbonImmutable::parse(CarbonImmutable::now($timezone)->toDateTimeString(), 'UTC');
        $this->now = $now;
        $this->start = CarbonImmutable::parse($period . ($this->monthly ? '-01' : '-01-01'), 'UTC');
        if ($this->start->gt($now)) {
            throw new InvalidArgumentException('The report period has not started');
        }

        $periodEnd = $this->monthly ? $this->start->addMonth() : $this->start->addYear();
        $this->end = $periodEnd->min($now);
        $this->previousStart = $this->monthly ? $this->start->subMonth() : $this->start->subYear();
        $this->previousEnd = $this->end->eq($periodEnd) ? $this->start : (
            $this->monthly ? $this->end->subMonthNoOverflow() : $this->end->subYearNoOverflow()
        );

        $bucketEnds = [];
        for ($date = $this->start; $date->lt($this->end); $date = $next) {
            $next = $this->monthly ? $date->startOfWeek(CarbonImmutable::MONDAY)->addWeek() : $date->addMonth();
            $bucketEnds[] = $next->min($this->end);
        }
        $this->bucketEnds = $bucketEnds;

        // The combined annual chart always covers the whole selected year (the year of the month
        // for monthly reports); months after the cutoff stay empty because the range is clamped.
        $this->year = (int) substr($period, 0, 4);
        $this->yearStart = CarbonImmutable::parse($this->year . '-01-01', 'UTC');
        $this->yearEnd = $this->yearStart->addYear()->min($now);
        $yearBucketEnds = [];
        for ($month = 1; $month <= 12; $month++) {
            $yearBucketEnds[] = $this->yearStart->addMonths($month)->min($this->yearEnd);
        }
        $this->yearBucketEnds = $yearBucketEnds;
    }

    public function labels(string $locale): array
    {
        $labels = [];
        $start = $this->start;
        foreach ($this->bucketEnds as $end) {
            $lastDay = $end->subSecond()->day;
            $labels[] = $this->monthly
                ? ($start->day === $lastDay ? (string) $lastDay : "$start->day-$lastDay")
                : $start->locale($locale)->isoFormat('MMM');
            $start = $end;
        }
        return $labels;
    }

    /** Short localized month labels (January to December) of the selected year. */
    public function monthLabels(string $locale): array
    {
        $locale = in_array($locale, ['it', 'en', 'de', 'es', 'fr'], true) ? $locale : 'en';
        $labels = [];
        for ($month = 0; $month < 12; $month++) {
            $labels[] = $this->yearStart->addMonths($month)->locale($locale)->isoFormat('MMM');
        }
        return $labels;
    }
}
