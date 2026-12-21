<svg class="learner-icon" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
@switch($icon)
    @case('check')<path d="m5 12 4 4L19 6"/>@break
    @case('bell')<path d="M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.7 21a2 2 0 0 1-3.4 0"/>@break
    @case('close')<path d="m6 6 12 12M6 18 18 6"/>@break
    @case('dot')<circle cx="12" cy="12" r="2" fill="currentColor" stroke="none"/>@break
    @case('document')<rect x="5" y="3" width="14" height="18" rx="3"/><path d="M9 9h6m-6 4h4"/>@break
    @case('bookmark')<path d="M6 4h12v17l-6-4-6 4z"/>@break
    @case('share')<circle cx="6" cy="12" r="2"/><circle cx="18" cy="5" r="2"/><circle cx="18" cy="19" r="2"/><path d="m8 11 8-5m-8 7 8 5"/>@break
    @case('phone')<path d="M5 4h4l2 5-2.5 1.5a12 12 0 0 0 5 5L15 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 6a2 2 0 0 1 2-2"/>@break
    @case('car')<path d="m5 9 2-5h10l2 5M5 18v2m14-2v2M3 12l2-3h14l2 3v6H3zM7 14h2m6 0h2"/>@break
    @default<path d="M6 18 18 6M6 6h12v12"/>
@endswitch
</svg>
