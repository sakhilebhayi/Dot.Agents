<?php

namespace Tests\Feature\Notifications;

use App\Mail\PersonInvitationEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Psr\Log\AbstractLogger;
use Tests\TestCase;

/** E-08: production refuses a mailer that drops mail, and the log mailer never writes a body. */
class MailTransportSafetyTest extends TestCase
{
    use RefreshDatabase;

    public function test_ready_fails_in_production_on_a_log_or_array_mailer(): void
    {
        foreach (['log', 'array'] as $mailer) {
            config(['mail.default' => $mailer]);
            $this->app['env'] = 'production';

            $response = $this->getJson('/ready');

            $response->assertStatus(503)->assertJsonPath('checks.mail.ok', false)->assertJsonPath('checks.mail.transport', $mailer);
        }
    }

    public function test_ready_accepts_a_real_mailer_in_production_and_anything_elsewhere(): void
    {
        $this->app['env'] = 'production';
        config(['mail.default' => 'smtp']);
        $this->getJson('/ready')->assertJsonPath('checks.mail.ok', true);

        $this->app['env'] = 'testing';
        config(['mail.default' => 'log']);
        $this->getJson('/ready')->assertJsonPath('checks.mail.ok', true);
    }

    public function test_the_log_mailer_writes_recipients_and_subject_but_never_the_body(): void
    {
        $logger = new class extends AbstractLogger
        {
            public array $lines = [];

            public function log($level, $message, array $context = []): void
            {
                $this->lines[] = $message.' '.json_encode($context);
            }
        };
        Log::shouldReceive('channel')->andReturn($logger);
        config(['mail.default' => 'log']);
        Mail::purge('log');

        Mail::to('sipho@example.test')->send(new PersonInvitationEmail('Acme', 'Thandi', 'member', 'https://agents.test/invitations/secret-token-123'));

        $written = implode("\n", $logger->lines);
        $this->assertStringContainsString('sipho@example.test', $written);
        $this->assertStringContainsString('Join Acme on Dot.Agents', $written);
        $this->assertStringNotContainsString('secret-token-123', $written);
        $this->assertStringNotContainsString('invited you', $written);
    }
}
