<?php declare(strict_types=1);

namespace Budgetcontrol\Stats\Services;

use Budgetcontrol\Stats\Domain\Repository\ExpenseReportRepository;
use Budgetcontrol\Stats\Domain\ValueObjects\ExpenseReportPeriod;
use Dompdf\Canvas;
use Dompdf\Dompdf;
use Dompdf\FontMetrics;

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

    /** Decimal and thousands separators per locale. */
    private const NUMBER_FORMATS = [
        'it' => [',', '.'],
        'en' => ['.', ','],
        'de' => [',', '.'],
        'es' => [',', '.'],
        'fr' => [',', ' '],
    ];
    /** Header date formats; English spells the month to avoid the day/month ambiguity. */
    private const DATE_FORMATS = ['en' => 'j M Y', 'de' => 'd.m.Y'];

    private const MARGIN = 40.0;
    private const HEADER_HEIGHT = 96.0;
    private const BOTTOM_MARGIN = 40.0;
    private const GREEN = [0.11, 0.62, 0.29];
    private const RED = [0.80, 0.20, 0.20];
    private const AMBER = [0.85, 0.58, 0.12];
    private const BLUE = [0.16, 0.38, 0.80];
    private const GRAY = [0.55, 0.60, 0.65];
    private const ZEBRA = [0.96, 0.97, 0.98];
    private const TYPE_COLORS = [
        'incoming' => self::GREEN,
        'expenses' => self::RED,
        'debit' => self::AMBER,
        'saving' => self::BLUE,
    ];
    private const CHART_SERIES = ['incoming', 'expenses', 'debit', 'saving'];
    private const PALETTE = [
        [0.16, 0.38, 0.80], [0.80, 0.20, 0.20], [0.11, 0.62, 0.29], [0.85, 0.58, 0.12],
        [0.55, 0.30, 0.75], [0.00, 0.60, 0.65], [0.90, 0.45, 0.55], [0.45, 0.50, 0.55],
    ];

    private readonly Canvas $page;
    private readonly string $regular;
    private readonly string $bold;

    private float $y = 0.0;
    private string $title = '';
    private string $currency = '';
    private string $symbol = '';
    private string $range = '';
    private string $locale = 'en';
    private array $copy = [];

    public function __construct()
    {
        $pdf = new Dompdf(['defaultPaperSize' => 'a4', 'isFontSubsettingEnabled' => true]);
        $this->page = $pdf->getCanvas();
        $this->regular = $pdf->getFontMetrics()->getFont('DejaVu Sans', 'normal');
        $this->bold = $pdf->getFontMetrics()->getFont('DejaVu Sans', 'bold');
    }

    /**
     * Renders the report. With $data (ExpenseReportBuilder output) the full multi-type
     * report is produced; with rows only the legacy expenses-only report is kept.
     */
    public function render(ExpenseReportPeriod $period, array $rows, string $locale, ?array $data = null): string
    {
        $locale = isset(self::COPY[$locale]) ? $locale : 'en';
        if ($data !== null) {
            return $this->renderFull($period, $data, $locale);
        }
        return $this->renderLegacy($period, $rows, $locale);
    }

    // ---------------------------------------------------------------- full report

    private function renderFull(ExpenseReportPeriod $period, array $data, string $locale): string
    {
        $this->locale = $locale;
        $this->copy = ExpenseReportCopy::get($locale);
        $this->title = $period->monthly ? $this->copy['title_monthly'] : $this->copy['title_annual'];
        $dateFormat = self::DATE_FORMATS[$locale] ?? 'd/m/Y';
        $lastDay = $period->end->subSecond()->max($period->start);
        $this->range = $period->start->locale($locale)->translatedFormat($dateFormat) . ' - ' . $lastDay->locale($locale)->translatedFormat($dateFormat);
        $this->page->add_info('Title', 'BudgetControl - ' . $this->title);
        $this->currency = '';
        $this->symbol = '';

        if ($data === []) {
            $this->header();
            $this->y = self::HEADER_HEIGHT + 24;
            $this->drawText(self::MARGIN, $this->y + 4, $this->copy['no_data'], $this->regular, 14, self::MUTED);
        }

        foreach ($data as $index => $currencyData) {
            if ($index > 0) {
                $this->page->new_page();
            }
            $this->currency = $currencyData['currency'];
            $this->symbol = $currencyData['symbol'] ?? $currencyData['currency'];
            $this->header();
            $this->y = self::HEADER_HEIGHT + 24;
            $this->overview($period, $currencyData);
            foreach (ExpenseReportBuilder::DETAIL_TYPES as $type) {
                $this->page->new_page();
                $this->header();
                $this->y = self::HEADER_HEIGHT + 24;
                $this->typeSection($period, $currencyData, $type);
            }
        }

        $this->footer();
        return $this->page->output();
    }

    private function overview(ExpenseReportPeriod $period, array $data): void
    {
        $this->sectionTitle($this->copy['kpi_title'] . ' (' . $data['currency'] . ')');
        $rows = [];
        foreach (ExpenseReportRepository::TYPES as $type) {
            $typeData = $data['types'][$type];
            $rows[] = [
                ['text' => $this->copy[$type], 'color' => self::TYPE_COLORS[$type], 'bold' => true],
                $this->moneyCell($typeData['total']),
                $this->moneyCell($typeData['previous']),
                $this->changeCell($typeData['change']),
            ];
        }
        $this->table(
            [$this->copy['col_type'], $this->copy['col_period'], $this->copy['col_previous'], $this->copy['col_change']],
            $rows,
            [150, 125, 125, 115],
            20,
            10
        );

        // Combined annual chart: 12 months, four series. For annual reports it also is the
        // period trend (the period buckets are exactly the 12 months of the year).
        $this->sectionTitle($this->copy['annual_title'] . ' ' . $period->year . ' (' . $data['currency'] . ')');
        $series = [];
        foreach (self::CHART_SERIES as $type) {
            $series[] = ['label' => $this->copy[$type], 'color' => self::TYPE_COLORS[$type], 'values' => $data['year'][$type]];
        }
        $this->lineChart($series, $period->monthLabels($this->locale), 168);

        if ($period->monthly) {
            $this->sectionTitle($this->copy['trend_title'] . ' (' . $data['currency'] . ')');
            $series = [];
            foreach (self::CHART_SERIES as $type) {
                $series[] = ['label' => $this->copy[$type], 'color' => self::TYPE_COLORS[$type], 'values' => $data['types'][$type]['buckets']];
            }
            $this->lineChart($series, $period->labels($this->locale), 150);
        }
    }

    private function typeSection(ExpenseReportPeriod $period, array $data, string $type): void
    {
        $typeData = $data['types'][$type];
        $color = self::TYPE_COLORS[$type];

        $this->sectionTitle($this->copy[$type] . ' - ' . $this->copy['categories_title'], $color);
        if ($typeData['categories'] === []) {
            $this->ensureSpace(26);
            $this->drawText(self::MARGIN, $this->y + 2, $this->copy['no_data'], $this->regular, 11, self::MUTED);
            $this->y += 26;
        } else {
            $rows = [];
            foreach ($typeData['categories'] as $category) {
                $rows[] = [
                    ['text' => $category['label']],
                    $this->moneyCell($category['amount']),
                    $this->moneyCell($category['previous']),
                    $this->changeCell($category['change']),
                    ['text' => $this->number($category['share'] * 100, 1, $this->locale) . ' %', 'align' => 'right'],
                ];
            }
            $this->table(
                [$this->copy['col_category'], $this->copy['col_period'], $this->copy['col_previous'], $this->copy['col_change'], $this->copy['col_share']],
                $rows,
                [155, 105, 105, 80, 70],
                18,
                9
            );
        }

        if ($typeData['total'] > 0) {
            $this->sectionTitle($this->copy['bars_title'], $color);
            $this->categoryBars($typeData['categories'], $color);
        }

        $this->sectionTitle($this->copy['labels_title'], $color);
        $this->labelDonut($data['labels'][$type], $data['currency']);
        $this->labelTable($data['labels'][$type]);

        if ($data['matrix'][$type] !== []) {
            $this->sectionTitle($this->copy['matrix_title'] . ' ' . $period->year, $color);
            $this->matrixTable($data['matrix'][$type], $period->monthLabels($this->locale));
        }
    }

    // ---------------------------------------------------------------- layout helpers

    private function header(): void
    {
        $width = $this->page->get_width();
        $this->page->filled_rectangle(0, 0, $width, self::HEADER_HEIGHT, self::NAVY);
        $this->drawText(self::MARGIN, 14, 'BudgetControl', $this->bold, 10, self::LIGHT);
        $this->drawText(self::MARGIN, 34, $this->title, $this->bold, 21, self::WHITE);
        $this->drawText(self::MARGIN, 70, $this->range, $this->regular, 10, self::LIGHT);
        if ($this->currency !== '') {
            $this->drawText(
                $width - self::MARGIN - $this->page->get_text_width($this->currency, $this->bold, 16),
                38,
                $this->currency,
                $this->bold,
                16,
                self::WHITE
            );
        }
    }

    private function footer(): void
    {
        $copy = $this->copy;
        $regular = $this->regular;
        $width = $this->page->get_width();
        $height = $this->page->get_height();
        $this->page->page_script(function (int $pageNumber, int $pageCount, Canvas $canvas, FontMetrics $fontMetrics) use ($copy, $regular, $width, $height): void {
            $text = $copy['page'] . ' ' . $pageNumber . ' / ' . $pageCount;
            $canvas->text($width - self::MARGIN - $canvas->get_text_width($text, $regular, 8), $height - 22, $text, $regular, 8, self::MUTED);
        });
    }

    private function ensureSpace(float $height): void
    {
        if ($this->y + $height > $this->page->get_height() - self::BOTTOM_MARGIN) {
            $this->page->new_page();
            $this->header();
            $this->y = self::HEADER_HEIGHT + 24;
        }
    }

    private function sectionTitle(string $text, array $color = self::NAVY): void
    {
        $this->ensureSpace(34);
        $this->drawText(self::MARGIN, $this->y + 2, $text, $this->bold, 13, $color);
        $this->y += 24;
    }

    /**
     * Paginated table with repeated header. Cells are arrays with text and optional
     * color/bold/align keys; the first column is left aligned, the others right aligned.
     *
     * @param list<string> $headers
     * @param list<list<array{text:string,color?:array,bold?:bool,align?:string}>> $rows
     * @param list<float> $widths
     * @param list<array{text:string,color?:array,bold?:bool,align?:string}>|null $footer
     */
    private function table(array $headers, array $rows, array $widths, float $rowHeight = 18, float $fontSize = 9, ?array $footer = null, float $padding = 5.0): void
    {
        $headerHeight = $rowHeight + 2;
        $totalWidth = array_sum($widths);
        $this->ensureSpace($headerHeight + $rowHeight);
        $this->tableHeader($headers, $widths, $headerHeight, $fontSize, $padding);
        foreach ($rows as $index => $row) {
            if ($this->y + $rowHeight > $this->page->get_height() - self::BOTTOM_MARGIN) {
                $this->page->new_page();
                $this->header();
                $this->y = self::HEADER_HEIGHT + 24;
                $this->tableHeader($headers, $widths, $headerHeight, $fontSize, $padding);
            }
            if ($index % 2 === 1) {
                $this->page->filled_rectangle(self::MARGIN, $this->y, $totalWidth, $rowHeight, self::ZEBRA);
            }
            $this->tableRow($row, $widths, $rowHeight, $fontSize, false, $padding);
            $this->page->line(self::MARGIN, $this->y + $rowHeight, self::MARGIN + $totalWidth, $this->y + $rowHeight, self::LIGHT, 0.5);
            $this->y += $rowHeight;
        }
        if ($footer !== null) {
            if ($this->y + $rowHeight > $this->page->get_height() - self::BOTTOM_MARGIN) {
                $this->page->new_page();
                $this->header();
                $this->y = self::HEADER_HEIGHT + 24;
                $this->tableHeader($headers, $widths, $headerHeight, $fontSize, $padding);
            }
            $this->page->filled_rectangle(self::MARGIN, $this->y, $totalWidth, $rowHeight, self::LIGHT);
            $this->tableRow($footer, $widths, $rowHeight, $fontSize, true, $padding);
            $this->y += $rowHeight;
        }
        $this->y += 10;
    }

    private function tableHeader(array $headers, array $widths, float $height, float $fontSize, float $padding = 5.0): void
    {
        $this->page->filled_rectangle(self::MARGIN, $this->y, array_sum($widths), $height, self::NAVY);
        $x = self::MARGIN;
        foreach ($headers as $index => $headerText) {
            $width = $widths[$index];
            $text = $this->fitText($headerText, $width - 2 * $padding, $this->bold, $fontSize);
            $tx = $index === 0
                ? $x + $padding
                : $x + $width - $padding - $this->page->get_text_width($text, $this->bold, $fontSize);
            $this->drawText($tx, $this->y + ($height - $fontSize) / 2, $text, $this->bold, $fontSize, self::WHITE);
            $x += $width;
        }
        $this->y += $height;
    }

    private function tableRow(array $row, array $widths, float $rowHeight, float $fontSize, bool $forceBold = false, float $padding = 5.0): void
    {
        $x = self::MARGIN;
        foreach ($row as $index => $cell) {
            $width = $widths[$index];
            $bold = $forceBold || ($cell['bold'] ?? false);
            $font = $bold ? $this->bold : $this->regular;
            $text = $this->fitText($cell['text'], $width - 2 * $padding, $font, $fontSize);
            $align = $cell['align'] ?? ($index === 0 ? 'left' : 'right');
            $tx = $align === 'right'
                ? $x + $width - $padding - $this->page->get_text_width($text, $font, $fontSize)
                : $x + $padding;
            $this->drawText($tx, $this->y + ($rowHeight - $fontSize) / 2, $text, $font, $fontSize, $cell['color'] ?? self::NAVY);
            $x += $width;
        }
    }

    private function fitText(string $text, float $width, string $font, float $size): string
    {
        if ($this->page->get_text_width($text, $font, $size) <= $width) {
            return $text;
        }
        while ($text !== '' && $this->page->get_text_width($text . '…', $font, $size) > $width) {
            $text = mb_substr($text, 0, mb_strlen($text, 'UTF-8') - 1, 'UTF-8');
        }
        return $text . '…';
    }

    /**
     * Dompdf's text() puts the baseline at y + fontHeight, so glyphs render lower than
     * the given y. This helper draws with the glyph top at $top (DejaVu Sans metrics:
     * ascender 0.76, descender 0.24, font height 1.0 times the size).
     */
    private function drawText(float $x, float $top, string $text, string $font, float $size, array $color): void
    {
        $this->page->text($x, $top - 0.24 * $size, $text, $font, $size, $color);
    }

    private function moneyCell(float $value): array
    {
        return ['text' => $this->money($value), 'align' => 'right'];
    }

    /** Amount with the currency symbol: "€1,234.56" in English, "1.234,56 €" elsewhere. */
    private function money(float $value): string
    {
        $number = $this->number($value, 2, $this->locale);
        if ($this->locale !== 'en') {
            return $number . ' ' . $this->symbol;
        }
        return $this->symbol . (mb_strlen($this->symbol, 'UTF-8') > 1 ? ' ' : '') . $number;
    }

    /** Positive changes are green, negative red, zero gray (as requested). */
    private function changeCell(float $change): array
    {
        $color = $change > 0 ? self::GREEN : ($change < 0 ? self::RED : self::GRAY);
        return [
            'text' => ($change > 0 ? '+' : '') . $this->number($change, 1, $this->locale) . ' %',
            'color' => $color,
            'bold' => true,
            'align' => 'right',
        ];
    }

    // ---------------------------------------------------------------- charts

    /**
     * Multi-series line chart with grid, readable axis values, markers and legend.
     *
     * @param list<array{label:string,color:array,values:list<float>}> $series
     * @param list<string> $labels
     */
    private function lineChart(array $series, array $labels, float $height): void
    {
        $this->ensureSpace($height + 64);
        $left = self::MARGIN + 60;
        $right = $this->page->get_width() - self::MARGIN;
        $top = $this->y;
        $bottom = $top + $height;
        $width = $right - $left;

        $max = 0.0;
        foreach ($series as $serie) {
            foreach ($serie['values'] as $value) {
                $max = max($max, $value);
            }
        }
        if ($max <= 0) {
            $tick = 1.0;
        } else {
            $stepSize = 10 ** floor(log10($max / 4));
            $tick = max(0.01, ceil($max / (4 * $stepSize)) * $stepSize);
        }
        $axisMax = 4 * $tick;

        for ($i = 0; $i <= 4; $i++) {
            $gy = $bottom - $height * $i / 4;
            $label = $this->number($tick * $i, $tick < 1 ? 2 : 0, $this->locale);
            $this->drawText($left - 8 - $this->page->get_text_width($label, $this->regular, 8), $gy - 4, $label, $this->regular, 8, self::MUTED);
            $this->page->line($left, $gy, $right, $gy, self::LIGHT, 0.7);
        }
        $this->page->line($left, $top, $left, $bottom, self::MUTED, 0.8);
        $this->page->line($left, $bottom, $right, $bottom, self::MUTED, 0.8);

        $count = count($labels);
        $step = $count > 1 ? $width / ($count - 1) : $width;
        foreach ($labels as $index => $label) {
            $cx = $count > 1 ? $left + $step * $index : $left + $width / 2;
            $this->drawText($cx - $this->page->get_text_width($label, $this->regular, 7.5) / 2, $bottom + 6, $label, $this->regular, 7.5, self::MUTED);
        }

        foreach ($series as $serie) {
            $points = [];
            foreach ($serie['values'] as $index => $value) {
                $cx = $count > 1 ? $left + $step * $index : $left + $width / 2;
                $points[] = [$cx, $bottom - $value / $axisMax * $height];
            }
            for ($i = 1; $i < count($points); $i++) {
                $this->page->line($points[$i - 1][0], $points[$i - 1][1], $points[$i][0], $points[$i][1], $serie['color'], 1.4);
            }
            foreach ($points as [$cx, $cy]) {
                $this->page->circle($cx, $cy, 1.8, $serie['color'], null, [], true);
            }
        }

        $lx = $left;
        $ly = $bottom + 24;
        foreach ($series as $serie) {
            $labelWidth = $this->page->get_text_width($serie['label'], $this->regular, 8.5);
            if ($lx + 12 + $labelWidth > $right) {
                $lx = $left;
                $ly += 16;
            }
            $this->page->filled_rectangle($lx, $ly, 8, 8, $serie['color']);
            $this->drawText($lx + 12, $ly - 0.5, $serie['label'], $this->regular, 8.5, self::NAVY);
            $lx += 12 + $labelWidth + 18;
        }
        $this->y = $ly + 16;
    }

    /** Horizontal bars for the top categories, the tail grouped as "Other". */
    private function categoryBars(array $categories, array $color): void
    {
        $rows = array_slice($categories, 0, 7);
        $remaining = array_slice($categories, 7);
        if ($remaining !== []) {
            $rows[] = ['label' => $this->copy['other'], 'amount' => array_sum(array_column($remaining, 'amount'))];
        }
        $max = max(array_column($rows, 'amount'));
        if ($max <= 0) {
            return;
        }
        $rowHeight = 24;
        $this->ensureSpace(count($rows) * $rowHeight + 6);
        $labelWidth = 140;
        $barX = self::MARGIN + $labelWidth + 8;
        $barWidth = $this->page->get_width() - self::MARGIN - 130 - $barX;
        foreach ($rows as $index => $row) {
            $y = $this->y + $index * $rowHeight;
            $label = $this->fitText($row['label'], $labelWidth, $this->regular, 9);
            $this->drawText(self::MARGIN, $y + 4, $label, $this->regular, 9, self::NAVY);
            $this->page->filled_rectangle($barX, $y + 7, $barWidth, 9, self::LIGHT);
            $this->page->filled_rectangle($barX, $y + 7, $barWidth * ($row['amount'] / $max), 9, $color);
            $this->drawText($barX + $barWidth + 8, $y + 4, $this->money($row['amount']), $this->bold, 8.5, self::NAVY);
        }
        $this->y += count($rows) * $rowHeight + 6;
    }

    /** Donut of the current-period label shares with legend, amounts and percentages. */
    private function labelDonut(array $labels, string $currency): void
    {
        // Labels used only in the previous period belong to the table, not to the donut.
        $labels = array_values(array_filter($labels, static fn (array $label): bool => $label['amount'] > 0));
        $total = array_sum(array_column($labels, 'amount'));
        if ($labels === [] || $total <= 0) {
            $this->ensureSpace(26);
            $this->drawText(self::MARGIN, $this->y + 2, $this->copy['no_labels'], $this->regular, 10, self::MUTED);
            $this->y += 26;
            return;
        }
        $rows = array_slice($labels, 0, 7);
        $remaining = array_slice($labels, 7);
        if ($remaining !== []) {
            $rows[] = ['label' => $this->copy['other'], 'amount' => array_sum(array_column($remaining, 'amount'))];
        }

        $blockHeight = 190;
        $this->ensureSpace($blockHeight);
        $cx = self::MARGIN + 90;
        $cy = $this->y + 92;
        $radius = 78;
        if (count($rows) === 1) {
            $this->page->circle($cx, $cy, $radius, self::PALETTE[0], null, [], true);
        } else {
            $angle = -90.0;
            foreach ($rows as $index => $row) {
                $sweep = $row['amount'] / $total * 360;
                $this->wedge($cx, $cy, $radius, $angle, $angle + $sweep, self::PALETTE[$index % count(self::PALETTE)]);
                $angle += $sweep;
            }
        }
        $this->page->circle($cx, $cy, $radius * 0.55, self::WHITE, null, [], true);
        $totalText = $this->number($total, 2, $this->locale);
        $this->drawText($cx - $this->page->get_text_width($totalText, $this->bold, 10) / 2, $cy - 9, $totalText, $this->bold, 10, self::NAVY);
        $this->drawText($cx - $this->page->get_text_width($currency, $this->regular, 8) / 2, $cy + 5, $currency, $this->regular, 8, self::MUTED);

        $lx = self::MARGIN + 200;
        $ly = $this->y + 10;
        $right = $this->page->get_width() - self::MARGIN;
        foreach ($rows as $index => $row) {
            $this->page->filled_rectangle($lx, $ly, 8, 8, self::PALETTE[$index % count(self::PALETTE)]);
            $label = $this->fitText($row['label'], 150, $this->regular, 9);
            $this->drawText($lx + 14, $ly - 0.5, $label, $this->regular, 9, self::NAVY);
            $shareText = $this->number($row['amount'] / $total * 100, 1, $this->locale) . ' %';
            $this->drawText($right - $this->page->get_text_width($shareText, $this->bold, 9), $ly - 0.5, $shareText, $this->bold, 9, self::NAVY);
            $amountText = $this->money($row['amount']);
            $this->drawText($right - $this->page->get_text_width($amountText, $this->regular, 8), $ly + 10, $amountText, $this->regular, 8, self::MUTED);
            $ly += 22;
        }
        $this->y += $blockHeight;
    }

    /** Label statistics like the category table: period, previous period, change and share. */
    private function labelTable(array $labels): void
    {
        if ($labels === []) {
            return;
        }
        $rows = [];
        foreach ($labels as $label) {
            $rows[] = [
                ['text' => $label['label']],
                $this->moneyCell($label['amount']),
                $this->moneyCell($label['previous'] ?? 0.0),
                $this->changeCell($label['change'] ?? 0.0),
                ['text' => $this->number(($label['share'] ?? 0.0) * 100, 1, $this->locale) . ' %', 'align' => 'right'],
            ];
        }
        $this->table(
            [$this->copy['col_label'], $this->copy['col_period'], $this->copy['col_previous'], $this->copy['col_change'], $this->copy['col_share']],
            $rows,
            [155, 105, 105, 80, 70],
            18,
            9
        );
    }

    private function wedge(float $cx, float $cy, float $radius, float $start, float $end, array $color): void
    {
        $points = [$cx, $cy];
        $steps = max(2, (int) ceil(($end - $start) / 5));
        for ($i = 0; $i <= $steps; $i++) {
            $theta = deg2rad($start + ($end - $start) * $i / $steps);
            $points[] = $cx + $radius * cos($theta);
            $points[] = $cy + $radius * sin($theta);
        }
        $this->page->polygon($points, $color, null, [], true);
    }

    /** Category x 12 months matrix (January to December) with a monthly totals footer. */
    private function matrixTable(array $matrix, array $monthLabels): void
    {
        $widths = array_merge([95], array_fill(0, 12, 35));
        $headers = array_merge([$this->copy['col_category']], $monthLabels);
        $rows = [];
        $monthTotals = array_fill(0, 12, 0.0);
        foreach ($matrix as $row) {
            $cells = [['text' => $row['label']]];
            foreach ($row['months'] as $index => $value) {
                $monthTotals[$index] += $value;
                $cells[] = $value > 0
                    ? ['text' => $this->matrixNumber($value), 'align' => 'right']
                    : ['text' => '–', 'align' => 'right', 'color' => self::GRAY];
            }
            $rows[] = $cells;
        }
        $footer = [['text' => $this->copy['col_total'], 'bold' => true]];
        foreach ($monthTotals as $value) {
            $footer[] = ['text' => $value > 0 ? $this->matrixNumber($value) : '–', 'align' => 'right', 'bold' => true];
        }
        $this->table($headers, $rows, $widths, 16, 7.5, $footer, 3.0);
    }

    /**
     * Compact matrix cell format that always fits the month columns without truncating
     * digits: <1 two decimals, <10 one decimal, <10000 no decimals with thousands
     * separator, above that k/M suffixes with the locale decimal separator.
     * Zero/absent values are rendered as an en dash by the caller.
     */
    private function matrixNumber(float $value): string
    {
        $decimal = (self::NUMBER_FORMATS[$this->locale] ?? self::NUMBER_FORMATS['en'])[0];
        if ($value >= 999500) {
            $scaled = $value / 1000000;
            $text = $scaled >= 1000
                ? number_format($scaled, 0, $decimal, '')
                : $this->number($scaled, $scaled < 99.95 ? 1 : 0, $this->locale);
            return $text . 'M';
        }
        if ($value >= 9999.5) {
            $scaled = $value / 1000;
            return $this->number($scaled, $scaled < 99.95 ? 1 : 0, $this->locale) . 'k';
        }
        if ($value >= 9.95) {
            return $this->number($value, 0, $this->locale);
        }
        if ($value >= 0.995) {
            return $this->number($value, 1, $this->locale);
        }
        return $this->number($value, 2, $this->locale);
    }

    private function number(float $value, int $decimals, string $locale): string
    {
        [$decimal, $thousands] = self::NUMBER_FORMATS[$locale] ?? self::NUMBER_FORMATS['en'];
        return number_format($value, $decimals, $decimal, $thousands);
    }

    // ---------------------------------------------------------------- legacy expenses-only report

    private function renderLegacy(ExpenseReportPeriod $period, array $rows, string $locale): string
    {
        [$monthly, $annual, $totalLabel, $comparisonLabel, $trendLabel, $categoriesLabel, $other, $uncategorized, $empty] = self::COPY[$locale];
        $title = $period->monthly ? $monthly : $annual;
        $this->page->add_info('Title', "BudgetControl - $title");
        $labels = $period->labels($locale);
        $currencies = $this->summarize($rows, count($labels), $uncategorized);
        $this->legacyHeader($title, $period);
        if ($currencies === []) {
            $this->page->text(40, 172, $empty, $this->regular, 14, self::MUTED);
        }

        foreach (array_values($currencies) as $index => $data) {
            if ($index > 0) {
                $this->page->new_page();
                $this->legacyHeader($title, $period);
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

    private function legacyHeader(string $title, ExpenseReportPeriod $period): void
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
}
