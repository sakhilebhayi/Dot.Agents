<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dot-roboto">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Terms of Service · Dot.Agents</title>
    <meta name="description" content="Terms of Service for Dot.Agents, the AI agent platform in the Dot ecosystem.">
    <link rel="icon" href="/favicon-32x32.png" sizes="32x32" type="image/png">
    <link rel="icon" href="/favicon-16x16.png" sizes="16x16" type="image/png">
    <link rel="apple-touch-icon" href="/apple-touch-icon.png">
    <link rel="stylesheet" href="/dot-ui/css/dot-roboto.min.css">
    <link rel="stylesheet" href="/dot-ui/css/dot-type.min.css">
    @if (file_exists(public_path('build/manifest.json')) || file_exists(public_path('hot')))
        @vite(['resources/css/landing.css'])
    @endif
</head>
<body class="doc-page">
<a class="skip" href="#main">Skip to content</a>

<header class="bar">
    <a class="brand" href="/" aria-label="Dot.Agents home"><img src="{{ asset('images/mark.png') }}" alt="" width="24" height="24"><span>Dot.Agents</span></a>
    <nav aria-label="Main">
        @auth
            <a class="button" href="{{ url('/dashboard') }}">Open platform</a>
        @else
            <a class="signin" href="{{ \App\Support\CentralSignIn::login() }}">Sign in</a>
            @if (Route::has('register'))
                <a class="button solid" href="{{ \App\Support\CentralSignIn::register(route('register')) }}">Get started</a>
            @endif
        @endauth
    </nav>
</header>

<main id="main" class="legal">
    @php
        $legal = config('legal');
        $mail = $legal['emails'];
    @endphp
    <header class="legal-head">
        <h1>Terms of Service</h1>
        <p class="legal-date">Last updated: December 29, 2026</p>
    </header>

    <nav class="legal-toc" aria-labelledby="in-this-document">
        <h2 id="in-this-document">In this document</h2>
        <ol>
            @foreach([
                ['#guidance',          'Please read this first'],
                ['#acceptance',        '1. Acceptance of Terms'],
                ['#description',       '2. Description of Service'],
                ['#accounts',          '3. Accounts & Access'],
                ['#acceptable-use',    '4. Acceptable Use'],
                ['#ai-governance',     '5. AI Governance & Responsibility'],
                ['#data',              '6. Data & Privacy'],
                ['#ip',                '7. Intellectual Property'],
                ['#billing',           '8. Billing & Payments'],
                ['#suspension',        '9. Suspension & Termination'],
                ['#disclaimers',       '10. Disclaimers & Warranties'],
                ['#liability',         '11. Limitation of Liability'],
                ['#indemnification',   '12. Indemnification'],
                ['#governing-law',     '13. Governing Law & Disputes'],
                ['#changes',           '14. Changes to Terms'],
                ['#contact',           '15. Contact'],
            ] as [$href, $label])
                <li><a href="{{ $href }}">{{ $label }}</a></li>
            @endforeach
        </ol>
    </nav>

    <div class="legal-body">
        <section id="guidance">
            <h2>Please read this first: general guidance, not advice</h2>
            <p><strong>Dot.Agents is a tool to help with your work. Any guidance, templates, examples, calculations and suggestions in it, including what an agent writes, are general information. They are not financial, investment, tax, legal, accounting or other professional advice, and they are not business advice written for your situation.</strong></p>
            <p><strong>The guidance has not been tested in real businesses.</strong> Unless a page says otherwise, we have not tried this content out in real businesses, and we do not promise that it suits you or that it will bring a particular result.</p>
            <p><strong>Ask a professional.</strong> Rules and facts change, and we can make mistakes. Check the official source, and speak to a registered professional who knows your situation before a decision that matters.</p>
            <p><strong>You decide.</strong> You are responsible for your decisions and for what happens in your business.</p>
            <p>As far as the law allows, we are not liable for loss or damage that comes from relying on this content. Nothing in these Terms takes away a right that the law says cannot be taken away, including your rights under the Consumer Protection Act, and nothing here excludes liability for our own gross negligence.</p>
        </section>

        <section id="acceptance">
            <h2><span class="legal-num">1</span> Acceptance of Terms</h2>
            <p>Dot.Agents, at {{ parse_url($legal['platform_url'], PHP_URL_HOST) }}, is part of the Dot ecosystem operated by {{ $legal['operator'] }} (<strong>"we"</strong>, <strong>"us"</strong>). By accessing or using the Dot.Agents platform (the <strong>"Service"</strong>), you (<strong>"Customer"</strong> or <strong>"User"</strong>) agree to be bound by these Terms of Service (<strong>"Terms"</strong>). If you are entering into these Terms on behalf of an organization, you represent and warrant that you have the authority to bind that organization.</p>
            <p>If you do not agree to these Terms, you must not access or use the Service.</p>
            <p>These Terms incorporate our <a href="{{ route('policy.show') }}">Privacy Policy</a> by reference.</p>
        </section>

        <section id="description">
            <h2><span class="legal-num">2</span> Description of Service</h2>
            <p>Dot.Agents lets a business set up AI agents, give them tools and knowledge, and run them under its own rules. The Service includes:</p>
            <ul>
                @foreach([
                    'Agents with versioned set-ups, tests a version must pass, and the tools each version is allowed to use',
                    'Runs recorded step by step, with what each step cost',
                    'Approvals: actions that wait for a person, and rules for which actions need one',
                    'Workflows, schedules and triggers that start agent work',
                    'Knowledge sources and agent memory',
                    'Teams of agents that hand work to each other',
                    'Usage limits, an audit trail and role-based access',
                    'Social account integrations, API access and webhooks',
                ] as $item)
                    <li>{{ $item }}</li>
                @endforeach
            </ul>
            <p>We reserve the right to modify, suspend, or discontinue any part of the Service at any time with reasonable notice.</p>
        </section>

        <section id="accounts">
            <h2><span class="legal-num">3</span> Accounts & Access</h2>
            <p><strong>Signing in.</strong> You sign in with your InfoDot account, and your name and email address come from it. You are responsible for keeping your InfoDot credentials confidential.</p>
            <p><strong>Organizations.</strong> The Service supports multi-tenant organizations. The account owner (<strong>"Organization Admin"</strong>) is responsible for all activity that occurs under their organization, including the actions of all members they invite.</p>
            <p><strong>Security.</strong> You must notify us immediately at <a href="mailto:{{ $mail['security'] }}">{{ $mail['security'] }}</a> upon becoming aware of any unauthorized access to your account.</p>
            <p><strong>Age.</strong> You must be at least 18 years old and have the legal capacity to enter into a binding contract to use the Service.</p>
        </section>

        <section id="acceptable-use">
            <h2><span class="legal-num">4</span> Acceptable Use</h2>
            <p>You agree not to use the Service to:</p>
            <ul>
                @foreach([
                    'Violate any applicable law or regulation',
                    'Infringe the intellectual property rights of others',
                    'Transmit malware, viruses, or harmful code',
                    'Attempt to reverse-engineer the platform',
                    'Circumvent any security or access control',
                    'Generate or distribute illegal, abusive, or harmful content',
                    'Conduct unauthorized data scraping or harvesting',
                    'Impersonate any person or entity',
                    'Interfere with the integrity or performance of the Service',
                    'Train competing AI models using platform outputs without written consent',
                ] as $item)
                    <li>{{ $item }}</li>
                @endforeach
            </ul>
            <p>We may suspend or terminate access immediately for violations of this section.</p>
        </section>

        <section id="ai-governance">
            <h2><span class="legal-num">5</span> AI Governance & Responsibility</h2>
            <p><strong>AI Outputs.</strong> AI-generated outputs from agents deployed on the platform are provided for informational and operational assistance purposes. You are responsible for reviewing, validating, and making final decisions on any agent output, particularly in regulated industries (finance, healthcare, legal, etc.).</p>
            <p><strong>Autonomous Agents.</strong> When deploying agents in autonomous or semi-autonomous modes, you accept that agent actions are executed on your behalf. You remain fully responsible for the consequences of those actions within your organization and externally.</p>
            <p><strong>Approvals.</strong> The platform lets you choose which agent actions wait for a person. You are responsible for setting approval rules and limits that suit your use and your risk.</p>
            <p><strong>Accuracy.</strong> Agents can be wrong. Tests, approvals and the run record help you catch mistakes; they do not guarantee that every inaccurate output is caught.</p>
            <p><strong>Human Oversight.</strong> Dot.Agents is designed to augment human decision-making, not replace it entirely. For critical business, legal, financial, or safety decisions, human review is required before acting on agent recommendations.</p>
        </section>

        <section id="data">
            <h2><span class="legal-num">6</span> Data & Privacy</h2>
            <p><strong>Your Data.</strong> You retain ownership of all data you submit to the Service (<strong>"Customer Data"</strong>). You grant us a limited, non-exclusive licence to process Customer Data solely to provide the Service.</p>
            <p><strong>Data Isolation.</strong> The platform enforces strict multi-tenant data isolation. Customer Data is scoped to your organization and is not accessible by other organizations.</p>
            <p><strong>AI Providers.</strong> To run your agents, Customer Data is sent to the AI model providers named in the Privacy Policy, outside South Africa. You instruct this when you set an agent to use a provider's model.</p>
            <p><strong>AI Training.</strong> We do not train AI models on Customer Data, and we use provider settings that exclude it from model training where the provider offers them.</p>
            <p><strong>Retention.</strong> Records of agent work are kept for the periods in section 7 of the Privacy Policy. Other Customer Data is kept while your account exists; when it ends, ask <a href="mailto:{{ $mail['privacy'] }}">{{ $mail['privacy'] }}</a> to delete it.</p>
            <p>Our full data handling practices are described in our <a href="{{ route('policy.show') }}">Privacy Policy</a>.</p>
        </section>

        <section id="ip">
            <h2><span class="legal-num">7</span> Intellectual Property</h2>
            <p><strong>Platform IP.</strong> The Dot.Agents platform and its technology, interfaces and documentation belong to {{ $legal['operator'] }} and its licensors. Nothing in these Terms transfers ownership of platform IP to you.</p>
            <p><strong>Names and logos.</strong> The Dot.Agents and Dot names and logos belong to {{ $legal['operator'] }}. You may not use them without prior written permission.</p>
            <p><strong>Your Content.</strong> You retain all rights to content, data, and configurations you create within the platform. You grant us the rights necessary to operate and improve the Service.</p>
            <p><strong>Feedback.</strong> If you provide feedback or suggestions about the Service, we may use that feedback without restriction or compensation to you.</p>
        </section>

        <section id="billing">
            <h2><span class="legal-num">8</span> Billing & Payments</h2>
            <p><strong>Subscription Fees.</strong> Access to paid features is subject to payment of applicable subscription fees as specified in your chosen plan. All fees are stated in your local currency or USD and are exclusive of applicable taxes.</p>
            <p><strong>Billing Cycle.</strong> Subscriptions are billed in advance on a monthly or annual basis depending on your selected plan. Fees are non-refundable except as required by applicable law or as expressly stated in these Terms.</p>
            <p><strong>Usage-Based Charges.</strong> Certain features (AI inference, token usage, social integrations) may incur usage-based charges in addition to base subscription fees. Usage is metered and billed monthly in arrears.</p>
            <p><strong>Late Payment.</strong> If payment fails, we will notify you and attempt to collect within 7 days. Failure to pay may result in suspension of Service without further notice.</p>
            <p><strong>Price Changes.</strong> We will provide at least 30 days' notice of any price changes via email to your account's billing contact.</p>
        </section>

        <section id="suspension">
            <h2><span class="legal-num">9</span> Suspension & Termination</h2>
            <p><strong>By You.</strong> You may cancel your subscription at any time through the billing settings. Cancellation takes effect at the end of the current billing period.</p>
            <p><strong>By Us.</strong> We may suspend or terminate your access immediately and without notice if: (a) you breach these Terms; (b) we determine your use poses a security risk; (c) required by law; or (d) we reasonably believe termination is necessary to protect the platform or other users.</p>
            <p><strong>Effect of Termination.</strong> Upon termination, your right to access the Service ceases immediately. You may ask for a copy of your Customer Data, or for its deletion, at <a href="mailto:{{ $mail['privacy'] }}">{{ $mail['privacy'] }}</a>.</p>
            <p><strong>Survival.</strong> Sections 6, 7, 10, 11, 12, and 13 survive termination of these Terms.</p>
        </section>

        <section id="disclaimers">
            <h2><span class="legal-num">10</span> Disclaimers & Warranties</h2>
            <div class="legal-box">
                <p class="legal-box-label">Important</p>
                <p>THE SERVICE IS PROVIDED "AS IS" AND "AS AVAILABLE" WITHOUT WARRANTY OF ANY KIND. TO THE MAXIMUM EXTENT PERMITTED BY APPLICABLE LAW, DOT.AGENTS EXPRESSLY DISCLAIMS ALL WARRANTIES, WHETHER EXPRESS, IMPLIED, STATUTORY OR OTHERWISE, INCLUDING IMPLIED WARRANTIES OF MERCHANTABILITY, FITNESS FOR A PARTICULAR PURPOSE, TITLE, AND NON-INFRINGEMENT.</p>
            </div>
            <p>We do not warrant that: (a) the Service will be uninterrupted or error-free; (b) AI outputs will be accurate, complete, or suitable for your purposes; (c) defects will be corrected; or (d) the Service is free of viruses or harmful components.</p>
            <p>You acknowledge that AI systems, by their nature, may produce outputs that are inaccurate, misleading, or inappropriate. You assume full responsibility for how you use and act upon AI-generated outputs.</p>
        </section>

        <section id="liability">
            <h2><span class="legal-num">11</span> Limitation of Liability</h2>
            <div class="legal-box">
                <p>TO THE MAXIMUM EXTENT PERMITTED BY LAW, DOT.AGENTS SHALL NOT BE LIABLE FOR ANY INDIRECT, INCIDENTAL, SPECIAL, CONSEQUENTIAL, PUNITIVE, OR EXEMPLARY DAMAGES, INCLUDING LOSS OF PROFITS, DATA, REVENUE, GOODWILL, OR BUSINESS INTERRUPTION, EVEN IF ADVISED OF THE POSSIBILITY OF SUCH DAMAGES.</p>
            </div>
            <p>Our total cumulative liability to you for all claims arising out of or relating to these Terms or the Service shall not exceed the greater of: (a) the total fees paid by you in the 12 months immediately preceding the claim; or (b) USD $100.</p>
            <p>Some jurisdictions do not allow the exclusion of certain warranties or the limitation of liability for certain types of damages. In such jurisdictions, our liability is limited to the maximum extent permitted by law.</p>
        </section>

        <section id="indemnification">
            <h2><span class="legal-num">12</span> Indemnification</h2>
            <p>You agree to indemnify, defend, and hold harmless Dot.Agents and its officers, directors, employees, and agents from and against any claims, liabilities, damages, losses, costs, and expenses (including reasonable legal fees) arising out of or in connection with:</p>
            <ul>
                @foreach([
                    'Your use of or access to the Service',
                    'Your violation of these Terms',
                    'Your violation of any third-party rights',
                    'Any content or data you submit to the Service',
                    'Actions taken by AI agents you deploy on the platform',
                ] as $item)
                    <li>{{ $item }}</li>
                @endforeach
            </ul>
        </section>

        <section id="governing-law">
            <h2><span class="legal-num">13</span> Governing Law & Disputes</h2>
            <p>These Terms are governed by and construed in accordance with the laws of the Republic of South Africa, without regard to conflict of law principles.</p>
            <p>Any dispute arising out of or in connection with these Terms, including any question regarding its existence, validity, or termination, shall first be submitted to good faith negotiation between the parties. If not resolved within 30 days, disputes shall be referred to mediation before seeking any other remedy.</p>
            <p>If you are accessing the Service from outside South Africa, you are responsible for compliance with your local laws.</p>
        </section>

        <section id="changes">
            <h2><span class="legal-num">14</span> Changes to Terms</h2>
            <p>We may update these Terms from time to time. When we make material changes, we will notify you by email and display a notice within the platform at least 14 days before the changes take effect.</p>
            <p>Your continued use of the Service after the effective date of updated Terms constitutes acceptance of the new Terms. If you do not agree to the updated Terms, you must stop using the Service before the effective date.</p>
        </section>

        <section id="contact">
            <h2><span class="legal-num">15</span> Contact</h2>
            <p>If you have any questions about these Terms, please contact us:</p>
            <dl class="legal-list">
                @foreach([
                    ['label' => 'Legal and privacy', 'value' => $mail['privacy']],
                    ['label' => 'Security',          'value' => $mail['security']],
                    ['label' => 'Support',           'value' => $mail['support']],
                ] as $contact)
                    <div>
                        <dt>{{ $contact['label'] }}</dt>
                        <dd><a href="mailto:{{ $contact['value'] }}">{{ $contact['value'] }}</a></dd>
                    </div>
                @endforeach
            </dl>
        </section>
    </div>
</main>

<footer class="foot">
    <span>&copy; {{ date('Y') }} Dot.Agents. All rights reserved.</span>
    <nav aria-label="Legal">
        <a href="{{ route('terms.show') }}" aria-current="page">Terms</a>
        <a href="{{ route('policy.show') }}">Privacy</a>
        <a href="/">Home</a>
    </nav>
</footer>
</body>
</html>
