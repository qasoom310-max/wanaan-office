<?php

namespace App\Office\Website;

use App\Models\Setting;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Talks to wanaan-bh.com through the "Wanaan Office IT" WordPress plugin, signed in
 * with a WordPress application password of a dedicated user. That user's role is the
 * hard limit on what can be changed; the office adds its own rules on top.
 */
class WordPressClient
{
    public const URL = 'wp_url';

    public const USER = 'wp_user';

    public const PASSWORD = 'wp_password';

    /** The plugin version in wp-plugin/ that the office expects on the website. */
    public const PLUGIN_VERSION = '1.3.0';

    private const PREFIX = '/wp-json/wanaan-office/v1/';

    public function isConnected(): bool
    {
        return Setting::read(self::URL) !== null && Setting::read(self::PASSWORD) !== null;
    }

    public function siteUrl(): ?string
    {
        return Setting::read(self::URL);
    }

    /**
     * Check an address and sign-in before saving them. Returns the site's own address
     * (after any redirect, e.g. to www) and what the plugin reports.
     *
     * @return array{url: string, status: array<string, mixed>}
     *
     * @throws WebsiteProblem
     */
    public function check(string $url, string $user, string $password): array
    {
        $url = rtrim($url, '/');
        try {
            $response = Http::withBasicAuth($user, $password)->acceptJson()->timeout(20)->get($url.self::PREFIX.'status');
        } catch (ConnectionException) {
            throw new WebsiteProblem('the website could not be reached');
        }
        $this->fail($response);

        // POSTs are not followed through a redirect, so keep the address that answered.
        $effective = $response->effectiveUri();
        if ($effective !== null && $effective->getScheme() !== 'https') {
            throw new WebsiteProblem('the website must answer over https');
        }
        if ($effective !== null) {
            $url = $effective->getScheme().'://'.$effective->getHost().($effective->getPort() ? ':'.$effective->getPort() : '');
        }

        return ['url' => $url, 'status' => (array) $response->json()];
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>|list<mixed>
     *
     * @throws WebsiteProblem
     */
    public function get(string $path, array $query = []): array
    {
        return $this->send('GET', $path, $query);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     *
     * @throws WebsiteProblem
     */
    public function post(string $path, array $body): array
    {
        return $this->send('POST', $path, $body);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|list<mixed>
     */
    private function send(string $method, string $path, array $data): array
    {
        if (! $this->isConnected()) {
            throw new WebsiteProblem('the website is not connected yet (the owner connects it in Settings)');
        }
        try {
            $request = Http::withBasicAuth((string) Setting::read(self::USER), (string) Setting::read(self::PASSWORD))
                ->acceptJson()->timeout(30)->withoutRedirecting();
            $url = rtrim((string) Setting::read(self::URL), '/').self::PREFIX.ltrim($path, '/');
            $response = $method === 'GET' ? $request->get($url, $data) : $request->asJson()->post($url, $data);
        } catch (ConnectionException) {
            // A change may have been made before the answer was lost.
            throw $method === 'GET' ? new WebsiteProblem('the website could not be reached') : WebsiteProblem::noAnswer();
        }
        $this->fail($response);

        // A firewall or cache page answers 200 with HTML: that is not the plugin.
        $json = $response->json();
        if (! is_array($json)) {
            throw new WebsiteProblem('the website answered with something that is not the plugin (a firewall or cache page?)');
        }

        return $json;
    }

    private function fail(Response $response): void
    {
        if ($response->successful()) {
            return;
        }
        $message = (string) ($response->json('message') ?? '');
        throw new WebsiteProblem(match (true) {
            $response->status() === 401 => 'the website refused the sign-in (check the user name and application password)',
            $response->status() === 404 && $response->json('code') === 'rest_no_route' => 'the Wanaan Office IT plugin on the website is missing, switched off, or too old for this (install its newest version)',
            $response->redirect() => 'the website moved; connect it again in Settings',
            $message !== '' => strip_tags($message).self::cause($response),
            default => 'the website answered with an error ('.$response->status().')',
        });
    }

    /**
     * What stopped WordPress ("There has been a critical error on this website"), when it says so: the
     * error and the plugin or theme file it is in, for the person who has to repair it.
     */
    private static function cause(Response $response): string
    {
        $error = $response->json('data.error');
        if (! is_array($error) || ! is_string($error['message'] ?? null)) {
            return '';
        }
        // The first line says it; the rest is a trace with the server's own folders in it.
        $clean = fn (string $text): string => (string) preg_replace('~/\S*?/(?=wp-(?:content|includes|admin)/)~', '', $text);
        $file = is_string($error['file'] ?? null) ? ' in '.$clean($error['file']).(isset($error['line']) ? ' line '.(int) $error['line'] : '') : '';

        return ' (what broke, for Mohmd: '.mb_substr($clean(strtok($error['message'], "\n") ?: ''), 0, 300).$file.')';
    }
}
