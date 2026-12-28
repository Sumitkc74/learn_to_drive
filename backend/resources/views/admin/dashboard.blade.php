@extends('admin.layout.master')

@section('title', 'Dashboard')

@section('content')
    <div class="ltd-page-header">
        <div>
            <span class="ltd-page-header__eyebrow">Admin Panel</span>
            <h1>Dashboard</h1>
            <p class="text-muted mb-0">Review incoming content, prepare drafts, and respond to users.</p>
        </div>
    </div>

    @if(config('demo.scenarios_enabled') && !\App\Support\DemoPrivacy::isDemoAdmin())
    <div class="card mb-3"><div class="card-body d-flex flex-wrap align-items-center" style="gap:12px">
        <div style="flex:1 1 320px">
            <strong>Reviewer demo sample data</strong>
            <p class="text-muted mb-0">Reset only the sample courses, waitlist, private-session proposal, and demo accounts to their fresh state for the next reviewer. Real schools, learner accounts, and content are not touched.</p>
        </div>
        <form method="POST" action="{{ route('admin.demo-scenarios.reset') }}">@csrf
            <button type="submit" class="btn btn-warning" data-confirm="Reset the reviewer demo sample data? Scenario courses return to fresh dates and demo accounts are cleared. Real schools, learner accounts, and content stay intact." data-confirm-label="Reset demo data">Reset demo data</button>
        </form>
    </div></div>
    @endif

    {{-- Urgent work first, money last: alerts and review queues need
         action today; totals and revenue are reference numbers. --}}
    <h2 class="ltd-panel__title">Needs attention</h2>
    @include('admin.dashboard-components.import-alerts')
    @include('admin.dashboard-components.start-here')
    @include('admin.dashboard-components.review-workload')
    @include('admin.dashboard-components.readiness-health')
    @include('admin.dashboard-components.chat-failures')
    @include('admin.dashboard-components.link-check')

    <h2 class="ltd-panel__title">At a glance</h2>
    @include('admin.dashboard-components.stat-boxes')
    @include('admin.dashboard-components.recent-activity')

    <h2 class="ltd-panel__title">Money</h2>
    @include('admin.dashboard-components.revenue')
@endsection
