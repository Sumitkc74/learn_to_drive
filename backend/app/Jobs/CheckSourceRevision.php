<?php
namespace App\Jobs;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
class CheckSourceRevision implements ShouldQueue {
    use Dispatchable, InteractsWithQueue, Queueable;
    public $timeout=60;
    // Source checks hit an external site; a transient network failure
    // should retry with backoff instead of silently dropping the check.
    public $tries=3;
    public function backoff(): array { return [60, 300]; }
    public function __construct(public int $id){$this->onConnection('pdf-extraction')->onQueue('pdf-extraction');}
    public function middleware(): array {return [(new \Illuminate\Queue\Middleware\WithoutOverlapping('source-revision-'.$this->id))->dontRelease()->expireAfter(120)];}
    public function handle(\App\Services\SourceRevisionCheck $checker): void {
        if($resource=\App\Models\LearningContentImport::find($this->id)) $checker->check($resource);
        \Illuminate\Support\Facades\Cache::forget('source-revision-queued-'.$this->id);
    }
    public function failed(?\Throwable $error): void {
        // Final failure only: release the queued flag so the daily
        // scheduler / admin retry can queue the check again. The
        // JobFailed listener already logs it to the jobs channel.
        \Illuminate\Support\Facades\Cache::forget('source-revision-queued-'.$this->id);
    }
}
