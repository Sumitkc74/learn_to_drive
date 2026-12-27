<?php

namespace Tests\Feature;

use App\Models\{DrivingSchool, SchoolMembership, SupportTicket, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// Slice C: partner vs listed distinction, verification freshness,
// simulated staff/vehicle/price labels, and the claim workflow.
class SliceCSchoolTrustLabelsTest extends TestCase
{
    use RefreshDatabase;

    private function school(array $extra = []): DrivingSchool
    {
        return DrivingSchool::create(array_merge([
            'name' => 'Listed Driving School', 'address' => 'Baneshwor, Kathmandu',
            'phone' => '01-1234567', 'status' => 'Approved', 'booking_mode' => 'practice',
            'source_name' => 'Example directory', 'source_url' => 'https://example.com/school',
            'last_verified_at' => now()->subDays(10),
            'package_14_price_paisa' => 1000000,
        ], $extra));
    }

    public function test_listed_school_is_labelled_listed_checked_and_simulated(): void
    {
        $school = $this->school();
        // Demo instructor must not turn a listing into a partner.
        $demo = User::factory()->create(['is_active' => true, 'is_demo' => true]);
        SchoolMembership::create(['driving_school_id' => $school->id, 'user_id' => $demo->id, 'role' => 'Owner']);

        $this->assertFalse($school->fresh()->isPartner());
        $this->assertSame('verified', $school->verificationState());
        $this->get('/learn/schools/'.$school->id)->assertOk()
            ->assertSee('Listed school')
            ->assertSee('Details checked')
            ->assertSee('Listing source: Example directory')
            ->assertSee('Open source')
            ->assertSee('Next re-check due')
            ->assertSee('instructor names are demo staff')
            ->assertSee('cars shown are demo vehicles')
            ->assertSee('prices are demo prices')
            ->assertSee('Is this your school?');
        $this->get('/learn/schools')->assertOk()->assertSee('Listed school');
    }

    public function test_partner_school_and_stale_verification_labels(): void
    {
        $school = $this->school(['last_verified_at' => now()->subDays(400)]);
        // Real claimed owner (factory @example.* would be a test account).
        $owner = User::factory()->create(['is_active' => true, 'is_demo' => false,
            'name' => 'Listed School Owner', 'email' => 'owner@listed-school.com.np']);
        SchoolMembership::create(['driving_school_id' => $school->id, 'user_id' => $owner->id, 'role' => 'Owner']);

        $this->assertTrue($school->fresh()->isPartner());
        $this->assertSame('stale', $school->verificationState());
        $this->get('/learn/schools/'.$school->id)->assertOk()
            ->assertSee('Partner school')
            ->assertSee('Check is out of date')
            ->assertDontSee('Is this your school?');
    }

    public function test_unrecorded_verification_is_not_guessed(): void
    {
        $school = $this->school(['source_name' => null, 'source_url' => null, 'last_verified_at' => null]);
        $this->assertSame('unrecorded', $school->verificationState());
        $this->assertNull($school->nextReverificationDue());
        $this->get('/learn/schools/'.$school->id)->assertOk()
            ->assertSee('Not checked yet')
            ->assertSee('Listing source not recorded yet.');
    }

    public function test_claim_creates_admin_ticket_without_granting_access(): void
    {
        $school = $this->school();
        $user = User::factory()->create(['is_active' => true, 'is_demo' => false]);
        $this->actingAs($user)->post('/learn/schools/'.$school->id.'/claim', [
            'claim_role' => 'Owner', 'claim_phone' => '9800000000',
            'claim_proof' => 'Call the phone number on the listing and ask for me.',
        ])->assertRedirect()->assertSessionHas('success');
        $this->assertDatabaseHas('support_tickets', [
            'user_id' => $user->id, 'type' => 'School claim',
            'content_type' => 'school', 'content_id' => $school->id, 'status' => 'New',
        ]);
        // No membership/access is granted by claiming alone.
        $this->assertFalse(SchoolMembership::where('user_id', $user->id)->exists());
        // Duplicate open claim is rejected.
        $this->actingAs($user)->post('/learn/schools/'.$school->id.'/claim', [
            'claim_role' => 'Owner', 'claim_phone' => '9800000000',
            'claim_proof' => 'Call the phone number on the listing and ask for me.',
        ])->assertSessionHasErrors('claim_proof');
        $this->assertSame(1, SupportTicket::where('type', 'School claim')->count());
    }

    public function test_partner_school_cannot_be_claimed_and_guest_cannot_claim(): void
    {
        $school = $this->school();
        $owner = User::factory()->create(['is_active' => true, 'is_demo' => false,
            'name' => 'Listed School Manager', 'email' => 'manager@listed-school.com.np']);
        SchoolMembership::create(['driving_school_id' => $school->id, 'user_id' => $owner->id, 'role' => 'Manager']);
        $user = User::factory()->create(['is_active' => true, 'is_demo' => false]);
        $payload = ['claim_role' => 'Owner', 'claim_phone' => '9800000000',
            'claim_proof' => 'Call the phone number on the listing and ask for me.'];
        $this->post('/learn/schools/'.$school->id.'/claim', $payload)->assertRedirect();
        $this->actingAs($user)->post('/learn/schools/'.$school->id.'/claim', $payload)
            ->assertSessionHasErrors('claim_proof');
        $this->assertSame(0, SupportTicket::where('type', 'School claim')->count());
    }

    public function test_compare_shows_listing_verification_and_source(): void
    {
        $a = $this->school();
        $b = $this->school(['name' => 'Second School', 'last_verified_at' => now()->subDays(400)]);
        $this->get('/learn/schools-compare?ids[]='.$a->id.'&ids[]='.$b->id)->assertOk()
            ->assertSee('Listed school')
            ->assertSee('Details checked')
            ->assertSee('out of date')
            ->assertSee('Example directory')
            ->assertSee('demo prices');
    }

    public function test_empty_school_search_offers_clear_action(): void
    {
        $this->school();
        $this->get('/learn/schools?q=zzzz-no-match')->assertOk()
            ->assertSee('No schools found.')
            ->assertSee('Clear search and filters');
    }
}
