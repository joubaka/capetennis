@extends('layouts.contentNavbarLayout')
@section('title', 'Family player access')
@section('content')
<div class="container-xxl container-p-y" style="max-width:1100px">
  <a href="{{ route('my.tennis', ['tab' => 'manage']) }}" class="d-inline-block py-2">← My Tennis</a>
  <h1 class="h3">Family player access</h1>
  <p>Mom and dad can use their own accounts for the same player. Linking is free. Plus is shared for that player when active; purchases, receipts and billing stay with the payer.</p>
  <p class="small text-muted">Each player can have up to two parent or family accounts in total, separate from the player's verified own account. If both family places are taken, contact Cape Tennis support to review a replacement before adding another account.</p>
  @if(session('success'))<div class="alert alert-success" role="status">{{ session('success') }}</div>@endif
  @if($errors->any())<div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>@endif
  <div class="card mb-4"><div class="card-body">
    <h2 class="h5">My players</h2>
    @forelse($players as $player)
      <div class="border-bottom py-3">
        <div class="d-flex flex-wrap gap-2 align-items-center mb-2"><a class="fw-semibold" href="{{ route('my.tennis', ['player' => $player->id]) }}">{{ $player->full_name }}</a><span class="badge bg-label-primary">{{ $staff && ($relationshipKinds[$player->id] ?? null) === 'staff_preview' ? 'Staff preview' : (($relationshipKinds[$player->id] ?? null) === 'self' ? 'Player account' : 'Family access') }}</span><span class="badge bg-label-secondary">{{ in_array($player->id, $plusIds) ? 'Plus active' : 'No Plus' }}</span></div>
        @if(in_array($player->id, $shareableIds))
          <details><summary class="py-2">Share access with another parent or family member</summary>
            <form method="post" action="{{ route('player-access.store') }}" class="mt-2">@csrf
              <input type="hidden" name="type" value="invite"><input type="hidden" name="player_id" value="{{ $player->id }}">
              <label class="form-label" for="invite-email-{{ $player->id }}">Their account email</label>
              <div class="d-flex flex-wrap gap-2"><input id="invite-email-{{ $player->id }}" style="flex:1 1 220px;min-width:0" class="form-control" type="email" name="email" maxlength="255" required autocomplete="email"><button class="btn btn-primary" type="submit">Invite</button></div>
              <p class="form-text">They must confirm the invitation from their own mailbox. Only invite a person authorized to access this player's private profile. Approved guardians of a child can also invite and approve others.</p>
            </form>
          </details>
        @else
          <p class="small text-muted">Your existing access remains available. Request relationship review before inviting another parent. For adult players, sharing requires verified player-self authority.</p>
          <form method="post" action="{{ route('player-access.store') }}">@csrf<input type="hidden" name="type" value="request"><input type="hidden" name="player_id" value="{{ $player->id }}"><button class="btn btn-outline-primary" type="submit">Request relationship review</button></form>
        @endif
      </div>
    @empty <p>No linked players yet. Find the existing player in <a href="{{ route('my.tennis', ['tab' => 'manage']) }}">My Tennis → Link a player</a> to request access.</p>
    @endforelse
    @if($players->count() >= \App\Services\MyTennisService::PLAYER_LIMIT)<p class="form-text">Showing the first {{ $players->count() }} linked players. Open another player's My Tennis page to manage their profile.</p>@endif
  </div></div>
  @if($selected)
    <div class="card mb-4"><div class="card-body"><h2 class="h5">Request access to {{ $selected->full_name }}</h2>
      <p>Confirm your email, then an approved guardian or Cape Tennis support reviews the relationship. Searching or paying for a player does not grant access.</p>
      <form method="post" action="{{ route('player-access.store') }}">@csrf<input type="hidden" name="type" value="request"><input type="hidden" name="player_id" value="{{ $selected->id }}"><button class="btn btn-primary" type="submit">Request access</button></form>
    </div></div>
  @endif
  <div class="card mb-4"><div class="card-body"><h2 class="h5">Pending invitations and requests</h2>
    @forelse($pending as $access)
      <div class="border-bottom py-3"><strong>{{ $access->player?->full_name ?? 'Player unavailable' }}</strong>
        <p class="mb-2">{{ $access->type === 'invite' ? 'Invitation' : 'Access request' }} · {{ $access->email_confirmed_at ? 'Awaiting approval' : 'Awaiting email confirmation' }} · Expires {{ $access->expires_at->format('j M Y') }}</p>
        @if($access->created_by === auth()->id())
          <p class="small text-muted">{{ $access->type === 'invite' ? 'Sent to '.$access->email : 'Check your mailbox and confirm the request. If no approved guardian can review it, Cape Tennis support can review it here.' }}</p>
          <form method="post" action="{{ route('player-access.cancel', $access) }}">@csrf @method('DELETE')<button class="btn btn-outline-secondary" type="submit">Cancel / replace</button></form>
        @else <p class="small text-muted">Open the confirmation link sent to your email to accept. No access changes until you confirm.</p>@endif
      </div>
    @empty <p class="text-muted">No pending invitations or requests.</p>@endforelse
    <div class="mt-3">{{ $pending->withQueryString()->links() }}</div>
  </div></div>
  <div class="card mb-4"><div class="card-body"><h2 class="h5">{{ $staff ? 'Staff relationship review' : 'Requests for your approval' }}</h2>
    <p class="small text-muted">Only approve a relationship you have verified. If there is any uncertainty or a dispute, contact Cape Tennis support. Removing another person's access requires staff review; each person can unlink their own account in My Tennis.</p>
    @forelse($reviews as $access)
      <div class="border-bottom py-3"><strong>{{ $access->player?->full_name ?? 'Player unavailable' }}</strong><p style="overflow-wrap:anywhere">{{ $access->creator?->name ?? 'Account unavailable' }} ({{ $access->email }}) requested family access. Approval grants access to this account.</p>
        @if($staff)<p class="small text-muted">Player #{{ $access->player_id }} · Account #{{ $access->target_user_id }} · {{ $access->email }}</p>@endif
        <form method="post" action="{{ route('player-access.decide', $access) }}">@csrf
          @if($staff)
            <label class="form-label" for="kind-{{ $access->id }}">Verified relationship</label><select id="kind-{{ $access->id }}" class="form-select mb-2" name="kind"><option value="guardian">Guardian of a child</option><option value="self">Player themselves</option><option value="family">Family access only (no sharing authority)</option></select>
            <label class="form-label" for="reason-{{ $access->id }}">Review evidence / reason</label><textarea id="reason-{{ $access->id }}" class="form-control mb-2" name="reason" minlength="5" maxlength="500" required></textarea>
          @endif
          <div class="d-flex flex-wrap gap-2"><button class="btn btn-primary" type="submit" name="decision" value="approve">Approve access</button><button class="btn btn-outline-danger" type="submit" name="decision" value="decline">Decline</button></div>
        </form>
      </div>
    @empty <p class="text-muted">No confirmed requests awaiting your review.</p>@endforelse
    <div class="mt-3">{{ $reviews->withQueryString()->links() }}</div>
  </div></div>
  @if($staff)
    <details class="card"><summary class="card-body">Staff: verify an existing relationship</summary><div class="card-body pt-0">
      <p>Check the exact account and player identity before confirming. Existing links and contact details alone are not verification. This can verify an existing legacy link without removing it.</p>
      <form method="post" action="{{ route('player-access.verify') }}">@csrf
        <div class="row g-2"><div class="col-sm-6"><label for="verify-player" class="form-label">Player ID</label><input id="verify-player" class="form-control" type="number" min="1" name="player_id" required></div><div class="col-sm-6"><label for="verify-user" class="form-label">Account ID</label><input id="verify-user" class="form-control" type="number" min="1" name="user_id" required></div></div>
        <label for="verify-kind" class="form-label mt-2">Verified relationship</label><select id="verify-kind" class="form-select" name="kind"><option value="guardian">Guardian of a child</option><option value="self">Player themselves</option><option value="family">Family access only</option></select>
        <label for="verify-reason" class="form-label mt-2">Verification evidence / reason</label><textarea id="verify-reason" class="form-control" name="reason" minlength="5" maxlength="500" required></textarea>
        <button class="btn btn-primary mt-3" type="submit">Confirm verified relationship</button>
      </form>
    </div></details>
  @endif
</div>
@endsection
