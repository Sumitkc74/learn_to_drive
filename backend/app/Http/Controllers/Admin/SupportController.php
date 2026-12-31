<?php
namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SupportTicket;
use App\Support\AdminTable;
use App\Support\DemoPrivacy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;

class SupportController extends Controller
{
    public function index(Request $request)
    {
        $demoAdmin = DemoPrivacy::isDemoAdmin();
        // Demo admin: searching subject/message/requester would confirm
        // a real person's words or email exist, so only the type field.
        // The list never renders the message body; leave it (and the
        // full user row) out of the page query. Search still matches
        // on the message column in SQL.
        $tickets = AdminTable::paginate(SupportTicket::select(['id', 'user_id', 'subject', 'type', 'status', 'requester_email', 'created_at', 'updated_at'])
            ->with('user:id,name'), $request,
            $demoAdmin ? ['type'] : ['subject', 'message', 'requester_email'],
            $demoAdmin ? ['id', 'status', 'created_at', 'updated_at'] : ['id', 'subject', 'status', 'created_at', 'updated_at'],
            ['status' => ['allowed' => SupportTicket::STATUSES], 'type' => ['allowed' => SupportTicket::TYPES]]);
        if ($demoAdmin) {
            foreach ($tickets->items() as $ticket) {
                DemoPrivacy::maskSupportTicket($ticket);
            }
        }
        return view('admin.support.index', compact('tickets'));
    }
    public function show(SupportTicket $ticket)
    {
        $ticket->load('user');
        $replies = $ticket->replies()->paginate(30);
        if (DemoPrivacy::isDemoAdmin()) {
            DemoPrivacy::maskSupportTicket($ticket, $replies->items());
        }
        return view('admin.support.show', compact('ticket', 'replies'));
    }
    public function update(Request $request, SupportTicket $ticket)
    {
        $data = $request->validate(['status' => ['required', Rule::in(SupportTicket::STATUSES)], 'message' => ['nullable', 'string', 'max:5000'],
            'resolution_type' => ['nullable', Rule::in(SupportTicket::RESOLUTIONS)],
            'unpublish_question' => ['nullable', 'boolean']]);
        $data['message'] = isset($data['message']) ? trim($data['message']) : null;
        DB::transaction(function () use ($request, $ticket, $data) {
            $record = SupportTicket::lockForUpdate()->findOrFail($ticket->id);
            // Guard silent transitions: resolving a brand-new ticket, or
            // reopening a resolved one, requires a reply explaining it.
            // (New -> In Progress and In Progress -> Resolved stay
            // reply-optional, as before.)
            $needsReply = ($record->status === 'New' && $data['status'] === 'Resolved')
                || ($record->status === 'Resolved' && $data['status'] !== 'Resolved');
            if ($needsReply && empty($data['message'])) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'message' => $record->status === 'Resolved'
                        ? 'Add a reply explaining why this resolved ticket is being reopened.'
                        : 'Add a reply before resolving a new ticket.',
                ]);
            }
            // Reported content needs a structured outcome, not just
            // "Resolved": what was decided about the content itself.
            if ($record->type === 'Content report' && $data['status'] === 'Resolved'
                && empty($data['resolution_type']) && empty($record->resolution_type)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'resolution_type' => 'Choose a resolution outcome for this content report.',
                ]);
            }
            if (!empty($data['message'])) {
                $record->replies()->create(['message' => $data['message'], 'user_id' => $request->user()->id, 'author_role' => 'Admin']);
            }
            $fill = ['status' => $data['status'], 'updated_at' => now()];
            if ($data['status'] === 'Resolved') {
                $fill['resolution_type'] = $data['resolution_type'] ?? $record->resolution_type;
                $fill['resolved_by'] = $request->user()->id;
                $fill['resolved_at'] = now();
            } elseif ($record->status === 'Resolved') {
                // Reopening clears the outcome so reports never show a
                // stale resolution on an open ticket.
                $fill['resolution_type'] = null;
                $fill['resolved_by'] = null;
                $fill['resolved_at'] = null;
            }
            $record->forceFill($fill)->save();
            // Optional one-step fix for a reported question: pull it
            // from learners and send it back through review.
            if (!empty($data['unpublish_question']) && $record->content_type === 'question' && $record->content_id) {
                $question = \App\Models\Question::find($record->content_id);
                if ($question && $question->status === 'Published') {
                    $question->forceFill(['status' => 'Draft', 'review_state' => 'changes_requested'])->save();
                    app(\App\Services\ContentApprovalWorkflow::class)->record(
                        $question, 'approved', 'changes_requested', $request->user()->id,
                        'Unpublished from content report #'.$record->id
                        .(!empty($fill['resolution_type']) ? ' ('.$fill['resolution_type'].')' : ''));
                }
            }
        });
        // Tickets outlive deleted accounts ("Former user"); notifying a
        // deleted user_id would violate the notifications foreign key.
        if (!empty($data['message']) && $ticket->user_id && \App\Models\User::whereKey($ticket->user_id)->exists()) \App\Services\SchoolNotifications::send($ticket->user_id, 'The admin team replied to your support request.', 'ticket', route('learn.support.show', $ticket));
        // A public request (e.g. data deletion) has no account to
        // notify in-app, so the reply goes to the requester by email.
        // Status-only updates send nothing.
        if (!empty($data['message']) && !$ticket->user_id && $ticket->requester_email && filter_var($ticket->requester_email, FILTER_VALIDATE_EMAIL)) {
            try {
                Mail::to($ticket->requester_email)->send(new \App\Mail\SupportTicketReply($ticket, $data['message']));
            } catch (\Throwable $e) {
                // The reply is already saved; a mail failure must not
                // fail the update and invite a duplicate reply.
                report($e);
            }
        }
        return back()->with('success', 'Support ticket updated.');
    }
}
