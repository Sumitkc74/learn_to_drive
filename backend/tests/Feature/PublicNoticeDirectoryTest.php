<?php

namespace Tests\Feature;

use App\Models\Notice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PublicNoticeDirectoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_directory_categories_and_location_preserve_publication_rules(): void
    {
        $attributes = [
            'description' => 'Kathmandu transport office update',
            'nepaliTitle' => 'सूचना',
            'nepaliDescription' => 'कार्यालयको सूचना',
            'status' => 'Published',
            'link' => 'https://dotm.gov.np/example',
        ];
        $notice = Notice::create(['title' => 'Printed driving licences'] + $attributes);
        $related = Notice::create(['title' => 'Licence distribution update'] + $attributes);
        Notice::create(['title' => 'Written examination', 'publish_at' => now()->subDays(14)] + $attributes);
        Notice::create(['title' => 'Printed driving licences tomorrow', 'publish_at' => now()->addDay()] + $attributes);

        $this->get(route('learn.library', ['type' => 'notice', 'category' => 'distribution', 'location' => 'Kathmandu', 'days' => 7]))
            ->assertOk()->assertSee($notice->title)->assertSee($related->title)
            ->assertDontSee('Written examination')->assertDontSee('Printed driving licences tomorrow');

        $this->get(route('learn.library', ['type' => 'notice', 'days' => 7]))
            ->assertOk()->assertDontSee('Written examination');

        $this->get(route('learn.detail', ['notice', $notice->id]))
            ->assertOk()->assertSee($notice->nepaliDescription)->assertSee('https://dotm.gov.np/example')
            ->assertSee($related->title)->assertDontSee('Printed driving licences tomorrow');
    }
}
