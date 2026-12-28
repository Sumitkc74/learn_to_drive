<div class="row mb-4">
    <div class="col-lg-5 mb-3 mb-lg-0"><div class="ltd-panel h-100"><h2 class="ltd-panel__title">Learning Health</h2>
        @if(($performance['attempts'] ?? null) === null)
            <p class="text-muted">Learning performance is currently unavailable.</p>
        @elseif($performance['attempts'] === 0)
            <p class="text-muted">No learner attempts in this date range yet, so there is no pass rate to show. Try a longer range.</p>
        @else
            <div class="d-flex justify-content-between mb-1"><span>Pass rate</span><strong>{{ $performance['pass_rate'] }}% <span class="text-muted font-weight-normal">({{ number_format($performance['passed']) }} of {{ number_format($performance['attempts']) }} attempts)</span></strong></div><div class="progress mb-3" style="height:8px" role="progressbar" aria-label="Pass rate" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $performance['pass_rate'] }}" aria-valuetext="{{ $performance['pass_rate'] }} percent, {{ number_format($performance['passed']) }} of {{ number_format($performance['attempts']) }} attempts"><div class="progress-bar bg-success" style="width:{{ $performance['pass_rate'] }}%"></div></div>
            <div class="d-flex justify-content-between mb-3"><span class="text-muted">Average score</span><strong>{{ $performance['average'] }}%</strong></div>
        @endif
        @php($coverage = ($questions['total'] ?? 0) ? (int) round(($questions['published'] / $questions['total']) * 100) : 0)
        <div class="d-flex justify-content-between mb-1"><span>Published question coverage <span class="text-muted">(today)</span></span><strong>{{ $coverage }}% <span class="text-muted font-weight-normal">({{ number_format($questions['published'] ?? 0) }} of {{ number_format($questions['total'] ?? 0) }} questions)</span></strong></div><div class="progress mb-3" style="height:8px" role="progressbar" aria-label="Published question coverage" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $coverage }}" aria-valuetext="{{ $coverage }} percent, {{ number_format($questions['published'] ?? 0) }} of {{ number_format($questions['total'] ?? 0) }} questions"><div class="progress-bar bg-info" style="width:{{ $coverage }}%"></div></div>
        <div class="d-flex justify-content-between"><span class="text-muted">Active learners with attempts</span><strong>{{ $performance['active_learners'] ?? '—' }}@if(isset($users['total']) && $users['total'] !== null) <span class="text-muted font-weight-normal">of {{ number_format($users['total']) }} registered users</span>@endif</strong></div>
    </div></div>
    <div class="col-lg-7"><div class="ltd-panel h-100"><h2 class="ltd-panel__title">Frequently Missed Questions</h2>
        @if($mostMissed->isEmpty())<p class="text-muted mb-0">No missed questions in this date range. More learner attempts are needed before difficult questions can be identified.</p>@else
        <div class="table-responsive" tabindex="0" role="region" aria-label="Frequently missed questions table"><table class="table table-sm table-hover mb-0"><thead><tr><th scope="col">Question</th><th scope="col">Category</th><th scope="col">Misses</th></tr></thead><tbody>@foreach($mostMissed as $item)<tr><td><a href="{{ route('editQuestion', $item['question']->id) }}">{{ \Illuminate\Support\Str::limit($item['question']->question, 65) }}</a></td><td>{{ $item['question']->category }}</td><td><span class="badge badge-danger">{{ $item['misses'] }} of {{ $item['seen'] ?? $item['misses'] }}</span>@if(($item['seen'] ?? 0) > 0) <span class="text-muted small">({{ (int) round($item['misses'] / $item['seen'] * 100) }}%)</span>@endif</td></tr>@endforeach</tbody></table></div>
        @endif
    </div></div>
</div>
