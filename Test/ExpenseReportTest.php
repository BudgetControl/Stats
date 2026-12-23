<?php declare(strict_types=1);

namespace Budgetcontrol\Stats\Test;

use Budgetcontrol\Stats\Controller\ExpenseReportController;
use Budgetcontrol\Stats\Domain\Repository\ExpensesRepository;
use Budgetcontrol\Stats\Domain\ValueObjects\ExpenseReportPeriod;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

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
        });
        $schema->create('sub_categories', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('name');
        });
        $schema->create('entries', function (Blueprint $table): void {
            $table->increments('id');
            $table->integer('workspace_id')->default(1);
            $table->integer('category_id')->default(1);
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
        $this->db->table('currencies')->insert([['id' => 1, 'slug' => 'eur'], ['id' => 2, 'slug' => 'usd']]);
        $this->db->table('sub_categories')->insert(['id' => 1, 'name' => 'Groceries']);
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
                'eur' => [-1 => [20.0, 'Groceries'], 0 => [40.0, 'Groceries'], 1 => [10.0, 'Groceries']],
                'usd' => [3 => [25.0, null]],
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
            self::assertSame('attachment; filename="budgetcontrol-expenses-2024.pdf"', $result->getHeaderLine('Content-Disposition'));
            self::assertStringStartsWith('%PDF-', (string) $result->getBody());
        } finally {
            if ($secret === null) {
                unset($_ENV['API_SECRET']);
            } else {
                $_ENV['API_SECRET'] = $secret;
            }
        }
    }

    private function entry(string $date, array $attributes = []): void
    {
        $this->db->table('entries')->insert(['date_time' => $date] + $attributes);
    }

    private function rows(ExpenseReportPeriod $period): array
    {
        $repository = new ExpensesRepository('report-workspace', Carbon::instance($period->start), Carbon::instance($period->end));
        return $repository->reportTotals($period);
    }
}
