@extends('admin.layout.master')

@section('title', 'Notices')

@section('content')

    <div class="ltd-page-header">
        <div>
            <span class="ltd-page-header__eyebrow">Admin Panel</span>
            <h1>Notices</h1>
        </div>
    </div>

    <div class="ltd-panel">
        <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
            <h2 class="ltd-panel__title mb-0">Notices</h2>
            <div><a href="{{ route('noticeExport', ['format' => 'csv']) }}" class="btn btn-sm btn-outline-primary mr-1"><i class="fas fa-file-csv"></i> Download CSV</a><a href="{{ route('noticeExport', ['format' => 'xlsx']) }}" class="btn btn-sm btn-outline-primary mr-2"><i class="fas fa-file-excel"></i> Download Excel</a><a href="{{ route('noticeImport') }}" class="btn btn-sm btn-primary mr-2"><i class="fas fa-file-import"></i> Import from CSV / Excel</a><a href="{{ route('governmentNotices') }}" class="btn btn-sm btn-outline-primary mr-2"><i class="fas fa-landmark"></i> Government Imports</a><a href="{{ route('noticeTrash') }}" class="btn btn-sm btn-outline-secondary mr-2"><i class="fas fa-trash-restore"></i> Trash</a><a href="{{ URL::to('/admin/add-notice/') }}" class="btn btn-sm btn-success">
                <i class="nav-icon fas fa-plus"></i> Add Notice
            </a></div>
        </div>

        <div class="mb-3"><a class="btn btn-sm btn-outline-primary" href="{{ route('allNotice') }}">Current notices</a> <a class="btn btn-sm btn-outline-secondary" href="{{ route('allNotice', ['status' => 'Archived']) }}">Archived notices</a></div>
        <p class="small text-muted">Expired notices are archived daily. Notices without an expiry date are archived {{ config('notices.archive_after_days') }} days after publication. Archived notices remain available here and are hidden from learners.</p>
        @include('admin.crud.partials.table-controls' , [
            'items' => $notices,
            'sortOptions' => ['created_at' => 'Date added', 'title' => 'English title', 'nepaliTitle' => 'Nepali title', 'status' => 'Status', 'publish_at' => 'Publish date', 'expires_at' => 'Expiration', 'id' => 'ID'],
            'filters' => ['status' => ['label' => 'Statuses', 'options' => ['Draft' => 'Draft', 'Published' => 'Published', 'Archived' => 'Archived']]],
        ])

        @include('admin.crud.partials.bulk-delete', [
            'action' => route('bulkDeleteNotices'),
            'confirm' => __('Delete the selected notices? They will be moved to Trash.'),
        ])

        <div class="table-responsive" tabindex="0" role="region" aria-label="Notices table">
            <table class="table table-hover align-middle ltd-list-table">
                <thead>
                <tr>
                    <th scope="col"><input type="checkbox" class="bulk-delete-select-all" aria-label="{{ __('Select all on this page') }}"></th>
                    <th scope="col">ID</th>
                    <th scope="col">Notice</th>
                    <th scope="col">Status</th>
                    <th scope="col">{{ __('Dates') }}</th>
                    <th scope="col">Added by</th>
                    <th scope="col">Action</th>
                </tr>
                </thead>
                <tbody>
                    @forelse ($notices as $row)
                    <tr>
                        <td class="ltd-col-narrow"><input type="checkbox" name="ids[]" value="{{ $row->id }}" form="bulk-delete-form" class="bulk-delete-row" aria-label="Select notice {{ $row->title }}"></td>
                        <td class="ltd-id">{{ $row->id }}</td>
                        <td class="ltd-col-wide">
                            <span class="ltd-lead ltd-clamp-2" title="{{ $row->title }}">{{ $row->title }}</span>
                            @if($row->nepaliTitle)<span class="ltd-sub ltd-clamp-1" title="{{ $row->nepaliTitle }}">{{ $row->nepaliTitle }}</span>@endif
                        </td>
                        <td><span class="badge badge-{{ $row->publication_state === 'Active' ? 'success' : ($row->publication_state === 'Scheduled' ? 'info' : ($row->publication_state === 'Draft' ? 'secondary' : 'dark')) }}">{{ $row->publication_state }}</span></td>
                        <td class="ltd-col-narrow">
                            <span class="d-block small">{{ __('Published') }}: {{ \App\Support\NepalTime::format($row->publish_at, 'M j, Y g:i A') ?? __('Immediately') }}</span>
                            <span class="d-block small text-muted">{{ __('Expires') }}: {{ \App\Support\NepalTime::format($row->expires_at, 'M j, Y g:i A') ?? __('No expiration') }}</span>
                        </td>
                        <td>@include('admin.crud.partials.creator', ['record' => $row])</td>
                        <td>
                            <div class="ltd-actions">
                                <a href="{{ URL::to('/admin/edit-notice/'.$row->id) }}" class="btn btn-sm btn-info" aria-label="Edit notice {{ $row->title }}"><i class="nav-icon fas fa-edit" aria-hidden="true"></i> Edit</a>
                                <form action="{{ route($row->status === 'Archived' ? 'noticeUnarchive' : 'noticeArchive', $row->id) }}" method="POST" class="d-inline">@csrf @method('PATCH')<button class="btn btn-sm btn-outline-secondary" aria-label="{{ $row->status === 'Archived' ? 'Restore notice as draft' : 'Archive notice' }} {{ $row->title }}">{{ $row->status === 'Archived' ? 'Restore as draft' : 'Archive' }}</button></form>
                                <form action="{{ route('deleteNotice' , $row->id) }}" method="POST" class="d-inline">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn btn-sm btn-danger" aria-label="Delete notice {{ $row->title }}" data-confirm="Move this notice to Trash?"><i class="nav-icon fas fa-trash" aria-hidden="true"></i> Delete</button>
                                </form>
                            </div>
                        </td>
                    </tr>
                    @empty<tr><td colspan="7" class="text-muted text-center">No notices match. Add one or adjust your filters.</td></tr>@endforelse
                </tbody>
            </table>
        </div>
        @include('admin.crud.partials.table-pagination', ['items' => $notices])
    </div>
@endsection
