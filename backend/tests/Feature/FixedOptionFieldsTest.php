<?php

namespace Tests\Feature;

use App\Models\Question;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FixedOptionFieldsTest extends TestCase
{
    use RefreshDatabase;

    public function test_dead_scaffold_auth_views_are_gone_and_learner_register_has_no_role_field(): void
    {
        // The laravel/ui scaffold views referenced routes that do not
        // exist here (register, password.confirm, verification.resend)
        // and the register one offered a self-service Admin role. They
        // were deleted; registration is the learner form, which must
        // never let a visitor pick their own role.
        foreach (['auth/register.blade.php', 'auth/verify.blade.php', 'auth/passwords/confirm.blade.php'] as $view) {
            $this->assertFileDoesNotExist(resource_path('views/'.$view));
        }

        $this->get(route('learn.register'))
            ->assertOk()
            ->assertDontSee('name="role"', false);
    }

    public function test_question_form_renders_fixed_fields_as_dropdowns(): void
    {
        $admin = User::factory()->create(['role' => 'Admin']);

        $this->actingAs($admin)->get(route('addQuestion'))
            ->assertOk()
            ->assertSee('<select id="category" name="category"', false)
            ->assertSee('<select id="difficulty" name="difficulty"', false)
            ->assertSee('<select id="status" name="status"', false)
            ->assertSee('<select id="correctOption" name="correctOption"', false)
            ->assertSee('<option value="General"', false)
            ->assertSee('<option value="Road Safety"', false)
            ->assertSee('<option value="Hard"', false)
            ->assertSee('<option value="Published"', false)
            ->assertSee('<option value="D"', false);
    }

    public function test_question_form_submit_still_works_with_dropdown_values(): void
    {
        $admin = User::factory()->create(['role' => 'Admin']);

        $this->actingAs($admin)->post(route('insertQuestion'), [
            'question' => 'What must a driver do at a red traffic light?',
            'option1' => 'Stop',
            'option2' => 'Slow down and continue',
            'option3' => 'Speed up',
            'option4' => 'Turn around',
            'correctOption' => 'A',
            'category' => 'Traffic Rules',
            'difficulty' => 'Easy',
            'explanation' => 'A red light means stop.',
            'status' => 'Published',
        ])->assertRedirect();

        $this->assertDatabaseHas('questions', [
            'question' => 'What must a driver do at a red traffic light?',
            'correctOption' => 'A',
            'category' => 'Traffic Rules',
            'difficulty' => 'Easy',
            'status' => 'Published',
        ]);
        $this->assertSame(1, Question::count());
    }
}
