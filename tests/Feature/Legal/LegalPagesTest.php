<?php

namespace Tests\Feature\Legal;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** EA-2 D-04: the legal pages name addresses the business owns, read from config/legal.php. */
class LegalPagesTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function pages(): array
    {
        return ['privacy policy' => ['/policy'], 'terms' => ['/terms']];
    }

    #[DataProvider('pages')]
    public function test_a_legal_page_names_only_addresses_the_business_owns(string $path): void
    {
        $response = $this->get($path)->assertOk();

        $response->assertDontSee('dotagents.com');
        $response->assertSee('Last updated: December 29, 2026');
        $response->assertSee(config('legal.emails.privacy'));
        $response->assertSee(config('legal.emails.security'));
        $response->assertSee(config('legal.emails.support'));
        $response->assertSee('agents.infodot.co.za');
    }

    #[DataProvider('pages')]
    public function test_the_addresses_change_with_config_alone(string $path): void
    {
        config(['legal.emails.privacy' => 'popia@example.test', 'legal.emails.security' => 'sec@example.test', 'legal.emails.support' => 'help@example.test']);

        $this->get($path)->assertOk()
            ->assertSee('popia@example.test')->assertSee('sec@example.test')->assertSee('help@example.test')
            ->assertDontSee('privacy@infodot.co.za');
    }

    public function test_the_policy_names_every_model_provider_and_the_real_retention_periods(): void
    {
        config(['agents.retention.runs_days' => 365, 'agents.retention.usage_events_days' => 400]);

        $this->get('/policy')->assertOk()
            ->assertSee('Anthropic')->assertSee('OpenAI')->assertSee('Google')
            ->assertSee('section 72')
            ->assertSee('Information Officer')
            ->assertSee('365 days after the run finished')
            ->assertSee('400 days after the run finished')
            ->assertSee('730 days')
            ->assertDontSee('Redis')
            ->assertDontSee('Data Protection Officer')
            ->assertDontSee('within 90 days')
            ->assertDontSee('7 years')
            ->assertDontSee('data processing agreements in place');
    }

    public function test_email_footers_use_the_configured_addresses(): void
    {
        foreach (glob(resource_path('views/emails/*.blade.php')) as $template) {
            $this->assertStringNotContainsString('dotagents.com', (string) file_get_contents($template), basename($template));
        }
    }

    public function test_the_policy_says_automatic_deletion_is_paused_while_the_retention_job_is(): void
    {
        config(['dot_cron.essential_only' => true, 'dot_cron.engine_enabled' => false, 'agents.retention.chat_days' => 365]);

        $this->get('/policy')->assertOk()
            ->assertSee('365 days after the last message')
            ->assertSee('Automatic deletion is currently paused')
            ->assertSee('runs once scheduled work resumes')
            ->assertDontSee('applied every day by scheduled jobs');
    }

    public function test_the_policy_says_the_periods_are_applied_once_the_retention_job_runs(): void
    {
        config(['dot_cron.essential_only' => true, 'dot_cron.engine_enabled' => true]);
        $this->get('/policy')->assertOk()->assertSee('applied every day by scheduled jobs')->assertDontSee('Automatic deletion is currently paused');

        config(['dot_cron.essential_only' => false, 'dot_cron.engine_enabled' => false]);
        $this->get('/policy')->assertOk()->assertSee('applied every day by scheduled jobs')->assertDontSee('Automatic deletion is currently paused');
    }
}
