<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    // actingAs bypasses the login response that normally establishes this marker.
    public function actingAs(\Illuminate\Contracts\Auth\Authenticatable $user, $guard = null)
    {
        if($guard===null || $guard==='web'){
            $this->withSession(['browser_password.'.$user->getAuthIdentifier()=>$user->getAuthPassword()]);
        }
        return parent::actingAs($user,$guard);
    }

    /** Confirmed partner school: a real active Owner membership, so
     * its instructors/cars/prices/courses are public (not sample). */
    protected function makePartner(\App\Models\DrivingSchool $school): \App\Models\DrivingSchool
    {
        $owner = \App\Models\User::factory()->create(['is_active' => true, 'name' => 'School Owner', 'email' => 'owner.'.$school->id.'.'.uniqid().'@gmail.com']);
        \App\Models\SchoolMembership::create(['driving_school_id' => $school->id, 'user_id' => $owner->id, 'role' => 'Owner']);
        return $school;
    }

    protected function setUp(): void
    {
        parent::setUp();
        \Illuminate\Support\Facades\Storage::fake('protected-media');
        $this->withoutVite(); // CI has no built frontend manifest
    }

    /**
     * Seed the database after RefreshDatabase runs its migrations.
     */
    protected $seed = true;
}
