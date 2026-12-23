<?php

namespace App\Office;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\RateLimitException;
use App\Office\Erp\ErpProblem;
use App\Office\Tools\AgentTool;
use Closure;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Asks Claude for an agent's answer, running the tools it asks for (reading the ERP)
 * and reporting each one as a step, until it writes its answer.
 */
class ClaudeAgentModel implements AgentModel
{
    private const MAX_TOKENS = 16000;

    /** Tool rounds before the agent must answer with what it has. */
    private const MAX_ROUNDS = 12;

    /** Characters of one tool result passed back. Every later step re-reads it, so a long one costs many times over (owner, 2026-12-12: 260,000 → 60,000). */
    private const MAX_RESULT = 60000;

    public function __construct(private ?string $apiKey) {}

    public function isConfigured(): bool
    {
        return filled($this->apiKey);
    }

    public function reply(string $instructions, array $messages, array $tools, Closure $onStep, array $limits = []): array
    {
        $effort = $limits['effort'] ?? 'medium';
        $model = (string) ($limits['model'] ?? config('office.model'));
        $abilities = (array) (config('office.prices')[$model] ?? []);
        $maxRounds = min($limits['max_rounds'] ?? self::MAX_ROUNDS, self::MAX_ROUNDS);
        /** @var array<string, AgentTool> $byName */
        $byName = [];
        foreach ($tools as $tool) {
            $byName[$tool->name] = $tool;
        }
        $definitions = array_map(fn (AgentTool $tool): array => $tool->definition(), $tools);
        if ($abilities['web'] ?? false) {
            array_push($definitions, ...self::webTools($limits));
        }
        $searches = 0;

        $inputTokens = 0;
        $outputTokens = 0;
        $cacheWrite = 0;
        $cacheRead = 0;

        for ($round = 0; $round <= $maxRounds; $round++) {
            // On the last round no tools are offered, so the agent must answer with what it has.
            $response = $this->send($instructions, $messages, $round < $maxRounds ? $definitions : [], $effort, $model, (bool) ($abilities['fallbacks'] ?? false));
            $inputTokens += (int) $response->usage->inputTokens;
            $outputTokens += (int) $response->usage->outputTokens;
            $cacheWrite += (int) ($response->usage->cacheCreationInputTokens ?? 0);
            $cacheRead += (int) ($response->usage->cacheReadInputTokens ?? 0);
            $searches += (int) ($response->usage->serverToolUse?->webSearchRequests ?? 0);

            foreach ($response->content as $block) {
                if ($block->type === 'server_tool_use' && $block->name === 'web_search') {
                    $onStep('Searching the web: '.mb_substr((string) (((array) $block->input)['query'] ?? ''), 0, 80));
                } elseif ($block->type === 'server_tool_use' && $block->name === 'web_fetch') {
                    $onStep('Opening a website: '.mb_substr((string) parse_url((string) (((array) $block->input)['url'] ?? ''), PHP_URL_HOST), 0, 80));
                }
            }

            // A long web search pauses the turn; send it back to carry on.
            if ($response->stopReason === 'pause_turn') {
                $messages[] = ['role' => 'assistant', 'content' => $response->content];

                continue;
            }

            if ($response->stopReason === 'refusal') {
                throw new AgentProblem('the AI declined this request');
            }

            if ($response->stopReason !== 'tool_use') {
                $text = '';
                foreach ($response->content as $block) {
                    if ($block->type === 'text') {
                        $text .= $block->text;
                    }
                }
                if (trim($text) === '') {
                    throw new AgentProblem('the AI returned an empty answer');
                }

                return [
                    'text' => trim($text),
                    'input_tokens' => $inputTokens,
                    'output_tokens' => $outputTokens,
                    'cache_write_tokens' => $cacheWrite,
                    'cache_read_tokens' => $cacheRead,
                    'web_searches' => $searches,
                    'model' => $model,
                ];
            }

            $results = [];
            foreach ($response->content as $block) {
                if ($block->type !== 'tool_use') {
                    continue;
                }
                $input = (array) $block->input;
                $tool = $byName[$block->name] ?? null;

                if ($tool === null) {
                    $results[] = ['type' => 'tool_result', 'toolUseID' => $block->id, 'content' => 'No such tool.', 'isError' => true];

                    continue;
                }

                $onStep(($tool->step)($input));

                try {
                    $content = ($tool->run)($input);
                    $isError = false;
                } catch (ErpProblem $problem) {
                    $content = 'Could not read it: '.$problem->getMessage().'.';
                    $isError = true;
                } catch (Throwable $exception) {
                    Log::error('Agent tool failed', ['tool' => $tool->name, 'error' => $exception->getMessage()]);
                    $content = 'The tool failed on our side.';
                    $isError = true;
                }

                if (is_string($content) && mb_strlen($content) > self::MAX_RESULT) {
                    $content = mb_substr($content, 0, self::MAX_RESULT).' [cut short: too long for one answer. Ask for less: fewer days, a filter, or a smaller limit]';
                }

                $results[] = ['type' => 'tool_result', 'toolUseID' => $block->id, 'content' => $content, 'isError' => $isError];
            }

            // A turn with its own budget (a website request): once it is spent, one last
            // round without tools, so the agent says what it did and what is left.
            if (isset($limits['max_cost']) && $round + 1 < $maxRounds
                && app(Spending::class)->costOf($inputTokens, $outputTokens, $cacheWrite, $cacheRead, $searches, $model) >= (float) $limits['max_cost']) {
                $maxRounds = $round + 1;
                $results[] = ['type' => 'text', 'text' => 'The budget for this request is used up. Stop now: in a few lines, say what you changed and what is left to do. Mohmd takes it over.'];
            }

            $messages[] = ['role' => 'assistant', 'content' => $response->content];
            $messages[] = ['role' => 'user', 'content' => $results];
            $onStep('Thinking about what I found');
        }

        throw new AgentProblem('the agent kept looking without finishing an answer');
    }

    /**
     * The web, as Anthropic runs it on its own side; what is found comes back inside the answer.
     *
     * @param  array<string, mixed>  $limits
     * @return list<array<string, mixed>>
     */
    public static function webTools(array $limits): array
    {
        $tools = [];
        if ($limits['web_search'] ?? false) {
            // Searched one by one, never from a script the agent writes, for the same reason as the pages below:
            // a script that goes over the limit is ended and everything it found is lost.
            $tools[] = ['type' => 'web_search_20260209', 'name' => 'web_search', 'maxUses' => (int) config('office.web_searches_per_answer'), 'allowedCallers' => ['direct']];
        }
        if (($limits['web_pages'] ?? false) && (int) config('office.web_pages_per_answer') > 0) {
            // Costs only the tokens of the page. Opens an address from the conversation or from its own searches;
            // never one that came out of an office tool, so a page cannot trick an agent into carrying our data out.
            // Opened one by one, never from a script the agent writes (2026-12-23): a script that misread the
            // result used up every allowed page, then the limit ended the script and all the pages were lost.
            $tools[] = [
                'type' => 'web_fetch_20260209', 'name' => 'web_fetch', 'maxUses' => (int) config('office.web_pages_per_answer'),
                'maxContentTokens' => (int) config('office.web_page_tokens'), 'urlSources' => ['clientToolResults' => ['type' => 'none']],
                'allowedCallers' => ['direct'],
            ];
        }

        return $tools;
    }

    /**
     * @param  list<array<string, mixed>>  $messages
     * @param  list<array<string, mixed>>  $tools
     */
    private function send(string $instructions, array $messages, array $tools, string $effort, string $model, bool $fallbacks): mixed
    {
        try {
            return (new Client(apiKey: $this->apiKey))->beta->messages->create(
                model: $model,
                maxTokens: self::MAX_TOKENS,
                // The office rules and facts are the same for every agent: cached once.
                system: [['type' => 'text', 'text' => $instructions, 'cacheControl' => ['type' => 'ephemeral']]],
                messages: $messages,
                tools: $tools,
                outputConfig: ['effort' => $effort],
                // Each lookup round re-reads everything before it: cache up to the newest block.
                cacheControl: ['type' => 'ephemeral'],
                // If a safety filter declines, the API retries on another model by itself
                // (not every model offers it: Haiku does not).
                fallbacks: $fallbacks ? 'default' : null,
                betas: $fallbacks ? ['server-side-fallback-2026-07-01'] : null,
            );
        } catch (AuthenticationException) {
            throw new AgentProblem('the AI key was rejected. The owner can enter a valid one in Settings');
        } catch (RateLimitException) {
            throw new AgentProblem('the AI service is busy for this account. Try again in a few minutes');
        } catch (APIStatusException $exception) {
            Log::error('Anthropic API error', ['status' => $exception->status ?? null, 'message' => $exception->getMessage()]);

            throw new AgentProblem('the AI service returned an error');
        } catch (APIConnectionException) {
            throw new AgentProblem('the AI service could not be reached');
        }
    }
}
