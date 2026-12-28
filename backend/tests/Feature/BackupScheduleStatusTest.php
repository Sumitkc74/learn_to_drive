<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\BackupSchedule;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Backup schedule gap / last / next / overdue / restore status.
 * 27 Dec 2026 is a Sunday, so the scheduled slot is that day 22:45
 * Nepal time and the next is 3 Jan 2027 22:45 Nepal time.
 */
class BackupScheduleStatusTest extends TestCase
{
    use RefreshDatabase;

    private function now(): Carbon
    {
        return Carbon::parse('2026-12-28 12:00', 'Asia/Kathmandu');
    }

    private function entry(string $created, string $status = 'Verified', ?bool $restore = false): array
    {
        return ['id' => uniqid(), 'created_at' => Carbon::parse($created, 'Asia/Kathmandu')->toIso8601String(),
            'status' => $status, 'verified_at' => Carbon::parse($created, 'Asia/Kathmandu')->toIso8601String(),
            'restore_verified' => $restore];
    }

    public function test_last_next_and_on_track(): void
    {
        $status = app(BackupSchedule::class)->status([
            $this->entry('2026-12-27 22:45'),
            $this->entry('2026-12-20 22:45'),
        ], $this->now());

        $this->assertSame('ok', $status['state']);
        $this->assertFalse($status['overdue']);
        $this->assertStringContainsString('2026-12-27T22:45', $status['previous_due_at']);
        $this->assertStringContainsString('2027-01-03T22:45', $status['next_due_at']);
        $this->assertStringContainsString('2026-12-27T22:45', $status['last_backup_at']);
        $this->assertSame(7.0, $status['largest_gap_days']);
        $this->assertFalse($status['gap_exceeds_interval']);
        $this->assertStringContainsString('not test-restored', $status['restore_status']);
    }

    public function test_overdue_after_interval_plus_grace_and_gap_flagged(): void
    {
        $status = app(BackupSchedule::class)->status([
            $this->entry('2026-12-13 22:45'),
            $this->entry('2026-11-29 22:45'),
        ], $this->now());

        $this->assertSame('overdue', $status['state']);
        $this->assertTrue($status['overdue']);
        $this->assertStringContainsString('2026-12-21T04:45', $status['overdue_since']);
        $this->assertSame(14.0, $status['largest_gap_days']);
        $this->assertTrue($status['gap_exceeds_interval']);
    }

    public function test_within_grace_is_not_overdue(): void
    {
        // Exactly 7 days + 5 hours old: inside the 6-hour grace.
        $status = app(BackupSchedule::class)->status([
            $this->entry('2026-12-21 07:00'),
        ], $this->now());
        $this->assertSame('ok', $status['state']);
        $this->assertNull($status['largest_gap_days']);
    }

    public function test_no_backup_and_failed_attempts_never_count(): void
    {
        $status = app(BackupSchedule::class)->status([
            $this->entry('2026-12-27 22:45', 'Failed', null),
            $this->entry('2026-12-26 22:45', 'Verification failed', null),
        ], $this->now());

        $this->assertSame('no_backup', $status['state']);
        $this->assertTrue($status['overdue']);
        $this->assertNull($status['last_backup_at']);
        $this->assertSame('Failed', $status['last_attempt_status']);
        $this->assertStringContainsString('nothing to restore', $status['restore_status']);
    }

    public function test_unknown_remote_cannot_prove_overdue(): void
    {
        $status = app(BackupSchedule::class)->status([
            $this->entry('2026-12-01 22:45'),
        ], $this->now(), remoteUnknown: true);
        $this->assertSame('unknown', $status['state']);
        $this->assertFalse($status['overdue']);
    }

    public function test_restore_status_variants(): void
    {
        $schedule = app(BackupSchedule::class);
        $restored = $schedule->status([$this->entry('2026-12-27 22:45', 'Verified', true)], $this->now());
        $this->assertStringContainsString('test-restored in isolation', $restored['restore_status']);
        $unrecorded = $schedule->status([$this->entry('2026-12-27 22:45', 'Stored', null)], $this->now());
        $this->assertStringContainsString('not recorded', $unrecorded['restore_status']);
    }

    public function test_previous_due_before_sunday_slot_is_last_week(): void
    {
        $schedule = app(BackupSchedule::class);
        // Sunday 10:00 Nepal: today's 22:45 slot has not happened yet.
        $due = $schedule->previousDue(Carbon::parse('2026-12-27 10:00', 'Asia/Kathmandu'));
        $this->assertSame('2026-12-20 22:45', $due->format('Y-m-d H:i'));
    }

    public function test_backups_page_shows_schedule_status(): void
    {
        config(['filesystems.disks.learning-content.bucket' => null]);
        $admin = User::factory()->create(['role' => 'Admin', 'is_active' => true]);
        $this->actingAs($admin)->get(route('backups'))->assertOk()
            ->assertSee('Schedule status')
            ->assertSee('Every Sunday at 22:45 Nepal time')
            ->assertSee('Last successful backup')
            ->assertSee('Restore status')
            ->assertSee('Restore check');
    }
}
