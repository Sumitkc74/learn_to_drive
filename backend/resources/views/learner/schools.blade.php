@extends('learner.layout')
@section('title', __('Find driving schools'))
@section('content')
<section class="directory school-directory" data-school-directory>
    <header class="page-heading directory-heading">
        <h1>{{ __('Find your driving school.') }}</h1>
        @if($schools->count())
            <button class="directory-pill" type="button" data-map-toggle data-show="{{ __('Show map') }}" data-hide="{{ __('Hide map') }}" aria-controls="school-map-panel" aria-expanded="true" hidden>{{ __('Hide map') }}</button>
        @endif
    </header>
    <form class="directory-search" method="get">
        <input type="search" name="q" value="{{ $search }}" placeholder="{{ __('Search school or location') }}" aria-label="{{ __('Search school or location') }}" maxlength="100">
        <input type="hidden" name="sort" value="{{ $sort }}">
        <button class="directory-pill" type="submit">{{ __('Search') }}</button>
    </form>
    <div class="directory-toolbar directory-count">
        <strong>{{ trans_choice(':count driving school|:count driving schools', $schools->total()) }}</strong>
        <a href="{{ route('learn.schools', ['q' => $search, 'sort' => $sort === 'desc' ? 'asc' : 'desc']) }}">{{ $sort === 'desc' ? __('Name Z–A') : __('Name A–Z') }} &#8597;</a>
    </div>
    @if($schools->count())
        <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=" crossorigin="anonymous">
        <div class="school-layout">
            <div class="school-results">
                <div class="school-list" tabindex="0" role="region" aria-label="{{ __('School results') }}">
                    @foreach($schools as $school)
                        @php($mapped = $school->latitude !== null && $school->longitude !== null)
                        <article class="school-result" data-school-marker @if($mapped) data-lat="{{ $school->latitude }}" data-lng="{{ $school->longitude }}" @endif>
                            <div class="school-photo" aria-hidden="true">@include('learner.icon', ['icon' => 'car'])</div>
                            <div class="school-result-details">
                                <h2 data-school-name>{{ $school->name }}</h2>
                                @if($school->address)<p class="directory-muted">{{ $school->address }}</p>@endif
                                @if($school->phone)<p><a href="tel:{{ preg_replace('/[^+0-9]/', '', $school->phone) }}">{{ $school->phone }}</a></p>@endif
                                @unless($mapped)<p class="directory-muted">{{ __('Location not added yet') }}</p>@endunless
                                <div class="directory-actions">
                                    <a class="button" href="{{ route('learn.lessons', ['school' => $school->id]) }}">{{ __('View available lessons') }} &#8599;</a>
                                    <button class="directory-pill" type="button" data-open-dialog="school-profile-{{ $school->id }}">{{ __('Details') }} &rarr;</button>
                                </div>
                            </div>
                        </article>
                    @endforeach
                </div>
                @include('learner.directory-pagination', ['page' => $schools])
            </div>
            <aside id="school-map-panel" class="school-map-panel">
                <div id="school-map" role="region" aria-label="{{ __('Driving school map') }}"></div>
                <p id="school-map-status" role="status" data-empty="{{ __('Map locations have not been added for these schools yet.') }}" data-ready="{{ __('Select a marker to view school details.') }}">{{ __('The school list is available if the map cannot load.') }}</p>
            </aside>
        </div>
        @foreach($schools as $school)
            @include('learner.school-profile', ['school' => $school])
        @endforeach
        <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin="anonymous" defer></script>
        <script src="{{ asset('js/school-map.js') }}" defer></script>
    @else
        <p class="directory-empty">{{ __('No approved schools match your search. Try another name or area.') }}</p>
    @endif
</section>
<script src="{{ asset('js/learner-directory.js') }}" defer></script>
@endsection
