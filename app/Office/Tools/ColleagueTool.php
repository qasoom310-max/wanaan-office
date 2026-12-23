<?php

namespace App\Office\Tools;

use App\Models\AgentRun;
use App\Models\Message;
use App\Office\AgentModel;
use App\Office\AgentProblem;
use App\Office\Instructions;
use App\Office\Spending;
use App\Office\Team;
use Throwable;

/**
 * One agent asks another: the colleague answers with its own data and tools (the Gulf
 * Planner searches the web, the Limousine Manager reads the trips…), its answer is shown
 * in the same chat so the owner can follow it, and it comes back to the one who asked.
 *
 * The agents talk freely (owner, 2026-12-03): a colleague may ask one more colleague in
 * turn, never someone already in the chain, so a question goes at most MAX_DEPTH deep
 * and can never loop. Paused agents are not asked.
 */
class ColleagueTool
{
    /** How many hand-ons a question may take: A asks B, B asks C, C answers alone. */
    public const MAX_DEPTH = 2;

    public function __construct(
        private Team $team,
        private Instructions $instructions,
        private Spending $spending,
        private AgentModel $model,
    ) {}

    /**
     * @param  list<string>  $chain  who already asked before the asker (empty for a normal turn)
     */
    public function for(string $asker, string $channel, ?int $ownerId, array $chain = []): AgentTool
    {
        $busy = [...$chain, $asker];
        $colleagues = array_values(array_filter($this->team->active(), fn (string $agent): bool => ! in_array($agent, $busy, true)));
        $list = implode('; ', array_map(fn (string $agent): string => $agent.' = '.$this->team->label($agent).' ('.$this->team->get($agent)['role'].')', $colleagues));

        $researchers = array_values(array_filter(['pln', 'res'], fn (string $agent): bool => in_array($agent, $colleagues, true)));
        $names = fn (array $agents): string => implode(' or ', array_map(fn (string $agent): string => $this->team->label($agent).' ('.$agent.')', $agents));
        $openers = array_values(array_filter($researchers, $this->team->opensPages(...)));
        $research = ($researchers === [] ? '' : 'For research on the web, the market or competitors ask '.$names($researchers).'. ')
            .($openers === [] ? '' : 'To have web pages opened and read (what a page says, its contact, whether we are on it), give their full addresses to '.$names($openers).', at most '.(int) config('office.web_pages_per_answer').' at a time. ');

        return new AgentTool('office_ask_colleague', 'Ask a colleague for what is their job, and get their answer back. '.$research.'Colleagues: '.$list.'. Ask one clear question; their answer is shown to the owner in this chat.',
            ['type' => 'object', 'properties' => [
                'colleague' => ['type' => 'string', 'enum' => $colleagues, 'description' => 'Who to ask.'],
                'question' => ['type' => 'string', 'description' => 'The question, complete enough to answer without this conversation.'],
            ], 'required' => ['colleague', 'question']],
            fn (array $in): string => 'Asking '.$this->team->displayName((string) ($in['colleague'] ?? '')),
            fn (array $in): string => $this->ask($asker, (string) ($in['colleague'] ?? ''), trim((string) ($in['question'] ?? '')), $channel, $ownerId, $chain));
    }

    /**
     * @param  list<string>  $chain
     */
    private function ask(string $asker, string $colleague, string $question, string $channel, ?int $ownerId, array $chain): string
    {
        if (! $this->team->exists($colleague) || in_array($colleague, [...$chain, $asker], true) || $question === '') {
            return 'Ask an existing colleague (not someone already asking in this chain) a clear question.';
        }
        if ($this->team->isPaused($colleague)) {
            return $this->team->displayName($colleague).' is paused for now. Ask someone else, or do it yourself.';
        }
        $budget = $this->spending->modeFor($colleague);
        if ($budget === Spending::STOPPED) {
            return $this->team->displayName($colleague).' cannot answer: this month\'s AI budget is used up for them.';
        }

        // The colleague's work shows on its own desk, and counts in its own spending.
        $run = AgentRun::create([
            'agent' => $colleague, 'channel' => $channel, 'owner_id' => $ownerId, 'status' => AgentRun::WORKING,
            'step' => 'Answering '.$this->team->displayName($asker), 'step_number' => 1, 'step_total' => 3,
            'claimed_at' => now(), 'heartbeat_at' => now(),
        ]);

        $own = $this->instructions->agent($colleague, $channel, false, $budget)
            ."\nA colleague, ".$this->team->label($asker).', is asking you something for their work. Answer them directly and briefly, from facts and your own data and tools, naming your sources.'.(count($chain) + 1 < self::MAX_DEPTH ? ' If part of it is another colleague\'s job, you may ask them once.' : '').' Say plainly what you do not know. The owner reads this answer too: use the office answer layout (result first, short sections).';

        try {
            $reply = $this->model->reply(
                $this->instructions->office(),
                [
                    ['role' => 'user', 'content' => [['type' => 'text', 'text' => '['.$this->team->label($asker).' asks you] '.$question]]],
                    ['role' => 'system', 'content' => $own],
                ],
                // One more hand-on is allowed while the chain is short enough.
                count($chain) + 1 < self::MAX_DEPTH
                    ? [...$this->team->toolsFor($colleague, $channel, $ownerId), $this->for($colleague, $channel, $ownerId, [...$chain, $asker])]
                    : $this->team->toolsFor($colleague, $channel, $ownerId),
                function (string $label) use ($run): void {
                    $run->moveTo($label, min($run->step_number + 1, 250), max($run->step_total, $run->step_number + 2));
                },
                array_filter(['web_search' => $this->team->searchesWeb($colleague) ?: null, 'web_pages' => $this->team->opensPages($colleague) ?: null, 'effort' => $budget === Spending::NORMAL ? null : 'low', 'max_rounds' => 6, 'model' => $this->team->modelFor($colleague)]),
            );
        } catch (AgentProblem $problem) {
            $run->update(['status' => AgentRun::FAILED, 'error' => $problem->getMessage(), 'finished_at' => now()]);

            return $this->team->displayName($colleague).' could not answer: '.$problem->getMessage().'.';
        } catch (Throwable) {
            $run->update(['status' => AgentRun::FAILED, 'error' => 'failed', 'finished_at' => now()]);

            return $this->team->displayName($colleague).' could not answer.';
        }

        $run->update([
            'status' => AgentRun::DONE, 'step' => null, 'finished_at' => now(),
            'input_tokens' => $reply['input_tokens'], 'output_tokens' => $reply['output_tokens'],
            'cache_write_tokens' => $reply['cache_write_tokens'] ?? 0, 'cache_read_tokens' => $reply['cache_read_tokens'] ?? 0,
            'web_searches' => $reply['web_searches'] ?? 0,
            'model' => $reply['model'] ?? $this->team->modelFor($colleague),
        ]);

        // Shown in the same chat, so the owner sees the team talking and can argue.
        Message::create([
            'channel' => $channel,
            'owner_id' => $ownerId,
            'agent' => $colleague,
            // The question folds away ("> " lines), so the answer is what the owner reads first.
            'body' => '> **'.$this->team->displayName($asker).' asked**'."\n".preg_replace('/^/m', '> ', trim($question))."\n\n".$reply['text'],
        ]);

        return $reply['text'];
    }
}
