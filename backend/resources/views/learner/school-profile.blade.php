<dialog class="directory-dialog school-profile school-dialog" id="school-{{ $school->id }}" aria-labelledby="school-title-{{ $school->id }}">
    <header class="directory-toolbar">
        <span class="directory-muted">{{ __('School profile') }}</span>
        <button type="button" class="directory-pill" data-school-close aria-label="{{ __('Close school profile') }}">&times;</button>
    </header>
    <div class="school-profile-body">
        <div class="school-profile-media">
            <div class="school-photo" aria-hidden="true">@if($logo = $school->logoUrl())<img src="{{ $logo }}" alt="" loading="lazy">@else @include('learner.icon', ['icon' => 'car']) @endif</div>
            @if($school->getMedia(\App\Support\SchoolMedia::GALLERY_COLLECTION)->isNotEmpty())
            <div class="school-gallery">
                @foreach($school->getMedia(\App\Support\SchoolMedia::GALLERY_COLLECTION) as $media)
                    @if(\App\Support\SchoolMedia::isVideo($media))
                        <video src="{{ $media->getUrl() }}" controls preload="none"></video>
                    @else
                        <img src="{{ $media->getUrl() }}" alt="" loading="lazy">
                    @endif
                @endforeach
            </div>
            @endif
        </div>
        <div class="school-profile-details">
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
            @auth
            @if(isset($enrollments[$school->id]) && $enrollments[$school->id]->isEnrollmentActive())
            <p><strong>{{ __('Enrolled') }} · {{ __('Active') }}</strong>@if($enrollments[$school->id]->isPracticeBooking()) · {{ __('Practice enrollment') }}@endif — {{ __('Premium access is included while your enrollment is active.') }}</p>
            @elseif(!in_array($school->id, $memberSchoolIds))
            <form method="post" data-submit-once action="{{ route('learn.schools.enroll', $school->id) }}" class="stack">@csrf
                @include('learner.practice-notice', ['school' => $school])
                <p>{{ __('Enrollment fee') }}: {{ __('NPR') }} {{ number_format($school->effectiveEnrollmentFeePaisa() / 100, 2) }}. {{ __('Premium access is included while your enrollment is active.') }}</p>
                <div><button class="button small">{{ __($school->isPracticeBooking() ? 'Enroll and simulate payment' : 'Enroll') }}</button></div>
            </form>
            @endif
            @endauth
            <p class="directory-share-status" role="status"></p>
            <nav class="directory-chips" aria-label="{{ __('School profile sections') }}">
                <a class="directory-pill" href="#school-lessons-{{ $school->id }}">{{ __('Lessons') }}</a>
                <a class="directory-pill" href="#school-contact-{{ $school->id }}">{{ __('Contact') }}</a>
            </nav>
            <section id="school-contact-{{ $school->id }}" class="school-profile-section">
                <h3>{{ __('Contact information') }}</h3>
                @if($school->phone)<p><a href="tel:{{ preg_replace('/[^+0-9]/', '', $school->phone) }}">{{ $school->phone }}</a></p>@endif
                @if($school->address)<p>{{ $school->address }}</p>@endif
                @if($school->email)<p><a href="mailto:{{ $school->email }}">{{ $school->email }}</a></p>@endif
                @if($school->latitude === null || $school->longitude === null)<p class="directory-muted">{{ __('Location not added yet') }}</p>@endif
                @if(!$school->phone && !$school->address && !$school->email)<p class="directory-muted">{{ __('Contact information is unavailable.') }}</p>@endif
            </section>
            <section id="school-lessons-{{ $school->id }}" class="school-profile-section">
                @if(isset($upcomingCourseCount) && $upcomingCourseCount < 1)
                <p class="directory-muted" role="status">{{ __('No upcoming courses at :school right now', ['school' => $school->name]) }}.</p>
                @else
                <a class="button" href="{{ route('learn.lessons', ['school' => $school->id]) }}">{{ __('View available courses') }} &#8599;</a>
                @endif
                <div class="directory-actions">
                    <a class="directory-pill" href="{{ route('learn.schools.show', $school->id) }}">{{ __('Full details') }}</a>
                    <a class="directory-pill" href="{{ route('learn.private-lessons', ['school' => $school->id]) }}">{{ __('Request a private session') }}</a>
                    @if(isset($upcomingCourseCount) && $upcomingCourseCount < 1)
                    <a class="directory-pill" href="{{ route('learn.schools') }}">{{ __('View other schools') }}</a>
                    @endif
                </div>
            </section>
        </div>
    </div>
</dialog>
