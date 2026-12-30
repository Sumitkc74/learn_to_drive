<?php
namespace Tests\Feature;
use App\Models\TrafficSign;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
class ScreenReaderAuditTest extends TestCase
{
    use RefreshDatabase;
    public function test_landmarks_and_dialog_password_labels_are_unique(): void
    {
        $html = $this->get(route('learn.home'))->assertOk()
            ->assertSee('role="banner"', false)
            ->assertSee('role="contentinfo"', false)
            ->assertSee('for="password-signin"', false)
            ->assertSee('id="password-signup"', false)
            ->assertSee('aria-describedby="password-help-signup"', false)
            ->getContent();
        $this->assertSame(1, substr_count($html, 'id="password-help-signup"'));
        $this->assertStringNotContainsString('id="password-help"', $html);
    }
    public function test_flip_card_single_stop_numbered_names_and_hidden_face_js(): void
    {
        TrafficSign::create(['name'=>'Stop and give way','nepaliSignName'=>'रोक्नुहोस्','description'=>'Stop here.','image'=>'demo']);
        $this->get(route('learn.library',['type'=>'traffic-sign','mode'=>'flip']))->assertOk()
            ->assertSee('aria-label="Flip card 1 to see the answer"', false)
            ->assertSee('aria-label="Flip card 1 back"', false)
            ->assertDontSee('class="flip-card" tabindex', false);
        $js = file_get_contents(public_path('js/flip-cards.js'));
        foreach (['inert','aria-hidden','aria-pressed','visible?.focus()'] as $needle) {
            $this->assertStringContainsString($needle, $js);
        }
    }
    public function test_schools_live_region_and_labelled_results(): void
    {
        $this->get(route('learn.schools'))->assertOk()
            ->assertSee('id="school-results-count" role="status" aria-live="polite"', false);
    }
    public function test_404_has_home_link(): void
    {
        $this->get('/no-such-page-here')->assertNotFound()
            ->assertSee('Page not found')
            ->assertSee('Go to the home page')
            ->assertSee(route('learn.home'), false);
    }
    public function test_current_and_pressed_semantics(): void
    {
        $library = file_get_contents(resource_path('views/learner/library.blade.php'));
        $this->assertStringNotContainsString('aria-current="true"', $library);
        $language = file_get_contents(resource_path('views/learner/language-switch.blade.php'));
        $this->assertStringNotContainsString('aria-pressed', $language);
        $this->assertStringContainsString('aria-current="true"', $language);
        $flashcards = file_get_contents(resource_path('views/learner/flashcards.blade.php')).file_get_contents(resource_path('views/learner/flashcard-card.blade.php'));
        $this->assertStringContainsString('data-mark="known" aria-pressed="false"', $flashcards);
    }
}
