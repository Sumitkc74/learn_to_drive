<dialog class="directory-dialog school-profile school-dialog" id="school-{{ $school->id }}" aria-labelledby="school-title-{{ $school->id }}">
    <header class="directory-toolbar">
        <span class="directory-muted">{{ __('School profile') }}</span>
        <button type="button" class="directory-pill directory-close" data-school-close aria-label="{{ __('Close school profile') }}">@include('learner.icon', ['icon' => 'close'])</button>
    </header>
    <div class="school-profile-body">
        <div class="school-profile-media">
            <h2 id="school-title-{{ $school->id }}">{{ $school->name }}</h2>
            @if($school->address)<p class="directory-muted">{{ $school->address }}</p>@endif
            @php
                $slides = collect();
                if ($logo = $school->logoUrl()) {
                    $slides->push(['url' => $logo, 'video' => false]);
                }
                foreach ($school->getMedia(\App\Support\SchoolMedia::GALLERY_COLLECTION) as $media) {
                    $slides->push(['url' => $media->getUrl(), 'video' => \App\Support\SchoolMedia::isVideo($media)]);
                }
            @endphp
            <div class="school-carousel" data-school-carousel>
                <div class="school-carousel-viewport" @if($slides->count() > 1) tabindex="0" role="group" aria-roledescription="carousel" aria-label="{{ __(':school photos', ['school' => $school->name]) }}" @endif>
                    <div class="school-carousel-track">
                        @forelse($slides as $slide)
                        <div class="school-carousel-slide">
                            @if($slide['video'])
                            <video src="{{ $slide['url'] }}" controls preload="none"></video>
                            @else
                            <img src="{{ $slide['url'] }}" alt="" loading="lazy">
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
        </div>
        <div class="school-profile-details">
            <div class="directory-actions">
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
                <p>{{ __('Enrollment') }}: Rs {{ rtrim(rtrim(number_format($school->effectiveEnrollmentFeePaisa() / 100, 2), '0'), '.') }} · {{ __('Premium access is included while your enrollment is active.') }}</p>
                <div><button class="button small">{{ __($school->isPracticeBooking() ? 'Enroll and simulate payment' : 'Enroll') }}</button></div>
            </form>
            @endif
            @endauth
            <p class="directory-share-status" role="status"></p>
            <section class="school-profile-section">
                @if($school->phone)<p class="school-phone"><a href="tel:{{ preg_replace('/[^+0-9]/', '', $school->phone) }}">{{ $school->phone }}</a> <a class="directory-pill school-call" href="tel:{{ preg_replace('/[^+0-9]/', '', $school->phone) }}" aria-label="{{ __('Call school') }}" title="{{ __('Call school') }}">@include('learner.icon', ['icon' => 'phone'])</a></p>@endif
                @if($school->email)<p><a href="mailto:{{ $school->email }}">{{ $school->email }}</a></p>@endif
                @if(!$school->phone && !$school->email)<p class="directory-muted">{{ __('Contact information is unavailable.') }}</p>@endif
            </section>
            <section class="school-profile-section">
                <h3>{{ __('Instructors') }}</h3>
                @if(!empty($staff) && $staff['instructors']->isNotEmpty())
                <ul class="school-staff-list">
                    @foreach($staff['instructors'] as $instructor)
                    @php $car = $staff['vehicles']->firstWhere('instructor_id', $instructor->id); @endphp
                    <li><strong>{{ $instructor->name }}</strong>@if($car) <span class="directory-muted">· {{ $car->name }}@if($car->transmission) · {{ __($car->transmission) }} @endif</span>@endif</li>
                    @endforeach
                </ul>
                @else
                <p class="directory-muted">{{ __('No instructors listed yet.') }}</p>
                @endif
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
                </div>
            </section>
        </div>
    </div>
</dialog>
