<?php

namespace Tests\Feature;

use App\Models\User;
use App\Office\Instructions;
use App\Office\Team;
use App\Office\Tools\ColleagueTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * One code base, several offices (owner, 2026-12-10): OFFICE_PROFILE picks the company,
 * and nothing of Wanaan's reaches Kaleem's agents.
 */
class OtherOfficeTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        putenv('OFFICE_PROFILE');
        unset($_ENV['OFFICE_PROFILE'], $_SERVER['OFFICE_PROFILE']);

        parent::tearDown();
    }

    private function useProfile(string $profile): void
    {
        putenv("OFFICE_PROFILE={$profile}");
        $_ENV['OFFICE_PROFILE'] = $_SERVER['OFFICE_PROFILE'] = $profile;
        config(['office' => require config_path('office.php')]);
        $this->app->forgetInstance(Team::class);
    }

    public function test_without_a_profile_the_office_is_wanaans_as_before(): void
    {
        $this->assertSame('wanaan', config('office.profile'));
        $this->assertStringStartsWith('You work in the Wanaan AI office.', app(Instructions::class)->office());
        $this->assertSame(resource_path('office/playbooks/mkt.md'), Instructions::playbookPath('mkt'));
        $this->assertTrue(app(Team::class)->exists('limo'));
    }

    public function test_kaleems_office_has_its_own_company_team_routines_and_playbooks(): void
    {
        $this->useProfile('kaleem');

        $this->assertSame(['sec', 'it', 'mkt', 'res'], array_keys(app(Team::class)->all()));
        $this->assertSame(['trend-brief', 'marketing-plan', 'marketing-chase', 'owner-report'], array_keys(config('office.routines')));
        $this->assertSame(resource_path('office/playbooks/kaleem/mkt.md'), Instructions::playbookPath('mkt'));
        $this->assertFileExists(Instructions::playbookPath('mkt'));
        $this->assertFileExists(Instructions::playbookPath('it'));
        foreach (config('office.routines') as $routine) {
            $this->assertTrue(app(Team::class)->exists($routine['agent']), 'Every routine belongs to an agent this office has.');
        }

        $prompt = app(Instructions::class)->office();
        $this->assertStringContainsString('Kaleem Perfumes', $prompt);
        $this->assertStringContainsString('kaleemperfume.com', $prompt);
        $this->assertStringNotContainsString('Limousine', $prompt);
        $this->assertStringNotContainsString('wanaan-bh.com', $prompt);
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function newerOffices(): array
    {
        return [
            'Hashtag Limo' => ['hashtag', 'Hashtag Limo', 'hashtaglimo.com'],
            'Master' => ['master', 'Master A/C Repair', 'master-maintenance.shop'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('newerOffices')]
    public function test_newer_offices_have_their_own_company_team_routines_and_playbooks(string $profile, string $company, string $website): void
    {
        $this->useProfile($profile);

        $this->assertSame(['sec', 'it', 'mkt', 'res'], array_keys(app(Team::class)->all()));
        $this->assertSame(['trend-brief', 'marketing-plan', 'marketing-chase', 'owner-report'], array_keys(config('office.routines')));
        $this->assertSame(resource_path("office/playbooks/{$profile}/mkt.md"), Instructions::playbookPath('mkt'));
        $this->assertFileExists(Instructions::playbookPath('mkt'));
        $this->assertFileExists(Instructions::playbookPath('it'));
        foreach (config('office.routines') as $routine) {
            $this->assertTrue(app(Team::class)->exists($routine['agent']), 'Every routine belongs to an agent this office has.');
        }

        $prompt = app(Instructions::class)->office();
        $this->assertStringContainsString($company, $prompt);
        $this->assertStringContainsString($website, $prompt);
        $this->assertStringNotContainsString('wanaan-bh.com', $prompt);
        $this->assertStringNotContainsString('Kaleem', $prompt);
        $this->assertSame($website, config('office.company.website'));
    }

    /**
     * The deploy (deploy.yml, job "offices") finds the offices by reading config/office.php
     * with this pattern; an office it cannot read would never be deployed or set up.
     */
    public function test_every_office_can_be_found_by_the_deploy_and_has_its_settings(): void
    {
        preg_match_all("/^ *'([a-z0-9-]+)' => \\['name' => '[^']+', 'path' => '\\/[a-z0-9-]+'\\],/m", (string) file_get_contents(config_path('office.php')), $found);

        $others = array_values(array_diff(array_keys(config('office.offices')), ['wanaan']));
        $this->assertContains('kaleem', $others);
        $this->assertSame($others, $found[1]);
        $this->assertStringContainsString("grep -oE \"^ *'[a-z0-9-]+' => \\['name' => '[^']+', 'path' => '/[a-z0-9-]+'\\],\" config/office.php", (string) file_get_contents(base_path('.github/workflows/deploy.yml')));
        foreach ($others as $office) {
            $this->assertSame('/'.$office, config("office.offices.{$office}.path"), 'An office answers at /<its name>.');
            $this->assertFileExists(config_path("offices/{$office}.php"));
        }
    }

    public function test_asking_a_colleague_names_only_researchers_this_office_has(): void
    {
        // Wanaan's Gulf Planner is paused, so nobody is sent to him.
        $wanaan = app(ColleagueTool::class)->for('mkt', 'test', null)->description;
        $this->assertStringNotContainsString('(pln)', $wanaan);
        $this->assertStringContainsString('Trend Researcher (res)', $wanaan);

        $this->useProfile('kaleem');
        $this->app->forgetInstance(ColleagueTool::class);
        $kaleem = app(ColleagueTool::class)->for('mkt', 'test', null)->description;
        $this->assertStringNotContainsString('(pln)', $kaleem);
        $this->assertStringContainsString('Trend Researcher (res)', $kaleem);
    }

    public function test_every_page_of_kaleems_office_opens_with_its_own_name(): void
    {
        $this->useProfile('kaleem');
        $this->actingAs(User::factory()->owner()->create());

        foreach (['desk', 'facts', 'it', 'library', 'office', 'office/3d', 'office/state', 'password', 'questions', 'reports', 'settings', 'updates', 'users', 'website', 'website-plan'] as $page) {
            $response = $this->get('/'.$page);
            $this->assertSame(200, $response->status(), "/{$page} answered ".$response->status());
            if (! str_starts_with((string) $response->headers->get('Content-Type'), 'application/json')) {
                $this->assertMatchesRegularExpression('#<title>[^<]*Kaleem Office</title>#', (string) $response->getContent(), "/{$page} is not titled Kaleem Office.");
                $this->assertStringNotContainsString('www.wanaan-bh.com', strip_tags((string) $response->getContent()), "/{$page} shows Wanaan's website.");
            }
        }
        $this->get(route('manifest'))->assertOk()->assertJsonPath('name', 'Kaleem Office');
    }

    public function test_an_unknown_profile_stops_the_office_instead_of_running_as_wanaan(): void
    {
        putenv('OFFICE_PROFILE=nobody');
        $_ENV['OFFICE_PROFILE'] = $_SERVER['OFFICE_PROFILE'] = 'nobody';

        $this->expectException(\RuntimeException::class);
        require config_path('office.php');
    }
}
