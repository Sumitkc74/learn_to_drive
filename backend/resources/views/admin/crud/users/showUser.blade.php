@extends('admin.layout.master')

@section('title', 'Users')

@section('content')

    <div class="ltd-page-header">
        <div>
            <span class="ltd-page-header__eyebrow">Admin Panel</span>
            <h1>Users</h1>
        </div>
    </div>

    <div class="ltd-panel">
        <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
            <h2 class="ltd-panel__title mb-0">App Users</h2>
            @unless(\App\Support\DemoPrivacy::isDemoAdmin())
            <div class="d-flex align-items-center gap-2">
                <a href="{{ URL::to('/admin/add-user/') }}" class="btn btn-sm btn-success">
                    <i class="nav-icon fas fa-plus" aria-hidden="true"></i> Add User
                </a>
            </div>
            @endunless
        </div>

        @include('admin.crud.partials.table-controls', [
            'items' => $users,
            'sortOptions' => \App\Support\DemoPrivacy::isDemoAdmin()
                ? ['created_at' => 'Date added', 'last_login_at' => 'Last login', 'role' => 'Role', 'is_active' => 'Account status', 'id' => 'ID']
                : ['created_at' => 'Date added', 'last_login_at' => 'Last login', 'name' => 'Name', 'email' => 'Email', 'role' => 'Role', 'is_active' => 'Account status', 'id' => 'ID'],
            'filters' => [
                'role' => ['label' => 'Roles', 'options' => ['User' => 'User', 'PremiumUser' => 'Premium User', 'Admin' => 'Admin']],
                'verification' => ['label' => 'Verification', 'options' => ['verified' => 'Email and phone verified', 'email_unverified' => 'Email not verified', 'phone_unverified' => 'Phone not verified']],
                'account_status' => ['label' => 'Account status', 'options' => ['active' => 'Active', 'suspended' => 'Suspended']],
                'joined' => ['label' => 'Joined', 'options' => ['this_month' => 'This month']],
            ],
        ])

        <div class="table-responsive" tabindex="0" role="region" aria-label="Users table">
            <table class="table table-hover align-middle ltd-users-table ltd-table-sticky-actions">
                <caption class="ltd-visually-hidden">App users, with role, account status and actions for each user</caption>
                <colgroup>
                    <col class="ltd-users-table__col-id">
                    <col class="ltd-users-table__col-name">
                    <col class="ltd-users-table__col-email">
                    <col class="ltd-users-table__col-phone">
                    <col class="ltd-users-table__col-role">
                    <col class="ltd-users-table__col-status">
                    <col class="ltd-users-table__col-image">
                    <col class="ltd-users-table__col-added">
                    <col class="ltd-users-table__col-action">
                </colgroup>
                <thead>
                    <tr>
                        <th scope="col">ID</th>
                        <th scope="col">Name</th>
                        <th scope="col">Email</th>
                        <th scope="col">Phone Number</th>
                        <th scope="col">Role</th>
                        <th scope="col">Status</th>
                        <th scope="col">Profile Image</th>
                        <th scope="col">Added by</th>
                        <th scope="col">Action</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($users as $row)
                    <tr>
                        <td class="ltd-users-table__nowrap">{{ $row->id }}</td>
                        <td class="ltd-users-table__wrap">{{ $row->name }}</td>
                        <td class="ltd-users-table__wrap">{{ $row->email }}</td>
                        <td class="ltd-users-table__nowrap">{{ $row->phoneNumber }}</td>
                        <td class="ltd-users-table__nowrap">{{ $row->role }}</td>
                        <td class="ltd-users-table__nowrap"><span class="badge badge-{{ $row->is_active ? 'success' : 'danger' }}">{{ $row->is_active ? 'Active' : 'Suspended' }}</span></td>
                        <td><img src="{{ $row->avatar_url }}" alt="" width="40" height="40" class="ltd-users-table__avatar"></td>
                        <td class="ltd-users-table__wrap">@include('admin.crud.partials.creator', ['record' => $row])</td>
                        <td class="ltd-users-table__actions">
                            <div class="ltd-users-table__action-group">
                            @if($row->canBeManagedBy(auth()->user()))
                                <a href="{{ route('showUser', $row->id) }}" class="btn btn-sm btn-outline-primary" aria-label="View {{ $row->name }}"><i class="nav-icon fas fa-eye" aria-hidden="true"></i> View</a>
                                @unless(\App\Support\DemoPrivacy::isDemoAdmin())
                                <a href="{{ URL::to('/admin/edit-user/'.$row->id) }}" class="btn btn-sm btn-info" aria-label="Edit {{ $row->name }}"><i class="nav-icon fas fa-edit" aria-hidden="true"></i> Edit</a>
                                <form action="{{ route('deleteUser', $row->id) }}" method="POST" class="d-inline">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn btn-sm btn-danger" data-confirm="Delete this user?" aria-label="Delete {{ $row->name }}"><i class="nav-icon fas fa-trash" aria-hidden="true"></i> Delete</button>
                                </form>
                                @endunless
                            @else
                                @if($row->is_seed_admin)
                                    <span class="text-muted small">Managed through Profile Settings</span>
                                @else
                                    <span class="text-muted" aria-label="No actions available">&mdash;</span>
                                @endif
                            @endif
                            </div>
                        </td>
                    </tr>
                    @empty<tr><td colspan="9" class="text-muted text-center">No users match. Adjust your filters.</td></tr>@endforelse
                </tbody>
            </table>
        </div>
        @include('admin.crud.partials.table-pagination', ['items' => $users])
    </div>
@endsection
