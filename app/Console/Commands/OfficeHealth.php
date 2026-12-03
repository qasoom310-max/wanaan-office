<?php

namespace App\Console\Commands;

use App\Models\AgentRun;
use App\Models\Message;
use App\Models\Setting;
use App\Models\User;
use App\Models\WebJob;
use App\Office\AgentModel;
use App\Office\Spending;
use App\Office\Team;
use App\Office\Website\PageShot;
use App\Office\Website\WordPressClient;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Why agents are (not) answering: the last turns with their status and error, the
 * AI connection and the budget. Prints no keys and no chat text.
 */
#[Signature('office:health')]
class OfficeHealth extends Command
{
    public function handle(Spending $spending): int
    {
        $this->line('AI model configured: '.(app(AgentModel::class)->isConfigured() ? 'yes' : 'NO'));
        $this->line('Budget: '.($spending->budget() !== null ? '$'.number_format($spending->budget(), 2) : 'none').', used this month: $'.number_format($spending->thisMonth(), 2).', Marketing Manager mode: '.$spending->modeFor('mkt').', Secretary mode: '.$spending->modeFor('sec'));
        $wp = app(WordPressClient::class);
        $this->line('Website: '.($wp->isConnected() ? 'connected' : 'NOT connected').', pictures: '.(PageShot::ready() ? 'on' : 'off').', people marked to approve website changes: '.User::where('approves_website', true)->count());
        $this->line('Email: mailer '.config('mail.default').', server '.(config('mail.mailers.smtp.host') ?: '—').', from '.(config('mail.from.address') ?: '—').', approvers with an email: '.User::where('approves_website', true)->whereNotNull('email')->count().', owners with an email: '.User::where('is_owner', true)->whereNotNull('email')->count());
        $log = storage_path('logs/tick.log');
        $this->line('Timer log (last lines): '.(is_file($log) ? str_replace("\n", ' | ', trim(implode('', array_slice(file($log) ?: [], -4)))) : 'none'));
        $cronPhp = (string) Setting::read('cron_php');
        // shell_exec is switched off on this host: check the file, and whether it is this very PHP.
        $works = $cronPhp !== '' && is_executable($cronPhp) ? 'found'.($cronPhp === PHP_BINARY ? ', same as this CLI' : ', not this CLI') : 'missing';
        $this->line('Timer line PHP (from Settings): '.($cronPhp === '' ? 'Settings not opened yet' : $works).'; this CLI: '.PHP_VERSION.' '.PHP_SAPI.'; app folder exists: '.(is_dir(base_path()) ? 'yes' : 'no'));
        $this->line('Timer last beat: '.(Setting::read(Tick::LAST) ?? 'never').' (now '.now()->toIso8601String().')');
        $owners = User::where('is_owner', true)->whereNull('disabled_at')->orderBy('id')->get();
        $this->line('Owners active: '.$owners->count().', of them the boss (My desk, managers room): '.$owners->filter(fn (User $u): bool => $u->isBoss())->count().', the first owner is the boss: '.(($owners->first()?->isBoss() ?? false) ? 'yes' : 'NO'));
        $team = app(Team::class);
        $this->line('Agents at work: '.count($team->active()).' (managers: '.implode(', ', $team->managers()).'), paused: '.implode(', ', array_values(array_diff(array_keys($team->all()), $team->active()))));
        $this->line('Routines last run: '.collect(array_keys((array) config('office.routines')))->map(fn (string $k): string => $k.'='.(Setting::read('routine:'.$k) ?? '—'))->implode(', ').', monthly reports for '.(Setting::read('routine:monthly-reports') ?? '—'));
        $this->line('Website requests open: '.json_encode(WebJob::whereNotIn('status', ['done', 'dropped'])->selectRaw('status, count(*) n')->groupBy('status')->pluck('n', 'status')));
        $this->line('Messages: '.Message::count().' (from agents: '.Message::whereNotNull('agent')->count().'), last at '.(Message::max('created_at') ?? '—'));
        $this->line('Turns by status: '.json_encode(AgentRun::query()->selectRaw('status, count(*) n')->groupBy('status')->pluck('n', 'status')));
        $this->line('Last 15 turns:');
        foreach (AgentRun::query()->latest('id')->limit(15)->get() as $run) {
            $this->line(sprintf('  #%d %s %s step="%s" created=%s finished=%s error=%s', $run->id, $run->agent, $run->status, mb_substr((string) $run->step, 0, 40), $run->created_at, $run->finished_at ?? '—', self::safe((string) $run->error)));
        }

        return self::SUCCESS;
    }

    /** The log of this check can be public: keep only the kind of error, never data. */
    private static function safe(string $error): string
    {
        $error = preg_replace(['/sk-[A-Za-z0-9_-]+/', '/\S+@\S+/', '/\d{5,}/', '/"[^"]{20,}"/'], ['[key]', '[email]', '[n]', '"…"'], $error) ?? '';

        return mb_substr($error, 0, 160);
    }
}
