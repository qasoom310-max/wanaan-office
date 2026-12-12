<?php

namespace App\Console\Commands;

use App\Models\AgentRun;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Where this month's AI money went: per agent, per kind of work and per model, and the
 * costliest single runs. Numbers only, never chat text, so it may run in a public log.
 */
#[Signature('office:costs {--days=30 : How many days back}')]
#[Description('Where the AI money went: per agent, per kind of work, per model, and the costliest runs')]
class OfficeCosts extends Command
{
    public function handle(): int
    {
        $from = now()->subDays(max(1, (int) $this->option('days')));
        $runs = AgentRun::where('created_at', '>=', $from)
            ->get(['agent', 'channel', 'model', 'cost_usd', 'input_tokens', 'output_tokens', 'cache_read_tokens', 'web_searches', 'created_at']);
        $total = (float) $runs->sum('cost_usd');
        $this->line(sprintf('Last %d days: $%.2f over %d runs.', (int) $this->option('days'), $total, $runs->count()));

        $table = function (string $title, callable $key) use ($runs, $total): void {
            $this->line('');
            $this->line($title);
            $runs->groupBy($key)->map(fn ($group): array => [
                'cost' => (float) $group->sum('cost_usd'), 'runs' => $group->count(), 'max' => (float) $group->max('cost_usd'),
            ])->sortByDesc('cost')->each(function (array $row, string $name) use ($total): void {
                $this->line(sprintf('  %-22s $%7.2f  %3d%%  %4d runs  avg $%.3f  max $%.2f', $name, $row['cost'], $total > 0 ? round($row['cost'] / $total * 100) : 0, $row['runs'], $row['cost'] / max(1, $row['runs']), $row['max']));
            });
        };

        $table('By agent:', fn (AgentRun $run): string => $run->agent);
        $table('By kind of work:', fn (AgentRun $run): string => self::kind($run->channel));
        $table('By model:', fn (AgentRun $run): string => (string) ($run->model ?? 'unknown'));

        $this->line('');
        $this->line('Costliest runs:');
        foreach ($runs->sortByDesc('cost_usd')->take(10) as $run) {
            $this->line(sprintf('  $%6.2f  %-5s %-16s in %7d  out %6d  cached %8d  searches %2d  %s', (float) $run->cost_usd, $run->agent, self::kind($run->channel), $run->input_tokens, $run->output_tokens, $run->cache_read_tokens, $run->web_searches, $run->created_at?->format('m-d H:i')));
        }

        return self::SUCCESS;
    }

    /** The kind of work a run's channel stands for, without any id or name in it. */
    private static function kind(string $channel): string
    {
        $head = explode(':', $channel)[0];

        return match (true) {
            $head === 'direct' => 'private chat',
            default => $head,
        };
    }
}
