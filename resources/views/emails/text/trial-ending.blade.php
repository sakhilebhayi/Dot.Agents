Your trial ends soon

The free trial for {!! $orgName !!} {!! $trialEndsAt ? 'ends on '.$trialEndsAt : 'ends soon' !!}. Choose a plan before then and your agents keep working without a break.

Your agents, their run history, decision log and approval rules all stay as they are.

Choose a plan: {!! $upgradeUrl !!}

Questions about pricing: {!! config('legal.emails.sales') !!}
@include('emails.text._footer', ['reason' => 'You get this because you look after billing for '.$orgName.'.'])
