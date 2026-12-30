<?php

namespace Database\Seeders;

use App\Models\{DrivingLesson, DrivingSchool, LessonBooking, LessonVehicle, PrivateLessonRequest, SchoolMembership, User};
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\{DB, Hash};
use Illuminate\Support\Str;

/**
 * Repeatable booking scenarios for reviewers on a demo deployment:
 * one available course, one full course with a waitlist, and one private
 * session waiting on a proposed price.
 *
 * Opt-in only (DEMO_SCENARIOS_ENABLED). The entrypoint runs this on every
 * boot; when disabled it does nothing. Scenarios sit on a real approved
 * school with plain school, instructor, and vehicle names; the practice
 * notice at confirmation explains that payments are simulated and no
 * real seat is reserved.
 *
 * Re-running restores the three scenarios instead of duplicating them:
 * dates roll forward once they are within 48 hours, the full course is
 * booked with one learner waiting again, and an answered price proposal
 * returns to PriceProposed. The available course is guaranteed bookable:
 * if a reviewer booked it (or it lapsed / was cancelled / its seat is
 * held), the next slot is created instead of cancelling their booking,
 * so a fresh reviewer always finds a practice course they can book.
 * Only rows tied to the scenario_key markers below are reset; the
 * learner-facing meeting point is the plain "Academy reception".
 */
class DemoScenarioSeeder extends Seeder
{
    public const MEETING_POINT = 'Academy reception';
    // Legacy identity: scenario names baked into the meeting point.
    // Matched on the next run and migrated to scenario_key in place.
    private const OLD_MARKERS = [
        'available' => ['Available course — Academy reception', '[DEMO] Available course — Academy reception'],
        'full' => ['Full course — Academy reception', '[DEMO] Full course — Academy reception'],
        'private' => ['Private session — Academy reception', '[DEMO] Private session — Academy reception'],
    ];
    private const OLD_SCHOOL = '[DEMO] Kathmandu Driving Academy';

    // Reviewer reset: always move the scenarios to the fresh
    // predictable dates (+7/+8/+9 days, 09:00 Nepal time) instead of
    // only rolling them forward once they are within 48 hours.
    private bool $forceFreshDates = false;

    public function withForceFreshDates(): static
    {
        $this->forceFreshDates = true;

        return $this;
    }

    public function run(): void
    {
        if (! config('demo.scenarios_enabled')) {
            return;
        }

        DB::transaction(function () {
            $accounts = $this->accounts();

            $school = $this->realSchool();

            foreach ($accounts as $key => $user) {
                SchoolMembership::updateOrCreate(
                    ['driving_school_id' => $school->id, 'user_id' => $user->id],
                    ['role' => $key === 'instructor' ? 'Instructor' : 'Student', 'enrollment_status' => 'Active']
                );
            }

            $vehicle = LessonVehicle::firstOrCreate(
                ['registration' => 'DEMO-SCENARIO-1'],
                [
                    'driving_school_id' => $school->id,
                    'instructor_id' => $accounts['instructor']->id,
                    'name' => 'Training hatchback',
                    'transmission' => 'Manual',
                ]
            );
            if (! $vehicle->wasRecentlyCreated && ! in_array($vehicle->name, ['Training hatchback', '[DEMO] Training hatchback'], true)) {
                throw new \RuntimeException('Demo scenario vehicle registration is already used by a non-demo vehicle.');
            }
            $vehicle->forceFill([
                'driving_school_id' => $school->id,
                'instructor_id' => $accounts['instructor']->id,
                'name' => 'Training hatchback',
                'transmission' => 'Manual',
            ])->save();
            $this->retireOldDemoSchool($school, $accounts);

            $this->ensureAvailableSlot($vehicle);

            $full = $this->lesson($vehicle, 'full', 8);
            $this->resetFull($full, $accounts['booked'], $accounts['waitlist']);

            $this->resetPrivateProposal($school, $vehicle, $accounts['instructor'], $accounts['proposal']);
            $this->ensureRegionalSchools();
            $this->ensureOriginalSchoolSources();
            $this->ensureSchoolStaff();
            $this->ensurePracticeCourses();
            $this->ensureSchoolImages();
            $this->ensureSchoolLocations();
            $this->ensureSchoolGallery();
        });
    }




    /**
     * Real driving schools outside Kathmandu for the demo directory
     * (Sumit, Dec 23 2026: "look for online and add them. its a demo").
     * Names, addresses and phones are publicly listed (school sites /
     * Google Business listings via hamronepal.co guides, checked
     * Dec 23 2026; source per row). On Dec 25 2026 each row's source
     * URL was found by matching the school's name with its listed
     * phone and/or address on a genuine public listing (the school's
     * own site/page where one exists, otherwise the hamronepal.co
     * guide, nearif.com or drivingnepal.com listing that carries
     * those details) — no URL is guessed from a domain. That check
     * is recorded on each school as source_name + source_url +
     * last_verified_at 2026-12-25. An existing row still on the
     * Dec 23 seeded check (no URL, verified on or before Dec 23)
     * is updated as a pair; an admin's own source URL, or a later
     * admin verification date, is never overwritten. Practice bookings stay simulated
     * (booking_mode practice) and no real seat is reserved. Instructor
     * and car are demo staff like the Kathmandu schools. Idempotent by
     * school name; an existing school's own details are never
     * overwritten beyond filling blanks.
     */
    private function ensureRegionalSchools(): void
    {
        // name, address, phone, lat, lng, instructor, email slug, car, registration, transmission, image, source, source_url
        // (source + URL matched Dec 25 2026 as described above; the
        // per-row comment keeps the original Dec 23 provenance note)
        $schools = [
            // Source: public listing, Mahendra Pul Rd, Pokhara.
            ['ABC Driving and Pre-Test Center', 'Mahendra Pul Road, Pokhara', '9846040789', 28.219688, 83.998577, 'Ramesh Gurung', 'abc-pokhara', 'Suzuki Alto', 'GA-1-CHA-5101', 'Manual', 'kantipur.jpg', 'nearif.com listing, Mahendra Pul Rd, Pokhara', 'https://www.nearif.com/business/abc-driving-and-pre-test-center-pvt-ltd'],
            // Source: school Facebook page, Bagar, Pokhara-1.
            ['Dahal Driving School', 'Bhim Kali Patan Marga, Bagar, Pokhara', '9846028442', 28.241106, 83.988904, 'Sita Dahal', 'dahal-pokhara', 'Hyundai i10', 'GA-1-CHA-5102', 'Automatic', 'himalayan.jpg', 'School Facebook page, Bagar, Pokhara-1', 'http://www.facebook.com/dahaldrivingschool'],
            // Source: hamronepal.co Biratnagar guide (Google listing).
            ['Ayush Piyush Motor Driving Centre', 'Munal Path, Biratnagar', '9827388823', 26.4525, 87.2718, 'Bikash Yadav', 'ayush-piyush-biratnagar', 'Maruti Swift', 'KO-1-CHA-5201', 'Manual', 'manandhar.jpg', 'hamronepal.co Biratnagar guide (Google listing)', 'https://hamronepal.co/top-12-best-driving-schools-in-biratnagar'],
            // Source: newchitwandriving.com.np / public listing, Bharatpur Height.
            ['New Chitwan Driving Center', 'Bharatpur Height, Bharatpur, Chitwan', '056-518289', 27.687615, 84.428279, 'Anita Sharma', 'new-chitwan-bharatpur', 'Hyundai Grand i10', 'BA-2-CHA-5301', 'Manual', 'valley-top.jpg', 'School website, Bharatpur Height, Bharatpur', 'https://www.newchitwandriving.com.np/'],
            // Source: school Facebook page, Shankarnagar, Butwal.
            ['Mayalu Driving Training Center', 'Shankarnagar, Butwal', '9857039400', 27.6800, 83.5100, 'Prakash Thapa', 'mayalu-butwal', 'Suzuki Celerio', 'LU-1-CHA-5401', 'Manual', 'budhathoki.jpg', 'drivingnepal.com listing, Butwal', 'https://drivingnepal.com/training-center/135/'],
            // Source: hamronepal.co Dharan guide (Google listing).
            ['Dharan Smart Driving School', 'Chatara Road, Dharan', '9807099696', 26.8120, 87.2830, 'Mina Rai', 'dharan-smart', 'Hyundai Santro', 'KO-2-CHA-5501', 'Automatic', 'kantipur.jpg', 'hamronepal.co Dharan guide (Google listing)', 'https://hamronepal.co/top-5-best-driving-schools-in-dharan'],
            // Source: school Instagram/Facebook, Karkando, Nepalgunj.
            ['MW Driving Institute', 'Karkando, Nepalgunj', '9868085700', 28.0500, 81.6200, 'Suresh Chaudhary', 'mw-nepalgunj', 'Maruti Baleno', 'BHE-1-CHA-5601', 'Manual', 'himalayan.jpg', 'School Facebook page post, Karkando, Nepalgunj', 'https://www.facebook.com/mwdrivinginstitute.taxiservice/posts/pfbid02oxVxDp4eyfDDZozStz6mR7mJYPGi94tRmPHAE25yXkRNjJCE3XEJ2nqe5k8vYYBYl'],
            // Source: school Facebook page, Hetauda-8 Rajpani.
            ['Makawanpur Driving Institute', 'Hetauda-8, Rajpani, Hetauda', '9855077632', 27.4280, 85.0320, 'Kabita Koirala', 'makawanpur-hetauda', 'Kia Picanto', 'BA-3-CHA-5701', 'Automatic', 'manandhar.jpg', 'School Facebook page post, Hetauda-8 Rajpani', 'https://www.facebook.com/permalink.php?story_fbid=pfbid0FtQ85b1MNYumcPV1deDAzpsHsceemTDDB4EU6X9qC6nEPj6FdZc1ca1UwwHZ4c3il&id=61578828983937'],
            // Source: hamronepal.co Janakpur guide + school Facebook (phone), Bhanapura, Janakpur.
            ['Janakpur Driving Center', 'Bhanapura Bus Stop, Ring Road, Janakpur', '9819882880', 26.7280, 85.9260, 'Rajesh Sah', 'janakpur-center', 'Suzuki Alto', 'JA-1-CHA-5801', 'Manual', 'valley-top.jpg', 'hamronepal.co Janakpur guide (Google listing)', 'https://hamronepal.co/top-2-best-driving-schools-in-janakpur'],
            // Source: public listing opposite Narayani Licence Office, Birgunj.
            ['Dahal Driving and Training Center', 'Opposite Narayani Licence Office, Birgunj', '9811889689', 27.028468, 84.893511, 'Sunita Dahal', 'dahal-birgunj', 'Hyundai i10', 'NA-1-CHA-5901', 'Manual', 'budhathoki.jpg', 'drivingnepal.com training-centres list, Birgunj', 'https://drivingnepal.com/training-centers/'],
            // Source: public listing, Utter Behadi-4, Dhangadhi.
            ['Gayashwor Driving Center', 'Utter Behadi-4, Dhangadhi', '9868456525', 28.712365, 80.573706, 'Deepak Chaudhary', 'gayashwor-dhangadhi', 'Maruti Swift', 'SE-1-CHA-6001', 'Manual', 'kantipur.jpg', 'drivingnepal.com listing, Dhangadhi', 'https://drivingnepal.com/training-center/171/'],
            // Source: hamronepal.co Itahari guide (Google listing), Itahari-2 Bargachhi.
            ['Khoku Chhintang Driving School', 'Taal-Talaiya Road, Bargachhi, Itahari', '9810462998', 26.694077, 87.276559, 'Mina Rai', 'khoku-itahari', 'Suzuki Wagon R', 'KO-3-CHA-6101', 'Automatic', 'himalayan.jpg', 'hamronepal.co Itahari guide (Google listing)', 'https://hamronepal.co/top-4-best-driving-schools-in-itahari'],
            // Source: hamronepal.co Damak guide (Google listing), Kanchanjunga Tole, Damak-4.
            ['Falgunanda Driving Training Center', 'Kanchanjunga Tole, Damak-4, Damak', '9817973636', 26.6600, 87.7000, 'Bikash Limbu', 'falgunanda-damak', 'Hyundai Santro', 'ME-1-CHA-6201', 'Manual', 'manandhar.jpg', 'hamronepal.co Damak guide (Google listing)', 'https://hamronepal.co/top-4-best-driving-schools-in-damak'],
            // Source: school Instagram/Facebook, Birendranagar, Surkhet.
            ['Karnali Motor Driving Center', 'Birendranagar, Surkhet', '9767495688', 28.6000, 81.6330, 'Suresh Shahi', 'karnali-surkhet', 'Suzuki Celerio', 'BHE-2-CHA-6301', 'Manual', 'valley-top.jpg', 'School Instagram post, Birendranagar, Surkhet', 'https://www.instagram.com/reel/DcoJObMg8oa/'],
            // Source: school Facebook page, Tulsipur-6 Gaider, Dang.
            ['Buddha Driving Center', 'Tulsipur-6, Gaider, Dang', '9857824473', 28.1300, 82.3000, 'Anita KC', 'buddha-tulsipur', 'Maruti Baleno', 'RA-1-CHA-6401', 'Manual', 'budhathoki.jpg', 'drivingnepal.com listing, Tulsipur, Dang', 'https://drivingnepal.com/training-center/156/'],
            // Source: school Facebook page, Shital Tole Dumergaun, Ghorahi.
            ['Best Driving Center', 'Shital Tole, Dumergaun, Ghorahi, Dang', '9845307141', 28.056146, 82.482720, 'Prakash Oli', 'best-ghorahi', 'Kia Picanto', 'RA-2-CHA-6501', 'Automatic', 'kantipur.jpg', 'drivingnepal.com listing, Ghorahi, Dang', 'https://drivingnepal.com/training-center/155/'],
            // Source: hamronepal.co Banepa guide (Google listing), Banepa.
            ['Buda Mahakal Driving School', 'Banepa, Kavrepalanchok', '9851208059', 27.6300, 85.5200, 'Kabita Shrestha', 'buda-mahakal-banepa', 'Suzuki Alto', 'BA-4-CHA-6601', 'Manual', 'himalayan.jpg', 'hamronepal.co Banepa guide (Google listing)', 'https://hamronepal.co/top-5-best-driving-schools-in-banepa'],
            // Source: school Facebook page, Ekantakuna, Lalitpur.
            ['Suzuki Driving School', 'Ekantakuna, Lalitpur', '9801130375', 27.6660, 85.3100, 'Ramesh Maharjan', 'suzuki-lalitpur', 'Suzuki Alto', 'BA-5-CHA-6701', 'Manual', 'manandhar.jpg', 'School website contact page, Ekantakuna, Lalitpur', 'https://sds.org.np/page/contact-us'],
            // Source: public listing, Nala Road, Bhaktapur-9.
            ['Khwopa Motor Driving Training Center', 'Nala Road, Bhaktapur', '9851044049', 27.673608, 85.440941, 'Sita Shrestha', 'khwopa-bhaktapur', 'Hyundai i10', 'BA-6-CHA-6801', 'Automatic', 'valley-top.jpg', 'nearif.com listing, Nala Road, Bhaktapur-9', 'https://www.nearif.com/business/khwopa-moter-driving-training-center'],
            // Source: nearif.com public listing, Tansen, Palpa.
            ['Shree Kanyadevi Driving Trail Centre', 'Tansen, Palpa', '9860083993', 27.8670, 83.5500, 'Mina Thapa', 'kanyadevi-tansen', 'Maruti Swift', 'LU-2-CHA-6901', 'Manual', 'budhathoki.jpg', 'nearif.com listing, Tansen, Palpa', 'https://www.nearif.com/business/shree-kanyadevi-driving-trail-centre'],
            // Source: school Facebook page, Galkot, Baglung.
            ['Galkot Driving School', 'Galkot, Baglung', '9840149137', 28.220031, 83.420645, 'Deepak KC', 'galkot-baglung', 'Suzuki Wagon R', 'GA-2-CHA-7001', 'Manual', 'kantipur.jpg', 'drivingnepal.com listing, Galkot, Baglung', 'https://drivingnepal.com/training-center/265/'],
            // Source: public listing, Birtamod, Jhapa.
            ['Gadtoula Motor Driving School', 'Birtamod, Jhapa', '9852672830', 26.642661, 87.986600, 'Bikash Rai', 'gadtoula-birtamod', 'Hyundai Grand i10', 'ME-2-CHA-7101', 'Manual', 'himalayan.jpg', 'School Facebook page, Birtamod, Jhapa', 'https://www.facebook.com/profile.php?id=100085631420198'],
        ];
        $configuredPassword = config('demo.scenarios_password');
        foreach ($schools as [$name, $address, $phone, $lat, $lng, $instructorName, $slug, $car, $registration, $transmission, $image, $source, $sourceUrl]) {
            $school = DrivingSchool::firstOrCreate(['name' => $name], [
                'address' => $address, 'phone' => $phone, 'status' => 'Approved',
                'latitude' => $lat, 'longitude' => $lng, 'booking_mode' => 'practice',
                'package_14_price_paisa' => 800000, 'package_30_price_paisa' => 1500000,
                'source_name' => $source, 'source_url' => $sourceUrl, 'last_verified_at' => '2026-12-25',
            ]);
            $fill = [];
            foreach (['address' => $address, 'phone' => $phone, 'latitude' => $lat, 'longitude' => $lng] as $field => $value) {
                if (empty($school->{$field})) $fill[$field] = $value;
            }
            if (empty($school->source_url)) {
                $fill['source_url'] = $sourceUrl;
                // Pair the URL with its listing name and the Dec 25
                // check date only while the row is still on the old
                // seeded check; a later admin verification (or an
                // admin source name with no date) is left alone.
                if (empty($school->source_name)
                    || ($school->last_verified_at && $school->last_verified_at->toDateString() <= '2026-12-23')) {
                    $fill['source_name'] = $source;
                    $fill['last_verified_at'] = '2026-12-25';
                }
            }
            if ($fill) $school->forceFill($fill)->save();
            if ($school->status !== 'Approved') continue;
            $email = 'instructor@'.$slug.'.example.test';
            $instructor = User::firstOrCreate(['email' => $email], [
                'name' => $instructorName, 'phoneNumber' => '9800000300',
                'password' => Hash::make($configuredPassword ?: Str::random(32)),
                'role' => 'User', 'is_active' => true, 'profileImage' => '',
            ]);
            $instructor->forceFill(['is_active' => true, 'profileImage' => $instructor->profileImage ?: '',
                'email_verified_at' => $instructor->email_verified_at ?: now()])->save();
            SchoolMembership::updateOrCreate(
                ['driving_school_id' => $school->id, 'user_id' => $instructor->id],
                ['role' => 'Instructor', 'enrollment_status' => 'Active']);
            LessonVehicle::updateOrCreate(['registration' => $registration], [
                'driving_school_id' => $school->id, 'instructor_id' => $instructor->id,
                'name' => $car, 'transmission' => $transmission]);
            $path = __DIR__.'/data/school-images/'.$image;
            if (! $school->logoUrl() && is_file($path)) {
                $school->addMedia($path)->preservingOriginal()
                    ->withCustomProperties(['source' => 'ai-generated', 'illustrative' => true])
                    ->toMediaCollection(\App\Support\SchoolMedia::LOGO_COLLECTION);
                $school->unsetRelation('media');
            }
        }
    }

    /**
     * Source provenance for the seven original Kathmandu schools,
     * verified Dec 25 2026 against public listings (name + area +
     * phone matched): AutomobileHive's Kathmandu driving-training
     * list for six, Babal.Review for Nepal Driving Center. All
     * seven were found, so none is replaced. Fills blanks only —
     * an admin's own source/date/address/phone is never
     * overwritten, and schools that do not exist are not created.
     */
    private function ensureOriginalSchoolSources(): void
    {
        $automobileHive = 'https://automobilehive.com/cars/driving-training-centre-in-kathmandu/';
        // name => [address, phone, source_name, source_url]
        $schools = [
            'Bagmati Driving Center' => ['Dyabu Marg, Galkopakha, Thamel, Kathmandu', '01-4022567', 'AutomobileHive Kathmandu driving training list', $automobileHive],
            'Nepal Driving Center' => ['Chabahil, Kathmandu', '01-4586995', 'Babal.Review listing', 'https://babal.review/entity/nepal-driving-center'],
            'Budhathoki Driving School' => ['Miteri Marg, Mid-Baneshwor, Kathmandu', '9841234552', 'AutomobileHive Kathmandu driving training list', $automobileHive],
            'Himalayan Motor Driving School' => ['Koteshwor, Kathmandu', '01-4476897', 'AutomobileHive Kathmandu driving training list', $automobileHive],
            'Kantipur Driving Centre' => ['Putalisadak, Kathmandu', '01-4245716', 'AutomobileHive Kathmandu driving training list', $automobileHive],
            'Manandhar Driving Center' => ['Kalimati, Kathmandu', '01-4277416', 'AutomobileHive Kathmandu driving training list', $automobileHive],
            'Valley Top Motor Driving Centre' => ['Chuchepati, Kathmandu', '01-4484334', 'AutomobileHive Kathmandu driving training list', $automobileHive],
        ];
        foreach ($schools as $name => [$address, $phone, $source, $url]) {
            $school = DrivingSchool::where('name', $name)->first();
            if (! $school) continue;
            $fill = [];
            foreach (['address' => $address, 'phone' => $phone, 'source_name' => $source,
                'source_url' => $url, 'last_verified_at' => '2026-12-25'] as $field => $value) {
                if (empty($school->{$field})) $fill[$field] = $value;
            }
            if ($fill) $school->forceFill($fill)->save();
        }
    }

    /**
     * Instructors and cars for approved schools that have none, so the
     * request-session picker and school pages are not empty in practice
     * mode. Only the named schools are touched, and a school that
     * already has instructors of its own is left alone. Idempotent:
     * accounts are matched by email, cars by registration.
     */
    private function ensureSchoolStaff(): void
    {
        // school name => [instructor name, email slug, phone, car, registration, transmission]
        $staff = [
            'Kantipur Driving Centre' => [
                ['Prakash Adhikari', 'prakash.adhikari@kantipur-driving.example.test', '9800000201', 'Suzuki Alto', 'BA-12-CHA-4101', 'Manual'],
                ['Sunita Karki', 'sunita.karki@kantipur-driving.example.test', '9800000202', 'Hyundai i10', 'BA-12-CHA-4102', 'Automatic'],
            ],
            'Himalayan Motor Driving School' => [
                ['Deepak Tamang', 'deepak.tamang@himalayan-driving.example.test', '9800000203', 'Maruti Swift', 'BA-13-CHA-4201', 'Manual'],
                ['Mina Shrestha', 'mina.shrestha@himalayan-driving.example.test', '9800000204', 'Suzuki Wagon R', 'BA-13-CHA-4202', 'Automatic'],
            ],
            'Manandhar Driving Center' => [
                ['Bikash Shrestha', 'bikash.shrestha@manandhar-driving.example.test', '9800000205', 'Hyundai Grand i10', 'BA-14-CHA-4301', 'Manual'],
                ['Anjana Poudel', 'anjana.poudel@manandhar-driving.example.test', '9800000206', 'Tata Tiago', 'BA-14-CHA-4302', 'Automatic'],
            ],
            'Valley Top Motor Driving Centre' => [
                ['Suresh Gurung', 'suresh.gurung@valley-top-driving.example.test', '9800000207', 'Suzuki Celerio', 'BA-15-CHA-4401', 'Manual'],
                ['Kabita Rai', 'kabita.rai@valley-top-driving.example.test', '9800000208', 'Hyundai Santro', 'BA-15-CHA-4402', 'Automatic'],
            ],
            'Budhathoki Driving School' => [
                ['Hemanta Karki', 'hemanta.karki@budhathoki-driving.example.test', '9800000209', 'Maruti Baleno', 'BA-16-CHA-4501', 'Manual'],
                ['Sarita Thapa', 'sarita.thapa@budhathoki-driving.example.test', '9800000210', 'Kia Picanto', 'BA-16-CHA-4502', 'Automatic'],
            ],
        ];
        $configuredPassword = config('demo.scenarios_password');

        foreach ($staff as $schoolName => $people) {
            $school = DrivingSchool::where('status', 'Approved')->where('name', $schoolName)->first();
            if (! $school) {
                continue;
            }
            $emails = array_column($people, 1);
            $hasOwnInstructors = SchoolMembership::where('driving_school_id', $school->id)
                ->where('role', 'Instructor')
                ->whereHas('user', fn ($u) => $u->whereNotIn('email', [...$emails, 'demo.scenario.instructor@example.test']))
                ->exists();
            if ($hasOwnInstructors) {
                continue;
            }
            foreach ($people as [$name, $email, $phone, $car, $registration, $transmission]) {
                $instructor = User::firstOrCreate(['email' => $email], [
                    'name' => $name,
                    'phoneNumber' => $phone,
                    'password' => Hash::make($configuredPassword ?: Str::random(32)),
                    'role' => 'User',
                    'is_active' => true,
                    'profileImage' => '',
                ]);
                if ($instructor->name !== $name) {
                    throw new \RuntimeException('School staff email is already used by another account.');
                }
                $instructor->forceFill([
                    'phoneNumber' => $phone,
                    'role' => 'User',
                    'is_active' => true,
                    'profileImage' => $instructor->profileImage ?: '',
                    'email_verified_at' => $instructor->email_verified_at ?: now(),
                ]);
                if ($configuredPassword) {
                    $instructor->password = Hash::make($configuredPassword);
                }
                $instructor->save();

                SchoolMembership::updateOrCreate(
                    ['driving_school_id' => $school->id, 'user_id' => $instructor->id],
                    ['role' => 'Instructor', 'enrollment_status' => 'Active']
                );
                LessonVehicle::updateOrCreate(
                    ['registration' => $registration],
                    [
                        'driving_school_id' => $school->id,
                        'instructor_id' => $instructor->id,
                        'name' => $car,
                        'transmission' => $transmission,
                    ]
                );
            }
        }
    }

    /**
     * A photo for each named school that has no logo yet, so cards,
     * the school dialog, and the detail page show a real image instead
     * of the fallback car icon. AI-generated practice-yard scenes
     * (data/school-images, see its README); they are illustrative, not
     * photos of the schools. A school with any logo of its own is left
     * alone, so re-running never replaces a real upload. The file is
     * copied to the media disk (R2 in production) on first run.
     */
    private function ensureSchoolImages(): void
    {
        $images = [
            'Kantipur Driving Centre' => 'kantipur.jpg',
            'Himalayan Motor Driving School' => 'himalayan.jpg',
            'Manandhar Driving Center' => 'manandhar.jpg',
            'Valley Top Motor Driving Centre' => 'valley-top.jpg',
            'Budhathoki Driving School' => 'budhathoki.jpg',
        ];

        foreach ($images as $schoolName => $file) {
            $school = DrivingSchool::where('status', 'Approved')->where('name', $schoolName)->first();
            $path = __DIR__.'/data/school-images/'.$file;
            if (! $school || $school->logoUrl() || ! is_file($path)) {
                continue;
            }
            $school->addMedia($path)
                ->preservingOriginal()
                ->withCustomProperties(['source' => 'ai-generated', 'illustrative' => true])
                ->toMediaCollection(\App\Support\SchoolMedia::LOGO_COLLECTION);
            $school->unsetRelation('media');
        }
    }


    /**
     * Map coordinates for approved schools that have none, from the
     * area in their address (area centre, illustrative in practice
     * mode), so every school shows on the map and offers directions
     * instead of "Location not added yet". A school's own coordinates
     * are never overwritten.
     */
    private function ensureSchoolLocations(): void
    {
        $byName = [
            'Bagmati Driving Center' => [27.7215, 85.3126],       // Dyabu Marg
            'Nepal Driving Center' => [27.7211, 85.3421],         // Chabahil
            'Budhathoki Driving School' => [27.6936, 85.3426],    // Mid-Baneshwor
            'Himalayan Motor Driving School' => [27.6779, 85.3496], // Koteshwor
            'Kantipur Driving Centre' => [27.7053, 85.3222],      // Putalisadak
            'Manandhar Driving Center' => [27.6989, 85.2989],     // Kalimati
            'Valley Top Motor Driving Centre' => [27.7233, 85.3576], // Chuchepati
        ];
        $byArea = [
            'koteshwor' => [27.6779, 85.3496], 'putalisadak' => [27.7053, 85.3222],
            'kalimati' => [27.6989, 85.2989], 'baneshwor' => [27.6936, 85.3426],
            'chabahil' => [27.7211, 85.3421], 'chuchepati' => [27.7233, 85.3576],
            'kathmandu' => [27.7172, 85.3240],
        ];
        foreach (DrivingSchool::where('status', 'Approved')->where(fn ($q) => $q->whereNull('latitude')->orWhereNull('longitude'))->get() as $school) {
            $coords = $byName[$school->name] ?? null;
            if (! $coords && $school->address) {
                foreach ($byArea as $area => $areaCoords) {
                    if (str_contains(strtolower($school->address), $area)) { $coords = $areaCoords; break; }
                }
            }
            if ($coords) {
                $school->forceFill(['latitude' => $coords[0], 'longitude' => $coords[1]])->save();
            }
        }
    }

    /**
     * Three gallery photos per named school (AI-generated scenes in
     * data/school-images, rotated so each school's set differs), so
     * the sideways-scrolling gallery can be seen and tested. Only
     * fills an empty gallery; a school's own uploads always win and
     * re-running never stacks copies. Copied to R2 on first run.
     */
    private function ensureSchoolGallery(): void
    {
        $gallery = [
            'Kantipur Driving Centre' => ['gallery-yard.jpg', 'gallery-cabin.jpg', 'gallery-row.jpg'],
            'Himalayan Motor Driving School' => ['gallery-cabin.jpg', 'gallery-row.jpg', 'gallery-parking.jpg'],
            'Manandhar Driving Center' => ['gallery-row.jpg', 'gallery-parking.jpg', 'gallery-yard.jpg'],
            'Valley Top Motor Driving Centre' => ['gallery-parking.jpg', 'gallery-yard.jpg', 'gallery-cabin.jpg'],
            'Budhathoki Driving School' => ['gallery-yard.jpg', 'gallery-row.jpg', 'gallery-parking.jpg'],
            'Bagmati Driving Center' => ['gallery-cabin.jpg', 'gallery-yard.jpg', 'gallery-row.jpg'],
            'Nepal Driving Center' => ['gallery-row.jpg', 'gallery-cabin.jpg', 'gallery-parking.jpg'],
        ];
        foreach ($gallery as $schoolName => $files) {
            $school = DrivingSchool::where('status', 'Approved')->where('name', $schoolName)->first();
            if (! $school || $school->getMedia(\App\Support\SchoolMedia::GALLERY_COLLECTION)->isNotEmpty()) {
                continue;
            }
            foreach ($files as $file) {
                $path = __DIR__.'/data/school-images/'.$file;
                if (! is_file($path)) {
                    continue;
                }
                $school->addMedia($path)
                    ->preservingOriginal()
                    ->withCustomProperties(['source' => 'ai-generated', 'illustrative' => true])
                    ->toMediaCollection(\App\Support\SchoolMedia::GALLERY_COLLECTION);
            }
            $school->unsetRelation('media');
        }
    }

    // Scenarios use real school information: the first approved school
    // (Nepal Driving Center when present). Only a deployment with no
    // approved school at all gets a plainly named academy created.
    private function realSchool(): DrivingSchool
    {
        $school = DrivingSchool::where('status', 'Approved')->where('name', 'Nepal Driving Center')->first()
            ?? DrivingSchool::where('status', 'Approved')->where('name', '!=', self::OLD_SCHOOL)->orderBy('id')->first();
        if ($school) return $school;
        return DrivingSchool::firstOrCreate(
            ['name' => 'Kathmandu Driving Academy'],
            ['address' => 'Kathmandu', 'status' => 'Approved', 'latitude' => 27.7172, 'longitude' => 85.3240]
        );
    }

    // Move scenario rows off the old fictional school and remove it once
    // nothing scenario-owned remains there.
    private function retireOldDemoSchool(DrivingSchool $school, array $accounts): void
    {
        $old = DrivingSchool::where('name', self::OLD_SCHOOL)->first();
        if (! $old || $old->id === $school->id) return;
        SchoolMembership::where('driving_school_id', $old->id)
            ->whereIn('user_id', collect($accounts)->pluck('id'))->delete();
        PrivateLessonRequest::where('driving_school_id', $old->id)
            ->where(fn ($q) => $q->where('scenario_key', 'private')
                ->orWhereIn('meeting_point', self::OLD_MARKERS['private']))
            ->update(['driving_school_id' => $school->id]);
        if (! SchoolMembership::where('driving_school_id', $old->id)->exists()
            && ! LessonVehicle::where('driving_school_id', $old->id)->exists()) {
            $old->delete();
        }
    }

    /** @return array<string, User> */
    private function accounts(): array
    {
        $definitions = [
            'instructor' => ['demo.scenario.instructor@example.test', 'Anisha Sharma', '9800000101'],
            'booked' => ['demo.scenario.booked@example.test', 'Rohan Shrestha', '9800000102'],
            'waitlist' => ['demo.scenario.waitlist@example.test', 'Priya Gurung', '9800000103'],
            'proposal' => ['demo.scenario.proposal@example.test', 'Bibek Thapa', '9800000104'],
        ];
        $configuredPassword = config('demo.scenarios_password');
        $accounts = [];

        foreach ($definitions as $key => [$email, $name, $phone]) {
            $user = User::firstOrCreate(['email' => $email], [
                'name' => $name,
                'phoneNumber' => $phone,
                'password' => Hash::make($configuredPassword ?: Str::random(32)),
                'role' => 'User',
                'is_active' => true,
                'profileImage' => '',
            ]);
            if (! in_array($user->name, [$name, '[DEMO] '.$name], true)) {
                throw new \RuntimeException('Scenario email is already used by another account.');
            }
            $user->forceFill([
                'name' => $name,
                'phoneNumber' => $phone,
                'role' => 'User',
                'is_active' => true,
                'profileImage' => $user->profileImage ?: '',
                'email_verified_at' => $user->email_verified_at ?: now(),
            ]);
            // A configured password is the owner's way to give reviewers a
            // known login; applying it on every run also repairs a changed
            // demo password. Without one, existing passwords are untouched.
            if ($configuredPassword) {
                $user->password = Hash::make($configuredPassword);
            }
            $user->save();
            $accounts[$key] = $user;
        }

        return $accounts;
    }

    private function scenarioLessons(LessonVehicle $vehicle, string $key)
    {
        return DrivingLesson::where('lesson_vehicle_id', $vehicle->id)
            ->where(fn ($q) => $q->where('scenario_key', $key)
                ->orWhereIn('meeting_point', self::OLD_MARKERS[$key]))
            ->orderBy('id')->get();
    }

    /**
     * One upcoming practice course per approved school that has a car,
     * so comparison/filter/booking demos are not empty. Practice mode
     * only: bookings are simulated and reserve no real seat. Idempotent
     * by scenario_key; a booked/past slot rolls to a fresh date.
     */
    /**
     * Seeded courses obey the same instructor/vehicle conflict rule as
     * course creation: if the candidate hour clashes with another
     * lesson, class session, private request or package, move it a
     * day at a time (same clock time) until it is free. This also
     * repairs already-seeded overlaps (e.g. practice-course 11:00 and
     * practice-course-2 10:30 on the same day) on the next boot.
     */
    private function freeStart(LessonVehicle $vehicle, Carbon $candidate, ?int $excludeLessonId = null, ?int $excludePrivateRequestId = null): Carbon
    {
        $opts = array_filter(['excludeLessonId' => $excludeLessonId, 'excludePrivateRequestId' => $excludePrivateRequestId]);
        for ($shift = 0; $shift <= 60; $shift++) {
            $start = $candidate->copy()->addDays($shift);
            $end = $start->copy()->addHour();
            if (! \App\Services\Availability::vehicleBusy($vehicle->id, $start, $end, $opts)
                && ! ($vehicle->instructor_id && \App\Services\Availability::instructorBusy((int) $vehicle->instructor_id, $start, $end, $opts))) {
                return $start;
            }
        }
        throw new \RuntimeException('No free demo course slot in the next 60 days.');
    }

    private function ensurePracticeCourses(): void
    {
        foreach (DrivingSchool::where('status', 'Approved')->get() as $school) {
            $vehicle = LessonVehicle::where('driving_school_id', $school->id)
                ->whereNotNull('instructor_id')->where('registration', '!=', 'DEMO-SCENARIO-1')->orderBy('id')->first();
            if (!$vehicle) continue;
            $lesson = DrivingLesson::where('lesson_vehicle_id', $vehicle->id)
                ->where('scenario_key', 'practice-course')->first()
                ?? new DrivingLesson(['lesson_vehicle_id' => $vehicle->id]);
            if (!$lesson->exists || $lesson->starts_at->lte(now()->addHours(48))
                || $lesson->bookings()->where('status', 'Booked')->exists()) {
                $start = now('Asia/Kathmandu')->addDays(5 + ($school->id % 7))->setTime(11, 0)->second(0)->utc();
                $lesson->starts_at = $start;
                $lesson->ends_at = $start->copy()->addHour();
            }
            if (! $lesson->bookings()->where('status', 'Booked')->exists()) {
                $lesson->starts_at = $this->freeStart($vehicle, $lesson->starts_at->copy(), $lesson->exists ? $lesson->id : null);
            }
            $lesson->forceFill([
                'ends_at' => $lesson->starts_at->copy()->addHour(),
                'price_npr' => 1000,
                'meeting_point' => $school->address ?: self::MEETING_POINT,
                'cancelled' => false,
                'scenario_key' => 'practice-course',
            ])->save();
            // A second, varied slot (different day/time/price) so the
            // agenda and filters show real variety, not one pattern.
            $second = DrivingLesson::where('lesson_vehicle_id', $vehicle->id)
                ->where('scenario_key', 'practice-course-2')->first()
                ?? new DrivingLesson(['lesson_vehicle_id' => $vehicle->id]);
            if (!$second->exists || $second->starts_at->lte(now()->addHours(48))
                || $second->bookings()->where('status', 'Booked')->exists()) {
                $start = now('Asia/Kathmandu')->addDays(3 + ($school->id % 5))
                    ->setTime(7 + ($school->id % 4) * 3, 30)->second(0)->utc();
                $second->starts_at = $start;
                $second->ends_at = $start->copy()->addHour();
            }
            if (! $second->bookings()->where('status', 'Booked')->exists()) {
                $second->starts_at = $this->freeStart($vehicle, $second->starts_at->copy(), $second->exists ? $second->id : null);
            }
            $second->forceFill([
                'ends_at' => $second->starts_at->copy()->addHour(),
                'price_npr' => 1200,
                'meeting_point' => $school->address ?: self::MEETING_POINT,
                'cancelled' => false,
                'scenario_key' => 'practice-course-2',
            ])->save();
        }
    }

    private function lesson(LessonVehicle $vehicle, string $key, int $daysAhead): DrivingLesson
    {
        $lesson = $this->scenarioLessons($vehicle, $key)->first()
            ?? new DrivingLesson(['lesson_vehicle_id' => $vehicle->id]);
        if ($this->forceFreshDates || ! $lesson->exists || $lesson->starts_at->lte(now()->addHours(48))) {
            $start = now('Asia/Kathmandu')->addDays($daysAhead)->setTime(9, 0)->second(0)->utc();
            $lesson->starts_at = $start;
            $lesson->ends_at = $start->copy()->addHour();
        }
        // The full course is booked by design, so it may move only
        // before resetFull() re-books it; shifting a day keeps the
        // instructor/vehicle conflict rule the demo page promises.
        $lesson->starts_at = $this->freeStart($vehicle, $lesson->starts_at->copy(), $lesson->exists ? $lesson->id : null);
        $lesson->forceFill([
            'ends_at' => $lesson->starts_at->copy()->addHour(),
            'price_npr' => 1000,
            'meeting_point' => self::MEETING_POINT,
            'cancelled' => false,
            'scenario_key' => $key,
        ])->save();

        return $lesson;
    }

    /**
     * Guarantee one available practice course a fresh reviewer can book
     * immediately. A consumed slot is never freed by cancelling the
     * reviewer's booking outside an explicit admin reset; instead the
     * next slot is restored/created at the next free 09:00 Nepal-time
     * day from +7 days. Public so course-list maintenance can call it
     * without resetting the full-course/private scenarios.
     */
    public function ensureAvailableSlot(LessonVehicle $vehicle): DrivingLesson
    {
        $slots = $this->scenarioLessons($vehicle, 'available');
        foreach ($slots as $slot) {
            if ($slot->scenario_key !== 'available' || $slot->meeting_point !== self::MEETING_POINT) {
                $slot->forceFill(['scenario_key' => 'available', 'meeting_point' => self::MEETING_POINT])->save();
            }
        }

        if ($this->forceFreshDates) {
            // Explicit admin reset: predictable single slot again.
            $primary = $slots->first() ?? new DrivingLesson(['lesson_vehicle_id' => $vehicle->id]);
            foreach ($slots as $slot) {
                DB::table('lesson_waitlist')->where('driving_lesson_id', $slot->id)->delete();
                LessonBooking::where('driving_lesson_id', $slot->id)
                    ->update(['status' => 'Cancelled', 'active_lesson_id' => null]);
                if ($slot->id !== $primary->id && ! $slot->cancelled) {
                    $slot->forceFill(['cancelled' => true])->save();
                }
            }
            $start = $this->freeStart($vehicle, now('Asia/Kathmandu')->addDays(7)->setTime(9, 0)->second(0)->utc(), $primary->exists ? $primary->id : null);
            $primary->forceFill([
                'starts_at' => $start, 'ends_at' => $start->copy()->addHour(),
                'price_npr' => 1000, 'meeting_point' => self::MEETING_POINT,
                'cancelled' => false, 'scenario_key' => 'available',
            ])->save();

            return $primary;
        }

        $bookable = $slots->filter(fn (DrivingLesson $slot) => $this->isBookable($slot));
        $comfortable = $bookable->first(fn (DrivingLesson $slot) => $slot->starts_at->gt(now()->addHours(48)));
        if ($comfortable) {
            return $comfortable;
        }
        // Bookable but lapsing within 48 hours: roll that unbooked slot
        // forward. Otherwise reuse a lapsed/cancelled unbooked slot, or
        // create the next one; booked slots stay as the reviewer's.
        $slot = $bookable->first()
            ?? $slots->first(fn (DrivingLesson $s) => ! $s->bookings()->where('status', 'Booked')->exists())
            ?? new DrivingLesson(['lesson_vehicle_id' => $vehicle->id]);
        if ($slot->exists) {
            DB::table('lesson_waitlist')->where('driving_lesson_id', $slot->id)
                ->where('status', 'Offered')->delete();
        }
        $start = $this->nextFreeStart($vehicle, $slot->exists ? $slot->id : null);
        $slot->forceFill([
            'starts_at' => $start, 'ends_at' => $start->copy()->addHour(),
            'price_npr' => 1000, 'meeting_point' => self::MEETING_POINT,
            'cancelled' => false, 'scenario_key' => 'available',
        ])->save();

        return $slot;
    }

    private function isBookable(DrivingLesson $slot): bool
    {
        return ! $slot->cancelled
            && $slot->starts_at->isFuture()
            && ! $slot->bookings()->where('status', 'Booked')->exists()
            && ! DB::table('lesson_waitlist')->where('driving_lesson_id', $slot->id)
                ->where('status', 'Offered')->where('held_until', '>', now())->exists();
    }

    /** First 09:00 Nepal-time start from +7 days clashing with nothing. */
    private function nextFreeStart(LessonVehicle $vehicle, ?int $excludeLessonId): Carbon
    {
        for ($days = 7; $days <= 67; $days++) {
            $start = now('Asia/Kathmandu')->addDays($days)->setTime(9, 0)->second(0)->utc();
            $end = $start->copy()->addHour();
            $opts = $excludeLessonId ? ['excludeLessonId' => $excludeLessonId] : [];
            if (! \App\Services\Availability::vehicleBusy($vehicle->id, $start, $end, $opts)
                && ! \App\Services\Availability::instructorBusy($vehicle->instructor_id, $start, $end, $opts)) {
                return $start;
            }
        }
        throw new \RuntimeException('No free demo course slot in the next 60 days.');
    }

    private function resetFull(DrivingLesson $lesson, User $booked, User $waitlist): void
    {
        // Free the unique active claim before restoring the demo booking.
        LessonBooking::where('driving_lesson_id', $lesson->id)
            ->where('learner_id', '!=', $booked->id)
            ->update(['status' => 'Cancelled', 'active_lesson_id' => null]);
        LessonBooking::updateOrCreate(
            ['driving_lesson_id' => $lesson->id, 'learner_id' => $booked->id],
            ['status' => 'Booked', 'active_lesson_id' => $lesson->id, 'booking_mode' => 'practice']
        );

        DB::table('lesson_waitlist')->where('driving_lesson_id', $lesson->id)->delete();
        DB::table('lesson_waitlist')->insert([
            'driving_lesson_id' => $lesson->id,
            'user_id' => $waitlist->id,
            'status' => 'Waiting',
            'held_until' => null,
            'queued_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function resetPrivateProposal(DrivingSchool $school, LessonVehicle $vehicle, User $instructor, User $learner): void
    {
        $request = PrivateLessonRequest::where('learner_id', $learner->id)
            ->where(fn ($q) => $q->where('scenario_key', 'private')
                ->orWhereIn('meeting_point', self::OLD_MARKERS['private']))->first()
            ?? new PrivateLessonRequest(['learner_id' => $learner->id]);
        $request->meeting_point = self::MEETING_POINT;
        $request->scenario_key = 'private';

        // If a reviewer accepted the proposal, retire the lesson it created
        // before returning the request to the price-decision state.
        if ($request->driving_lesson_id) {
            LessonBooking::where('driving_lesson_id', $request->driving_lesson_id)
                ->update(['status' => 'Cancelled', 'active_lesson_id' => null]);
            DrivingLesson::whereKey($request->driving_lesson_id)->update(['cancelled' => true]);
        }

        $startsAt = $request->starts_at;
        if ($this->forceFreshDates || ! $request->exists || ! $startsAt || Carbon::parse($startsAt)->lte(now()->addHours(48))) {
            $startsAt = now('Asia/Kathmandu')->addDays(9)->setTime(9, 0)->second(0)->utc();
        }

        $startsAt = $this->freeStart($vehicle, Carbon::parse($startsAt)->utc(), null, $request->exists ? $request->id : null);
        $request->forceFill([
            'driving_school_id' => $school->id,
            'instructor_id' => $instructor->id,
            'lesson_vehicle_id' => $vehicle->id,
            'driving_lesson_id' => null,
            'starts_at' => $startsAt,
            'duration_minutes' => 60,
            'note' => 'Price proposal scenario for review.',
            'status' => 'PriceProposed',
            'proposed_price_npr' => 1500,
            'decline_reason' => null,
            'booking_mode' => 'practice',
        ])->save();
    }
}
