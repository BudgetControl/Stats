<?php declare(strict_types=1);

namespace Budgetcontrol\Stats\Services;

use Budgetcontrol\Stats\Domain\Repository\WeeklyBalanceRepository;
use Budgetcontrol\Stats\Domain\ValueObjects\Stats\TotalInstallementValue;
use DateTimeZone;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Webit\Wrapper\BcMath\BcMathNumber;

final class WeeklyBalanceService
{
    public function summaries(string $workspace, array $weeks, string $timezone, ?string $wallet = null): array
    {
        if ($weeks === [] || count($weeks) > 64 || !in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            throw new InvalidArgumentException('Provide 1 to 64 Monday dates and a valid timezone');
        }

        $cutoffs = [];
        foreach ($weeks as $week) {
            if (!is_string($week) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $week)) {
                throw new InvalidArgumentException('Invalid week date');
            }
            $start = Carbon::createFromFormat('!Y-m-d', $week, $timezone);
            if ($start->format('Y-m-d') !== $week || !$start->isMonday()) {
                throw new InvalidArgumentException('Week dates must be valid Mondays');
            }
            $cutoffs[$week] = $start->addWeek();
        }

        $now = Carbon::now($timezone);
        $repository = new WeeklyBalanceRepository($workspace, $now->copy(), $now->copy());
        $wallets = $repository->includedWallets($wallet);
        $current = [];
        $accounts = [];
        foreach ($wallets as $account) {
            $currency = (string) $account->currency;
            $accounts[$account->id] = $currency;
            $current[$currency] = ($current[$currency] ?? new BcMathNumber())->add($account->balance);
        }

        $changes = [];
        foreach ($repository->adjustments($cutoffs, $now, array_keys($accounts)) as $row) {
            $changes[(string) $row->currency] = $row;
        }
        $symbols = $repository->currencySymbols(array_keys($current));
        $cards = $repository->installmentWallets(array_keys($accounts));
        $result = [];
        foreach (array_keys($cutoffs) as $index => $week) {
            $cutoff = $cutoffs[$week];
            $forecast = $cutoff->gt($now);
            $totals = [];
            foreach ($current as $currency => $balance) {
                $totals[$currency] = $balance->add($changes[$currency]->{"week_$index"} ?? 0);
            }
            if ($forecast) {
                foreach ($cards as $card) {
                    // Invoice dates are calendar dates, interpreted in the requested timezone.
                    $invoiceDate = $card->getRawOriginal('invoice_date');
                    if ($invoiceDate === null || Carbon::parse($invoiceDate, $timezone)->gte($cutoff)) continue;
                    $currency = $accounts[$card->payment_account];
                    $totals[$currency] = $totals[$currency]->add((new TotalInstallementValue([$card]))->value());
                }
            }
            $balances = [];
            foreach ($totals as $currency => $total) {
                $balances[] = ['currency_id' => (string) $currency, 'symbol' => $symbols[$currency] ?? (string) $currency, 'total' => round($total->toFloat(), 2)];
            }
            $result[] = ['week_start' => $week, 'week_end' => $cutoff->copy()->subDay()->toDateString(), 'forecast' => $forecast, 'balances' => $balances];
        }

        return ['weeks' => $result];
    }
}
