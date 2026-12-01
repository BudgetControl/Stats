<?php
namespace Budgetcontrol\Stats\Controller;

use Brick\Math\BigNumber;
use Brick\Math\BigInteger;
use Illuminate\Support\Carbon;
use Webit\Wrapper\BcMath\BcMathNumber;
use Budgetcontrol\Stats\Helpers\PercentCalculator;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Budgetcontrol\Stats\Domain\Repository\StatsRepository;
use Budgetcontrol\Stats\Domain\Entity\TableChart\TableChart;
use Budgetcontrol\Stats\Domain\Repository\ExpensesRepository;
use Budgetcontrol\Stats\Domain\Repository\IncomingRepository;
use Budgetcontrol\Stats\Domain\Entity\TableChart\TableRowChart;
use Budgetcontrol\Stats\Domain\Repository\DebitRepository;
use Budgetcontrol\Stats\Domain\Repository\PlannedEntryRepository;
use Budgetcontrol\Stats\Domain\Repository\SavingRepository;
use Budgetcontrol\Stats\Services\StatsService;
use Budgetcontrol\Stats\Services\WeeklyBalanceService;
use Budgetcontrol\Stats\Domain\ValueObjects\Stats\TotalInstallementValue;

class StatsController extends Controller {

    public function weeklyBalances(Request $request, Response $response, $arg): Response
    {
        $body = $request->getParsedBody();
        if (!is_array($body) || !isset($body['weeks']) || !is_array($body['weeks'])
            || !is_string($body['timezone'] ?? 'UTC')
            || (isset($body['wallet']) && (!is_string($body['wallet']) || strlen($body['wallet']) > 64))) {
            return response(['message' => 'Invalid weekly balance request'], 400);
        }
        try {
            return response((new WeeklyBalanceService())->summaries(
                $arg['wsid'], $body['weeks'], $body['timezone'] ?? 'UTC', $body['wallet'] ?? null
            ));
        } catch (\InvalidArgumentException $exception) {
            return response(['message' => $exception->getMessage()], 400);
        }
    }

    public function incomingOfCurrentMonth(Request $request, Response $response, $arg) {
        
        $startDate = Carbon::now()->firstOfMonth();
        $endDate = Carbon::now()->lastOfMonth();

        $repository = new IncomingRepository($arg['wsid'],$startDate,$endDate);
        $currentAmount = $repository->statsIncoming()['total'];

        $repository = new IncomingRepository($arg['wsid'],$startDate->modify("-1 month"),$endDate->modify("-1 month"));
        $previusAMount = $repository->statsIncoming()['total'];

        return response([
            "percentage" => round(PercentCalculator::calculatePercentage('margin_percentage', $previusAMount, $currentAmount)),
            "total" => (float) $currentAmount,
            "total_passed" => $previusAMount,
        ],200);
    }

    public function expensesOfCurrentMonth(Request $request, Response $response, $arg) {

        $startDate = Carbon::now()->firstOfMonth();
        $endDate = Carbon::now()->lastOfMonth();

        $repository = new ExpensesRepository($arg['wsid'],$startDate,$endDate);
        $currentAmount = $repository->statsExpenses()['total'];

        $repository = new ExpensesRepository($arg['wsid'],$startDate->modify("-1 month"),$endDate->modify("-1 month"));
        $previusAMount = $repository->statsExpenses()['total'];

        return response([
            "percentage" => round(PercentCalculator::calculatePercentage('margin_percentage', $previusAMount, $currentAmount,) * -1 ),
            "total" => (float) $currentAmount,
            "total_passed" => $previusAMount,
        ],200);

    }

    public function debitsOfCurrentMonth(Request $request, Response $response, $arg) {

        $startDate = Carbon::now()->firstOfMonth();
        $endDate = Carbon::now()->lastOfMonth();

        $repository = new DebitRepository($arg['wsid'],$startDate,$endDate);
        $currentAmount = $repository->statsDebits()['total'];

        $repository = new DebitRepository($arg['wsid'],$startDate->modify("-1 month"),$endDate->modify("-1 month"));
        $previusAMount = $repository->statsDebits()['total'];

        return response([
            "percentage" => round(PercentCalculator::calculatePercentage('margin_percentage', $previusAMount, $currentAmount)),
            "total" => (float) $currentAmount,
            "total_passed" => $previusAMount,
        ],200);

    }

    public function totalNegativeDebits(Request $request, Response $response, $arg) {

        $startDate = Carbon::now();
        $endDate = Carbon::now();

        $repository = new DebitRepository($arg['wsid'],$startDate,$endDate);
        $currentAmount = $repository->totalNegativeStatsDebits()['total'];

        return response([
            "total" => (float) $currentAmount,
        ],200);
    }

    public function totalPositiveDebits(Request $request, Response $response, $arg) {

        $startDate = Carbon::now();
        $endDate = Carbon::now();

        $repository = new DebitRepository($arg['wsid'],$startDate,$endDate);
        $currentAmount = $repository->totalPositiveStatsDebits()['total'];

        return response([
            "total" => (float) $currentAmount,
        ],200);
    }


    public function totalOfCurrentMonth(Request $request, Response $response, $arg) {

        $startDate = Carbon::now()->firstOfMonth();
        $endDate = Carbon::now()->lastOfMonth();

        $repository = new StatsRepository(
            $arg['wsid'],
            $startDate,
            $endDate
        );
        $result = $repository->total();

        return response($result,200);

    }

    public function wallets(Request $request, Response $response, $arg) {

        $startDate = Carbon::now()->firstOfMonth();
        $endDate = Carbon::now()->lastOfMonth();

        $repository = new StatsRepository(
            $arg['wsid'],
            $startDate,
            $endDate
        );
        $result = $repository->wallets();

        return response($result,200);

    }

    public function health(Request $request, Response $response, $arg) {

        $repository = new StatsRepository(
            $arg['wsid'],
            Carbon::now()->firstOfMonth(),
            Carbon::now()->lastOfMonth()
        );
        $result = $repository->health();

        return response($result,200);

    }

    public function totalPlannedOfCurrentMonth(Request $request, Response $response, $arg) {

        $startDate = Carbon::now()->startOfMonth();
        $endDate = $startDate->copy()->addMonth();

        $service = new StatsService(
            $arg['wsid'],
            $startDate,
            $endDate
        );
        $values = $service->willArriveAtTheEndOfTheMonth();
        $total = $values->get();

        return response(['total' => $total->toFloat()],200);
    }

    public function entries(Request $request, Response $response, $arg) {

        $body = $request->getParsedBody();

        $startDate = Carbon::parse($body['date']['start']) ?? Carbon::now()->firstOfMonth();
        $endDate = Carbon::parse($body['date']['end']) ?? Carbon::now()->lastOfMonth();

        $options = [
            'types' => $body['type'] ?? 'expenses',
            'categories' => $body['categories'] ?? [],
            'accounts' => $body['accounts'] ?? [],
            'tags' => $body['tags'] ?? [],
            'payment_methods' => $body['payment_methods'] ?? [],
            'currencies' => $body['currencies'] ?? null,
        ];

        $entriesRepository = new StatsRepository($arg['wsid'], $startDate, $endDate);
        $entries = $entriesRepository->statsByFilters($options);

        $tableChart = new TableChart();

        foreach ($entries as $entry) {
            $tableChart->addRows(
                new TableRowChart(
                    $entry->total,
                    null,
                    $entry->category_slug,
                    $entry->category_type
                )
            );
        }

        return response($tableChart->toArray(),200);

    }

    public function averageExpenses(Request $request, Response $response, $arg) {

        // get the current month number
        $months = Carbon::now()->month;
        $startDate = Carbon::now()->firstOfYear();
        $endDate = Carbon::now()->lastOfYear();

        $repository = new ExpensesRepository($arg['wsid'],$startDate,$endDate);
        $currentAmount = round($repository->statsExpenses()['total'] / $months);

        return response([
            "total" => (float) $currentAmount,
        ],200);

    }

    public function averageIncoming(Request $request, Response $response, $arg) {

        $months = Carbon::now()->month;
        $startDate = Carbon::now()->firstOfYear();
        $endDate = Carbon::now()->lastOfYear();

        $repository = new IncomingRepository($arg['wsid'],$startDate,$endDate);
        $currentAmount = round($repository->statsIncoming()['total'] / $months);

        return response([
            "total" => (float) $currentAmount,
        ],200);

    }

     public function averageSavings(Request $request, Response $response, $arg) {

        $months = Carbon::now()->month;
        $startDate = Carbon::now()->firstOfYear();
        $endDate = Carbon::now()->lastOfYear();

        $repository = new SavingRepository(
            $arg['wsid'],
            $startDate,
            $endDate
        );
        $result = $repository->statsSevings('savings');
        $total = $result['total'];
        $currentAmount = round($total / $months);

        return response([
            "total" => (float) $currentAmount,
        ],200);

    }

    /**
     * Calculate the average savings.
     *
     * @param Request $request The HTTP request object.
     * @param Response $response The HTTP response object.
     * @param mixed $arg Additional arguments.
     * @return Response
     */
    public function totalLoanInstallmentsOfCurrentMonth(Request $request, Response $response, $arg): Response {

        $startDate = Carbon::now()->startOfMonth();
        $endDate = $startDate->copy()->addMonth();

        $repository = new PlannedEntryRepository(
            $arg['wsid'],
            $startDate,
            $endDate
        );
        $result = $repository->getPlanedMonthlyExpenses();

        $creditCards = $repository->loanOfCreditCards();
        $total = (new BcMathNumber($result['total']))->sub((new TotalInstallementValue($creditCards))->value());

        return response([
            "total" => $total->toFloat(),
        ],200);

    }

    /**
     * Calculate the total planned remaining amount for the current month.
     *
     * @param Request $request The HTTP request object.
     * @param Response $response The HTTP response object.
     * @param mixed $arg Additional arguments.
     * @return Response The HTTP response object.
     */
    public function totalPlannedRemainingOfCurrentMonth(Request $request, Response $response, $arg): Response {

        $startDate = Carbon::now()->firstOfMonth();
        $endDate = Carbon::now()->lastOfMonth();

        $repository = new StatsRepository(
            $arg['wsid'],
            $startDate,
            $endDate
        );
        $result = $repository->plannedExpenses();

        return response([
            "total" => (float) $result->total
        ],200);

    }

    /**
     * Calculate the total planned monthly entry.
     *
     * @param Request $request The HTTP request object.
     * @param Response $response The HTTP response object.
     * @param mixed $arg Additional arguments.
     * @return void
     */
    public function totalPlannedMonthlyEntry(Request $request, Response $response, $arg) {

        $startDate = Carbon::now()->firstOfMonth();
        $endDate = Carbon::now()->lastOfMonth();

        $repository = new PlannedEntryRepository(
            $arg['wsid'],
            $startDate,
            $endDate
        );
        $monthly = $repository->getPlanedMonthlyExpenses();
        $weekly = $repository->getPlanedWeeklyExpenses();
        $daily = $repository->getPlanedDailyExpenses();

        // Calculate the total planned entry.
        // Moltiplique the weekly and daily planned expenses by the number of weeks and days in the month.
        $totalMonthly = $monthly['total'];

        //check if the month has 4 or 5 weeks
        $weeks = $this->weeksInMonth(date('m'), date('Y'));
        $totalWeekly = $weekly['total'] * $weeks;

        //check if the month has 30 or 31 days
        $days = $this->daysInMonth(date('m'), date('Y'));
        $totalDaily = $daily['total'] * $days;

        $total = new BcMathNumber($totalMonthly);
        $total = $total->add($totalWeekly);
        $total = $total->add($totalDaily);

        return response([
            "total" => $total->toFloat(),
        ],200);

    }
    
}
