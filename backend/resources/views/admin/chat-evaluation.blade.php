@extends('admin.layout.master')
@section('title', 'Chat Evaluation')
@section('content')
<div class="ltd-page-header">
    <div><span class="ltd-page-header__eyebrow">Monitoring</span><h1>Chat Evaluation</h1>
    <p class="text-muted mb-0">Frozen {{ $dataset }} {{ $total }}-prompt set{{ $dataset === 'v2' ? ' (Nepali, citations and prompt-injection attempts)' : '' }} scored against the question bank. Quote v1 and v2 separately, never blended. A real run uses about {{ $total }} Gemini calls (model {{ $model }}), counted under the chat_evaluation AI cap ({{ $caps['per_user_daily'] ?? '—' }}/admin/day, {{ $caps['global_daily'] ?? '—' }} global/day). It runs in small steps so it does not time out; keep this page open until it finishes.</p></div>
</div>

@if(!$configured)
<div class="alert alert-warning" role="alert">Gemini key is not configured on this server, so a real run cannot start. The stub run still validates the harness.</div>
@endif

<p class="btn-group" role="group" aria-label="Evaluation dataset">
    <a class="btn {{ $dataset === 'v1' ? 'btn-primary' : 'btn-outline-primary' }}" href="{{ route('admin.chat-evaluation') }}" @if($dataset === 'v1') aria-current="page" @endif>v1 · 40 English prompts</a>
    <a class="btn {{ $dataset === 'v2' ? 'btn-primary' : 'btn-outline-primary' }}" href="{{ route('admin.chat-evaluation', ['dataset' => 'v2']) }}" @if($dataset === 'v2') aria-current="page" @endif>v2 · 30 Nepali / citation / injection prompts</a>
</p>
<input type="hidden" id="evalCsrf" value="{{ csrf_token() }}">
<p>
    <button type="button" class="btn btn-primary" id="runReal" @disabled(!$configured)>Run real {{ $dataset }} evaluation (~{{ $total }} Gemini calls)</button>
    <button type="button" class="btn btn-secondary" id="runStub">Run {{ $dataset }} stub (no AI calls)</button>
    @if($resume)
    <button type="button" class="btn btn-success" id="resumeRun" data-run="{{ $resume['id'] }}" data-done="{{ $resume['done'] }}" data-total="{{ $resume['total'] }}">Resume stopped {{ $resume['dataset'] }} {{ $resume['mode'] }} run ({{ $resume['done'] }} / {{ $resume['total'] }} saved)</button>
    @endif
</p>
<div id="evalProgress" hidden>
    <p id="evalStatus" role="status">Starting…</p>
    <div class="progress" style="height:1.25rem"><div id="evalBar" class="progress-bar" role="progressbar" style="width:0%" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"></div></div>
</div>
<div id="evalError" class="alert alert-danger" role="alert" hidden></div>

<div id="evalReport">
@if($report)
    @include('admin.chat-evaluation-report', ['report' => $report])
@else
    <p class="text-muted">No {{ $dataset }} evaluation report yet. Run one above; the latest {{ $dataset }} report is stored and shown here on page load.</p>
@endif
</div>

<script>
(function () {
    var token = document.getElementById('evalCsrf').value;
    var progress = document.getElementById('evalProgress'), status = document.getElementById('evalStatus'),
        bar = document.getElementById('evalBar'), errorBox = document.getElementById('evalError');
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
                if (!res.ok) throw new Error(data.message || 'Something went wrong. Your progress so far is saved.');
                return data;
            } catch (e) {
                if (e.message === 'session') throw new Error('Your session expired. Progress is saved — sign in again and press Resume.');
                if (attempt === 2) throw new Error('Connection problem. Progress is saved — press Resume to continue.');
                await new Promise(function (r) { setTimeout(r, 2000); });
                try { await refreshToken(); } catch (_) {}
            }
        }
    }
    async function run(mode) {
        errorBox.hidden = true; progress.hidden = false;
        document.getElementById('runReal').disabled = true; document.getElementById('runStub').disabled = true; if (resumeBtn) resumeBtn.disabled = true;
        try {
            var started = mode === 'resume'
                ? {run_id: resumeBtn.dataset.run, total: +resumeBtn.dataset.total}
                : await post(@json(route('admin.chat-evaluation.start')), {mode: mode, dataset: @json($dataset)});
            status.textContent = 'Running… ' + (mode === 'resume' ? resumeBtn.dataset.done : 0) + ' / ' + started.total;
            while (true) {
                try { await refreshToken(); } catch (_) {}
                var step = await post(@json(url('/admin/chat-evaluation')) + '/' + started.run_id + '/chunk');
                var pct = Math.round(step.done_count / step.total * 100);
                bar.style.width = pct + '%'; bar.setAttribute('aria-valuenow', pct);
                status.textContent = 'Running… ' + step.done_count + ' / ' + step.total;
                if (step.finished) { status.textContent = 'Finished. Reloading report…'; location.reload(); return; }
            }
        } catch (e) {
            errorBox.textContent = e.message; errorBox.hidden = false;
            document.getElementById('runReal').disabled = false; document.getElementById('runStub').disabled = false; if (resumeBtn) resumeBtn.disabled = false;
        }
    }
    var resumeBtn = document.getElementById('resumeRun');
    if (resumeBtn) resumeBtn.addEventListener('click', function () { run('resume'); });
    document.getElementById('runReal').addEventListener('click', function () { run('real'); });
    document.getElementById('runStub').addEventListener('click', function () { run('stub'); });
})();
</script>
@endsection
