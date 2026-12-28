@extends('admin.layout.master')
@section('title', 'Audit Log')
@section('content')
<div class="ltd-page-header"><div><span class="ltd-page-header__eyebrow">System Administration</span><h1>Audit Log</h1></div></div>
<div class="ltd-panel">
    <div class="mb-3"><h2 class="ltd-panel__title mb-1">Administrative Activity</h2><p class="text-muted mb-0">A read-only history of important user and question changes.</p></div>
    @include('admin.crud.partials.table-controls', [
        'items' => $logs,
        'sortOptions' => \App\Support\DemoPrivacy::isDemoAdmin()
            ? ['created_at' => 'Date', 'event' => 'Action', 'subject_type' => 'Resource', 'id' => 'ID']
            : ['created_at' => 'Date', 'event' => 'Action', 'subject_type' => 'Resource', 'subject_label' => 'Item', 'id' => 'ID'],
        'filters' => [
            'event' => ['label' => 'Actions', 'options' => ['created' => 'Created', 'updated' => 'Updated', 'deleted' => 'Deleted', 'restored' => 'Restored', 'permanently_deleted' => 'Permanently deleted']],
            'subject_type' => ['label' => 'Resources', 'options' => ['User' => 'Users', 'Question' => 'Questions', 'Notice' => 'Notices', 'GovernmentNoticeImport' => 'Government imports', 'AppSetting' => 'Settings']],
        ],
    ])
    @if($logs->isEmpty())
        <div class="text-center py-5"><i class="fas fa-history fa-3x text-muted mb-3"></i><h3 class="h4">No activity recorded</h3><p class="text-muted mb-0">New user and question changes will appear here.</p></div>
    @else
        <div class="table-responsive" tabindex="0" role="region" aria-label="Audit log table"><table class="table table-hover align-middle"><thead><tr><th scope="col">Date</th><th scope="col">Administrator</th><th scope="col">Action</th><th scope="col">Resource</th><th scope="col">Item</th><th scope="col">Changes</th></tr></thead><tbody>
        @foreach($logs as $log)<tr>
            <td>{{ \App\Support\NepalTime::format($log->created_at, 'M j, Y g:i A') }}</td><td>{{ $log->actor?->name ?? 'System' }}</td>
            <td><span class="badge badge-{{ $log->event === 'created' || $log->event === 'restored' ? 'success' : ($log->event === 'updated' ? 'info' : 'danger') }}">{{ str_replace('_', ' ', ucfirst($log->event)) }}</span></td>
            <td>{{ $log->subject_type }}</td><td>{{ $log->subject_label ?? '#'.$log->subject_id }}</td>
            <td>@if($log->event === 'updated')<small>{{ implode(', ', array_keys($log->new_values ?? [])) ?: 'No field changes' }}</small>@else<span class="text-muted">—</span>@endif</td>
        </tr>@endforeach
        </tbody></table></div>
        @include('admin.crud.partials.table-pagination', ['items' => $logs])
    @endif
</div>
@endsection
