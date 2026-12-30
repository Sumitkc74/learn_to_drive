<?php

namespace Tests\Feature;

use App\Models\DrivingSchool;
use App\Models\Notice;
use App\Models\Question;
use App\Models\TrafficSign;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SchoolFilterOfflinePremiumTest extends TestCase
{
    use RefreshDatabase;

    private function school(string $name, string $address, int $pricePaisa): void
    {
        $this->makePartner(DrivingSchool::create(['name' => $name, 'address' => $address,
            'status' => 'Approved', 'booking_mode' => 'practice',
            'package_14_price_paisa' => $pricePaisa]));
    }

    public function test_location_filter_groups_areas_under_city_and_price_is_one_fieldset(): void
    {
        $this->school('Alpha School', 'Chabahil, Kathmandu', 800000);
        $this->school('Beta School', 'Baneshwor, Kathmandu', 1500000);
        $this->school('Gamma School', 'Bagar, Pokhara', 1000000);

        $response = $this->get(route('learn.schools'))->assertOk()
            ->assertSee('<optgroup label="Kathmandu">', false)
            ->assertSee('<optgroup label="Pokhara">', false)
            ->assertSee('All of Kathmandu (2)')
            ->assertSee('Chabahil (1)')
            ->assertSee('<fieldset class="price-range">', false)
            ->assertSee('14-day package price');

        // Min and max live inside the same fieldset.
        $html = $response->getContent();
        $fieldset = substr($html, strpos($html, '<fieldset class="price-range">'));
        $fieldset = substr($fieldset, 0, strpos($fieldset, '</fieldset>'));
        $this->assertStringContainsString('name="min_price"', $fieldset);
        $this->assertStringContainsString('name="max_price"', $fieldset);

        // Whole-city and area filters both work.
        $this->get(route('learn.schools', ['location' => 'Kathmandu']))
            ->assertOk()->assertSee('Alpha School')->assertSee('Beta School')
            ->assertDontSee('Gamma School');
        $this->get(route('learn.schools', ['location' => 'Bagar']))
            ->assertOk()->assertSee('Gamma School')->assertDontSee('Alpha School');
        $this->get(route('learn.schools', ['min_price' => 10000, 'max_price' => 10000]))
            ->assertOk()->assertSee('Gamma School')->assertDontSee('Alpha School')
            ->assertDontSee('Beta School');
    }

    public function test_offline_pack_carries_version_date_and_progress_tools(): void
    {
        Question::create(['question' => 'Q?', 'option1' => 'a', 'option2' => 'b',
            'option3' => 'c', 'option4' => 'd', 'correctOption' => 'A',
            'category' => 'Traffic Rules', 'status' => 'Published']);
        TrafficSign::create(['name' => 'Stop', 'nepaliSignName' => 'रोक्नुहोस्',
            'description' => 'Stop.', 'image' => '', 'category' => 'Prohibitory']);
        Notice::create(['title' => 'Notice one', 'description' => 'x', 'nepaliTitle' => 'x', 'nepaliDescription' => 'x', 'status' => 'Published']);

        $json = $this->get(route('learn.offline-pack.json'))->assertOk()->json();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}$/', $json['version']);
        $this->assertNotEmpty($json['generated_at']);
        $this->assertSame(['questions' => 1, 'signs' => 1, 'notices' => 1], $json['counts']);
        $this->assertSame('Prohibitory', $json['signs'][0]['category']);

        $this->get(route('learn.offline'))->assertOk()
            ->assertSee('Pack version '.$json['version'])
            ->assertSee('Generated');

        $this->get(route('learn.offline-pack'))->assertOk()
            ->assertSee('Export progress', false)
            ->assertSee('Import progress', false)
            ->assertSee('ltd-offline-progress-', false)
            ->assertSee('Traffic signs', false)
            ->assertSee('Notices', false);
    }

    public function test_premium_guest_sees_comparison_once(): void
    {
        config(['payments.amount_paisa' => 50000, 'payments.lifetime' => true, 'payments.days' => 0]);
        $response = $this->get(route('learn.premium'))->assertOk()
            ->assertSee('Start free. Grow with Premium.')
            ->assertDontSee('compare-table', false);
        // The Rs 500 price is stated once for guests (tier card),
        // not repeated in a second paragraph.
        $this->assertSame(1, substr_count($response->getContent(), 'Rs 500'));
    }

    public function test_demo_gallery_uses_existing_screenshots(): void
    {
        $response = $this->get(route('learn.demo'))->assertOk();
        foreach (['schools', 'library', 'notices', 'question-banks', 'tutorials'] as $shot) {
            $response->assertSee("images/demo/{$shot}.jpg", false);
            $this->assertFileExists(public_path("images/demo/{$shot}.jpg"));
        }
    }

    public function test_demo_screenshot_cards_share_one_thumbnail_box(): void
    {
        // Mixed capture shapes (960x500 pages, 640x828 portrait admin)
        // must not set card height: every screenshot sits in the same
        // fixed-aspect contain box, so no row stretches tall.
        $content = $this->get(route('learn.demo'))->assertOk()->getContent();
        $this->assertSame(10, substr_count($content, 'card screenshot-card'));
        $this->assertStringContainsString('grid screenshot-grid', $content);
        $this->assertStringNotContainsString('style="width:100%;height:auto', $content);
        $css = file_get_contents(public_path('css/learner.css'));
        $this->assertMatchesRegularExpression('/\.screenshot-card img\{[^}]*aspect-ratio:48\/25;[^}]*object-fit:contain;/', $css);
        $this->assertMatchesRegularExpression('/\.screenshot-grid\{align-items:start\}/', $css);
        // The schools capture had a blank, tile-less map along its
        // bottom; the shipped image is cropped above it (960x308)
        // until a recapture with tiles loaded replaces it.
        [$width, $height] = getimagesize(public_path('images/demo/schools.jpg'));
        $this->assertSame([960, 308], [$width, $height]);
        $this->assertStringContainsString('images/demo/schools.jpg', $content);
        $this->assertMatchesRegularExpression('/schools\.jpg" width="960" height="308"/', $content);
    }
}
