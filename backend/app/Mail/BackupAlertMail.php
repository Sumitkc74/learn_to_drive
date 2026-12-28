<?php
namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

// Owner alert for an overdue/missing/failed backup (BackupAlert).
class BackupAlertMail extends Mailable
{
    public function __construct(
        public string $alertSubject,
        public string $alertBody,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: '[Learn to Drive] '.$this->alertSubject);
    }

    public function content(): Content
    {
        return new Content(text: 'emails.backup-alert');
    }
}
