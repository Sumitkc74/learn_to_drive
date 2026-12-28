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
                    <i class="nav-icon fas fa-plus"></i> Add User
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

        <div class="table-responsive">
            <table class="table table-hover align-middle">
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
                        <td>{{ $row->id }}</td>
                        <td>{{ $row->name }}</td>
                        <td>{{ $row->email }}</td>
                        <td>{{ $row->phoneNumber }}</td>
                        <td>{{ $row->role }}</td>
                        <td><span class="badge badge-{{ $row->is_active ? 'success' : 'danger' }}">{{ $row->is_active ? 'Active' : 'Suspended' }}</span></td>
                        <td><img src="{{ $row->avatar_url }}" alt="{{ $row->name }} profile photo" width="70" height="70" style="object-fit:cover;border-radius:8px"></td>
                        <td>@include('admin.crud.partials.creator', ['record' => $row])</td>
                        <td>
                            @if($row->canBeManagedBy(auth()->user()))
                                <a href="{{ route('showUser', $row->id) }}" class="btn btn-sm btn-outline-primary"><i class="nav-icon fas fa-eye"></i> View</a>
                                @unless(\App\Support\DemoPrivacy::isDemoAdmin())
                                <a href="{{ URL::to('/admin/edit-user/'.$row->id) }}" class="btn btn-sm btn-info"><i class="nav-icon fas fa-edit"></i> Edit</a>
                                <form action="{{ route('deleteUser', $row->id) }}" method="POST" class="d-inline">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn btn-sm btn-danger" data-confirm="Delete this user?"><i class="nav-icon fas fa-trash"></i> Delete</button>
                                </form>
                                @endunless
                            @else
                                @if($row->is_seed_admin)
                                    <span class="text-muted small">Managed through Profile Settings</span>
                                @else
                                    <span class="text-muted" aria-label="No actions available">&mdash;</span>
                                @endif
                            @endif
                        </td>
                    </tr>
                    @empty<tr><td colspan="9" class="text-muted text-center">No users match. Adjust your filters.</td></tr>@endforelse
                </tbody>
            </table>
        </div>
        @include('admin.crud.partials.table-pagination', ['items' => $users])
    </div>
@endsection
