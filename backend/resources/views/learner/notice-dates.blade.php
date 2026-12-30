{{-- Publication date vs the date the notice was imported here,
     labelled separately so the two are never confused. An imported
     notice with no recorded original date says so instead of showing
     its import/publish/created date as a guessed publication date;
     an admin-written announcement shows its own publish date.
     Each date shows AD with the BS (Nepali) date alongside.
     Expects $item (a Notice); $compact trims it to one line for lists. --}}
@php($originalDate = $item->originalPublishedAt())
@php($importedDate = $item->importedAt())
@php($announcementDate = $item->isAnnouncement() ? $item->publish_at : null)
@if($originalDate || $importedDate || $announcementDate || $item->hasUnknownOriginalDate())
    @if($compact ?? false)
        <span class="notice-list-dates">{{ collect([
            $originalDate ? __('Originally published by the government on :date', ['date' => \App\Support\NepaliDate::formatBoth($originalDate)]) : null,
            $item->hasUnknownOriginalDate() ? __('Original publication date unknown') : null,
            $announcementDate ? __('Announcement published on :date', ['date' => \App\Support\NepaliDate::formatBoth($announcementDate)]) : null,
            $importedDate ? __('Imported to Learn to Drive on :date', ['date' => \App\Support\NepaliDate::formatBoth($importedDate)]) : null,
        ])->filter()->implode(' · ') }}</span>
    @else
        <dl class="notice-metadata">
            @if($originalDate)<dt>{{ __('Originally published by the government') }}</dt><dd><time datetime="{{ $originalDate->copy()->timezone('Asia/Kathmandu')->toDateString() }}">{{ \App\Support\NepaliDate::formatBoth($originalDate) }}</time></dd>@endif
            @if($item->hasUnknownOriginalDate())<dt>{{ __('Originally published by the government') }}</dt><dd>{{ __('Original publication date unknown') }}</dd>@endif
            @if($announcementDate)<dt>{{ __('Announcement published') }}</dt><dd><time datetime="{{ $announcementDate->copy()->timezone('Asia/Kathmandu')->toDateString() }}">{{ \App\Support\NepaliDate::formatBoth($announcementDate) }}</time></dd>@endif
            @if($importedDate)<dt>{{ __('Imported to Learn to Drive') }}</dt><dd><time datetime="{{ $importedDate->copy()->timezone('Asia/Kathmandu')->toDateString() }}">{{ \App\Support\NepaliDate::formatBoth($importedDate) }}</time></dd>@endif
        </dl>
    @endif
@endif
