<?php
declare(strict_types=1);

namespace Budgetcontrol\Stats\Domain\Repository;

use Budgetcontrol\Library\Definition\Period;
use Budgetcontrol\Library\Entity\Entry;
use Illuminate\Database\Capsule\Manager as DB;

class PlannedEntryRepository extends StatsRepository {
    
    /**
     * Retrieves the planned expenses.
     *
     * @return array The planned expenses.
     */
    public function getPlanedMonthlyExpenses(): array {
        $wsId = $this->wsId;
        $expensesLabel = Entry::expenses->value;
        $plannedtypeLabelMonthly = Period::monthly->value;

        $query = "
            SELECT 
                COALESCE(SUM(e.amount), 0) AS total
            FROM 
                planned_entries AS e
            WHERE 
                e.type IN ('$expensesLabel')
                AND e.deleted_at IS NULL
                AND e.planning = '$plannedtypeLabelMonthly'
                AND e.end_date_time >= CURRENT_DATE
                AND e.workspace_id = $wsId;
        ";

        $result = DB::select($query);

        return [
            'total' => $result[0]->total
        ];
    }

    /**
     * Retrieves an array of planned weekly expenses.
     *
     * @return array An array containing the planned weekly expenses.
     */
    public function getPlanedWeeklyExpenses(): array {
        $wsId = $this->wsId;
        $expensesLabel = Entry::expenses->value;
        $plannedtypeLabelWeekly = Period::weekly->value;

        $query = "
            SELECT 
                COALESCE(SUM(e.amount), 0) AS total
            FROM 
                planned_entries AS e
            WHERE 
                e.type IN ('$expensesLabel')
                AND e.deleted_at IS NULL
                AND e.planning = '$plannedtypeLabelWeekly'
                AND e.end_date_time >= CURRENT_DATE
                AND e.workspace_id = $wsId;
        ";

        $result = DB::select($query);

        return [
            'total' => $result[0]->total
        ];
    }

    /**
     * Retrieves an array of planned daily expenses.
     *
     * @return array An array containing the planned daily expenses.
     */
    public function getPlanedDailyExpenses(): array {
        $wsId = $this->wsId;
        $expensesLabel = Entry::expenses->value;
        $plannedtypeLabelDaily = Period::daily->value;

        $query = "
            SELECT 
                COALESCE(SUM(e.amount), 0) AS total
            FROM 
                planned_entries AS e
            WHERE 
                e.type IN ('$expensesLabel')
                AND e.deleted_at IS NULL
                AND e.planning = '$plannedtypeLabelDaily'
                AND e.end_date_time >= CURRENT_DATE
                AND e.workspace_id = $wsId;
        ";

        $result = DB::select($query);

        return [
            'total' => $result[0]->total
        ];
    }

    public function plannedOfPeriod() {
        $wsId = $this->wsId;
        $startDate = $this->startDate->toAtomString();
        $endDate = $this->endDate->toAtomString();
        
        $query = "
            SELECT COALESCE(SUM(e.amount), 0) AS total
            FROM entries AS e
            JOIN wallets AS a ON a.id = e.account_id
            WHERE 
            e.exclude_from_stats = false
            AND e.deleted_at IS NULL
            AND e.confirmed = true
            AND e.planned = true
            AND e.type IN ('expenses', 'incoming', 'transfer')
            AND e.date_time >= ?
            AND e.date_time < ?
            AND e.workspace_id = ?
            AND a.workspace_id = e.workspace_id
            AND a.exclude_from_stats = false
            AND a.deleted_at IS NULL
            AND a.archived = false
            AND a.installement = false;
        ";

        $result = DB::select($query, [$startDate, $endDate, $wsId]);

        return [
            'total' => $result[0]->total
        ];
    }
}
