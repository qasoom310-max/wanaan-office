<?php

namespace App\Office\Tools;

use App\Models\Goal;
use App\Models\Message;
use App\Models\Mission;
use App\Models\Scorecard;
use App\Office\Team;

/**
 * Goals and missions (owner, 2026-12-12): a manager reads its goals against the morning
 * numbers, starts its own missions towards them, and inside a mission's room says what
 * comes next and when to wake up — so the work carries on for days by itself.
 */
class MissionTools
{
    public const MAX_WAKE_HOURS = 168;

    public function __construct(private Team $team) {}

    /**
     * The tools for this agent in this room.
     *
     * @return list<AgentTool>
     */
    public function for(string $agent, ?string $channel): array
    {
        if (! $this->team->isManager($agent)) {
            return [];
        }
        $tools = [$this->goals(), $this->start($agent)];
        $mission = $channel !== null && str_starts_with($channel, 'mission:') ? Mission::find((int) substr($channel, 8)) : null;
        if ($mission !== null && $mission->agent === $agent && $mission->isLive()) {
            array_push($tools, $this->next($mission), $this->waiting($mission), $this->close($mission));
        }

        return $tools;
    }

    private function goals(): AgentTool
    {
        return new AgentTool('mission_goals', 'The office\'s goals against this morning\'s numbers from the ERP (read by code, not typed by anyone), and the missions open for each. Use these numbers; never make up progress.',
            ['type' => 'object', 'properties' => (object) []],
            fn (): string => 'Reading the goals',
            function (): string {
                $card = Scorecard::latest();
                $lines = [$card === null ? 'No scorecard yet: the numbers are read every morning at 5.' : 'Numbers of '.$card->day->toDateString().'.'];
                foreach (Goal::where('status', Goal::ACTIVE)->orderBy('id')->get() as $goal) {
                    $lines[] = '- '.$goal->line($card).' Owner: '.$this->team->title($goal->agent).'.';
                    foreach ($goal->missions()->whereIn('status', [Mission::OPEN, Mission::BLOCKED])->orderBy('id')->get() as $mission) {
                        $lines[] = '  - Mission #'.$mission->id.' "'.$mission->title.'" ('.$this->team->title($mission->agent).', '.Mission::STATUSES[$mission->status].'): next '.($mission->next_step ?? '?');
                    }
                }
                $loose = Mission::whereNull('goal_id')->whereIn('status', [Mission::OPEN, Mission::BLOCKED])->orderBy('id')->get();
                foreach ($loose as $mission) {
                    $lines[] = '- Mission #'.$mission->id.' "'.$mission->title.'" ('.$this->team->title($mission->agent).', no goal): next '.($mission->next_step ?? '?');
                }

                return count($lines) === 1 ? $lines[0].' No goals are set yet.' : implode("\n", $lines);
            });
    }

    private function start(string $agent): AgentTool
    {
        return new AgentTool('mission_start', 'Start your own mission towards a goal: a piece of work you will carry over days in its own room, waking up by yourself for each next step. Start one when a goal you own is behind and nothing open serves it. At most '.Mission::OPEN_PER_AGENT.' open missions each: finish or drop one before starting more.',
            ['type' => 'object', 'properties' => [
                'goal_id' => ['type' => 'integer', 'description' => 'The goal it serves (from mission_goals).'],
                'title' => ['type' => 'string', 'description' => 'What the mission achieves, in a few words.'],
                'plan' => ['type' => 'string', 'description' => 'How: the steps, what you need from whom, and how you will know it worked (which number moves).'],
                'first_step' => ['type' => 'string', 'description' => 'The first thing you will do when you wake up.'],
                'wake_in_hours' => ['type' => 'integer', 'description' => 'When to wake up for the first step (1 to '.self::MAX_WAKE_HOURS.').'],
            ], 'required' => ['title', 'plan', 'first_step', 'wake_in_hours']],
            fn (array $in): string => 'Starting a mission: '.mb_substr((string) ($in['title'] ?? ''), 0, 60),
            function (array $in) use ($agent): string {
                $title = trim((string) ($in['title'] ?? ''));
                $plan = trim((string) ($in['plan'] ?? ''));
                if ($title === '' || $plan === '') {
                    return 'Not started: give the mission a title and a plan.';
                }
                if (Mission::where('agent', $agent)->whereIn('status', [Mission::OPEN, Mission::BLOCKED])->count() >= Mission::OPEN_PER_AGENT) {
                    return 'Not started: you already have '.Mission::OPEN_PER_AGENT.' open missions. Finish or drop one first (in its room).';
                }
                $goal = isset($in['goal_id']) ? Goal::find((int) $in['goal_id']) : null;
                if (isset($in['goal_id']) && $goal === null) {
                    return 'Not started: there is no goal #'.(int) $in['goal_id'].'. Read mission_goals.';
                }
                $mission = Mission::create([
                    'goal_id' => $goal?->id, 'agent' => $agent, 'title' => mb_substr($title, 0, 200), 'plan' => mb_substr($plan, 0, 4000),
                    'status' => Mission::OPEN, 'next_step' => mb_substr(trim((string) ($in['first_step'] ?? '')), 0, 1000),
                    'wake_at' => now()->addHours(self::hours($in['wake_in_hours'] ?? null)),
                ]);
                Message::create(['channel' => $mission->channel(), 'owner_id' => null, 'user_id' => null,
                    'body' => "**Mission started by the {$this->team->title($agent)}: {$mission->title}**".($goal ? "\nGoal: {$goal->title}" : '')."\n\n**Plan**\n{$mission->plan}\n\n**First step**: {$mission->next_step}"]);

                return 'Mission #'.$mission->id.' started. You wake up in its own room '.$mission->wake_at->diffForHumans().' for the first step. The owner can read the room.';
            });
    }

    private function next(Mission $mission): AgentTool
    {
        return new AgentTool('mission_next', 'Say what you will do next on this mission and when to wake up for it. Use it at the end of every turn in which the mission goes on (if you do not, you wake up again in '.Mission::DEFAULT_WAKE_HOURS.' hours).',
            ['type' => 'object', 'properties' => [
                'next_step' => ['type' => 'string', 'description' => 'The next thing you will do.'],
                'wake_in_hours' => ['type' => 'integer', 'description' => 'When to wake up for it (1 to '.self::MAX_WAKE_HOURS.').'],
            ], 'required' => ['next_step', 'wake_in_hours']],
            fn (): string => 'Planning the next step',
            function (array $in) use ($mission): string {
                $mission->update(['status' => Mission::OPEN, 'blocked_on' => null, 'next_step' => mb_substr(trim((string) ($in['next_step'] ?? '')), 0, 1000), 'wake_at' => now()->addHours(self::hours($in['wake_in_hours'] ?? null))]);

                return 'Noted. You wake up '.$mission->wake_at->diffForHumans().'.';
            });
    }

    private function waiting(Mission $mission): AgentTool
    {
        return new AgentTool('mission_waiting', 'The mission cannot go on until someone answers or does something (the owner, a colleague, staff). Say who and what, and when to look again. Ask them too (office_ask_owner or office_ask_colleague): this tool only records the wait.',
            ['type' => 'object', 'properties' => [
                'waiting_for' => ['type' => 'string', 'description' => 'Who must do what.'],
                'check_in_hours' => ['type' => 'integer', 'description' => 'When to look again (1 to '.self::MAX_WAKE_HOURS.').'],
            ], 'required' => ['waiting_for', 'check_in_hours']],
            fn (): string => 'Noting what the mission waits for',
            function (array $in) use ($mission): string {
                $mission->update(['status' => Mission::BLOCKED, 'blocked_on' => mb_substr(trim((string) ($in['waiting_for'] ?? '')), 0, 1000), 'wake_at' => now()->addHours(self::hours($in['check_in_hours'] ?? null))]);

                return 'Noted. You look again '.$mission->wake_at->diffForHumans().'.';
            });
    }

    private function close(Mission $mission): AgentTool
    {
        return new AgentTool('mission_close', 'Close this mission: done (say what it achieved and what the numbers show) or dropped (say why). Closed missions do not wake up again.',
            ['type' => 'object', 'properties' => [
                'outcome' => ['type' => 'string', 'enum' => [Mission::DONE, Mission::DROPPED]],
                'result' => ['type' => 'string', 'description' => 'What it achieved, or why it is dropped, and what was learned.'],
            ], 'required' => ['outcome', 'result']],
            fn (): string => 'Closing the mission',
            function (array $in) use ($mission): string {
                $outcome = ($in['outcome'] ?? '') === Mission::DONE ? Mission::DONE : Mission::DROPPED;
                $mission->update(['status' => $outcome, 'result' => mb_substr(trim((string) ($in['result'] ?? '')), 0, 4000), 'wake_at' => null, 'blocked_on' => null]);

                return 'Mission #'.$mission->id.' closed ('.Mission::STATUSES[$outcome].').';
            });
    }

    private static function hours(mixed $hours): int
    {
        return max(1, min(self::MAX_WAKE_HOURS, (int) $hours ?: Mission::DEFAULT_WAKE_HOURS));
    }
}
