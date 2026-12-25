{{-- Where this school listing's details came from and when they were
     last checked. Both are nullable: say so plainly instead of
     guessing a source or date. Expects $school. --}}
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
</p>
