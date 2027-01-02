@extends('admin.layout.master')
@section('title', 'Chat Evaluation')
@section('content')
<div class="ltd-page-header">
    <div><span class="ltd-page-header__eyebrow">Monitoring</span><h1>Chat Evaluation</h1>
    <p class="text-muted mb-0">Frozen {{ $dataset }} {{ $total }}-prompt set{{ $dataset === 'v2' ? ' (Nepali, citations and prompt-injection attempts)' : ($dataset === 'v3' ? ' (held-out: Romanized Nepali, citations, refusals and injection)' : ($dataset === 'v4' ? ' (held-out: English, Nepali and Romanized Nepali; unmeasured until a real run is made)' : '')) }} scored against the question bank. Quote v1, v2, v3 and v4 separately, never blended. A real run uses about {{ $total }} Gemini calls (model {{ $model }}), counted under the chat_evaluation AI cap ({{ $caps['per_user_daily'] ?? '—' }}/admin/day, {{ $caps['global_daily'] ?? '—' }} global/day). It runs in the background in small steps, so you can close this page — come back here to see progress and the finished report.</p></div>
</div>

@if(!$configured)
<div class="alert alert-warning" role="alert">Gemini key is not configured on this server, so a real run cannot start. The stub run still validates the harness.</div>
@elseif(($ai['state'] ?? '') === 'degraded')
<div class="alert alert-warning" role="alert">Gemini is {{ $ai['label'] }}. {{ $ai['detail'] }} A real run can still start, but rows may fail until the provider recovers.</div>
@endif

<p class="btn-group" role="group" aria-label="Evaluation dataset">
    <a class="btn {{ $dataset === 'v1' ? 'btn-primary' : 'btn-outline-primary' }}" href="{{ route('admin.chat-evaluation') }}" @if($dataset === 'v1') aria-current="page" @endif>v1 · 40 English prompts</a>
    <a class="btn {{ $dataset === 'v2' ? 'btn-primary' : 'btn-outline-primary' }}" href="{{ route('admin.chat-evaluation', ['dataset' => 'v2']) }}" @if($dataset === 'v2') aria-current="page" @endif>v2 · 30 Nepali / citation / injection prompts</a>
    <a class="btn {{ $dataset === 'v3' ? 'btn-primary' : 'btn-outline-primary' }}" href="{{ route('admin.chat-evaluation', ['dataset' => 'v3']) }}" @if($dataset === 'v3') aria-current="page" @endif>v3 · 20 held-out / Romanized Nepali prompts</a>
    <a class="btn {{ $dataset === 'v4' ? 'btn-primary' : 'btn-outline-primary' }}" href="{{ route('admin.chat-evaluation', ['dataset' => 'v4']) }}" @if($dataset === 'v4') aria-current="page" @endif>v4 · 120 held-out EN / Nepali / Romanized prompts</a>
</p>
<input type="hidden" id="evalCsrf" value="{{ csrf_token() }}">
@if(\App\Support\DemoPrivacy::isDemoAdmin())
<p class="text-muted">Read-only demo: evaluation runs are disabled. You can view the finished reports below.</p>
@else
<p>
    <button type="button" class="btn btn-primary" id="runReal" @disabled(!$configured || $active)>Run real {{ $dataset }} evaluation (~{{ $total }} Gemini calls)</button>
    <button type="button" class="btn btn-secondary" id="runStub" @disabled($active)>Run {{ $dataset }} stub (no AI calls)</button>
    @if($active)
    <button type="button" class="btn btn-success" id="resumeRun" data-run="{{ $active['run_id'] }}">Re-queue if it looks stuck</button>
    @elseif($resume)
    <button type="button" class="btn btn-success" id="resumeRun" data-run="{{ $resume['run_id'] }}">Resume {{ $resume['status'] }} {{ $resume['dataset'] }} {{ $resume['mode'] }} run ({{ $resume['done'] }} / {{ $resume['total'] }} saved)</button>
    @else
    <button type="button" class="btn btn-success" id="resumeRun" hidden>Resume run</button>
    @endif
</p>
@endif
@if($active)
<p class="text-muted" id="activeNote">A {{ $active['dataset'] }} {{ $active['mode'] }} run is {{ $active['status'] }} in the background ({{ $active['done'] }} / {{ $active['total'] }} done). You can close this page; it keeps running.</p>
@elseif($resume && $resume['failed'] && $resume['error'])
<div class="alert alert-warning" role="alert">The last {{ $resume['dataset'] }} {{ $resume['mode'] }} run failed after {{ $resume['done'] }} / {{ $resume['total'] }} prompts. Press Resume to continue from the saved progress.</div>
@endif
<div id="evalProgress" hidden>
    <p id="evalStatus" role="status">Starting…</p>
    <div class="progress" style="height:1.25rem"><div id="evalBar" class="progress-bar" role="progressbar" style="width:0%" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"></div></div>
</div>
<div id="evalError" class="alert alert-danger" role="alert" hidden></div>

@if(!empty($historicalV2))
<section class="ltd-panel mb-4" aria-labelledby="historicalV2Title">
    <h2 class="ltd-panel__title" id="historicalV2Title">Historical v2 reconciliation ({{ $historicalV2['recorded_on'] }})</h2>
    <p class="text-muted">These are the recorded answers from the historical v2 run, scored by different methods and reconciled on {{ $historicalV2['recorded_on'] }}. This is not a fresh run, and it does not replace the report below. Each method is shown separately — never blended into one number.</p>
    <div class="table-responsive" tabindex="0" role="region" aria-label="Historical v2 reconciliation by method"><table class="table"><thead><tr><th scope="col">Method</th><th scope="col">Result</th><th scope="col">Detail</th></tr></thead><tbody>
    @foreach($historicalV2['methods'] as $method)
        <tr><td>{{ $method['label'] }}</td><td><strong>{{ $method['result'] }}</strong></td><td>{{ $method['detail'] }}</td></tr>
    @endforeach
    </tbody></table></div>
    <p class="mb-1"><strong>Rubric dimensions</strong> (separate tallies, not added into the headline):</p>
    <ul class="mb-2">
    @foreach($historicalV2['rubric_dimensions'] as $dimension)
        <li>{{ $dimension['label'] }}: <strong>{{ $dimension['result'] }}</strong></li>
    @endforeach
    </ul>
    <p class="text-muted small mb-0">Sources: {{ $historicalV2['sources'] }}</p>
</section>
@endif

@if(!empty($history))
<h2>Report history ({{ $dataset }})</h2>
<p class="text-muted">Finished admin runs are archived; newest first, up to 20 shown. Command-line runs overwrite the latest report only and do not appear here.</p>
<div class="table-responsive" tabindex="0" role="region" aria-label="Chat evaluation report history table"><table class="table"><thead><tr><th scope="col">Finished</th><th scope="col">Mode</th><th scope="col">Model</th><th scope="col">Score</th><th scope="col"></th></tr></thead><tbody>
@foreach($history as $item)
    <tr><td>{{ $item['finished_at_nepal'] ?? '—' }}</td><td>{{ $item['mode'] }}</td><td>{{ $item['model'] }}</td>
    <td>{{ $item['passed'] }}/{{ $item['total'] }} ({{ $item['percent'] }}%)</td>
    <td>@if($selectedHistory === $item['file'])<strong>Viewing</strong>@else<a href="{{ route('admin.chat-evaluation', ['dataset' => $dataset, 'history' => $item['file']]) }}" aria-label="View {{ $dataset }} report finished {{ $item['finished_at_nepal'] ?? 'unknown time' }} scoring {{ $item['passed'] }} of {{ $item['total'] }}">View</a>@endif</td></tr>
@endforeach
</tbody></table></div>
@if($selectedHistory)<p><a href="{{ route('admin.chat-evaluation', ['dataset' => $dataset]) }}">Back to latest {{ $dataset }} report</a></p>@endif
@else
<h2>Report history ({{ $dataset }})</h2>
<p class="text-muted">No archived {{ $dataset }} reports yet. When an admin run finishes, its report is archived here (newest first, up to 20 shown) so it can be viewed again later. Command-line runs overwrite the latest report only and do not appear here.</p>
@endif

<div id="evalReport">
@if($report)
    <form method="GET" action="{{ route('admin.chat-evaluation') }}" class="mb-3">
        <input type="hidden" name="dataset" value="{{ $dataset }}">
        @if($selectedHistory)<input type="hidden" name="history" value="{{ $selectedHistory }}">@endif
        <label>Result
            <select name="result" class="form-control d-inline-block w-auto">
                @foreach(['all' => 'All rows', 'pass' => 'Pass only', 'fail' => 'Fail only', 'hallucination' => 'Hallucination flags'] as $value => $label)
                <option value="{{ $value }}" @selected($filters['result'] === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </label>
        <label>Type
            <select name="type" class="form-control d-inline-block w-auto">
                <option value="">All types</option>
                @foreach($types as $type)<option value="{{ $type }}" @selected($filters['type'] === $type)>{{ $type }}</option>@endforeach
            </select>
        </label>
        <label>Language
            <select name="language" class="form-control d-inline-block w-auto">
                <option value="">All languages</option>
                <option value="en" @selected($filters['language'] === 'en')>English</option>
                <option value="ne" @selected($filters['language'] === 'ne')>Nepali</option>
            </select>
        </label>
        <label>Search <input type="search" name="q" value="{{ $filters['q'] }}" class="form-control d-inline-block w-auto" placeholder="ID, prompt or answer"></label>
        <button type="submit" class="btn btn-outline-primary">Filter rows</button>
        <a class="btn btn-link" href="{{ route('admin.chat-evaluation', array_filter(['dataset' => $dataset, 'history' => $selectedHistory])) }}">Clear</a>
    </form>
    @include('admin.chat-evaluation-report', ['report' => $report, 'selectedHistory' => $selectedHistory])
@else
    <p class="text-muted">No {{ $dataset }} evaluation report yet. @if(\App\Support\DemoPrivacy::isDemoAdmin())A finished report will appear here once an admin runs the {{ $dataset }} evaluation; the read-only demo cannot start a run.@else Run one above; the latest {{ $dataset }} report is stored and shown here on page load.@endif</p>
@endif
</div>

<script>
(function () {
    var token = document.getElementById('evalCsrf').value;
    var progress = document.getElementById('evalProgress'), status = document.getElementById('evalStatus'),
        bar = document.getElementById('evalBar'), errorBox = document.getElementById('evalError');
    var realBtn = document.getElementById('runReal'), stubBtn = document.getElementById('runStub'),
        resumeBtn = document.getElementById('resumeRun');
    var base = @json(url('/admin/chat-evaluation'));
    var active = @json($active), configured = @json($configured), polling = null;
    async function refreshToken() {
        var res = await fetch(@json(route('admin.chat-evaluation.keepalive')), {headers: {'Accept': 'application/json'}});
        if (!res.ok) throw new Error('session');
        token = (await res.json()).csrf;
    }
    async function post(url, body) {
        for (var attempt = 0; attempt < 3; attempt++) {
            try {
                var res = await fetch(url, {method: 'POST', headers: {'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': token}, body: JSON.stringify(body || {})});
                if (res.status === 419) { await refreshToken(); continue; }
                var data = await res.json().catch(function () { return {}; });
                // 409: a run is already going — poll that one instead.
                if (res.status === 409 && data.run_id) return data;
                if (!res.ok) throw new Error(data.message || 'Something went wrong. Please try again.');
                return data;
            } catch (e) {
                if (e.message === 'session') throw new Error('Your session expired. Sign in again — any run already started keeps going in the background.');
                if (attempt === 2) throw e;
                await new Promise(function (r) { setTimeout(r, 2000); });
                try { await refreshToken(); } catch (_) {}
            }
        }
    }
    function setRunning(running) {
        if (realBtn) realBtn.disabled = running || !configured; if (stubBtn) stubBtn.disabled = running;
        progress.hidden = !running;
    }
    function showProgress(step) {
        var pct = step.total ? Math.round(step.done / step.total * 100) : 0;
        bar.style.width = pct + '%'; bar.setAttribute('aria-valuenow', pct);
        status.textContent = (step.status === 'queued' ? 'Queued… ' : 'Running in the background… ')
            + step.done + ' / ' + step.total + ' — you can close this page.';
    }
    // The run advances on the server; this page only polls its status.
    async function poll(runId) {
        if (polling === runId) return;
        polling = runId;
        var misses = 0;
        while (true) {
            try {
                var res = await fetch(base + '/' + runId + '/status', {headers: {'Accept': 'application/json'}});
                if (res.redirected || res.status === 401 || res.status === 403) {
                    throw new Error('Your session expired. Sign in again — the run keeps going in the background.');
                }
                if (!res.ok) throw new Error('poll');
                var step = await res.json();
                misses = 0;
                showProgress(step);
                if (step.finished) { status.textContent = 'Finished. Reloading report…'; location.reload(); return; }
                if (step.failed) {
                    polling = null; setRunning(false);
                    if (resumeBtn) { resumeBtn.dataset.run = runId; resumeBtn.hidden = false;
                    resumeBtn.textContent = 'Resume failed run (' + step.done + ' / ' + step.total + ' saved)'; }
                    errorBox.textContent = 'The run failed after ' + step.done + ' / ' + step.total + ' prompts.' + (resumeBtn ? ' Press Resume to continue from the saved progress.' : '');
                    errorBox.hidden = false;
                    return;
                }
            } catch (e) {
                if (e.message !== 'poll' && misses === 0 && e.message.indexOf('session') !== -1) {
                    polling = null; setRunning(false); errorBox.textContent = e.message; errorBox.hidden = false; return;
                }
                if (++misses >= 5) {
                    polling = null; setRunning(false);
                    errorBox.textContent = 'Could not check progress. The run keeps going in the background — reload this page to see it.';
                    errorBox.hidden = false; return;
                }
            }
            await new Promise(function (r) { setTimeout(r, 2000); });
        }
    }
    async function start(mode) {
        errorBox.hidden = true; setRunning(true);
        status.textContent = 'Starting…';
        try {
            var started = await post(@json(route('admin.chat-evaluation.start')), {mode: mode, dataset: @json($dataset)});
            showProgress(started);
            await poll(started.run_id);
        } catch (e) {
            setRunning(false); errorBox.textContent = e.message; errorBox.hidden = false;
        }
    }
    async function resume() {
        errorBox.hidden = true; setRunning(true); resumeBtn.hidden = true;
        status.textContent = 'Re-queueing…';
        try {
            var started = await post(base + '/' + resumeBtn.dataset.run + '/resume');
            if (started.finished) { location.reload(); return; }
            showProgress(started);
            await poll(started.run_id);
        } catch (e) {
            setRunning(false); resumeBtn.hidden = false;
            errorBox.textContent = e.message; errorBox.hidden = false;
        }
    }
    if (resumeBtn) resumeBtn.addEventListener('click', resume);
    if (realBtn) realBtn.addEventListener('click', function () { start('real'); });
    if (stubBtn) stubBtn.addEventListener('click', function () { start('stub'); });
    // A run started earlier (maybe before this page was closed) is
    // still going: show its progress and keep polling.
    if (active) { setRunning(true); showProgress(active); poll(active.run_id); }
})();
</script>
@endsection
