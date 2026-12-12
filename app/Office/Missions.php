<?php

namespace App\Office;

use App\Jobs\RunAgent;
use App\Models\AgentRun;
use App\Models\Goal;
use App\Models\Message;
use App\Models\Mission;
use App\Models\Scorecard;
use App\Models\Setting;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * What makes the office work without anyone chatting (owner, 2026-12-12): missions wake
 * their manager when their time comes, and a goal that falls behind with nothing working
 * on it wakes its owner. Both run from office:tick, a few turns per beat at most.
 */
class Missions
{
    /** Mission turns per beat, so one beat never runs for long or spends much. */
    public const PER_BEAT = 2;

    /** A goal that stays behind is raised again after this many days, not every morning. */
    public const ALERT_EVERY_DAYS = 3;

    public function __construct(private Team $team, private Spending $spending) {}

    /**
     * Wake the missions whose time has come. Returns their ids.
     *
     * @return list<int>
     */
    public function wakeDue(): array
    {
        $woken = [];
        $due = Mission::whereIn('status', [Mission::OPEN, Mission::BLOCKED])->whereNotNull('wake_at')->where('wake_at', '<=', now())
            ->orderBy('wake_at')->limit(self::PER_BEAT * 3)->get();
        foreach ($due as $mission) {
            if (count($woken) >= self::PER_BEAT) {
                break;
            }
            // A paused manager's missions, or one already busy in the room, wait.
            if ($this->team->isPaused($mission->agent) || ! $this->team->exists($mission->agent) || $this->busy($mission->channel())) {
                continue;
            }
            // Self-started work stops when the money is short: the reserve is for what cannot wait.
            if (in_array($this->spending->modeFor($mission->agent), [Spending::RESERVE, Spending::STOPPED], true)) {
                $mission->update(['wake_at' => now()->addHours(12)]);

                continue;
            }
            $this->wake($mission);
            $woken[] = $mission->id;
        }

        return $woken;
    }

    /**
     * Once a day after the morning numbers: every goal that is behind and has no mission
     * working on it wakes its manager in the managers room, to start one or say why not.
     *
     * @return list<int> the goals raised
     */
    public function raiseBehindGoals(): array
    {
        $card = Scorecard::latest();
        if ($card === null || $card->day->toDateString() !== now('Asia/Bahrain')->toDateString()) {
            return [];
        }
        $raised = [];
        foreach (Goal::where('status', Goal::ACTIVE)->orderBy('id')->get() as $goal) {
            $key = 'goal_alert:'.$goal->id;
            $last = Setting::read($key);
            if (! $goal->progress($card)['behind'] || $this->team->isPaused($goal->agent) || ! $this->team->exists($goal->agent)
                || $goal->missions()->whereIn('status', [Mission::OPEN, Mission::BLOCKED])->exists()
                || ($last !== null && now()->diffInDays($last, true) < self::ALERT_EVERY_DAYS)) {
                continue;
            }
            Setting::write($key, now()->toIso8601String());
            $body = "**Goal behind: {$goal->title}**\n\n".$goal->line($card)."\n\n"
                .$this->team->title($goal->agent).', no mission is working on this goal. Look at why (read the ERP), then start a mission with mission_start, or say here why not.';
            $this->runIn(Message::MANAGERS, $goal->agent, $body, 'Goal behind: waking up');
            $raised[] = $goal->id;
        }

        return $raised;
    }

    private function wake(Mission $mission): void
    {
        // The default if the turn says nothing: wake again in 48 hours (the agent's own
        // mission_next / mission_waiting / mission_close replaces it).
        $mission->update(['wake_at' => now()->addHours(Mission::DEFAULT_WAKE_HOURS), 'turns' => $mission->turns + 1]);
        $card = Scorecard::latest();
        $body = '**Wake-up'.($mission->status === Mission::BLOCKED ? ': check what you were waiting for' : '').'**'
            .($mission->goal ? "\n".$mission->goal->line($card) : '')
            ."\nNext step you set: ".($mission->next_step ?: '(none)')
            .($mission->status === Mission::BLOCKED ? "\nWaiting for: ".$mission->blocked_on : '')
            ."\n\nDo it now with your tools, write here what you did and found, then end with mission_next, mission_waiting or mission_close.";
        $failed = $this->runIn($mission->channel(), $mission->agent, $body, 'Mission wake-up');
        if ($failed) {
            // The AI service failed: try again in two hours, not in two days.
            $mission->refresh()->update(['wake_at' => now()->addHours(2)]);
        }
    }

    /** Post an automatic message and let the agent answer it now. Returns whether the turn failed. */
    private function runIn(string $channel, string $agent, string $body, string $step): bool
    {
        $message = Message::create(['channel' => $channel, 'owner_id' => null, 'user_id' => null, 'body' => $body]);
        $run = AgentRun::create([
            'agent' => $agent, 'channel' => $channel, 'owner_id' => null, 'message_id' => $message->id,
            'status' => AgentRun::WAITING, 'step' => $step, 'heartbeat_at' => now(),
        ]);
        try {
            app()->call([new RunAgent($run), 'handle']);
        } catch (Throwable $e) {
            Log::error('Mission turn failed', ['channel' => $channel, 'error' => $e->getMessage()]);
        }

        return $run->fresh()?->status === AgentRun::FAILED;
    }

    private function busy(string $channel): bool
    {
        return AgentRun::where('channel', $channel)->whereIn('status', [AgentRun::WAITING, AgentRun::WORKING])->exists();
    }
}
