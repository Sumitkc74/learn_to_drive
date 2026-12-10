<?php
namespace Tests\Feature;
use App\Models\LearningContentImport;
use App\Services\{LearningContentDownload,SourceRevisionCheck};
use App\Support\LearningContentStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Http,Queue,Storage};
use Tests\TestCase;
class SourceRevisionTest extends TestCase {
    use RefreshDatabase;
    public function test_changed_file_creates_one_pending_revision_and_preserves_original(): void {
        Storage::fake('learning-content'); Queue::fake(); config(['content-screening.enabled'=>true]);
        $original=LearningContentImport::create(['source_key'=>'kalanki','source_name'=>'Official','source_url'=>'https://example.org','asset_url'=>'https://example.org/bank.pdf','url_hash'=>hash('sha256','revision-source'),'title'=>'Bank','kind'=>'question-bank-document','fetched_at'=>now()]);
        Storage::disk('learning-content')->put('old.pdf','original');
        $original->forceFill(['status'=>'Approved','file_path'=>'old.pdf','file_hash'=>hash('sha256','original')])->save();
        Storage::disk('learning-content')->put('new.pdf','changed');
        $download=$this->mock(LearningContentDownload::class);
        $download->shouldReceive('fetch')->once()->andReturn(['file_path'=>'new.pdf','file_hash'=>hash('sha256','changed'),'file_size'=>7,'mime_type'=>'application/pdf','downloaded_at'=>now()]);
        app(SourceRevisionCheck::class)->check($original);
        $revision=LearningContentImport::where('parent_resource_id',$original->id)->firstOrFail();
        $this->assertSame('Pending',$revision->status);$this->assertSame('Queued',$revision->ai_status);
        $this->assertSame('Approved',$original->fresh()->status);$this->assertSame('old.pdf',$original->fresh()->file_path);
        $this->assertSame('Needs review',$original->fresh()->source_check_status);
        Storage::disk('learning-content')->assertExists('old.pdf');Storage::disk('learning-content')->assertExists('new.pdf');
        Storage::disk('learning-content')->put('repeat.pdf','changed');
        $this->mock(LearningContentDownload::class)->shouldReceive('fetch')->once()->andReturn(['file_path'=>'repeat.pdf','file_hash'=>hash('sha256','changed')]);
        app(SourceRevisionCheck::class)->check($original->fresh());
        $this->assertSame(1,LearningContentImport::where('parent_resource_id',$original->id)->count());
        Storage::disk('learning-content')->assertMissing('repeat.pdf');
        $revision->forceFill(['status'=>'Approved'])->save();
        Storage::disk('learning-content')->put('same.pdf','changed');
        $this->mock(LearningContentDownload::class)->shouldReceive('fetch')->once()->andReturn(['file_path'=>'same.pdf','file_hash'=>hash('sha256','changed')]);
        app(SourceRevisionCheck::class)->check($original->fresh());
        $this->assertSame('Unchanged',$original->fresh()->source_check_status);
    }
    private function approved(): LearningContentImport
    {
        $original = LearningContentImport::create(['source_key'=>'kalanki','source_name'=>'Official','source_url'=>'https://example.org','asset_url'=>'https://example.org/bank.pdf','url_hash'=>hash('sha256','revision-source'),'title'=>'Bank','kind'=>'question-bank-document','fetched_at'=>now()]);
        $original->forceFill(['status'=>'Approved','file_path'=>'old.pdf','file_hash'=>hash('sha256','original')])->save();

        return $original->fresh();
    }
    public function test_failed_revision_check_records_failure_when_the_disk_is_down(): void
    {
        // No Storage::fake: the learning-content disk cannot be
        // resolved, so the fetch fails and the check must record the
        // failure instead of throwing out of the job.
        $original = $this->approved();
        $this->mock(LearningContentDownload::class)->shouldReceive('fetch')->once()->andThrow(new \RuntimeException(LearningContentStorage::UNAVAILABLE_MESSAGE));
        app(SourceRevisionCheck::class)->check($original);
        $this->assertSame('Check failed', $original->fresh()->source_check_status);
    }
    public function test_unchanged_revision_cleanup_survives_a_down_disk(): void
    {
        // The fetched file matches, so the check keeps nothing and
        // cleans up the temp copy. With no disk at all that cleanup
        // used to throw out of the finally block and fail the job.
        $original = $this->approved();
        $this->mock(LearningContentDownload::class)->shouldReceive('fetch')->once()->andReturn(['file_path'=>'temp.pdf','file_hash'=>hash('sha256','original'),'file_size'=>8,'mime_type'=>'application/pdf','downloaded_at'=>now()]);
        app(SourceRevisionCheck::class)->check($original);
        $this->assertSame('Unchanged', $original->fresh()->source_check_status);
    }
    public function test_missing_private_copy_is_restored_when_source_is_unchanged(): void
    {
        // Imports whose JPG was saved on ephemeral disk before the
        // R2 move: file_path points at a file storage no longer has.
        // The revision check already re-downloads to compare hashes;
        // an unchanged source must restore the missing copy, not
        // report Unchanged and delete the fetched file.
        Storage::fake('learning-content'); Queue::fake();
        $jpeg=base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////2wBDAf//////////////////////////////////////////////////////////////////////////////////////wAARCAAQABADAREAAhEBAxEB/8QAFAABAAAAAAAAAAAAAAAAAAAACf/EABQQAQAAAAAAAAAAAAAAAAAAAAD/xAAUAQEAAAAAAAAAAAAAAAAAAAAA/8QAFBEBAAAAAAAAAAAAAAAAAAAAAP/aAAwDAQACEQMRAD8AvwH/2Q==');
        $original=LearningContentImport::create(['source_key'=>'traffic-police','source_name'=>'Nepal Traffic Police','source_url'=>'https://traffic.nepalpolice.gov.np/about-us/traffic-signs/','asset_url'=>'https://traffic.nepalpolice.gov.np/media/signs.jpg','url_hash'=>hash('sha256','missing-sign-sheet'),'title'=>'Sign sheet','kind'=>'traffic-sign-sheet','fetched_at'=>now()]);
        $original->forceFill(['status'=>'Approved','file_path'=>'gone.jpg','file_hash'=>hash('sha256',$jpeg),'mime_type'=>'image/jpeg','file_size'=>strlen($jpeg)])->save();
        Storage::disk('learning-content')->assertMissing('gone.jpg');
        Http::preventStrayRequests();
        Http::fake([$original->asset_url=>Http::response($jpeg,200,['Content-Type'=>'image/jpeg'])]);
        app(SourceRevisionCheck::class)->check($original->fresh());
        $restored=$original->fresh();
        $this->assertSame('Unchanged — private copy restored',$restored->source_check_status);
        $this->assertNotSame('gone.jpg',$restored->file_path);
        Storage::disk('learning-content')->assertExists($restored->file_path);
        $this->assertSame($jpeg,Storage::disk('learning-content')->get($restored->file_path));
        $this->assertSame(hash('sha256',$jpeg),$restored->file_hash);
        Http::assertSentCount(1);
    }
    public function test_existing_private_copy_is_kept_when_source_is_unchanged(): void
    {
        Storage::fake('learning-content'); Queue::fake();
        $original=$this->approved();
        Storage::disk('learning-content')->put('old.pdf','original');
        Storage::disk('learning-content')->put('temp.pdf','original');
        $this->mock(LearningContentDownload::class)->shouldReceive('fetch')->once()->andReturn(['file_path'=>'temp.pdf','file_hash'=>hash('sha256','original'),'file_size'=>8,'mime_type'=>'application/pdf','downloaded_at'=>now()]);
        app(SourceRevisionCheck::class)->check($original);
        $this->assertSame('Unchanged',$original->fresh()->source_check_status);
        $this->assertSame('old.pdf',$original->fresh()->file_path);
        Storage::disk('learning-content')->assertExists('old.pdf');
        Storage::disk('learning-content')->assertMissing('temp.pdf');
    }
}
