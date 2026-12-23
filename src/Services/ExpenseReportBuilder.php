<?php declare(strict_types=1);

namespace Budgetcontrol\Stats\Services;

use Budgetcontrol\Stats\Domain\Repository\ExpenseReportRepository;
use Budgetcontrol\Stats\Domain\ValueObjects\ExpenseReportPeriod;

/**
 * Shapes the aggregate report rows into a per-currency structure ready for the PDF:
 * KPIs per type, 12-month series, period buckets, categories with previous-period
 * comparison, labels with previous-period comparison and the category x month matrix.
 * Category names are localized by slug; currencies carry their ISO code and symbol.
 */
final class ExpenseReportBuilder
{
    /** Types with a full detail section in the PDF; saving only feeds KPIs and the annual chart. */
    public const DETAIL_TYPES = ['expenses', 'debit', 'incoming'];

    public function build(ExpenseReportPeriod $period, array $periodRows, array $yearRows, array $labelRows, string $locale = 'en'): array
    {
        $copy = ExpenseReportCopy::get($locale);
        $bucketCount = count($period->bucketEnds);
        $currencies = [];

        foreach ($periodRows as $row) {
            $currency = &$this->currency($currencies, $row, $bucketCount);
            $type = $row->type;
            $total = (float) $row->total;
            $key = (int) ($row->category_id ?? 0);
            $currency['types'][$type]['categories'][$key] ??= [
                'id' => $row->category_id !== null ? (int) $row->category_id : null,
                'label' => $this->categoryName($row, $locale, $copy['uncategorized']),
                'amount' => 0.0,
                'previous' => 0.0,
            ];
            if ((int) $row->bucket === -1) {
                $currency['types'][$type]['previous'] += $total;
                $currency['types'][$type]['categories'][$key]['previous'] += $total;
            } else {
                $bucket = (int) $row->bucket;
                $currency['types'][$type]['total'] += $total;
                $currency['types'][$type]['buckets'][$bucket] += $total;
                $currency['types'][$type]['categories'][$key]['amount'] += $total;
            }
            unset($currency);
        }

        foreach ($yearRows as $row) {
            $currency = &$this->currency($currencies, $row, $bucketCount);
            $type = $row->type;
            $total = (float) $row->total;
            $bucket = (int) $row->bucket;
            $key = (int) ($row->category_id ?? 0);
            $currency['year'][$type][$bucket] += $total;
            $currency['matrix'][$type][$key] ??= [
                'label' => $this->categoryName($row, $locale, $copy['uncategorized']),
                'months' => array_fill(0, 12, 0.0),
                'total' => 0.0,
            ];
            $currency['matrix'][$type][$key]['months'][$bucket] += $total;
            unset($currency);
        }

        foreach ($labelRows as $row) {
            $currency = &$this->currency($currencies, $row, $bucketCount);
            $type = $row->type;
            $id = (int) $row->label_id;
            $currency['labels'][$type][$id] ??= ['label' => (string) $row->label, 'amount' => 0.0, 'previous' => 0.0];
            // Rows without a bucket (current period only) keep counting as the current period.
            $key = (int) ($row->bucket ?? 0) === -1 ? 'previous' : 'amount';
            $currency['labels'][$type][$id][$key] += (float) $row->total;
            unset($currency);
        }

        foreach ($currencies as &$currency) {
            foreach (ExpenseReportRepository::TYPES as $type) {
                $data = &$currency['types'][$type];
                $data['change'] = $this->percentChange($data['total'], $data['previous']);
                foreach ($data['categories'] as &$category) {
                    $category['change'] = $this->percentChange($category['amount'], $category['previous']);
                    $category['share'] = $data['total'] > 0 ? $category['amount'] / $data['total'] : 0.0;
                }
                unset($category);
                usort($data['categories'], static fn (array $a, array $b) => $b['amount'] <=> $a['amount'] ?: strcmp($a['label'], $b['label']));
                $data['categories'] = array_values($data['categories']);
                unset($data);

                $labelTotal = array_sum(array_column($currency['labels'][$type], 'amount'));
                foreach ($currency['labels'][$type] as &$label) {
                    $label['change'] = $this->percentChange($label['amount'], $label['previous']);
                    // Share of the labelled amounts: an entry counts once per attached label.
                    $label['share'] = $labelTotal > 0 ? $label['amount'] / $labelTotal : 0.0;
                }
                unset($label);
                usort($currency['labels'][$type], static fn (array $a, array $b) => $b['amount'] <=> $a['amount'] ?: strcmp($a['label'], $b['label']));
                $currency['labels'][$type] = array_values($currency['labels'][$type]);

                foreach ($currency['matrix'][$type] as &$row) {
                    $row['total'] = array_sum($row['months']);
                }
                unset($row);
                usort($currency['matrix'][$type], static fn (array $a, array $b) => $b['total'] <=> $a['total'] ?: strcmp($a['label'], $b['label']));
                $currency['matrix'][$type] = array_values($currency['matrix'][$type]);
            }
        }
        unset($currency);

        ksort($currencies);
        return array_values($currencies);
    }

    /** Lazily initializes the per-currency skeleton and returns a reference to it. */
    private function &currency(array &$currencies, object $row, int $bucketCount): array
    {
        $id = (int) $row->currency_id;
        if (!isset($currencies[$id])) {
            $types = [];
            $year = [];
            $labels = [];
            $matrix = [];
            foreach (ExpenseReportRepository::TYPES as $type) {
                $types[$type] = [
                    'total' => 0.0,
                    'previous' => 0.0,
                    'change' => 0.0,
                    'buckets' => array_fill(0, $bucketCount, 0.0),
                    'categories' => [],
                ];
                $year[$type] = array_fill(0, 12, 0.0);
                $labels[$type] = [];
                $matrix[$type] = [];
            }
            $code = strtoupper(trim((string) ($row->currency ?? '')));
            $code = $code !== '' ? $code : (string) $id;
            $symbol = trim((string) ($row->currency_symbol ?? ''));
            $currencies[$id] = [
                'currency' => $code,
                'symbol' => $symbol !== '' ? $symbol : $code,
                'types' => $types,
                'year' => $year,
                'labels' => $labels,
                'matrix' => $matrix,
            ];
        }
        return $currencies[$id];
    }

    private function categoryName(object $row, string $locale, string $uncategorized): string
    {
        if (($row->category_id ?? null) === null) {
            return $uncategorized;
        }
        return ExpenseReportCategoryCopy::name($locale, $row->category_slug ?? null, $row->category ?? null, $uncategorized);
    }

    /** prev > 0 => (cur - prev) / prev * 100; prev = 0 => cur > 0 ? 100 : 0. */
    private function percentChange(float $current, float $previous): float
    {
        if ($previous > 0.0) {
            return ($current - $previous) / $previous * 100;
        }
        return $current > 0.0 ? 100.0 : 0.0;
    }
}
