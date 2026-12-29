<nav class="ctr-workspace-nav d-flex flex-wrap align-items-start gap-2 p-3 border-bottom" aria-label="CTR workspace">
    <a class="btn {{ ($activeRatingView ?? '') === 'ratings' ? 'btn-primary' : 'btn-outline-primary' }}" @if(($activeRatingView ?? '') === 'ratings') aria-current="page" @endif href="{{ route('backend.player-performance.ratings') }}">Rated players</a>
    <a class="btn {{ ($activeRatingView ?? '') === 'directory' ? 'btn-primary' : 'btn-outline-primary' }}" @if(($activeRatingView ?? '') === 'directory') aria-current="page" @endif href="{{ route('backend.player-performance.directory') }}">All players</a>
    <a class="btn {{ ($activeRatingView ?? '') === 'movements' ? 'btn-primary' : 'btn-outline-primary' }}" @if(($activeRatingView ?? '') === 'movements') aria-current="page" @endif href="{{ route('backend.player-performance.movements') }}">Movements</a>
    <a class="btn {{ ($activeRatingView ?? '') === 'approvals' ? 'btn-primary' : 'btn-outline-primary' }}" @if(($activeRatingView ?? '') === 'approvals') aria-current="page" @endif href="{{ route('backend.events.ctr-approvals') }}">Event approvals</a>
    <details class="ctr-workspace-tools">
        <summary class="btn btn-outline-secondary">Settings &amp; tools</summary>
        <div class="d-flex flex-wrap gap-2 p-2">
            <a class="btn btn-outline-secondary" href="{{ route('backend.superadmin.workspace', ['tab' => 'settings']) }}">Settings &amp; Plus plans</a>
            <a class="btn btn-outline-secondary" href="{{ route('backend.player-performance.membership-preview.directory') }}">Plus preview</a>
            <a class="btn btn-outline-secondary" href="{{ route('backend.player-performance.masters-review') }}">Masters qualification</a>
            <a class="btn btn-outline-secondary" href="{{ route('backend.integrations.teamsheet.tennis.index') }}">TeamSheet results</a>
            <a class="btn btn-outline-secondary" href="{{ route('backend.player-performance.index') }}">Finishing-score pilot</a>
            <a class="btn btn-outline-secondary" href="{{ route('backend.player-performance.ratings', ['view' => 'recorded']) }}">Recorded comparison groups</a>
        </div>
    </details>
</nav>
