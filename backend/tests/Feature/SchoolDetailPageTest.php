<?php

namespace Tests\Feature;

use App\Models\{DrivingSchool, LessonVehicle, SchoolMembership, User};
use App\Support\SchoolMedia;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SchoolDetailPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_school_page_shows_instructors_and_vehicles(): void
    {
        $school = DrivingSchool::create([
            'name' => 'Nepal Driving Center', 'address' => 'Chabahil',
            'phone' => '01-1234567', 'status' => 'Approved',
        ]);
        $this->makePartner($school);
        $instructor = User::factory()->create(['name' => 'Sita Tamang', 'is_active' => true]);
        SchoolMembership::create([
            'driving_school_id' => $school->id, 'user_id' => $instructor->id,
            'role' => 'Instructor',
        ]);
        LessonVehicle::create([
            'driving_school_id' => $school->id, 'instructor_id' => $instructor->id,
            'name' => 'Maruti Suzuki Alto', 'registration' => 'Ba 1 Cha 1234', 'transmission' => 'Manual',
        ]);

        $this->get('/learn/schools/'.$school->id)
            ->assertOk()
            ->assertSee('Nepal Driving Center')
            ->assertSee('Available instructors')
            ->assertSee('Available vehicles')
            ->assertSee('Sita Tamang')
            ->assertSee('Maruti Suzuki Alto')
            // Public profile hides the plate, like the booking pages.
            ->assertDontSee('Ba 1 Cha 1234')
            // Readable rows: eyebrow headings, name line, muted detail line.
            ->assertSee('school-staff-heading', false)
            ->assertSee('<span class="school-staff-name">Sita Tamang</span>', false)
            ->assertSee('<span class="school-staff-name">Maruti Suzuki Alto</span>', false)
            ->assertSee('<span class="school-staff-detail">Manual</span>', false)
            // Sections are not mixed: no car under the instructor,
            // no instructor name under the vehicle.
            ->assertDontSee('Maruti Suzuki Alto · Manual')
            ->assertDontSee('Manual · Sita Tamang');
        // Order: sourced contact, instructors, vehicles, packages.
        $content = $this->get('/learn/schools/'.$school->id)->assertOk()->getContent();
        $this->assertLessThan(strpos($content, 'Available instructors'), strpos($content, 'school-contact-heading'));
        $this->assertLessThan(strpos($content, 'Available vehicles'), strpos($content, 'Available instructors'));
        $this->assertLessThan(strpos($content, 'Class packages'), strpos($content, 'Available vehicles'));
        $instructors = substr($content, strpos($content, 'Available instructors'));
        $instructors = substr($instructors, 0, strpos($instructors, 'Available vehicles'));
        $this->assertStringContainsString('Sita Tamang', $instructors);
        $this->assertStringNotContainsString('Maruti Suzuki Alto', $instructors);
    }

    // Regression: slot maths (slots x days) must not re-query
    // instructors/vehicles per slot — that timed the page out on
    // small instances. Query count stays flat regardless of slots.
    public function test_school_page_query_count_stays_flat(): void
    {
        $school = DrivingSchool::create([
            'name' => 'Nepal Driving Center', 'address' => 'Chabahil',
            'phone' => '01-1234567', 'status' => 'Approved',
        ]);
        $this->makePartner($school);
        $instructor = User::factory()->create(['name' => 'Sita Tamang', 'is_active' => true]);
        SchoolMembership::create([
            'driving_school_id' => $school->id, 'user_id' => $instructor->id,
            'role' => 'Instructor',
        ]);
        LessonVehicle::create([
            'driving_school_id' => $school->id, 'instructor_id' => $instructor->id,
            'name' => 'Maruti Suzuki Alto', 'registration' => 'Ba 1 Cha 1234', 'transmission' => 'Manual',
        ]);

        DB::enableQueryLog();
        $this->get('/learn/schools/'.$school->id.'?package_days=30&package_minutes=30')
            ->assertOk()->assertSee('Nepal Driving Center');
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertLessThan(40, $queries, "School detail ran {$queries} queries");
    }

    // Same one-picture carousel as the dialog: main photo first,
    // then gallery, arrows + dots, no gallery strip below.
    public function test_school_page_carousel_starts_with_main_photo_and_has_dots(): void
    {
        $school = DrivingSchool::create(['name' => 'Carousel Academy', 'status' => 'Approved']);
        $this->makePartner($school);
        $school->addMedia(UploadedFile::fake()->image('main.png'))->toMediaCollection(SchoolMedia::LOGO_COLLECTION);
        $school->addMedia(UploadedFile::fake()->image('yard.png'))->toMediaCollection(SchoolMedia::GALLERY_COLLECTION);
        $school->addMedia(UploadedFile::fake()->image('cabin.png'))->toMediaCollection(SchoolMedia::GALLERY_COLLECTION);

        $content = $this->get('/learn/schools/'.$school->id)->assertOk()->getContent();
        $this->assertStringContainsString('data-school-carousel', $content);
        $this->assertLessThan(strpos($content, 'yard-card'), strpos($content, 'main-card'));
        $this->assertLessThan(strpos($content, 'cabin-card'), strpos($content, 'yard-card'));
        $this->assertSame(3, substr_count($content, 'school-carousel-slide'));
        $this->assertSame(3, substr_count($content, 'data-carousel-dot='));
        $this->assertStringContainsString('data-carousel-prev', $content);
        $this->assertStringContainsString('data-carousel-next', $content);
        $this->assertStringNotContainsString('school-gallery', $content);
        // Versioned URL: unversioned JS was served from the 30-day
        // browser cache after deploys, leaving carousel arrows dead.
        $this->assertMatchesRegularExpression('/js\/school-dialog\.js\?v=\d+/', $content);
        $this->assertStringContainsString('school-detail-section', $content);
        // Instructors/vehicles sit beside the carousel, not below packages.
        $this->assertLessThan(strpos($content, 'Class packages'), strpos($content, 'Available instructors'));
    }

    public function test_unapproved_school_page_is_not_found(): void
    {
        $school = DrivingSchool::create(['name' => 'Pending School', 'status' => 'Pending']);
        $this->makePartner($school);
        $this->get('/learn/schools/'.$school->id)->assertNotFound();
    }

    public function test_schools_popup_links_to_full_details(): void
    {
        $school = DrivingSchool::create(['name' => 'Nepal Driving Center', 'status' => 'Approved']);
        $this->makePartner($school);
        $this->get('/learn/schools')
            ->assertOk()
            ->assertSee('/learn/schools/'.$school->id, false)
            ->assertSee('Full details');
    }
}
