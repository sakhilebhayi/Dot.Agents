<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeadersMiddleware
{
    /**
     * Enterprise security headers applied to every response.
     * Addresses EPRC-01 findings: CSP, HSTS, X-Frame-Options, Referrer-Policy, Permissions-Policy.
     */
    public function handle(Request $request, Closure $next): Response
    {
        // Generate nonce BEFORE the view renders so Vite can inject it into its
        // generated <script> tags (module-preload polyfill, dynamic imports, etc.).
        $nonce = $this->nonce();
        Vite::useCspNonce($nonce);

        $response = $next($request);

        // HTTPS only, for this host alone: the sister platforms set their own. Deliberately no includeSubDomains: this
        // host is a subdomain of infodot.co.za and the other Dot platforms are its siblings, each with its own policy.
        if ($request->isSecure() && (int) config('security.hsts_seconds') > 0) {
            $response->headers->set('Strict-Transport-Security', 'max-age='.(int) config('security.hsts_seconds'));
        }

        // Content Security Policy
        // - 'unsafe-eval' is required by Alpine.js v3 (uses new Function() to evaluate expressions). Livewire 3 ships
        //   Alpine's standard build; the CSP-safe build would mean rewriting every inline x-data/x-on expression, so
        //   it stays until that is done.
        // - 'unsafe-inline' in style-src is required by Alpine.js x-show (injects style="display:none")
        // - img-src is closed on purpose: an image URL is how text an agent read could leave the page. Nothing
        //   here loads a remote image except the avatar service and the marketing photograph.
        // - form-action limits where a submitted form may go, redirects included (browsers apply it to the redirect
        //   that answers a POST): this app, InfoDot's sign-out (POST /sso/logout redirects to its end-session page)
        //   and Stripe (POST /billing/checkout and /billing/portal redirect to Checkout and the customer portal).
        $csp = implode('; ', [
            "default-src 'self'",
            "script-src 'self' 'nonce-{$nonce}' 'unsafe-eval'",
            "script-src-attr 'none'",
            "style-src 'self' 'unsafe-inline'",
            "font-src 'self' data:", // Roboto is self-hosted (public/dot-ui/fonts/roboto): no font origin
            "img-src 'self' data: blob: https://ui-avatars.com https://images.unsplash.com",
            "connect-src 'self'",
            "frame-ancestors 'none'",
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self' {$this->formTargets()}",
            'report-uri /csp-report',
        ]);
        $response->headers->set(config('security.csp_report_only') ? 'Content-Security-Policy-Report-Only' : 'Content-Security-Policy', $csp);

        // Clickjacking protection
        $response->headers->set('X-Frame-Options', 'DENY');

        // The legacy XSS auditor is off: it is gone from current browsers and, where it remains, it can be abused to
        // blank parts of a page. The CSP above is the protection.
        $response->headers->set('X-XSS-Protection', '0');

        // MIME type sniffing protection
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        // Referrer policy — limit information leakage
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');

        // Permissions policy — disable unnecessary browser features
        $response->headers->set(
            'Permissions-Policy',
            'camera=(), microphone=(), geolocation=(), payment=(), usb=(), interest-cohort=()'
        );

        // Remove server fingerprinting headers
        $response->headers->remove('X-Powered-By');
        $response->headers->remove('Server');

        return $response;
    }

    /** The origins a form here may submit to or be redirected to, besides this app. */
    private function formTargets(): string
    {
        $origins = ['https://checkout.stripe.com', 'https://billing.stripe.com'];

        // The sign-in provider: its end-session page is where POST /sso/logout sends the browser.
        $issuer = parse_url((string) config('dotsso.issuer'));

        if (isset($issuer['scheme'], $issuer['host']) && in_array($issuer['scheme'], ['https', 'http'], true)) {
            $origins[] = $issuer['scheme'].'://'.$issuer['host'].(isset($issuer['port']) ? ':'.$issuer['port'] : '');
        }

        return implode(' ', $origins);
    }

    /**
     * Generate a per-request nonce for inline scripts (CSP nonce).
     */
    protected function nonce(): string
    {
        if (! app()->bound('csp-nonce')) {
            app()->instance('csp-nonce', base64_encode(random_bytes(16)));
        }

        return app('csp-nonce');
    }
}
