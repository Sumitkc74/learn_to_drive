@extends('admin.layout.master')
@section('title', 'User Details')
@section('content')
<div class="ltd-panel mb-3"><span class="text-muted">Added by</span> @include('admin.crud.partials.creator', ['record' => $user])</div>

<div class="ltd-page-header">
    <div><span class="ltd-page-header__eyebrow">User Management</span><h1>User Details</h1></div>
    <a href="{{ route('allUser') }}" class="btn btn-outline-secondary"><i class="fas fa-arrow-left mr-2"></i>Back to Users</a>
</div>

<div class="ltd-panel mb-4">
    <div class="row align-items-center">
        <div class="col-md-auto text-center mb-3 mb-md-0"><img src="{{ $user->avatar_url }}" alt="{{ $user->name }} profile photo" width="120" height="120" class="rounded-circle" style="object-fit:cover"></div>
        <div class="col-md">
            <div class="d-flex align-items-center flex-wrap mb-2"><h2 class="mb-0 mr-2">{{ $user->name }}</h2><span class="badge badge-primary mr-2">{{ $user->role === 'PremiumUser' ? 'Premium User' : $user->role }}</span><span class="badge badge-{{ $user->is_active ? 'success' : 'danger' }}">{{ $user->is_active ? 'Active' : 'Suspended' }}</span></div>
            <p class="mb-2"><i class="fas fa-envelope mr-2 text-muted"></i>{{ $user->email }} <span class="badge badge-{{ $user->hasVerifiedEmail() ? 'success' : 'warning' }}">{{ $user->hasVerifiedEmail() ? 'Verified' : 'Not verified' }}</span></p>
            <p class="mb-2"><i class="fas fa-phone-alt mr-2 text-muted"></i>{{ $user->phoneNumber }} <span class="badge badge-{{ $user->phone_verified_at ? 'success' : 'warning' }}">{{ $user->phone_verified_at ? 'Verified' : 'Not verified' }}</span></p>
            <p class="mb-1 text-muted">Joined {{ \App\Support\NepalTime::format($user->created_at, 'M j, Y') }}</p><p class="mb-0 text-muted">Last login: {{ \App\Support\NepalTime::format($user->last_login_at, 'M j, Y g:i A') ?? 'Never' }}</p>
        </div>
        @unless(\App\Support\DemoPrivacy::isDemoAdmin())<div class="col-md-auto mt-3 mt-md-0"><a href="{{ route('editUser', $user->id) }}" class="btn btn-primary"><i class="fas fa-edit mr-2"></i>Edit Account</a></div>@endunless
    </div>
</div>

@if(!$user->is_active && $user->suspension_reason)<div class="alert alert-warning"><strong>Suspension reason:</strong> {{ $user->suspension_reason }}</div>@endif

@unless(\App\Support\DemoPrivacy::isDemoAdmin())
<div class="ltd-panel mb-4"><h3 class="ltd-panel__title">Account Controls</h3><div class="d-flex flex-wrap align-items-end ltd-gap">
    @if($user->is_active)<form action="{{ route('suspendUser', $user->id) }}" method="POST" class="d-flex flex-wrap align-items-end ltd-gap-sm">@csrf @method('PATCH')<div><label for="suspension_reason" class="small text-muted">Reason (optional)</label><input id="suspension_reason" name="suspension_reason" maxlength="500" class="form-control" placeholder="Reason for suspension"></div><button class="btn btn-warning" type="submit" data-confirm="Suspend this account and revoke its API sessions?"><i class="fas fa-user-lock mr-1"></i>Suspend</button></form>
    @else<form action="{{ route('reactivateUser', $user->id) }}" method="POST">@csrf @method('PATCH')<button class="btn btn-success" type="submit"><i class="fas fa-user-check mr-1"></i>Reactivate</button></form>@endif
    <form action="{{ route('revokeUserTokens', $user->id) }}" method="POST">@csrf @method('DELETE')<button class="btn btn-outline-danger" type="submit" data-confirm="Sign this user out of all API sessions?"><i class="fas fa-sign-out-alt mr-1"></i>Revoke API Sessions</button></form>
</div></div>
@endunless

<div class="row mb-4">
    @foreach([['Attempts', $summary['attempts'], 'clipboard-list'], ['Average score', $summary['average'].'%', 'chart-line'], ['Best score', $summary['best'].'%', 'trophy'], ['Questions answered', $summary['questions'], 'question-circle']] as [$label, $value, $icon])
    <div class="col-sm-6 col-xl-3 mb-3"><div class="ltd-panel h-100"><i class="fas fa-{{ $icon }} text-primary mb-2"></i><div class="h3 mb-1">{{ $value }}</div><div class="text-muted">{{ $label }}</div></div></div>
    @endforeach
</div>

<div class="ltd-panel">
    <div class="d-flex justify-content-between align-items-center mb-3"><h3 class="ltd-panel__title mb-0">Exam and Learning History</h3><span class="text-muted">{{ $attempts->count() }} attempts</span></div>
    @if($attempts->isEmpty())
        <div class="text-center py-5"><i class="fas fa-clipboard-list fa-3x text-muted mb-3"></i><h4>No attempts yet</h4><p class="text-muted mb-0">This user has not completed any recorded practice or exam attempts.</p></div>
    @else
        <div class="table-responsive" tabindex="0" role="region" aria-label="Exam and learning history table"><table class="table table-hover align-middle"><thead><tr><th scope="col">Date</th><th scope="col">Questions</th><th scope="col">Correct</th><th scope="col">Score</th></tr></thead><tbody>
        @forelse ($attempts as $attempt)<tr><td>{{ \App\Support\NepalTime::format($attempt->created_at, 'M j, Y g:i A') }}</td><td>{{ $attempt->question_count }}</td><td>{{ $attempt->correct_count }}</td><td><span class="badge badge-{{ $attempt->score_percentage >= 80 ? 'success' : ($attempt->score_percentage >= 60 ? 'warning' : 'danger') }}">{{ $attempt->score_percentage }}%</span></td></tr>@empty<tr><td colspan="4" class="text-muted text-center">No exam attempts recorded for this user yet.</td></tr>@endforelse
        </tbody></table></div>
    @endif
</div>
@endsection
