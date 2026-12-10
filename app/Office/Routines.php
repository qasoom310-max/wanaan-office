<?php

namespace App\Office;

use App\Jobs\RunAgent;
use App\Mail\OfficeMail;
use App\Models\AgentRun;
use App\Models\Idea;
use App\Models\Message;
use App\Models\PlanPage;
use App\Models\Question;
use App\Models\Setting;
use App\Models\User;
use App\Models\WebJob;
use App\Office\Website\WebsiteMail;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * The office's weekly cycle (config office.routines), started by office:tick without
 * anyone chatting. Each routine is an automatic message in the managers room that its
 * agent answers there, so the others (and the owner) read it. Thursday's report is also
 * kept for the owner's desk and emailed to the owner.
 */
class Routines
{
    public const TZ = 'Asia/Bahrain';

    /** The latest owner report: {"date": "2026-12-10", "message_id": 123, "emailed": true}. */
    public const OWNER_REPORT = 'owner_report';

    public function __construct(private Team $team) {}

    /**
     * Start every routine whose time has passed this week and that has not run yet, and
     * let its agent answer now (one after the other). Returns the keys that ran.
     *
     * @return list<string>
     */
    public function runDue(?Carbon $now = null): array
    {
        $local = ($now ?? now())->copy()->timezone(self::TZ);
        $ran = [];

        foreach ((array) config('office.routines') as $key => $routine) {
            $due = $this->lastTime($routine, $local);
            if ($due === null || $due->toDateString() < (string) config('office.routines_from', '2000-01-01') || Setting::read('routine:'.$key) === $due->toDateString()) {
                continue;
            }
            // Marked first: a routine that fails is not retried every ten minutes.
            Setting::write('routine:'.$key, $due->toDateString());
            if ($this->team->isPaused($routine['agent']) || $local->diffInDays($due, true) > (int) config('office.routines_late_days', 2)) {
                continue;
            }

            $message = $this->start($key, $routine, $local);
            $ran[] = $key;
            if ($routine['report'] ?? false) {
                $this->keepReport($message, $due);
            }
        }

        return $ran;
    }

    /**
     * When this routine last fell due up to now (its weekday at its hour), or null when
     * it has never been due (a new office).
     *
     * @param  array{day: string, hour: int}  $routine
     */
    public function lastTime(array $routine, Carbon $local): ?Carbon
    {
        $at = $local->copy()->startOfDay()->modify('this '.$routine['day'])->setTime((int) $routine['hour'], 0);
        if ($at->greaterThan($local)) {
            $at = $at->subWeek();
        }

        return $at;
    }

    /**
     * @param  array{agent: string, title: string, ask: string, report?: bool}  $routine
     */
    private function start(string $key, array $routine, Carbon $local): Message
    {
        $body = "**Routine: {$routine['title']}**\n\n{$routine['ask']}";
        if ($routine['report'] ?? false) {
            $body .= "\n\n".$this->ownerFacts($local);
        }
        $message = Message::create(['channel' => Message::MANAGERS, 'owner_id' => null, 'user_id' => null, 'body' => $body]);
        $run = AgentRun::create([
            'agent' => $routine['agent'], 'channel' => Message::MANAGERS, 'owner_id' => null, 'message_id' => $message->id,
            'status' => AgentRun::WAITING, 'step' => 'Starting a routine', 'heartbeat_at' => now(),
        ]);

        try {
            app()->call([new RunAgent($run), 'handle']);
        } catch (Throwable $e) {
            Log::error('Routine failed', ['routine' => $key, 'error' => $e->getMessage()]);
        }

        return $message;
    }

    /** What the Secretary cannot read herself: the website week and what waits for the owner. */
    private function ownerFacts(Carbon $local): string
    {
        $lines = ['Facts from the office (exact):'];
        $web = app(WebsiteMail::class)->week($local);
        $lines[] = $web === null ? '- Website: nothing happened this week.' : '- Website this week ('.$web['headline'].'): '.implode(' ', array_map(fn (string $item): string => str_replace("\n", ' ', $item), $web['items']));
        $lines[] = '- Questions waiting for the owner: '.Question::whereNull('answered_at')->count().'.';
        $lines[] = '- IT board requests waiting for the owner: '.Idea::whereIn('status', ['wait'])->count().'.';
        $lines[] = '- Website requests that need the owner: '.WebJob::where('status', 'owner')->count().'.';
        $lines[] = '- Website plan pages waiting for approval: '.PlanPage::where('status', 'planned')->count().'.';

        return implode("\n", $lines);
    }

    /** Keep the Secretary's answer as this week's report and email it to the boss. */
    private function keepReport(Message $asked, Carbon $due): void
    {
        $reply = Message::where('channel', Message::MANAGERS)->where('agent', 'sec')->where('id', '>', $asked->id)->orderBy('id')->first();
        if ($reply === null) {
            return;
        }
        $emailed = false;
        $to = User::where('is_owner', true)->whereNull('disabled_at')->whereNotNull('email')->get()->filter(fn (User $user): bool => $user->isBoss());
        if ($to->isNotEmpty()) {
            try {
                Mail::to($to->pluck('email')->all())->send(new OfficeMail(
                    'Your week at '.config('office.company.name'),
                    preg_split('/\n+/', trim($reply->body)) ?: [],
                    [],
                    'Open My desk',
                    route('desk'),
                ));
                $emailed = true;
            } catch (Throwable $e) {
                Log::error('Owner report not emailed', ['error' => $e->getMessage()]);
            }
        }
        Setting::write(self::OWNER_REPORT, (string) json_encode(['date' => $due->toDateString(), 'message_id' => $reply->id, 'emailed' => $emailed]));
    }

    /**
     * The latest weekly report for the owner's desk.
     *
     * @return array{date: string, message: Message}|null
     */
    public static function latestReport(): ?array
    {
        $kept = json_decode((string) Setting::read(self::OWNER_REPORT), true);
        $message = is_array($kept) ? Message::find($kept['message_id'] ?? 0) : null;

        return $message === null ? null : ['date' => (string) $kept['date'], 'message' => $message];
    }

    /**
     * When each routine runs next, for the desk and the office page.
     *
     * @return list<array{key: string, agent: string, title: string, next: Carbon}>
     */
    public function schedule(?Carbon $now = null): array
    {
        $local = ($now ?? now())->copy()->timezone(self::TZ);
        $list = [];
        foreach ((array) config('office.routines') as $key => $routine) {
            if ($this->team->isPaused($routine['agent'])) {
                continue;
            }
            $list[] = ['key' => $key, 'agent' => $routine['agent'], 'title' => $routine['title'], 'next' => $this->lastTime($routine, $local)->addWeek()];
        }
        usort($list, fn (array $a, array $b): int => $a['next'] <=> $b['next']);

        return $list;
    }
}
