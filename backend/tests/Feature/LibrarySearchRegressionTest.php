<?php

namespace Tests\Feature;

use App\Models\ExamInformation;
use App\Models\ExamPaper;
use App\Models\Notice;
use App\Models\TrafficSign;
use App\Models\Tutorial;
use App\Models\VisionTest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Regression: library search 500'd on PostgreSQL because the
 * vision-test field (camelCase testNumber) was used unquoted in
 * ORDER BY LOWER(testNumber) — PostgreSQL folds unquoted
 * identifiers to lowercase, so the column did not exist. The fix
 * quotes the column through the grammar and CASTs it to text.
 * SQLite tests cannot reproduce the folding, so this test pins the
 * behaviour search must keep for every type, vision tests included:
 * a match in each collection, found by its title field, HTTP 200.
 */
class LibrarySearchRegressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_search_finds_a_match_in_every_collection(): void
    {
        TrafficSign::create(['name' => 'Zebraunit sign', 'nepaliSignName' => 'चिन्ह', 'description' => 'x', 'image' => '']);
        ExamPaper::create(['name' => 'Zebraunit question bank', 'description' => 'x', 'language' => 'English']);
        ExamInformation::create(['name' => 'Zebraunit exam guide', 'description' => 'x', 'language' => 'English']);
        Tutorial::create(['title' => 'Zebraunit tutorial', 'description' => 'x', 'videoLink' => 'https://example.com/v']);
        Notice::create(['title' => 'Zebraunit notice', 'description' => 'x', 'nepaliTitle' => 'x', 'nepaliDescription' => 'x', 'status' => 'Published']);

        $this->get(route('learn.library.search', ['q' => 'Zebraunit']))
            ->assertOk()
            ->assertSee('Zebraunit sign')
            ->assertSee('Zebraunit question bank')
            ->assertSee('Zebraunit exam guide')
            ->assertSee('Zebraunit tutorial')
            ->assertSee('Zebraunit notice');
    }

    public function test_search_matches_vision_test_by_its_number(): void
    {
        VisionTest::create(['testNumber' => 4242, 'image' => 'plate.png']);
        VisionTest::create(['testNumber' => 99, 'image' => 'plate.png']);

        // Exact number and a partial number both go through the
        // quoted/CAST ordering that used to 500 on PostgreSQL.
        $this->get(route('learn.library.search', ['q' => '4242']))
            ->assertOk()->assertSee('Vision practice')->assertSee('4242');
        $this->get(route('learn.library.search', ['q' => '424']))
            ->assertOk()->assertSee('4242');
    }

    public function test_search_with_no_match_and_empty_query_stay_ok(): void
    {
        VisionTest::create(['testNumber' => 4242, 'image' => 'plate.png']);

        $this->get(route('learn.library.search', ['q' => 'nothingmatches']))
            ->assertOk()->assertSee('No resources matched.');
        $this->get(route('learn.library.search'))->assertOk();
    }
}
