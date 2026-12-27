<?php

namespace Tests\Feature;

use App\Models\{DrivingSchool, SchoolMembership, User};
use Database\Seeders\DemoScenarioSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

// Partner truth: a school is a partner only when real staff from
// that school manage it here (a claim an admin approved). Seeded,
// demo, test and platform-admin staff never make a partner, so
// Bagmati / Nepal Driving Center stay Listed until claimed.
class PartnerListedTruthTest extends TestCase
{
    use RefreshDatabase;

    private function school(string $name): DrivingSchool
    {
        return DrivingSchool::create([
            'name' => $name, 'address' => 'Kathmandu', 'phone' => '01-1234567',
            'status' => 'Approved', 'booking_mode' => 'practice',
        ]);
    }

    private function member(DrivingSchool $school, User $user, string $role): void
    {
        SchoolMembership::updateOrCreate(
            ['driving_school_id' => $school->id, 'user_id' => $user->id],
            ['role' => $role, 'enrollment_status' => 'Active']);
    }

    // Mirrors the live rows: Bagmati and Nepal each have an Owner
    // account named "Test" (and each is Instructor at the other).
    public function test_bagmati_and_nepal_are_listed_with_only_test_staff(): void
    {
        $owner = User::factory()->create(['is_active' => true, 'name' => 'Test',
            'email' => 'owner.one@schoolmail.com.np']);
        $teacher = User::factory()->create(['is_active' => true, 'name' => 'Test',
            'email' => 'teacher.two@schoolmail.com.np']);
        $nepal = $this->school('Nepal Driving Center');
        $bagmati = $this->school('Bagmati Driving Center');
        $this->member($nepal, $owner, 'Owner');
        $this->member($bagmati, $teacher, 'Owner');
        $this->member($nepal, $teacher, 'Instructor');
        $this->member($bagmati, $owner, 'Instructor');

        foreach ([$nepal, $bagmati] as $school) {
            $this->assertFalse($school->fresh()->isPartner(), $school->name);
            $this->assertSame('listed', $school->fresh()->listingType(), $school->name);
            $this->get('/learn/schools/'.$school->id)->assertOk()
                ->assertSee('Listed school')
                ->assertDontSee('Partner school')
                ->assertSee('Is this your school?');
        }
        $rows = collect($this->getJson('/api/learner/schools')->assertOk()
            ->json('data.schools'))->keyBy('id');
        $this->assertSame('listed', $rows[$nepal->id]['listing_type']);
        $this->assertFalse($rows[$bagmati->id]['is_partner']);

        $admin = User::factory()->create(['role' => 'Admin', 'is_active' => true,
            'name' => 'Platform Admin', 'email' => 'admin@platform.com.np']);
        $this->actingAs($admin)->get('/admin/schools')->assertOk()
            ->assertSee('Listed school')
            ->assertDontSee('Partner school');
    }

    public function test_seeded_demo_test_and_admin_staff_never_make_a_partner(): void
    {
        $staff = [
            // Seeded school staff (DemoScenarioSeeder identity).
            ['name' => 'Prakash Adhikari', 'email' => 'prakash.adhikari@kantipur-driving.example.test'],
            // Seeded demo scenario / preview accounts.
            ['name' => 'Anisha Sharma', 'email' => 'demo.scenario.instructor@example.test'],
            ['name' => '[DEMO] Owner', 'email' => 'demo.owner@example.test'],
            // One-click demo account, real-looking email.
            ['name' => 'Demo Learner', 'email' => 'learner@schoolmail.com.np', 'is_demo' => true],
            // Manual test accounts.
            ['name' => 'Muse Test', 'email' => 'muse-test2@schoolmail.com.np'],
            ['name' => 'Test User', 'email' => 'person@schoolmail.com.np'],
            // Platform seed admin and any Admin-role account.
            ['name' => 'Seed Admin', 'email' => 'admin@admin.com',
                'role' => 'Admin', 'is_seed_admin' => true],
            ['name' => 'Platform Staff', 'email' => 'staff@platform.com.np', 'role' => 'Admin'],
            // The platform owner's own account is not school staff.
            ['name' => 'Sumit K C', 'email' => 'sumitkc74@gmail.com'],
            // A suspended real owner no longer manages the page.
            ['name' => 'Suspended Owner', 'email' => 'suspended@schoolmail.com.np',
                'suspended_at' => now()],
        ];
        foreach ($staff as $i => $attrs) {
            $school = $this->school('Listed School '.$i);
            // The seeded admin@admin.com already exists (TestCase seeds).
            $user = User::where('email', $attrs['email'])->first()
                ?? User::factory()->create(array_merge(['is_active' => true], $attrs));
            $this->member($school, $user, $i % 2 ? 'Manager' : 'Owner');
            $this->assertFalse($school->fresh()->isPartner(),
                $attrs['email'].' must not make a partner');
            $this->assertSame('listed', $school->fresh()->listingType(), $attrs['email']);
        }
    }

    public function test_claimed_school_with_real_staff_is_partner(): void
    {
        $bagmati = $this->school('Bagmati Driving Center');
        $claimant = User::factory()->create(['is_active' => true, 'is_demo' => false,
            'name' => 'Hari Bahadur', 'email' => 'hari@bagmati-driving.com.np']);
        // Claiming alone grants nothing: still Listed.
        $this->actingAs($claimant)->post('/learn/schools/'.$bagmati->id.'/claim', [
            'claim_role' => 'Owner', 'claim_phone' => '9800000000',
            'claim_proof' => 'Call the phone number on the listing and ask for me.',
        ])->assertRedirect()->assertSessionHas('success');
        $this->assertFalse($bagmati->fresh()->isPartner());

        // Admin approves the claim by granting the Owner role.
        $this->member($bagmati, $claimant, 'Owner');
        $this->assertTrue($bagmati->fresh()->isPartner());
        $this->assertSame('partner', $bagmati->fresh()->listingType());
        $this->get('/learn/schools/'.$bagmati->id)->assertOk()
            ->assertSee('Partner school')
            ->assertDontSee('Is this your school?');
        $this->getJson('/api/learner/schools/'.$bagmati->id)->assertOk()
            ->assertJsonPath('data.school.listing_type', 'partner')
            ->assertJsonPath('data.school.is_partner', true);

        // A real Manager likewise makes Nepal a partner.
        $nepal = $this->school('Nepal Driving Center');
        $manager = User::factory()->create(['is_active' => true, 'is_demo' => false,
            'name' => 'Gita Basnet', 'email' => 'gita@nepal-driving.com.np']);
        $this->member($nepal, $manager, 'Manager');
        $this->assertTrue($nepal->fresh()->isPartner());
    }

    public function test_seeded_scenario_staff_do_not_make_bagmati_or_nepal_partner(): void
    {
        config(['demo.scenarios_enabled' => true, 'demo.scenarios_password' => 'ReviewerDemo1234']);
        Queue::fake();
        $nepal = $this->school('Nepal Driving Center');
        $bagmati = $this->school('Bagmati Driving Center');

        $this->seed(DemoScenarioSeeder::class);

        $this->assertFalse($nepal->fresh()->isPartner());
        $this->assertFalse($bagmati->fresh()->isPartner());
        // Even promoted to Owner, seeded staff stay demo staff:
        // the scenario instructor on Nepal, a seeded regional
        // instructor on Bagmati.
        $scenario = User::where('email', 'demo.scenario.instructor@example.test')->firstOrFail();
        $this->member($nepal, $scenario, 'Owner');
        $regional = User::where('email', 'instructor@abc-pokhara.example.test')->firstOrFail();
        $this->member($bagmati, $regional, 'Owner');
        $this->assertFalse($nepal->fresh()->isPartner());
        $this->assertSame('listed', $bagmati->fresh()->listingType());
        $this->get('/learn/schools/'.$bagmati->id)->assertOk()
            ->assertSee('Listed school')
            ->assertSee('Is this your school?');
    }
}
