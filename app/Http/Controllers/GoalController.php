<?php

namespace App\Http\Controllers;

use App\Models\Goal;
use App\Models\Message;
use App\Models\Mission;
use App\Models\Scorecard;
use App\Office\Scorecard\ScorecardMaker;
use App\Office\Team;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Goals (owner, 2026-12-12): the boss sets a monthly target on a scorecard number and
 * names the manager who owns it; the managers run missions towards it by themselves.
 * Each mission has a room the boss reads and can speak in.
 */
class GoalController extends Controller
{
    public function index(Team $team): View
    {
        return view('goals.index', [
            'team' => $team,
            'card' => Scorecard::latest(),
            'goals' => Goal::orderByRaw("status = 'active' desc")->orderBy('id')->get(),
            'missions' => Mission::orderByRaw("status in ('open', 'blocked') desc")->orderByDesc('id')->limit(100)->get()->groupBy(fn (Mission $mission): string => (string) $mission->goal_id),
            'metrics' => ScorecardMaker::METRICS,
            'managers' => collect($team->managers())->mapWithKeys(fn (string $agent): array => [$agent => $team->label($agent)])->all(),
        ]);
    }

    public function store(Request $request, Team $team): RedirectResponse
    {
        Goal::create([...$this->validated($request, $team), 'status' => Goal::ACTIVE]);

        return to_route('goals')->with('status', 'Goal added. Its manager reads it from their next turn.');
    }

    public function update(Request $request, Goal $goal, Team $team): RedirectResponse
    {
        $goal->update([...$this->validated($request, $team), 'status' => $request->boolean('paused') ? Goal::PAUSED : Goal::ACTIVE]);

        return to_route('goals')->with('status', 'Goal saved.');
    }

    public function mission(Request $request, Mission $mission, Team $team): View
    {
        $room = Message::with(['user', 'files'])->visibleIn($mission->channel(), $request->user())
            ->orderByDesc('id')->limit(200)->get()->reverse()->values()
            ->map(fn (Message $message): array => StateController::shape($message, $team))->all();

        return view('goals.mission', [
            'team' => $team,
            'mission' => $mission,
            'card' => Scorecard::latest(),
            'officeData' => [
                'history' => [$mission->channel() => $room],
                'reads' => [],
                'historyUrl' => route('office.history'),
                'stateUrl' => route('office.state'),
                'chatUrl' => route('office.chat'),
                'mentions' => $team->mentionable(),
            ],
        ]);
    }

    /** The boss stops a mission: it never wakes again. */
    public function drop(Mission $mission): RedirectResponse
    {
        if ($mission->isLive()) {
            $mission->update(['status' => Mission::DROPPED, 'result' => 'Stopped by the owner.', 'wake_at' => null]);
        }

        return to_route('goals.mission', $mission)->with('status', 'Mission stopped. It will not wake up again.');
    }

    /**
     * @return array{title: string, metric: string, target: float, agent: string}
     */
    private function validated(Request $request, Team $team): array
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:150'],
            'metric' => ['required', Rule::in(array_keys(ScorecardMaker::METRICS))],
            'target' => ['required', 'numeric', 'min:0.001', 'max:100000000'],
            'agent' => ['required', Rule::in($team->managers())],
        ]);

        return ['title' => $data['title'], 'metric' => $data['metric'], 'target' => (float) $data['target'], 'agent' => $data['agent']];
    }
}
