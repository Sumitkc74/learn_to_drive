@extends('learner.layout')
@section('title',__('School reports'))
@section('content')
<div class="page-heading">
    @include('school.breadcrumbs', ['pageTitle' => __('School reports')])
    <h1>{{ __('School reports') }}</h1>
</div>
<p>{{ __('Exam dates, class dates and lesson dates determine activity totals. Payment totals use the date paid and current status. Enrolment fees owed are recorded in the selected period; the current snapshot ignores the period.') }}</p>
<form method="get" class="card stack"><label>{{ __('From') }}<input name="from" type="date" value="{{ $from }}" required></label><label>{{ __('To') }}<input name="to" type="date" value="{{ $to }}" required></label><button class="button small">{{ __('Apply') }}</button></form>
<div class="actions"><a class="button secondary" href="{{ route('learn.school.report',[$school->id,'from'=>$from,'to'=>$to,'format'=>'csv']) }}">{{ __('Export CSV') }}</a></div>
<div class="grid">@foreach($metrics as $label=>$value)<section class="card"><h2>{{ __($label) }}</h2><p>{{ $value }}</p></section>@endforeach</div>
@endsection
