@extends('learner.layout')
@section('title',__('Search resources'))
@section('description', __('Search traffic signs, question banks, tutorials and notices.'))
@section('content')
<div class="page-heading"><nav class="breadcrumbs" aria-label="{{ __('Breadcrumb') }}"><a href="{{ route('learn.home') }}">{{ __('Home') }}</a> <span aria-hidden="true">›</span> <a href="{{ route('learn.library.home') }}">{{ __('Learning library') }}</a> <span aria-hidden="true">›</span> <span aria-current="page">{{ __('Search') }}</span></nav>
<h1>{{ __('Search resources') }}</h1></div>
<form class="filters" method="get" action="{{ route('learn.library.search') }}"><label>{{ __('Search all resources') }}<input name="q" value="{{ $q }}" maxlength="100" placeholder="{{ __('Search signs, tutorials, notices…') }}"></label><button class="button">{{ __('Search') }}</button></form>
@if($q === '')
<p class="muted">{{ __('Type a word to search every collection at once.') }}</p>
@elseif(empty($groups))
<div class="empty"><h2>{{ __('No resources matched.') }}</h2><p>{{ __('Try a shorter word, or browse a collection instead.') }}</p><a href="{{ route('learn.library.home') }}">{{ __('← Learning library') }}</a></div>
@else
@foreach($groups as $type => $group)
<section class="section"><h2>{{ __($group['title']) }}</h2>
@foreach($group['items'] as $item)
<a class="notice-row" href="{{ route('learn.detail',[$type,$item->id]) }}"><strong>{{ \App\Support\LearnerContent::text($item,$group['field']) }}</strong><span aria-hidden="true">→</span></a>
@endforeach
<p><a href="{{ route('learn.library',[$type,'q'=>$q]) }}">{{ __('See all in :collection →',['collection'=>__($group['title'])]) }}</a></p></section>
@endforeach
@endif
@endsection
