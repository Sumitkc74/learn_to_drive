<?php

namespace Tests\Feature;

use App\Models\Question;
use App\Models\User;
use Database\Seeders\RealContentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OfficialPoolsTest extends TestCase
{
    use RefreshDatabase;

    public function test_official_pools_seed_500_per_category_with_subject_counts(): void
    {
        $this->seed(RealContentSeeder::class);

        foreach (['A/K', 'B'] as $category) {
            $pool = Question::where('source', 'dotm-2082-83')->where('licence_category', $category);
            $this->assertSame(500, (clone $pool)->count(), "Category $category pool must hold 500 questions.");
            $this->assertSame(130, (clone $pool)->where('category', 'Vehicle Operation')->count());
            $this->assertSame(90, (clone $pool)->where('category', 'Vehicle Acts and Rules')->count());
            $this->assertSame(80, (clone $pool)->where('category', 'Technical and Mechanical Knowledge')->count());
            $this->assertSame(30, (clone $pool)->where('category', 'Environmental Pollution')->count());
            $this->assertSame(60, (clone $pool)->where('category', 'Accident Awareness')->count());
            $this->assertSame(110, (clone $pool)->where('category', 'Traffic Signals')->count());
            // Sign-image questions have no diagram yet: Draft, not served.
            $this->assertSame(85, (clone $pool)->where('status', 'Draft')->count());
            $this->assertSame(415, (clone $pool)->where('status', 'Published')->count());
        }
        $this->assertSame(0, Question::where('source', 'dotm-2082-83')->whereNotIn('correctOption', ['A', 'B', 'C', 'D'])->count());

        $first = Question::where('source', 'dotm-2082-83')->where('licence_category', 'B')->where('source_number', 1)->first();
        $this->assertSame('D', $first->correctOption);
        $this->assertSame('pedestrian', $first->option4);
    }

    public function test_mock_draws_25_from_chosen_licence_category_only(): void
    {
        $this->seed(RealContentSeeder::class);
        $user = User::factory()->create(['is_active' => true]);

        $response = $this->actingAs($user)->post(route('learn.practice.start'), [
            'mode' => 'mock', 'count' => 25, 'language' => 'en', 'licence_category' => 'B',
        ]);
        $response->assertRedirect();
        $attempt = \App\Models\LearnerPracticeAttempt::where('user_id',$user->id)->latest()->first();
        $this->assertCount(25, $attempt->questions);
        $ids = collect($attempt->questions)->pluck('id');
        $this->assertSame(25, Question::whereIn('id', $ids)->where('licence_category', 'B')->count());
    }

    public function test_practice_licence_filter_excludes_other_category(): void
    {
        $this->seed(RealContentSeeder::class);
        $user = User::factory()->create(['is_active' => true]);

        $this->actingAs($user)->post(route('learn.practice.start'), [
            'count' => 20, 'language' => 'en', 'licence_category' => 'A/K',
        ])->assertRedirect();
        $attempt = \App\Models\LearnerPracticeAttempt::where('user_id',$user->id)->latest()->first();
        $ids = collect($attempt->questions)->pluck('id');
        $this->assertSame(0, Question::whereIn('id', $ids)->where('licence_category', 'B')->count());
    }
}
