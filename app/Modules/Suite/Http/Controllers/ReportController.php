<?php

namespace App\Modules\Suite\Http\Controllers;

use App\Modules\Suite\Services\ReportService;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteContext;
use App\Modules\Suite\Support\SuiteReports;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The workspace's reports, wherever the numbers live.
 *
 * Reading a report is reading the app it comes from; the platform reports read
 * the workspace itself, so any seat may open them.
 */
class ReportController extends SuitePrimitiveController
{
    public function __construct(private readonly ReportService $reports) {}

    public function index(SuiteContext $context): JsonResponse
    {
        $catalogue = [];

        foreach (SuiteReports::slugs() as $slug) {
            if (! SuiteReports::isPlatform($slug)) {
                // A report is only listed for the apps this person can read.
                try {
                    $context->require(SuiteReports::app($slug), SuiteAccess::ACTION_READ);
                } catch (HttpException) {
                    continue;
                }
            }

            $catalogue[] = [
                'slug' => $slug,
                'title' => SuiteReports::title($slug),
                'app' => SuiteReports::app($slug),
                'app_label' => SuiteReports::appLabel($slug),
                'group' => (string) (SuiteReports::report($slug)['group'] ?? SuiteReports::GROUP_RUNNING),
                'description' => (string) (SuiteReports::report($slug)['description'] ?? ''),
                'columns' => SuiteReports::columns($slug),
                'takes_period' => SuiteReports::takesPeriod($slug),
            ];
        }

        return response()->json([
            'reports' => $catalogue,
            'window_days' => ReportService::DEFAULT_WINDOW_DAYS,
        ]);
    }

    public function show(Request $request, SuiteContext $context, string $report): JsonResponse
    {
        $this->authorizeReport($context, $report);

        return response()->json($this->reports->run(
            $context->workspace(),
            $report,
            $this->params($request),
        ));
    }

    public function export(Request $request, SuiteContext $context, string $report): Response
    {
        $this->authorizeReport($context, $report);

        $csv = $this->reports->csv($context->workspace(), $report, $this->params($request));
        $name = str_replace('.', '_', $report);

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="atutu-'.$name.'.csv"',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function params(Request $request): array
    {
        return $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'limit' => ['nullable', 'integer', 'between:1,20000'],
        ]);
    }

    private function authorizeReport(SuiteContext $context, string $slug): void
    {
        abort_unless(SuiteReports::has($slug), 404, 'There is no report by that name here.');

        if (SuiteReports::isPlatform($slug)) {
            $context->require(SuiteReports::PLATFORM, SuiteAccess::ACTION_READ);

            return;
        }

        $this->gateApp($context, SuiteReports::app($slug), SuiteAccess::ACTION_READ);
    }
}
