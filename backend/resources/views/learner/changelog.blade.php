@extends('learner.layout')
@section('title',__('Changelog'))
@section('description', __('Major changes to Learn to Drive, newest first.'))
@section('content')
<div class="page-heading"><p class="eyebrow">{{ __('WHAT IS NEW') }}</p><h1>{{ __('Changelog') }}</h1><p class="lead">{{ __('Major changes to Learn to Drive, newest first. Only changes with a recorded date are listed.') }}</p></div>
<div class="card"><div class="prose">
<h2 class="legal-heading">{{ __('December 24, 2026') }}</h2>
<ul>
<li>{{ __('Question corrections: the full DoTM question-bank review is complete, with 1,116 published questions. The 17 previously malformed questions were repaired from the DoTM bank or replaced, and malformed extractions are now held as Draft instead of publishing.') }}</li>
<li>{{ __('Demo isolation: one click creates your own isolated demo account, so reviewers cannot see or affect each other or real users. The demo admin is read-only, demo accounts cannot make real payments, and demo data never counts as real users or revenue.') }}</li>
<li>{{ __('Lighthouse mobile scores recorded for the schools page (99 / 100 / 96 / 100) and the demo page (100 in each category).') }}</li>
</ul>
<h2 class="legal-heading">{{ __('December 23, 2026') }}</h2>
<ul>
<li>{{ __('Downloadable offline learning pack: published questions, traffic signs and notices in one file that works without internet, with sign diagrams embedded. Public content only — no personal data in the pack.') }}</li>
<li>{{ __('Test coverage measured in CI: 89.34% of lines (8,628 / 9,658).') }}</li>
</ul>
<h2 class="legal-heading">{{ __('December 7, 2026') }}</h2>
<ul>
<li>{{ __('Frozen 40-prompt evaluation set added for the AI study chat, with a deterministic stub run in CI.') }}</li>
</ul>
<h2 class="legal-heading">{{ __('December 2026') }}</h2>
<ul>
<li>{{ __('School directory performance work: schools page server response about 4.6s to 0.57–0.88s, school detail page 45.9s to 0.51–0.92s on the live demo.') }}</li>
<li>{{ __('Demo hosting moved to Northflank with Aiven PostgreSQL and Cloudflare R2 for media and backups.') }}</li>
</ul>
<h2 class="legal-heading">{{ __('November 1, 2026') }}</h2>
<ul>
<li>{{ __('Mobile package renamed to learn_to_drive; dependencies updated for security alerts.') }}</li>
<li>{{ __('First free demo deployment setup with a Docker image and Aiven database.') }}</li>
</ul>
<h2 class="legal-heading">{{ __('October 30, 2026') }}</h2>
<ul>
<li>{{ __('Backend and mobile feature update.') }}</li>
</ul>
</div></div>
@endsection
