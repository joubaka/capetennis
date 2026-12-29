@php
    $followUp = $kind === 'follow_up';
    $player = $order->player;
    $price = \App\Services\Performance\PlayerPlusService::amount($order->price_cents);
    $orderUrl = route('player-plus.orders.show', $order);
    $linkStyle = 'color:#0757ac;font-weight:bold;text-decoration:underline';
@endphp
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>{{ $followUp ? 'How to read your Cape Tennis Rating' : 'Welcome to Cape Tennis Plus' }}</title>
</head>
<body style="margin:0;background:#edf3fa;color:#19344f;font:16px/1.55 Arial,sans-serif">
<div style="max-width:580px;margin:0 auto;background:#fff">
    <div style="padding:24px 24px 28px;background:#092950;color:#fff;border-bottom:4px solid #ff923d">
        <div style="font-size:14px;font-weight:bold;letter-spacing:2px">CAPE TENNIS <span style="color:#ffac61">PLUS</span></div>
        <h1 style="margin:12px 0 0;font-size:28px;line-height:1.2">{{ $followUp ? 'How to read your Cape Tennis Rating' : 'Welcome to Cape Tennis Plus!' }}</h1>
    </div>
    <div style="padding:22px 24px;overflow-wrap:anywhere">
        <p style="margin:0 0 12px">Hi {{ trim((string) $order->user->name) ?: 'there' }},</p>
        @if($followUp)
            <p>Start with one recent match for <strong>{{ $player->full_name }}</strong>. Here’s how to put the result in context.</p>
            <p><strong>1. Check the trend.</strong> A Cape Tennis Rating (CTR) estimates playing strength. Compare several results over time. One win or loss only tells part of the story.</p>
            <p><strong>2. Look at the opponent.</strong> Open the <a style="{{ $linkStyle }}" href="{{ route('my.tennis.record', $player) }}">match record</a> and compare the score with earlier meetings. A closer match against a strong opponent can be a sign of progress.</p>
            <p><strong>3. Pick a next step.</strong> Use <a style="{{ $linkStyle }}" href="{{ route('my.tennis.pathway', $player) }}">My Tennis Pathway</a> to explore suitable tournaments and choose a goal for the next match.</p>
        @else
            <p>Thank you for joining us! Plus is active for <strong>{{ $player->full_name }}</strong>. Start with My Tennis Pathway to see the player’s current stage and explore suitable tournaments.</p>
        @endif
        <p style="margin:20px 0">
            <a href="{{ route($followUp ? 'my.tennis.rating' : 'my.tennis.pathway', $player) }}" style="display:inline-block;background:#0757ac;color:#fff;font-weight:bold;text-decoration:none;padding:12px 17px;border-radius:8px">{{ $followUp ? 'View rating history' : 'Explore My Tennis Pathway' }} →</a>
        </p>
        @unless($followUp)
            <p><a style="{{ $linkStyle }}" href="{{ route('my.tennis.rating', $player) }}">View the Cape Tennis Rating (CTR)</a> to see how playing strength changes over time.</p>
            <p><a style="{{ $linkStyle }}" href="{{ route('my.tennis.record', $player) }}">Explore match history</a> to compare past results. In published individual draws, look for ratings beside assigned opponents when available.</p>
        @endunless
        <div style="background:#eff6ff;padding:15px 17px;border-radius:8px;font-size:15px">
            <strong>When will ratings change?</strong><br>
            We refresh ratings overnight using eligible results from published, CTR Approved events. A new player may need more results before a rating appears. Red and Orange ratings are separate from Green/Yellow CTR.
        </div>
        @unless($followUp)
            <h2 style="font-size:18px;margin:22px 0 6px">{{ $kind === 'activation' ? 'Payment confirmed' : 'Your membership' }} · P{{ $order->id }}</h2>
            <div>{{ $order->isMonthly() ? 'Monthly subscription' : ($order->isRecurring() ? 'Annual subscription' : 'Once-off annual membership') }} · R{{ $price }}</div>
            <div>Current term ends {{ $order->term_ends_at->timezone('Africa/Johannesburg')->format('j M Y H:i') }} SAST.</div>
            @if($order->isRecurring())
                <p>Renews {{ $order->isMonthly() ? 'monthly' : 'annually' }} at R{{ $price }} until cancelled. To stop future charges, open your subscription and select <strong>Stop automatic renewal</strong>. Paid access continues until the term ends.</p>
                <a style="{{ $linkStyle }}" href="{{ $orderUrl }}#automatic-renewal">Manage my subscription</a>
            @else
                <p>No automatic renewal. You can renew manually after expiry.</p>
            @endif
            <p><a style="{{ $linkStyle }}" href="{{ $orderUrl }}">View order and payment details</a></p>
            <p style="font-size:14px">Private features are available to the player and currently linked accounts. Buying Plus does not create an account link or share billing access.</p>
        @endunless
        <p>Need help? Email <a style="{{ $linkStyle }}" href="mailto:support@capetennis.co.za">support@capetennis.co.za</a> and mention order P{{ $order->id }}.</p>
        <strong>The Cape Tennis Team</strong>
    </div>
</div>
</body>
</html>
