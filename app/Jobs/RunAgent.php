<?php

namespace App\Jobs;

use App\Models\AgentRun;
use App\Models\Message;
use App\Models\MessageRead;
use App\Models\WebJob;
use App\Office\AgentModel;
use App\Office\AgentProblem;
use App\Office\Channels;
use App\Office\Instructions;
use App\Office\Spending;
use App\Office\Team;
use App\Office\Tools\ColleagueTool;
use App\Office\Website\WebsiteWork;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * An agent answers a message. Each step is recorded on the run as it happens, which
 * is what the office shows while the agent works.
 */
class RunAgent implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(public AgentRun $run) {}

    public function handle(AgentModel $model, Instructions $instructions, Team $team, Spending $spending): void
    {
        // Claimed once: a repeated or duplicated job finds the run taken and does nothing.
        if (AgentRun::whereKey($this->run->id)->whereNull('claimed_at')->update(['claimed_at' => now()]) === 0) {
            return;
        }

        set_time_limit($this->timeout);
        $run = $this->run->refresh();
        $run->update(['status' => AgentRun::WORKING]);
        $hasData = $team->hasData($run->agent);
        $total = $hasData ? 4 : 3;

        try {
            $run->moveTo('Reading your message', 1, $total);

            $run->moveTo('Reading the facts and the conversation', 2, $total);
            $system = $instructions->office();
            $conversation = $instructions->conversation($run->channel, $run->owner_id);
            // The agent's own part goes last, after the shared (cached) conversation.
            $conversation[] = ['role' => 'system', 'content' => $instructions->agent($run->agent, $run->channel, $run->meeting, $spending->modeFor($run->agent), $run->owner_id)];

            // Spending rules: everyone speaks less near the budget, employees stop at it,
            // managers may use the reserve above it only when needed, nobody goes past it.
            $budgetMode = $spending->modeFor($run->agent);
            if ($budgetMode === Spending::STOPPED) {
                if ($run->meeting && $run->agent !== 'sec') {
                    $this->markRead();
                    $run->update(['status' => AgentRun::DONE, 'step' => null, 'finished_at' => now()]);

                    return;
                }

                $reserve = $spending->used() < 1 + config('office.manager_reserve');
                $this->answer('This month\'s AI budget ($'.number_format((float) $spending->budget(), 2).') is used up, so I can\'t think until the owner raises it in Settings.'
                    .($reserve ? ' Managers may still answer what cannot wait, from their reserve.' : '').' Your message is saved.');

                return;
            }

            if (! $model->isConfigured()) {
                // One notice per meeting is enough; the others still show they read it.
                if ($run->meeting && $run->agent !== 'sec') {
                    $this->markRead();
                    $run->update(['status' => AgentRun::DONE, 'step' => null, 'finished_at' => now()]);

                    return;
                }

                $this->answer("I can't think yet: the AI key isn't connected. Your message is saved, and I'll answer once the owner adds the key in Settings.");

                return;
            }

            $step = 3;
            $run->moveTo('Thinking', 3, $total);
            $limits = match ($budgetMode) {
                Spending::TIGHT => ['effort' => 'low', 'max_rounds' => 6],
                Spending::RESERVE => ['effort' => 'low', 'max_rounds' => 3],
                default => [],
            };
            $limits['model'] = $team->modelFor($run->agent);
            if ($team->searchesWeb($run->agent) && Channels::fareSeoCar($run->channel) === null) {
                $limits['web_search'] = true;
                $limits['web_pages'] = $team->opensPages($run->agent);
            }
            // A website request has its own budget (owner, 2026-12-05): what is left of it
            // caps this turn, and with nothing left Mohmd takes it over without another turn.
            $job = $run->agent === 'it' && ($jobId = Channels::webJobId($run->channel)) !== null ? WebJob::find($jobId) : null;
            if ($job !== null && $job->status === 'new') {
                $work = app(WebsiteWork::class);
                $left = $work->budgetLeft($job);
                if ($left <= 0) {
                    $work->overBudget($job);
                    $this->markRead();
                    $run->update(['status' => AgentRun::DONE, 'step' => null, 'finished_at' => now()]);

                    return;
                }
                $limits['max_cost'] = $left;
            }
            // Every agent may also ask a colleague (who may ask one more: see ColleagueTool),
            // except in a Rent Car Fares SEO room, whose tools are kept to the minimum.
            $tools = $team->toolsFor($run->agent, $run->channel, $run->owner_id);
            if (Channels::fareSeoCar($run->channel) === null) {
                $tools[] = app(ColleagueTool::class)->for($run->agent, $run->channel, $run->owner_id);
            }
            $reply = $model->reply($system, $conversation, $tools, function (string $label) use ($run, &$step, &$total): void {
                // Each tool the agent uses is a real step on its desk.
                $step = min($step + 1, 250);
                $total = max($total, $step + 1);
                $run->moveTo($label, $step, $total);
            }, $limits);

            $run->update([
                'input_tokens' => $reply['input_tokens'],
                'output_tokens' => $reply['output_tokens'],
                'cache_write_tokens' => $reply['cache_write_tokens'] ?? 0,
                'cache_read_tokens' => $reply['cache_read_tokens'] ?? 0,
                'web_searches' => $reply['web_searches'] ?? 0,
                'model' => $reply['model'] ?? $limits['model'],
            ]);

            // In a meeting, an agent with nothing to add only marks the message read.
            if ($run->meeting && self::isJustRead($reply['text'])) {
                $this->markRead();
                $run->update(['status' => AgentRun::DONE, 'step' => null, 'finished_at' => now()]);

                return;
            }

            $this->answer($reply['text']);
        } catch (AgentProblem $problem) {
            $this->giveUp($problem->getMessage());
        } catch (Throwable $exception) {
            Log::error('Agent run failed', ['run' => $run->id, 'error' => $exception->getMessage()]);
            $this->giveUp('something went wrong on our side');
        }
    }

    public const READ_ONLY_REPLY = 'READ';

    public static function isJustRead(string $text): bool
    {
        return strtoupper(trim($text, " \n\r\t.!")) === self::READ_ONLY_REPLY;
    }

    private function markRead(): void
    {
        if ($this->run->message_id !== null) {
            MessageRead::mark($this->run->message_id, $this->run->agent);
        }
    }

    private function answer(string $text): void
    {
        $this->markRead();

        Message::create([
            'channel' => $this->run->channel,
            'owner_id' => $this->run->owner_id,
            'agent' => $this->run->agent,
            'body' => $text,
        ]);

        $this->run->update(['status' => AgentRun::DONE, 'step' => null, 'finished_at' => now()]);
        app(WebsiteWork::class)->afterItRun($this->run, $text);
    }

    /**
     * Start turns nobody picked up (the web request that should have run them was cut
     * off), oldest first, so a meeting carries on where it stopped. A turn in a car's
     * SEO room ({@see Channels::fareSeo()}) starts at once: no web request ever runs
     * it, so the minute's grace would only make the ERP wait one more beat for its draft.
     *
     * @param  string|null  $roomsStarting  only the rooms whose name starts like this, at once
     */
    public static function resumeUnclaimed(?string $roomsStarting = null): int
    {
        $started = 0;
        AgentRun::whereNull('claimed_at')
            ->whereIn('status', [AgentRun::WAITING, AgentRun::WORKING])
            ->when(
                $roomsStarting !== null,
                fn ($query) => $query->where('channel', 'like', $roomsStarting.'%'),
                fn ($query) => $query->where(fn ($query) => $query->where('created_at', '<', now()->subMinute())
                    ->orWhere('channel', 'like', Channels::FARE_SEO.'%')),
            )
            ->orderBy('id')
            ->each(function (AgentRun $run) use (&$started): void {
                app()->call([new self($run), 'handle']);
                $started++;
            });

        return $started;
    }

    /**
     * Close a run that stopped moving (the server restarted, the request was killed),
     * so the owner gets an answer instead of waiting forever.
     */
    public static function closeAbandoned(): int
    {
        $closed = 0;
        AgentRun::where(fn ($query) => $query
            ->where(fn ($query) => $query->where('status', AgentRun::WORKING)
                ->where(fn ($query) => $query->where('heartbeat_at', '<', now()->subMinutes(10))->orWhere(fn ($query) => $query->whereNull('heartbeat_at')->where('created_at', '<', now()->subMinutes(10)))))
            // A turn in a meeting may wait behind eleven others, so it gets longer.
            ->orWhere(fn ($query) => $query->where('status', AgentRun::WAITING)->where('created_at', '<', now()->subMinutes(30))))
            ->each(function (AgentRun $run) use (&$closed): void {
                (new self($run))->giveUp('I stopped before finishing. Please send your message again');
                $closed++;
            });

        return $closed;
    }

    /**
     * Right after a deploy: a turn that was working while the files were swapped is
     * almost always dead, so say so now instead of after the 10-minute wait. A turn
     * that survived still posts its answer when it finishes (answer() always writes).
     * Turns that never started are left to resumeUnclaimed().
     */
    public static function closeCutByDeploy(): int
    {
        $closed = 0;
        AgentRun::where('status', AgentRun::WORKING)
            ->whereNotNull('claimed_at')
            // A turn that started a moment ago runs on the new files: leave it.
            ->where(fn ($query) => $query->where('heartbeat_at', '<', now()->subSeconds(15))->orWhereNull('heartbeat_at'))
            ->each(function (AgentRun $run) use (&$closed): void {
                (new self($run))->giveUp('the office was updated while I was working, which cut me off. Please send your message again');
                $closed++;
            });

        return $closed;
    }

    private function giveUp(string $reason): void
    {
        Message::create([
            'channel' => $this->run->channel,
            'owner_id' => $this->run->owner_id,
            'agent' => $this->run->agent,
            'body' => "I couldn't answer: {$reason}. Your message is saved.",
        ]);

        $this->run->update(['status' => AgentRun::FAILED, 'error' => $reason, 'finished_at' => now()]);
        app(WebsiteWork::class)->afterItRun($this->run, "I couldn't answer: {$reason}.");
    }
}
