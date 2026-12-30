<nav class="breadcrumbs" aria-label="{{ __('Breadcrumb') }}">
    <a href="{{ route('learn.school.centre') }}">{{ __('School centre') }}</a>
    <span aria-hidden="true">&rsaquo;</span>
    @isset($pageTitle)
        <a href="{{ route('learn.school.partner', $school->id) }}">{{ $school->name }}</a>
        <span aria-hidden="true">&rsaquo;</span>
        <span aria-current="page">{{ $pageTitle }}</span>
    @else
        <span aria-current="page">{{ $school->name }}</span>
    @endisset
</nav>
