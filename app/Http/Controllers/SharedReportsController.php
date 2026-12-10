<?php

namespace App\Http\Controllers;

use App\Models\MonthlyReport;
use App\Office\OfficeSwitch;
use App\Office\Team;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * This office's managers' monthly reports, for the owner's other offices only (owner,
 * 2026-12-10: "know the market and what else we are capable of, and think wider").
 * Only the monthly reports: never chats, facts, questions or settings. The caller must
 * hold the key every office shares (OFFICES_KEY).
 */
class SharedReportsController extends Controller
{
    public function __invoke(Request $request, Team $team): JsonResponse
    {
        $key = (string) $request->bearerToken();
        if (! OfficeSwitch::ready() || ! hash_equals(OfficeSwitch::keyFor('shared-reports'), $key)) {
            return response()->json(['error' => 'Not allowed.'], 403);
        }

        $label = fn (string $agent): string => $team->exists($agent) ? $team->label($agent) : $agent;
        if ($request->filled('report_id')) {
            $report = MonthlyReport::find((int) $request->query('report_id'));

            return $report === null
                ? response()->json(['error' => 'No such report.'], 404)
                : response()->json(['office' => config('office.company.name'), 'by' => $label($report->agent), 'month' => $report->month, 'title' => $report->title, 'body' => mb_substr((string) $report->body, 0, 30000)]);
        }

        return response()->json([
            'office' => config('office.company.name'),
            'reports' => MonthlyReport::orderByDesc('month')->orderBy('agent')->limit(60)->get()
                ->map(fn (MonthlyReport $r): array => ['report_id' => $r->id, 'by' => $label($r->agent), 'month' => $r->month, 'title' => $r->title])->all(),
        ]);
    }
}
