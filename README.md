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

The dashboard downloads monthly or annual PDFs through `GET /api/stats/reports/expenses` on Gateway. Pass `period` as `YYYY-MM` or `YYYY`, with optional `timezone` and `locale`. Set the same `API_SECRET` on Stats and Gateway to authorize this internal request. The report uses confirmed expenses and groups currencies separately.

## License

This project is licensed under the [MIT License](LICENSE).
