{{-- Original government publication date vs the date the notice was
     imported here, labelled separately so the two are never confused.
     Expects $item (a Notice); $compact trims it to one line for lists. --}}
@php($originalDate = $item->originalPublishedAt())
@php($importedDate = $item->importedAt())
@if($originalDate || $importedDate)
    @if($compact ?? false)
        <span class="notice-list-dates">
            @if($originalDate){{ __('Originally published by the government on :date', ['date' => $originalDate->copy()->timezone('Asia/Kathmandu')->format('j M Y')]) }}@endif
            @if($originalDate && $importedDate) &middot; @endif
            @if($importedDate){{ __('Imported to Learn to Drive on :date', ['date' => $importedDate->copy()->timezone('Asia/Kathmandu')->format('j M Y')]) }}@endif
        </span>
    @else
        <dl class="notice-metadata">
            @if($originalDate)<dt>{{ __('Originally published by the government') }}</dt><dd><time datetime="{{ $originalDate->toDateString() }}">{{ $originalDate->copy()->timezone('Asia/Kathmandu')->format('j M Y') }}</time></dd>@endif
            @if($importedDate)<dt>{{ __('Imported to Learn to Drive') }}</dt><dd><time datetime="{{ $importedDate->toDateString() }}">{{ $importedDate->copy()->timezone('Asia/Kathmandu')->format('j M Y') }}</time></dd>@endif
        </dl>
    @endif
@endif
