<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Out-of-band backup alert: log line plus email to the seed admin(s).
 *
 * Before this, an overdue or failed backup only showed as a banner on
 * the admin Backups page and a log line — nobody was told, which is
 * how a multi-week gap can pass unnoticed. Email goes to active,
 * non-demo seed-admin accounts only (the owner); demo/test/admin
 * accounts never receive it. A mail failure is logged, never thrown,
 * so alerting cannot break the backup job it reports on.
 */
class BackupAlert
{
    public function notify(string $subject, string $body): void
    {
        Log::error('Backup alert: '.$subject, ['detail' => $body]);

        try {
            $recipients = User::where('is_seed_admin', true)
                ->where('is_active', true)
                ->where(fn ($q) => $q->where('is_demo', false)->orWhereNull('is_demo'))
                ->pluck('email')
                ->filter()
                ->all();
            if ($recipients === []) {
                Log::error('Backup alert has no seed-admin recipient; email not sent.');

                return;
            }
            Mail::to($recipients)->send(new \App\Mail\BackupAlertMail($subject, $body));
        } catch (\Throwable $e) {
            Log::error('Backup alert email failed.', ['exception' => $e]);
        }
    }
}
