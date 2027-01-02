@extends('admin.layout.master')

@section('title', 'Analytics')

@section('content')
    <div class="ltd-page-header">
        <div><span class="ltd-page-header__eyebrow">Reports &amp; Insights</span><h1>Analytics</h1><p class="text-muted mb-0">User growth, exam performance, and questions learners find difficult.</p></div>
    </div>

    <div class="ltd-panel mb-4">
        <form method="GET" action="{{ route('adminAnalytics') }}" class="form-inline">
            <label for="analytics-range" class="mr-2">Date range</label>
            <select id="analytics-range" name="range" class="form-control mr-2">
                @foreach($analyticsRanges as $days)
                    <option value="{{ $days }}" @selected($analyticsRange === $days)>Last {{ $days }} days</option>
                @endforeach
            </select>
            <button type="submit" class="btn btn-outline-primary">Apply</button>
            <span class="text-muted ml-2">Showing {{ $rangeStart->format('M j, Y') }} to today (Nepal time). Attempts, pass rate, missed questions and signups all use this range.</span>
        </form>
        <details class="mt-3">
            <summary><strong>How these numbers are counted</strong></summary>
            <ul class="small text-muted mb-0 mt-2">
                <li><strong>Pass rate</strong> is passed attempts divided by all attempts in the range. An attempt passes at {{ $passingScore }}% or above (the saved exam passing score).</li>
                <li><strong>Average score</strong> is the mean attempt score in the range; each attempt counts once, however many questions it had.</li>
                <li><strong>Active learners</strong> are distinct learners with at least one attempt in the range, out of all registered users shown next to it.</li>
                <li><strong>Frequently missed</strong> shows misses out of the attempts in the range where that question was answered.</li>
                <li><strong>Published question coverage</strong> is a snapshot of today (published out of all questions); it does not change with the date range. <strong>Answer-verified coverage</strong> is separate: verified means the answer key was checked, so a question can be published but not yet verified.</li>
                <li><strong>Answers by licence category</strong> counts answered questions in the range by the question's licence category (A/K, B, or Not categorised for general questions).</li>
                <li><strong>Mock exams completed</strong> and <strong>lesson bookings made</strong> count existing mock attempts and bookings created in the range; no extra tracking is collected.</li>
                <li><strong>Sessions completed</strong> is completed sessions out of sessions started in the range. <strong>Came back another day</strong> is active learners who completed attempts on at least two different Nepal days in the range.</li>
                @if($demoAdminScope ?? false)<li><strong>Demo:</strong> every number on this page comes from your demo copy only — the sample sessions seeded for the demo learners and the five demo accounts. Real learner results and real signups are hidden.</li>@else<li>Demo, test and admin/owner accounts are not counted in any number on this page.</li>@endif
            </ul>
        </details>
    </div>

    <div id="learning-performance">@include('admin.dashboard-components.learning-health')</div>
    <div class="ltd-analytics-chart">
        @include('admin.dashboard-components.signups-chart')
    </div>
@endsection
