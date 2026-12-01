# Weekly balances

`POST /{workspaceUuid}/weekly-balances` (Gateway: `/api/stats/weekly-balances`).

```json
{"weeks":["2026-11-30","2026-12-07"],"timezone":"Europe/Rome","wallet":null}
```

`weeks` contains 1–64 Monday dates. Weeks run from local Monday midnight up to
the following Monday, exclusively. `timezone` defaults to UTC. The optional
`wallet` accepts a wallet ID or UUID in the authenticated workspace.

The response contains one item per distinct requested week, in request order:

```json
{"weeks":[{"week_start":"2026-11-30","week_end":"2026-12-06","forecast":true,"balances":[{"currency_id":"1","symbol":"€","total":924.75}]}]}
```

Balances use active, non-deleted wallets included in statistics, excluding
installment wallet balances. Currencies are returned separately, without conversion.
An empty wallet scope returns an empty `balances` array.

- Current/future weeks start from persisted wallet balances, add outstanding,
  confirmed planned cash movements from the current local month through the week
  cutoff, and deduct pending revolving installments due before that cutoff from
  their included funding wallet. Fixed and percentage installments use the existing
  debt-capped, cent-rounded rules. Only known plans and the current pending invoice
  are included; future invoice cycles are not generated here.
- Completed weeks reconstruct the closing balance by reversing confirmed posted
  movements dated after the cutoff. Plans and savings entries do not alter this
  historical balance. Historical results reflect the currently included wallets.
- Posted movements already reflected in wallet balances are never added twice.
  Future-dated posted movements are reversed when they fall beyond the cutoff.

Aggregation covers all matching entries, independently of list pagination.
The Gateway authenticates each request and bypasses its indefinite stats cache
so calendar rollovers and scheduled payments are reflected on refresh.
Unsupported dates, timezones and request shapes return HTTP 400.

Run the isolated regressions without application bootstrap or external services:

```sh
vendor/bin/phpunit --no-configuration --do-not-cache-result Test/MonthEndForecastTest.php Test/WeeklyBalanceTest.php
```
