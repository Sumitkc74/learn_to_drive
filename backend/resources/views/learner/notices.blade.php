@extends('learner.layout')
@section('title', __('Notices'))
@section('content')
<section class="directory notices">
    <header class="page-heading directory-heading">
        <div><h1>{{ __('Notices.') }}</h1><p>{{ __('Driving licence updates and official announcements.') }}</p></div>
        <a class="directory-pill" href="{{ config('services.dotm.notices_url', 'https://dotm.gov.np/') }}" target="_blank" rel="noopener noreferrer" title="{{ __('See the latest notices on the Department of Transport Management official website') }}">{{ __('Official website') }} &#8599;</a>
    </header>
    <form method="get" class="directory-search">
        <input type="search" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="{{ __('Search notices') }}" aria-label="{{ __('Search notices') }}" maxlength="100">
        @foreach(['category', 'days', 'sort'] as $key)
            @if(filled($filters[$key] ?? null))<input type="hidden" name="{{ $key }}" value="{{ $filters[$key] }}">@endif
        @endforeach
        <input type="search" name="location" value="{{ $filters['location'] ?? '' }}" placeholder="{{ __('All locations') }}" aria-label="{{ __('Search by province, district or transport office') }}" maxlength="100">
        <button class="directory-pill" type="submit">{{ __('Search') }}</button>
    </form>
    <div class="directory-toolbar">
        <nav class="directory-chips" aria-label="{{ __('Notice category') }}">
            @foreach(['' => 'All notices'] + \App\Models\Notice::CATEGORIES as $key => $label)
                <a class="directory-pill" @if(($filters['category'] ?? '') === $key) aria-current="page" @endif href="{{ route('learn.library', ['type' => 'notice'] + array_replace($filters, ['category' => $key])) }}">{{ __($label) }}</a>
            @endforeach
        </nav>
        <button class="directory-pill" type="button" data-open-dialog="notice-filters">{{ __('Filters') }}</button>
    </div>
    <dialog class="directory-dialog" id="notice-filters" aria-labelledby="notice-filter-title">
        <header class="directory-toolbar"><h2 id="notice-filter-title">{{ __('Filters') }}</h2><button type="button" class="directory-pill directory-close" data-close-dialog aria-label="{{ __('Close filters') }}">@include('learner.icon', ['icon' => 'close'])</button></header>
        <form method="get">
            <input type="hidden" name="q" value="{{ $filters['q'] ?? '' }}">
            <fieldset><legend>{{ __('Notice category') }}</legend>
                @foreach(['' => 'All notices'] + \App\Models\Notice::CATEGORIES as $key => $label)
                    <label><input type="radio" name="category" value="{{ $key }}" @checked(($filters['category'] ?? '') === $key)> {{ __($label) }}</label>
                @endforeach
            </fieldset>
            <fieldset><legend>{{ __('Location') }}</legend>
                <label>{{ __('Province, district or transport office') }}<input name="location" maxlength="100" value="{{ $filters['location'] ?? '' }}" placeholder="{{ __('All locations') }}"></label>
            </fieldset>
            <fieldset><legend>{{ __('Date listed') }}</legend>
                @foreach(['' => 'Any time', 7 => 'Last 7 days', 30 => 'Last 30 days', 90 => 'Last 90 days'] as $days => $label)
                    <label><input type="radio" name="days" value="{{ $days }}" @checked((string) ($filters['days'] ?? '') === (string) $days)> {{ __($label) }}</label>
                @endforeach
            </fieldset>
            <label>{{ __('Sort by') }}<select name="sort"><option value="newest">{{ __('Newest first') }}</option><option value="oldest" @selected(($filters['sort'] ?? '') === 'oldest')>{{ __('Oldest first') }}</option></select></label>
            <footer class="directory-toolbar"><a href="{{ route('learn.library', 'notice') }}">{{ __('Clear all') }}</a><button class="button" type="submit">{{ __('Show notices') }}</button></footer>
        </form>
    </dialog>
    <div class="directory-toolbar directory-count" id="notice-results">
        <span role="status" aria-live="polite">{{ trans_choice(':count notice|:count notices', $items->total()) }}@if(filled($filters['location'] ?? null)) &middot; {{ $filters['location'] }}@endif</span>
        <a href="{{ route('learn.library', ['type' => 'notice'] + array_replace($filters, ['sort' => ($filters['sort'] ?? '') === 'oldest' ? 'newest' : 'oldest'])) }}">{{ ($filters['sort'] ?? '') === 'oldest' ? __('Oldest first') : __('Newest first') }} &#8597;</a>
    </div>
    @php($listedHeading = null)
    @forelse($items as $item)
        @php($heading = __($item->displayDateLabel()).($item->displayDate() ? ' · '.\App\Support\NepaliDate::formatBoth($item->displayDate()) : ''))
        @if($heading !== $listedHeading)
            <h2 class="notice-date">{{ $heading }}</h2>
            @php($listedHeading = $heading)
        @endif
        <a class="notice-list-item" href="{{ route('learn.detail', ['notice', $item->id]) }}">
            <span class="directory-icon">@include('learner.icon', ['icon' => 'document'])</span>
            <span><h3 class="notice-item-title">{{ \App\Support\LearnerContent::text($item, 'title') }}</h3>
                <span class="notice-summary">{{ \Illuminate\Support\Str::limit(strip_tags(\App\Support\LearnerContent::text($item, 'description')), 135) }}</span>
                <small>{{ __(\App\Models\Notice::CATEGORIES[$item->category] ?? 'General') }}@if($item->source_name) &middot; {{ $item->source_name }}@endif</small>
                @include('learner.notice-dates', ['item' => $item, 'compact' => true])
            </span>
            <span aria-hidden="true">&#8599;</span>
        </a>
    @empty
        <p class="directory-empty">{{ $items->total() || array_filter($filters) ? __('No notices match your filters.') : __('No resources found. Try another search or visit again soon.') }}</p>
    @endforelse
    @include('learner.directory-pagination', ['page' => $items, 'anchor' => 'notice-results'])
    <p class="directory-footnote">{{ __('Learn to Drive is an independent learning platform. Check the official source for current information.') }}</p>
</section>
<script src="{{ asset('js/learner-directory.js').'?v='.filemtime(public_path('js/learner-directory.js')) }}" defer></script>
@endsection
