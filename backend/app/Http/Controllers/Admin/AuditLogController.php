<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Support\AdminTable;
use App\Support\DemoPrivacy;
use Illuminate\Http\Request;

class AuditLogController extends Controller
{
    public function index(Request $request)
    {
        $demoAdmin = DemoPrivacy::isDemoAdmin();
        $logs = AdminTable::paginate(
            AuditLog::with('actor'),
            $request,
            // No subject_label/ip search for demo: labels carry user
            // names and searching them would confirm who exists.
            $demoAdmin ? ['event', 'subject_type'] : ['event', 'subject_type', 'subject_label', 'ip_address'],
            $demoAdmin ? ['id', 'event', 'subject_type', 'created_at'] : ['id', 'event', 'subject_type', 'subject_label', 'created_at'],
            [
                'event' => ['allowed' => ['created', 'updated', 'deleted', 'restored', 'permanently_deleted']],
                'subject_type' => ['allowed' => ['User', 'Question', 'Notice', 'GovernmentNoticeImport', 'AppSetting']],
            ]
        );

        if ($demoAdmin) {
            foreach ($logs->items() as $log) {
                DemoPrivacy::maskUser($log->actor);
                $log->subject_label = DemoPrivacy::maskSubjectLabel($log->subject_type, $log->subject_id, $log->subject_label);
                $log->ip_address = null;
                $log->user_agent = null;
            }
        }

        return view('admin.audit-logs.index', compact('logs'));
    }
}
