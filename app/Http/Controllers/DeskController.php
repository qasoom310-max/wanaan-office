<?php

namespace App\Http\Controllers;

use App\Console\Commands\Tick;
use App\Models\Idea;
use App\Models\Message;
use App\Models\MonthlyReport;
use App\Models\PlanPage;
use App\Models\Question;
use App\Models\Scorecard;
use App\Models\Setting;
use App\Models\WebJob;
use App\Office\Routines;
use App\Office\Spending;
use App\Office\Team;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

/**
 * My desk: the owner's own page, nobody else's (owner, 2026-12-03). Everything that
 * needs the owner in one place: the week's report, the managers' questions, what waits
 * for approval, and the managers room where the owner holds meetings.
 */
class DeskController extends Controller
{
    public function show(Request $request, Team $team, Spending $spending, Routines $routines): View
    {
        $room = Message::with(['user', 'files'])->visibleIn(Message::MANAGERS, $request->user())
            ->orderByDesc('id')->limit(200)->get()->reverse()->values()
            ->map(fn (Message $message): array => StateController::shape($message, $team))->all();

        return view('desk.show', [
            'team' => $team,
            'spending' => $spending,
            'report' => Routines::latestReport(),
            'scorecard' => Scorecard::latest(),
            'coming' => $routines->schedule(),
            'questions' => Question::whereNull('answered_at')->orderBy('id')->get(),
            'ideas' => Idea::whereIn('status', ['wait', 'rethink'])->orderBy('id')->get(),
            'pages' => PlanPage::where('status', 'planned')->orderBy('sort')->orderBy('id')->get(),
            'webJobs' => WebJob::where('status', 'owner')->orderBy('id')->get(),
            'monthly' => MonthlyReport::latest('id')->limit(6)->get(),
            'lastTick' => ($tick = Setting::read(Tick::LAST)) ? Carbon::parse($tick) : null,
            'officeData' => [
                'history' => [Message::MANAGERS => $room],
                'reads' => [],
                'historyUrl' => route('office.history'),
                'stateUrl' => route('office.state'),
                'chatUrl' => route('office.chat'),
                'mentions' => $team->mentionable(),
            ],
        ]);
    }
}
