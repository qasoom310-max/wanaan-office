<?php

namespace App\Console\Commands;

use App\Models\Setting;
use App\Office\Website\WebsiteProblem;
use App\Office\Website\WordPressClient;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Connect the IT Manager to the website from the server, as Settings → Website does.
 * The application password comes from the OFFICE_WP_PASSWORD environment variable,
 * never the command line, and is never printed. An administrator is refused.
 *
 *   OFFICE_WP_PASSWORD=… php artisan office:connect-wordpress https://kaleemperfume.com office-it
 */
#[Signature('office:connect-wordpress {url : the website address} {user : the WordPress user (Shop manager, never an administrator)}')]
#[Description('Connect the IT Manager to the WordPress website (the password comes from OFFICE_WP_PASSWORD)')]
class ConnectWordPress extends Command
{
    public function handle(WordPressClient $wp): int
    {
        $password = (string) getenv('OFFICE_WP_PASSWORD');
        if ($password === '') {
            $this->error('Set OFFICE_WP_PASSWORD to the application password.');

            return self::FAILURE;
        }

        try {
            $result = $wp->check((string) $this->argument('url'), trim((string) $this->argument('user')), $password);
        } catch (WebsiteProblem $problem) {
            $this->error('Not connected: '.$problem->getMessage().'.');

            return self::FAILURE;
        }
        if ((bool) data_get($result['status'], 'can.manage_options')) {
            $this->error('Not connected: that WordPress user is an administrator. Use a Shop manager user.');

            return self::FAILURE;
        }

        Setting::write(WordPressClient::URL, $result['url']);
        Setting::write(WordPressClient::USER, trim((string) $this->argument('user')));
        Setting::write(WordPressClient::PASSWORD, $password);

        $this->info('Website connected: '.$result['url'].' (plugin '.data_get($result['status'], 'plugin', '?').', Elementor '.(data_get($result['status'], 'has.elementor') ? 'yes' : 'no').', Rank Math '.(data_get($result['status'], 'has.rank_math') ? 'yes' : 'no').').');

        return self::SUCCESS;
    }
}
