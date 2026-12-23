@extends('learner.layout')
@section('title',__('You are offline'))
@section('content')
<div class="page-heading"><h1>{{ __('You are offline.') }}</h1><p class="lead">{{ __('Check your connection and try again. Pages you already opened may still be available from your browser history.') }}</p>
<div class="actions"><a class="button" href="{{ route('learn.home') }}">{{ __('Go to homepage') }}</a></div></div>
@endsection
