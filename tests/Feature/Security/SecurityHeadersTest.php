<?php

namespace Tests\Feature\Security;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SecurityHeadersTest extends TestCase
{
    use RefreshDatabase;

    public function test_security_headers_present_on_every_response(): void
    {
        $response = $this->get('/');

        $response->assertHeader('X-Frame-Options', 'DENY');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
    }

    public function test_content_security_policy_header_is_set(): void
    {
        $response = $this->get('/');
        $this->assertNotEmpty($response->headers->get('Content-Security-Policy'));
    }

    public function test_server_header_is_removed(): void
    {
        $response = $this->get('/');
        $this->assertEmpty($response->headers->get('X-Powered-By', ''));
    }

    public function test_permissions_policy_is_set(): void
    {
        $response = $this->get('/');
        $permissions = $response->headers->get('Permissions-Policy', '');

        // Should disable camera and microphone
        $this->assertStringContainsString('camera=()', $permissions);
        $this->assertStringContainsString('microphone=()', $permissions);
    }

    public function test_forms_may_only_go_to_this_app_infodot_and_stripe(): void
    {
        config(['dotsso.issuer' => 'https://infodot.co.za', 'security.csp_report_only' => false]);

        $csp = (string) $this->get('/')->headers->get('Content-Security-Policy');
        preg_match('/form-action ([^;]+)/', $csp, $match);

        $this->assertSame(["'self'", 'https://checkout.stripe.com', 'https://billing.stripe.com', 'https://infodot.co.za'], array_values(array_unique(explode(' ', trim($match[1])))));
    }

    public function test_the_legacy_xss_auditor_is_switched_off(): void
    {
        $this->get('/')->assertHeader('X-XSS-Protection', '0');
    }

    public function test_hsts_does_not_reach_sibling_subdomains(): void
    {
        $this->assertStringNotContainsString('includeSubDomains', (string) $this->get('https://localhost/')->headers->get('Strict-Transport-Security'));
    }

    public function test_security_txt_is_published(): void
    {
        $text = (string) file_get_contents(public_path('.well-known/security.txt'));

        $this->assertStringContainsString('Contact: mailto:security@infodot.co.za', $text);
        $this->assertMatchesRegularExpression('/^Expires: \d{4}-\d\d-\d\dT/m', $text);
    }
}
