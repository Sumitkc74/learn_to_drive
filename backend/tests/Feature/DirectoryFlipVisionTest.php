<?php
namespace Tests\Feature;
use App\Models\{TrafficSign,VisionTest};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
class DirectoryFlipVisionTest extends TestCase
{
    use RefreshDatabase;
    public function test_sign_flip_mode_and_default_list(): void
    {
        TrafficSign::create(['name'=>'Stop and give way','nepaliSignName'=>'रोक्नुहोस्','description'=>'Stop here.','image'=>'demo']);
        $this->get(route('learn.library','traffic-sign'))->assertOk()->assertSee('Flippable cards')->assertSee('Explore');
        $this->get(route('learn.library',['type'=>'traffic-sign','mode'=>'flip']))->assertOk()
            ->assertSee('flip-card',false)->assertSee('Flip to see the answer')->assertSee('Stop and give way');
    }
    public function test_vision_shows_on_page_without_explore_and_flip_works(): void
    {
        VisionTest::create(['testNumber'=>42,'image'=>'demo']);
        $this->get(route('learn.library','vision-test'))->assertOk()->assertSee('Reveal the number')->assertDontSee('Explore →');
        $this->get(route('learn.library',['type'=>'vision-test','mode'=>'flip']))->assertOk()->assertSee('flip-card',false)->assertSee('42');
    }
    public function test_plans_nav_active_and_legal_updates(): void
    {
        $this->get(route('learn.premium'))->assertOk()->assertSee('aria-current="page" >Plans',false);
        $this->get(route('learn.privacy'))->assertOk()->assertSee('Northflank')->assertSee('Resend')->assertSee('Practice mode');
        $this->get(route('learn.terms'))->assertOk()->assertSee('Practice mode and payments');
        $this->get(route('learn.cookies'))->assertOk()->assertSee('local storage');
    }

    public function test_flip_card_clickable_and_pagination_centered_single_with_list_anchor(): void
    {
        for ($i = 1; $i <= 13; $i++) {
            TrafficSign::create(['name' => "Sign $i", 'nepaliSignName' => "चिन्ह $i", 'description' => 'Desc.', 'image' => 'demo']);
        }
        $this->get(route('learn.library', ['type' => 'traffic-sign', 'mode' => 'flip']))
            ->assertOk()
            ->assertSee('class="flip-card"', false)
            ->assertDontSee('class="flip-card" tabindex="0"', false)
            ->assertSee('id="library-results"', false)
            ->assertSee('mode=flip&amp;page=2#library-results', false)
            ->assertDontSee('Page 1 of 2');
        $js = file_get_contents(public_path('js/flip-cards.js'));
        $this->assertStringContainsString("closest('.flip-card')", $js);
        $this->assertStringContainsString('inert', $js);
    }
}
