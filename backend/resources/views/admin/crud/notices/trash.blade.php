@extends('admin.layout.master')
@section('title', 'Notice Trash')
@section('content')
<div class="ltd-page-header"><div><span class="ltd-page-header__eyebrow">Announcements</span><h1>Notice Trash</h1></div><a href="{{ route('allNotice') }}" class="btn btn-outline-secondary"><i class="fas fa-arrow-left mr-2"></i>Back to Notices</a></div>
<div class="ltd-panel">
    <div class="mb-3"><h2 class="ltd-panel__title mb-1">Deleted Notices</h2><p class="text-muted mb-0">Restore an announcement or permanently remove it. Permanent deletion cannot be undone.</p></div>
    @include('admin.crud.partials.table-controls', ['items' => $notices, 'sortOptions' => ['deleted_at' => 'Date deleted', 'title' => 'English title', 'nepaliTitle' => 'Nepali title', 'status' => 'Previous status', 'id' => 'ID']])
    @if($notices->isEmpty())
        <div class="text-center py-5"><i class="fas fa-trash-restore fa-3x text-muted mb-3"></i><h3 class="h4">Trash is empty</h3><p class="text-muted mb-0">Deleted notices will appear here.</p></div>
    @else
        <div class="table-responsive" tabindex="0" role="region" aria-label="Deleted notices table"><table class="table table-hover align-middle"><thead><tr><th scope="col">English title</th><th scope="col">Nepali title</th><th scope="col">Previous status</th><th scope="col">Deleted</th><th scope="col">Actions</th></tr></thead><tbody>
        @forelse ($notices as $notice)<tr><td>{{ $notice->title }}</td><td>{{ $notice->nepaliTitle }}</td><td><span class="badge badge-secondary">{{ $notice->status }}</span></td><td>{{ \App\Support\NepalTime::format($notice->deleted_at, 'M j, Y g:i A') }}</td><td>
            <form action="{{ route('restoreNotice', $notice->id) }}" method="POST" class="d-inline">@csrf @method('PATCH')<button class="btn btn-sm btn-success" type="submit" aria-label="Restore notice {{ $notice->title }}"><i class="fas fa-trash-restore mr-1" aria-hidden="true"></i>Restore</button></form>
            <form action="{{ route('forceDeleteNotice', $notice->id) }}" method="POST" class="d-inline">@csrf @method('DELETE')<button class="btn btn-sm btn-danger" type="submit" aria-label="Delete notice permanently {{ $notice->title }}" data-confirm="Permanently delete this notice? This cannot be undone."><i class="fas fa-times mr-1" aria-hidden="true"></i>Delete permanently</button></form>
        </td></tr>@empty<tr><td colspan="5" class="text-muted text-center">Trash is empty. Deleted notices will appear here.</td></tr>@endforelse
        </tbody></table></div>@include('admin.crud.partials.table-pagination', ['items' => $notices])
    @endif
</div>
@endsection
