@extends('layouts.contentNavbarLayout')
@section('title', 'Confirm player access')
@section('content')
<div class="container-xxl container-p-y" style="max-width:720px"><div class="card"><div class="card-body">
  @if($errors->any())<div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>@endif
  <h1 class="h4">{{ $access->type === 'invite' ? 'Accept shared player access' : 'Confirm your access request' }}</h1>
  <p>{{ $access->player->full_name }}</p>
  <p>You are signed in as {{ auth()->user()->email }}. {{ $access->type === 'invite' ? 'Accepting links this player to your account. Active Plus access for this player is shared; billing stays with the payer.' : 'Confirming proves you received the email. An approved guardian or Cape Tennis support must still approve your relationship.' }}</p>
  @if($access->status === 'accepted')<div class="alert alert-success">This invitation has already been accepted.</div>
  @else <form method="post" action="{{ route('player-access.confirm.store', $access) }}">@csrf<input type="hidden" name="token" value="{{ $token }}"><button class="btn btn-primary" type="submit">{{ $access->type === 'invite' ? 'Accept invitation' : 'Confirm request' }}</button></form>@endif
  <a class="d-inline-block py-3" href="{{ route('player-access.index') }}">Back to family access</a>
</div></div></div>
@endsection
