<?php declare(strict_types=1);

namespace Budgetcontrol\Stats\Domain\Repository;

use Budgetcontrol\Stats\Domain\ValueObjects\ExpenseReportPeriod;
use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Database\Query\Builder;

/**
 * Aggregate queries for the full PDF report (expenses, debit, incoming and saving).
 * Three queries per report, no per-month or per-category round trips.
 * The currency is exposed as its ISO code (currencies.label) and symbol (currencies.icon).
 * Amounts are normalized to positive values: expenses/saving use -amount (only amount < 0),
 * incoming uses amount (only amount > 0), debit uses ABS(amount).
 */
final class ExpenseReportRepository extends StatsRepository
{
    public const TYPES = ['expenses', 'debit', 'incoming', 'saving'];

    private const AMOUNT = "CASE WHEN e.type IN ('expenses', 'saving') THEN -e.amount "
        . "WHEN e.type = 'debit' THEN ABS(e.amount) ELSE e.amount END";

    /** Current period buckets plus bucket -1 for the comparable previous period. */
    public function periodTotals(ExpenseReportPeriod $period): array
    {
        $start = $period->start->toDateTimeString();
        $cases = ['WHEN e.date_time < ? THEN -1'];
        $bindings = [$start];
        foreach ($period->bucketEnds as $index => $end) {
            $cases[] = "WHEN e.date_time < ? THEN $index";
            $bindings[] = $end->toDateTimeString();
        }
        $case = 'CASE ' . implode(' ', $cases) . ' END';

        return $this->baseQuery()
            ->leftJoin('sub_categories as category', 'category.id', '=', 'e.category_id')
            ->leftJoin('currencies as currency', 'currency.id', '=', 'e.currency_id')
            ->where('e.date_time', '>=', $period->previousStart->toDateTimeString())
            ->where('e.date_time', '<', $period->end->toDateTimeString())
            ->where(fn ($query) => $query->where('e.date_time', '<', $period->previousEnd->toDateTimeString())
                ->orWhere('e.date_time', '>=', $start))
            ->select('e.type', 'e.currency_id', 'currency.label as currency', 'currency.icon as currency_symbol')
            ->addSelect('category.id as category_id', 'category.name as category', 'category.slug as category_slug')
            ->selectRaw("$case AS bucket, SUM(" . self::AMOUNT . ") AS total", $bindings)
            ->groupBy('e.type', 'e.currency_id', 'currency.label', 'currency.icon', 'category.id', 'category.name', 'category.slug', 'bucket')
            ->orderBy('e.currency_id')->orderBy('e.type')->get()->all();
    }

    /** Twelve month buckets (0 = January) of the selected year, future months stay empty. */
    public function yearTotals(ExpenseReportPeriod $period): array
    {
        $cases = [];
        $bindings = [];
        foreach ($period->yearBucketEnds as $index => $end) {
            $cases[] = "WHEN e.date_time < ? THEN $index";
            $bindings[] = $end->toDateTimeString();
        }
        $case = 'CASE ' . implode(' ', $cases) . ' END';

        return $this->baseQuery()
            ->leftJoin('sub_categories as category', 'category.id', '=', 'e.category_id')
            ->leftJoin('currencies as currency', 'currency.id', '=', 'e.currency_id')
            ->where('e.date_time', '>=', $period->yearStart->toDateTimeString())
            ->where('e.date_time', '<', $period->yearEnd->toDateTimeString())
            ->select('e.type', 'e.currency_id', 'currency.label as currency', 'currency.icon as currency_symbol')
            ->addSelect('category.id as category_id', 'category.name as category', 'category.slug as category_slug')
            ->selectRaw("$case AS bucket, SUM(" . self::AMOUNT . ") AS total", $bindings)
            ->groupBy('e.type', 'e.currency_id', 'currency.label', 'currency.icon', 'category.id', 'category.name', 'category.slug', 'bucket')
            ->orderBy('e.currency_id')->orderBy('e.type')->get()->all();
    }

    /**
     * Label totals of the current period (bucket 0) and of the comparable previous period
     * (bucket -1); an entry counts once per attached label.
     */
    public function labelTotals(ExpenseReportPeriod $period): array
    {
        $start = $period->start->toDateTimeString();

        return $this->baseQuery()
            ->join('entry_labels as el', 'el.entry_id', '=', 'e.id')
            ->join('labels as l', 'l.id', '=', 'el.labels_id')
            ->leftJoin('currencies as currency', 'currency.id', '=', 'e.currency_id')
            ->whereNull('l.deleted_at')
            ->where('l.archive', false)
            ->where('l.workspace_id', $this->wsId)
            ->where('e.date_time', '>=', $period->previousStart->toDateTimeString())
            ->where('e.date_time', '<', $period->end->toDateTimeString())
            ->where(fn ($query) => $query->where('e.date_time', '<', $period->previousEnd->toDateTimeString())
                ->orWhere('e.date_time', '>=', $start))
            ->select('e.type', 'e.currency_id', 'currency.label as currency', 'currency.icon as currency_symbol', 'l.id as label_id', 'l.name as label')
            ->selectRaw('CASE WHEN e.date_time < ? THEN -1 ELSE 0 END AS bucket, SUM(' . self::AMOUNT . ') AS total', [$start])
            ->groupBy('e.type', 'e.currency_id', 'currency.label', 'currency.icon', 'l.id', 'l.name', 'bucket')
            ->orderBy('e.currency_id')->orderBy('e.type')->get()->all();
    }

    /** Shared filters: workspace, settled entries, included stats, supported types and signs. */
    private function baseQuery(): Builder
    {
        return DB::table('entries as e')
            ->where('e.workspace_id', $this->wsId)
            ->where('e.confirmed', true)
            ->where('e.planned', false)
            ->where('e.exclude_from_stats', false)
            ->whereNull('e.deleted_at')
            ->where(function ($query): void {
                $query->where(fn ($inner) => $inner->whereIn('e.type', ['expenses', 'saving'])->where('e.amount', '<', 0))
                    ->orWhere(fn ($inner) => $inner->where('e.type', 'incoming')->where('e.amount', '>', 0))
                    ->orWhere('e.type', 'debit');
            });
    }
}
