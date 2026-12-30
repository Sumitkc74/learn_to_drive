<?php

namespace Tests\Feature;

use App\Models\{DrivingLesson, DrivingSchool, LessonVehicle, SchoolMembership, User};
use App\Support\SchoolMedia;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class SchoolMapTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_map_only_lists_approved_schools_and_public_details(): void
    {
        $mapped = DrivingSchool::create(['name' => 'Mapped Academy', 'status' => 'Approved', 'address' => 'Kathmandu', 'phone' => '9800000002', 'latitude' => 27.7, 'longitude' => 85.3, 'email' => 'private@example.com']);
        DrivingSchool::create(['name' => 'Unmapped Academy', 'status' => 'Approved']);
        DrivingSchool::create(['name' => 'Pending Academy', 'status' => 'Pending', 'latitude' => 27, 'longitude' => 85]);
        DrivingSchool::create(['name' => 'Suspended Academy', 'status' => 'Suspended']);
        $content = $this->get(route('learn.schools'))->assertOk()->getContent();
        // Everything before the first <dialog> is the row-card list.
        [$list, $dialogs] = array_pad(explode('<dialog', $content, 2), 2, '');
        $this->assertStringContainsString('Mapped Academy', $list);
        $this->assertStringContainsString('Unmapped Academy', $list);
        $this->assertStringContainsString('data-lat="27.7"', $content);
        // Row cards show the name, area and phone — email stays dialog-only.
        $this->assertStringContainsString('Kathmandu', $list);
        $this->assertStringContainsString('9800000002', $list);
        $this->assertStringNotContainsString('private@example.com', $list);
        $this->assertStringNotContainsString('Location not added yet', $list);
        $this->assertStringNotContainsString('Pending Academy', $content);
        $this->assertStringNotContainsString('Suspended Academy', $content);
        // Each card links to its dialog; with no upcoming courses it
        // says so and offers a private session instead of an empty list.
        $this->assertStringContainsString('View details', $list);
        $this->assertStringContainsString('data-open-school-dialog="school-'.$mapped->id.'"', $list);
        $this->assertStringContainsString('No upcoming courses at Mapped Academy right now', $list);
        $this->assertStringContainsString(route('learn.private-lessons', ['school' => $mapped->id]), $list);
        // The details live inside the dialog, not in the list.
        $this->assertStringContainsString('Kathmandu', $dialogs);
        $this->assertStringContainsString('private@example.com', $dialogs);
        $this->assertStringNotContainsString('Location not added yet', $content);
        $this->get(route('learn.schools', ['q' => 'Kathmandu']))->assertOk()->assertSee('Mapped Academy')->assertDontSee('Unmapped Academy');
    }

    public function test_map_toggle_has_one_fixed_spot_in_the_toolbar(): void
    {
        DrivingSchool::create(['name' => 'Mapped Academy', 'status' => 'Approved', 'latitude' => 27.7, 'longitude' => 85.3]);
        $content = $this->get(route('learn.schools'))->assertOk()->getContent();
        $this->assertSame(1, substr_count($content, 'data-map-toggle'));
        $this->assertStringContainsString('data-show="Show map"', $content);
        $this->assertStringContainsString('data-hide="Hide map"', $content);
        // In the toolbar row, before (above) the list/map layout, so it
        // stays visible in both states instead of disappearing with the
        // map or landing below every school in grid view.
        $this->assertLessThan(strpos($content, 'school-layout'), strpos($content, 'data-map-toggle'));
        $this->assertLessThan(strpos($content, 'data-map-toggle'), strpos($content, 'directory-toolbar'));
        $css = file_get_contents(public_path('css/learner.css'));
        $this->assertMatchesRegularExpression('/\.directory-toolbar-actions \{[^}]*display: flex;/', $css);
        $this->assertDoesNotMatchRegularExpression('/\.school-map-toggle \{[^}]*position: absolute;/', $css);
    }

    public function test_school_directory_sort_directions_and_default(): void
    {
        DrivingSchool::create(['name' => 'Alpha Academy', 'status' => 'Approved']);
        DrivingSchool::create(['name' => 'Zeta Academy', 'status' => 'Approved']);
        // Default page loads (regression: template needs $sort) A-Z.
        $default = $this->get(route('learn.schools'))->assertOk()->getContent();
        $this->assertLessThan(strpos($default, 'Zeta Academy'), strpos($default, 'Alpha Academy'));
        $asc = $this->get(route('learn.schools', ['sort' => 'asc']))->assertOk()->getContent();
        $this->assertLessThan(strpos($asc, 'Zeta Academy'), strpos($asc, 'Alpha Academy'));
        // Z-A is a distinct cached result, not the A-Z page reused.
        $desc = $this->get(route('learn.schools', ['sort' => 'desc']))->assertOk()->getContent();
        $this->assertLessThan(strpos($desc, 'Alpha Academy'), strpos($desc, 'Zeta Academy'));
        // Invalid sort falls back to A-Z instead of erroring.
        $invalid = $this->get(route('learn.schools', ['sort' => 'sideways']))->assertOk()->getContent();
        $this->assertLessThan(strpos($invalid, 'Zeta Academy'), strpos($invalid, 'Alpha Academy'));
    }

    public function test_find_schools_renders_row_cards_with_logo_area_phone_and_actions(): void
    {
        $school = DrivingSchool::create(['name' => 'Row Card Academy', 'status' => 'Approved',
            'address' => 'Pokhara', 'phone' => '9800000003', 'email' => 'row@example.com',
            'latitude' => 28.2, 'longitude' => 83.9]);
        $school->addMedia(UploadedFile::fake()->image('logo.png'))->toMediaCollection(SchoolMedia::LOGO_COLLECTION);
        $content = $this->get(route('learn.schools'))->assertOk()->getContent();
        [$list, $dialogs] = array_pad(explode('<dialog', $content, 2), 2, '');
        // One full-width row card: logo left, name + area + phone middle,
        // actions right. Email stays dialog-only.
        $this->assertStringContainsString('logo-card', $list);
        $this->assertStringContainsString('Row Card Academy', $list);
        $this->assertStringContainsString('Pokhara', $list);
        $this->assertStringContainsString('9800000003', $list);
        $this->assertStringNotContainsString('row@example.com', $list);
        $this->assertStringContainsString('View details', $list);
        $this->assertStringContainsString('data-open-school-dialog="school-'.$school->id.'"', $list);
        $this->assertStringContainsString('No upcoming courses at Row Card Academy right now', $list);
        $this->assertStringContainsString(route('learn.private-lessons', ['school' => $school->id]), $list);
        // Map hooks ride on the card itself.
        $this->assertStringContainsString('data-school-marker', $list);
        $this->assertStringContainsString('data-school-id="'.$school->id.'"', $list);
        $this->assertStringContainsString('data-lat="28.2"', $list);
        $this->assertStringContainsString('data-lng="83.9"', $list);
    }

    public function test_school_dialog_contains_logo_gallery_and_contact_but_no_lessons(): void
    {
        $teacher = User::factory()->create(['is_active' => true, 'name' => 'Dialog Instructor']);
        $school = DrivingSchool::create(['name' => 'Dialog Academy', 'status' => 'Approved',
            'address' => 'Lakeside', 'phone' => '9800000001', 'email' => 'dialog@example.com']);
        $this->makePartner($school);
        SchoolMembership::create(['driving_school_id' => $school->id, 'user_id' => $teacher->id, 'role' => 'Instructor']);
        $car = LessonVehicle::create(['driving_school_id' => $school->id, 'instructor_id' => $teacher->id,
            'name' => 'Dialog car', 'registration' => 'DIALOG-1', 'transmission' => 'Manual']);
        $slot = DrivingLesson::create(['lesson_vehicle_id' => $car->id, 'starts_at' => now()->addDays(2),
            'ends_at' => now()->addDays(2)->addHour(), 'price_npr' => 1500, 'meeting_point' => 'School gate']);
        $school->addMedia(UploadedFile::fake()->image('logo.png'))->toMediaCollection(SchoolMedia::LOGO_COLLECTION);
        $school->addMedia(UploadedFile::fake()->image('photo.png'))->toMediaCollection(SchoolMedia::GALLERY_COLLECTION);

        $learner = User::factory()->create(['is_active' => true]);
        $content = $this->actingAs($learner)->get(route('learn.schools'))->assertOk()->getContent();
        [$list, $dialogs] = array_pad(explode('<dialog', $content, 2), 2, '');
        // The row card below the map shows the name, area and phone.
        $this->assertStringContainsString('Dialog Academy', $list);
        $this->assertStringContainsString('Lakeside', $list);
        $this->assertStringContainsString('9800000001', $list);
        $this->assertStringNotContainsString('dialog@example.com', $list);
        $this->assertStringNotContainsString('Dialog car', $list);
        // The dialog holds the logo, contact details and gallery — but no
        // lessons: the lessons page is the one place that lists them.
        $this->assertStringContainsString('logo-card', $dialogs);
        $this->assertStringContainsString('photo-card', $dialogs);
        $this->assertStringContainsString('Lakeside', $dialogs);
        $this->assertStringContainsString('9800000001', $dialogs);
        $this->assertStringContainsString('dialog@example.com', $dialogs);
        // Separate instructor and vehicle sections fill the right
        // side of the dialog; they are not mixed into one list.
        $this->assertStringContainsString('Available instructors', $dialogs);
        $this->assertStringContainsString('Available vehicles', $dialogs);
        $this->assertStringContainsString('Dialog Instructor', $dialogs);
        $this->assertStringContainsString('Dialog car', $dialogs);
        // Readable rows: eyebrow heading, name line, muted detail line.
        $this->assertStringContainsString('school-staff-heading', $dialogs);
        $this->assertStringContainsString('<span class="school-staff-name">Dialog Instructor</span>', $dialogs);
        $this->assertStringContainsString('<span class="school-staff-name">Dialog car</span>', $dialogs);
        $this->assertStringNotContainsString('<span class="school-staff-detail">Dialog car', $dialogs);
        $this->assertStringNotContainsString('DIALOG-1', $dialogs);
        $this->assertStringNotContainsString('1,500', $dialogs);
        $this->assertStringNotContainsString('School gate', $dialogs);
        $this->assertStringNotContainsString(route('learn.lessons.book', $slot), $dialogs);
    }

public function test_school_dialog_carousel_starts_with_main_photo_and_has_dots(): void
    {
        $school = DrivingSchool::create(['name' => 'Carousel Academy', 'status' => 'Approved']);
        $school->addMedia(UploadedFile::fake()->image('main.png'))->toMediaCollection(SchoolMedia::LOGO_COLLECTION);
        $school->addMedia(UploadedFile::fake()->image('yard.png'))->toMediaCollection(SchoolMedia::GALLERY_COLLECTION);
        $school->addMedia(UploadedFile::fake()->image('cabin.png'))->toMediaCollection(SchoolMedia::GALLERY_COLLECTION);
        $content = $this->get(route('learn.schools'))->assertOk()->getContent();
        $dialogs = array_pad(explode('<dialog', $content, 2), 2, '')[1];
        // One carousel: main photo first, then gallery, arrows + dots.
        $this->assertStringContainsString('data-school-carousel', $dialogs);
        $this->assertLessThan(strpos($dialogs, 'yard-card'), strpos($dialogs, 'main-card'));
        $this->assertLessThan(strpos($dialogs, 'cabin-card'), strpos($dialogs, 'yard-card'));
        $this->assertSame(3, substr_count($dialogs, 'school-carousel-slide'));
        $this->assertSame(3, substr_count($dialogs, 'data-carousel-dot='));
        $this->assertStringContainsString('data-carousel-prev', $dialogs);
        $this->assertStringContainsString('data-carousel-next', $dialogs);
        $this->assertStringNotContainsString('school-gallery', $dialogs);
        // Chosen dot stretches into a pill (portfolio-style).
        $css = file_get_contents(public_path('css/learner.css'));
        $this->assertMatchesRegularExpression('/\.school-carousel-dot\.is-active \{[^}]*width: 26px;/', $css);
        $js = file_get_contents(public_path('js/school-dialog.js'));
        $this->assertStringContainsString('data-carousel-dot', $js);
    }

    public function test_school_dialog_single_photo_has_no_carousel_controls(): void
    {
        $school = DrivingSchool::create(['name' => 'One Photo Academy', 'status' => 'Approved']);
        $school->addMedia(UploadedFile::fake()->image('only.png'))->toMediaCollection(SchoolMedia::LOGO_COLLECTION);
        $dialogs = array_pad(explode('<dialog', $this->get(route('learn.schools'))->assertOk()->getContent(), 2), 2, '')[1];
        $this->assertStringContainsString('only-card', $dialogs);
        $this->assertStringNotContainsString('data-carousel-prev', $dialogs);
        $this->assertStringNotContainsString('data-carousel-dot=', $dialogs);
        $this->assertStringNotContainsString('No instructors listed yet.', $dialogs); // listed school: sample staff hidden publicly
    }

    public function test_school_dialog_shows_no_lesson_or_sign_in_prompt_to_guests(): void
    {
        $teacher = User::factory()->create(['is_active' => true]);
        $school = DrivingSchool::create(['name' => 'Guest Academy', 'status' => 'Approved']);
        $this->makePartner($school);
        SchoolMembership::create(['driving_school_id' => $school->id, 'user_id' => $teacher->id, 'role' => 'Instructor']);
        $car = LessonVehicle::create(['driving_school_id' => $school->id, 'instructor_id' => $teacher->id,
            'name' => 'Guest car', 'registration' => 'GUEST-1', 'transmission' => 'Manual']);
        $slot = DrivingLesson::create(['lesson_vehicle_id' => $car->id, 'starts_at' => now()->addDays(2),
            'ends_at' => now()->addDays(2)->addHour(), 'price_npr' => 1500, 'meeting_point' => 'School gate']);
        $dialogs = array_pad(explode('<dialog', $this->get(route('learn.schools'))->assertOk()->getContent(), 2), 2, '')[1];
        // Guests see the link to the classes page instead of the lesson
        // itself; booking (and its sign-in prompt) lives on that page.
        $this->assertStringContainsString('View available courses', $dialogs);
        $this->assertStringContainsString('Guest car', $dialogs);
        $this->assertStringNotContainsString('Sign in to book', $dialogs);
        $this->assertStringNotContainsString(route('learn.lessons.book', $slot), $dialogs);
    }

    public function test_school_names_are_escaped_and_empty_search_is_supported(): void
    {
        DrivingSchool::create(['name' => '<script>alert(1)</script>', 'status' => 'Approved', 'latitude' => 0, 'longitude' => 0]);
        $this->get(route('learn.schools'))->assertOk()->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)->assertDontSee('<script>alert(1)</script>', false)->assertSee('data-lat="0"', false);
        $this->get(route('learn.schools', ['q' => 'No match']))->assertOk()->assertSee('No approved schools match');
    }

    public function test_admin_coordinates_require_a_valid_pair_and_can_be_cleared(): void
    {
        $admin = User::factory()->create(['role' => 'Admin', 'is_active' => true]);
        $school = DrivingSchool::create(['name' => 'Academy']);
        $url = route('admin.schools.update', $school);
        $base = ['name' => 'Academy', 'status' => 'Pending'];
        $this->actingAs($admin)->patch($url, $base + ['latitude' => 27])->assertSessionHasErrors('longitude');
        $this->patch($url, $base + ['latitude' => 91, 'longitude' => 181])->assertSessionHasErrors(['latitude', 'longitude']);
        $this->patch($url, $base + ['latitude' => 27.7, 'longitude' => 85.3])->assertSessionHasNoErrors();
        $this->assertEquals(27.7, $school->fresh()->latitude);
        $this->patch($url, $base + ['latitude' => '', 'longitude' => ''])->assertSessionHasNoErrors();
        $this->assertNull($school->fresh()->latitude);
        $this->assertNull($school->fresh()->longitude);
    }

    public function test_map_tiles_mobile_filters_and_shareable_search_link(): void
    {
        $this->makePartner(DrivingSchool::create(['name' => 'Lakeside Academy', 'status' => 'Approved',
            'address' => 'Lakeside, Pokhara', 'latitude' => 28.2, 'longitude' => 83.9,
            'package_14_price_paisa' => 1000000]));
        $this->makePartner(DrivingSchool::create(['name' => 'Capital Academy', 'status' => 'Approved',
            'address' => 'Thamel, Kathmandu', 'package_14_price_paisa' => 800000]));

        // A shared link carries every filter in the URL and reopens
        // with the same search applied and shown in the form.
        $params = ['q' => 'Lakeside', 'sort' => 'desc', 'location' => 'Pokhara',
            'min_price' => 8000, 'max_price' => 15000];
        $content = $this->get(route('learn.schools', $params))->assertOk()
            ->assertSee('Lakeside Academy')->assertDontSee('Capital Academy')
            ->getContent();
        $this->assertStringContainsString('value="Lakeside"', $content);
        $this->assertStringContainsString('value="desc"', $content);
        $this->assertMatchesRegularExpression('/<option value="Pokhara" selected>/', $content);
        $this->assertMatchesRegularExpression('/<option value="8000" selected>/', $content);
        $this->assertMatchesRegularExpression('/<option value="15000" selected>/', $content);
        // The sort toggle keeps location and price filters too.
        $this->assertMatchesRegularExpression('/href="[^"]*sort=asc[^"]*location=Pokhara[^"]*min_price=8000[^"]*max_price=15000/', $content);
        // Copy link button with plain-English feedback, plus the
        // mobile filters toggle (active filters start open, counted).
        $this->assertStringContainsString('data-copy-school-link', $content);
        $this->assertStringContainsString('Copy link', $content);
        $this->assertStringContainsString('Link copied. Anyone opening it will see this school search.', $content);
        $this->assertStringContainsString('data-copy-link-status', $content);
        $this->assertStringContainsString('data-filters-toggle', $content);
        $this->assertStringContainsString('aria-controls="school-filters-more"', $content);
        $this->assertStringContainsString('aria-expanded="true"', $content);
        $this->assertStringContainsString('school-filters-more is-open', $content);
        // Map failure note starts hidden and sits outside the panel,
        // so hiding a broken map cannot hide the message.
        $this->assertStringContainsString('id="school-map-alert"', $content);
        $this->assertStringContainsString('The map could not load. You can still use the school list below.', $content);
        $this->assertLessThan(strpos($content, 'school-layout'), strpos($content, 'school-map-alert'));

        // OSM Germany tiles are primary, Esri World Street Map is the
        // tileerror fallback. CARTO must not come back (HTTP 200 with
        // an "API KEY REQUIRED" image, so tileerror never fires), and
        // tile.openstreetmap.org must not either (403 blocked image
        // in the browser).
        $mapJs = file_get_contents(public_path('js/school-map.js'));
        $this->assertStringNotContainsString('cartocdn.com', $mapJs);
        $this->assertStringNotContainsString('api_key', $mapJs);
        $this->assertStringNotContainsString('tile.openstreetmap.org', $mapJs);
        $this->assertStringContainsString("'tileerror'", $mapJs);
        $this->assertStringContainsString('https://tile.openstreetmap.de/{z}/{x}/{y}.png', $mapJs);
        $this->assertStringContainsString('https://server.arcgisonline.com/ArcGIS/rest/services/World_Street_Map/MapServer/tile/{z}/{y}/{x}', $mapJs);
        $this->assertStringContainsString('openstreetmap.org/copyright', $mapJs);
        $this->assertStringContainsString('Tiles &copy; Esri', $mapJs);
        $this->assertStringContainsString('school-map-alert', $mapJs);
        $this->assertStringContainsString('alert.hidden = false', $mapJs);
        // Hung tiles (no load, no error — a grey box with markers)
        // must fall back too, and the status line may only claim
        // the map is ready after a tile has actually painted.
        // Loading feedback until the first tile paints, plus the
        // expandable about/source note (approximate markers, tile
        // providers) — both present in the server-rendered page.
        $this->assertStringContainsString('id="school-map-loading"', $content);
        $this->assertStringContainsString('Loading map', $content);
        $this->assertStringContainsString('school-map-about', $content);
        $this->assertStringContainsString('About this map', $content);
        $this->assertStringContainsString('may be approximate', $content);
        $this->assertStringContainsString('school-map-loading', $mapJs);
        $this->assertSame(2, substr_count($mapJs, 'loading.hidden = true'));
        $this->assertStringContainsString("panel.setAttribute('aria-busy', 'true')", $mapJs);
        $this->assertStringContainsString('armWatchdog', $mapJs);
        $this->assertStringContainsString('if (panel.hidden) { armWatchdog(); return; }', $mapJs);
        $this->assertStringContainsString('layerLoaded = true', $mapJs);
        $this->assertSame(1, substr_count($mapJs, 'status.dataset.ready'));

        // Copy link is built from the current form values; filters
        // collapse only on small screens with JS on.
        $directoryJs = file_get_contents(public_path('js/school-directory.js'));
        $this->assertStringContainsString('data-copy-school-link', $directoryJs);
        $this->assertStringContainsString('new FormData(searchForm)', $directoryJs);
        $this->assertStringContainsString('navigator.clipboard', $directoryJs);
        $this->assertStringContainsString('data-filters-toggle', $directoryJs);
        $css = file_get_contents(public_path('css/learner.css'));
        $this->assertStringContainsString('.school-filters-more{display:contents}', $css);
        $this->assertStringContainsString('html.js .school-filters-more{display:none}', $css);
        $this->assertStringContainsString('html.js .school-filters-more.is-open{display:flex;', $css);
    }

    public function test_school_markers_are_pins_never_circles(): void
    {
        // The one marker creation site in the app: an SVG teardrop
        // pin (divIcon) anchored at its tip, keeping the school
        // name as title/alt and the click-to-open-dialog behaviour.
        $mapJs = file_get_contents(public_path('js/school-map.js'));
        $this->assertStringContainsString('L.divIcon', $mapJs);
        $this->assertStringContainsString('school-pin-body', $mapJs);
        $this->assertStringContainsString('iconAnchor: [15, 42]', $mapJs);
        $this->assertStringContainsString('L.marker(point, {title: name, alt: name, icon})', $mapJs);
        $this->assertStringContainsString('openSchoolDialog', $mapJs);
        // No circle markers anywhere in the learner JS or views.
        $this->assertStringNotContainsString('circleMarker', $mapJs);
        $this->assertStringNotContainsString('L.circle', $mapJs);
        foreach (glob(public_path('js/*.js')) as $jsFile) {
            $js = file_get_contents($jsFile);
            $this->assertStringNotContainsString('circleMarker', $js, basename($jsFile));
            $this->assertStringNotContainsString('L.circle', $js, basename($jsFile));
        }
        // fill="var(--accent)" is invalid as an SVG presentation
        // attribute and rendered the pin solid dark (read as a
        // circle); the fills must come from CSS classes instead.
        $this->assertStringNotContainsString('fill="var(', $mapJs);
        $css = file_get_contents(public_path('css/learner.css'));
        $this->assertMatchesRegularExpression('/\.school-pin-body \{[^}]*fill: var\(--accent\);/', $css);
        $this->assertMatchesRegularExpression('/\.school-pin-centre \{[^}]*fill: #fff;/', $css);
        $this->assertMatchesRegularExpression('/\.school-marker \{[^}]*background: none;[^}]*border: 0;/', $css);
    }
}
