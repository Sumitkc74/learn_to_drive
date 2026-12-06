<?php
namespace App\Mail;

use App\Models\SupportTicket;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

// Reply to a public support request (e.g. data deletion) that has no
// account to notify in-app; sent to the requester_email on the ticket.
class SupportTicketReply extends Mailable
{
    public function __construct(
        public SupportTicket $ticket,
        public string $message,
    ) {}

    public function envelope(): Envelope
    {
        $subject = trim(preg_replace('/\s+/', ' ', (string) $this->ticket->subject));
        return new Envelope(subject: 'Re: '.($subject !== '' ? $subject : 'Your support request'));
    }

    public function content(): Content
    {
        return new Content(text: 'emails.support-ticket-reply');
    }
}
