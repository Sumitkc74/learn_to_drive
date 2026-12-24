<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\Notice;
use App\Models\Tutorial;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ExternalLinkCheckerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Good YouTube video, deleted YouTube video, non-YouTube video.
        Tutorial::create(['title' => 'Good video', 'description' => 'Plays.', 'videoLink' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ']);
        Tutorial::create(['title' => 'Deleted video', 'description' => 'Gone.', 'videoLink' => 'https://www.youtube.com/watch?v=xxxxxxxxxxx']);
        Tutorial::create(['title' => 'Other host video', 'description' => 'Not YouTube.', 'videoLink' => 'https://example.com/video.mp4']);

        // Good, dead, unreachable, and HEAD-refusing notice sources, plus
        // one expired notice whose dead link must never be checked.
        $this->notice('Good notice', 'https://good-notice.example.gov.np/notice-1');
        $this->notice('Dead notice', 'https://dead-notice.example.gov.np/notice-2');
        $this->notice('Flaky notice', 'https://flaky-notice.example.gov.np/notice-3');
        $this->notice('Headless notice', 'https://headless-notice.example.gov.np/notice-4');
        $this->notice('Expired notice', 'https://dead-notice.example.gov.np/old', now()->subDay());

        Http::fake(function ($request) {
            $url = (string) $request->url();
            $data = $request->data();

            if (str_contains($url, 'youtube.com/oembed')) {
                return str_contains($data['url'] ?? '', 'dQw4w9WgXcQ')
                    ? Http::response(['title' => 'Good video'], 200)
                    : Http::response('', 404);
            }

            if (str_contains($url, 'example.com/video.mp4')) {
                return Http::response('', 200);
            }

            if (str_contains($url, 'good-notice.example.gov.np')) {
                return Http::response('', 200);
            }

            if (str_contains($url, 'dead-notice.example.gov.np')) {
                return Http::response('', 404);
            }

            if (str_contains($url, 'flaky-notice.example.gov.np')) {
                throw new ConnectionException('Connection timed out.');
            }

            if (str_contains($url, 'headless-notice.example.gov.np')) {
                return $request->method() === 'HEAD'
                    ? Http::response('', 405)
                    : Http::response('', 200);
            }

            return Http::response('', 500);
        });
    }

    public function test_checker_flags_dead_links_and_leaves_unreachable_ones_unknown(): void
    {
        $report = app(\App\Services\ExternalLinkChecker::class)->checkAll();

        $this->assertSame(7, $report['checked']);
        $this->assertSame(['Dead notice', 'Deleted video'], collect($report['dead'])->map(fn ($item) => $item['title'])->sort()->values()->all());
        $this->assertSame(['Flaky notice'], collect($report['unknown'])->map(fn ($item) => $item['title'])->all());
        $this->assertStringContainsString('HTTP 404', collect($report['dead'])->firstWhere('title', 'Dead notice')['detail']);
        $this->assertStringContainsString('unavailable', collect($report['dead'])->firstWhere('title', 'Deleted video')['detail']);

        // The notice itself is marked, so its learner page can warn.
        $dead = Notice::where('title', 'Dead notice')->firstOrFail();
        $this->assertSame('dead', $dead->link_status);
        $this->assertNotNull($dead->link_checked_at);
        $this->assertTrue($dead->sourceLinkBroken());
        $this->assertSame('ok', Notice::where('title', 'Good notice')->firstOrFail()->link_status);
        $flaky = Notice::where('title', 'Flaky notice')->firstOrFail();
        $this->assertSame('unknown', $flaky->link_status);
        $this->assertFalse($flaky->sourceLinkBroken());
        $this->assertNull(Notice::where('title', 'Expired notice')->firstOrFail()->link_status);

        $this->get(route('learn.detail', ['notice', $dead->id]))
            ->assertOk()->assertSee('This source link may be broken.');
    }

    public function test_command_saves_the_report_and_the_dashboard_shows_it(): void
    {
        $this->artisan('links:check')
            ->expectsOutputToContain('Checked 7 links: 4 ok, 2 dead, 1 unreachable.')
            ->assertExitCode(0);

        $report = json_decode((string) AppSetting::read('link_check_report'), true);
        $this->assertSame(7, $report['checked']);
        $this->assertSame(2, count($report['dead']));

        $admin = User::where('is_seed_admin', true)->firstOrFail();
        $this->actingAs($admin);
        $this->get(route('adminDashboard'))
            ->assertOk()
            ->assertSee('External link check')
            ->assertSee('Deleted video')
            ->assertSee('Dead notice')
            ->assertSee('Flaky notice');
    }

    private function notice(string $title, string $link, $expiresAt = null): Notice
    {
        return Notice::create([
            'title' => $title,
            'nepaliTitle' => $title,
            'description' => 'Test notice.',
            'nepaliDescription' => 'Test notice.',
            'link' => $link,
            'status' => 'Published',
            'publish_at' => now()->subDay(),
            'expires_at' => $expiresAt,
        ]);
    }
}
