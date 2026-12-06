<?php
namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

class ResendMailTransportTest extends TestCase
{
    private function useResend(?string $key = 're_test_key'): void
    {
        config([
            'mail.default' => 'resend',
            'mail.mailers.resend.key' => $key,
            'mail.from.address' => 'noreply@learntodrive.example',
            'mail.from.name' => 'Learn to Drive',
        ]);
        Mail::forgetMailers();
    }

    public function test_resend_mailer_posts_to_http_api_with_bearer_key(): void
    {
        $this->useResend();
        Http::fake(['api.resend.com/*' => Http::response(['id' => 'email_123'], 200)]);

        Mail::raw('Reset your password: https://example.test/reset', function ($message) {
            $message->to('learner@example.test', 'Learner')
                ->cc('copy@example.test')
                ->replyTo('support@learntodrive.example')
                ->subject('Reset your password');
        });

        Http::assertSent(function ($request) {
            $data = $request->data();
            return $request->url() === 'https://api.resend.com/emails'
                && $request->hasHeader('Authorization', 'Bearer re_test_key')
                && str_contains($data['from'], 'noreply@learntodrive.example')
                && $data['to'] === ['"Learner" <learner@example.test>']
                && $data['cc'] === ['copy@example.test']
                && $data['reply_to'] === ['support@learntodrive.example']
                && $data['subject'] === 'Reset your password'
                && str_contains($data['text'], 'Reset your password')
                && ! isset($data['bcc']);
        });
    }

    public function test_resend_api_error_becomes_transport_exception(): void
    {
        $this->useResend();
        Http::fake(['api.resend.com/*' => Http::response(
            ['name' => 'validation_error', 'message' => 'Domain not verified'], 422)]);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessageMatches('/Domain not verified/');

        Mail::raw('Hello', fn ($message) => $message->to('learner@example.test')->subject('Hi'));
    }

    public function test_missing_api_key_fails_clearly_without_http_call(): void
    {
        $this->useResend(null);
        Http::fake();

        try {
            Mail::raw('Hello', fn ($message) => $message->to('learner@example.test')->subject('Hi'));
            $this->fail('Expected TransportException for missing RESEND_API_KEY.');
        } catch (TransportException $e) {
            $this->assertStringContainsString('RESEND_API_KEY', $e->getMessage());
        }
        Http::assertNothingSent();
    }
}
