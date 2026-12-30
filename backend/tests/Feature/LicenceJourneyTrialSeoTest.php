<?php

namespace Tests\Feature;

use App\Models\DrivingSchool;
use App\Models\Question;
use App\Models\TrafficSign;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LicenceJourneyTrialSeoTest extends TestCase
{
    use RefreshDatabase;

    public function test_licence_journey_checklist_page_with_sources(): void
    {
        $this->get(route('learn.licence-journey'))->assertOk()
            ->assertSee('Licence journey checklist')
            ->assertSee('Apply online on your province portal')
            ->assertSee('Written exam (likhit)')
            ->assertSee('Trial (practical driving test)')
            ->assertSee('card collection', false)
            ->assertSee('https://edlvrs.dotm.gov.np/', false)
            ->assertSee('dotm.gov.np/content/111', false)
            ->assertSee('details-of-printed-licenses', false)
            ->assertSee('Unverified');
        // Entry point from the library hub.
        $this->get(route('learn.library.home'))->assertOk()
            ->assertSee(route('learn.licence-journey'), false)
            ->assertSee(route('learn.trial-prep'), false);
        $this->get('/sitemap.xml')->assertOk()
            ->assertSee('/learn/licence-journey', false)
            ->assertSee('/learn/trial-prep', false);
    }

    public function test_trial_prep_diagram_mistakes_and_labelled_video_searches(): void
    {
        $this->get(route('learn.trial-prep'))->assertOk()
            ->assertSee('Illustrative only')
            ->assertSee('not an official course layout')
            ->assertSee('Figure-eight')
            ->assertSee('Common mistakes to avoid')
            ->assertSee('No official DoTM trial-video channel could be verified')
            ->assertSee('youtube.com/results?search_query=', false)
            ->assertDontSee('youtube-nocookie.com/embed', false);
    }

    public function test_traffic_sign_page_has_bilingual_title_meta_and_canonical(): void
    {
        $sign = TrafficSign::create(['name' => 'Stop sign', 'nepaliSignName' => 'रोक्नुहोस्',
            'description' => 'Come to a complete stop.', 'image' => '', 'category' => 'Mandatory']);
        // English page: English name; Nepali page: Nepali name.
        $this->assertStringContainsString('Stop sign — Traffic sign in Nepal', $sign->seoTitle());
        app()->setLocale('ne');
        $this->assertStringContainsString('रोक्नुहोस्', $sign->seoTitle());
        $this->assertStringContainsString('रोक्नुहोस्', $sign->seoDescription());
        app()->setLocale('en');
        $this->get(route('learn.detail', ['traffic-sign', $sign->id]))->assertOk()
            ->assertSee('<title>Stop sign — Traffic sign in Nepal', false)
            ->assertSee('name="description" content="Stop sign.', false)
            ->assertSee('rel="canonical"', false);
        $this->withSession(['learner_locale' => 'ne'])
            ->get(route('learn.detail', ['traffic-sign', $sign->id]))->assertOk()
            ->assertSee('<title>रोक्नुहोस्', false);
    }

    public function test_question_collection_year_derived_from_source_fields(): void
    {
        $official = new Question(['source' => 'dotm-2082-83',
            'source_document' => 'DoTM 2082-83 question collection, Category B']);
        $this->assertSame('2082-83', $official->collectionYear());
        $this->assertStringContainsString('2082-83', $official->collectionYearLabel());
        $this->assertSame('2082-83', Question::collectionYearForSource('dotm-2082-83'));
        $appWritten = new Question(['source' => null, 'source_document' => null]);
        $this->assertNull($appWritten->collectionYear());
        $this->assertNull($appWritten->collectionYearLabel());
        $this->assertNull(Question::collectionYearForSource(null));
    }

    public function test_overdue_school_is_flagged_not_hidden(): void
    {
        config(['schools.reverification_days' => 180]);
        $stale = DrivingSchool::create(['name' => 'Stale Roads', 'status' => 'Approved',
            'last_verified_at' => now()->subDays(181)]);
        $fresh = DrivingSchool::create(['name' => 'Fresh Roads', 'status' => 'Approved',
            'last_verified_at' => now()->subDays(10)]);
        $this->assertTrue($stale->isReverificationOverdue());
        $this->assertFalse($fresh->isReverificationOverdue());
        // Still listed and viewable, with the overdue flag.
        $this->get(route('learn.schools'))->assertOk()->assertSee('Stale Roads')
            ->assertSee('Re-check overdue');
        $this->get(route('learn.schools.show', $stale))->assertOk()
            ->assertSee('Stale Roads')->assertSee('Re-check overdue');
    }
}
