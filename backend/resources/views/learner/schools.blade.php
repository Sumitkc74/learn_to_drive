@extends('learner.layout')
@section('title', __('Find driving schools'))
@section('description', __('Find driving schools in Nepal, see their instructors and cars, and view available courses.'))
@section('head')<link rel="stylesheet" href="{{ asset('vendor/leaflet/leaflet.css').'?v='.filemtime(public_path('vendor/leaflet/leaflet.css')) }}">@endsection
@section('content')
<section class="directory school-directory" data-school-directory>
    <header class="page-heading directory-heading">
        <div><h1>{{ __('Find your driving school.') }}</h1><p>{{ __('Real school details. Practice bookings are simulated and no real seat is reserved.') }}</p></div>
    </header>
    @php($activeFilters = collect([$transmission ?? null, ($availableOnly ?? false) ? 1 : null, ($location ?? '') !== '' ? $location : null, $minPrice ?? null, $maxPrice ?? null])->filter()->count())
    <form class="directory-search school-search-form" method="get" data-school-search-form>
        <input type="search" name="q" value="{{ $search }}" placeholder="{{ __('Search school or location') }}" aria-label="{{ __('Search school or location') }}" maxlength="100">
        <input type="hidden" name="sort" value="{{ $sort }}">
        <button class="directory-pill school-filters-toggle" type="button" data-filters-toggle data-show="{{ __('Show filters') }}" data-hide="{{ __('Hide filters') }}" aria-controls="school-filters-more" aria-expanded="{{ $activeFilters ? 'true' : 'false' }}"><span data-filters-label>{{ $activeFilters ? __('Hide filters') : __('Show filters') }}</span>@if($activeFilters) <span>({{ $activeFilters }})</span>@endif</button>
        <div class="school-filters-more{{ $activeFilters ? ' is-open' : '' }}" id="school-filters-more">
        <select name="transmission" aria-label="{{ __('Transmission') }}">
            <option value="">{{ __('Any transmission') }}</option>
            <option value="Manual" @selected(($transmission ?? null) === 'Manual')>{{ __('Manual') }}</option>
            <option value="Automatic" @selected(($transmission ?? null) === 'Automatic')>{{ __('Automatic') }}</option>
        </select>
        <label class="directory-check"><input type="checkbox" name="available" value="1" @checked($availableOnly ?? false)> {{ __('Courses available') }}</label>
        <select name="location" aria-label="{{ __('Location') }}">
            <option value="">{{ __('Any location') }}</option>
            @foreach($locationGroups ?? [] as $city => $group)
            <optgroup label="{{ $city }}">
                <option value="{{ $city }}" @selected(($location ?? '') === $city)>{{ __('All of :city (:count)', ['city' => $city, 'count' => $group['count']]) }}</option>
                @foreach($group['areas'] as $area => $count)<option value="{{ $area }}" @selected(($location ?? '') === $area)>{{ $area }} ({{ $count }})</option>@endforeach
            </optgroup>
            @endforeach
        </select>
        <fieldset class="price-range">
            <legend>{{ __('14-day package price') }}</legend>
            <label>{{ __('From') }}
                <select name="min_price" aria-label="{{ __('Minimum 14-day package price') }}">
                    <option value="">{{ __('Any minimum price') }}</option>
                    @foreach([8000,10000] as $price)<option value="{{ $price }}" @selected(($minPrice ?? null) === $price)>{{ __('Rs :price', ['price' => number_format($price)]) }}</option>@endforeach
                </select>
            </label>
            <label>{{ __('Up to') }}
                <select name="max_price" aria-label="{{ __('Maximum 14-day package price') }}">
                    <option value="">{{ __('Any package price') }}</option>
                    @foreach([8000,10000,15000] as $price)<option value="{{ $price }}" @selected(($maxPrice ?? null) === $price)>{{ __('Rs :price', ['price' => number_format($price)]) }}</option>@endforeach
                </select>
            </label>
        </fieldset>
        </div>
        <button class="directory-pill" type="submit">{{ __('Search') }}</button>
        @if($search !== '' || ($transmission ?? null) || ($availableOnly ?? false) || ($location ?? '') !== '' || ($minPrice ?? null) || ($maxPrice ?? null))<a href="{{ route('learn.schools') }}">{{ __('Clear') }}</a>@endif
    </form>
    <div class="directory-toolbar directory-count">
        <strong id="school-results-count" role="status" aria-live="polite">{{ trans_choice(':count driving school|:count driving schools', $schools->total()) }}</strong>
        <span class="directory-toolbar-actions">
            <a href="{{ route('learn.schools', ['q' => $search ?: null, 'sort' => $sort === 'desc' ? 'asc' : 'desc', 'transmission' => $transmission ?? null, 'available' => ($availableOnly ?? false) ? 1 : null, 'location' => ($location ?? '') !== '' ? $location : null, 'min_price' => $minPrice ?? null, 'max_price' => $maxPrice ?? null]) }}">{{ $sort === 'desc' ? __('Name Z–A') : __('Name A–Z') }} &#8597;</a>
            <button class="directory-pill" type="button" data-copy-school-link data-copied="{{ __('Link copied. Anyone opening it will see this school search.') }}" data-copy-prompt="{{ __('Copy this link') }}">{{ __('Copy link') }}</button>
            <button class="directory-pill school-map-toggle" type="button" data-map-toggle data-show="{{ __('Show map') }}" data-hide="{{ __('Hide map') }}" aria-controls="school-map-panel" aria-expanded="true" hidden>{{ __('Hide map') }}</button>
        </span>
    </div>
    <p class="school-copy-status visually-hidden" data-copy-link-status role="status" aria-live="polite"></p>
    @if($schools->count())
        <p class="school-map-alert" id="school-map-alert" role="status" hidden>{{ __('The map could not load. You can still use the school list below.') }}</p>
        <div class="school-layout">
            <div class="school-results">
                <form method="get" action="{{ route('learn.schools.compare') }}"><div class="school-list" id="school-results" tabindex="0" role="region" aria-label="{{ __('School results') }}" aria-describedby="school-results-count">
                    @foreach($schools as $school)
                        @php($mapped = $school->latitude !== null && $school->longitude !== null)
                        <article class="school-result" data-school-marker data-school-id="{{ $school->id }}" @if($mapped) data-lat="{{ $school->latitude }}" data-lng="{{ $school->longitude }}" @endif>
                            <div class="school-photo" aria-hidden="true">@if($logoMedia = $school->getFirstMedia(\App\Support\SchoolMedia::LOGO_COLLECTION))@php($img = \App\Support\SchoolMedia::responsive($logoMedia))<img src="{{ $img['src'] }}" @if($img['srcset']) srcset="{{ $img['srcset'] }}" sizes="(max-width: 640px) 100vw, 640px" @endif alt="" width="1024" height="768" decoding="async" @if($loop->first) loading="eager" fetchpriority="high" @else loading="lazy" @endif>@else @include('learner.icon', ['icon' => 'car']) @endif</div>
                            <div class="school-result-details">
                                <h2 data-school-name>{{ $school->name }}</h2>
                                @if($school->address)<p class="directory-muted">{{ $school->address }}</p>@endif
                                @if($school->phone)<p><a href="tel:{{ preg_replace('/[^+0-9]/', '', $school->phone) }}" aria-label="{{ __('Call :school', ['school' => $school->name]) }}: {{ $school->phone }}">{{ $school->phone }}</a></p>@endif
                                @include('learner.school-source', ['school' => $school])
                                @if(isset($upcomingCourseCounts) && ($upcomingCourseCounts[$school->id] ?? 0) < 1)
                                <p class="directory-muted" role="status">{{ __('No upcoming courses at :school right now', ['school' => $school->name]) }}.</p>
                                @endif
                                <div class="directory-actions">
                                    @if(!isset($upcomingCourseCounts) || ($upcomingCourseCounts[$school->id] ?? 0) > 0)
                                    <a class="button" href="{{ route('learn.lessons', ['school' => $school->id]) }}" aria-label="{{ __('View available courses at :school', ['school' => $school->name]) }}">{{ __('View available courses') }} &#8599;</a>
                                    @else
                                    <a class="button" href="{{ route('learn.private-lessons', ['school' => $school->id]) }}" aria-label="{{ __('Request a private session at :school', ['school' => $school->name]) }}">{{ __('Request a private session') }}</a>
                                    @endif
                                    <button class="directory-pill" type="button" data-open-school-dialog="school-{{ $school->id }}" aria-label="{{ __('View details for :school', ['school' => $school->name]) }}">{{ __('View details') }} &rarr;</button><label class="directory-check"><input type="checkbox" name="ids[]" value="{{ $school->id }}" aria-label="{{ __('Compare :school', ['school' => $school->name]) }}"> {{ __('Compare') }}</label>
                                </div>
                            </div>
                        </article>
                    @endforeach
                </div>
                <p><button class="button" type="submit">{{ __('Compare selected (up to 3)') }}</button></p></form>
                @include('learner.directory-pagination', ['page' => $schools, 'anchor' => 'school-results'])
            </div>
            <div class="school-map-wrap">
            <aside id="school-map-panel" class="school-map-panel">
                <div id="school-map" role="region" aria-label="{{ __('Driving school map') }}"></div>
                <p class="school-map-loading" id="school-map-loading" role="status"><span class="school-map-spinner" aria-hidden="true"></span>{{ __('Loading map…') }}</p>
                <details class="school-map-about"><summary>{{ __('About this map') }}</summary><p>{{ __('Markers show each school\'s saved location and may be approximate. Check the address in the school list before you travel. Map tiles are from OpenStreetMap, with Esri as a backup.') }}</p></details>
                <p id="school-map-status" role="status" aria-live="polite" data-empty="{{ __('Map locations have not been added for these schools yet.') }}" data-ready="{{ __('Select a marker to view school details.') }}">{{ __('The school list is available if the map cannot load.') }}</p>
            </aside>
            </div>
        </div>
        @foreach($schools as $school)
            @include('learner.school-profile', ['school' => $school, 'upcomingCourseCount' => $upcomingCourseCounts[$school->id] ?? 0, 'staff' => $schoolStaff[$school->id] ?? null])
        @endforeach
        <script src="{{ asset('vendor/leaflet/leaflet.js').'?v='.filemtime(public_path('vendor/leaflet/leaflet.js')) }}" defer></script>
        <script src="{{ asset('js/school-dialog.js').'?v='.filemtime(public_path('js/school-dialog.js')) }}" defer></script>
        <script src="{{ asset('js/school-map.js').'?v='.filemtime(public_path('js/school-map.js')) }}" defer></script>
    @else
        <div class="empty" role="status"><h2>{{ __('No schools found.') }}</h2><p>{{ __('No approved schools match your search. Try another name or area, or clear the filters.') }}</p><a class="button" href="{{ route('learn.schools') }}">{{ __('Clear search and filters') }}</a></div>
    @endif
</section>
<script src="{{ asset('js/school-directory.js').'?v='.filemtime(public_path('js/school-directory.js')) }}" defer></script>
<script src="{{ asset('js/learner-directory.js').'?v='.filemtime(public_path('js/learner-directory.js')) }}" defer></script>
@endsection
