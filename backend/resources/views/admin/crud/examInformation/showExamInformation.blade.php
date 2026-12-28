@extends('admin.layout.master')

@section('title', 'Exam Information')

@section('content')

    <div class="ltd-page-header">
        <div>
            <span class="ltd-page-header__eyebrow">Admin Panel</span>
            <h1>Exam Information</h1>
        </div>
    </div>

    <div class="ltd-panel">
        <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
            <h2 class="ltd-panel__title mb-0">Exam Information</h2>
            <a href="{{ URL::to('/admin/add-exam-information/') }}" class="btn btn-sm btn-success">
                <i class="nav-icon fas fa-plus"></i> Add Exam Information
            </a>
        </div>

        @include('admin.crud.partials.table-controls', [
            'items' => $examInformation,
            'filters' => ['language' => ['label' => 'Language category', 'options' => ['English' => 'English', 'Nepali' => 'Nepali']]],
            'sortOptions' => ['created_at' => 'Date added', 'name' => 'Title', 'id' => 'ID'],
        ])

        @include('admin.crud.partials.bulk-delete', [
            'action' => route('bulkDeleteExamInformation'),
            'confirm' => __('Delete the selected exam information? This cannot be undone.'),
        ])

        <div class="table-responsive" tabindex="0" role="region" aria-label="Exam information table">
            <table class="table table-hover align-middle ltd-list-table">
                <thead>
                <tr>
                    <th scope="col"><input type="checkbox" class="bulk-delete-select-all" aria-label="{{ __('Select all on this page') }}"></th>
                    <th scope="col">ID</th>
                    <th scope="col">Exam Information</th>
                    <th scope="col">Language</th>
                    <th scope="col">PDF</th>
                    <th scope="col">Added by</th>
                    <th scope="col">Action</th>
                </tr>
                </thead>
                <tbody>
                    @forelse ($examInformation as $row)
                    <tr>
                        <td class="ltd-col-narrow"><input type="checkbox" name="ids[]" value="{{ $row->id }}" form="bulk-delete-form" class="bulk-delete-row" aria-label="Select exam information {{ $row->name }}"></td>
                        <td class="ltd-id">{{ $row->id }}</td>
                        <td class="ltd-col-wide">
                            <span class="ltd-lead ltd-clamp-2" title="{{ $row->name }}">{{ $row->name }}</span>
                            @if($row->description)<span class="ltd-sub ltd-clamp-2" title="{{ $row->description }}">{{ $row->description }}</span>@endif
                        </td>
                        <td><span class="badge badge-info">{{ $row->language }}</span></td>
                        <td class="ltd-col-narrow">@if($pdf = $row->pdfMedia())<a href="{{ $pdf->getUrl() }}" target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-outline-primary" aria-label="Open PDF for {{ $row->name }}"><i class="fas fa-file-pdf" aria-hidden="true"></i> PDF</a>@else<span class="text-muted small">{{ __('PDF unavailable') }}</span>@endif</td>
                        <td>@include('admin.crud.partials.creator', ['record' => $row])</td>
                        <td>
                            <div class="ltd-actions">
                                <a href="{{ URL::to('/admin/edit-exam-information/'.$row->id) }}" class="btn btn-sm btn-info" aria-label="Edit exam information {{ $row->name }}"><i class="nav-icon fas fa-edit" aria-hidden="true"></i> Edit</a>
                                <form action="{{ route('deleteExamInformation', $row->id) }}" method="POST" class="d-inline">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn btn-sm btn-danger" aria-label="Delete exam information {{ $row->name }}" data-confirm="Delete this exam information?"><i class="nav-icon fas fa-trash" aria-hidden="true"></i> Delete</button>
                                </form>
                            </div>
                        </td>
                    </tr>
                    @empty<tr><td colspan="7" class="text-muted text-center">No exam information matches. Add one or adjust your filters.</td></tr>@endforelse
                </tbody>
            </table>
        </div>
        @include('admin.crud.partials.table-pagination', ['items' => $examInformation])
    </div>
@endsection
