{{-- Where this school listing's details came from and when they were
     last checked. Both are nullable: say so plainly instead of
     guessing a source or date. Expects $school. --}}
<p class="school-listing-badges">
    @if($school->isPartner())
    <span class="badge">{{ __('Partner school') }}</span> <span class="directory-muted">{{ __('Staff from this school manage this page.') }}</span>
    @else
    <span class="badge">{{ __('Listed school') }}</span> <span class="directory-muted">{{ __('Directory listing only. The school has not claimed this page, so details may be out of date.') }}</span>
    @endif
    @if($school->verificationState() === 'verified')
    <span class="badge">{{ __('Details checked') }}</span>
    @elseif($school->verificationState() === 'stale')
    <span class="badge">{{ __('Check is out of date') }}</span> <span class="directory-muted">{{ __('Re-check overdue: details were last checked a while ago. This listing stays visible, flagged as out of date, until it is re-checked.') }}</span>
    @else
    <span class="badge">{{ __('Not checked yet') }}</span>
    @endif
</p>
<p class="directory-muted school-source">
    @if($school->source_name)
        {{ __('Listing source: :name', ['name' => $school->source_name]) }}@if($school->source_url && in_array(strtolower(parse_url($school->source_url, PHP_URL_SCHEME) ?? ''), ['http', 'https'])) (<a href="{{ $school->source_url }}" target="_blank" rel="noopener noreferrer">{{ __('Open source') }} &#8599;</a>)@endif
    @else
        {{ __('Listing source not recorded yet.') }}
    @endif
    &middot;
    @if($school->last_verified_at)
        {{ __('Last verified on :date', ['date' => $school->last_verified_at->copy()->timezone('Asia/Kathmandu')->format('j M Y')]) }}
    @else
        {{ __('Last verified date not recorded yet.') }}
    @endif
    @if($school->nextReverificationDue())
    &middot; {{ __('Next re-check due :date', ['date' => $school->nextReverificationDue()->timezone('Asia/Kathmandu')->format('j M Y')]) }}
    @endif
</p>
