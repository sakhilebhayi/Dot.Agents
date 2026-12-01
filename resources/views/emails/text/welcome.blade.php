Welcome, {!! $userName !!}

{!! $orgName !!} is set up on Dot.Agents. You can hire your first agent now, give it the work you want off your desk, and decide what it may do alone and what it must bring to you first.

Every run is recorded step by step, and anything you mark for approval waits for a person before it happens.

Open Dot.Agents: {!! $loginUrl !!}
Hire your first agent: {!! $firstAgentUrl !!}
The marketplace: {!! $marketplaceUrl !!}

Reply to this email if anything gets in your way.
@include('emails.text._footer', ['reason' => 'You get this because you created '.$orgName.' on Dot.Agents.'])
