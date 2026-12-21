<?php declare(strict_types=1);

namespace Budgetcontrol\Stats\Domain\Repository;

use Budgetcontrol\Library\Entity\Wallet as WalletType;
use Budgetcontrol\Stats\Domain\Model\Wallet;
use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as DB;

final class WeeklyBalanceRepository extends StatsRepository
{
    public function includedWallets(?string $wallet): array
    {
        $query = DB::table('aggregated_balances')->where('workspace_id', $this->wsId)
            ->whereNull('deleted_at')->where('archived', false)
            ->where('exclude_from_stats', false)->where('installement', false);

        if ($wallet !== null) {
            $query->where(ctype_digit($wallet) ? 'id' : 'uuid', $wallet);
        }

        return $query->get(['id', 'currency', 'balance'])->all();
    }

    /** Aggregate all matching movements, independently of the entries-list pagination. */
    public function adjustments(array $cutoffs, Carbon $now, array $walletIds): array
    {
        if ($walletIds === []) return [];

        $columns = [];
        $bindings = [];
        $plannedStart = $now->copy()->startOfMonth()->utc();
        foreach (array_values($cutoffs) as $index => $cutoff) {
            $case = "WHEN e.planned = false AND e.type <> 'saving' AND e.date_time >= ? THEN -e.amount";
            $bindings[] = $cutoff->copy()->utc()->toAtomString();
            if ($cutoff->gt($now)) {
                $case .= " WHEN e.planned = true AND e.exclude_from_stats = false
                    AND e.type IN ('expenses', 'incoming', 'transfer')
                    AND e.date_time >= ? AND e.date_time < ? THEN e.amount";
                $bindings[] = $plannedStart->toAtomString();
                $bindings[] = $cutoff->copy()->utc()->toAtomString();
            }
            $columns[] = "COALESCE(SUM(CASE $case ELSE 0 END), 0) AS week_$index";
        }

        $earliest = $plannedStart->copy();
        foreach ($cutoffs as $cutoff) {
            if ($cutoff->lt($earliest)) $earliest = $cutoff->copy()->utc();
        }

        return DB::table('entries as e')->join('wallets as w', 'w.id', '=', 'e.account_id')
            ->where('e.workspace_id', $this->wsId)->whereColumn('e.workspace_id', 'w.workspace_id')
            ->whereIn('w.id', $walletIds)->whereNull('e.deleted_at')->where('e.confirmed', true)
            ->where('e.date_time', '>=', $earliest->toAtomString())
            ->select('w.currency')->selectRaw(implode(', ', $columns), $bindings)
            ->groupBy('w.currency')->get()->all();
    }

    public function installmentWallets(array $paymentAccounts): array
    {
        if ($paymentAccounts === []) return [];

        return Wallet::where('workspace_id', $this->wsId)
            ->whereNull('deleted_at')->where('archived', false)->where('exclude_from_stats', false)
            ->where('type', WalletType::creditCardRevolving->value)->where('installement', true)
            ->where('balance', '<', 0)->whereIn('payment_account', $paymentAccounts)->get()->all();
    }

    public function currencySymbols(array $ids): array
    {
        $numericIds = array_values(array_filter($ids, static fn ($id) => ctype_digit((string) $id)));
        return $numericIds === [] ? [] : DB::table('currencies')->whereIn('id', $numericIds)->pluck('icon', 'id')->all();
    }
}
