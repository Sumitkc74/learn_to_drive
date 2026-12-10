@extends('admin.layout.master')
@section('title', 'Chat Evaluation')
@section('content')
<div class="ltd-page-header">
    <div><span class="ltd-page-header__eyebrow">Monitoring</span><h1>Chat Evaluation</h1>
    <p class="text-muted mb-0">Frozen {{ $total }}-prompt set scored against the question bank. A real run uses about {{ $total }} Gemini calls (model {{ $model }}), counted under the chat_evaluation AI cap ({{ $caps['per_user_daily'] ?? '—' }}/admin/day, {{ $caps['global_daily'] ?? '—' }} global/day). It runs in small steps so it does not time out; keep this page open until it finishes.</p></div>
</div>

@if(!$configured)
<div class="alert alert-warning" role="alert">Gemini key is not configured on this server, so a real run cannot start. The stub run still validates the harness.</div>
@endif

<input type="hidden" id="evalCsrf" value="{{ csrf_token() }}">
<p>
    <button type="button" class="btn btn-primary" id="runReal" @disabled(!$configured)>Run real evaluation (~{{ $total }} Gemini calls)</button>
    <button type="button" class="btn btn-secondary" id="runStub">Run stub (no AI calls)</button>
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
    <p class="text-muted">No evaluation report yet. Run one above; the latest report is stored and shown here on page load.</p>
@endif
</div>

<script>
(function () {
    var token = document.getElementById('evalCsrf').value;
    var progress = document.getElementById('evalProgress'), status = document.getElementById('evalStatus'),
        bar = document.getElementById('evalBar'), errorBox = document.getElementById('evalError');
    async function post(url, body) {
        var res = await fetch(url, {method: 'POST', headers: {'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': token}, body: JSON.stringify(body || {})});
        var data = await res.json().catch(function () { return {}; });
        if (!res.ok) throw new Error(data.message || ('Request failed (' + res.status + ')'));
        return data;
    }
    async function run(mode) {
        errorBox.hidden = true; progress.hidden = false;
        document.getElementById('runReal').disabled = true; document.getElementById('runStub').disabled = true;
        try {
            var started = await post(@json(route('admin.chat-evaluation.start')), {mode: mode});
            status.textContent = 'Running… 0 / ' + started.total;
            while (true) {
                var step = await post(@json(url('/admin/chat-evaluation')) + '/' + started.run_id + '/chunk');
                var pct = Math.round(step.done_count / step.total * 100);
                bar.style.width = pct + '%'; bar.setAttribute('aria-valuenow', pct);
                status.textContent = 'Running… ' + step.done_count + ' / ' + step.total;
                if (step.finished) { status.textContent = 'Finished. Reloading report…'; location.reload(); return; }
            }
        } catch (e) {
            errorBox.textContent = e.message; errorBox.hidden = false;
            document.getElementById('runReal').disabled = false; document.getElementById('runStub').disabled = false;
        }
    }
    document.getElementById('runReal').addEventListener('click', function () { run('real'); });
    document.getElementById('runStub').addEventListener('click', function () { run('stub'); });
})();
</script>
@endsection
