<?php declare(strict_types=1);

namespace Budgetcontrol\Stats\Test;

use Budgetcontrol\Stats\Controller\StatsController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

require_once __DIR__ . '/bootstrap.php';

final class WeeklyBalanceTest extends InMemoryDatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-01 12:00:00', 'UTC'));
        $schema = $this->db->schema();
        $schema->create('workspaces', function (Blueprint $t): void {
            $t->integer('id')->primary();
            $t->string('uuid');
        });
        $schema->create('currencies', function (Blueprint $t): void {
            $t->integer('id')->primary();
            $t->string('icon');
        });
        $schema->create('wallets', function (Blueprint $t): void {
            $t->increments('id');
            $t->string('uuid')->default('wallet-1');
            $t->integer('workspace_id')->default(1);
            $t->integer('currency')->default(1);
            $t->string('type')->default('bank');
            $t->decimal('balance', 10, 2)->default(0);
            $t->boolean('installement')->default(false);
            $t->decimal('installement_value', 10, 2)->nullable();
            $t->string('installement_type')->default('fixed');
            $t->integer('payment_account')->nullable();
            $t->date('invoice_date')->nullable();
            $t->boolean('exclude_from_stats')->default(false);
            $t->boolean('archived')->default(false);
            $t->softDeletes();
        });
        $schema->create('entries', function (Blueprint $t): void {
            $t->increments('id');
            $t->integer('workspace_id')->default(1);
            $t->integer('account_id')->default(1);
            $t->string('type')->default('expenses');
            $t->decimal('amount', 10, 2);
            $t->dateTime('date_time');
            $t->boolean('confirmed')->default(true);
            $t->boolean('planned')->default(true);
            $t->boolean('exclude_from_stats')->default(false);
            $t->softDeletes();
        });
        // These forecast unit tests supply an already resolved current balance.
        $this->db->getConnection()->statement('CREATE VIEW aggregated_balances AS SELECT * FROM wallets');
        $this->db->table('workspaces')->insert([
            ['id' => 1, 'uuid' => 'current-workspace'], ['id' => 2, 'uuid' => 'other-workspace'],
        ]);
        $this->db->table('currencies')->insert([['id' => 1, 'icon' => '€'], ['id' => 2, 'icon' => '$']]);
        $this->wallet(['id' => 1, 'balance' => 1000]);
    }

    public function testForecastIncludesAllPlansAndDoesNotCountSettledMovementsTwice(): void
    {
        for ($i = 0; $i < 45; $i++) $this->entry(-10, '2026-12-02');
        $this->entry(200, '2026-12-03', ['type' => 'incoming']);
        $this->entry(-500, '2026-12-01', ['planned' => false]);
        $this->entry(-50, '2026-12-08');

        $weeks = $this->summaries(['2026-11-30', '2026-12-07']);
        self::assertSame([750.0, 700.0], array_map(fn ($w) => (float) $w['balances'][0]['total'], $weeks));
        self::assertTrue($weeks[0]['forecast']);
        self::assertSame('2026-12-06', $weeks[0]['week_end']);

        // Activation changes both the plan and the persisted balance, leaving the forecast unchanged.
        $this->db->table('entries')->where('planned', true)->where('amount', -10)->limit(1)->update(['planned' => false]);
        $this->db->table('wallets')->where('id', 1)->update(['balance' => 990]);
        self::assertSame(750.0, $this->total());
    }

    public function testHistoricalBalanceReversesOnlyPostedCashMovementsAfterTheCutoff(): void
    {
        $this->entry(-100, '2026-11-30', ['planned' => false, 'exclude_from_stats' => true]);
        $this->entry(200, '2026-12-01', ['planned' => false, 'type' => 'incoming']);
        $this->entry(-40, '2026-11-30', ['planned' => false, 'type' => 'debit']);
        $this->entry(-800, '2026-11-29'); // An unfulfilled old plan is not a historical payment.
        $this->entry(-600, '2026-11-30', ['planned' => false, 'type' => 'saving']);
        $this->entry(-100, '2026-11-29 23:59:59', ['planned' => false]);
        $week = $this->summaries(['2026-11-23'])[0];

        self::assertSame(940.0, (float) $week['balances'][0]['total']);
        self::assertFalse($week['forecast']);
    }

    #[DataProvider('weekBoundaries')]
    public function testUsesLocalWeeksAcrossTimezonesAndDst(string $now, string $week, string $lastSecond, string $nextWeek): void
    {
        Carbon::setTestNow(Carbon::parse($now, 'UTC'));
        $this->entry(-10, $lastSecond);
        $this->entry(-500, $nextWeek);
        self::assertSame(990.0, $this->total($week, ['timezone' => 'Europe/Rome']));
    }

    public static function weekBoundaries(): array
    {
        return [
            'winter' => ['2026-12-01', '2026-11-30', '2026-12-06T22:59:59Z', '2026-12-06T23:00:00Z'],
            'spring DST' => ['2026-03-24', '2026-03-23', '2026-03-29T21:59:59Z', '2026-03-29T22:00:00Z'],
            'autumn DST' => ['2026-10-20', '2026-10-19', '2026-10-25T22:59:59Z', '2026-10-25T23:00:00Z'],
            'year boundary' => ['2026-12-29', '2026-12-28', '2027-01-03T22:59:59Z', '2027-01-03T23:00:00Z'],
        ];
    }

    public function testSeparatesCurrenciesAndScopesByWalletIdOrUuid(): void
    {
        $id = $this->wallet(['uuid' => 'dollar-wallet', 'currency' => 2, 'balance' => 500]);
        $this->entry(-25, '2026-12-02', ['account_id' => $id]);
        $balances = $this->summaries(['2026-11-30'])[0]['balances'];
        self::assertSame([
            ['currency_id' => '1', 'symbol' => '€', 'total' => 1000],
            ['currency_id' => '2', 'symbol' => '$', 'total' => 475],
        ], $balances);
        self::assertSame(475.0, $this->total('2026-11-30', ['wallet' => (string) $id]));
        self::assertSame(475.0, $this->total('2026-11-30', ['wallet' => 'dollar-wallet']));
        self::assertSame([], $this->summaries(['2026-11-30'], ['wallet' => 'missing'])[0]['balances']);
    }

    #[DataProvider('excludedWallets')]
    public function testExcludedWalletsAndTheirPlansDoNotAffectBalances(array $attributes): void
    {
        $id = $this->wallet($attributes + ['balance' => 500]);
        $this->entry(-100, '2026-12-02', ['account_id' => $id]);
        self::assertSame(1000.0, $this->total());
    }

    public static function excludedWallets(): array
    {
        return [
            [['archived' => true]], [['exclude_from_stats' => true]], [['deleted_at' => '2026-11-01']],
            [['workspace_id' => 2]], [['installement' => true]],
        ];
    }

    #[DataProvider('ignoredEntries')]
    public function testIgnoresIneligiblePlans(array $attributes): void
    {
        $this->entry(-100, '2026-12-02', $attributes);
        self::assertSame(1000.0, $this->total());
    }

    public static function ignoredEntries(): array
    {
        return [
            [['workspace_id' => 2]], [['confirmed' => false]], [['exclude_from_stats' => true]],
            [['deleted_at' => '2026-11-01']], [['type' => 'saving']], [['type' => 'debit']],
        ];
    }

    public function testIncludesFixedAndPercentageInstallmentsOnlyWhenDueInTheFundedWallet(): void
    {
        $this->card(['invoice_date' => '2026-12-06']);
        $this->card(['balance' => -123.45, 'installement_type' => 'percentage', 'installement_value' => 12.5, 'invoice_date' => '2026-12-07']);
        $this->card(['invoice_date' => '2026-12-01', 'payment_account' => null]);
        $this->card(['invoice_date' => '2026-12-01', 'archived' => true]);
        self::assertSame(900.0, $this->total('2026-11-30', ['timezone' => 'Europe/Rome']));
        self::assertSame(884.57, $this->total('2026-12-07', ['timezone' => 'Europe/Rome']));

        $other = $this->wallet(['uuid' => 'unfunded-wallet', 'balance' => 300]);
        self::assertSame(300.0, $this->total('2026-12-07', ['wallet' => (string) $other]));
    }

    public function testCapsTheInstallmentAtTheRemainingDebtAndAllowsNegativeForecasts(): void
    {
        $this->card(['balance' => -40]);
        $this->entry(-1200, '2026-12-02');
        self::assertSame(-240.0, $this->total());
    }

    public function testEmptyWorkspaceReturnsNoCurrencyBalances(): void
    {
        $this->db->table('wallets')->delete();
        self::assertSame([], $this->summaries(['2026-11-30'])[0]['balances']);
    }

    #[DataProvider('invalidRequests')]
    public function testRejectsInvalidRequests(array $body): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/weekly-balances')->withParsedBody($body);
        $response = (new StatsController())->weeklyBalances($request, new Response(), ['wsid' => 'current-workspace']);
        self::assertSame(400, $response->getStatusCode());
    }

    public static function invalidRequests(): array
    {
        return [
            [[]], [['weeks' => []]], [['weeks' => '2026-11-30']], [['weeks' => [1]]],
            [['weeks' => ['2026-12-01']]], [['weeks' => ['2026-02-30']]], [['weeks' => ['invalid']]],
            [['weeks' => array_fill(0, 65, '2026-11-30')]],
            [['weeks' => ['2026-11-30'], 'timezone' => 'invalid']],
            [['weeks' => ['2026-11-30'], 'wallet' => []]],
        ];
    }

    private function wallet(array $attributes): int
    {
        return $this->db->table('wallets')->insertGetId($attributes);
    }

    private function card(array $attributes): void
    {
        $this->wallet($attributes + [
            'type' => 'credit-card-revolving', 'balance' => -500, 'installement' => true,
            'installement_value' => 100, 'payment_account' => 1, 'invoice_date' => '2026-12-03',
        ]);
    }

    private function entry(float $amount, string $date, array $attributes = []): void
    {
        $this->db->table('entries')->insert($attributes + [
            'amount' => $amount, 'date_time' => Carbon::parse($date, 'UTC')->utc()->toAtomString(),
        ]);
    }

    private function total(string $week = '2026-11-30', array $options = []): float
    {
        return (float) $this->summaries([$week], $options)[0]['balances'][0]['total'];
    }

    private function summaries(array $weeks, array $options = []): array
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/weekly-balances')
            ->withParsedBody($options + ['weeks' => $weeks, 'timezone' => 'UTC']);
        $response = (new StatsController())->weeklyBalances($request, new Response(), ['wsid' => 'current-workspace']);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        return json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR)['weeks'];
    }
}
