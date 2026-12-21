@if($page->hasPages())
    @php($suffix = !empty($anchor) ? '#'.$anchor : '')
    <nav class="directory-pagination" aria-label="{{ __('Directory pages') }}">
        <div>
            @if($page->previousPageUrl())<a class="directory-pill" href="{{ $page->previousPageUrl() }}{{ $suffix }}" rel="prev" aria-label="{{ __('Previous page') }}">&lsaquo;</a>@endif
            @foreach($page->getUrlRange(max(1, min($page->lastPage(), $page->currentPage() - 2)), min($page->lastPage(), $page->currentPage() + 2)) as $number => $url)
                <a class="directory-pill" href="{{ $url }}{{ $suffix }}" @if($number === $page->currentPage()) aria-current="page" @endif>{{ $number }}</a>
            @endforeach
            @if($page->nextPageUrl())<a class="directory-pill" href="{{ $page->nextPageUrl() }}{{ $suffix }}" rel="next" aria-label="{{ __('Next page') }}">&rsaquo;</a>@endif
        </div>
    </nav>
@endif
