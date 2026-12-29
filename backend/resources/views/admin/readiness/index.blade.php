@extends('admin.layout.master')
@section('title','Content Readiness')
@section('content')
<div class="ltd-page-header"><h1>Content Readiness</h1><a class="btn btn-outline-secondary" href="{{ route('adminDashboard') }}">Dashboard</a></div>
<div class="ltd-panel mb-3"><form method="GET" class="form-inline"><label for="readiness-issue" class="mr-2">Show</label><select id="readiness-issue" name="issue" class="form-control mr-2"><option value="">All drafts ({{ $counts['drafts'] }})</option>@foreach(\App\Services\ContentReadiness::LABELS as $key=>$label)<option value="{{ $key }}" @selected($issue===$key)>{{ $label }} — {{ $counts[$key] }} total ({{ $counts[$key.'_draft'] ?? 0 }} draft, {{ $counts[$key.'_published'] ?? 0 }} published)</option>@endforeach</select><button class="btn btn-outline-primary">Filter</button></form>
<p class="small text-muted mt-2 mb-0">Review the original source before verifying an answer. Missing images and explanations are review prompts, not automatic publishing decisions. Published questions in a queue are already visible to learners — fix those first.</p></div>
@if(!empty($verificationProgress))
<div class="ltd-panel mb-3"><h2 class="h5">Answer verification progress</h2>
<p class="small text-muted">Verified means the review hash still matches the current wording, options and diagram.</p>
@foreach(['by_category'=>'By category','by_source'=>'By source'] as $group=>$heading)
<h3 class="h6">{{ $heading }}</h3>
<div class="table-responsive" tabindex="0" role="region" aria-label="Verification progress {{ strtolower($heading) }} table"><table class="table table-sm"><thead><tr><th scope="col">{{ $group==='by_category' ? 'Category' : 'Source' }}</th><th scope="col">Verified</th><th scope="col">Unverified</th><th scope="col">Total</th><th scope="col">% verified</th><th scope="col">Published verified</th></tr></thead><tbody>
@foreach($verificationProgress[$group] as $row)<tr><td>{{ $row['key'] }}</td><td>{{ $row['verified'] }}</td><td>{{ $row['unverified'] }}</td><td>{{ $row['total'] }}</td><td>{{ $row['percent_verified'] }}%</td><td>{{ $row['published_verified'] }} / {{ $row['published'] }}</td></tr>@endforeach
</tbody></table></div>
@endforeach
@php($formalVerified = collect($verificationProgress['by_category'])->sum('verified'))
@php($formalTotal = collect($verificationProgress['by_category'])->sum('total'))
<h3 class="h6 mt-3">Developer-reviewed samples (not formal verification)</h3>
<p class="small text-muted">These offline sample reviews by the developer (single-rater, not independent) did not mark any question as verified. Formal verification above is {{ $formalVerified }}/{{ $formalTotal }}; a question counts there only after it is checked and verified here.</p>
<ul class="small mb-0">
@foreach(\App\Services\ContentReadiness::DEVELOPER_REVIEWED_SAMPLES as $sample)<li><strong>{{ $sample['label'] }}:</strong> {{ $sample['result'] }} — {{ $sample['detail'] }}</li>@endforeach
</ul>
</div>
@endif
@forelse($questions as $question)
@php($optionIssues = app(\App\Services\ContentReadiness::class)->optionIssues($question))
<article class="ltd-panel mb-3"><h2 class="h5">#{{ $question->id }} · {{ $question->question }}
<span class="badge {{ $question->status === 'Published' ? 'badge-danger' : 'badge-secondary' }}">{{ $question->status }}</span>
@if($question->answer_verified_at)<span class="badge badge-success">Answer verified</span>@else<span class="badge badge-warning">Answer not verified</span>@endif
</h2>
@if($optionIssues)<div class="alert alert-warning py-2"><strong>Duplicate or invalid options:</strong><ul class="mb-0">@foreach($optionIssues as $reason)<li>{{ $reason }}</li>@endforeach</ul></div>@endif
<div class="row">@foreach(['A'=>'option1','B'=>'option2','C'=>'option3','D'=>'option4'] as $label=>$field)<div class="col-md-6"><p><strong>{{ $label }}.</strong> {{ $question->$field ?: '— empty —' }}@if($question->correctOption === $label) <span class="badge badge-success">Correct</span>@endif</p></div>@endforeach</div>
@if($question->status==='Published' && !$question->answer_verified_at)<p><strong>Published but not verified</strong> — visible to learners until verified or moved to Draft.</p>@endif
<p>Selected answer: <strong>{{ $question->correctOption ?: 'Missing' }}</strong></p>
@if($question->getFirstMediaUrl('question-images'))<img src="{{ $question->getFirstMediaUrl('question-images') }}" alt="Question illustration" style="max-width:240px;max-height:180px" loading="lazy">@endif
<p>{{ $question->explanation ?: 'No explanation added.' }}</p>
<a href="{{ route('editQuestion',$question->id) }}" class="btn btn-outline-primary" aria-label="Edit question {{ $question->id }}: {{ $question->question }}">Edit Question</a>
@if(!$question->answer_verified_at)<form method="POST" action="{{ route('contentReadiness.verify',$question) }}" class="mt-3">@csrf<input type="hidden" name="review_hash" value="{{ \App\Services\ContentReadiness::answerHash($question) }}"><label class="mr-2"><input type="checkbox" name="confirmed" value="1" required> I checked the wording, four options and correct answer against the source.</label><button class="btn btn-success" aria-label="Verify answer for question {{ $question->id }}: {{ $question->question }}" @disabled($optionIssues !== [])>Verify Answer</button>@if($optionIssues)<span class="text-muted small ml-2">Fix the options above before verifying.</span>@endif</form>@endif
</article>
@empty<div class="ltd-panel text-center"><p class="mb-1"><strong>Nothing to review here.</strong></p><p class="text-muted mb-0">{{ $issue ? 'No draft or published questions match this readiness check.' : 'There are no draft questions right now.' }}</p></div>@endforelse
{{ $questions->links() }}
@endsection
