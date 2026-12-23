# BudgetControl Stats

This repository contains the code of stats about BudgetControl application.

## Prerequisites

- Docker: [Install Docker](https://docs.docker.com/get-docker/)
- Task: [Install Task](https://taskfile.dev/#/installation)

## Getting Started

1. Clone this repository:

    ```bash
    git clone https://github.com/your-username/budgetcontrol-stats.git
    ```

2. Build and run the Docker containers:

    ```bash
    task build:dev
    ```

5. Open your browser and visit [http://localhost:8084](http://localhost:8084) to access the BudgetControl application.

## Build dev enviroment
- docker-compose -f docker-compose.yml -f docker-compose.db.yml up -d
- docker container cp bin/apache/default.conf budgetcontrol-ms-stats:/etc/apache2/sites-available/budgetcontrol.cloud.conf
- docker container exec budgetcontrol-ms-stats service apache2 restart

## Run PHP Tests
- docker exec budgetcontrol-ms-stats bash -c "vendor/bin/phinx rollback -t 0 && vendor/bin/phinx migrate && vendor/bin/phinx seed:run" 
- docker exec budgetcontrol-ms-stats vendor/bin/phpunit test

### Month-end forecast regression tests

With Composer dependencies installed and the PHP SQLite extension enabled:

```bash
vendor/bin/phpunit --no-configuration Test/MonthEndForecastTest.php
```

These tests use an in-memory database and do not require migrations or application data.
The forecast adds outstanding planned cash movements for the current month to the
current balance of included wallets, then subtracts outstanding revolving card
installments due before the next month. Settled movements are already in the balance.
Revolving installments support `installement_type=fixed` (the default) and
`installement_type=percentage`. For percentage installments, `installement_value`
is applied to the current negative balance and rounded to cents on each calculation.

## Contributing

Contributions are welcome! Please read our [Contribution Guidelines](CONTRIBUTING.md) for more information.

## Expense reports

The dashboard downloads monthly or annual PDF reports through `GET /api/stats/reports/expenses` on Gateway. Pass `period` as `YYYY-MM` or `YYYY`, with optional `timezone` and `locale` (`it`, `en`, `de`, `es`, `fr`, fallback `en`; regional tags such as `it-IT` or `de_DE` are reduced to the language). Set the same `API_SECRET` on Stats and Gateway to authorize this internal request. The file is returned as `budgetcontrol-report-{period}.pdf` with `Cache-Control: private, no-store`.

The report covers all settled entry types — expenses, debts (`debit`), income (`incoming`) and savings (`saving`) — with the usual filters (`confirmed = true`, `planned = false`, `exclude_from_stats = false`, not deleted) and semi-open date ranges `[start, end)`. Amounts are normalized to positive values (expenses/saving: `-amount` with `amount < 0`; incoming: `amount > 0`; debit: `ABS(amount)`). The current period is compared with the previous one at the same cutoff (previous month up to the same day/time for monthly reports, previous year for annual reports). Each currency gets its own pages, identified by its ISO code (`currencies.label`, e.g. `EUR`) in headings and by its symbol (`currencies.icon`, e.g. `€`) next to amounts: `1.234,56 €`, or `€1,234.56` in English.

Per currency the report contains:

- a KPI table per type: period total, previous total and change % (green when positive, red when negative, gray when zero);
- the combined annual line chart, January to December, with four series (income green, expenses red, debts amber, savings blue), grid, axis values and legend. Monthly reports show the year of the selected month with future months at zero, plus a period trend chart on the existing weekly buckets; for annual reports the annual chart is the period trend;
- for expenses, debts and income: a category table (category, period amount, previous amount, change %, share %), a horizontal bar chart (top categories, tail grouped as "Other"), a label donut with legend, amounts and percentages followed by a label table (label, period amount, previous amount, change %, share % of the labelled amounts; soft-deleted, archived and foreign-workspace labels are excluded, and an entry counts once per attached label), and the category × 12-month matrix (January–December) with a monthly totals row, like the dashboard table widget. Matrix cells use a compact format so figures never truncate: two decimals below 1, one below 10, integers with thousands separator below 10 000, `k`/`M` suffixes above (locale decimal separator); zero or absent months show an en dash. Category names are localized by slug with the same dictionaries as the PWA (`ExpenseReportCategoryCopy`, fallback English, then the stored name); missing categories are shown as "Uncategorized" (localized);
- savings feed the KPIs and the annual chart only; no individual transactions are listed.

Data comes from three aggregate queries (`ExpenseReportRepository::periodTotals`, `yearTotals`, `labelTotals`, compatible with MySQL, PostgreSQL and SQLite), shaped by `ExpenseReportBuilder` and rendered by `ExpenseReportPdf` on the Dompdf canvas: A4 portrait, repeated header, paginated tables with repeated column headers, page numbers, localized month labels, header dates and number formats (`en`: `1,234.56`; `it`/`de`/`es`: `1.234,56`; `fr`: `1 234,56`). Empty periods render a localized "no data" message.

The legacy expenses-only rendering is preserved: `ExpensesRepository::reportTotals()` and `ExpenseReportPdf::render($period, $rows, $locale)` (without the optional builder data) keep their original behavior.

## License

This project is licensed under the [MIT License](LICENSE).
