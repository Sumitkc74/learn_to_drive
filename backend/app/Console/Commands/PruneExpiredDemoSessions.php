<?php
namespace App\Console\Commands;
use Illuminate\Console\Command;
class PruneExpiredDemoSessions extends Command {
 protected $signature='demo:prune-expired';
 protected $description='Delete private demo sessions older than 24 hours';
 public function handle(): int { $n=app(\App\Services\DemoSessionService::class)->pruneExpired(); $this->info("Pruned {$n} expired demo sessions."); return self::SUCCESS; }
}
