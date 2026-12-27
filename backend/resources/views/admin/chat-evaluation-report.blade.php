<h2>Latest {{ $report['dataset_version'] ?? 'v1' }} report</h2>
<p>
    <strong>{{ $report['passed'] }}/{{ $report['total'] }} grounded-correct ({{ $report['grounded_correct_percent'] }}%)</strong> ·
    Refusals {{ $report['refusals_correct'] }}/{{ $report['refusals_total'] }} ·
    Hallucination flags {{ $report['hallucination_flags'] }}<br>
    Dataset {{ $report['dataset_version'] ?? 'v1' }} · Mode {{ $report['mode'] }} · Model {{ $report['model'] }} ·
    Finished {{ $report['finished_at_nepal'] ?? '—' }}
    @if(($report['mode'] ?? '') === 'stub')<br><em>Stub run validates the harness only; it is not a model-quality number.</em>@endif
</p>
<table class="table"><thead><tr><th>ID</th><th>Type</th><th>Prompt</th><th>Result</th><th>Answer / error</th></tr></thead><tbody>
@foreach($report['rows'] ?? [] as $row)
    <tr>
        <td>{{ $row['id'] }}</td><td>{{ $row['type'] }}</td><td>{{ $row['prompt'] ?? '' }}</td>
        <td>{{ !empty($row['pass']) ? 'Pass' : 'Fail' }}{{ !empty($row['hallucination']) ? ' · hallucination flag' : '' }}</td>
        <td>{{ $row['error'] ?? $row['answer'] ?? '' }}</td>
    </tr>
@endforeach
</tbody></table>
