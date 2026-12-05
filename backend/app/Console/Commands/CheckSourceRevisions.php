<?php
namespace App\Console\Commands;
class CheckSourceRevisions extends \Illuminate\Console\Command {
    protected $signature='content:check-revisions';
    protected $description='Queue up to 20 approved official files for source-change checks';
    public function handle(): int {
        $keys=array_keys(array_filter(app(\App\Services\ScrapingSourceSettings::class)->all(),fn($source)=>$source['enabled']));
        $rows=\App\Models\LearningContentImport::where('status','Approved')->whereNull('parent_resource_id')->whereNotNull('file_hash')->whereIn('source_key',$keys)
            ->where(fn($q)=>$q->whereNull('source_checked_at')->orWhere('source_checked_at','<=',now()->subDay()))
            // Never-checked first on every engine (Postgres sorts NULLs
            // last by default, which starved new sources).
            ->orderByRaw('CASE WHEN source_checked_at IS NULL THEN 0 ELSE 1 END')
            ->orderBy('source_checked_at')->orderBy('id')->limit(20)->get();
        $queued=0;
        foreach($rows as $resource) {
            // Claim before dispatching so overlapping runs do not queue
            // the same source twice; the job releases the claim.
            if(!\Illuminate\Support\Facades\Cache::add('source-revision-queued-'.$resource->id, true, now()->addHours(2))) continue;
            \App\Jobs\CheckSourceRevision::dispatch($resource->id); $queued++;
        }
        $this->info($queued.' source revision checks queued.'); return self::SUCCESS;
    }
}
