@extends('admin.layout.master')
@section('title', __('Driving schools'))
@section('content')
<div class="ltd-page-header"><h1>{{ __('Driving schools') }}</h1></div>
<p><a href="{{ route('admin.school-payments') }}">{{ __('School payments and refunds') }}</a></p>
<section class="ltd-panel mb-3">
    <form method="get" class="d-flex gap-2 align-items-end">
        <label>{{ __('Search') }}<input type="search" name="search" value="{{ request('search') }}" maxlength="100" class="form-control" placeholder="{{ \App\Support\DemoPrivacy::isDemoAdmin() ? __('Name') : __('Name, address, email or phone') }}"></label>
        <label>{{ __('Status') }}<select name="status" class="form-control"><option value="">{{ __('All') }}</option>@foreach(['Pending','Approved','Suspended'] as $status)<option @selected(request('status') === $status)>{{ $status }}</option>@endforeach</select></label>
        <button class="btn btn-primary">{{ __('Filter') }}</button>
    </form>
    <div class="table-responsive" tabindex="0" role="region" aria-label="Driving schools table"><table class="table"><thead><tr><th scope="col">{{ __('School name') }}</th><th scope="col">{{ __('Status') }}</th><th scope="col">{{ __('Listing') }}</th><th scope="col">{{ __('Re-check') }}</th><th scope="col">{{ __('Members') }}</th><th scope="col">{{ __('Actions') }}</th></tr></thead><tbody>
    @forelse($schools as $school)
        <tr><td>{{ $school->name }}</td><td><span class="badge badge-{{ $school->status === 'Pending' ? 'warning' : ($school->status === 'Approved' ? 'success' : 'secondary') }}">{{ __($school->status) }}</span></td><td>{{ $school->isPartner() ? __('Partner school') : __('Listed school') }}</td><td>@if($school->isReverificationOverdue())<span class="badge badge-warning">{{ __('Re-check overdue') }}</span> {{ __('due :date', ['date' => $school->nextReverificationDue()?->format('j M Y')]) }}@elseif($school->verificationState() === 'verified'){{ __('Checked') }} · {{ __('due :date', ['date' => $school->nextReverificationDue()?->format('j M Y')]) }}@else<span class="badge badge-secondary">{{ __('Not checked yet') }}</span>@endif</td><td>{{ $school->memberships_count }}</td><td><a href="{{ route('admin.schools.edit', $school) }}" aria-label="Manage school {{ $school->name }}">{{ __('Manage school') }}</a></td></tr>
    @empty<tr><td colspan="6">{{ __('No schools found.') }}</td></tr>@endforelse
    </tbody></table></div>{{ $schools->links() }}
</section>
<details class="ltd-panel" @if($errors->any()) open @endif><summary>{{ __('Add a school') }}</summary>
    <p>{{ __('Schools start pending. You can assign an existing account as owner now, or leave it blank and add an owner later — then review and approve the school.') }}</p>
    <form method="post" action="{{ route('admin.schools.store') }}" enctype="multipart/form-data">@csrf
        @include('admin.schools.fields', ['school' => null])
        <label for="owner-email" class="ltd-field-label">{{ __('Owner account email (optional)') }}</label>
        <input id="owner-email" type="email" name="owner_email" value="{{ old('owner_email') }}" class="form-control mb-3" maxlength="255">
        <div class="ltd-form-actions"><button class="btn btn-primary">{{ __('Create school') }}</button></div>
    </form>
</details>
@endsection
