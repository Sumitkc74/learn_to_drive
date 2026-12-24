@extends('learner.layout')
@section('title', \App\Support\LearnerContent::text($item, 'title'))
@section('content')
<section class="directory notice-detail">
    <a class="directory-back" href="{{ route('learn.library', 'notice') }}">&larr; {{ __('All notices') }}</a>
    <article class="notice-reading">
        <div class="directory-toolbar">
            <span class="notice-category">{{ __(\App\Models\Notice::CATEGORIES[$item->category] ?? 'General') }}</span>
            <div class="directory-actions">
                @auth
                    @php($bookmark = \App\Models\LearnerBookmark::where('user_id', auth()->id())->where('content_type', 'notice')->where('content_id', $item->id)->first())
                    <form method="post" action="{{ $bookmark ? route('learn.saved.destroy', $bookmark) : route('learn.saved.store', ['notice', $item->id]) }}">
                        @csrf
                        @if($bookmark) @method('DELETE') @endif
                        <button class="directory-icon-button" aria-label="{{ __($bookmark ? 'Remove from saved' : 'Save notice') }}" aria-pressed="{{ $bookmark ? 'true' : 'false' }}">@include('learner.icon', ['icon' => 'bookmark'])</button>
                    </form>
                @else
                    <a class="directory-icon-button" href="{{ route('learn.login') }}" data-auth-open="signin" aria-label="{{ __('Sign in to save resources') }}">@include('learner.icon', ['icon' => 'bookmark'])</a>
                @endauth
                <button class="directory-icon-button" type="button" data-share-url="{{ route('learn.detail', ['notice', $item->id]) }}" data-copied="{{ __('Link copied') }}" aria-label="{{ __('Share notice') }}">@include('learner.icon', ['icon' => 'share'])</button>
            </div>
        </div>
        <h1>{{ \App\Support\LearnerContent::text($item, 'title') }}</h1>
        @if(app()->getLocale() === 'en' && $item->nepaliTitle)<p class="directory-muted" lang="ne">{{ $item->nepaliTitle }}</p>
        @elseif(app()->getLocale() === 'ne' && $item->nepaliTitle && $item->title)<p class="directory-muted" lang="en">{{ $item->title }}</p>@endif
        @if($item->source_name)
            <p class="notice-source"><span class="directory-icon">@include('learner.icon', ['icon' => 'document'])</span><strong>{{ __('Source: :name', ['name' => $item->source_name]) }}</strong></p>
        @endif
        @if($listed = $item->publish_at ?? $item->created_at)
            <dl class="notice-metadata"><dt>{{ __('Listed on Learn to Drive') }}</dt><dd><time datetime="{{ $listed->toDateString() }}">{{ $listed->format('j M Y') }}</time></dd></dl>
        @endif
        <h2>{{ __('About this notice') }}</h2>
        <div class="prose">{{ \App\Support\LearnerContent::text($item, 'description') }}</div>
        @if(app()->getLocale() === 'en' && $item->nepaliDescription)<div class="prose" lang="ne">{{ $item->nepaliDescription }}</div>
        @elseif(app()->getLocale() === 'ne' && $item->nepaliDescription && $item->description)<div class="prose" lang="en">{{ $item->description }}</div>@endif
        @foreach([$item->link, $item->source_url] as $source)
            @if($source && in_array(strtolower(parse_url($source, PHP_URL_SCHEME) ?? ''), ['http', 'https']) && parse_url($source, PHP_URL_HOST))
                <div class="notice-source-card">
                    <p><strong>{{ __('Original notice') }}</strong><br><span class="directory-muted">{{ parse_url($source, PHP_URL_HOST) }}</span></p>
                    <a class="button" href="{{ $source }}" target="_blank" rel="noopener noreferrer" title="{{ __('Open notice source') }}">{{ __('View official notice') }} &#8599;</a>
                    @if($item->sourceLinkBroken())<p class="directory-muted" role="status">{{ __('This source link may be broken. We last checked it on :date.', ['date' => $item->link_checked_at?->format('j M Y')]) }}</p>@endif
                </div>
                @break
            @endif
        @endforeach
        <p class="directory-share-status" role="status"></p>
        <a class="directory-report" href="{{ route('learn.report', ['notice', $item->id]) }}">{{ __('Report a problem with this resource') }}</a>
    </article>
    @if($related->isNotEmpty())
        <section class="notice-related"><h2>{{ __('Related notices') }}</h2>
            @foreach($related as $notice)
                <a class="notice-list-item" href="{{ route('learn.detail', ['notice', $notice->id]) }}">@include('learner.icon', ['icon' => 'document']) <span>{{ \App\Support\LearnerContent::text($notice, 'title') }}</span><span aria-hidden="true">&#8599;</span></a>
            @endforeach
        </section>
    @endif
</section>
<script src="{{ asset('js/learner-directory.js').'?v='.filemtime(public_path('js/learner-directory.js')) }}" defer></script>
@endsection
