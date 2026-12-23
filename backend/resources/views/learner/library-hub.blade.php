@extends('learner.layout')
@section('title',__('Learning library'))
@section('description', __('Traffic signs, question banks, tutorials, vision practice, and notices for Nepal’s driving licence exam.'))
@section('content')
<div class="page-heading"><p class="eyebrow">{{ __('LEARN AT YOUR OWN PACE') }}</p><h1>{{ __('Learning library') }}</h1><p class="lead">{{ __('Choose what you want to learn. Each collection brings its resources together in one place.') }}</p></div>
<form class="filters" method="get" action="{{ route('learn.library.search') }}"><label>{{ __('Search all resources') }}<input name="q" maxlength="100" placeholder="{{ __('Search signs, tutorials, notices…') }}"></label><button class="button">{{ __('Search') }}</button></form>
<div class="grid">@foreach(\App\Http\Controllers\Learner\LibraryController::TYPES as $type=>$info)
@continue($type==='notice')
<a class="card resource-card" href="{{ route('learn.library',$type) }}"><span class="card-number">@include('learner.icon',['icon'=>['traffic-sign'=>'car','question-bank'=>'document','exam-information'=>'document','tutorial'=>'bookmark','vision-test'=>'check'][$type] ?? 'document']) 0{{ $loop->iteration }} <span aria-hidden="true">@include('learner.icon',['icon'=>'arrow'])</span></span><h2>{{ __($info[1]) }}</h2><p>{{ __($info[3]) }}</p><span class="badge">{{ number_format($info[0]::count()) }} {{ __('resources') }}</span></a>
@endforeach</div>
@endsection
