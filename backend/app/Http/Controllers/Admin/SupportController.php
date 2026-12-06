<?php
namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SupportTicket;
use App\Support\AdminTable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;

class SupportController extends Controller
{
    public function index(Request $request)
    {
        $tickets = AdminTable::paginate(SupportTicket::with('user'), $request, ['subject', 'message', 'requester_email'],
            ['id', 'subject', 'status', 'created_at', 'updated_at'],
            ['status' => ['allowed' => SupportTicket::STATUSES], 'type' => ['allowed' => SupportTicket::TYPES]]);
        return view('admin.support.index', compact('tickets'));
    }
    public function show(SupportTicket $ticket)
    {
        $ticket->load('user');
        $replies = $ticket->replies()->paginate(30);
        return view('admin.support.show', compact('ticket', 'replies'));
    }
    public function update(Request $request, SupportTicket $ticket)
    {
        $data = $request->validate(['status' => ['required', Rule::in(SupportTicket::STATUSES)], 'message' => ['nullable', 'string', 'max:5000']]);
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
            if (!empty($data['message'])) {
                $record->replies()->create(['message' => $data['message'], 'user_id' => $request->user()->id, 'author_role' => 'Admin']);
            }
            $record->forceFill(['status' => $data['status'], 'updated_at' => now()])->save();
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
