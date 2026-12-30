@extends('learner.layout')
@section('title',__('Learning library'))
@section('description', __('Traffic signs, question banks, tutorials, vision practice, and notices for Nepal’s driving licence exam.'))
@section('content')
<div class="page-heading"><p class="eyebrow">{{ __('LEARN AT YOUR OWN PACE') }}</p><h1>{{ __('Learning library') }}</h1><p class="lead">{{ __('Choose what you want to learn. Each collection brings its resources together in one place.') }}</p></div>
<form class="filters" method="get" action="{{ route('learn.library.search') }}"><label>{{ __('Search all resources') }}<input name="q" maxlength="100" placeholder="{{ __('Search signs, tutorials, notices…') }}"></label><button class="button">{{ __('Search') }}</button></form>
<div class="grid">@foreach(\App\Http\Controllers\Learner\LibraryController::TYPES as $type=>$info)
@continue($type==='notice')
<a class="card resource-card" href="{{ route('learn.library',$type) }}"><span class="card-number">@include('learner.icon',['icon'=>['traffic-sign'=>'car','question-bank'=>'document','exam-information'=>'document','tutorial'=>'bookmark','vision-test'=>'check'][$type] ?? 'document']) <span aria-hidden="true">@include('learner.icon',['icon'=>'arrow'])</span></span><h2>{{ __($info[1]) }}</h2><p>{{ __($info[3]) }}</p><span class="badge">{{ number_format($info[0]::count()) }} {{ __('resources') }}</span></a>
@endforeach</div>
<div class="grid">
<a class="card resource-card" href="{{ route('learn.licence-journey') }}"><h2>{{ __('Licence journey checklist') }}</h2><p>{{ __('Online application, written exam, trial and card collection, step by step with official sources.') }}</p></a>
<a class="card resource-card" href="{{ route('learn.trial-prep') }}"><h2>{{ __('Trial preparation') }}</h2><p>{{ __('Illustrative trial-course diagram, common mistakes and where to find trial videos.') }}</p></a>
</div>
<section class="card"><h2>{{ __('Download the offline study pack') }}</h2><p>{{ __('All practice questions, traffic signs and notices in one file. It works without internet after downloading.') }}</p><p><a class="button" href="{{ route('learn.offline-pack') }}">{{ __('Download offline pack (HTML)') }}</a></p></section>
@endsection
