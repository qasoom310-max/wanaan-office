<?php

namespace App\Office;

use App\Models\AgentRun;
use App\Models\Setting;
use Illuminate\Support\Carbon;

/**
 * What the agents have cost, worked out from the tokens each run used, and the owner's
 * monthly budget. These are estimates at list prices; the exact bill is in the
 * Anthropic console.
 */
class Spending
{
    public const BUDGET = 'monthly_budget_usd';

    /** Plenty left: work as usual. */
    public const NORMAL = 'normal';

    /** Near the budget: speak less, look things up only when needed. */
    public const TIGHT = 'tight';

    /** Over the budget, a manager on the reserve: only what is really needed, very short. */
    public const RESERVE = 'reserve';

    /** No more spending for this agent until the owner raises the budget. */
    public const STOPPED = 'stopped';

    private const SUMS = 'coalesce(sum(input_tokens), 0) as input, coalesce(sum(output_tokens), 0) as output, coalesce(sum(cache_write_tokens), 0) as cache_write, coalesce(sum(cache_read_tokens), 0) as cache_read, coalesce(sum(web_searches), 0) as searches';

    public function costOf(int $inputTokens, int $outputTokens, int $cacheWriteTokens = 0, int $cacheReadTokens = 0, int $webSearches = 0): float
    {
        $price = config('office.prices')[config('office.model')] ?? [];

        return ($inputTokens * ($price['input'] ?? 0)
            + $outputTokens * ($price['output'] ?? 0)
            + $cacheWriteTokens * ($price['cache_write'] ?? 0)
            + $cacheReadTokens * ($price['cache_read'] ?? 0)) / 1_000_000
            + $webSearches * (float) config('office.web_search_price');
    }

    private function costOfRow(object $row): float
    {
        return $this->costOf((int) $row->input, (int) $row->output, (int) $row->cache_write, (int) $row->cache_read, (int) $row->searches);
    }

    public function since(Carbon $from, ?string $agent = null): float
    {
        $row = AgentRun::where('created_at', '>=', $from)->when($agent !== null, fn ($query) => $query->where('agent', $agent))
            ->selectRaw(self::SUMS)->first();

        return $this->costOfRow($row);
    }

    /** Everything the agents spent in one conversation (e.g. one website request), ever. */
    public function forChannel(string $channel): float
    {
        return $this->costOfRow(AgentRun::where('channel', $channel)->selectRaw(self::SUMS)->first());
    }

    public function agentThisMonth(string $agent): float
    {
        return $this->since(now()->startOfMonth(), $agent);
    }

    public function today(): float
    {
        return $this->since(now()->startOfDay());
    }

    public function thisMonth(): float
    {
        return $this->since(now()->startOfMonth());
    }

    /**
     * This month's cost per agent, most expensive first.
     *
     * @return array<string, float>
     */
    public function byAgentThisMonth(): array
    {
        return AgentRun::where('created_at', '>=', now()->startOfMonth())
            ->selectRaw('agent, '.self::SUMS)->groupBy('agent')->get()
            ->mapWithKeys(fn ($row): array => [$row->agent => $this->costOfRow($row)])
            ->sortDesc()->all();
    }

    /** What a whole team meeting has cost on average, or null before the first one. */
    public function averageMeeting(): ?float
    {
        $meetings = AgentRun::where('meeting', true)->whereNotNull('finished_at')
            ->selectRaw('message_id, '.self::SUMS)->groupBy('message_id')
            ->orderByDesc('message_id')->limit(20)->get();

        if ($meetings->isEmpty()) {
            return null;
        }

        return $meetings->avg(fn ($row): float => $this->costOfRow($row));
    }

    public function budget(): ?float
    {
        $value = Setting::read(self::BUDGET);

        return is_numeric($value) && (float) $value > 0 ? (float) $value : null;
    }

    public function isManager(string $agent): bool
    {
        return (bool) (config("office.agents.{$agent}.manager") ?? false);
    }

    /**
     * How an agent may spend right now, from the share of the budget already used:
     * everyone speaks less near the budget; employees stop at it; managers may use the
     * reserve above it only when it is really needed; nobody goes past the reserve.
     */
    public function modeFor(string $agent): string
    {
        // An agent with its own monthly cap: tight from 80% of it, stopped at it —
        // whatever the team budget says (owner, 2026-12-02: the Marketing Manager
        // must not spend too much).
        $cap = $this->agentCap($agent);
        if ($cap !== null) {
            $own = $this->agentThisMonth($agent) / $cap;
            if ($own >= 1) {
                return self::STOPPED;
            }
            $team = $this->teamMode($agent);
            if ($own >= config('office.budget_warning') && $team === self::NORMAL) {
                return self::TIGHT;
            }

            return $team;
        }

        return $this->teamMode($agent);
    }

    /** This agent's own monthly cap in USD (Settings → agent_budget_<agent>, else config), or null. */
    public function agentCap(string $agent): ?float
    {
        $saved = Setting::read('agent_budget_'.$agent);
        $cap = is_numeric($saved) ? (float) $saved : config("office.agents.{$agent}.monthly_cap_usd");

        return is_numeric($cap) && (float) $cap > 0 ? (float) $cap : null;
    }

    private function teamMode(string $agent): string
    {
        $used = $this->used();

        if ($used === null || $used < config('office.budget_warning')) {
            return self::NORMAL;
        }
        if ($used < 1) {
            return self::TIGHT;
        }
        if ($this->isManager($agent) && $used < 1 + config('office.manager_reserve')) {
            return self::RESERVE;
        }

        return self::STOPPED;
    }

    /** The most anyone may spend this month: the budget plus the managers' reserve. */
    public function ceiling(): ?float
    {
        $budget = $this->budget();

        return $budget === null ? null : $budget * (1 + config('office.manager_reserve'));
    }

    /** Share of the budget used, 0..1+, or null without a budget. */
    public function used(): ?float
    {
        $budget = $this->budget();

        return $budget === null ? null : $this->thisMonth() / $budget;
    }
}
