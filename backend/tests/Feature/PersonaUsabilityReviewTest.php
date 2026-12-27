<?php

namespace Tests\Feature;

use App\Models\DrivingSchool;
use App\Models\Question;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Synthetic persona usability review (Slice 4) — NOT real-user research.
 * See docs/persona-usability-review.md. These tests pin the copy/flow/a11y
 * fixes found by walking EN/NE flows as invented first-time learners.
 */
class PersonaUsabilityReviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_english_home_signposts_nepali_and_nepali_home_hides_it(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('नेपालीमा प्रयोग गर्न माथि दायाँतिरको भाषा बटन थिचेर', false)
            ->assertSee('App language: English / नेपाली', false);

        $this->withSession(['learner_locale' => 'ne'])->get('/')
            ->assertOk()
            ->assertDontSee('नेपालीमा प्रयोग गर्न माथि दायाँतिरको भाषा बटन थिचेर', false)
            ->assertSee('एपको भाषा: English / नेपाली', false);
    }

    public function test_register_form_explains_phone_and_password_before_an_error(): void
    {
        $this->get(route('learn.register'))
            ->assertOk()
            ->assertSee('Enter 10 digits without spaces or a country code.')
            ->assertSee('Use at least 8 characters.')
            // IDs are suffixed per form instance (page vs sign-up
            // dialog) so describedby targets stay unique when both
            // forms are on the page; pin the page form's pair.
            ->assertSee('aria-describedby="phone-help-page"', false)
            ->assertSee('id="phone-help-page"', false)
            ->assertSee('aria-describedby="password-help-page"', false)
            ->assertSee('id="password-help-page"', false);

        $this->withSession(['learner_locale' => 'ne'])->get(route('learn.register'))
            ->assertOk()
            ->assertSee('खाली ठाउँ वा देशको कोडबिना १० अङ्क लेख्नुहोस्।')
            ->assertSee('कम्तीमा ८ वर्ण प्रयोग गर्नुहोस्।');
    }

    public function test_nepali_school_list_labels_each_repeated_control_with_the_school_name(): void
    {
        DrivingSchool::create(['name' => 'Pokhara Academy', 'status' => 'Approved', 'address' => 'Pokhara', 'phone' => '9800000001']);

        $this->withSession(['learner_locale' => 'ne'])->get(route('learn.schools'))
            ->assertOk()
            ->assertSee('aria-label="Pokhara Academy तुलना गर्नुहोस्"', false)
            ->assertSee('aria-label="Pokhara Academy को विवरण हेर्नुहोस्"', false)
            ->assertSee('aria-label="Pokhara Academy लाई कल गर्नुहोस्: 9800000001"', false);

        // Empty state is Nepali too, not leftover English.
        $this->get(route('learn.schools', ['q' => 'no-such-school-zzz']))
            ->assertOk()
            ->assertSee('तपाईंको खोजसँग मिल्ने स्वीकृत विद्यालय छैन।')
            ->assertDontSee('No approved schools match your search.');
    }

    public function test_nepali_school_page_translates_practice_mode_and_claim_warnings(): void
    {
        $school = DrivingSchool::create(['name' => 'Kathmandu Academy', 'status' => 'Approved', 'address' => 'Kathmandu']);

        $this->withSession(['learner_locale' => 'ne'])->get(route('learn.schools.show', $school->id))
            ->assertOk()
            ->assertSee('अभ्यास मोड: मूल्यहरू डेमो मूल्य हुन्।')
            ->assertSee('वास्तविक सिट आरक्षित हुँदैन')
            ->assertSee('यो निर्देशिका सूची हो।')
            ->assertDontSee('Practice mode: prices are demo prices')
            ->assertDontSee('This is a directory listing.');
    }

    public function test_practice_and_flashcard_progress_strings_come_from_translations(): void
    {
        $this->actingAs(User::factory()->create(['is_active' => true]));
        Question::create(['question' => 'Which action is safe?', 'option1' => 'Stop', 'option2' => 'Rush', 'option3' => 'Ignore', 'option4' => 'Speed', 'correctOption' => 'A', 'explanation' => 'Wait until safe.', 'status' => 'Published', 'category' => 'General', 'difficulty' => 'Easy']);
        $this->post(route('learn.practice.start'), ['count' => 5])->assertRedirect();
        $attempt = \App\Models\LearnerPracticeAttempt::firstOrFail();

        $this->withSession(['learner_locale' => 'ne'])->get(route('learn.practice.attempt', $attempt))
            ->assertOk()
            ->assertSee('data-answered-template=":total मध्ये :answered उत्तर दिइयो"', false)
            ->assertSee('data-flagged-template=":count समीक्षाका लागि चिन्ह लगाइयो"', false)
            // Label-in-name: accessible name starts with the visible
            // Nepali button text, then the question number.
            ->assertSee('aria-label="समीक्षाका लागि चिन्ह लगाउनुहोस्, प्रश्न 1"', false)
            ->assertDontSee("' answered'", false)
            ->assertDontSee('flagged for review\'', false);
    }

    public function test_premium_comparison_ticks_have_text_labels(): void
    {
        $this->actingAs(User::factory()->create(['is_active' => true]));
        $this->withSession(['learner_locale' => 'ne'])->get(route('learn.premium'))
            ->assertOk()
            ->assertSee('aria-label="समावेश छ"', false)
            ->assertSee('aria-label="समावेश छैन"', false);
    }

    public function test_password_toggle_and_settings_nav_labels_follow_language(): void
    {
        $js = file_get_contents(public_path('js/password-toggle.js'));
        $this->assertStringContainsString('पासवर्ड देखाउनुहोस्', $js);
        $this->assertStringContainsString('पासवर्ड लुकाउनुहोस्', $js);

        $this->actingAs(User::factory()->create(['is_active' => true]));
        $this->withSession(['learner_locale' => 'ne'])->get(route('learn.settings'))
            ->assertOk()
            ->assertSee('aria-label="खाता सेटिङका खण्डहरू"', false)
            ->assertDontSee('aria-label="Account settings sections"', false);
    }
}
