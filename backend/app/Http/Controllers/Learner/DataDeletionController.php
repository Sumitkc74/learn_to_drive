<?php
namespace App\Http\Controllers\Learner;
use App\Models\SupportTicket;
use App\Models\User;
use Illuminate\Http\Request;
class DataDeletionController extends \App\Http\Controllers\Controller {
    public function form() { return view('learner.data-deletion'); }
    public function store(Request $request) {
        $data=$request->validate([
            'email'=>'required|email|max:255',
            'details'=>'required|string|max:5000',
            // Honeypot: real learners never fill this hidden field.
            'website'=>'nullable|string|max:0',
        ]);
        // Deliberately do not look up or link an account: the response
        // must not reveal whether one exists, and an unverified request
        // must not attach itself to someone else's account. Admin
        // verifies identity by email before deleting anything.
        SupportTicket::create([
            'user_id'=>null,
            'requester_email'=>User::normalizeEmail($data['email']),
            'type'=>'Data deletion',
            'subject'=>'Data deletion request',
            'message'=>$data['details'],
            'status'=>'New',
        ]);
        return redirect()->route('learn.data-deletion')
            ->with('success',__('Your request has been received. We will contact you at the email you gave us to verify it before deleting anything.'));
    }
}
