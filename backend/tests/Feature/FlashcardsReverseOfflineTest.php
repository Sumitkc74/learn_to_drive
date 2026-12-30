<?php
namespace Tests\Feature;

use App\Models\TrafficSign;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Flashcards smoother (card fragment swap, reverse meaning -> sign
 * multiple choice) and offline pack discoverability from home and
 * practice. No-JS paths are the plain links / GET form asserted here.
 */
class FlashcardsReverseOfflineTest extends TestCase
{
    use RefreshDatabase;

    private function sign(string $name, string $category = 'Mandatory'): TrafficSign
    {
        $sign = TrafficSign::create([
            'name' => $name,
            'nepaliSignName' => $name.' नेपाली',
            'description' => 'Meaning of '.$name.'.',
            'image' => '',
            'category' => $category,
        ]);
        $sign->addMedia(UploadedFile::fake()->image(strtolower(str_replace(' ', '-', $name)).'.png'))
            ->toMediaCollection('default', 'public');
        return $sign;
    }

    private function seedSigns(): array
    {
        Storage::fake('public');
        return [
            $this->sign('Alpha sign'),
            $this->sign('Bravo sign'),
            $this->sign('Charlie sign'),
            $this->sign('Delta sign'),
            $this->sign('Echo sign', 'Warning'),
        ];
    }

    public function test_reverse_mode_offers_meaning_with_sign_choices(): void
    {
        [$alpha] = $this->seedSigns();

        $response = $this->get(route('learn.flashcards', ['mode' => 'reverse']))
            ->assertOk()
            ->assertSee('Which sign has this meaning?')
            ->assertSee('Meaning of Alpha sign.')
            ->assertSee('data-reverse-form', false)
            ->assertSee('Check the answer')
            ->assertSee('Alpha sign')
            ->assertDontSee('Reveal the answer');

        preg_match_all('/name="choice" value="(\d+)"/', $response->getContent(), $matches);
        $this->assertCount(4, $matches[1], 'reverse card offers four sign choices');
        $this->assertContains((string) $alpha->id, $matches[1]);

        // Same card, same options in the same order on reload, so the
        // no-JS check does not reshuffle under the learner.
        $again = $this->get(route('learn.flashcards', ['mode' => 'reverse']))->assertOk();
        preg_match_all('/name="choice" value="(\d+)"/', $again->getContent(), $againMatches);
        $this->assertSame($matches[1], $againMatches[1]);
    }

    public function test_reverse_mode_no_js_check_marks_correct_and_wrong(): void
    {
        [$alpha, , , $delta] = $this->seedSigns();

        $this->get(route('learn.flashcards', ['mode' => 'reverse', 'choice' => $alpha->id]))
            ->assertOk()
            ->assertSee('Correct — this is Alpha sign.')
            ->assertSee('flashcard-choice correct', false);

        $this->get(route('learn.flashcards', ['mode' => 'reverse', 'choice' => $delta->id]))
            ->assertOk()
            ->assertSee('Not quite — the sign for this meaning is Alpha sign.')
            ->assertSee('flashcard-choice incorrect', false);

        // A choice that was never offered is ignored, not marked.
        $this->get(route('learn.flashcards', ['mode' => 'reverse', 'choice' => 999999]))
            ->assertOk()
            ->assertDontSee('Correct — this is Alpha sign.')
            ->assertDontSee('Not quite — the sign for this meaning is Alpha sign.');
    }

    public function test_flashcard_fragment_returns_only_the_card_for_js_swap(): void
    {
        $this->seedSigns();

        $this->get(route('learn.flashcards'))
            ->assertOk()
            ->assertSee('data-flashcard-card', false)
            ->assertSee('data-flashcard-nav', false)
            ->assertSee('js/learner-flashcards.js', false)
            ->assertSee('Meaning → sign');

        $fragment = $this->withHeaders(['X-Flashcard-Fragment' => '1'])
            ->get(route('learn.flashcards', ['page' => 2]))
            ->assertOk()
            ->assertSee('data-flashcard-card', false)
            ->assertSee('Card 2 / 5');
        $this->assertStringNotContainsString('<html', $fragment->getContent());
        $this->assertStringNotContainsString('Know the sign?', $fragment->getContent());

        $js = file_get_contents(public_path('js/learner-flashcards.js'));
        foreach (['X-Flashcard-Fragment', 'pushState', 'popstate', 'location.assign', 'data-reverse-form'] as $needle) {
            $this->assertStringContainsString($needle, $js);
        }
    }

    public function test_next_link_keeps_category_and_reverse_mode(): void
    {
        $this->seedSigns();

        $html = $this->get(route('learn.flashcards', ['mode' => 'reverse', 'category' => 'Mandatory']))
            ->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/href="[^"]*page=2[^"]*"/', $html);
        $this->assertStringContainsString('mode=reverse', $html);
        $this->assertStringContainsString('category=Mandatory', $html);
        // Page 2 of the filtered deck is still a Mandatory sign.
        $this->get(route('learn.flashcards', ['mode' => 'reverse', 'category' => 'Mandatory', 'page' => 2]))
            ->assertOk()->assertSee('Meaning of Bravo sign.')->assertSee('Card 2 / 4');
    }

    public function test_offline_pack_is_discoverable_from_home_and_practice(): void
    {
        $this->seedSigns();
        foreach ([route('learn.home'), route('learn.practice')] as $url) {
            $this->get($url)->assertOk()
                ->assertSee('id="offline-practice"', false)
                ->assertSee('Download the offline study pack')
                ->assertSee('href="'.route('learn.offline-pack').'"', false)
                ->assertSee('Download offline pack (HTML)')
                ->assertSee('Download offline pack (JSON)');
        }

        $this->withSession(['learner_locale' => 'ne'])->get(route('learn.practice'))
            ->assertOk()
            ->assertSee('अफलाइन अध्ययन प्याक डाउनलोड गर्नुहोस्')
            ->assertSee('अफलाइन अभ्यास');
        $this->withSession(['learner_locale' => 'ne'])->get(route('learn.flashcards', ['mode' => 'reverse']))
            ->assertOk()->assertSee('अर्थ → सङ्केत');
    }
}
