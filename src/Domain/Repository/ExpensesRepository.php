<?php

namespace Budgetcontrol\Stats\Domain\Repository;

use DateTime;
use Illuminate\Database\Capsule\Manager as DB;
use Budgetcontrol\Stats\Domain\Model\Workspace;
use Budgetcontrol\Stats\Domain\ValueObjects\Stats\ExpensesCategory;
use Budgetcontrol\Stats\Domain\ValueObjects\ExpenseReportPeriod;
use Symfony\Component\Translation\Exception\NotFoundResourceException;

class ExpensesRepository extends StatsRepository
{

    /** Group settled expenses in one query, using bucket -1 for the comparison period. */
    public function reportTotals(ExpenseReportPeriod $period): array
    {
        $start = $period->start->toDateTimeString();
        $buckets = ['WHEN e.date_time < ? THEN -1'];
        $bindings = [$start];
        foreach ($period->bucketEnds as $index => $end) {
            $buckets[] = "WHEN e.date_time < ? THEN $index";
            $bindings[] = $end->toDateTimeString();
        }
        $case = 'CASE ' . implode(' ', $buckets) . ' END';

        return DB::table('entries as e')
            ->leftJoin('sub_categories as category', 'category.id', '=', 'e.category_id')
            ->leftJoin('currencies as currency', 'currency.id', '=', 'e.currency_id')
            ->where('e.workspace_id', $this->wsId)
            ->where('e.type', 'expenses')->where('e.amount', '<', 0)
            ->where('e.confirmed', true)->where('e.planned', false)
            ->where('e.exclude_from_stats', false)->whereNull('e.deleted_at')
            ->where('e.date_time', '>=', $period->previousStart->toDateTimeString())
            ->where('e.date_time', '<', $period->end->toDateTimeString())
            ->where(fn ($query) => $query->where('e.date_time', '<', $period->previousEnd->toDateTimeString())
                ->orWhere('e.date_time', '>=', $start))
            ->select('e.currency_id', 'currency.label as currency', 'category.id as category_id', 'category.name as category')
            ->selectRaw("$case AS bucket, SUM(-e.amount) AS total", $bindings)
            ->groupBy('e.currency_id', 'currency.label', 'category.id', 'category.name', 'bucket')
            ->orderBy('e.currency_id')->get()->all();
    }

    public function statsExpenses()
    {
        $wsId = $this->wsId;
        $startDate = $this->startDate->toAtomString();
        $endDate = $this->endDate->toAtomString();

        $query = "
            SELECT COALESCE(SUM(e.amount), 0) AS total
            FROM entries AS e
            WHERE e.type IN ('expenses')
            AND e.exclude_from_stats = false
            AND e.deleted_at IS NULL
            AND e.confirmed = true
            AND e.planned = false
            AND e.date_time >= '$startDate'
            AND e.date_time < '$endDate'
            AND e.workspace_id = $wsId;

        ";

        $result = DB::select($query);

        return [
            'total' => $result[0]->total
        ];
    }

    /**
     * Retrieves the expenses associated with a specific category.
     *
     * @param int $categoryId The ID of the category for which to retrieve expenses.
     * @return ExpensesCategory The expenses related to the specified category.
     */
    public function expensesByCategory(int $categoryId): ExpensesCategory
    {
        $wsId = $this->wsId;
        $startDate = $this->startDate->toAtomString();
        $endDate = $this->endDate->toAtomString();

        $query = "
            SELECT 
            c.id AS category_id,
            c.name AS category_name,
            c.slug AS category_slug,
            COALESCE(SUM(e.amount), 0) AS total
        FROM 
            entries AS e
        INNER JOIN 
            categories AS c ON e.category_id = c.id
        WHERE 
            e.category_id = $categoryId
            AND e.type = 'expenses'
            AND e.exclude_from_stats = false
            AND e.deleted_at IS NULL
            AND e.confirmed = true
            AND e.planned = false
            AND e.date_time >= '$startDate'
            AND e.date_time < '$endDate'
            AND e.workspace_id = $wsId
        GROUP BY 
            c.id, c.name, c.slug;

        ";

        $result = DB::select($query);

        return new ExpensesCategory(
            $result[0]->total,
            $result[0]->category_slug,
            $categoryId,
            $result[0]->category_name
        );
    }

    /**
     * Retrieves expenses categorized by all categories.
     *
     * @return array of ExpensesCategory Returns an instance of ExpensesCategory containing the categorized expenses.
     */
    public function expensesByCategories(): array
    {
        $wsId = $this->wsId;
        $startDate = $this->startDate->toAtomString();
        $endDate = $this->endDate->toAtomString();

        $query = "
       SELECT 
            c.id AS category_id,
            c.name AS category_name,
            c.slug AS category_slug,
            COALESCE(SUM(e.amount), 0) AS total
        FROM 
            sub_categories AS c
        LEFT JOIN 
            entries AS e ON e.category_id = c.id
            AND e.type = 'expenses'
            AND e.exclude_from_stats = false
            AND e.deleted_at IS NULL
            AND e.confirmed = true
            AND e.planned = false
            AND e.date_time >= '$startDate'
            AND e.date_time < '$endDate'
            AND e.workspace_id = $wsId
        GROUP BY
            c.id, c.name, c.slug;

        ";

        $result = DB::select($query);

        if (empty($result)) {
            throw new NotFoundResourceException('Something went wrong');
        }

        foreach ($result as $value) {
            $data[$value->category_slug] = new ExpensesCategory(
                $value->total,
                $value->category_slug,
                $value->category_id,
                $value->category_name
            );
        }

        return $data;
    }

    public function expensesByLabels(array $labels = [])
    {
        $wsId = $this->wsId;
        $startDate = $this->startDate->toAtomString();
        $endDate = $this->endDate->toAtomString();

        $addConditions = '';
        if (!empty($labels)) {
            $addConditions .= "AND l.id IN ('" . implode("','", $labels) . "')";
        }

        $query = "
           SELECT 
                l.id AS label_id,
                l.name AS label_name,
                COALESCE(SUM(e.amount), 0) AS total
            FROM 
                entries AS e
            LEFT JOIN 
                entry_labels AS el ON e.id = el.entry_id
            LEFT JOIN 
                labels AS l ON el.labels_id = l.id
            WHERE 
                e.type IN ('expenses')
                AND e.exclude_from_stats = false
                AND e.deleted_at IS NULL
                AND e.confirmed = true
                AND e.planned = false
                AND e.date_time >= '$startDate'
                AND e.date_time < '$endDate'
                AND e.workspace_id = $wsId
                $addConditions
            GROUP BY 
                l.id, l.name;

        ";

        $results = DB::select($query);

        //only labels
        foreach ($results as $key => $value) {
            if ($value->label_name == null) {
                unset($results[$key]);
            }
        }

        return $results;
    }
}
