<?php

/*
| Who answers for this platform, and where to write. Read by the privacy policy, the terms and every email footer, so an
| address changes here (or in .env) and nowhere else. The defaults are addresses InfoDot owns and answers, the same ones
| on InfoDot's own legal pages and in /.well-known/security.txt.
*/
return [
    'operator' => env('LEGAL_OPERATOR', 'BluePin Media, trading as BluPin Inc'),
    'operator_url' => env('LEGAL_OPERATOR_URL', 'https://infodot.co.za'),
    'platform_url' => env('LEGAL_PLATFORM_URL', 'https://agents.infodot.co.za'),

    'emails' => [
        // Privacy requests, the Information Officer (POPIA) and legal or regulatory questions.
        'privacy' => env('LEGAL_PRIVACY_EMAIL', 'privacy@infodot.co.za'),
        'security' => env('LEGAL_SECURITY_EMAIL', 'security@infodot.co.za'),
        'support' => env('LEGAL_SUPPORT_EMAIL', 'support@infodot.co.za'),
        'billing' => env('LEGAL_BILLING_EMAIL', env('LEGAL_SUPPORT_EMAIL', 'support@infodot.co.za')),
        'sales' => env('LEGAL_SALES_EMAIL', env('LEGAL_SUPPORT_EMAIL', 'support@infodot.co.za')),
        'feedback' => env('LEGAL_FEEDBACK_EMAIL', env('LEGAL_SUPPORT_EMAIL', 'support@infodot.co.za')),
    ],
];
