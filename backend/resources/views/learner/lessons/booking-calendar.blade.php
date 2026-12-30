{{-- Month calendar for choosing a booking day (data: DrivingLessonController::bookingCalendar).
     Available/full days link to this page filtered to that Nepal date, so the
     course list below shows the day's times and the existing booking form is
     unchanged; a full day opens the waitlist view. Past and empty days are
     shown but never linked. Arrow keys move between day links via
     public/js/booking-calendar.js; without JS every day is a plain link. --}}
@php($cal = $calendar)
@php($monthLabel = $cal['month']->copy()->locale(app()->getLocale())->translatedFormat('F Y'))
@php($bsRange = collect([$cal['days'][0]['bsLabel'] ?? null, $cal['days'][count($cal['days']) - 1]['bsLabel'] ?? null])->filter()->unique()->implode(' – '))
<section class="card booking-calendar" aria-labelledby="booking-calendar-month">
    <div class="booking-calendar-head">
        @if($cal['prevMonth'])
        <a class="directory-pill booking-calendar-nav" href="{{ request()->fullUrlWithQuery(['month' => $cal['prevMonth'], 'date' => null, 'page' => null]) }}" aria-label="{{ __('Previous month') }}">&#8592;</a>
        @else
        <span class="directory-pill booking-calendar-nav is-disabled" aria-hidden="true">&#8592;</span>
        @endif
        <h2 id="booking-calendar-month">{{ $monthLabel }}@if($bsRange !== '') <small class="booking-calendar-bs">{{ $bsRange }}</small>@endif</h2>
        <a class="directory-pill booking-calendar-nav" href="{{ request()->fullUrlWithQuery(['month' => $cal['nextMonth'], 'date' => null, 'page' => null]) }}" aria-label="{{ __('Next month') }}">&#8594;</a>
    </div>
    <p class="booking-calendar-hint">{{ __('Choose a day to see its course times.') }}</p>
    <ul class="booking-calendar-legend">
        <li><span class="booking-calendar-swatch is-available" aria-hidden="true"></span>{{ __('Available') }}</li>
        <li><span class="booking-calendar-swatch is-full" aria-hidden="true"></span>{{ __('Full') }}</li>
        <li><span class="booking-calendar-swatch is-unavailable" aria-hidden="true"></span>{{ __('No courses') }}</li>
    </ul>
    <table class="booking-calendar-grid">
        <caption class="booking-calendar-caption">{{ $monthLabel }}</caption>
        <thead><tr>
            @for($weekday = 0; $weekday < 7; $weekday++)
            @php($weekdayDate = \Carbon\Carbon::create(2026, 12, 13 + $weekday, 0, 0, 0, 'Asia/Kathmandu'))
            <th scope="col"><abbr title="{{ $weekdayDate->copy()->locale(app()->getLocale())->translatedFormat('l') }}">{{ $weekdayDate->copy()->locale(app()->getLocale())->translatedFormat('D') }}</abbr></th>
            @endfor
        </tr></thead>
        <tbody>
        @foreach(array_chunk(array_merge(array_fill(0, $cal['leadingBlanks'], null), $cal['days']), 7) as $week)
        <tr>
            @foreach(array_pad($week, 7, null) as $day)
            <td>
            @if($day)
                @php($bsDay = $day['bsDay'] === null ? null : (app()->getLocale() === 'ne' ? strtr((string) $day['bsDay'], ['0' => '०', '1' => '१', '2' => '२', '3' => '३', '4' => '४', '5' => '५', '6' => '६', '7' => '७', '8' => '८', '9' => '९']) : (string) $day['bsDay']))
                @php($dayLabel = $day['date']->copy()->locale(app()->getLocale())->translatedFormat('l, j F Y').($day['bsLabel'] ? ' · '.$day['bsLabel'] : ''))
                @if($day['status'] === 'available' || $day['status'] === 'full')
                <a class="booking-calendar-day is-{{ $day['status'] }}{{ $cal['selected'] === $day['key'] ? ' is-selected' : '' }}{{ $cal['today'] === $day['key'] ? ' is-today' : '' }}"
                   data-date="{{ $day['key'] }}" data-status="{{ $day['status'] }}"
                   href="{{ request()->fullUrlWithQuery(['date' => $day['key'], 'month' => $cal['month']->format('Y-m'), 'availability' => $day['status'] === 'full' ? 'booked' : 'available', 'page' => null]) }}#lesson-results"
                   @if($cal['selected'] === $day['key']) aria-current="date" @endif
                   aria-label="{{ $day['status'] === 'available'
                       ? trans_choice('{1} :date: 1 course available|[2,*] :date: :count courses available', $day['available'], ['date' => $dayLabel, 'count' => $day['available']])
                       : __(':date: all courses are full. See waitlist options.', ['date' => $dayLabel]) }}">
                    <span class="booking-calendar-num">{{ $day['date']->day }}</span>
                    @if($bsDay !== null)<span class="booking-calendar-bsday">{{ $bsDay }}</span>@endif
                    @if($day['status'] === 'available')<span class="booking-calendar-count" aria-hidden="true">{{ $day['available'] }}</span>@endif
                </a>
                @else
                <span class="booking-calendar-day is-{{ $day['status'] }}{{ $cal['today'] === $day['key'] ? ' is-today' : '' }}" data-date="{{ $day['key'] }}" data-status="{{ $day['status'] }}" aria-disabled="true">
                    <span class="booking-calendar-num">{{ $day['date']->day }}</span>
                    @if($bsDay !== null)<span class="booking-calendar-bsday">{{ $bsDay }}</span>@endif
                    <span class="booking-calendar-sr">{{ $dayLabel }}: {{ __('No courses') }}</span>
                </span>
                @endif
            @endif
            </td>
            @endforeach
        </tr>
        @endforeach
        </tbody>
    </table>
    @if($cal['selected'])
    <p class="booking-calendar-selected">{{ __('Showing courses on :date', ['date' => \App\Support\NepaliDate::formatBoth(\Carbon\Carbon::parse($cal['selected'], 'Asia/Kathmandu'))]) }}
        <a href="{{ request()->fullUrlWithQuery(['date' => null, 'page' => null]) }}">{{ __('Show all dates') }}</a></p>
    @endif
</section>
<script src="{{ asset('js/booking-calendar.js').'?v='.filemtime(public_path('js/booking-calendar.js')) }}" defer></script>
