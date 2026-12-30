@extends('learner.layout')
@section('title',$school->name)
@section('content')
<div class="page-heading">
    @include('school.breadcrumbs')
    <h1>{{ $school->name }}</h1>
</div>
@php($manager=in_array($member->role,['Owner','Manager']))
<div class="school-shortcuts">
    <a class="button secondary" href="{{ route('learn.calendar', ['scope' => $manager ? 'school' : ($member->role === 'Instructor' ? 'teach' : 'mine'), 'school' => $school->id]) }}">{{ __('Lesson calendar') }}</a>
    <a class="button secondary" href="{{ route('learn.school.students',$school->id) }}">{{ __('Student exams and licences') }}</a>
    @if($manager)
        <a class="button secondary" href="{{ route('learn.school.report',$school->id) }}">{{ __('School reports') }}</a>
    @endif
</div>
@if($manager)
<section class="card"><h2>{{ __('Platform rates') }}</h2><p>{{ __('Lesson commission') }}: {{ $school->effectiveCommissionPercent() }}% @if($school->commission_percent===null)({{ __('platform default') }})@endif</p><p>{{ __('Enrolment fee') }}: Rs {{ number_format($school->effectiveEnrollmentFeePaisa()/100, 2) }} @if($school->enrollment_fee_paisa===null)({{ __('platform default') }})@endif</p><p>{{ __('These are the rates your school agreed with the platform. A new rate only applies once your school accepts the platform’s proposal, and only to future lessons and enrolments.') }}</p></section>
@if($rateProposal)<section class="card"><h2>{{ __('Proposed rates') }}</h2><p>{{ __('The platform proposed new rates for your school. Accepting applies them to future lessons and enrolments; past payments keep their recorded split.') }}</p><p>{{ __('Proposed commission') }}: {{ $rateProposal->proposed_commission_percent!==null ? $rateProposal->proposed_commission_percent.'%' : __('No change') }}</p><p>{{ __('Proposed enrolment fee') }}: {{ $rateProposal->proposed_enrollment_fee_paisa!==null ? 'Rs '.number_format($rateProposal->proposed_enrollment_fee_paisa/100, 2) : __('No change') }}</p><form method="post" action="{{ route('learn.school.action',[$school->id,'rate-accept']) }}">@csrf<button class="button small">{{ __('Accept proposed rates') }}</button></form><form method="post" action="{{ route('learn.school.action',[$school->id,'rate-decline']) }}">@csrf<input type="text" name="reason" maxlength="500" aria-label="{{ __('Reason for declining (optional)') }}" placeholder="{{ __('Reason for declining (optional)') }}"><button class="button small secondary">{{ __('Decline') }}</button></form></section>@endif
<section class="card"><h2>{{ __('School logo and photos') }}</h2><p>{{ __('The logo and gallery show on the public school listing. Images: JPEG, PNG or WebP, up to 2 MB each. Videos: MP4 or WebM, up to 20 MB each. At most 20 gallery items per school.') }}</p>
@if($school->logoUrl())<p><img src="{{ $school->logoUrl() }}" alt="{{ $school->name }} logo" width="160"></p>@endif
<form method="post" action="{{ route('learn.school.action',[$school->id,'logo']) }}" enctype="multipart/form-data" class="stack">@csrf
<x-upload-field name="logo" accept="image/jpeg,image/png,image/webp" :label="__('Logo')" :max-size-kb="\App\Models\AppSetting::imageLimitKb()" />
<label><input type="checkbox" name="remove_logo" value="1"> {{ __('Remove current logo') }}</label>
<button class="button">{{ __('Save logo') }}</button></form>
<form method="post" action="{{ route('learn.school.action',[$school->id,'gallery']) }}" enctype="multipart/form-data" class="stack">@csrf
<x-upload-field name="gallery_images[]" accept="image/jpeg,image/png,image/webp" multiple :label="__('Gallery photos')" :max-size-kb="\App\Models\AppSetting::imageLimitKb()" />
<x-upload-field name="gallery_videos[]" accept="video/mp4,video/webm" multiple :label="__('Gallery videos')" :max-size-kb="\App\Models\AppSetting::videoLimitKb()" />
<button class="button">{{ __('Add to gallery') }}</button></form>
@foreach($school->getMedia(\App\Support\SchoolMedia::GALLERY_COLLECTION) as $media)<div>
@if(\App\Support\SchoolMedia::isVideo($media))<video src="{{ $media->getUrl() }}" controls preload="none" width="240" aria-label="{{ __('School gallery video') }}"></video>@else<img src="{{ $media->getUrl() }}" alt="" width="240">@endif
<form method="post" action="{{ route('learn.school.action',[$school->id,'gallery-remove']) }}">@csrf<input type="hidden" name="media_id" value="{{ $media->id }}"><button class="button small secondary">{{ __('Remove') }}</button></form></div>@endforeach
</section>
@include('school.action-form',['title'=>'Invite member','action'=>'invite','fields'=>['email'=>['Account email','email'],'role'=>['School role',$member->role==='Owner'?['Student'=>'Student','Instructor'=>'Instructor','Manager'=>'Manager']:['Student'=>'Student','Instructor'=>'Instructor']]]])
<p>{{ __('If the student does not have an account yet, create one for them instead — they sign in with the email and initial password below, then change the password in Account settings. If the email is already registered, use Invite member above.') }}</p>
@include('school.action-form',['title'=>'Create student account','action'=>'create-student','fields'=>['name'=>['Student name','text'],'email'=>['Student email','email'],'phoneNumber'=>['Phone number (10 digits)','text'],'password'=>['Initial password (at least 8 characters)','password'],'password_confirmation'=>['Confirm initial password','password']]])
@if($joinRequests->isNotEmpty())<h2>{{ __('Join requests') }}</h2>@foreach($joinRequests as $joinRequest)<section class="card"><h3>{{ $joinRequest->name }}</h3><p>{{ __('Requested') }}: {{ \App\Support\NepalTime::format($joinRequest->created_at,'d M Y H:i') }}</p><form method="post" action="{{ route('learn.school.action',[$school->id,'join-approve']) }}">@csrf<input type="hidden" name="request_id" value="{{ $joinRequest->id }}"><button class="button small">{{ __('Approve and enrol') }}</button></form><form method="post" action="{{ route('learn.school.action',[$school->id,'join-decline']) }}">@csrf<input type="hidden" name="request_id" value="{{ $joinRequest->id }}"><button class="button small secondary">{{ __('Decline') }}</button></form></section>@endforeach @endif
@if($privateLessonRequests->isNotEmpty())<h2>{{ __('Private session requests') }}</h2>@foreach($privateLessonRequests as $req)<section class="card"><h3>{{ $req->learner->name }} → {{ $req->instructor->name }}</h3><p>{{ $req->vehicle->name }} · {{ $req->vehicle->registration }} · {{ $req->starts_at->copy()->timezone('Asia/Kathmandu')->format('d M Y H:i') }} · {{ __($req->status) }}</p></section>@endforeach @endif
@include('school.action-form',['title'=>'Create course','action'=>'course','fields'=>['title'=>['Course title','text'],'description'=>['Description','text']]])
@if($courses->isNotEmpty() && $staff->isNotEmpty())
@include('school.action-form',['title'=>'Create batch','action'=>'batch','fields'=>['school_course_id'=>['Course',$courses->pluck('title','id')->all()],'instructor_id'=>['Instructor',$staff->mapWithKeys(fn($m)=>[$m->user_id=>$m->user->name])->all()],'name'=>['Batch name','text'],'starts_on'=>['Start date','date'],'ends_on'=>['End date','date'],'capacity'=>['Capacity','number']]])
@endif
@if($members->where('role','Student')->isNotEmpty())
@include('school.action-form',['title'=>'End student enrollment','action'=>'end-enrollment','fields'=>['user_id'=>['Student',$members->where('role','Student')->mapWithKeys(fn($m)=>[$m->user_id=>$m->user->name])->all()]]])
@endif
@if($member->role==='Owner')
@include('school.action-form',['title'=>'Change member role','action'=>'role','fields'=>['user_id'=>['Member',$members->mapWithKeys(fn($m)=>[$m->user_id=>$m->user->name])->all()],'role'=>['School role',['Student'=>'Student','Instructor'=>'Instructor','Manager'=>'Manager']]]])
@include('school.action-form',['title'=>'Transfer ownership to an existing manager','action'=>'transfer','fields'=>['user_id'=>['Manager',$members->where('role','Manager')->mapWithKeys(fn($m)=>[$m->user_id=>$m->user->name])->all()]]])
@endif
@endif
@if($member->role==='Student')
@if($member->isEnrollmentActive())<section class="card"><h2>{{ __('End enrollment') }}</h2><p>{{ __('Ending your enrollment stops Premium access included with it and removes you from upcoming batches.') }}</p><form method="post" action="{{ route('learn.school.action',[$school->id,'end-enrollment']) }}">@csrf<button class="button small secondary">{{ __('End enrollment') }}</button></form></section>@endif
<section class="card"><h2>{{ __('Learning progress privacy') }}</h2><p>{{ __('Share only your completed practice count with school staff. Your answers and chats stay private.') }}</p><form method="post" action="{{ route('learn.school.action',[$school->id,'consent']) }}">@csrf<select name="share_progress" aria-label="{{ __('Learning progress privacy') }}"><option value="0" @selected(!$member->share_progress)>{{ __('Private') }}</option><option value="1" @selected($member->share_progress)>{{ __('Share progress') }}</option></select><button class="button small">{{ __('Save') }}</button></form></section>
@endif
<h2>{{ __('Courses and batches') }}</h2>
@foreach($courses as $course)<section class="card"><h3>{{ $course->title }}</h3><p>{{ $course->description }}</p></section>@endforeach
@foreach($batches as $batch)<section class="card"><h3>{{ $batch->name }} · {{ $batch->course_title }}</h3><p>{{ $batch->instructor_name ?? __('No instructor assigned') }} · {{ $batch->starts_on }}–{{ $batch->ends_on }} · {{ __('Capacity') }}: {{ $batch->capacity }}</p><p>{{ $batch->closed?__('Closed'):__('Open') }}</p>
@if(!$batch->closed && ($manager || $member->role==='Student'))<form method="post" action="{{ route('learn.school.action',[$school->id,$manager?'close-batch':'join']) }}">@csrf<input type="hidden" name="batch_id" value="{{ $batch->id }}"><button class="button small secondary">{{ $manager?__('Close enrollment'):__('Join batch') }}</button></form>@endif
@if($manager)<form method="post" action="{{ route('learn.school.action',[$school->id,'batch-instructor']) }}">@csrf<input type="hidden" name="batch_id" value="{{ $batch->id }}"><label>{{ __('Batch instructor') }}<select name="instructor_id"><option value="">{{ __('No instructor assigned') }}</option>@foreach($staff as $instructor)<option value="{{ $instructor->user_id }}" @selected($batch->instructor_id===$instructor->user_id)>{{ $instructor->user->name }}</option>@endforeach</select></label><button class="button small">{{ __('Save instructor') }}</button></form>@endif
</section>@endforeach
@php($teaching=$member->role==='Instructor'?$batches->where('instructor_id',auth()->id()):$batches)
@if($member->role!=='Student' && $teaching->isNotEmpty())
@include('school.action-form',['title'=>'Schedule class','action'=>'session','fields'=>['batch_id'=>['Batch',$teaching->pluck('name','id')->all()],'starts_at'=>['Start (Nepal time)','datetime-local'],'duration'=>['Duration in minutes','number'],'weeks'=>['Weekly occurrences (1–12)','number'],'location'=>['Meeting point','text']]])
@endif
<h2>{{ __('Class schedule and attendance') }}</h2>
@foreach($sessions as $session)<section class="card"><h3>{{ $session->batch_name }}</h3><p>{{ \Carbon\Carbon::parse($session->starts_at)->timezone('Asia/Kathmandu')->format('d M Y H:i') }} {{ __('Nepal time') }} · {{ $session->location }}</p>
@if($session->cancelled)<p>{{ __('Cancelled') }}</p>@else
@if($member->role!=='Student' && ($manager || $session->instructor_id===auth()->id()))
@if(\Carbon\Carbon::parse($session->starts_at)->isFuture())<form method="post" action="{{ route('learn.school.action',[$school->id,'cancel-session']) }}">@csrf<input type="hidden" name="session_id" value="{{ $session->id }}"><button class="button small secondary">{{ __('Cancel class') }}</button></form>
@else
@foreach($roster->where('school_batch_id',$session->school_batch_id) as $student)<form method="post" action="{{ route('learn.school.action',[$school->id,'attendance']) }}">@csrf<input type="hidden" name="session_id" value="{{ $session->id }}"><input type="hidden" name="user_id" value="{{ $student->user_id }}"><label>{{ $student->name }}<select name="status">@foreach(['Present','Absent','Excused'] as $status)<option @selected($attendance->where('school_class_session_id',$session->id)->firstWhere('user_id',$student->user_id)?->status===$status)>{{ $status }}</option>@endforeach</select></label><button class="button small">{{ __('Record attendance') }}</button></form>@endforeach
@endif
@endif
@foreach($attendance->where('school_class_session_id',$session->id) as $entry)<p>{{ $roster->firstWhere('user_id',$entry->user_id)?->name }}: {{ __($entry->status) }}</p>@endforeach
@endif</section>@endforeach
@if($member->role!=='Student')<h2>{{ __('Shared learning progress') }}</h2>@forelse($progress as $row)<p>{{ $row->name }}: {{ $row->completed_attempts }} {{ __('completed practices') }}</p>@empty<p>{{ __('No shared progress yet.') }}</p>@endforelse @endif
{{ $sessionPages->links('pagination::simple-default') }}
@endsection
