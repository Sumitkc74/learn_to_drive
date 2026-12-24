@extends('learner.layout')
@section('title',__('You are offline'))
@section('content')
<div class="page-heading"><h1>{{ __('You are offline.') }}</h1><p class="lead">{{ __('Check your connection and try again. Pages you already opened may still be available from your browser history.') }}</p>
<div class="actions"><a class="button" href="{{ route('learn.home') }}">{{ __('Go to homepage') }}</a></div>
<section class="card"><h2>{{ __('Download the offline study pack') }}</h2><p>{{ __('All practice questions, traffic signs and notices in one file. It works without internet after downloading.') }}</p>
<p><a class="button" href="{{ route('learn.offline-pack') }}">{{ __('Download offline pack (HTML)') }}</a> <a class="button" href="{{ route('learn.offline-pack.json') }}">{{ __('Download offline pack (JSON)') }}</a></p></section></div>
@endsection
