<?php

namespace Tests\Feature\Notifications;

use App\Mail\AgentAlertEmail;
use App\Mail\ApprovalRequestedEmail;
use App\Mail\InvoiceEmail;
use App\Mail\PaymentFailedEmail;
use App\Mail\PersonInvitationEmail;
use App\Mail\SecurityAlertEmail;
use App\Mail\SsoClaimCodeMail;
use App\Mail\SubscriptionCancelledEmail;
use App\Mail\TrialEndingEmail;
use App\Mail\WelcomeEmail;
use App\Models\AgentApproval;
use App\Models\AgentDeployment;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\File;
use Laravel\Jetstream\Mail\TeamInvitation;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** E-05 / E-07: every email renders in the shared frame, with a plain-text part, and every link goes somewhere real. */
class MailablesTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<class-string<Mailable>, Mailable> */
    private function everyMailable(): array
    {
        $owner = User::factory()->create(['name' => 'Thandi']);
        $organization = Organization::factory()->create(['owner_id' => $owner->id, 'name' => 'Acme & Sons']);
        $deployment = AgentDeployment::factory()->create(['organization_id' => $organization->id, 'name' => 'Clerk']);
        $approval = AgentApproval::factory()->create(['organization_id' => $organization->id, 'agent_deployment_id' => $deployment->id, 'title' => 'Refund R120', 'expires_at' => now()->addDay()]);
        $invoice = new Invoice(['invoice_number' => 'INV-1', 'total' => 199, 'currency' => 'ZAR', 'due_date' => now()->addWeek(), 'line_items' => [['description' => 'Growth plan', 'amount' => 19900]]]);
        $invoice->id = 7;

        return [
            AgentAlertEmail::class => new AgentAlertEmail('Clerk keeps failing', 'Clerk keeps failing', '3 runs failed.', ['Agent' => 'Clerk'], url('/runs/abc'), 'Open the run'),
            ApprovalRequestedEmail::class => new ApprovalRequestedEmail($approval, $deployment),
            InvoiceEmail::class => new InvoiceEmail($invoice, $organization),
            PaymentFailedEmail::class => new PaymentFailedEmail($organization),
            PersonInvitationEmail::class => new PersonInvitationEmail('Acme', 'Thandi', 'member', route('invitations.show', 'token123')),
            SecurityAlertEmail::class => new SecurityAlertEmail('A new API key', 'A new API key was made', 'Someone made a key.', ['Key' => 'Zapier'], route('org.api-keys'), 'Review API keys'),
            SsoClaimCodeMail::class => new SsoClaimCodeMail('Thandi', '123456', 10),
            SubscriptionCancelledEmail::class => new SubscriptionCancelledEmail($organization),
            TrialEndingEmail::class => new TrialEndingEmail($organization, now()->addDays(3)->toDateString()),
            WelcomeEmail::class => new WelcomeEmail($owner, $organization),
        ];
    }

    public function test_every_mailable_in_app_mail_is_covered_here(): void
    {
        $classes = collect(File::files(app_path('Mail')))->map(fn ($file) => 'App\\Mail\\'.$file->getFilenameWithoutExtension())->sort()->values()->all();

        $this->assertSame($classes, collect(array_keys($this->everyMailable()))->sort()->values()->all());
    }

    public function test_every_email_has_html_in_the_shared_frame_and_a_plain_text_part(): void
    {
        foreach ($this->everyMailable() as $class => $mailable) {
            $text = $this->text($mailable);
            $this->assertNotSame('', trim($text), "{$class} has no plain-text part");
            $this->assertDoesNotMatchRegularExpression('/[\x{1F000}-\x{1FFFF}\x{2600}-\x{27BF}\x{2B00}-\x{2BFF}]/u', $text, "{$class} text has an emoji or pictograph");

            if ($class === SsoClaimCodeMail::class) {
                continue; // deliberately plain text only: a code, no links
            }

            $html = $mailable->render();
            $this->assertStringContainsString('Dot.Agents by', $html, "{$class} is not in the shared layout");
            $this->assertStringNotContainsString('#3d2ea0', strtolower($html));
            $this->assertDoesNotMatchRegularExpression('/[\x{1F000}-\x{1FFFF}\x{2600}-\x{27BF}\x{2B00}-\x{2BFF}]/u', $html, "{$class} has an emoji or pictograph");
            $this->assertStringNotContainsString('&amp;amp;', $html);
        }
    }

    public function test_every_link_in_every_email_resolves_to_a_real_page(): void
    {
        $allowed = collect([config('legal.operator_url'), config('legal.platform_url')])->map(fn ($url) => parse_url((string) $url, PHP_URL_HOST))->filter()->all();
        $own = parse_url((string) config('app.url'), PHP_URL_HOST);
        $checked = 0;

        foreach ($this->everyMailable() as $class => $mailable) {
            $html = $class === SsoClaimCodeMail::class ? '' : $mailable->render();
            preg_match_all('/href="([^"]+)"/', $html, $matches);
            preg_match_all('#https?://[^\s<>"]+#', $this->text($mailable), $textLinks);

            foreach ([...$matches[1], ...$textLinks[0]] as $href) {
                $href = html_entity_decode($href);
                $checked++;

                if (str_starts_with($href, 'mailto:')) {
                    $this->assertContains(substr($href, 7), array_values(config('legal.emails')), "{$class}: {$href}");

                    continue;
                }

                $host = parse_url($href, PHP_URL_HOST);
                if ($host !== $own) {
                    $this->assertContains($host, $allowed, "{$class} links off-site to {$href}");

                    continue;
                }

                try {
                    app('router')->getRoutes()->match(Request::create($href));
                } catch (HttpException) {
                    $this->fail("{$class} links to {$href}, which is not a page");
                }
            }
        }

        $this->assertGreaterThan(15, $checked);
    }

    public function test_the_footer_and_body_text_meet_contrast(): void
    {
        $html = $this->everyMailable()[WelcomeEmail::class]->render();

        // The only text colours the frame uses: ink #17151E and secondary #5D5A69 on white or the #F4F3F6 ground.
        preg_match_all('/(?<![-a-z])color:\s*(#[0-9A-Fa-f]{6})/', $html, $colours);
        foreach (array_unique($colours[1]) as $colour) {
            if (strtoupper($colour) === '#F4F3F6') {
                continue; // the hidden preheader
            }
            $this->assertGreaterThanOrEqual(4.5, $this->contrast($colour, '#F4F3F6'), "{$colour} on the ground");
        }
    }

    public function test_the_jetstream_team_invitation_uses_the_same_frame(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $invitation = $user->currentTeam->teamInvitations()->create(['email' => 'new@example.test', 'role' => 'editor']);

        $html = (new TeamInvitation($invitation))->render();

        $this->assertStringContainsString('Dot.Agents by', $html);
        $this->assertStringContainsString('Accept the invitation', $html);
        $this->assertStringNotContainsString('#3d2ea0', strtolower($html));
        $this->assertDoesNotMatchRegularExpression('/[\x{1F000}-\x{1FFFF}\x{2600}-\x{27BF}\x{2190}-\x{21FF}]/u', $html);
    }

    private function text(Mailable $mailable): string
    {
        $content = $mailable->content();

        return view($content->text, [...$mailable->buildViewData(), ...$content->with])->render();
    }

    private function contrast(string $a, string $b): float
    {
        $lum = function (string $hex): float {
            $channels = array_map(fn ($c) => ($c /= 255) <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4, sscanf($hex, '#%02x%02x%02x'));

            return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
        };
        [$hi, $lo] = [max($lum($a), $lum($b)), min($lum($a), $lum($b))];

        return ($hi + 0.05) / ($lo + 0.05);
    }
}
