<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Office\Website\WordPressClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Setting up a new office connects its website from the server, never as an administrator. */
class ConnectWordPressTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        putenv('OFFICE_WP_PASSWORD');
        parent::tearDown();
    }

    public function test_a_shop_manager_is_connected_and_an_administrator_is_refused(): void
    {
        putenv('OFFICE_WP_PASSWORD=abcd efgh');
        Http::fake(['shop.test/*' => Http::sequence()
            ->push(['plugin' => '1.2.0', 'can' => ['manage_options' => true]])
            ->push(['plugin' => '1.2.0', 'can' => ['manage_options' => false], 'has' => ['elementor' => true, 'rank_math' => true]])]);

        $this->artisan('office:connect-wordpress', ['url' => 'https://shop.test', 'user' => 'admin'])->assertFailed();
        $this->assertNull(Setting::read(WordPressClient::PASSWORD));

        $this->artisan('office:connect-wordpress', ['url' => 'https://shop.test', 'user' => 'office-it'])->assertSuccessful();
        $this->assertSame('office-it', Setting::read(WordPressClient::USER));
        $this->assertSame('abcd efgh', Setting::read(WordPressClient::PASSWORD));
    }
}
