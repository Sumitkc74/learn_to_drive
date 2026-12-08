<dialog class="directory-dialog school-profile" id="school-profile-{{ $school->id }}" aria-labelledby="school-title-{{ $school->id }}">
    <header class="directory-toolbar">
        <span class="directory-muted">{{ __('School profile') }}</span>
        <button type="button" class="directory-pill" data-close-dialog aria-label="{{ __('Close school profile') }}">&times;</button>
    </header>
    <div class="school-photo" aria-hidden="true">@include('learner.icon', ['icon' => 'car'])</div>
    <h2 id="school-title-{{ $school->id }}">{{ $school->name }}</h2>
    @if($school->address)<p class="directory-muted">{{ $school->address }}</p>@endif
    <div class="directory-actions">
        @if($school->phone)
            <a class="directory-pill" href="tel:{{ preg_replace('/[^+0-9]/', '', $school->phone) }}">{{ __('Call school') }}</a>
        @endif
        @if($school->latitude !== null && $school->longitude !== null)
            <a class="directory-pill" href="https://www.openstreetmap.org/directions?to={{ rawurlencode($school->latitude.','.$school->longitude) }}" target="_blank" rel="noopener noreferrer">{{ __('Directions') }} &#8599;</a>
        @endif
        <button class="directory-pill" type="button" data-share-url="{{ route('learn.schools', ['school' => $school->id]) }}" data-copied="{{ __('Link copied') }}">{{ __('Share') }}</button>
    </div>
    <p class="directory-share-status" role="status"></p>
    <nav class="directory-chips" aria-label="{{ __('School profile sections') }}">
        <a class="directory-pill" href="#school-lessons-{{ $school->id }}">{{ __('Lessons') }}</a>
        <a class="directory-pill" href="#school-contact-{{ $school->id }}">{{ __('Contact') }}</a>
    </nav>
    <section id="school-contact-{{ $school->id }}" class="school-profile-section">
        <h3>{{ __('Contact information') }}</h3>
        @if($school->phone)<p><a href="tel:{{ preg_replace('/[^+0-9]/', '', $school->phone) }}">{{ $school->phone }}</a></p>@endif
        @if($school->address)<p>{{ $school->address }}</p>@endif
        @if(!$school->phone && !$school->address)<p class="directory-muted">{{ __('Contact information is unavailable.') }}</p>@endif
    </section>
    <section id="school-lessons-{{ $school->id }}" class="school-profile-section">
        <a class="button" href="{{ route('learn.lessons', ['school' => $school->id]) }}">{{ __('View available lessons') }} &#8599;</a>
    </section>
</dialog>
