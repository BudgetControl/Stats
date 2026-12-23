<?php declare(strict_types=1);

namespace Budgetcontrol\Stats\Services;

use Budgetcontrol\Stats\Domain\ValueObjects\ExpenseReportPeriod;
use Dompdf\Canvas;
use Dompdf\Dompdf;

final class ExpenseReportPdf
{
    private const NAVY = [0.09, 0.16, 0.23];
    private const MUTED = [0.31, 0.39, 0.47];
    private const TEAL = [0.02, 0.47, 0.42];
    private const LIGHT = [0.89, 0.93, 0.94];
    private const WHITE = [1, 1, 1];
    private const COPY = [
        'it' => ['Spese mensili', 'Spese annuali', 'Spesa totale', 'Rispetto al periodo precedente', 'Andamento delle spese', 'Quota delle spese per categoria', 'Altro', 'Senza categoria', 'Nessuna spesa nel periodo'],
        'en' => ['Monthly expenses', 'Annual expenses', 'Total expenses', 'Compared with the previous period', 'Spending trend', 'Share of spending by category', 'Other', 'Uncategorized', 'No expenses in this period'],
        'de' => ['Monatliche Ausgaben', 'Jährliche Ausgaben', 'Gesamtausgaben', 'Vergleich zum Vorzeitraum', 'Ausgabenentwicklung', 'Ausgabenanteil nach Kategorie', 'Sonstiges', 'Ohne Kategorie', 'Keine Ausgaben in diesem Zeitraum'],
        'es' => ['Gastos mensuales', 'Gastos anuales', 'Gasto total', 'Respecto al periodo anterior', 'Evolución de los gastos', 'Proporción del gasto por categoría', 'Otros', 'Sin categoría', 'Sin gastos en este periodo'],
        'fr' => ['Dépenses mensuelles', 'Dépenses annuelles', 'Total des dépenses', 'Par rapport à la période précédente', 'Évolution des dépenses', 'Part des dépenses par catégorie', 'Autres', 'Sans catégorie', 'Aucune dépense sur cette période'],
    ];

    private readonly Canvas $page;
    private readonly string $regular;
    private readonly string $bold;

    public function __construct()
    {
        $pdf = new Dompdf(['defaultPaperSize' => 'a4', 'isFontSubsettingEnabled' => true]);
        $this->page = $pdf->getCanvas();
        $this->regular = $pdf->getFontMetrics()->getFont('DejaVu Sans', 'normal');
        $this->bold = $pdf->getFontMetrics()->getFont('DejaVu Sans', 'bold');
    }

    public function render(ExpenseReportPeriod $period, array $rows, string $locale): string
    {
        $locale = isset(self::COPY[$locale]) ? $locale : 'en';
        [$monthly, $annual, $totalLabel, $comparisonLabel, $trendLabel, $categoriesLabel, $other, $uncategorized, $empty] = self::COPY[$locale];
        $title = $period->monthly ? $monthly : $annual;
        $this->page->add_info('Title', "BudgetControl - $title");
        $labels = $period->labels($locale);
        $currencies = $this->summarize($rows, count($labels), $uncategorized);
        $this->header($title, $period);
        if ($currencies === []) {
            $this->page->text(40, 172, $empty, $this->regular, 14, self::MUTED);
        }

        foreach (array_values($currencies) as $index => $data) {
            if ($index > 0) {
                $this->page->new_page();
                $this->header($title, $period);
            }
            $currency = $data['currency'];
            $total = (float) array_sum($data['buckets']);
            $previous = $data['previous'];
            $this->page->text(40, 142, $totalLabel, $this->regular, 11, self::MUTED);
            $this->page->text(40, 158, $this->number($total, 2, $locale) . " $currency", $this->bold, 22, self::NAVY);
            $this->page->text(40, 194, $comparisonLabel, $this->regular, 10, self::MUTED);
            $change = $previous > 0 ? ($total - $previous) / $previous * 100 : $total;
            $suffix = $previous > 0 ? ' %' : " $currency";
            $comparison = ($change > 0 ? '+' : '') . $this->number($change, $previous > 0 ? 1 : 2, $locale) . $suffix;
            $this->page->text(40, 210, $comparison, $this->bold, 16, self::TEAL);

            if ($total === 0.0) {
                $this->page->text(40, 266, $empty, $this->regular, 14, self::MUTED);
                continue;
            }
            $this->page->text(40, 260, "$trendLabel ($currency)", $this->bold, 15, self::NAVY);
            $this->trend($data['buckets'], $labels, $locale);
            $this->page->text(40, 484, $categoriesLabel, $this->bold, 15, self::NAVY);
            $this->categories($data['categories'], $total, $other, $locale);
        }

        return $this->page->output();
    }

    private function summarize(array $rows, int $bucketCount, string $uncategorized): array
    {
        $data = [];
        foreach ($rows as $row) {
            $currency = &$data[$row->currency_id];
            $currency ??= [
                'currency' => strtoupper($row->currency ?? (string) $row->currency_id),
                'buckets' => array_fill(0, $bucketCount, 0.0),
                'previous' => 0.0,
                'categories' => [],
            ];
            if ((int) $row->bucket === -1) {
                $currency['previous'] += (float) $row->total;
            } else {
                $currency['buckets'][(int) $row->bucket] += (float) $row->total;
                $id = $row->category_id ?? 0;
                $currency['categories'][$id] ??= ['label' => $row->category ?? $uncategorized, 'amount' => 0.0];
                $currency['categories'][$id]['amount'] += (float) $row->total;
            }
            unset($currency);
        }
        return $data;
    }

    private function header(string $title, ExpenseReportPeriod $period): void
    {
        $this->page->filled_rectangle(0, 0, $this->page->get_width(), 115, self::NAVY);
        $this->page->text(40, 24, 'BudgetControl', $this->bold, 11, self::LIGHT);
        $this->page->text(40, 44, $title, $this->bold, 25, self::WHITE);
        $range = $period->start->format('d/m/Y') . ' - ' . $period->end->subSecond()->max($period->start)->format('d/m/Y');
        $this->page->text(40, 83, $range, $this->regular, 11, self::LIGHT);
    }

    private function trend(array $values, array $labels, string $locale): void
    {
        $left = 120;
        $bottom = 442;
        $height = 144;
        $width = $this->page->get_width() - $left - 40;
        $step = $width / count($values);
        $barWidth = min(32, $step * 0.65);
        $stepSize = 10 ** floor(log10(max($values) / 4));
        $tick = max(0.01, ceil(max($values) / (4 * $stepSize)) * $stepSize);
        $axisMax = 4 * $tick;

        for ($i = 0; $i <= 4; $i++) {
            $y = $bottom - $height * $i / 4;
            $label = $this->number($tick * $i, $tick < 1 ? 2 : 0, $locale);
            $x = $left - 8 - $this->page->get_text_width($label, $this->regular, 8);
            $this->page->text($x, $y - 5, $label, $this->regular, 8, self::MUTED);
            $this->page->line($left, $y, $left + $width, $y, self::LIGHT, 0.7);
        }
        foreach ($values as $index => $value) {
            $center = $left + $step * ($index + 0.5);
            $barHeight = $value / $axisMax * $height;
            if ($barHeight > 0) {
                $this->page->filled_rectangle($center - $barWidth / 2, $bottom - $barHeight, $barWidth, $barHeight, self::TEAL);
            }
            $label = $labels[$index];
            $this->page->text($center - $this->page->get_text_width($label, $this->regular, 8) / 2,
                $bottom + 7, $label, $this->regular, 8, self::MUTED);
        }
    }

    private function categories(array $categories, float $total, string $other, string $locale): void
    {
        usort($categories, static fn (array $a, array $b) => $b['amount'] <=> $a['amount'] ?: strcmp($a['label'], $b['label']));
        $rows = array_slice($categories, 0, 7);
        $remaining = array_slice($categories, 7);
        if ($remaining !== []) {
            $rows[] = ['label' => $other, 'amount' => array_sum(array_column($remaining, 'amount'))];
        }

        $x = 220;
        $width = $this->page->get_width() - $x - 110;
        foreach ($rows as $index => ['label' => $name, 'amount' => $amount]) {
            $y = 515 + 29 * $index;
            $label = mb_strimwidth($name, 0, 26, '…', 'UTF-8');
            $share = $amount / $total;
            $this->page->text(40, $y, $label, $this->regular, 10, self::NAVY);
            $this->page->filled_rectangle($x, $y + 3, $width, 8, self::LIGHT);
            $this->page->filled_rectangle($x, $y + 3, $width * $share, 8, self::TEAL);
            $this->page->text($x + $width + 10, $y, $this->number($share * 100, 1, $locale) . ' %', $this->bold, 10, self::NAVY);
        }
    }

    private function number(float $value, int $decimals, string $locale): string
    {
        return $locale === 'en'
            ? number_format($value, $decimals, '.', ',')
            : number_format($value, $decimals, ',', ' ');
    }
}
