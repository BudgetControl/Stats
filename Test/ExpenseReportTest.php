<?php declare(strict_types=1);

namespace Budgetcontrol\Stats\Test;

use Budgetcontrol\Stats\Controller\ExpenseReportController;
use Budgetcontrol\Stats\Domain\Repository\ExpenseReportRepository;
use Budgetcontrol\Stats\Domain\Repository\ExpensesRepository;
use Budgetcontrol\Stats\Domain\ValueObjects\ExpenseReportPeriod;
use Budgetcontrol\Stats\Services\ExpenseReportBuilder;
use Budgetcontrol\Stats\Services\ExpenseReportPdf;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use ReflectionMethod;
use ReflectionProperty;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use stdClass;

require_once __DIR__ . '/bootstrap.php';

final class ExpenseReportTest extends InMemoryDatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $schema = $this->db->schema();
        $schema->create('workspaces', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('uuid');
        });
        $schema->create('currencies', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('slug');
            $table->string('label');
            $table->string('icon');
        });
        $schema->create('sub_categories', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('name');
            $table->string('slug')->nullable();
        });
        $schema->create('labels', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('name');
            $table->integer('workspace_id')->default(1);
            $table->boolean('archive')->default(false);
            $table->softDeletes();
        });
        $schema->create('entry_labels', function (Blueprint $table): void {
            $table->increments('id');
            $table->integer('entry_id');
            $table->integer('labels_id');
        });
        $schema->create('entries', function (Blueprint $table): void {
            $table->increments('id');
            $table->integer('workspace_id')->default(1);
            $table->integer('category_id')->nullable()->default(1);
            $table->integer('currency_id')->default(1);
            $table->string('type')->default('expenses');
            $table->dateTime('date_time');
            $table->decimal('amount', 12, 2)->default(-40);
            $table->boolean('confirmed')->default(true);
            $table->boolean('planned')->default(false);
            $table->boolean('exclude_from_stats')->default(false);
            $table->softDeletes();
        });
        $this->db->table('workspaces')->insert(['id' => 1, 'uuid' => 'report-workspace']);
        // Same shape as the seeded data: the slug is a snake_case name, the label the ISO code.
        $this->db->table('currencies')->insert([
            ['id' => 1, 'slug' => 'euro', 'label' => 'EUR', 'icon' => '€'],
            ['id' => 2, 'slug' => 'united_states_dollar', 'label' => 'USD', 'icon' => '$'],
        ]);
        $this->db->table('sub_categories')->insert([
            ['id' => 1, 'name' => 'Groceries', 'slug' => 'groceries'],
            ['id' => 2, 'name' => 'bars-&-clubs', 'slug' => 'bars_clubs'], // no translation: name fallback
            ['id' => 3, 'name' => 'Salary', 'slug' => 'salary'],
        ]);
        $this->db->table('labels')->insert([['id' => 1, 'name' => 'Home'], ['id' => 2, 'name' => 'Work']]);
    }

    public function testTheMonthlyQueryUsesLocalWeeksAndComparableCutoffs(): void
    {
        CarbonImmutable::withTestNow('2026-03-16T11:00:00Z', function (): void {
            $period = new ExpenseReportPeriod('2026-03', 'Europe/Rome');
            self::assertSame(['1', '2-8', '9-15', '16'], $period->labels('en'));
            self::assertSame('2026-02-16 12:00:00', $period->previousEnd->toDateTimeString());

            $this->entry('2026-02-16 11:59:59', ['amount' => -20]);
            $this->entry('2026-02-16 12:00:00');
            $this->entry('2026-03-01 23:59:59');
            $this->entry('2026-03-02 00:00:00', ['amount' => -10]);
            $this->entry('2026-03-16 11:59:59', ['currency_id' => 2, 'category_id' => 99, 'amount' => -25]);
            $this->entry('2026-03-16 12:00:00');
            foreach ([['workspace_id' => 2], ['type' => 'transfer'], ['planned' => true],
                ['confirmed' => false], ['exclude_from_stats' => true], ['deleted_at' => '2026-03-07']] as $excluded) {
                $this->entry('2026-03-04 10:00:00', $excluded);
            }

            $totals = [];
            foreach ($this->rows($period) as $row) {
                $totals[$row->currency][(int) $row->bucket] = [(float) $row->total, $row->category];
            }
            self::assertEquals([
                'EUR' => [-1 => [20.0, 'Groceries'], 0 => [40.0, 'Groceries'], 1 => [10.0, 'Groceries']],
                'USD' => [3 => [25.0, null]],
            ], $totals);
        });
    }

    public function testAnnualDownloadUsesMonthlyBucketsAndReturnsAnUncachedPdf(): void
    {
        $period = new ExpenseReportPeriod('2024', 'UTC');
        $this->entry('2023-12-31 23:59:59');
        $this->entry('2024-01-01 00:00:00');
        $this->entry('2024-12-31 23:59:59');
        $this->entry('2025-01-01 00:00:00');
        $buckets = array_map(fn ($row) => (int) $row->bucket, $this->rows($period));
        sort($buckets);
        self::assertSame([-1, 0, 11], $buckets);

        $secret = $_ENV['API_SECRET'] ?? null;
        try {
            $_ENV['API_SECRET'] = 'test-secret';
            $request = (new ServerRequestFactory())->createServerRequest('GET', '/report-workspace/reports/expenses')
                ->withQueryParams(['period' => '2024']);
            $controller = new ExpenseReportController();
            $args = ['wsid' => 'report-workspace'];
            self::assertSame(403, $controller->download($request, new Response(), $args)->getStatusCode());
            $result = $controller->download($request->withHeader('X-API-SECRET', 'test-secret'), new Response(), $args);
            self::assertSame(200, $result->getStatusCode());
            self::assertSame('application/pdf', $result->getHeaderLine('Content-Type'));
            self::assertSame('private, no-store', $result->getHeaderLine('Cache-Control'));
            self::assertSame('attachment; filename="budgetcontrol-report-2024.pdf"', $result->getHeaderLine('Content-Disposition'));
            $body = (string) $result->getBody();
            self::assertStringStartsWith('%PDF-', $body);
            self::assertGreaterThan(1, preg_match_all('/\/Type\s*\/Page\b/', $body));
        } finally {
            if ($secret === null) {
                unset($_ENV['API_SECRET']);
            } else {
                $_ENV['API_SECRET'] = $secret;
            }
        }
    }

    public function testPeriodTotalsCoverAllTypesSignsAndMissingCategories(): void
    {
        CarbonImmutable::withTestNow('2026-03-16T11:00:00Z', function (): void {
            $period = new ExpenseReportPeriod('2026-03', 'UTC');
            $this->entry('2026-03-05 10:00:00', ['amount' => -30]);
            $this->entry('2026-03-05 11:00:00', ['amount' => 30]); // positive expenses are ignored
            $this->entry('2026-03-06 10:00:00', ['type' => 'incoming', 'amount' => 100]);
            $this->entry('2026-03-06 11:00:00', ['type' => 'incoming', 'amount' => -5]); // negative incoming ignored
            $this->entry('2026-03-07 10:00:00', ['type' => 'debit', 'amount' => -40, 'category_id' => null]);
            $this->entry('2026-03-08 10:00:00', ['type' => 'debit', 'amount' => 25, 'category_id' => null]);
            $this->entry('2026-03-09 10:00:00', ['type' => 'saving', 'amount' => -60]);
            $this->entry('2026-03-09 11:00:00', ['type' => 'saving', 'amount' => 60]); // positive saving ignored
            $this->entry('2026-03-10 10:00:00', ['type' => 'transfer', 'amount' => -10]);
            $this->entry('2026-02-10 10:00:00', ['amount' => -20]); // previous period, same cutoff
            $this->entry('2026-02-20 10:00:00', ['amount' => -99]); // inside the cutoff gap, ignored
            foreach ([['workspace_id' => 2], ['planned' => true], ['confirmed' => false],
                ['exclude_from_stats' => true], ['deleted_at' => '2026-03-07']] as $excluded) {
                $this->entry('2026-03-04 10:00:00', $excluded);
            }

            $totals = [];
            $categories = [];
            foreach ($this->reportRepository($period)->periodTotals($period) as $row) {
                self::assertSame('EUR', $row->currency);
                self::assertSame('€', $row->currency_symbol);
                $totals[$row->type][(int) $row->bucket] = ($totals[$row->type][(int) $row->bucket] ?? 0) + (float) $row->total;
                $categories[$row->type] = $row->category;
            }
            ksort($totals);
            self::assertSame([
                'debit' => [1 => 65.0],
                'expenses' => [-1 => 20.0, 1 => 30.0],
                'incoming' => [1 => 100.0],
                'saving' => [2 => 60.0],
            ], $totals);
            self::assertSame('Groceries', $categories['expenses']);
            self::assertNull($categories['debit']);
        });
    }

    public function testYearTotalsUseTwelveBucketsAndClampFutureMonths(): void
    {
        CarbonImmutable::withTestNow('2026-03-16T11:00:00Z', function (): void {
            $period = new ExpenseReportPeriod('2026-03', 'UTC');
            self::assertSame(2026, $period->year);
            self::assertCount(12, $period->yearBucketEnds);
            self::assertSame('2026-03-16 11:00:00', $period->yearEnd->toDateTimeString());
            $monthLabels = $period->monthLabels('en');
            self::assertCount(12, $monthLabels);
            self::assertSame('Jan', $monthLabels[0]);
            self::assertSame('Dec', $monthLabels[11]);
            self::assertNotSame('Jan', $period->monthLabels('it')[0]);

            $this->entry('2026-01-10 10:00:00', ['amount' => -10]);
            $this->entry('2026-02-10 10:00:00', ['amount' => -20]);
            $this->entry('2026-03-10 10:00:00', ['amount' => -30]);
            $this->entry('2026-03-16 12:00:00', ['amount' => -40]); // after the cutoff
            $this->entry('2025-12-31 23:59:59', ['amount' => -50]); // previous year
            $this->entry('2026-01-15 10:00:00', ['type' => 'incoming', 'amount' => 70]);

            $totals = [];
            foreach ($this->reportRepository($period)->yearTotals($period) as $row) {
                $totals[$row->type][(int) $row->bucket] = (float) $row->total;
            }
            self::assertSame(['expenses' => [0 => 10.0, 1 => 20.0, 2 => 30.0], 'incoming' => [0 => 70.0]], $totals);
        });
    }

    public function testLabelTotalsGroupCurrentAndPreviousPeriodByTypeAndLabel(): void
    {
        CarbonImmutable::withTestNow('2026-03-16T11:00:00Z', function (): void {
            $period = new ExpenseReportPeriod('2026-03', 'UTC');
            $first = $this->entry('2026-03-05 10:00:00', ['amount' => -30]);
            $this->attach($first, 1);
            $this->attach($first, 2);
            $second = $this->entry('2026-03-06 10:00:00', ['amount' => -10]);
            $this->attach($second, 1);
            $incoming = $this->entry('2026-03-07 10:00:00', ['type' => 'incoming', 'amount' => 50]);
            $this->attach($incoming, 2);
            $previous = $this->entry('2026-02-10 10:00:00', ['amount' => -20]);
            $this->attach($previous, 1); // comparable previous period (bucket -1)
            $gap = $this->entry('2026-02-20 10:00:00', ['amount' => -99]);
            $this->attach($gap, 1); // after the previous cutoff, ignored
            $this->entry('2026-03-08 10:00:00', ['amount' => -5]); // no labels

            $repository = $this->reportRepository($period);
            $totals = [];
            foreach ($repository->labelTotals($period) as $row) {
                self::assertSame('EUR', $row->currency);
                $totals[$row->type][$row->label][(int) $row->bucket] = (float) $row->total;
            }
            ksort($totals['expenses']['Home']);
            self::assertSame([
                'expenses' => ['Home' => [-1 => 20.0, 0 => 40.0], 'Work' => [0 => 30.0]],
                'incoming' => ['Work' => [0 => 50.0]],
            ], $totals);

            $data = (new ExpenseReportBuilder())->build($period, $repository->periodTotals($period), $repository->yearTotals($period), $repository->labelTotals($period), 'it');
            $labels = $data[0]['labels']['expenses'];
            self::assertSame(['Home', 'Work'], array_column($labels, 'label'));
            self::assertSame([40.0, 30.0], array_column($labels, 'amount'));
            self::assertSame([20.0, 0.0], array_column($labels, 'previous'));
            self::assertSame([100.0, 100.0], array_column($labels, 'change'));
            self::assertEqualsWithDelta(4 / 7, $labels[0]['share'], 1e-9);
        });
    }

    public function testCurrencyUsesIsoCodeAndSymbolAndCategoriesFollowTheLocale(): void
    {
        $period = new ExpenseReportPeriod('2024', 'UTC');
        $this->entry('2024-02-10 10:00:00', ['amount' => -40, 'category_id' => 1]);
        $this->entry('2024-02-11 10:00:00', ['amount' => -30, 'category_id' => 2]);
        $this->entry('2024-02-12 10:00:00', ['amount' => -20, 'category_id' => null]);
        $this->entry('2024-02-13 10:00:00', ['amount' => -10, 'currency_id' => 2, 'category_id' => 1]);
        $repository = $this->reportRepository($period);
        $build = fn (string $locale): array => (new ExpenseReportBuilder())->build(
            $period,
            $repository->periodTotals($period),
            $repository->yearTotals($period),
            $repository->labelTotals($period),
            $locale
        );

        $italian = $build('it');
        // Never the currency slug ("EURO", "UNITED_STATES_DOLLAR").
        self::assertSame(['EUR', 'USD'], array_column($italian, 'currency'));
        self::assertSame(['€', '$'], array_column($italian, 'symbol'));
        self::assertSame(['Spesa', 'Bars & clubs', 'Senza categoria'], array_column($italian[0]['types']['expenses']['categories'], 'label'));
        self::assertSame(['Spesa', 'Bars & clubs', 'Senza categoria'], array_column($italian[0]['matrix']['expenses'], 'label'));
        self::assertSame('Lebensmittel', $build('de')[0]['types']['expenses']['categories'][0]['label']);
        self::assertSame('Groceries', $build('xx')[0]['types']['expenses']['categories'][0]['label']);

        $money = new ReflectionMethod(ExpenseReportPdf::class, 'money');
        $format = function (string $locale, string $symbol) use ($money): string {
            $pdf = new ExpenseReportPdf();
            (new ReflectionProperty(ExpenseReportPdf::class, 'locale'))->setValue($pdf, $locale);
            (new ReflectionProperty(ExpenseReportPdf::class, 'symbol'))->setValue($pdf, $symbol);
            return $money->invoke($pdf, 1234.5);
        };
        self::assertSame('1.234,50 €', $format('it', '€'));
        self::assertSame('1.234,50 €', $format('de', '€'));
        self::assertSame('1.234,50 €', $format('es', '€'));
        self::assertSame('1 234,50 €', $format('fr', '€'));
        self::assertSame('€1,234.50', $format('en', '€'));
        self::assertSame('CHF 1,234.50', $format('en', 'CHF'));
    }

    public function testDownloadAcceptsRegionalLocales(): void
    {
        $this->entry('2024-02-10 10:00:00', ['amount' => -40]);
        $secret = $_ENV['API_SECRET'] ?? null;
        try {
            $_ENV['API_SECRET'] = 'test-secret';
            foreach (['it-IT' => 'Report annuale', 'de_DE' => 'Jahresbericht', 'EN' => 'Annual report', 'zz' => 'Annual report'] as $locale => $title) {
                $request = (new ServerRequestFactory())->createServerRequest('GET', '/report-workspace/reports/expenses')
                    ->withQueryParams(['period' => '2024', 'locale' => $locale])
                    ->withHeader('X-API-SECRET', 'test-secret');
                $result = (new ExpenseReportController())->download($request, new Response(), ['wsid' => 'report-workspace']);
                self::assertSame(200, $result->getStatusCode(), (string) $locale);
                // The document title is stored as UTF-16BE in the PDF info dictionary.
                self::assertTrue(
                    str_contains((string) $result->getBody(), mb_convert_encoding("BudgetControl - $title", 'UTF-16BE', 'UTF-8')),
                    "locale $locale should render \"$title\""
                );
            }
        } finally {
            if ($secret === null) {
                unset($_ENV['API_SECRET']);
            } else {
                $_ENV['API_SECRET'] = $secret;
            }
        }
    }

    public function testBuilderComputesComparisonsSharesAndMatrix(): void
    {
        $period = new ExpenseReportPeriod('2024', 'UTC');
        $row = function (string $type, int $bucket, float $total, ?int $categoryId, ?string $category, int $currencyId = 1): stdClass {
            $row = new stdClass();
            $row->type = $type;
            $row->bucket = $bucket;
            $row->total = $total;
            $row->category_id = $categoryId;
            $row->category = $category;
            $row->currency_id = $currencyId;
            $row->currency = $currencyId === 1 ? 'eur' : 'usd';
            return $row;
        };
        $periodRows = [
            $row('expenses', -1, 200, 1, 'Food'),
            $row('expenses', -1, 100, 5, 'Old'),
            $row('expenses', 0, 250, 1, 'Food'),
            $row('expenses', 1, 50, null, null),
            $row('incoming', 0, 100, 3, 'Salary'),
            $row('debit', 0, 0, 6, 'Zero'),
            $row('saving', 2, 80, 1, 'Food'),
        ];
        $yearRows = [
            $row('expenses', 0, 250, 1, 'Food'),
            $row('expenses', 1, 50, null, null),
            $row('incoming', 0, 100, 3, 'Salary'),
            $row('saving', 2, 80, 1, 'Food'),
        ];
        $labelRow = function (string $type, int $labelId, string $label, float $total): stdClass {
            $row = new stdClass();
            $row->type = $type;
            $row->label_id = $labelId;
            $row->label = $label;
            $row->total = $total;
            $row->currency_id = 1;
            $row->currency = 'eur';
            return $row;
        };
        $labelRows = [$labelRow('expenses', 1, 'Home', 200), $labelRow('expenses', 2, 'Work', 100)];

        $data = (new ExpenseReportBuilder())->build($period, $periodRows, $yearRows, $labelRows, 'it');
        self::assertCount(1, $data);
        $currency = $data[0];
        self::assertSame('EUR', $currency['currency']);

        $expenses = $currency['types']['expenses'];
        self::assertSame(300.0, $expenses['total']);
        self::assertSame(300.0, $expenses['previous']);
        self::assertSame(0.0, $expenses['change']);
        self::assertSame(250.0, $expenses['buckets'][0]);
        self::assertSame(50.0, $expenses['buckets'][1]);
        self::assertSame(['Food', 'Senza categoria', 'Old'], array_column($expenses['categories'], 'label'));
        self::assertSame(25.0, $expenses['categories'][0]['change']);
        self::assertEqualsWithDelta(250 / 300, $expenses['categories'][0]['share'], 1e-9);
        self::assertSame(100.0, $expenses['categories'][1]['change']); // previous 0, current > 0
        self::assertSame(-100.0, $expenses['categories'][2]['change']); // previous > 0, current 0
        self::assertSame(0.0, $currency['types']['debit']['change']); // both zero
        self::assertSame(100.0, $currency['types']['incoming']['change']);
        self::assertSame(80.0, $currency['types']['saving']['total']);

        self::assertSame(250.0, $currency['year']['expenses'][0]);
        self::assertSame(50.0, $currency['year']['expenses'][1]);
        self::assertSame(0.0, $currency['year']['expenses'][11]);
        self::assertSame(100.0, $currency['year']['incoming'][0]);

        $matrix = $currency['matrix']['expenses'];
        self::assertSame('Food', $matrix[0]['label']);
        self::assertSame(250.0, $matrix[0]['months'][0]);
        self::assertSame(250.0, $matrix[0]['total']);
        self::assertSame('Senza categoria', $matrix[1]['label']);
        self::assertSame(50.0, $matrix[1]['months'][1]);

        $labels = $currency['labels']['expenses'];
        self::assertSame(['Home', 'Work'], array_column($labels, 'label'));
        self::assertEqualsWithDelta(2 / 3, $labels[0]['share'], 1e-9);
    }

    public function testFullReportRendersAllTypesLabelsAndLocales(): void
    {
        $this->seedRichData();
        $period = new ExpenseReportPeriod('2024', 'UTC');
        $repository = $this->reportRepository($period);
        $builder = new ExpenseReportBuilder();
        foreach (['it', 'en', 'de', 'es', 'fr', 'xx'] as $locale) {
            $data = $builder->build($period, $repository->periodTotals($period), $repository->yearTotals($period), $repository->labelTotals($period), $locale);
            self::assertCount(2, $data); // eur and usd sections
            $pdf = (new ExpenseReportPdf())->render($period, [], $locale, $data);
            self::assertStringStartsWith('%PDF-', $pdf, "locale $locale");
            self::assertGreaterThan(4, preg_match_all('/\/Type\s*\/Page\b/', $pdf), "locale $locale");
        }
    }

    public function testLabelTotalsExcludeDeletedArchivedAndForeignLabels(): void
    {
        CarbonImmutable::withTestNow('2026-03-16T11:00:00Z', function (): void {
            $period = new ExpenseReportPeriod('2026-03', 'UTC');
            $this->db->table('labels')->insert(['id' => 3, 'name' => 'Deleted', 'workspace_id' => 1, 'archive' => false, 'deleted_at' => '2026-03-01 00:00:00']);
            $this->db->table('labels')->insert(['id' => 4, 'name' => 'Archived', 'workspace_id' => 1, 'archive' => true, 'deleted_at' => null]);
            $this->db->table('labels')->insert(['id' => 5, 'name' => 'Foreign', 'workspace_id' => 2, 'archive' => false, 'deleted_at' => null]);
            $entry = $this->entry('2026-03-05 10:00:00', ['amount' => -30]);
            foreach ([1, 3, 4, 5] as $labelId) {
                $this->attach($entry, $labelId);
            }

            $totals = [];
            foreach ($this->reportRepository($period)->labelTotals($period) as $row) {
                $totals[$row->label] = (float) $row->total;
            }
            self::assertSame(['Home' => 30.0], $totals);
        });
    }

    public function testMatrixNumberFormatsCompactlyWithoutTruncation(): void
    {
        $pdf = new ExpenseReportPdf();
        $method = new ReflectionMethod(ExpenseReportPdf::class, 'matrixNumber');
        $locale = new ReflectionProperty(ExpenseReportPdf::class, 'locale');
        $page = (new ReflectionProperty(ExpenseReportPdf::class, 'page'))->getValue($pdf);
        $regular = (new ReflectionProperty(ExpenseReportPdf::class, 'regular'))->getValue($pdf);
        $bold = (new ReflectionProperty(ExpenseReportPdf::class, 'bold'))->getValue($pdf);
        $format = function (float $value, string $loc) use ($method, $locale, $pdf): string {
            $locale->setValue($pdf, $loc);
            return $method->invoke($pdf, $value);
        };

        self::assertSame('0,05', $format(0.05, 'it'));
        self::assertSame('0,40', $format(0.4, 'it'));
        self::assertSame('9,9', $format(9.94, 'it'));
        self::assertSame('10', $format(9.95, 'it'));
        self::assertSame('123', $format(123.4, 'it'));
        self::assertSame('9.999', $format(9999.4, 'it'));
        self::assertSame('9.999', $format(9999.4, 'de'));
        self::assertSame('9.999', $format(9999.4, 'es'));
        self::assertSame('9 999', $format(9999.4, 'fr'));
        self::assertSame('12,3k', $format(12345, 'fr'));
        self::assertSame('10,0k', $format(10000, 'it'));
        self::assertSame('12,3k', $format(12345, 'it'));
        self::assertSame('100k', $format(99995, 'it'));
        self::assertSame('999k', $format(999499, 'it'));
        self::assertSame('1,0M', $format(999500, 'it'));
        self::assertSame('1,2M', $format(1234567, 'it'));
        self::assertSame('100M', $format(99995000, 'it'));
        self::assertSame('9,999', $format(9999.4, 'en'));
        self::assertSame('12.3k', $format(12345, 'en'));
        self::assertSame('1.2M', $format(1234567, 'en'));

        // Every produced cell must fit the 35pt month columns (29pt of text with the
        // matrix's 3pt padding) in both fonts, so fitText never has to truncate digits.
        $values = [0.05, 0.4, 9.94, 9.95, 123.4, 9999.4, 9999.5, 10000, 12345, 99995, 999499, 999500, 1234567, 99995000, 999499999, 1234567890];
        foreach ($values as $value) {
            foreach (['it', 'en', 'de', 'es', 'fr'] as $loc) {
                $text = $format($value, $loc);
                self::assertStringNotContainsString('…', $text);
                self::assertLessThanOrEqual(29.0, $page->get_text_width($text, $regular, 7.5), "$loc $value -> $text");
                self::assertLessThanOrEqual(29.0, $page->get_text_width($text, $bold, 7.5), "$loc $value -> $text");
            }
        }
    }

    public function testMatrixWithLargeAndTinyAmountsStillRenders(): void
    {
        $period = new ExpenseReportPeriod('2024', 'UTC');
        $this->entry('2024-02-10 10:00:00', ['amount' => -12345.67]);
        $this->entry('2024-02-11 10:00:00', ['amount' => -0.4]);
        $this->entry('2024-03-10 10:00:00', ['amount' => -999999]);
        $repository = $this->reportRepository($period);
        $data = (new ExpenseReportBuilder())->build($period, $repository->periodTotals($period), $repository->yearTotals($period), $repository->labelTotals($period), 'it');
        $matrix = $data[0]['matrix']['expenses'];
        self::assertCount(1, $matrix); // all entries share the default category
        self::assertEqualsWithDelta(12346.07, $matrix[0]['months'][1], 1e-9);
        self::assertSame(999999.0, $matrix[0]['months'][2]);
        self::assertEqualsWithDelta(1012345.07, $matrix[0]['total'], 1e-9);
        $pdf = (new ExpenseReportPdf())->render($period, [], 'it', $data);
        self::assertStringStartsWith('%PDF-', $pdf);
        self::assertGreaterThan(1, preg_match_all('/\/Type\s*\/Page\b/', $pdf));
    }

    public function testLongCategoryTablesPaginateWithRepeatedHeaders(): void
    {
        $period = new ExpenseReportPeriod('2024', 'UTC');
        $rows = [];
        for ($i = 1; $i <= 40; $i++) {
            $row = new stdClass();
            $row->type = 'expenses';
            $row->bucket = $i % 12;
            $row->total = 100 + $i;
            $row->category_id = $i;
            $row->category = 'Category number ' . $i . ' with a fairly long name';
            $row->currency_id = 1;
            $row->currency = 'eur';
            $rows[] = $row;
        }
        $data = (new ExpenseReportBuilder())->build($period, $rows, $rows, [], 'en');
        $pdf = (new ExpenseReportPdf())->render($period, [], 'en', $data);
        self::assertStringStartsWith('%PDF-', $pdf);
        // The 40-row category table and matrix must span multiple pages without overflow.
        self::assertGreaterThan(5, preg_match_all('/\/Type\s*\/Page\b/', $pdf));
    }

    public function testEmptyPeriodAndLegacyRowsStillRender(): void
    {
        $period = new ExpenseReportPeriod('2024', 'UTC');
        $repository = $this->reportRepository($period);
        $data = (new ExpenseReportBuilder())->build($period, $repository->periodTotals($period), $repository->yearTotals($period), $repository->labelTotals($period), 'it');
        self::assertSame([], $data);
        $empty = (new ExpenseReportPdf())->render($period, [], 'it', $data);
        self::assertStringStartsWith('%PDF-', $empty);
        self::assertSame(1, preg_match_all('/\/Type\s*\/Page\b/', $empty));

        $this->entry('2024-02-10 10:00:00', ['amount' => -40]);
        $legacy = (new ExpenseReportPdf())->render($period, (new ExpensesRepository('report-workspace', Carbon::instance($period->start), Carbon::instance($period->end)))->reportTotals($period), 'it');
        self::assertStringStartsWith('%PDF-', $legacy);
    }

    private function seedRichData(): void
    {
        for ($month = 1; $month <= 12; $month++) {
            $date = sprintf('2024-%02d', $month);
            $expense = $this->entry("$date-05 10:00:00", ['amount' => -10 * $month, 'category_id' => ($month % 3) + 1]);
            $this->attach($expense, 1);
            $incoming = $this->entry("$date-10 10:00:00", ['type' => 'incoming', 'amount' => 500, 'category_id' => 3]);
            if ($month % 2 === 0) {
                $this->attach($incoming, 2);
            }
            $this->entry("$date-15 10:00:00", ['type' => 'debit', 'amount' => -20, 'category_id' => null]);
            $this->entry("$date-20 10:00:00", ['type' => 'saving', 'amount' => -30]);
        }
        $this->entry('2023-06-05 10:00:00', ['amount' => -100]);
        $this->entry('2023-06-10 10:00:00', ['type' => 'incoming', 'amount' => 400, 'category_id' => 3]);
        $usd = $this->entry('2024-04-08 10:00:00', ['amount' => -50, 'currency_id' => 2, 'category_id' => 2]);
        $this->attach($usd, 2);
    }

    private function entry(string $date, array $attributes = []): int
    {
        return (int) $this->db->table('entries')->insertGetId(['date_time' => $date] + $attributes);
    }

    private function attach(int $entryId, int $labelId): void
    {
        $this->db->table('entry_labels')->insert(['entry_id' => $entryId, 'labels_id' => $labelId]);
    }

    private function rows(ExpenseReportPeriod $period): array
    {
        $repository = new ExpensesRepository('report-workspace', Carbon::instance($period->start), Carbon::instance($period->end));
        return $repository->reportTotals($period);
    }

    private function reportRepository(ExpenseReportPeriod $period): ExpenseReportRepository
    {
        return new ExpenseReportRepository('report-workspace', Carbon::instance($period->start), Carbon::instance($period->end));
    }
}
