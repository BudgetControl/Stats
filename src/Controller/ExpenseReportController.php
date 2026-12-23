<?php declare(strict_types=1);

namespace Budgetcontrol\Stats\Controller;

use Budgetcontrol\Stats\Domain\Repository\ExpenseReportRepository;
use Budgetcontrol\Stats\Domain\ValueObjects\ExpenseReportPeriod;
use Budgetcontrol\Stats\Services\ExpenseReportBuilder;
use Budgetcontrol\Stats\Services\ExpenseReportPdf;
use Carbon\Carbon;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Symfony\Component\Translation\Exception\NotFoundResourceException;

final class ExpenseReportController
{
    public function download(Request $request, Response $response, array $args): Response
    {
        $secret = (string) env('API_SECRET', '');
        if ($secret === '' || !hash_equals($secret, $request->getHeaderLine('X-API-SECRET'))) {
            return response(['message' => 'Forbidden'], 403);
        }

        $query = $request->getQueryParams();
        $periodValue = $query['period'] ?? null;
        $timezone = $query['timezone'] ?? 'UTC';
        $locale = $query['locale'] ?? 'en';
        if (!is_string($periodValue) || !is_string($timezone) || !is_string($locale)) {
            return response(['message' => 'Invalid report parameters'], 400);
        }
        // Accept regional tags such as "it-IT" or "de_DE": the report copy is keyed by language.
        $locale = strtolower((string) preg_split('/[-_]/', trim($locale))[0]);
        try {
            $period = new ExpenseReportPeriod($periodValue, $timezone);
        } catch (InvalidArgumentException $exception) {
            return response(['message' => $exception->getMessage()], 400);
        }
        try {
            $repository = new ExpenseReportRepository($args['wsid'], Carbon::instance($period->start), Carbon::instance($period->end));
        } catch (NotFoundResourceException $exception) {
            return response(['message' => 'Workspace not found'], 404);
        }
        // Three aggregate queries feed the whole report (period + previous, year, labels).
        $data = (new ExpenseReportBuilder())->build(
            $period,
            $repository->periodTotals($period),
            $repository->yearTotals($period),
            $repository->labelTotals($period),
            $locale
        );
        $pdf = (new ExpenseReportPdf())->render($period, [], $locale, $data);
        $response->getBody()->write($pdf);
        return $response
            ->withHeader('Content-Type', 'application/pdf')
            ->withHeader('Content-Disposition', 'attachment; filename="budgetcontrol-report-' . $period->period . '.pdf"')
            ->withHeader('Cache-Control', 'private, no-store');
    }
}
