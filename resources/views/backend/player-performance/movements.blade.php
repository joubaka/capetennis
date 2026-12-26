@php($configData = Helper::appClasses())
@extends('layouts.backend')
@section('title', 'CTR movements')
@section('page-style')
<style>.ctr-movements-table{min-width:780px;table-layout:auto}.ctr-movements-table th,.ctr-movements-table td{word-break:normal;overflow-wrap:normal;white-space:normal}.ctr-movements-table th:first-child,.ctr-movements-table td:first-child{min-width:180px}.ctr-movements-table td:nth-child(2),.ctr-movements-table td:nth-child(3){min-width:140px}</style>
@endsection
@section('content')
<div class="operational-page">
@include('backend.partials.operational-controls')
<header class="mb-3"><h1>CTR movements</h1><p>Compare actual saved scores on two dates. These changes are not a measure of player improvement.</p></header>
@include('backend.player-performance.partials.workspace-nav', ['activeRatingView' => 'movements'])
<div class="card p-3 mb-3">
    <form method="get" class="row g-3" aria-label="CTR movement filters">
        <div class="col-12 col-sm-6 col-lg-3"><label class="form-label" for="movement-period">Comparison</label><select class="form-select" id="movement-period" name="period">
            @foreach(['daily'=>'Daily · 1 day apart', 'weekly'=>'Weekly · 7 days apart', 'monthly'=>'Monthly · 1 calendar month apart', 'custom'=>'Custom dates'] as $value=>$label)<option value="{{ $value }}" @selected($settings['period']===$value)>{{ $label }}</option>@endforeach
        </select></div>
        <div class="col-12 col-sm-6 col-lg-3"><label class="form-label" for="movement-to">End date</label><input class="form-control" type="date" id="movement-to" name="to" value="{{ $settings['to'] }}" required></div>
        <div class="col-12 col-sm-6 col-lg-3"><label class="form-label" for="movement-from">Start date · custom only</label><input class="form-control" type="date" id="movement-from" name="from" value="{{ $settings['from'] }}"><small>Daily, weekly and monthly calculate this date from the end date.</small></div>
        <div class="col-12 col-sm-6 col-lg-3"><label class="form-label" for="movement-pool">Ball pool</label><select class="form-select" id="movement-pool" name="ball_pool">
            @foreach(['standard'=>'CTR · Green/Yellow', 'orange'=>'Orange', 'red'=>'Red'] as $value=>$label)<option value="{{ $value }}" @selected($settings['ball_pool']===$value)>{{ $label }}</option>@endforeach
        </select></div>
        <div class="col-12 col-sm-6 col-lg-3"><label class="form-label" for="movement-direction">Show</label><select class="form-select" id="movement-direction" name="direction">
            @foreach(['gainers'=>'Biggest gains', 'losers'=>'Biggest drops', 'all'=>'All comparable', 'unranked'=>'Unavailable comparisons'] as $value=>$label)<option value="{{ $value }}" @selected($settings['direction']===$value)>{{ $label }}</option>@endforeach
        </select></div>
        <div class="col-12 col-sm-6 col-lg-3"><label class="form-label" for="movement-search">Player name</label><input class="form-control" id="movement-search" name="search" maxlength="100" value="{{ $settings['search'] }}"></div>
        <div class="col-12 col-sm-6 col-lg-3"><label class="form-label" for="movement-event">Individual event · optional</label><select class="form-select" id="movement-event" name="event_id"><option value="">All players</option>@foreach($eventOptions as $choice)<option value="{{ data_get($choice,'id') }}" @selected((int)$settings['event_id']===(int)data_get($choice,'id'))>{{ data_get($choice,'name') }} (#{{ data_get($choice,'id') }})</option>@endforeach</select><small>Current active paid participants in this exact event.</small></div>
        <div class="col-12 col-sm-6 col-lg-3"><label class="form-label" for="movement-size">Rows per page</label><select class="form-select" id="movement-size" name="per_page">@foreach([25,50,100] as $size)<option value="{{ $size }}" @selected($settings['per_page']===$size)>{{ $size }}</option>@endforeach</select></div>
        <div class="col-12"><button class="btn btn-primary" type="submit">Compare saved CTR</button></div>
    </form>
</div>
@if($errors->any())<div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>@endif
<p><strong>Requested dates:</strong> {{ $settings['from'] }} → {{ $settings['to'] }} · {{ \App\Services\Performance\BallRatingModel::LABELS[$settings['ball_pool']] }}.
@if($event) <strong>Current event filter:</strong> {{ $event->name }} (#{{ $event->id }}). @endif</p>
<p class="small">History is retained prospectively from successful saves after this feature is installed. Earlier dates are not reconstructed.
@if($archiveRange?->first_date) Available build dates span {{ $archiveRange->first_date }} to {{ $archiveRange->last_date }}; some dates may be missing. @endif
When several builds exist on a date, the latest successful build is used.</p>
<div class="row g-3 mb-3">
@foreach(['Start' => $startBuild, 'End' => $endBuild] as $label=>$build)
    <div class="col-12 col-md-6"><div class="card p-3 h-100"><strong>{{ $label }} saved build</strong>
    @if($build)<span>{{ $build->built_at }} SAST · build #{{ $build->id }}</span><small>Calculation as of {{ $build->as_of }} · model {{ $build->model_version }}</small>
    @else<span>No build on the requested date.</span>@endif</div></div>
@endforeach
</div>
@if($issue)
    <div class="alert alert-info" role="status">{{ $issue }}</div>
@else
    <p class="small">Only saved scores in the same ball pool, model, policy and unchanged connected comparison group are ranked. Changed groups, new players and within-group estimates appear under “Unavailable comparisons”. Confidence describes evidence, not rating accuracy.</p>
    <p>{{ number_format($counts['comparable'] ?? 0) }} comparable players · {{ number_format(array_sum($counts)-($counts['comparable'] ?? 0)) }} unavailable comparisons.</p>
    <div class="table-responsive"><table class="table table-striped align-middle ctr-movements-table"><caption>Actual saved {{ \App\Services\Performance\BallRatingModel::LABELS[$settings['ball_pool']] }} score movement · {{ $settings['from'] }} to {{ $settings['to'] }}</caption>
        <thead><tr><th>Player</th><th>Start score</th><th>End score</th><th>CTR point change</th><th>Comparison</th></tr></thead><tbody>
        @forelse($players as $player)<tr><td>{{ trim($player->name.' '.$player->surname) }}</td>
            <td>@if($player->start_score!==null){{ number_format($player->start_score,1) }}<small class="d-block">{{ $player->start_confidence }} confidence{{ $player->start_suggested ? ' · Suggested CTR' : '' }}</small>@else — @endif</td>
            <td>@if($player->end_score!==null){{ number_format($player->end_score,1) }}<small class="d-block">{{ $player->end_confidence }} confidence{{ $player->end_suggested ? ' · Suggested CTR' : '' }}</small>@else — @endif</td>
            <td>@if($player->movement_status==='comparable'){{ $player->raw_delta>0 ? '+' : '' }}{{ number_format($player->raw_delta,1) }}@else — @endif</td>
            <td>{{ \App\Services\Performance\PlayerRatingMovements::STATUSES[$player->movement_status] }}</td></tr>
        @empty<tr><td colspan="5">No players match these filters.</td></tr>@endforelse
        </tbody></table></div>
    {{ $players->links('pagination::bootstrap-5') }}
@endif
</div>
@endsection
