<?php

namespace App\Mail\Transport;

use Illuminate\Support\Facades\Http;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\MessageConverter;

/**
 * Resend HTTP API transport (https://api.resend.com/emails).
 *
 * Render's free tier blocks outbound SMTP, so production mail goes over
 * HTTPS instead. Implemented directly on Laravel's HTTP client rather
 * than resend/resend-php: the package is not in composer.lock and this
 * keeps the deploy free of a new dependency. Selected with
 * MAIL_MAILER=resend and RESEND_API_KEY set in the environment.
 */
class ResendTransport extends AbstractTransport
{
    public function __construct(
        protected ?string $apiKey,
        protected string $endpoint = 'https://api.resend.com/emails',
        protected int $timeout = 10,
    ) {
        parent::__construct();
    }

    protected function doSend(SentMessage $message): void
    {
        if (empty($this->apiKey)) {
            throw new TransportException(
                'Resend mail transport is not configured: set RESEND_API_KEY (and MAIL_MAILER=resend) in the environment.'
            );
        }

        $email = MessageConverter::toEmail($message->getOriginalMessage());
        $envelope = $message->getEnvelope();

        $headers = [];
        $bypass = ['from', 'to', 'cc', 'bcc', 'reply-to', 'sender', 'subject', 'content-type'];
        foreach ($email->getHeaders()->all() as $name => $header) {
            if (! in_array($name, $bypass, true)) {
                $headers[$header->getName()] = $header->getBodyAsString();
            }
        }

        $attachments = [];
        foreach ($email->getAttachments() as $attachment) {
            $prepared = $attachment->getPreparedHeaders();
            $item = [
                'filename' => $prepared->getHeaderParameter('Content-Disposition', 'filename') ?: 'attachment',
                'content' => base64_encode($attachment->getBody()),
                'content_type' => $prepared->get('Content-Type')?->getBody(),
            ];
            if ($prepared->getHeaderBody('Content-Disposition') === 'inline') {
                $item['content_id'] = $attachment->hasContentId()
                    ? $attachment->getContentId()
                    : $item['filename'];
            }
            $attachments[] = array_filter($item, fn ($v) => $v !== null && $v !== '');
        }

        $payload = array_filter([
            'from' => $envelope->getSender()->toString(),
            'to' => $this->stringify($this->recipients($email, $envelope)),
            'cc' => $this->stringify($email->getCc()),
            'bcc' => $this->stringify($email->getBcc()),
            'reply_to' => $this->stringify($email->getReplyTo()),
            'subject' => $email->getSubject(),
            'html' => $email->getHtmlBody(),
            'text' => $email->getTextBody(),
            'headers' => $headers,
            'attachments' => $attachments,
        ], fn ($v) => $v !== null && $v !== '' && $v !== []);

        try {
            $response = Http::withToken($this->apiKey)
                ->acceptJson()
                ->timeout($this->timeout)
                ->post($this->endpoint, $payload);
        } catch (\Throwable $e) {
            throw new TransportException(
                'Request to Resend API failed. Reason: '.$e->getMessage(),
                0,
                $e,
            );
        }

        if (! $response->successful()) {
            $reason = $response->json('message') ?: $response->json('name') ?: 'HTTP '.$response->status();
            throw new TransportException(
                sprintf('Request to Resend API failed (HTTP %d). Reason: %s.', $response->status(), $reason),
                $response->status(),
            );
        }

        if ($id = $response->json('id')) {
            $email->getHeaders()->addHeader('X-Resend-Email-ID', (string) $id);
        }
    }

    /** Envelope recipients minus cc/bcc (Resend takes those separately). */
    protected function recipients($email, Envelope $envelope): array
    {
        $copied = array_map(
            fn (Address $a) => $a->getAddress(),
            array_merge($email->getCc(), $email->getBcc()),
        );

        return array_values(array_filter(
            $envelope->getRecipients(),
            fn (Address $a) => ! in_array($a->getAddress(), $copied, true),
        ));
    }

    protected function stringify(array $addresses): array
    {
        return array_map(fn (Address $a) => $a->toString(), $addresses);
    }

    public function __toString(): string
    {
        return 'resend';
    }
}
