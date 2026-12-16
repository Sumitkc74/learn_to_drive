<?php
namespace Tests\Feature;
use App\Models\{Question,User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;
class ProtectedMediaTest extends TestCase {
    use RefreshDatabase;
    public function test_legacy_protected_media_row_still_streams_with_the_old_gates(): void {
        Storage::fake('protected-media'); Storage::fake('public');
        $question=Question::create(['question'=>'Test?','option1'=>'A','option2'=>'B','option3'=>'C','option4'=>'D','correctOption'=>'A','category'=>'B','difficulty'=>'Easy','status'=>'Draft']);
        $media=$question->addMedia(UploadedFile::fake()->createWithContent('test.png','test-image'))->toMediaCollection('question-images','protected-media');
        $this->assertSame('protected-media',$media->disk);
        Storage::disk('public')->assertMissing($media->getPathRelativeToRoot());
        $this->get(route('media.review',$media))->assertRedirect(route('login'));
        $this->get(route('media.published',$media))->assertNotFound();
        $this->actingAs(User::factory()->create(['role'=>'User']))->get(route('media.review',$media))->assertForbidden();
        $this->actingAs(User::factory()->create(['role'=>'Admin']))->get(route('media.review',$media))->assertOk()->assertHeader('Cache-Control','no-store, private');
        $question->update(['status'=>'Published']);
        $this->get(route('media.published',$media))->assertOk()->assertHeader('Cache-Control','max-age=3600, must-revalidate, public');
        $question->update(['status'=>'Archived']);
        $this->get(route('media.published',$media))->assertNotFound();
    }
    public function test_question_image_lands_on_protected_disk_and_streams_from_the_public_route(): void {
        Storage::fake('protected-media'); Storage::fake('public');
        $question=Question::create(['question'=>'Test?','option1'=>'A','option2'=>'B','option3'=>'C','option4'=>'D','correctOption'=>'A','category'=>'B','difficulty'=>'Easy','status'=>'Draft']);
        $media=$question->addMedia(UploadedFile::fake()->createWithContent('test.png','test-image'))->toMediaCollection('question-images');
        $this->assertSame('protected-media',$media->disk);
        $this->assertSame($media->getUrl(),$question->fresh()->image_url);
        $this->get(route('media.published',$media))->assertNotFound();
        $this->actingAs(User::factory()->create(['role'=>'Admin']))->get(route('media.review',$media))->assertOk()->assertHeader('Cache-Control','no-store, private');
        $question->update(['status'=>'Published']);
        $this->assertStringContainsString('/media/published/'.$media->id,$question->fresh()->image_url);
        $this->get(route('media.published',$media))->assertOk()->assertHeader('Cache-Control','max-age=3600, must-revalidate, public');
        $question->update(['status'=>'Archived']);
        $this->get(route('media.published',$media))->assertNotFound();
    }
    public function test_question_image_ignores_shared_s3_disk_and_streams_for_review(): void {
        config(['media-library.disk_name' => 's3']);
        Storage::fake('protected-media'); Storage::fake('public'); Storage::fake('s3');
        $question=Question::create(['question'=>'Test?','option1'=>'A','option2'=>'B','option3'=>'C','option4'=>'D','correctOption'=>'A','category'=>'B','difficulty'=>'Easy','status'=>'Draft']);
        $media=$question->addMedia(UploadedFile::fake()->createWithContent('test.png','test-image'))->toMediaCollection('question-images');
        $this->assertSame('protected-media',$media->disk);
        // Draft: URL goes through the admin review route, never a direct s3 link.
        $this->assertStringContainsString('/admin/media/review/'.$media->id,$question->fresh()->image_url);
        $this->assertStringNotContainsString('test.png',$question->fresh()->image_url);
        $this->assertStringNotContainsString('media/published',$question->fresh()->image_url);
        $this->get(route('media.published',$media))->assertNotFound();
        $this->actingAs(User::factory()->create(['role'=>'Admin']))->get(route('media.review',$media))->assertOk()->assertHeader('Cache-Control','no-store, private');
        $question->update(['status'=>'Published']);
        $this->assertStringContainsString('/media/published/'.$media->id,$question->fresh()->image_url);
        $this->get(route('media.published',$media))->assertOk()->assertHeader('Cache-Control','max-age=3600, must-revalidate, public');
        $question->update(['status'=>'Archived']);
        $this->get(route('media.published',$media))->assertNotFound();
    }
    public function test_audit_reports_missing_and_unused_files_without_deleting_them(): void {
        foreach (['public','protected-media','learning-content'] as $disk) Storage::fake($disk);
        Storage::disk('public')->put('unused.pdf','unused');
        $record=\App\Models\LearningContentImport::create(['source_key'=>'test','source_name'=>'Test','source_url'=>'https://example.org','asset_url'=>'https://example.org/missing.pdf','url_hash'=>hash('sha256','missing'),'title'=>'Missing','kind'=>'question-bank-document','fetched_at'=>now()]);
        $record->forceFill(['file_path'=>'missing.pdf'])->save();
        $report=app(\App\Services\MediaStorageAudit::class)->scan();
        $this->assertContains('unused.pdf',array_column($report['issues'],'path'));
        $this->assertContains('Missing file',array_column($report['issues'],'type'));
        Storage::disk('public')->assertExists('unused.pdf');
    }
    public function test_audit_ignores_protected_media_prefix_and_chat_evaluation_reports(): void {
        foreach (['public','protected-media','learning-content'] as $disk) Storage::fake($disk);
        $question=Question::create(['question'=>'Sign?','option1'=>'A','option2'=>'B','option3'=>'C','option4'=>'D','correctOption'=>'A','category'=>'B','difficulty'=>'Easy','status'=>'Published']);
        $media=$question->addMedia(UploadedFile::fake()->createWithContent('sign.svg','<svg/>'))->toMediaCollection('question-images');
        // Production: protected-media is a prefix in the learning-content
        // bucket, so the same file also lists on that disk.
        Storage::disk('learning-content')->put('protected-media/'.$media->getPathRelativeToRoot(),'<svg/>');
        Storage::disk('learning-content')->put('protected-media/999999/orphan.svg','<svg/>');
        // Extra unused file inside a valid media folder is reported,
        // on both the protected-media disk and its bucket-prefix mirror.
        Storage::disk('protected-media')->put($media->id.'/extra-unused.svg','<svg/>');
        Storage::disk('learning-content')->put('protected-media/'.$media->id.'/extra-unused.svg','<svg/>');
        Storage::disk('learning-content')->put('chat-evaluation/report.json','{}');
        Storage::disk('learning-content')->put('chat-evaluation/runs/abc.json','{}');
        $paths=array_column(app(\App\Services\MediaStorageAudit::class)->scan()['issues'],'path');
        $this->assertNotContains('protected-media/'.$media->getPathRelativeToRoot(),$paths);
        $this->assertNotContains('chat-evaluation/report.json',$paths);
        $this->assertNotContains('chat-evaluation/runs/abc.json',$paths);
        $this->assertContains('protected-media/999999/orphan.svg',$paths);
        $this->assertContains($media->id.'/extra-unused.svg',$paths);
        $this->assertContains('protected-media/'.$media->id.'/extra-unused.svg',$paths);
    }
    public function test_existing_public_image_moves_without_changing_id_or_bytes(): void {
        Storage::fake('public'); Storage::fake('protected-media');
        $question=Question::create(['question'=>'Test?','option1'=>'A','option2'=>'B','option3'=>'C','option4'=>'D','correctOption'=>'A','category'=>'B','difficulty'=>'Easy','status'=>'Draft']);
        $media=$question->addMedia(UploadedFile::fake()->createWithContent('legacy.png','original bytes'))->toMediaCollection('question-images','public');
        $path=$media->getPathRelativeToRoot();
        $this->artisan('media:protect-questions')->assertSuccessful();
        $this->assertSame('protected-media',$media->fresh()->disk);
        $this->assertSame('original bytes',Storage::disk('protected-media')->get($path));
        Storage::disk('public')->assertMissing($path);
    }
}
