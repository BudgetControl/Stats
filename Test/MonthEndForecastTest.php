<?php declare(strict_types=1);

namespace Budgetcontrol\Stats\Test;

use Budgetcontrol\Stats\Controller\StatsController;
use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

require_once __DIR__ . '/bootstrap.php';

final class MonthEndForecastTest extends TestCase
{
    private DB $db;
    private ?string $previousAppKey;

    protected function setUp(): void
    {
        $this->previousAppKey = $_ENV['APP_KEY'] ?? null;
        $_ENV['APP_KEY'] = 'month-end-forecast-test';
        Carbon::setTestNow(Carbon::parse('2026-11-30 12:00:00'));

        $this->db = new DB();
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $this->db->setAsGlobal();
        $this->db->bootEloquent();

        $schema = $this->db->schema();
        $schema->create('workspaces', function (Blueprint $table): void {
            $table->integer('id')->primary();
            $table->string('uuid');
        });
        $schema->create('wallets', function (Blueprint $table): void {
            $table->increments('id');
            $table->integer('workspace_id');
            $table->string('type')->default('bank');
            $table->decimal('balance', 10, 2)->default(0);
            $table->boolean('installement')->default(false);
            $table->decimal('installement_value', 10, 2)->nullable();
            $table->string('installement_type')->default('fixed');
            $table->date('invoice_date')->nullable();
            $table->boolean('exclude_from_stats')->default(false);
            $table->boolean('archived')->default(false);
            $table->softDeletes();
        });
        $schema->create('entries', function (Blueprint $table): void {
            $table->increments('id');
            $table->integer('workspace_id')->default(1);
            $table->integer('account_id')->default(1);
            $table->string('type')->default('expenses');
            $table->decimal('amount', 10, 2);
            $table->dateTime('date_time');
            $table->boolean('confirmed')->default(true);
            $table->boolean('planned')->default(true);
            $table->boolean('exclude_from_stats')->default(false);
            $table->softDeletes();
        });

        $this->db->table('workspaces')->insert([
            ['id' => 1, 'uuid' => 'current-workspace'],
            ['id' => 2, 'uuid' => 'other-workspace'],
        ]);
        $this->wallet(['id' => 1, 'balance' => 1000]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        if ($this->previousAppKey === null) {
            unset($_ENV['APP_KEY']);
        } else {
            $_ENV['APP_KEY'] = $this->previousAppKey;
        }
        $this->db->getConnection()->disconnect();
    }

    public function testSettledMovementsAreNotCountedAgain(): void
    {
        $this->entry(-200, ['planned' => false]);
        $this->entry(500, ['type' => 'incoming', 'planned' => false]);

        self::assertSame(1000.0, $this->forecast());
    }

    public function testAddsOnlyOutstandingIncomeAndExpenses(): void
    {
        $this->entry(-150.35);
        $this->entry(75.10, ['type' => 'incoming']);

        self::assertSame(924.75, $this->forecast());
    }

    public function testReturnsANegativeBalanceWhenFundsAreInsufficient(): void
    {
        $this->entry(-1200);

        self::assertSame(-200.0, $this->forecast());
    }

    public function testActivatingAnEntryDoesNotChangeTheForecast(): void
    {
        $this->entry(-150);
        self::assertSame(850.0, $this->forecast());

        $this->db->table('entries')->update(['planned' => false]);
        $this->db->table('wallets')->where('id', 1)->update(['balance' => 850]);

        self::assertSame(850.0, $this->forecast());
    }

    #[DataProvider('monthBoundaries')]
    public function testIncludesTheWholeMonthAndExcludesTheNext(
        string $now,
        string $firstDay,
        string $lastDay,
        string $nextMonth,
    ): void {
        Carbon::setTestNow(Carbon::parse($now));
        $this->entry(-10, ['date_time' => $firstDay]);
        $this->entry(-20, ['date_time' => $lastDay]);
        $this->entry(-500, ['date_time' => $nextMonth]);
        $this->entry(-500, ['date_time' => Carbon::parse($firstDay)->subSecond()->toDateTimeString()]);

        self::assertSame(970.0, $this->forecast());
    }

    public static function monthBoundaries(): array
    {
        return [
            'November, last day' => ['2026-11-30 12:00:00', '2026-11-01 00:00:00', '2026-11-30 23:59:59', '2026-12-01 00:00:00'],
            'December, year boundary' => ['2026-12-31 23:59:59', '2026-12-01 00:00:00', '2026-12-31 23:59:59', '2027-01-01 00:00:00'],
            'February, leap year' => ['2028-02-29 12:00:00', '2028-02-01 00:00:00', '2028-02-29 23:59:59', '2028-03-01 00:00:00'],
        ];
    }

    #[DataProvider('excludedWallets')]
    public function testPlannedEntriesUseTheSameWalletScopeAsTheBalance(array $attributes): void
    {
        $accountId = $this->wallet($attributes + ['balance' => 500]);
        $this->entry(-100, ['account_id' => $accountId]);

        self::assertSame(1000.0, $this->forecast());
    }

    public static function excludedWallets(): array
    {
        return [
            'excluded' => [['exclude_from_stats' => true]],
            'archived' => [['archived' => true]],
            'deleted' => [['deleted_at' => '2026-11-01 00:00:00']],
            'other workspace' => [['workspace_id' => 2]],
            'installment balance' => [['installement' => true]],
        ];
    }

    #[DataProvider('excludedEntries')]
    public function testIgnoresEntriesThatDoNotAffectTheForecast(array $attributes): void
    {
        $this->entry(-100, $attributes);

        self::assertSame(1000.0, $this->forecast());
    }

    public static function excludedEntries(): array
    {
        return [
            'excluded' => [['exclude_from_stats' => true]],
            'unconfirmed' => [['confirmed' => false]],
            'deleted' => [['deleted_at' => '2026-11-01 00:00:00']],
            'other workspace' => [['workspace_id' => 2]],
            'debt' => [['type' => 'debit']],
            'saving' => [['type' => 'saving']],
        ];
    }

    #[DataProvider('installmentAmounts')]
    public function testSubtractsOnlyTheOutstandingInstallment(float $balance, float $expected): void
    {
        $this->revolvingCard(['balance' => $balance]);

        self::assertSame($expected, $this->forecast());
    }

    public static function installmentAmounts(): array
    {
        return [
            'full installment' => [-500.0, 900.0],
            'remaining debt below installment' => [-40.0, 960.0],
        ];
    }

    #[DataProvider('percentageInstallments')]
    public function testPercentageInstallmentsAreIncludedInTheForecast(float $balance, float $percentage, float $expected): void
    {
        $this->revolvingCard(['balance' => $balance, 'installement_type' => 'percentage', 'installement_value' => $percentage]);

        self::assertSame($expected, $this->forecast());
    }

    public static function percentageInstallments(): array
    {
        return [
            'ten percent' => [-500.0, 10.0, 950.0],
            'fractional percentage rounded to cents' => [-123.45, 12.5, 984.57],
            'half cent rounds up' => [-100.75, 10.0, 989.92],
            'full debt' => [-500.0, 100.0, 500.0],
        ];
    }

    public function testPercentageIsRecalculatedWhenTheDebtChanges(): void
    {
        $this->revolvingCard(['installement_type' => 'percentage', 'installement_value' => 10]);
        self::assertSame(950.0, $this->forecast());

        $this->db->table('wallets')->where('type', 'credit-card-revolving')->update(['balance' => -200]);
        self::assertSame(980.0, $this->forecast());
    }

    public function testLoanInstallmentTotalAlsoUsesThePercentage(): void
    {
        $this->db->schema()->create('planned_entries', function (Blueprint $table): void {
            $table->decimal('amount', 10, 2);
            $table->string('type');
            $table->string('planning');
            $table->dateTime('end_date_time');
            $table->integer('workspace_id');
            $table->softDeletes();
        });
        $this->revolvingCard(['installement_type' => 'percentage', 'installement_value' => 10]);
        $this->wallet(['type' => 'credit-card', 'balance' => -40, 'invoice_date' => '2026-11-30']);

        self::assertSame(90.0, $this->forecast('totalLoanInstallmentsOfCurrentMonth'));
    }

    #[DataProvider('excludedInstallments')]
    public function testDoesNotSubtractInactiveOrFutureInstallments(array $attributes): void
    {
        $this->revolvingCard($attributes);

        self::assertSame(1000.0, $this->forecast());
    }

    public static function excludedInstallments(): array
    {
        return [
            'excluded' => [['exclude_from_stats' => true]],
            'archived' => [['archived' => true]],
            'deleted' => [['deleted_at' => '2026-11-01 00:00:00']],
            'other workspace' => [['workspace_id' => 2]],
            'next month' => [['invoice_date' => '2026-12-01']],
            'positive balance' => [['balance' => 50]],
            'zero balance without installment' => [['balance' => 0, 'installement_value' => 0]],
        ];
    }

    public function testEmptyWorkspaceHasZeroForecast(): void
    {
        $this->db->table('wallets')->delete();

        self::assertSame(0.0, $this->forecast());
    }

    private function wallet(array $attributes): int
    {
        return $this->db->table('wallets')->insertGetId($attributes + ['workspace_id' => 1]);
    }

    private function revolvingCard(array $attributes): void
    {
        $this->wallet($attributes + [
            'type' => 'credit-card-revolving',
            'installement' => true,
            'installement_value' => 100,
            'invoice_date' => '2026-11-30',
            'balance' => -500,
        ]);
    }

    private function entry(float $amount, array $attributes = []): void
    {
        $attributes['date_time'] = Carbon::parse($attributes['date_time'] ?? '2026-11-15 12:00:00')->toAtomString();
        $this->db->table('entries')->insert($attributes + [
            'amount' => $amount,
        ]);
    }

    private function forecast(string $method = 'totalPlannedOfCurrentMonth'): float
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/current-workspace/planned');
        $response = (new StatsController())->$method(
            $request,
            new Response(),
            ['wsid' => 'current-workspace'],
        );

        self::assertSame(200, $response->getStatusCode());
        $result = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['total'], array_keys($result));

        return (float) $result['total'];
    }
}
