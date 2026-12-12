<?php

namespace App\Http\Controllers;

use App\Console\Commands\Tick;
use App\Models\McpToken;
use App\Models\Setting;
use App\Office\AgentModel;
use App\Office\Erp\ErpClient;
use App\Office\Erp\ErpProblem;
use App\Office\Seo\SeoClient;
use App\Office\Spending;
use App\Office\Team;
use App\Office\Website\PageShot;
use App\Office\Website\WebsiteProblem;
use App\Office\Website\WordPressClient;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class SettingsController extends Controller
{
    public function edit(AgentModel $model, ErpClient $erp, SeoClient $seo, Spending $spending, Team $team, WordPressClient $wp): View
    {
        $key = Setting::read(Setting::ANTHROPIC_API_KEY);
        // The command-line PHP the deploy uses on Hostinger first; the web server's own
        // PHP can be a different program that cron cannot run.
        $php = collect(['/opt/alt/php84/usr/bin/php', PHP_BINDIR.'/php', '/usr/bin/php'])->first(fn (string $bin): bool => is_executable($bin)) ?? 'php';
        // Kept so the health check can test the timer line it shows (never printed there).
        Setting::write('cron_php', $php);

        return view('settings.edit', [
            'spending' => $spending,
            'team' => $team,
            'erpConnected' => $erp->isConnected(),
            'erpUrl' => Setting::read(ErpClient::URL),
            'erpWorkspaces' => implode(', ', $erp->workspaceIds()),
            'seoConnected' => $seo->isConnected(),
            'seoUrl' => Setting::read(SeoClient::URL),
            'wpConnected' => $wp->isConnected(),
            'wpUrl' => $wp->siteUrl(),
            'wpUser' => Setting::read(WordPressClient::USER),
            'picturesReady' => PageShot::ready(),
            'connected' => $model->isConfigured(),
            // The line for Hostinger's Cron Jobs: shown only here, to the owner (the path is private).
            'cronLine' => 'cd '.base_path().' && '.$php.' artisan office:tick >> storage/logs/tick.log 2>&1',
            'lastTick' => Setting::read(Tick::LAST),
            // Only the last four characters are ever shown back.
            'keyEnding' => $key !== null ? substr($key, -4) : null,
            // Claude connected as a custom connector: one live key pair per connection.
            'mcpUrl' => url('mcp'),
            'claudeConnections' => McpToken::with(['client', 'user'])->whereNull('revoked_at')->where('refresh_expires_at', '>', now())->latest('id')->get(),
        ]);
    }

    /**
     * Connect the website: its address, and the user name and application password of
     * the WordPress user made for the IT Manager. Checked against the site before saving.
     */
    public function website(Request $request, WordPressClient $wp): RedirectResponse
    {
        $data = $request->validate([
            'wp_url' => ['required', 'url:https', 'max:200'],
            'wp_user' => ['required', 'string', 'max:100'],
            'wp_password' => ['required', 'string', 'max:200'],
        ]);
        $password = preg_replace('/\s+/', ' ', trim($data['wp_password']));

        try {
            $result = $wp->check($data['wp_url'], trim($data['wp_user']), (string) $password);
        } catch (WebsiteProblem $problem) {
            return back()->withErrors(['wp_password' => ucfirst($problem->getMessage()).'.'])->withInput($request->except('wp_password'));
        }
        $status = $result['status'];
        if ((bool) data_get($status, 'can.manage_options')) {
            return back()->withErrors(['wp_user' => 'That WordPress user is an administrator. Make a user just for the IT Manager with the Shop manager role (or Editor), so it cannot change plugins, users or settings.'])->withInput($request->except('wp_password'));
        }

        Setting::write(WordPressClient::URL, $result['url']);
        Setting::write(WordPressClient::USER, trim($data['wp_user']));
        Setting::write(WordPressClient::PASSWORD, (string) $password);

        $missing = array_keys(array_filter(['Elementor' => ! data_get($status, 'has.elementor'), 'Rank Math' => ! data_get($status, 'has.rank_math'), 'editing pages' => ! data_get($status, 'can.edit_others_pages'), 'editing products' => ! data_get($status, 'can.edit_products')]));

        $version = (string) data_get($status, 'plugin', '0');
        $old = version_compare($version, WordPressClient::PLUGIN_VERSION, '<') ? ' The plugin on the website is version '.$version.': download it again here and upload it in WordPress to update it to '.WordPressClient::PLUGIN_VERSION.'.' : '';

        return back()->with('status', 'Website connected as '.trim($data['wp_user']).'.'.($missing !== [] ? ' Not available: '.implode(', ', $missing).'.' : '').$old);
    }

    /**
     * The Google PageSpeed key the IT Manager uses to take pictures of the website's
     * pages. Saved encrypted; never shown back.
     */
    public function pictures(Request $request): RedirectResponse
    {
        $data = $request->validate(['pagespeed_key' => ['required', 'string', 'regex:/^AIza[0-9A-Za-z_\-]{35}$/']], ['pagespeed_key.regex' => 'That is not a Google API key (it starts with AIza and is 39 characters).']);
        Setting::write(PageShot::KEY, $data['pagespeed_key']);

        return back()->with('status', 'Picture key saved. The IT Manager now takes a picture of the page before and after each change.');
    }

    /**
     * Which agents are at work, and the AI model each thinks with. A paused agent keeps its
     * name, chats and reports; it just takes no part until switched on again. The
     * Secretary, the front desk, stays on.
     */
    public function agents(Request $request, Team $team): RedirectResponse
    {
        $data = $request->validate([
            'on' => ['nullable', 'array'], 'on.*' => ['string', Rule::in(array_keys($team->all()))],
            'model' => ['nullable', 'array'], 'model.*' => ['string', Rule::in(array_keys((array) config('office.prices')))],
        ]);
        $on = $data['on'] ?? [];
        foreach (array_keys($team->all()) as $agent) {
            $team->switchAgent($agent, in_array($agent, $on, true) || $agent === 'sec');
            if (isset($data['model'][$agent])) {
                $team->chooseModel($agent, $data['model'][$agent]);
            }
        }

        return back()->with('status', 'Saved. '.count($team->active()).' agents at work.');
    }

    /** The monthly AI budget: once it is used up, agents stop calling the AI. */
    public function budget(Request $request): RedirectResponse
    {
        $data = $request->validate(['budget' => ['required', 'numeric', 'min:1', 'max:100000']]);

        Setting::write(Spending::BUDGET, (string) round((float) $data['budget'], 2));

        return back()->with('status', 'Monthly budget set to $'.number_format((float) $data['budget'], 2).'.');
    }

    /**
     * Connect the ERP: the address and a read-only key the owner created in the ERP under
     * Settings → AI office. The ERP itself says which companies the key may read.
     */
    public function erp(Request $request, ErpClient $erp): RedirectResponse
    {
        $data = $request->validate([
            'erp_url' => ['required', 'url:https,http', 'max:200'],
            'erp_key' => ['required', 'string', 'starts_with:office_', 'max:200'],
        ], ['erp_key.starts_with' => 'That is not an ERP office key: it starts with office_.']);

        try {
            $companies = $erp->companiesFor(rtrim($data['erp_url'], '/'), trim($data['erp_key']));
        } catch (ErpProblem $problem) {
            return back()->withErrors(['erp_key' => ucfirst($problem->getMessage()).'.'])->withInput($request->except('erp_key'));
        }

        if ($companies === []) {
            return back()->withErrors(['erp_key' => 'The key may not read any company. Tick at least one when creating it.'])->withInput($request->except('erp_key'));
        }

        Setting::write(ErpClient::URL, rtrim($data['erp_url'], '/'));
        Setting::write(ErpClient::KEY, trim($data['erp_key']));
        Setting::write(ErpClient::WORKSPACES, implode(',', array_column($companies, 'id')));

        return back()->with('status', 'Connected to the ERP: '.implode(', ', array_column($companies, 'name')).'.');
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate(['anthropic_api_key' => ['required', 'string', 'starts_with:sk-ant-', 'max:300']]);

        Setting::write(Setting::ANTHROPIC_API_KEY, trim($data['anthropic_api_key']));

        return back()->with('status', 'AI key saved. The agents can think now.');
    }
}
