<?php

namespace App\Console\Commands;

use App\Models\AppSetting;
use App\Services\ExternalLinkChecker;
use Illuminate\Console\Command;

class CheckExternalLinks extends Command
{
    protected $signature = 'links:check';
    protected $description = 'Check tutorial videos and notice source links, and save the dead ones for the admin dashboard';

    public function handle(ExternalLinkChecker $checker): int
    {
        $report = $checker->checkAll();

        AppSetting::updateOrCreate(
            ['key' => 'link_check_report'],
            ['value' => json_encode($report)]
        );

        $dead = count($report['dead']);
        $unknown = count($report['unknown']);
        $ok = $report['checked'] - $dead - $unknown;
        $this->info("Checked {$report['checked']} links: {$ok} ok, {$dead} dead, {$unknown} unreachable.");

        foreach ($report['dead'] as $item) {
            $this->line("DEAD [{$item['type']} #{$item['id']}] {$item['title']} — {$item['url']} ({$item['detail']})");
        }

        foreach ($report['unknown'] as $item) {
            $this->line("UNKNOWN [{$item['type']} #{$item['id']}] {$item['title']} — {$item['url']} ({$item['detail']})");
        }

        return self::SUCCESS;
    }
}
