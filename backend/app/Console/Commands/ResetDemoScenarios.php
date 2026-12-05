<?php

namespace App\Console\Commands;

use App\Services\DemoScenarioReset;
use Illuminate\Console\Command;

class ResetDemoScenarios extends Command
{
    protected $signature = 'demo:reset-scenarios';

    protected $description = 'Reset only the reviewer demo sample data (scenario courses, waitlist, private proposal, demo accounts) to its fresh state';

    public function handle(DemoScenarioReset $reset): int
    {
        try {
            $report = $reset->reset();
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        foreach ($report as $key => $count) {
            $this->line(str_replace('_', ' ', $key).': '.$count);
        }
        $this->info('Demo sample data reset. Real schools, learner accounts, and content were not touched.');

        return self::SUCCESS;
    }
}
