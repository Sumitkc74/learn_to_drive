<?php

namespace Tests\Feature;

use Database\Seeders\RealContentSeeder;
use Tests\TestCase;

/**
 * Secondary human review (AI-assisted), 31 Dec 2026: corrections
 * applied from the answered 441-row review sheet.
 */
class ReviewSheetCorrectionsTest extends TestCase
{
    public function test_hyphen_space_extraction_typos_are_cleaned(): void
    {
        $this->assertSame(
            'What does the right hand control on a two-wheeler?',
            RealContentSeeder::cleanOfficialText('What does the right hand control on a two- wheeler?', 101)
        );
        $this->assertSame(
            'smoke from a well-conditioned vehicle?',
            RealContentSeeder::cleanOfficialText('smoke from a well- conditioned vehicle?', 269)
        );
    }

    public function test_disputed_official_questions_carry_reviewer_notes(): void
    {
        $notes = (new \ReflectionClass(RealContentSeeder::class))->getConstant('REVIEWER_NOTES');
        $this->assertCount(13, $notes);
        $this->assertStringContainsString('steering control', $notes['B:331']);
        $this->assertStringContainsString('needs confirmation', $notes['B:260']);
        $this->assertSame(23, RealContentSeeder::VERSION);
    }

    public function test_reviewer_translation_corrections_applied(): void
    {
        $ne = json_decode(file_get_contents(lang_path('ne.json')), true);
        $this->assertSame(
            'यी अभ्यास बुकिङहरू परीक्षणका लागि मात्र हुन् र वास्तविक सिट आरक्षित हुँदैन।',
            $ne['Practice bookings are simulated and no real seat is reserved.']
        );
        $this->assertSame('बुक गर्ने व्यक्ति', $ne['Booked by']);
        // Kept in English per the owner's earlier decision.
        $this->assertSame('GitHub repository ↗', $ne['GitHub repository ↗']);
    }
}
