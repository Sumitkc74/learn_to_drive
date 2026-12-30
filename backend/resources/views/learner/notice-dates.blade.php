{{-- Original government publication date vs the date the notice was
     imported here, labelled separately so the two are never confused.
     Each date shows AD with the BS (Nepali) date alongside.
     Expects $item (a Notice); $compact trims it to one line for lists. --}}
@php($originalDate = $item->originalPublishedAt())
@php($importedDate = $item->importedAt())
@if($originalDate || $importedDate)
    @if($compact ?? false)
        <span class="notice-list-dates">
            @if($originalDate){{ __('Originally published by the government on :date', ['date' => \App\Support\NepaliDate::formatBoth($originalDate)]) }}@endif
            @if($originalDate && $importedDate) &middot; @endif
            @if($importedDate){{ __('Imported to Learn to Drive on :date', ['date' => \App\Support\NepaliDate::formatBoth($importedDate)]) }}@endif
        </span>
    @else
        <dl class="notice-metadata">
            @if($originalDate)<dt>{{ __('Originally published by the government') }}</dt><dd><time datetime="{{ $originalDate->copy()->timezone('Asia/Kathmandu')->toDateString() }}">{{ \App\Support\NepaliDate::formatBoth($originalDate) }}</time></dd>@endif
            @if($importedDate)<dt>{{ __('Imported to Learn to Drive') }}</dt><dd><time datetime="{{ $importedDate->copy()->timezone('Asia/Kathmandu')->toDateString() }}">{{ \App\Support\NepaliDate::formatBoth($importedDate) }}</time></dd>@endif
        </dl>
    @endif
@endif
