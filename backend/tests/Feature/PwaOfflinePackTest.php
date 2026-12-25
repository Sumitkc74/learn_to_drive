<?php

namespace Tests\Feature;

use App\Models\Question;
use App\Models\TrafficSign;
use Illuminate\Support\Facades\Storage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * PWA installability basics (manifest, icons, service worker
 * registration) and the offline pack's no-personal-data guarantee.
 * Pack contents/version are also covered by
 * SchoolFilterOfflinePremiumTest and RegionalOfflineNoticeDateTest.
 */
class PwaOfflinePackTest extends TestCase
{
    use RefreshDatabase;

    public function test_manifest_is_valid_and_installable(): void
    {
        $path = public_path('manifest.webmanifest');
        $this->assertFileExists($path);
        $manifest = json_decode(file_get_contents($path), true);
        $this->assertIsArray($manifest, 'manifest.webmanifest is not valid JSON');

        $this->assertNotEmpty($manifest['name'] ?? null);
        $this->assertNotEmpty($manifest['short_name'] ?? null);
        $this->assertSame('/', $manifest['start_url'] ?? null);
        $this->assertSame('/', $manifest['scope'] ?? null);
        $this->assertContains($manifest['display'] ?? null, ['standalone', 'fullscreen', 'minimal-ui']);
        $this->assertNotEmpty($manifest['theme_color'] ?? null);
        $this->assertNotEmpty($manifest['background_color'] ?? null);

        // Chrome installability needs real PNG icons at 192 and 512.
        $pngSizes = [];
        $purposes = [];
        foreach ($manifest['icons'] ?? [] as $icon) {
            $file = public_path(ltrim($icon['src'], '/'));
            $this->assertFileExists($file, "Manifest icon {$icon['src']} is missing");
            $purposes[] = $icon['purpose'] ?? 'any';
            if (($icon['type'] ?? null) === 'image/png') {
                [$width, $height] = getimagesize($file);
                $this->assertSame("{$width}x{$height}", $icon['sizes'], "Declared size of {$icon['src']} does not match the file");
                $pngSizes[] = $width;
            }
        }
        $this->assertContains(192, $pngSizes);
        $this->assertContains(512, $pngSizes);
        $this->assertContains('maskable', $purposes);

        // Debian Apache's built-in `Alias /icons/` shadows
        // public/icons/ in production (Apache 404s the PWA icons
        // even though the files are in the image), so the Dockerfile
        // must remove that alias.
        $dockerfile = file_get_contents(base_path('Dockerfile'));
        $this->assertStringContainsString("sed -i '\\|Alias /icons/|d' /etc/apache2/mods-available/alias.conf", $dockerfile);
    }

    public function test_service_worker_exists_and_is_registered_on_learner_pages(): void
    {
        $sw = public_path('sw.js');
        $this->assertFileExists($sw);
        $code = file_get_contents($sw);
        $this->assertStringContainsString("addEventListener('install'", $code);
        $this->assertStringContainsString("addEventListener('fetch'", $code);

        // The learner layout links the manifest and registers /sw.js.
        $this->get(route('learn.home'))->assertOk()
            ->assertSee('rel="manifest" href="/manifest.webmanifest"', false)
            ->assertSee("navigator.serviceWorker.register('/sw.js')", false)
            ->assertSee('name="theme-color"', false);
    }

    public function test_offline_pack_has_no_personal_data_for_signed_in_learner(): void
    {
        Question::create(['question' => 'What does a red light mean?', 'option1' => 'Stop',
            'option2' => 'Go', 'option3' => 'Wait', 'option4' => 'Turn', 'correctOption' => 'A',
            'category' => 'Traffic Signals', 'difficulty' => 'Easy', 'status' => 'Published']);
        $user = User::factory()->create([
            'name' => 'Distinctive Pack Learner',
            'email' => 'distinctive-pack-learner@example.test',
            'is_active' => true,
        ]);

        $guest = $this->get(route('learn.offline-pack.json'))->assertOk()->json();
        $signedIn = $this->actingAs($user)->get(route('learn.offline-pack.json'))->assertOk();

        // Same public pack for guest and signed-in learner.
        $this->assertSame($guest['version'], $signedIn->json('version'));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}$/', $guest['version']);
        $this->assertSame(
            ['version', 'generated_at', 'counts', 'questions', 'signs', 'notices', 'images'],
            array_keys($guest)
        );
        $this->assertSame(count($guest['questions']), $guest['counts']['questions']);
        $this->assertSame(count($guest['signs']), $guest['counts']['signs']);
        $this->assertSame(count($guest['notices']), $guest['counts']['notices']);

        $body = $signedIn->getContent();
        $this->assertStringNotContainsString('Distinctive Pack Learner', $body);
        $this->assertStringNotContainsString('distinctive-pack-learner@example.test', $body);
    }

    public function test_offline_pack_and_public_question_api_exclude_imageless_image_questions(): void
    {
        $base = ['option1' => 'Stop', 'option2' => 'Go', 'option3' => 'Wait', 'option4' => 'Turn',
            'correctOption' => 'A', 'category' => 'Road Signs', 'difficulty' => 'Easy', 'status' => 'Published'];
        Question::create($base + ['question' => 'What does a red light mean?']);
        // Published but its diagram was never attached: unanswerable
        // anywhere, so neither the pack nor the public API may serve it.
        Question::create($base + ['question' => 'What does this traffic sign indicate?']);

        $pack = $this->get(route('learn.offline-pack.json'))->assertOk()->json();
        $this->assertSame(['What does a red light mean?'], array_column($pack['questions'], 'question'));
        $this->assertSame(1, $pack['counts']['questions']);

        $apiPack = $this->getJson('/api/learner/offline-pack')->assertOk()->json('data');
        $this->assertSame(['What does a red light mean?'], array_column($apiPack['questions'], 'question'));

        $api = $this->getJson('/api/question')->assertOk();
        $this->assertSame(['What does a red light mean?'], array_column($api->json('data.questions'), 'question'));
        $this->assertSame(1, $api->json('data.pagination.total'));
    }

    public function test_offline_pack_embeds_sign_diagrams_deduped(): void
    {
        Storage::fake('protected-media');
        Storage::fake('public');
        $base = ['option1' => 'Stop', 'option2' => 'Go', 'option3' => 'Wait', 'option4' => 'Turn',
            'correctOption' => 'A', 'category' => 'Road Signs', 'difficulty' => 'Easy', 'status' => 'Published'];
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><circle cx="5" cy="5" r="4"/></svg>';

        // EN + NE copies of the same sign file, plus the sign library
        // entry: one dictionary entry must serve all three.
        $en = Question::create($base + ['question' => 'What does this traffic sign indicate?']);
        $en->addMediaFromString($svg)->usingFileName('Nepal_road_sign_A1.svg')->toMediaCollection('question-images');
        $ne = Question::create($base + ['question' => 'यो ट्राफिक चिन्हले के जनाउँछ?']);
        $ne->addMediaFromString($svg)->usingFileName('Nepal_road_sign_A1.svg')->toMediaCollection('question-images');
        $sign = TrafficSign::create(['name' => 'Stop', 'nepaliSignName' => 'रोक्नुहोस्',
            'description' => 'Stop.', 'image' => '', 'category' => 'Prohibitory']);
        $sign->addMediaFromString($svg)->usingFileName('Nepal_road_sign_A1.svg')->toMediaCollection();
        Question::create($base + ['question' => 'What does a red light mean?']);

        $pack = $this->get(route('learn.offline-pack.json'))->assertOk()->json();
        $this->assertCount(3, $pack['questions']);
        $this->assertCount(1, $pack['images'], 'identical diagrams must dedupe to one entry');
        $key = array_key_first($pack['images']);
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $pack['images'][$key]);
        $this->assertSame($svg, base64_decode(substr($pack['images'][$key], strlen('data:image/svg+xml;base64,'))));
        $byQuestion = array_column($pack['questions'], null, 'question');
        $this->assertSame($key, $byQuestion['What does this traffic sign indicate?']['image']);
        $this->assertSame($key, $byQuestion['यो ट्राफिक चिन्हले के जनाउँछ?']['image']);
        $this->assertNotEmpty($byQuestion['What does this traffic sign indicate?']['image_alt']);
        $this->assertNull($byQuestion['What does a red light mean?']['image']);
        $this->assertSame($key, $pack['signs'][0]['image']);

        // The HTML pack renders the embedded diagram in the quiz.
        $this->get(route('learn.offline-pack'))->assertOk()
            ->assertSee('PACK.images[q.image]', false)
            ->assertSee('data:image/svg+xml;base64,', false);
    }

    public function test_offline_pack_excludes_sign_question_whose_diagram_cannot_embed(): void
    {
        Storage::fake('protected-media');
        $base = ['option1' => 'Stop', 'option2' => 'Go', 'option3' => 'Wait', 'option4' => 'Turn',
            'correctOption' => 'A', 'category' => 'Road Signs', 'difficulty' => 'Easy', 'status' => 'Published'];
        Question::create($base + ['question' => 'What does a red light mean?']);
        // Diagram row exists (so practice would serve it) but the file
        // is gone from storage: unanswerable offline, exclude it.
        $broken = Question::create($base + ['question' => 'What does this traffic sign indicate?']);
        $media = $broken->addMediaFromString('<svg xmlns="http://www.w3.org/2000/svg"></svg>')
            ->usingFileName('gone.svg')->toMediaCollection('question-images');
        Storage::disk('protected-media')->delete($media->getPathRelativeToRoot());
        // Oversized diagram on an image-dependent question: same rule.
        $huge = Question::create($base + ['question' => 'What does the following sign mean?']);
        $huge->addMediaFromString('<svg xmlns="http://www.w3.org/2000/svg">'.str_repeat('x', 300000).'</svg>')
            ->usingFileName('huge.svg')->toMediaCollection('question-images');

        $pack = $this->get(route('learn.offline-pack.json'))->assertOk()->json();
        $this->assertSame(['What does a red light mean?'], array_column($pack['questions'], 'question'));
        $this->assertSame([], $pack['images']);
    }
}
