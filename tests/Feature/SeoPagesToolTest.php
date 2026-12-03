<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Office\Seo\SeoClient;
use App\Office\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The SEO system's page list as the agents get it: short, filterable, and honest about
 * how old it is (the full list made the IT Manager run out of room, 2026-12-03).
 */
class SeoPagesToolTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, mixed> */
    private function pages(array $in): array
    {
        $tool = collect(app(Team::class)->toolsFor('it'))->firstWhere('name', 'seo_pages');
        $this->assertNotNull($tool);

        return json_decode(($tool->run)(['project_id' => 1, ...$in]), true);
    }

    public function test_the_page_list_is_short_filtered_and_says_how_old_it_is(): void
    {
        Setting::write(SeoClient::URL, 'https://seo.test');
        Setting::write(SeoClient::KEY, 'seo_office_test');
        $crawled = now()->subDays(14)->toDateTimeString();
        $page = fn (int $id, string $url, ?string $title, int $code = 200, bool $noIndex = false): array => [
            'id' => $id, 'url' => $url, 'title' => $title, 'status_code' => $code, 'no_index' => $noIndex, 'redirects_to' => null,
            'description' => 'x', 'outline' => [['h2', str_repeat('A long outline ', 50)]], 'schema' => ['Product'], 'crawled_at' => $crawled,
        ];
        $rows = [
            $page(1, 'https://www.site.test/rent/crown/', 'Lexus LS500 for Rent | Wanaan'),
            $page(2, 'https://www.site.test/rent/s-500/', 'Lexus LS500 for Rent | Wanaan'),
            $page(3, 'https://www.site.test/car-with-driver-in-bahrain/', null),
            $page(4, 'https://www.site.test/demo-2/', 'demo', 200, true),
            $page(5, 'https://www.site.test/old/', 'Gone', 404),
        ];
        // Pages come in two parts, like the SEO system sends them.
        Http::fake(function ($request) use ($rows) {
            $after = (int) ($request->data()['after_id'] ?? 0);
            $part = array_values(array_filter($rows, fn (array $row): bool => $row['id'] > $after));

            return Http::response(['data' => array_slice($part, 0, 3), 'next_after_id' => count($part) > 3 ? $part[2]['id'] : null]);
        });

        $all = $this->pages([]);
        $this->assertSame(5, $all['pages_read']);
        $this->assertSame(14, $all['crawled']['days_old']);
        $this->assertStringContainsString('14 days old', $all['warning']);
        $this->assertArrayNotHasKey('outline', $all['rows'][0], 'Without a filter every row is short.');

        $this->assertSame(['https://www.site.test/car-with-driver-in-bahrain/'], array_column($this->pages(['problem' => 'no_title'])['rows'], 'url'));
        $same = $this->pages(['problem' => 'same_title', 'url_contains' => '/rent/']);
        $this->assertSame(2, $same['matching']);
        $this->assertArrayHasKey('outline', $same['rows'][0], 'A few pages come with their full details.');
        $this->assertSame(['https://www.site.test/demo-2/'], array_column($this->pages(['problem' => 'no_index'])['rows'], 'url'));
        $this->assertSame(['https://www.site.test/old/'], array_column($this->pages(['problem' => 'not_working'])['rows'], 'url'));
    }
}
