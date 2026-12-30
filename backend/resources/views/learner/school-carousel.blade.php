{{-- One picture at a time: main photo first, then gallery.
     Arrows + dots (chosen dot stretched). Used by the school
     profile dialog and the school detail page; behaviour lives
     in public/js/school-dialog.js ([data-school-carousel]). --}}
@php
    $slides = collect();
    if ($logoMedia = $school->getFirstMedia(\App\Support\SchoolMedia::LOGO_COLLECTION)) {
        $slides->push(\App\Support\SchoolMedia::responsive($logoMedia) + ['video' => false]);
    }
    foreach ($school->getMedia(\App\Support\SchoolMedia::GALLERY_COLLECTION) as $media) {
        $slides->push(\App\Support\SchoolMedia::isVideo($media)
            ? ['url' => $media->getUrl(), 'video' => true]
            : \App\Support\SchoolMedia::responsive($media) + ['video' => false]);
    }
@endphp
<div class="school-carousel" data-school-carousel>
    <div class="school-carousel-viewport" @if($slides->count() > 1) tabindex="0" role="group" aria-roledescription="carousel" aria-label="{{ __(':school photos', ['school' => $school->name]) }}" @endif>
        <div class="school-carousel-track">
            @forelse($slides as $slide)
            <div class="school-carousel-slide" @if(!$loop->first) inert @endif>
                @if($slide['video'])
                <video src="{{ $slide['url'] }}" controls preload="none" aria-label="{{ __('School gallery video') }}"></video>
                @else
                <img src="{{ $slide['src'] }}" @if($slide['srcset'] ?? null) srcset="{{ $slide['srcset'] }}" sizes="(max-width: 640px) 100vw, 1024px" @endif alt="{{ $school->name }} &middot; {{ __('Photo :number', ['number' => $loop->iteration]) }}" width="1024" height="768" decoding="async" @if(($eagerCarousel ?? false) && $loop->first) loading="eager" fetchpriority="high" @else loading="lazy" @endif>
                @endif
            </div>
            @empty
            <div class="school-carousel-slide school-carousel-empty" aria-hidden="true">@include('learner.icon', ['icon' => 'car'])</div>
            @endforelse
        </div>
        @if($slides->count() > 1)
        <button type="button" class="school-carousel-arrow school-carousel-prev" data-carousel-prev aria-label="{{ __('Previous photo') }}"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m14.5 5.5-6 6.5 6 6.5"/></svg></button>
        <button type="button" class="school-carousel-arrow school-carousel-next" data-carousel-next aria-label="{{ __('Next photo') }}"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9.5 5.5 6 6.5-6 6.5"/></svg></button>
        @endif
    </div>
    @if($slides->count() > 1)
    <div class="school-carousel-dots">
        @foreach($slides as $i => $slide)
        <button type="button" class="school-carousel-dot{{ $i === 0 ? ' is-active' : '' }}" data-carousel-dot="{{ $i }}" aria-label="{{ __('Photo :number', ['number' => $i + 1]) }}" @if($i === 0) aria-current="true" @endif></button>
        @endforeach
    </div>
    @endif
</div>
