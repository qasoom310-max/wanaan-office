<?php

namespace Tests\Feature;

use App\Models\User;
use App\Office\Updates\UpdateLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class UpdatesPageTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/office-updates-'.bin2hex(random_bytes(4));
        mkdir($this->dir.'/images', 0777, true);
    }

    protected function tearDown(): void
    {
        $this->deleteTree($this->dir);
        parent::tearDown();
    }

    public function test_every_real_entry_is_valid(): void
    {
        $log = new UpdateLog;
        $files = glob(resource_path('updates').'/*.json') ?: [];
        $this->assertNotEmpty($files);

        foreach ($files as $file) {
            $this->assertSame(basename($file, '.json'), $log->read($file)->key);
        }
    }

    public function test_the_page_lists_updates_newest_first_and_the_menu_links_to_it(): void
    {
        $this->entry('2026-11-01-older', ['area' => 'reports', 'title' => 'Older change', 'points' => ['Old point.']]);
        $this->entry('2026-12-01-newer', ['area' => 'agents', 'title' => 'Newer change', 'points' => ['New point.']]);
        $this->useLog();

        $this->actingAs(User::factory()->create())->get(route('updates'))
            ->assertOk()
            ->assertSeeInOrder(['Newer change', 'New point.', 'Older change'])
            ->assertSee('data-updates-latest="2026-12-01-newer"', false)
            ->assertSee('data-updates-page="2026-12-01-newer"', false);
    }

    public function test_whats_new_and_sign_out_are_icons_apart_from_the_page_menu(): void
    {
        $this->actingAs(User::factory()->create())->get(route('facts'))
            ->assertOk()
            ->assertSeeInOrder(['</nav>', 'class="top-icons"', 'href="'.route('updates').'"', 'title="Sign out"'], false);

        $this->post(route('logout'))->assertRedirect();
        $this->assertGuest();
    }

    public function test_guests_are_sent_to_sign_in(): void
    {
        $this->get(route('updates'))->assertRedirect(route('login'));
    }

    public function test_filter_by_area_and_search(): void
    {
        $this->entry('2026-11-01-a', ['area' => 'reports', 'title' => 'Reports change', 'points' => ['About reports.']]);
        $this->entry('2026-11-02-b', ['area' => 'agents', 'title' => 'Agents change', 'points' => ['About the accountant.']]);
        $this->useLog();
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('updates', ['area' => 'reports']))
            ->assertSee('Reports change')->assertDontSee('Agents change');

        $this->actingAs($user)->get(route('updates', ['search' => 'ACCOUNTANT']))
            ->assertSee('Agents change')->assertDontSee('Reports change');

        $this->actingAs($user)->get(route('updates', ['search' => 'nothing like this']))
            ->assertSee('Nothing matches');
    }

    public function test_older_updates_wait_behind_a_button(): void
    {
        foreach (range(1, 31) as $day) {
            $this->entry(sprintf('2026-10-%02d-item', $day), ['area' => 'office', 'title' => "Item {$day}", 'points' => ['Point.']]);
        }
        $this->useLog();
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('updates'))
            ->assertSee('Item 31')->assertDontSee('>Item 1<', false)->assertSee('Show older updates (1)');

        $this->actingAs($user)->get(route('updates', ['older' => 1]))->assertSee('Item 1');
    }

    public function test_the_full_story_page_and_its_pictures(): void
    {
        mkdir($this->dir.'/images/2026-12-03-story');
        file_put_contents($this->dir.'/images/2026-12-03-story/after.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
        file_put_contents($this->dir.'/images/2026-12-03-story/secret.png', 'not listed');
        $this->entry('2026-12-03-story', [
            'area' => 'office', 'title' => 'A story', 'points' => ['Short.'],
            'details' => ['The long explanation.'], 'guide' => ['Press the button.'],
            'images' => [['after' => 'after.png', 'caption' => 'The new screen.']],
        ]);
        $this->useLog();
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('updates'))->assertSee('Full explanation and guide')->assertSee('with pictures');
        $this->actingAs($user)->get(route('updates.show', '2026-12-03-story'))
            ->assertOk()->assertSee('The long explanation.')->assertSee('Press the button.')->assertSee('The new screen.');

        $this->actingAs($user)->get(route('updates.image', ['2026-12-03-story', 'after.png']))->assertOk();
        $this->actingAs($user)->get(route('updates.image', ['2026-12-03-story', 'secret.png']))->assertNotFound();
        auth()->logout();
        $this->get(route('updates.image', ['2026-12-03-story', 'after.png']))->assertRedirect(route('login'));
        $this->actingAs($user);
        $this->actingAs($user)->get(route('updates.show', '2026-12-03-unknown'))->assertNotFound();
    }

    public function test_new_entries_must_tell_the_full_story(): void
    {
        $this->entry('2026-12-03-thin', ['area' => 'office', 'title' => 'Thin', 'points' => ['Only a summary.']]);

        $this->expectException(InvalidArgumentException::class);
        (new UpdateLog($this->dir))->read($this->dir.'/2026-12-03-thin.json');
    }

    public function test_news_for_one_office_shows_only_in_that_office(): void
    {
        $this->entry('2026-12-10-everyone', ['area' => 'office', 'title' => 'Everyone', 'points' => ['All offices.'], 'details' => ['Why.'], 'guide' => ['Look.']]);
        $this->entry('2026-12-10-only-kaleem', ['area' => 'agents', 'offices' => ['kaleem'], 'title' => 'Kaleem only', 'points' => ['One office.'], 'details' => ['Why.'], 'guide' => ['Look.']]);

        $this->assertSame(['2026-12-10-everyone'], array_map(fn ($entry) => $entry->key, (new UpdateLog($this->dir))->all()));

        config(['office.profile' => 'kaleem']);
        $this->assertSame(['2026-12-10-only-kaleem', '2026-12-10-everyone'], array_map(fn ($entry) => $entry->key, (new UpdateLog($this->dir))->all()));
    }

    public function test_an_entry_cannot_name_an_office_that_does_not_exist(): void
    {
        $this->entry('2026-12-10-typo', ['area' => 'agents', 'offices' => ['kalem'], 'title' => 'Typo', 'points' => ['One office.'], 'details' => ['Why.'], 'guide' => ['Look.']]);

        $this->expectException(InvalidArgumentException::class);
        (new UpdateLog($this->dir))->read($this->dir.'/2026-12-10-typo.json');
    }

    public function test_a_broken_entry_never_breaks_a_page(): void
    {
        $this->entry('2026-11-01-good', ['area' => 'office', 'title' => 'Good one', 'points' => ['Fine.']]);
        $this->entry('2026-11-02-bad', ['area' => 'nowhere', 'title' => 'Bad one', 'points' => ['Broken.']]);
        $this->useLog();

        $this->actingAs(User::factory()->create())->get(route('updates'))
            ->assertOk()->assertSee('Good one')->assertDontSee('Bad one');
    }

    /** @param array<string, mixed> $data */
    private function entry(string $key, array $data): void
    {
        file_put_contents($this->dir."/{$key}.json", json_encode($data));
    }

    private function useLog(): void
    {
        $this->app->instance(UpdateLog::class, new UpdateLog($this->dir));
    }

    private function deleteTree(string $path): void
    {
        if (is_dir($path)) {
            foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $item) {
                $this->deleteTree($path.'/'.$item);
            }
            rmdir($path);
        } elseif (is_file($path)) {
            unlink($path);
        }
    }
}
