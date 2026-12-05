<?php
namespace App\Console\Commands;
use App\Models\ClassPackage;
use Illuminate\Console\Command;
class MarkCompletedPackages extends Command {
    protected $signature = 'packages:mark-completed';
    protected $description = 'Mark active class packages whose last appointment has ended as Completed, and expire stale swap requests';
    public function handle(): int {
        $count = 0;
        ClassPackage::where('status', 'Active')->orderBy('id')->chunkById(100, function ($packages) use (&$count) {
            foreach ($packages as $package) {
                $before = $package->status;
                $package->refreshCompletion();
                if ($package->status !== $before) $count++;
            }
        });
        $expired = \App\Models\PackageSwapRequest::where('status', 'Pending')
            ->where('start_date', '<', now('Asia/Kathmandu')->toDateString())
            ->update(['status' => 'Expired']);
        $this->info('Completed: '.$count.' packages. Expired swap requests: '.$expired.'.');
        return self::SUCCESS;
    }
}
