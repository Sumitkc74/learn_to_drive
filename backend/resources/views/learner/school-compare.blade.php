@extends('learner.layout')
@section('title',__('Compare schools'))
@section('description', __('Compare driving schools side by side: sourced location and contact details.'))
@section('content')
<div class="page-heading"><nav class="breadcrumbs" aria-label="{{ __('Breadcrumb') }}"><a href="{{ route('learn.home') }}">{{ __('Home') }}</a> <span aria-hidden="true">›</span> <a href="{{ route('learn.schools') }}">{{ __('Find your driving school.') }}</a> <span aria-hidden="true">›</span> <span aria-current="page">{{ __('Compare') }}</span></nav>
<h1>{{ __('Compare schools') }}</h1></div>
@if($schools->count() < 2)
<div class="empty"><h2>{{ __('Pick at least two schools.') }}</h2><p>{{ __('Tick Compare on up to three schools, then press Compare selected.') }}</p><a class="button" href="{{ route('learn.schools') }}">{{ __('Find your driving school.') }}</a></div>
@else
@foreach($schools as $school)@if($staff[$school->id]['sample_data']['sample_data_label'] ?? null)<p class="directory-muted">{{ $school->name }}: {{ $staff[$school->id]['sample_data']['sample_data_label'] }}</p>@endif
@endforeach
<div class="compare-wrap" tabindex="0" role="region" aria-label="{{ __('School comparison table') }}"><table class="compare-table"><caption class="directory-muted">{{ __('Comparing :count schools', ['count' => $schools->count()]) }}</caption>
<thead><tr><th scope="col"></th>@foreach($schools as $school)<th scope="col"><a href="{{ route('learn.schools.show',$school->id) }}">{{ $school->name }}</a></th>@endforeach</tr></thead>
<tbody>
<tr><th scope="row">{{ __('Listing') }}</th>@foreach($schools as $school)<td>{{ $school->isPartner() ? __('Partner school') : __('Listed school') }}@if($school->isPracticeBooking()) · {{ __('Practice bookings (simulated)') }}@endif</td>@endforeach</tr>
<tr><th scope="row">{{ __('Details checked') }}</th>@foreach($schools as $school)<td>@if($school->last_verified_at){{ $school->last_verified_at->copy()->timezone('Asia/Kathmandu')->format('j M Y') }}@if($school->verificationState() === 'stale') ({{ __('out of date') }})@endif @else{{ __('Not checked yet') }}@endif</td>@endforeach</tr>
<tr><th scope="row">{{ __('Listing source') }}</th>@foreach($schools as $school)<td>@if($school->source_name){{ $school->source_name }}@if($school->source_url && in_array(strtolower(parse_url($school->source_url, PHP_URL_SCHEME) ?? ''), ['http','https'])) (<a href="{{ $school->source_url }}" target="_blank" rel="noopener noreferrer">{{ __('Open source') }} &#8599;</a>)@endif @else—@endif</td>@endforeach</tr>
<tr><th scope="row">{{ __('Location') }}</th>@foreach($schools as $school)<td>{{ $school->address ?: '—' }}</td>@endforeach</tr>
<tr><th scope="row">{{ __('Phone') }}</th>@foreach($schools as $school)<td>{{ $school->phone ?: '—' }}</td>@endforeach</tr>
<tr><th scope="row">{{ __('Instructors') }}</th>@foreach($schools as $school)<td>{{ ($staff[$school->id]['instructors'] ?? collect())->count() }}</td>@endforeach</tr>
<tr><th scope="row">{{ __('Cars') }}</th>@foreach($schools as $school)<td>{{ ($staff[$school->id]['vehicles'] ?? collect())->map(fn($v)=>$v->name.' ('.__($v->transmission).')')->join(', ') ?: '—' }}</td>@endforeach</tr>
<tr><th scope="row">{{ __('14-day package') }}</th>@foreach($schools as $school)<td>{{ ($staff[$school->id]['sample_data']['sample_data_visible'] ?? false) && $school->package_14_price_paisa ? 'Rs '.number_format($school->package_14_price_paisa/100) : '—' }}</td>@endforeach</tr>
<tr><th scope="row">{{ __('30-day package') }}</th>@foreach($schools as $school)<td>{{ ($staff[$school->id]['sample_data']['sample_data_visible'] ?? false) && $school->package_30_price_paisa ? 'Rs '.number_format($school->package_30_price_paisa/100) : '—' }}</td>@endforeach</tr>
<tr><th scope="row">{{ __('Upcoming courses') }}</th>@foreach($schools as $school)<td>{{ $upcoming[$school->id] ?? 0 }}</td>@endforeach</tr>
<tr><th scope="row"></th>@foreach($schools as $school)<td><a class="button" href="{{ route('learn.lessons',['school'=>$school->id]) }}">{{ __('View available courses') }}</a></td>@endforeach</tr>
</tbody></table></div>
@endif
@endsection
