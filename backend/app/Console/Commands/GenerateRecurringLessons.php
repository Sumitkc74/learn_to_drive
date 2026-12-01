<?php
namespace App\Console\Commands;
use App\Services\RecurringLessonGenerator;
use Illuminate\Console\Command;
class GenerateRecurringLessons extends Command {
    protected $signature = 'lessons:generate-recurring';
    protected $description = 'Publish missing lesson times for active recurring schedules';
    public function handle(): int {
        $count = RecurringLessonGenerator::generateAll();
        $this->info('Published: '.$count.' lesson times.');
        return self::SUCCESS;
    }
}
