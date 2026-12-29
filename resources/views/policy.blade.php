<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dot-roboto">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Privacy Policy · Dot.Agents</title>
    <meta name="description" content="Privacy Policy for Dot.Agents: what it collects, where it goes, how long it is kept and how to have it removed.">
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
        $keep = config('agents.retention');
    @endphp
    <header class="legal-head">
        <h1>Privacy Policy</h1>
        <p class="legal-date">Last updated: December 29, 2026</p>
        <p class="legal-lede">
            What Dot.Agents collects, where it goes, how long it is kept and how to have it removed. Every statement
            here describes what the platform does today.
        </p>
    </header>

    <nav class="legal-toc" aria-labelledby="in-this-document">
        <h2 id="in-this-document">In this document</h2>
        <ol>
            @foreach([
                ['#who-we-are',        '1. Who We Are'],
                ['#what-we-collect',   '2. Information We Collect'],
                ['#how-we-use',        '3. How We Use Your Information'],
                ['#ai-data',           '4. AI Model Providers & Agent Data'],
                ['#sharing',           '5. Sharing & Disclosure'],
                ['#international',     '6. Cross-Border Transfers'],
                ['#retention',         '7. Data Retention'],
                ['#security',          '8. Security'],
                ['#your-rights',       '9. Your Rights'],
                ['#cookies',           '10. Cookies'],
                ['#children',          '11. Children\'s Privacy'],
                ['#third-party',       '12. Other Services We Use'],
                ['#changes',           '13. Changes to This Policy'],
                ['#contact',           '14. Contact & Information Officer'],
            ] as [$href, $label])
                <li><a href="{{ $href }}">{{ $label }}</a></li>
            @endforeach
        </ol>
    </nav>

    <div class="legal-body">
        <section id="who-we-are">
            <h2><span class="legal-num">1</span> Who We Are</h2>
            <p>Dot.Agents (<strong>"we"</strong>, <strong>"us"</strong>, <strong>"our"</strong>) is part of the Dot ecosystem operated by <strong>{{ $legal['operator'] }}</strong> (<a href="{{ $legal['operator_url'] }}" target="_blank" rel="noopener noreferrer">{{ parse_url($legal['operator_url'], PHP_URL_HOST) }}</a>). The platform runs at <strong>{{ parse_url($legal['platform_url'], PHP_URL_HOST) }}</strong>.</p>
            <p>For your account details we are the <strong>responsible party</strong> under the Protection of Personal Information Act, 2013 (<strong>POPIA</strong>). For the content a business puts into the platform (its agents' instructions, conversations, documents and the people they mention) the business is the responsible party and we process that content as its <strong>operator</strong>, on its instructions.</p>
        </section>

        <section id="what-we-collect">
            <h2><span class="legal-num">2</span> Information We Collect</h2>

            <h3>2.1 Information You Provide</h3>
            <ul>
                @foreach([
                    'Your name and email address, which come from your InfoDot account when you sign in',
                    'Business details (name, domain, industry, size, country, time zone, currency)',
                    'Agent set-up: instructions, tools granted, approval rules, workflows and triggers',
                    'What you and your team send to agents (questions, messages, documents and knowledge sources), and what agents answer and do',
                    'Notes written when approving or rejecting an agent\'s action',
                    'Billing details when a paid plan is bought here (card details are taken by the payment provider, not stored by us)',
                ] as $item)
                    <li>{{ $item }}</li>
                @endforeach
            </ul>

            <h3>2.2 Information We Collect Automatically</h3>
            <ul>
                @foreach([
                    'Sign-in sessions (session identifier, IP address, browser and device as reported by the browser, last activity)',
                    'An audit trail of actions taken in the platform (who did what, when, from which IP address)',
                    'A record of agent work: each run, its steps, the tools it used, the tokens it consumed and what it cost',
                    'Server and error logs',
                ] as $item)
                    <li>{{ $item }}</li>
                @endforeach
            </ul>

            <h3>2.3 Information from Other Services</h3>
            <ul>
                @foreach([
                    'From InfoDot: your InfoDot account identifier, name and email address at sign-in, which companies you belong to, and whether your company holds a licence for Dot.Agents',
                    'From social platforms a business connects (for example Facebook, Instagram, LinkedIn, TikTok or X): only what the permissions it grants allow',
                    'From the payment provider: whether a payment succeeded',
                ] as $item)
                    <li>{{ $item }}</li>
                @endforeach
            </ul>
        </section>

        <section id="how-we-use">
            <h2><span class="legal-num">3</span> How We Use Your Information</h2>

            <table class="legal-table">
                <thead>
                    <tr>
                        <th scope="col">Purpose</th>
                        <th scope="col">Data Used</th>
                        <th scope="col">Legal Basis (POPIA s11)</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach([
                        ['Running agents for a business',      'Agent set-up, conversations, documents, tool results', 'Contract with the business; its instructions as responsible party'],
                        ['Signing you in and checking access',  'InfoDot identity, company membership, licence',      'Contract'],
                        ['Billing',                             'Business and billing contact, usage and cost',       'Contract'],
                        ['Security, abuse prevention and audit','Sessions, IP address, audit trail',                  'Legitimate interests; legal obligation'],
                        ['Support',                             'Account details, what you tell us',                  'Contract'],
                        ['Legal compliance',                    'What the law requires',                              'Legal obligation'],
                    ] as $row)
                        <tr>
                            <th scope="row">{{ $row[0] }}</th>
                            <td data-label="Data Used">{{ $row[1] }}</td>
                            <td data-label="Legal Basis">{{ $row[2] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            <p>We do not sell personal information.</p>
        </section>

        <section id="ai-data">
            <h2><span class="legal-num">4</span> AI Model Providers & Agent Data</h2>
            <p><strong>Which providers.</strong> An agent's answers are written by a third-party AI model. The platform can call <strong>Anthropic</strong> (Claude models, the default), <strong>OpenAI</strong> (GPT models) and <strong>Google</strong> (Gemini models). A provider is used only when it is set up on the platform and a business's agent is set to one of its models. If a model is unavailable, an agent only ever falls back to another model from the same provider; it never moves a business's data to a different provider on its own.</p>
            <p><strong>What is sent.</strong> For each step of an agent's work the provider receives: the agent's instructions; the question or task; recent messages of the conversation; facts the agent remembered from earlier work; excerpts from the business's knowledge sources that match the question; and the results of tools the agent used (for example a web page it read or a team directory lookup). Anything in that content, including personal information about you or other people, reaches the provider.</p>
            <p><strong>Removing personal details first.</strong> A business can switch on <em>Remove email addresses, phone numbers, ID numbers and card numbers</em> in its business settings. When it is on, those patterns are replaced before anything is sent to the provider. It works by pattern, so names, addresses and details written out in words still pass through. It is off by default.</p>
            <p><strong>Training.</strong> We use provider settings that exclude your data from model training where the provider offers them. We do not train models of our own on your data.</p>
            <p><strong>Where the record is kept.</strong> What was asked, answered and done in each run is stored in the platform, encrypted, as the run's journal. It belongs to the business and is visible only to its members with the right role.</p>
            <p><strong>Social account data.</strong> When a business connects a social platform, we use only the permissions it grants. Access tokens are encrypted at rest.</p>
        </section>

        <section id="sharing">
            <h2><span class="legal-num">5</span> Sharing & Disclosure</h2>
            <p>We share personal information only in these cases:</p>
            <dl class="legal-list">
                @foreach([
                    ['title' => 'AI model providers',  'desc' => 'As described in section 4.'],
                    ['title' => 'Other Dot services',  'desc' => 'InfoDot, for sign-in, company membership and the licence check; Dot.Files, when a business gives an agent the tool to save files there; and Dot.Memory, which receives a short record that a run happened and how it ended (identifiers and outcome, not its content), when that link is set up.'],
                    ['title' => 'Service providers',   'desc' => 'Providers that host and run the platform for us, deliver its email, and take card payments, under their own terms. See section 12.'],
                    ['title' => 'Outside services an agent is told to use', 'desc' => 'When a business gives an agent a tool that reads a web page, calls an API it set up or sends a webhook, that request goes to the address the business or agent chose.'],
                    ['title' => 'The law',             'desc' => 'When the law, a court order or a regulator requires it.'],
                ] as $item)
                    <div>
                        <dt>{{ $item['title'] }}</dt>
                        <dd>{{ $item['desc'] }}</dd>
                    </div>
                @endforeach
            </dl>
        </section>

        <section id="international">
            <h2><span class="legal-num">6</span> Cross-Border Transfers</h2>
            <p>The AI model providers in section 4 process what they are sent outside South Africa, mainly in the United States and the European Union. Other services in section 12 may also process data outside South Africa.</p>
            <p>We transfer that information under POPIA section 72: the business that uses the platform instructs the transfer when it sets an agent to use a provider's model, the transfer is needed to perform the service it asked for, and each provider processes it under the provider's data processing terms, which bind it to protect the information.</p>
        </section>

        <section id="retention">
            <h2><span class="legal-num">7</span> Data Retention</h2>
            <table class="legal-table">
                <thead>
                    <tr>
                        <th scope="col">Data</th>
                        <th scope="col">Kept for</th>
                        <th scope="col">Then</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach([
                        ['Content of agent runs (what was asked, answered and done)', $keep['runs_days'].' days after the run finished', 'Erased; the run\'s figures stay until the row below'],
                        ['Agent runs, their steps and cost records', max($keep['runs_days'], $keep['usage_events_days']).' days after the run finished', 'Deleted'],
                        ['Workflow executions', $keep['workflow_executions_days'].' days after they finished', 'Deleted'],
                        ['Failed background jobs', $keep['failed_jobs_days'].' days', 'Deleted'],
                        ['Agent memory', 'As set for each agent (90 days unless changed)', 'No longer used once expired, then deleted'],
                        ['Chats with agents (the conversation and its messages)', $keep['chat_days'].' days after the last message', 'Deleted'],
                        ['Chat sessions and tasks', '60 days after a session ends; 90 days for tasks', 'Deleted after a platform administrator approves the purge'],
                        ['Audit trail', config('audit.retention_days', 730).' days', 'Deleted after a platform administrator approves the purge'],
                        ['Account, business, billing and decision records', 'While the account exists', 'On request, see section 9'],
                    ] as $row)
                        <tr>
                            <th scope="row">{{ $row[0] }}</th>
                            <td data-label="Kept for">{{ $row[1] }}</td>
                            <td data-label="Then">{{ $row[2] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            @if(\App\Support\EssentialCron::isPaused('agents-prune-history'))
                <p class="retention-status">These periods are the policy. Automatic deletion is currently paused: since November 2026 the shared host runs only the scheduled work that sends email and notifications, by an operational decision while the Dot ecosystem is being built. It runs once scheduled work resumes, so until then records are kept past these periods; expired agent memory is still never used. To have your data deleted sooner, write to <a href="mailto:{{ $mail['privacy'] }}">{{ $mail['privacy'] }}</a> (section 9); that does not wait for the scheduled jobs.</p>
            @else
                <p class="retention-status">These periods are applied every day by scheduled jobs. Anyone can ask for their own data to be erased sooner at any time (section 9), at <a href="mailto:{{ $mail['privacy'] }}">{{ $mail['privacy'] }}</a>.</p>
            @endif
        </section>

        <section id="security">
            <h2><span class="legal-num">8</span> Security</h2>
            <p>We use these controls to protect your data:</p>
            <ul>
                @foreach([
                    'Encryption in transit; encryption in storage of credentials, access tokens, agent instructions and the content of agent runs',
                    'Sign-in through InfoDot, including its two-step sign-in',
                    'Each business\'s data kept apart by application controls, tested on every release',
                    'Role-based access with seven roles',
                    'A tamper-evident (hash-chained) audit trail',
                    'Automated dependency scanning',
                ] as $item)
                    <li>{{ $item }}</li>
                @endforeach
            </ul>
            <p>If a security compromise affects your personal information, we will notify you and the Information Regulator as POPIA section 22 requires. Report a security problem to <a href="mailto:{{ $mail['security'] }}">{{ $mail['security'] }}</a>.</p>
        </section>

        <section id="your-rights">
            <h2><span class="legal-num">9</span> Your Rights</h2>
            <p>Under POPIA you may:</p>
            <dl class="legal-list">
                @foreach([
                    ['right' => 'Access',      'desc' => 'Ask what we hold about you. You can download it yourself from Your account, Your data.'],
                    ['right' => 'Correction',  'desc' => 'Ask us to correct it. Your name and email address come from InfoDot and are corrected there.'],
                    ['right' => 'Erasure',     'desc' => 'Erase your account from Your account, Your data. Your name and email are removed, with your personal agent memory, your chats with agents, what your own runs were asked and answered, and the notes you wrote on approvals. The audit trail and cost records stay without your name, because they prove what happened.'],
                    ['right' => 'Objection',   'desc' => 'Object to processing based on legitimate interests.'],
                    ['right' => 'Complaint',   'desc' => 'Complain to the Information Regulator (details below).'],
                ] as $item)
                    <div>
                        <dt>{{ $item['right'] }}</dt>
                        <dd>{{ $item['desc'] }}</dd>
                    </div>
                @endforeach
            </dl>
            <p>If your information is in a business's agent content (for example, a business's agent read an email you sent it), that business is the responsible party: ask it first. We will help it respond. Otherwise write to our Information Officer at <a href="mailto:{{ $mail['privacy'] }}">{{ $mail['privacy'] }}</a>. We respond within 30 days.</p>
        </section>

        <section id="cookies">
            <h2><span class="legal-num">10</span> Cookies</h2>
            <p>The platform sets only the cookies it needs to work: a session cookie that keeps you signed in and a security cookie that protects forms against cross-site requests. It uses no analytics, advertising or tracking cookies. Blocking these cookies stops sign-in from working.</p>
        </section>

        <section id="children">
            <h2><span class="legal-num">11</span> Children's Privacy</h2>
            <p>The Service is not directed to anyone under 18. We do not knowingly collect personal information from children. If you believe a child has provided personal information, contact <a href="mailto:{{ $mail['privacy'] }}">{{ $mail['privacy'] }}</a> and we will delete it.</p>
        </section>

        <section id="third-party">
            <h2><span class="legal-num">12</span> Other Services We Use</h2>
            <p>These services process data for the platform, each under its own terms and privacy policy:</p>
            <dl class="legal-list">
                @foreach([
                    ['name' => 'Anthropic, OpenAI, Google', 'purpose' => 'AI models for agent work (section 4)'],
                    ['name' => 'InfoDot',                   'purpose' => 'Sign-in, company membership and licences'],
                    ['name' => 'Dot.Files, Dot.Memory',     'purpose' => 'Saving files an agent was told to save; a record that a run happened (when set up)'],
                    ['name' => 'Stripe',                    'purpose' => 'Card payments, when a paid plan is bought here'],
                    ['name' => 'Sentry',                    'purpose' => 'Error monitoring, if enabled'],
                    ['name' => 'Our hosting provider',      'purpose' => 'Hosting the platform, its database and its email'],
                    ['name' => 'Facebook/Meta, LinkedIn, TikTok, X', 'purpose' => 'Social account integration, when a business connects one'],
                ] as $service)
                    <div>
                        <dt>{{ $service['name'] }}</dt>
                        <dd>{{ $service['purpose'] }}</dd>
                    </div>
                @endforeach
            </dl>
        </section>

        <section id="changes">
            <h2><span class="legal-num">13</span> Changes to This Policy</h2>
            <p>We will update this policy when what the platform does changes. For material changes we will post a notice in the platform before they take effect. The date at the top of this page shows the last change.</p>
        </section>

        <section id="contact">
            <h2><span class="legal-num">14</span> Contact & Information Officer</h2>
            <p>For privacy questions, requests about your information, or to reach our Information Officer (POPIA):</p>
            <dl class="legal-list">
                @foreach([
                    ['label' => 'Information Officer (POPIA)', 'value' => $mail['privacy'],  'desc' => 'Privacy requests, legal and regulatory questions'],
                    ['label' => 'Security',                    'value' => $mail['security'], 'desc' => 'Security incidents and vulnerability reports'],
                    ['label' => 'Support',                     'value' => $mail['support'],  'desc' => 'Help with the platform and billing'],
                ] as $contact)
                    <div>
                        <dt>{{ $contact['label'] }}</dt>
                        <dd>
                            <a href="mailto:{{ $contact['value'] }}">{{ $contact['value'] }}</a>
                            <small>{{ $contact['desc'] }}</small>
                        </dd>
                    </div>
                @endforeach
            </dl>
            <p>You may also complain to the <strong>Information Regulator (South Africa)</strong> at <a href="https://inforegulator.org.za" target="_blank" rel="noopener noreferrer">inforegulator.org.za</a>.</p>
        </section>
    </div>
</main>

<footer class="foot">
    <span>&copy; {{ date('Y') }} Dot.Agents. All rights reserved.</span>
    <nav aria-label="Legal">
        <a href="{{ route('terms.show') }}">Terms</a>
        <a href="{{ route('policy.show') }}" aria-current="page">Privacy</a>
        <a href="/">Home</a>
    </nav>
</footer>
</body>
</html>
