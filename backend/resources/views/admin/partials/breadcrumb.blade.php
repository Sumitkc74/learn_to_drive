{{-- Shared admin breadcrumb: one consistent trail on every admin page, built
     from the URL segments so pages do not need their own copy. Record IDs
     (numeric, UUID, or long hash segments) are skipped as crumbs but kept in
     the accumulated path so intermediate links stay correct; a trailing ID
     gets a generic "Details" current crumb. The last crumb is the current
     page and is never a link. The "/" separator is CSS generated content
     with empty alternative text (see .ltd-breadcrumb in admin-theme.css),
     so screen readers do not announce it. --}}
@php
    // Every static admin URL segment (routes/web.php) plus the dynamic
    // values that appear as segments (bulk-import types, settings
    // sections, content-screening kinds). Labels match the sidebar.
    $breadcrumbLabels = [
        'add' => 'Add',
        'add-exam-information' => 'Add Exam Information',
        'add-exam-paper' => 'Add Question Bank',
        'add-notice' => 'Add Notice',
        'add-question' => 'Add Question',
        'add-traffic-sign' => 'Add Traffic Sign',
        'add-tutorial' => 'Add Tutorial',
        'add-user' => 'Add User',
        'add-vision-test' => 'Add Vision Test',
        'ai-chat' => 'AI Chat',
        'ai-usage' => 'AI Usage',
        'analytics' => 'Analytics',
        'approve' => 'Approve',
        'archive' => 'Archive',
        'attempts' => 'Payment Attempts',
        'audit-logs' => 'Audit Log',
        'backups' => 'Backups',
        'bulk-delete-exam-information' => 'Bulk Delete Exam Information',
        'bulk-delete-exam-papers' => 'Bulk Delete Question Banks',
        'bulk-delete-notices' => 'Bulk Delete Notices',
        'bulk-delete-questions' => 'Bulk Delete Questions',
        'bulk-delete-traffic-signs' => 'Bulk Delete Traffic Signs',
        'bulk-delete-tutorials' => 'Bulk Delete Tutorials',
        'bulk-delete-vision-tests' => 'Bulk Delete Vision Tests',
        'bulk-import' => 'CSV / Excel Imports',
        'cancel' => 'Cancel',
        'chat-evaluation' => 'Chat Evaluation',
        'check-revision' => 'Check for Updates',
        'content-readiness' => 'Content Readiness',
        'content-screening' => 'Content Screening',
        'content-versions' => 'Version History',
        'delete' => 'Delete',
        'delete-exam-information' => 'Delete Exam Information',
        'delete-exam-paper' => 'Delete Question Bank',
        'delete-notice' => 'Delete Notice',
        'delete-question' => 'Delete Question',
        'delete-traffic-sign' => 'Delete Traffic Sign',
        'delete-tutorial' => 'Delete Tutorial',
        'delete-user' => 'Delete User',
        'delete-vision-test' => 'Delete Vision Test',
        'demo-scenarios' => 'Demo Scenarios',
        'download' => 'Download',
        'edit' => 'Edit',
        'edit-exam-information' => 'Edit Exam Information',
        'edit-exam-paper' => 'Edit Question Bank',
        'edit-notice' => 'Edit Notice',
        'edit-question' => 'Edit Question',
        'edit-traffic-sign' => 'Edit Traffic Sign',
        'edit-tutorial' => 'Edit Tutorial',
        'edit-user' => 'Edit User',
        'edit-vision-test' => 'Edit Vision Test',
        'email' => 'Email',
        'exam-information' => 'Exam Information',
        'exam-paper' => 'Question Bank',
        'exam-papers' => 'Question Banks',
        'extract' => 'Extract Questions',
        'extraction-runs' => 'Extraction Runs',
        'fetch' => 'Fetch',
        'file' => 'File',
        'finish' => 'Finish',
        'general' => 'General',
        'government-notices' => 'Government Notices',
        'grant-free' => 'Grant Free Premium',
        'health' => 'Health',
        'image' => 'Profile Photo',
        'import' => 'Import',
        'import-history' => 'Import History',
        'import-progress' => 'Import Progress',
        'insert-exam-information' => 'Add Exam Information',
        'insert-exam-paper' => 'Add Question Bank',
        'insert-notice' => 'Add Notice',
        'insert-question' => 'Add Question',
        'insert-traffic-sign' => 'Add Traffic Sign',
        'insert-tutorial' => 'Add Tutorial',
        'insert-user' => 'Add User',
        'insert-vision-test' => 'Add Vision Test',
        'keepalive' => 'Keepalive',
        'learning' => 'Learning Content',
        'learning-content' => 'Learning Content',
        'lesson-bookings' => 'Lesson bookings',
        'lessons' => 'Lessons',
        'manual-approve' => 'Approve Payment',
        'manual-reject' => 'Reject Payment',
        'media' => 'Media',
        'media-library' => 'Media Library',
        'name' => 'Name',
        'notice' => 'Notice',
        'notices' => 'Notices',
        'notices-export' => 'Export Notices',
        'notices-import' => 'Import Notices',
        'notices-trash' => 'Notices Trash',
        'ocr' => 'Read Text (OCR)',
        'page' => 'Page Preview',
        'password' => 'Password',
        'payments' => 'Premium Payments',
        'pdf-questions' => 'Question Extraction',
        'pdf-translations' => 'Translations',
        'phone' => 'Phone',
        'premium-payments' => 'Premium Payments',
        'preview' => 'Preview',
        'profile-settings' => 'Profile Settings',
        'propose-rates' => 'Propose Rates',
        'question-bank' => 'Question Bank Settings',
        'question-banks' => 'Question Banks',
        'question-translation' => 'Question Translation',
        'questions' => 'Questions',
        'questions-export' => 'Export Questions',
        'questions-import' => 'Import Questions',
        'questions-trash' => 'Questions Trash',
        'reactivate' => 'Reactivate',
        'record-manual' => 'Record Manual Payment',
        'refund' => 'Refund',
        'reject' => 'Reject',
        'reset' => 'Reset',
        'restore' => 'Restore',
        'resume' => 'Resume Run',
        'retry' => 'Retry',
        'retry-failed' => 'Retry Failed',
        'retry-flagged' => 'Retry Flagged',
        'revenue-exclusion' => 'Revenue Exclusion',
        'review' => 'Review',
        'review-history' => 'Review History',
        'review-operations' => 'Review Operations',
        'runs' => 'Extraction Runs',
        'scan' => 'Scan',
        'school-memberships' => 'School Memberships',
        'school-payments' => 'School Payments',
        'schools' => 'Driving Schools',
        'scraping-sources' => 'Scraping Sources',
        'screenshot' => 'Payment Proof',
        'search' => 'Search',
        'settings' => 'Application Settings',
        'signs' => 'Traffic Signs',
        'start' => 'Start Run',
        'status' => 'Run Status',
        'storage-check' => 'Storage Check',
        'support' => 'Support & Feedback',
        'suspend' => 'Suspend',
        'template' => 'Template',
        'tokens' => 'Sign-in Tokens',
        'traffic-signs' => 'Traffic Signs',
        'translate' => 'Translate',
        'trash' => 'Trash',
        'tutorials' => 'Tutorials',
        'unarchive' => 'Unarchive',
        'update-exam-information' => 'Edit Exam Information',
        'update-exam-paper' => 'Edit Question Bank',
        'update-notice' => 'Edit Notice',
        'update-question' => 'Edit Question',
        'update-traffic-sign' => 'Edit Traffic Sign',
        'update-tutorial' => 'Edit Tutorial',
        'update-user' => 'Edit User',
        'update-vision-test' => 'Edit Vision Test',
        'upload-pdf' => 'Upload PDF',
        'uploads' => 'Uploads',
        'users' => 'Users',
        'verification' => 'Verification',
        'verification-code' => 'Verification Code',
        'verification-notification' => 'Verification Email',
        'verify' => 'Verify',
        'vision' => 'Vision Tests',
        'vision-tests' => 'Vision Tests',
        'website-import' => 'Import from Website',
    ];
    $breadcrumbIsId = fn (string $segment): bool => is_numeric($segment)
        || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $segment) === 1
        || preg_match('/^[0-9a-f]{32,}$/i', $segment) === 1;
    $breadcrumbSegments = request()->segments();
    $breadcrumbCrumbs = [];
    $breadcrumbPath = '';
    $breadcrumbLastSegment = null;
    foreach ($breadcrumbSegments as $index => $segment) {
        // IDs stay in the path so links to deeper crumbs keep working
        // (e.g. /admin/learning-content/5/questions), they just do not
        // become crumbs of their own.
        $breadcrumbPath .= '/' . $segment;
        if ($segment === 'admin') {
            $breadcrumbCrumbs[] = ['label' => 'Home', 'url' => '/admin'];
            continue;
        }
        if ($breadcrumbIsId($segment)) {
            // A record page (/admin/users/5, /admin/support/5, a UUID run
            // page) still needs a current-page crumb; an ID in the middle
            // (/admin/schools/5/edit) needs none, and neither does one
            // after an action segment (/admin/edit-user/5 is already
            // "Edit User").
            $afterAction = $breadcrumbLastSegment === null
                || preg_match('/^(add|edit|delete|insert|update|bulk-delete)-/', $breadcrumbLastSegment) === 1
                || in_array($breadcrumbLastSegment, ['admin', 'verify'], true);
            if ($index === count($breadcrumbSegments) - 1 && count($breadcrumbCrumbs) > 1 && ! $afterAction) {
                $breadcrumbCrumbs[] = ['label' => 'Details', 'url' => null];
            }
            continue;
        }
        $breadcrumbLastSegment = $segment;
        $breadcrumbCrumbs[] = [
            'label' => $breadcrumbLabels[$segment] ?? ucwords(str_replace('-', ' ', $segment)),
            'url' => $breadcrumbPath,
        ];
    }
    if (count($breadcrumbCrumbs) === 1) {
        $breadcrumbCrumbs[] = ['label' => 'Dashboard', 'url' => null];
    }
@endphp
@if(count($breadcrumbCrumbs) > 1)
<nav aria-label="Breadcrumb" class="ltd-global-breadcrumb">
    <ol class="ltd-breadcrumb">
        @foreach($breadcrumbCrumbs as $index => $crumb)
            @if($index === count($breadcrumbCrumbs) - 1)
                <li aria-current="page">{{ $crumb['label'] }}</li>
            @else
                <li><a href="{{ $crumb['url'] }}">{{ $crumb['label'] }}</a></li>
            @endif
        @endforeach
    </ol>
</nav>
@endif
