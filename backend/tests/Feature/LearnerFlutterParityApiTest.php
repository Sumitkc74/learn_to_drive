<?php
namespace Tests\Feature;

use App\Models\{DrivingLesson, DrivingSchool, LessonVehicle, Notice, Question, SchoolMembership, TrafficSign, User, VisionTest};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// Flutter parity endpoints: schools filters/compare, grouped library
// search, notice filters, demo-login tokens, offline pack.
class LearnerFlutterParityApiTest extends TestCase
{
    use RefreshDatabase;

    private function school(array $attrs = []): DrivingSchool
    {
        return $this->makePartner(DrivingSchool::create(array_merge([
            'name' => 'Alpha Driving', 'address' => 'Baneshwor, Kathmandu',
            'status' => 'Approved', 'booking_mode' => 'practice',
            'package_14_price_paisa' => 800000, 'package_30_price_paisa' => 1500000,
        ], $attrs)));
    }

    private function vehicleWithCourse(DrivingSchool $school, string $transmission = 'Manual'): LessonVehicle
    {
        $instructor = User::factory()->create(['is_active' => true]);
        SchoolMembership::create(['driving_school_id' => $school->id, 'user_id' => $instructor->id, 'role' => 'Instructor']);
        $vehicle = LessonVehicle::create(['driving_school_id' => $school->id, 'instructor_id' => $instructor->id,
            'name' => 'Car '.$transmission, 'registration' => 'BA'.random_int(1000, 9999), 'transmission' => $transmission]);
        DrivingLesson::create(['lesson_vehicle_id' => $vehicle->id, 'starts_at' => now()->addDays(2),
            'ends_at' => now()->addDays(2)->addHour(), 'price_npr' => 1000, 'meeting_point' => 'School', 'cancelled' => false]);
        return $vehicle;
    }

    public function test_schools_filters_and_payload(): void
    {
        $alpha = $this->school();
        $this->vehicleWithCourse($alpha, 'Manual');
        $beta = $this->school(['name' => 'Beta Driving', 'address' => 'Lakeside, Pokhara',
            'package_14_price_paisa' => 1200000, 'package_30_price_paisa' => null]);
        $this->school(['name' => 'Hidden Driving', 'status' => 'Pending']);

        $this->getJson('/api/learner/schools')->assertOk()
            ->assertJsonCount(2, 'data.schools')
            ->assertJsonPath('data.schools.0.city', 'Kathmandu')
            ->assertJsonPath('data.schools.0.package_14_price_paisa', 800000)
            ->assertJsonPath('data.schools.0.package_30_price_paisa', 1500000)
            ->assertJsonPath('data.schools.0.upcoming_courses_count', 1)
            ->assertJsonPath('data.schools.0.transmissions.0', 'Manual')
            ->assertJsonPath('data.schools.1.upcoming_courses_count', 0);

        $this->getJson('/api/learner/schools?q=beta')->assertOk()->assertJsonCount(1, 'data.schools')
            ->assertJsonPath('data.schools.0.id', $beta->id);
        $this->getJson('/api/learner/schools?city=Pokhara')->assertOk()->assertJsonCount(1, 'data.schools');
        $this->getJson('/api/learner/schools?location=Baneshwor')->assertOk()->assertJsonCount(1, 'data.schools');
        $this->getJson('/api/learner/schools?transmission=manual')->assertOk()->assertJsonCount(1, 'data.schools')
            ->assertJsonPath('data.schools.0.id', $alpha->id);
        $this->getJson('/api/learner/schools?transmission=Automatic')->assertOk()->assertJsonCount(0, 'data.schools');
        // Prices are NPR rupees against the 14-day package, like web.
        $this->getJson('/api/learner/schools?min_price=9000&max_price=13000')->assertOk()
            ->assertJsonCount(1, 'data.schools')->assertJsonPath('data.schools.0.id', $beta->id);
        $this->getJson('/api/learner/schools?courses_available=1')->assertOk()->assertJsonCount(1, 'data.schools')
            ->assertJsonPath('data.schools.0.id', $alpha->id);
        $this->getJson('/api/learner/schools?min_price=13000&max_price=9000')->assertStatus(422);
        $this->getJson('/api/learner/schools?transmission=Electric')->assertStatus(422);
    }

    public function test_schools_compare_max_three_in_requested_order(): void
    {
        $a = $this->school();
        $this->vehicleWithCourse($a, 'Automatic');
        $b = $this->school(['name' => 'Beta Driving', 'address' => 'Lakeside, Pokhara']);
        $pending = $this->school(['name' => 'Pending Driving', 'status' => 'Pending']);

        $this->getJson('/api/learner/schools-compare?ids[]='.$b->id.'&ids[]='.$a->id.'&ids[]='.$pending->id)
            ->assertOk()->assertJsonCount(2, 'data.schools')
            ->assertJsonPath('data.schools.0.id', $b->id)
            ->assertJsonPath('data.schools.1.id', $a->id)
            ->assertJsonPath('data.schools.1.city', 'Kathmandu')
            ->assertJsonPath('data.schools.1.upcoming_courses_count', 1)
            ->assertJsonPath('data.schools.1.transmissions.0', 'Automatic')
            ->assertJsonPath('data.schools.1.instructor_count', 1)
            ->assertJsonPath('data.schools.1.vehicle_count', 1);

        $this->getJson('/api/learner/schools-compare?ids[]=1&ids[]=2&ids[]=3&ids[]=4')->assertStatus(422);
        $this->getJson('/api/learner/schools-compare')->assertOk()->assertJsonCount(0, 'data.schools');
    }

    public function test_library_search_grouped_and_ranked(): void
    {
        TrafficSign::create(['name' => 'Stop', 'nepaliSignName' => 'रोक्नुहोस्', 'description' => 'Stop here.', 'image' => 'demo', 'category' => 'Mandatory']);
        TrafficSign::create(['name' => 'Stop ahead warning', 'nepaliSignName' => 'x', 'description' => 'x', 'image' => 'demo', 'category' => 'Warning']);
        // camelCase title field (testNumber): ranking must quote it so
        // PostgreSQL does not fold it to lowercase and 500.
        VisionTest::create(['testNumber' => 'Stop plate 7', 'image' => 'demo']);
        Notice::create(['title' => 'Stop notice', 'description' => 'Details', 'nepaliTitle' => 't',
            'nepaliDescription' => 'd', 'status' => 'Published', 'category' => 'General']);
        Notice::create(['title' => 'Stop draft', 'description' => 'Details', 'nepaliTitle' => 't',
            'nepaliDescription' => 'd', 'status' => 'Draft', 'category' => 'General']);

        $response = $this->getJson('/api/learner/library-search?q=Stop')->assertOk()
            ->assertJsonPath('data.q', 'Stop')
            ->assertJsonPath('data.groups.traffic-sign.items.0.title', 'Stop')
            ->assertJsonPath('data.groups.vision-test.items.0.title', 'Stop plate 7')
            ->assertJsonCount(1, 'data.groups.notice.items');
        $this->assertArrayHasKey('traffic-sign', $response->json('data.groups'));

        $this->getJson('/api/learner/library-search')->assertOk()
            ->assertJsonPath('data.groups', []);
    }

    public function test_notice_library_category_location_and_publish_at(): void
    {
        $exam = Notice::create(['title' => 'Trial exam in Pokhara', 'description' => 'Bring documents.',
            'nepaliTitle' => 't', 'nepaliDescription' => 'd', 'status' => 'Published',
            'category' => 'Exam', 'publish_at' => now()->subDay()]);
        Notice::create(['title' => 'Licence distribution list', 'description' => 'Kathmandu office.',
            'nepaliTitle' => 't', 'nepaliDescription' => 'd', 'status' => 'Published',
            'category' => 'Licence', 'publish_at' => now()->subDays(2)]);
        Notice::create(['title' => 'Future exam notice', 'description' => 'Later.',
            'nepaliTitle' => 't', 'nepaliDescription' => 'd', 'status' => 'Published',
            'category' => 'Exam', 'publish_at' => now()->addDay()]);

        $this->getJson('/api/learner/library/notice?category=Exam')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $exam->id)
            ->assertJsonPath('data.0.category', 'Exam')
            ->assertJson(fn ($json) => $json->whereType('data.0.publish_at', 'string')->etc());
        $this->getJson('/api/learner/library/notice?category=distribution')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.category', 'Licence');
        $this->getJson('/api/learner/library/notice?location=Pokhara')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $exam->id);
        $this->getJson('/api/learner/library/notice?category=Nope')->assertStatus(422);
    }

    public function test_demo_login_student_and_admin_tokens(): void
    {
        $student = $this->postJson('/api/learner/demo-login/student')->assertOk()
            ->assertJsonPath('data.user.role', 'PremiumUser')
            ->assertJsonPath('data.user.is_demo', true)
            ->assertJsonPath('data.user.premium', true)
            ->assertJsonPath('data.user.read_only', false)
            ->assertJsonPath('data.token.token_type', 'Bearer');
        $token = $student->json('data.token.access_token');
        $this->assertNotEmpty($token);
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/learner/account')->assertOk()
            ->assertJsonPath('data.user.id', $student->json('data.user.id'));

        // No visitor cookie in API tests: every call is a fresh isolated copy (5 role accounts each).
        $again = $this->postJson('/api/learner/demo-login/student')->assertOk();
        $this->assertNotSame($student->json('data.user.id'), $again->json('data.user.id'));
        $this->assertSame(10, User::where('is_demo', true)->count());

        $this->postJson('/api/learner/demo-login/teacher')->assertNotFound();
    }

    public function test_demo_admin_token_is_read_only_on_api_writes(): void
    {
        $admin = $this->postJson('/api/learner/demo-login/admin')->assertOk()
            ->assertJsonPath('data.user.role', 'Admin')
            ->assertJsonPath('data.user.is_demo', true)
            ->assertJsonPath('data.user.read_only', true);
        $adminToken = $admin->json('data.token.access_token');
        $this->assertNotEmpty($adminToken);
        // Demo admin reads work, writes are refused.
        $this->withHeader('Authorization', 'Bearer '.$adminToken)
            ->getJson('/api/learner/account')->assertOk()
            ->assertJsonPath('data.user.id', $admin->json('data.user.id'));
        $this->withHeader('Authorization', 'Bearer '.$adminToken)
            ->postJson('/api/learner/saved/notice/1')->assertForbidden();
        $this->withHeader('Authorization', 'Bearer '.$adminToken)
            ->postJson('/api/support-tickets', ['subject' => 'x', 'message' => 'y'])->assertForbidden();
        // ...but signing out still works.
        $this->withHeader('Authorization', 'Bearer '.$adminToken)
            ->postJson('/api/auth/logout')->assertOk();
    }

    public function test_offline_pack_json_has_version_and_generated_at(): void
    {
        Question::create(['question' => 'What does a red light mean?', 'option1' => 'Stop',
            'option2' => 'Go', 'option3' => 'Speed up', 'option4' => 'Turn', 'correctOption' => 'A',
            'category' => 'Traffic signs', 'status' => 'Published', 'language' => 'en']);
        TrafficSign::create(['name' => 'Stop', 'nepaliSignName' => 'रोक्नुहोस्', 'description' => 'Stop.', 'image' => 'demo', 'category' => 'Mandatory']);
        Notice::create(['title' => 'Pack notice', 'description' => 'Details', 'nepaliTitle' => 't',
            'nepaliDescription' => 'd', 'status' => 'Published', 'category' => 'General']);

        $this->getJson('/api/learner/offline-pack')->assertOk()
            ->assertJsonPath('data.counts.questions', 1)
            ->assertJsonPath('data.counts.signs', 1)
            ->assertJsonPath('data.counts.notices', 1)
            ->assertJsonPath('data.questions.0.correct', 'A')
            ->assertJson(fn ($json) => $json
                ->whereType('data.version', 'string')
                ->whereType('data.generated_at', 'string')
                ->etc());
    }
}
