<?php declare(strict_types=1);

namespace Budgetcontrol\Stats\Test;

use Budgetcontrol\Stats\Domain\Repository\StatsRepository;
use Budgetcontrol\Stats\Domain\Repository\WeeklyBalanceRepository;
use Carbon\Carbon;
use Phinx\Db\Adapter\SQLiteAdapter;
use Symfony\Component\Console\Output\NullOutput;

require_once (getenv('BUDGETCONTROL_BALANCE_MIGRATION') ?: __DIR__ . '/../../Schema-Registry-Service/resources/migrations/20261221000000_calculate_manual_wallet_balances.php');

final class CalculatedWalletBalanceTest extends InMemoryDatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $pdo = $this->db->getConnection()->getPdo();
        $pdo->exec('CREATE TABLE workspaces (id INTEGER PRIMARY KEY, uuid TEXT)');
        $pdo->exec("INSERT INTO workspaces VALUES (1, 'workspace')");
        $pdo->exec('CREATE TABLE wallets (id INTEGER PRIMARY KEY, uuid TEXT, workspace_id INTEGER DEFAULT 1,
            currency INTEGER DEFAULT 1, type TEXT DEFAULT \'bank\', balance DECIMAL(20,2),
            installement BOOLEAN DEFAULT false, installement_value DECIMAL(20,2), installement_type TEXT DEFAULT \'fixed\',
            payment_account INTEGER, invoice_date TEXT, archived BOOLEAN DEFAULT false, exclude_from_stats BOOLEAN DEFAULT false, deleted_at TEXT)');
        $pdo->exec('CREATE TABLE entries (id INTEGER PRIMARY KEY, account_id INTEGER, workspace_id INTEGER DEFAULT 1,
            type TEXT, amount DECIMAL(20,2), confirmed BOOLEAN DEFAULT true, planned BOOLEAN DEFAULT false, deleted_at TEXT)');
        $pdo->exec('CREATE TABLE sync_account_settings (account_id INTEGER, workspace_id INTEGER)');
        $pdo->exec('CREATE VIEW aggregated_balances AS SELECT * FROM wallets');
        $migration = new \CalculateManualWalletBalances('test', 20261221000000, null, new NullOutput());
        $migration->setAdapter(new SQLiteAdapter(['adapter' => 'sqlite', 'connection' => $pdo, 'name' => ':memory:'], null, new NullOutput()));
        $migration->up();
        $pdo->exec("INSERT INTO wallets (id, uuid, balance, opening_balance) VALUES (1,'manual',999,500),(2,'bank',1500,0)");
        $pdo->exec("INSERT INTO wallets (id, uuid, type, balance, opening_balance, installement, payment_account, installement_value)
            VALUES (3,'card','credit-card-revolving',-999,-500,true,1,100)");
        $pdo->exec('INSERT INTO sync_account_settings VALUES (2,1)');
        $pdo->exec("INSERT INTO entries (account_id,type,amount) VALUES (1,'incoming',100),(1,'expenses',-20),(2,'expenses',-700),(3,'transfer',200)");
    }

    public function testTotalsAndWeeklyBalancesUseCalculatedManualBalancesAndBankSnapshots(): void
    {
        $start = Carbon::parse('2026-12-01');
        $end = Carbon::parse('2027-01-01');
        self::assertSame(2080.0, (new StatsRepository('workspace', $start, $end))->total()['total']);
        $wallets = (new WeeklyBalanceRepository('workspace', $start, $end))->includedWallets(null);
        self::assertSame([580.0, 1500.0], array_map(static fn ($w) => (float) $w->balance, $wallets));
    }

    public function testInstallmentFilteringUsesTheCalculatedDebt(): void
    {
        $repository = new WeeklyBalanceRepository('workspace', Carbon::parse('2026-12-01'), Carbon::parse('2027-01-01'));
        self::assertSame(-300.0, (float) $repository->installmentWallets([1])[0]->balance);
        $this->db->table('entries')->where('account_id', 3)->update(['amount' => 600]);
        self::assertSame([], $repository->installmentWallets([1]));
    }
}
