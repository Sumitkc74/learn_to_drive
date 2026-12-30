@php($filters = array_filter(['category' => $category ?? null, 'mode' => ($mode ?? 'normal') === 'reverse' ? 'reverse' : null, 'ids' => !empty($ids) && $ids->isNotEmpty() ? $ids->implode(',') : null]))
<article class="card flashcard" data-flashcard-card tabindex="-1">
    <nav class="directory-chips" aria-label="{{ __('Flashcard mode') }}"><a class="directory-pill" data-flashcard-nav href="{{ route('learn.flashcards', array_filter(['category' => $category ?? null, 'ids' => $filters['ids'] ?? null])) }}" @if(($mode ?? 'normal') !== 'reverse') aria-current="page" @endif>{{ __('Sign → meaning') }}</a><a class="directory-pill" data-flashcard-nav href="{{ route('learn.flashcards', array_filter(['category' => $category ?? null, 'ids' => $filters['ids'] ?? null]) + ['mode' => 'reverse']) }}" @if(($mode ?? 'normal') === 'reverse') aria-current="page" @endif>{{ __('Meaning → sign') }}</a></nav>
    <nav class="directory-chips" aria-label="{{ __('Sign category') }}"><a class="directory-pill" data-flashcard-nav href="{{ route('learn.flashcards', array_filter(['mode' => $filters['mode'] ?? null])) }}" @if(empty($category)) aria-current="page" @endif>{{ __('All categories') }}</a>@foreach(['Mandatory','Prohibitory','Warning','Information'] as $cat)<a class="directory-pill" data-flashcard-nav href="{{ route('learn.flashcards', array_filter(['mode' => $filters['mode'] ?? null]) + ['category' => $cat]) }}" @if(($category ?? null) === $cat) aria-current="page" @endif>{{ __($cat) }}</a>@endforeach</nav>
    <span class="badge" data-flashcard-position>{{ __('Card') }} {{ $signs->currentPage() }} / {{ number_format($total) }}</span> <a class="badge" data-flashcard-nav href="{{ route('learn.flashcards', $filters + ['shuffle' => 1]) }}">{{ __('Shuffle') }}</a>
    @if(($mode ?? 'normal') === 'reverse')
    <form method="get" action="{{ route('learn.flashcards') }}" data-reverse-form data-correct-id="{{ $sign->id }}" data-correct-template="{{ __('Correct — this is :name.') }}" data-wrong-template="{{ __('Not quite — the sign for this meaning is :name.') }}">
        <input type="hidden" name="mode" value="reverse">
        <input type="hidden" name="page" value="{{ $signs->currentPage() }}">
        @if(!empty($category))<input type="hidden" name="category" value="{{ $category }}">@endif
        @if(!empty($filters['ids']))<input type="hidden" name="ids" value="{{ $filters['ids'] }}">@endif
        <fieldset class="flashcard-reverse">
            <legend>{{ __('Which sign has this meaning?') }}</legend>
            <p class="prose flashcard-meaning">{{ \App\Support\LearnerContent::text($sign, 'description') }}</p>
            <div class="flashcard-choices">
            @foreach($choices as $option)
                <label @class(['option', 'flashcard-choice', 'correct' => ($choice ?? null) !== null && $option->id === $sign->id, 'incorrect' => ($choice ?? null) === $option->id && $option->id !== $sign->id])>
                    <input type="radio" name="choice" value="{{ $option->id }}" required @checked(($choice ?? null) === $option->id)>
                    <img src="{{ $option->getFirstMedia()->getUrl() }}" alt="" width="120" height="108" loading="lazy">
                    <span>{{ \App\Support\LearnerContent::text($option, 'name') }}</span>
                </label>
            @endforeach
            </div>
            <p data-reverse-feedback role="status" @if(($choice ?? null) === null) hidden @endif>@if(($choice ?? null) !== null){{ $choice === $sign->id ? __('Correct — this is :name.', ['name' => \App\Support\LearnerContent::text($sign, 'name')]) : __('Not quite — the sign for this meaning is :name.', ['name' => \App\Support\LearnerContent::text($sign, 'name')]) }}@endif</p>
            <p><button class="button" type="submit">{{ __('Check the answer') }}</button> <a href="{{ route('learn.detail', ['traffic-sign', $sign->id]) }}">{{ __('View sign details →') }}</a></p>
        </fieldset>
    </form>
    @else
    <img class="flashcard-image" src="{{ $sign->getFirstMedia()->getUrl() }}" alt="{{ $sign->category ? __(':category traffic sign to identify', ['category' => __($sign->category)]) : __('Traffic sign to identify') }}" width="300" height="270" loading="eager" fetchpriority="high">
    <details class="flashcard-answer"><summary>{{ __('Reveal the answer') }}</summary><div><h2>{{ \App\Support\LearnerContent::text($sign, 'name') }}</h2><p class="prose">{{ $sign->description }}</p><a href="{{ route('learn.detail', ['traffic-sign', $sign->id]) }}">{{ __('View sign details →') }}</a></div></details>
    @endif
    <div class="flashcard-mark" data-flashcard-mark="{{ $sign->id }}">
        <button class="button secondary" type="button" data-mark="known" aria-pressed="false">{{ __('I know this') }}</button>
        <button class="button secondary" type="button" data-mark="learning" aria-pressed="false">{{ __('Still learning') }}</button>
        <span class="muted" data-mark-summary role="status" data-known-template="{{ __(':count known') }}" data-learning-template="{{ __(':count still learning') }}" data-due-template="{{ __(':count due for review') }}"></span>
    </div>
    <div class="flashcard-navigation">@if($signs->previousPageUrl())<a class="button secondary" data-flashcard-nav href="{{ $signs->previousPageUrl() }}">{{ __('← Previous') }}</a>@endif @if($signs->nextPageUrl())<a class="button" data-flashcard-nav href="{{ $signs->nextPageUrl() }}">{{ __('Next sign →') }}</a>@else<a class="button" data-flashcard-nav href="{{ route('learn.flashcards', $filters) }}">{{ __('Start again ↻') }}</a>@endif</div>
    @unless($signs->hasMorePages())<p class="muted" data-flashcard-summary>{{ __('You’ve reached the last available card. Revisit any signs you want to remember.') }}</p>@endunless
    <p><a class="button secondary" href="#" data-revise-learning data-flashcard-nav hidden>{{ __('Revise signs I am still learning →') }}</a></p>
</article>
