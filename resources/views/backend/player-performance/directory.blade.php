@php
    $configData = Helper::appClasses();
@endphp
@extends('layouts.backend')
@section('title', 'CTR · all players')
@section('page-style')
@include('backend.player-performance.partials.ctr-directory-style')
@endsection
@section('content')
<div class="operational-page">
@include('backend.partials.operational-controls')
<div class="ctr-directory">
    <header class="ctr-hero"><div><h1>All players</h1><p>Find any player, including players without a saved CTR.</p></div><x-ctr-mark size="heading" /></header>
    @include('backend.player-performance.partials.workspace-nav', ['activeRatingView' => 'directory'])
    <div class="ctr-content">
    <form method="get" class="row g-3 mb-3" aria-label="Find any player">
        <div class="col-12 col-md-8"><label for="search" class="form-label">Player name or #ID</label><input type="search" id="search" name="search" class="form-control" maxlength="100" value="{{ $search }}" placeholder="Name, surname or #123"></div>
        <div class="col-12 col-md-4 d-flex align-items-end gap-2"><button class="btn btn-primary">Search players</button><a class="btn btn-outline-secondary" href="{{ route('backend.player-performance.directory') }}">Reset</a></div>
    </form>
    @if($errors->any())<div class="alert alert-danger" role="alert">@foreach($errors->all() as $error)<p class="mb-0">{{ $error }}</p>@endforeach</div>@endif
    <p role="status"><strong>{{ number_format($players->total()) }}</strong> {{ Str::plural('player', $players->total()) }} · alphabetical by surname</p>
    <ul class="list-group mb-3">
        @forelse($players as $player)
            @php
                $rawBirth = (string) $player->getRawOriginal('dateOfBirth');
                try { $birth = \Carbon\CarbonImmutable::createFromFormat('!Y-m-d', $rawBirth); } catch (\Throwable) { $birth = null; }
                $birthYear = $birth && $birth->format('Y-m-d') === $rawBirth && $birth->year >= 1000 && $birth->lessThanOrEqualTo(today()) ? $birth->year : null;
                $normalGender = strtolower(trim((string) $player->gender));
                $genderLabel = in_array($normalGender, ['1','male','m','boy','boys'], true) ? 'Boys' : (in_array($normalGender, ['2','female','f','girl','girls'], true) ? 'Girls' : 'Gender not recorded');
            @endphp
            <li class="list-group-item">
                <div class="ctr-player"><a href="{{ route('backend.player-performance.show', ['player' => $player->id, 'ball_type' => 'standard']) }}">{{ $player->name }} {{ $player->surname }}</a><p>#{{ $player->id }} · {{ $birthYear ? 'Born '.$birthYear : 'Birth year not recorded' }} · {{ $genderLabel }}</p>
                <div class="ctr-player-actions"><a href="{{ route('backend.player-performance.show', ['player' => $player->id, 'ball_type' => 'standard']) }}">Rating &amp; evidence</a><a href="{{ route('backend.player.profile', ['id' => $player->id]) }}">Open profile <span aria-hidden="true">↗</span></a></div></div>
            </li>
        @empty
            <li class="list-group-item py-4"><strong>No matching players.</strong><p class="mb-0">Try part of a name or an exact player ID such as #123.</p></li>
        @endforelse
    </ul>
    {{ $players->links('pagination::bootstrap-5') }}
    </div>
</div>
</div>
@endsection
