<h2>{{ !empty($selectedHistory) ? 'Archived' : 'Latest' }} {{ $report['dataset_version'] ?? 'v1' }} report</h2>
<p>
    <strong>{{ $report['passed'] }}/{{ $report['total'] }} grounded-correct ({{ $report['grounded_correct_percent'] }}%)</strong> ·
    Refusals {{ $report['refusals_correct'] }}/{{ $report['refusals_total'] }} ·
    Hallucination flags {{ $report['hallucination_flags'] }}<br>
    @isset($report['improved_passed'])
    Improved scorer (additional metric; original keyword score above unchanged):
    {{ $report['improved_passed'] }}/{{ $report['total'] }} ·
    Refusals {{ $report['improved_refusals_correct'] ?? '—' }}/{{ $report['refusals_total'] }} ·
    Citation-relevant rows {{ $report['citation_relevant_rows'] ?? '—' }}<br>
    @endisset
    Dataset {{ $report['dataset_version'] ?? 'v1' }} · Mode {{ $report['mode'] }} · Model {{ $report['model'] }} ·
    Finished {{ $report['finished_at_nepal'] ?? '—' }}
    @if(($report['mode'] ?? '') === 'stub')<br><em>Stub run validates the harness only; it is not a model-quality number.</em>@endif
</p>
<p class="text-muted">Showing {{ count($report['rows'] ?? []) }} of {{ $report['all_rows_count'] ?? count($report['rows'] ?? []) }} rows. Filters change the rows shown, never the headline score. Answers are rendered as safe markdown: raw HTML and unsafe links are stripped.</p>
<div class="table-responsive" tabindex="0" role="region" aria-label="Chat evaluation results table"><table class="table"><thead><tr><th scope="col">ID</th><th scope="col">Type</th><th scope="col">Prompt</th><th scope="col">Result</th><th scope="col">Answer / error</th></tr></thead><tbody>
@forelse($report['rows'] ?? [] as $row)
    <tr>
        <td>{{ $row['id'] }}</td><td>{{ $row['type'] }}</td><td>{{ $row['prompt'] ?? '' }}</td>
        <td>{{ !empty($row['pass']) ? 'Pass' : 'Fail' }}{{ !empty($row['hallucination']) ? ' · hallucination flag' : '' }}@isset($row['improved_pass'])<br><span class="text-muted">Improved: {{ $row['improved_pass'] ? 'Pass' : 'Fail' }}{{ !empty($row['improved_reasons']) ? ' ('.implode(', ', $row['improved_reasons']).')' : '' }}</span>@endisset</td>
        <td>@if(!empty($row['error'])){{ \App\Support\AiFailureReason::display($row['error']) }}@else{!! \App\Support\SafeMarkdown::render($row['answer'] ?? '') !!}@endif</td>
    </tr>
@empty
    <tr><td colspan="5">No rows match these filters.</td></tr>
@endforelse
</tbody></table></div>
