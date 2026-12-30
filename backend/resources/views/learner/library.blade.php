@extends('learner.layout')
@section('title',__($title))
@section('description',__($intro))
@section('content')
<div class="page-heading">
    <nav class="breadcrumbs" aria-label="{{ __('Breadcrumb') }}"><a href="{{ route('learn.home') }}">{{ __('Home') }}</a> <span aria-hidden="true">›</span> <a href="{{ route('learn.library.home') }}">{{ __('Learning library') }}</a> <span aria-hidden="true">›</span> <span aria-current="page">{{ __($title) }}</span></nav>
    <p class="eyebrow">{{ __('THE LEARNING LIBRARY') }}</p>
    <h1>{{ __($title) }}</h1>
    <p class="lead">{{ __($intro) }}</p>
</div>
@if($type==='traffic-sign')@include('learner.sign-source')@endif
@if($type==='question-bank')@include('learner.question-source')@endif
@if($type==='notice')<p><a href="{{ config('services.dotm.notices_url', 'https://dotm.gov.np/') }}" target="_blank" rel="noopener">{{ __('See the latest notices on the Department of Transport Management official website') }}</a></p>
@if($noticeStale ?? false)<p class="alert" role="status">{{ __('These notices may be out of date. We have not checked the official website in over a week, so please confirm important details there.') }}</p>@endif
@endif

<form class="filters" method="get">
    <label>{{ __('Search') }}<input name="q" value="{{ request('q') }}" maxlength="100" placeholder="{{ __('Search resources') }}"></label>
    @if(in_array($type,['question-bank','exam-information']))
        <label>{{ __('Content language') }}<select name="language"><option value="">{{ __('All languages') }}</option>@foreach(['English','Nepali'] as $language)<option value="{{ $language }}" @selected(request('language')===$language)>{{ __($language) }}</option>@endforeach</select></label>
    @endif
    @if($type==='notice')
        <label>{{ __('Category') }}<select name="category"><option value="">{{ __('All categories') }}</option>@foreach(['Exam','Licence','Renewal','Vehicle','General'] as $cat)<option value="{{ $cat }}" @selected(request('category')===$cat)>{{ __($cat) }}</option>@endforeach</select></label>
        <label>{{ __('Published') }}<select name="period"><option value="">{{ __('Any time') }}</option><option value="30d" @selected(request('period')==='30d')>{{ __('Last 30 days') }}</option><option value="year" @selected(request('period')==='year')>{{ __('This year') }}</option></select></label>
        @if(($noticeOffices ?? collect())->isNotEmpty())<label>{{ __('Transport office') }}<select name="office"><option value="">{{ __('All transport offices') }}</option>@foreach($noticeOffices as $office)<option value="{{ $office }}" @selected(request('office')===$office)>{{ $office }}</option>@endforeach</select></label>@endif
        @if(($noticeDistricts ?? collect())->isNotEmpty())<label>{{ __('District') }}<select name="district"><option value="">{{ __('All districts') }}</option>@foreach($noticeDistricts as $district)<option value="{{ $district }}" @selected(request('district')===$district)>{{ $district }}</option>@endforeach</select></label>@endif
        <label>{{ __('Province, district or transport office') }}<input type="search" name="location" value="{{ request('location') }}" maxlength="100" placeholder="{{ __('All locations') }}" aria-label="{{ __('Search by province, district or transport office') }}"></label>
    @endif
    @if($type==='traffic-sign')
        <label>{{ __('Category') }}<select name="category"><option value="">{{ __('All categories') }}</option>@foreach(['Mandatory','Prohibitory','Warning','Information'] as $cat)<option value="{{ $cat }}" @selected(request('category')===$cat)>{{ __($cat) }}</option>@endforeach</select></label>
    @endif
    <button class="button">{{ __('Search') }}</button>
    <a href="{{ route('learn.library',$type) }}">{{ __('Clear') }}</a>
</form>
<p class="muted">{{ $items->total() }} {{ __('resources') }}</p>

@if(in_array($type,['traffic-sign','vision-test']))
    <nav class="directory-chips" aria-label="{{ __('View mode') }}">
        <a class="directory-pill" href="{{ route('learn.library', array_merge(['type'=>$type], request()->except(['mode','page']))) }}" @if(request('mode')!=='flip') aria-current="page" @endif>{{ __('List view') }}</a>
        <a class="directory-pill" href="{{ route('learn.library', array_merge(['type'=>$type,'mode'=>'flip'], request()->except(['mode','page']))) }}" @if(request('mode')==='flip') aria-current="page" @endif>{{ __('Flippable cards') }}</a>
    </nav>
    <p class="muted">{{ __('Guess first, then flip the card to see the answer.') }}</p>
@endif

@if($type==='notice')
    <div class="notice-list" id="library-results">
        @php($prevDate=null)
        @forelse($items as $item)
            @php($date=$item->displayDate()->copy()->timezone('Asia/Kathmandu')->format('d M Y'))
            @if($date!==$prevDate)<h2 class="notice-date-group">{{ $item->originalPublishedAt() ? __('Originally published') : ($item->publish_at ? __('Published') : __('Added')) }} · {{ $date }}</h2>@php($prevDate=$date)@endif
            <a class="notice-list-row" href="{{ route('learn.detail',[$type,$item->id]) }}">
                <h3 class="notice-list-title">{{ \App\Support\LearnerContent::text($item,$field) }}</h3>
                <span class="notice-list-snippet">{{ \Illuminate\Support\Str::limit(strip_tags(\App\Support\LearnerContent::text($item,'description')),140) }}</span>
                @if($item->transport_office || $item->district)<span class="notice-list-snippet">{{ collect([$item->transport_office, $item->district])->filter()->implode(' · ') }}</span>@endif
                @include('learner.notice-dates', ['item' => $item, 'compact' => true])
            </a>
        @empty
            <div class="empty">{{ __('No resources found. Try another search or visit again soon.') }}</div>
        @endforelse
    </div>
@elseif(in_array($type,['traffic-sign','vision-test']) && request('mode')==='flip')
    <div class="flip-grid" id="library-results">
        @forelse($items as $item)
            <article class="flip-card"><div class="flip-card-inner">
                <div class="card flip-face flip-front">
                    @if($media=$item->getFirstMedia())
                        <img src="{{ $media->getUrl() }}" alt="{{ $type==='vision-test'?__('Vision practice plate :number',['number'=>$loop->iteration]):__('Traffic sign :number to identify',['number'=>$loop->iteration]) }}" loading="lazy">
                    @else
                        <span>{{ __('Image unavailable') }}</span>
                    @endif
                    <button type="button" class="button small" data-flip-card aria-pressed="false" aria-label="{{ __('Flip card :number to see the answer',['number'=>$loop->iteration]) }}">{{ __('Flip to see the answer') }}</button>
                </div>
                <div class="card flip-face flip-back">
                    <h2 class="card-title">{{ $type==='vision-test' ? $item->testNumber : \App\Support\LearnerContent::text($item,$field) }}</h2>
                    @if($type!=='vision-test')
                        <p>{{ \Illuminate\Support\Str::limit(strip_tags(\App\Support\LearnerContent::text($item,'description')),220) }}</p>
                    @endif
                    <button type="button" class="button small secondary" data-flip-card aria-pressed="false" aria-label="{{ __('Flip card :number back',['number'=>$loop->iteration]) }}">{{ __('Flip back') }}</button>
                </div>
            </div></article>
        @empty
            <div class="empty">{{ __('No resources found. Try another search or visit again soon.') }}</div>
        @endforelse
    </div>
    <script src="{{ asset('js/flip-cards.js').'?v='.filemtime(public_path('js/flip-cards.js')) }}" defer></script>
@else
    <div class="grid" id="library-results">
        @forelse($items as $item)
            @if($type==='vision-test')
                <article class="card">
            @else
                <a class="card" href="{{ route('learn.detail',[$type,$item->id]) }}">
            @endif
            @if(in_array($type,['traffic-sign','vision-test','tutorial']))
                <div class="thumbnail">
                    @if($type==='tutorial')
                        @if($thumb=$item->thumbnailUrl())
                            <img src="{{ $thumb }}" alt="{{ \App\Support\LearnerContent::text($item,$field) }}" loading="lazy">
                        @else
                            <span>{{ __('No thumbnail') }}</span>
                        @endif
                    @elseif($media=$item->getFirstMedia())
                        <img src="{{ $media->getUrl() }}" alt="{{ $type==='vision-test'?__('Vision practice plate'):\App\Support\LearnerContent::text($item,$field) }}" loading="lazy">
                    @else
                        <span>{{ __('Image unavailable') }}</span>
                    @endif
                </div>
            @endif
            <span class="badge">{{ __($item->language ?? $title) }}</span>
            <h2 class="card-title">{{ $type==='vision-test' ? __('Vision exercise :number',['number'=>$loop->iteration]) : \App\Support\LearnerContent::text($item,$field) }}</h2>
            @if($type==='vision-test')
                <details><summary>{{ __('Reveal the number') }}</summary><p class="answer-number">{{ $item->testNumber }}</p></details>
                <p class="muted">{{ __('This is a learning exercise, not a medical assessment.') }}</p>
                </article>
            @else
                <p>{{ \Illuminate\Support\Str::limit(strip_tags(\App\Support\LearnerContent::text($item,'description')),140) }}</p>
                <span class="text-link">{{ __('Explore →') }}</span>
                </a>
            @endif
        @empty
            <div class="empty">{{ __('No resources found. Try another search or visit again soon.') }}</div>
        @endforelse
    </div>
@endif

@include('learner.directory-pagination', ['page' => $items, 'anchor' => 'library-results'])
@if(!empty($lastSynced))<p class="muted">{{ __('Notices last synced :date (Nepal time).', ['date' => \Illuminate\Support\Carbon::parse($lastSynced)->timezone('Asia/Kathmandu')->format('d M Y, H:i')]) }}</p>@endif
@endsection
