@extends('layouts.backend')
@section('title', 'Event communications')
@section('content')
@php
$canCampNominees = app(\App\Services\EventCommunicationService::class)->canContactCampNominees($event,auth()->user());
@endphp
@include('backend.event.partials.header', ['eventWorkspaceActive' => 'communications', 'eventWorkspaceRegionalOnly' => $teamAudience && !app(\App\Services\EventCommunicationService::class)->managesWholeEvent($event, auth()->user())])
<div class="d-flex flex-wrap gap-2 mb-3"><a class="btn btn-outline-primary" href="{{ route('backend.event-mail-log.index',$event) }}">Event email log</a><a class="btn btn-outline-secondary" href="#email-history">Email history</a></div>
@foreach(['success'=>'success','warning'=>'warning','error'=>'danger','info'=>'info'] as $flash=>$style)
@if(session($flash))<div class="alert alert-{{ $style }}" role="status">{{ session($flash) }}</div>@endif
@endforeach
<div class="mb-4">
@if($teamAudience)
<a class="btn btn-primary mb-3" href="{{ route('backend.regional-registration-mail.compose', ['event' => $event]) }}">Registration open email</a>
<form method="get" class="mb-3"><input type="hidden" name="compose" value="1">@foreach(request()->except(['team_search','compose']) as $key=>$value)@if(is_scalar($value))<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endif @endforeach<label>Find a team <input name="team_search" value="{{ request('team_search') }}" class="form-control" maxlength="100"></label><button class="btn btn-outline-primary">Search teams</button></form>
@endif
<h4>{{ $event->name }} — {{ $wrapUp ? 'Event summary' : 'Send an email' }}</h4>
<p>{{ $wrapUp ? 'Edit the thank-you message and review the recipients before sending.' : 'Choose who you want to email, write your message, then check it before sending.' }}</p>

@if($errors->any())<div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>@endif
<form method="post" action="{{ route('backend.event-communications.preview', $event) }}" @unless($wrapUp) data-mail-compose @endunless class="card card-body mb-4">@csrf
@php
$composeOptions = $composeOptions ?? session('compose_options', []);
if ($wrapUp) $composeOptions = $wrapUp['options'] ?? ['scope' => $teamAudience ? 'all' : 'registrations', 'filter' => $event->isTeam() ? 'all' : 'paid', 'recipients' => 'players'];
@endphp
@if($wrapUp)
<input type="hidden" name="wrap_up" value="1"><input type="hidden" name="results_fingerprint" value="{{ old('results_fingerprint', $wrapUp['results_fingerprint']) }}">
<input type="hidden" name="context_fingerprint" value="{{ old('context_fingerprint', $wrapUp['context_fingerprint']) }}">
@foreach(['scope', 'filter', 'recipients'] as $field)
<input type="hidden" name="{{ $field }}" value="{{ $composeOptions[$field] }}">
@endforeach
<p><strong>Audience</strong> · Confirmed participants and their player contacts</p>
@if($wrapUp['previously_sent'])
<div class="alert alert-warning">A wrap-up was already approved for this event. You can review and confirm an additional summary.</div>
@endif
<details class="border rounded p-3 mb-3">
  <summary>Used in this draft</summary>
  <ul class="mt-2 mb-2">
    @foreach($wrapUp['sources'] as $source)<li class="text-break">{{ $source }}</li>@endforeach
  </ul>
  @unless($wrapUp['results_available'])<p class="mb-2">No published results summary is available.</p>@endunless
  @if($wrapUp['weather_review'])
    <p class="mb-1">Check these updates before mentioning a disruption:</p>
    <ul class="mb-2">@foreach($wrapUp['weather_review'] as $notice)<li class="text-break">{{ $notice }}</li>@endforeach</ul>
  @endif
  <p class="form-text">Refreshing replaces the subject and message with a new draft.</p>
  <a class="btn btn-outline-secondary" href="{{ route('backend.event-communications.index', ['event' => $event, 'wrap_up' => 1, 'rebuild_wrap_up' => 1]) }}" onclick="return confirm('Replace the subject and message with a new draft?')">Refresh from event sources</a>
</details>
@if($wrapUp['send_state'] === 'too_early')
<div class="alert alert-info">You can prepare and review the draft now. Sending opens after the event ends.</div>
@elseif($wrapUp['send_state'] === 'unavailable')
<div class="alert alert-info">Sending is unavailable for this event.</div>
@endif
@endif
@if(!empty($composeOptions['followup_nomination_id']))
@foreach(['scope','filter','recipients','individual_key','followup_nomination_id'] as $field)
<input type="hidden" name="{{ $field }}" value="{{ $composeOptions[$field] }}">
@endforeach
<p><strong>Audience</strong> · {{ $search }} and their player contacts only</p>
@endif
@unless($wrapUp || !empty($composeOptions['followup_nomination_id']))
@foreach(['category_event_id','registration_id','direct_email'] as $field)
@if(old($field,$composeOptions[$field] ?? null))<input type="hidden" name="{{ $field }}" value="{{ old($field,$composeOptions[$field] ?? '') }}">@endif
@endforeach
<div class="row g-3">
<div class="col-md-4"><label class="form-label" for="communication-scope">Who is this for?</label><select class="form-select" id="communication-scope" name="scope">@foreach(($teamAudience ? ['all'=>'Everyone you can contact for this event','nominations'=>'All nominated players','region'=>'A region','team'=>'Selected teams','individual'=>'A player'] : (['all'=>$canCampNominees?'All event players and approved camp nominees':'All event players','registrations'=>'Registered players','individual'=>'A player'] + (\App\Support\EventCapabilities::nominations($event) || $canCampNominees ? ['nominations'=>$canCampNominees?'Approved camp nominees':'Nominated players'] : []) + ($event->isMasters() ? ['invitations'=>'Invited players'] : []))) as $key=>$label)<option value="{{ $key }}" @selected(old('scope', $composeOptions['scope'] ?? ($search !== '' ? 'individual' : 'all'))===$key)>{{ $label }}</option>@endforeach@if($canRankingMail)<option value="rankings" @selected(old('scope', $composeOptions['scope'] ?? '')==='rankings')>Regional rankings</option>@endif@if(in_array(old('scope',$composeOptions['scope'] ?? null),['direct','legacy_registered'],true))<option value="{{ old('scope',$composeOptions['scope'] ?? '') }}" selected>Original selected recipients (review required)</option>@endif</select></div>
<div class="col-md-4"><label class="form-label" for="communication-filter">Player status</label><select class="form-select" id="communication-filter" name="filter">@foreach(($teamAudience ? ['all'=>'Any status','not_registered'=>'Not registered / unpaid','payment_pending'=>'Checkout pending','paid'=>'Paid','declined'=>'Declined','withdrawn'=>'Withdrawn','reserves'=>'Reserves'] : (['all'=>'Any status','not_registered'=>'Not registered / unpaid','payment_pending'=>'Checkout pending','paid'=>'Paid','withdrawn'=>'Withdrawn'] + ($event->isMasters() ? ['declined'=>'Declined','reserves'=>'Reserves'] : []))) as $key=>$label)<option value="{{ $key }}" @selected(old('filter', $composeOptions['filter'] ?? 'all')===$key)>{{ $label }}</option>@endforeach</select></div>
<div class="col-md-4"><label class="form-label" for="communication-recipients">Send to</label><select class="form-select" id="communication-recipients" name="recipients">@if($teamAudience)<option value="both" @selected(old('recipients',$composeOptions['recipients'] ?? 'both')==='both')>Players, parents and regional managers</option>@endif<option value="players" @selected(old('recipients', $composeOptions['recipients'] ?? ($teamAudience ? 'both' : 'players'))==='players')>Players and parents</option>@if($teamAudience)<option value="managers" @selected(old('recipients', $composeOptions['recipients'] ?? '')==='managers')>Regional managers only</option>@endif</select>@if($teamAudience)<div class="form-text">Each contact receives one message, including regional managers for the selected teams.</div>@endif</div>
@if($teamAudience)
<div class="col-md-4" data-scope="region"><label class="form-label" for="communication-region">Region</label><select class="form-select" id="communication-region" name="region_id"><option value="">Choose a region</option>@foreach($regions as $region)<option value="{{ $region->region_id }}" @selected((string)old('region_id', $composeOptions['region_id'] ?? '')===(string)$region->region_id)>{{ $region->region?->region_name }}</option>@endforeach</select></div>
<div class="col-md-8" data-scope="team"><fieldset><legend class="fs-6">Teams</legend><div class="border rounded p-2" style="max-height:16rem;overflow:auto">@php($selectedTeamIds = array_map('strval', (array) old('team_ids', $composeOptions['team_ids'] ?? (isset($composeOptions['team_id']) ? [$composeOptions['team_id']] : []))))@forelse($teams as $team)<label class="d-flex align-items-center gap-2 p-2"><input class="form-check-input m-0" type="checkbox" name="team_ids[]" value="{{ $team->id }}" @checked(in_array((string)$team->id, $selectedTeamIds, true))> {{ $team->name }}</label>@empty<p class="mb-0">No matching teams.</p>@endforelse</div><div class="form-text">Select one or more teams to review and send the same message together.</div></fieldset></div>
@endif
<div class="col-md-6" data-scope="individual">
<label class="form-label" for="communication-individual">Individual</label>
<input class="form-control" id="communication-individual" name="individual_search_name" value="{{ old('individual_search_name', $search) }}" maxlength="100" autocomplete="off" placeholder="Type a name and choose a match" aria-describedby="individual-search-status" aria-controls="individual-search-results" aria-expanded="false">
<input type="hidden" id="communication-individual-key" name="individual_key" value="{{ old('individual_key', $composeOptions['individual_key'] ?? '') }}">
<div id="individual-search-status" class="form-text" role="status" aria-live="polite">Type a name to find an individual.</div>
<div id="individual-search-results" class="list-group mt-2" aria-label="Matching individuals" hidden></div>
<noscript><p class="form-text">Enable JavaScript to search for an individual.</p></noscript>
</div>
</div>
@if($canRankingMail)
<div data-scope="rankings" class="mt-3 border rounded p-3">
<h5>Regional rankings  -  players and parents</h5>
<p>Only current published rankings from linked regions are used. Each selected region must have a linked source and one published run. Exclusions do not renumber the original positions; tied ranks include every player at that position.</p>
<div class="row g-3">
<div class="col-md-6"><label for="ranking-regions" class="form-label">Regions (leave empty for all event regions)</label><select multiple size="5" class="form-select" id="ranking-regions" name="ranking_region_ids[]">@foreach($regions as $region)<option value="{{ $region->region_id }}" @selected(in_array($region->region_id,old('ranking_region_ids',[])))>{{ $region->region?->region_name }}</option>@endforeach</select></div>
<div class="col-md-6"><label for="ranking-lists" class="form-label">Ranking lists (leave empty for all selected regions -  lists)</label><select multiple size="5" class="form-select" id="ranking-lists" name="ranking_list_ids[]">@foreach($rankingLists as $list)<option value="{{ $list->id }}" @selected(in_array($list->id,old('ranking_list_ids',[])))>{{ $regions->filter(fn($region)=>(int)$region->rankingSource?->series_id===(int)$list->series_id)->map(fn($region)=>$region->region?->region_name)->implode(', ') }}  -  {{ $list->category?->name }} (#{{ $list->id }})</option>@endforeach</select></div>
<div class="col-12"><label for="rank-numbers" class="form-label">Original rank numbers</label><input id="rank-numbers" class="form-control" name="rank_numbers" maxlength="1000" value="{{ old('rank_numbers') }}" placeholder="All ranks, or 9, 11, 14-18"><div class="form-text">The same numbers apply within every selected list. Leave empty for everyone.</div></div>
</div>
@foreach(['team_listed'=>'Players currently on any team list in this event (including unpaid players)','declined'=>'Players who declined','reserves'=>'Reserves','withdrawn'=>'Withdrawn players'] as $flag=>$label)<label class="d-block mt-2"><input type="checkbox" name="exclude_{{ $flag }}" value="1" @checked(old('exclude_'.$flag))> Exclude {{ $label }}</label>@endforeach
@if($rankingLists->isEmpty())<p class="alert alert-warning mt-3">No linked ranking lists are available. Link the region ranking sources before using this audience.</p>@endif
</div>
@endif
@endunless
<label class="form-label mt-3" for="communication-subject">Subject</label><input class="form-control" id="communication-subject" name="subject" required maxlength="200" value="{{ old('subject', $wrapUp['subject'] ?? session('compose_subject', $event->name.' — Update')) }}">
<label class="form-label mt-3" for="communication-body">Message</label><textarea class="form-control" id="communication-body" name="body" rows="12" required maxlength="30000">{{ old('body',$wrapUp['body'] ?? session('compose_body')) }}</textarea>
<details class="border rounded p-3 mt-3" @if($errors->has('from_name') || $errors->has('from_address') || $errors->has('reply_to')) open @endif><summary>Sender details</summary><div class="mt-3">@include('backend.partials.email-sender-fields', ['mailSenderDefaults' => $composeOptions, 'allowFromAddress' => true])</div></details>
<p class="form-text">{{ $wrapUp ? 'Add a personal highlight or thank the people who helped on the day.' : 'Write an update, share arrangements or send a payment or clothing reminder. Only your message is included. Review one example and approve here before sending.' }}</p>
<button class="btn btn-primary align-self-start">{{ $wrapUp ? 'Review recipients' : 'Preview email' }}</button>
</form>
</div>
<div class="d-flex flex-wrap gap-2 mb-3" aria-label="Email report scope">
@foreach(['all'=>'All event emails'] + (\App\Support\EventCapabilities::invitations($event) ? ['invitations'=>'Invitations only'] : []) as $scopeKey=>$scopeLabel)<a class="btn btn-outline-primary" href="{{ route('backend.event-communications.index',array_merge(['event'=>$event],request()->except(['history_page','report_scope','batch']),['report_scope'=>$scopeKey])) }}#email-history" @if($reportContext['report_scope']===$scopeKey) aria-current="page" @endif>{{ $scopeLabel }}</a>@endforeach
@if($batch)<a class="btn btn-outline-primary" href="{{ route('backend.event-communications.index',array_merge(['event'=>$event],request()->except(['history_page','report_scope']),['batch'=>$batch->id,'report_scope'=>'batch'])) }}#email-history" @if($reportContext['report_scope']==='batch') aria-current="page" @endif>This batch only</a>@endif
</div>
@if($batch)
@php($coveredPlayers = collect($batch->recipients)->flatMap(fn ($recipient) => $recipient['player_keys'] ?? [])->unique()->count())
@if($coveredPlayers)<p>Selected batch: {{ $coveredPlayers }} distinct players covered; {{ $batch->serverAcceptedPlayerCount() }} players with a mail-server-accepted contact; {{ count($batch->recipients) }} emails; {{ count($batch->issues ?? []) }} missing contacts.</p>@endif
@if($batch?->status === 'scheduled' && !empty($batch->options['scheduled_for']))
  <p role="status">Announcement email delivery is scheduled to begin at {{ \Illuminate\Support\Carbon::parse($batch->options['scheduled_for'])->setTimezone(config('app.timezone'))->format('H:i') }} or when the next queue worker runs.</p>
@elseif(!empty($batch?->options['announcement_mail_issue']))
  <p class="alert alert-warning" role="status">{{ $batch->options['announcement_mail_issue'] }}</p>
@endif
@endif
@if($batch && $batch->approved_at && $summary && !$summary['all_server_accepted'])<p class="text-muted">Mail-server acceptance is not yet confirmed for every approved email.</p>@endif
@include('backend.partials.mail-report',['report'=>$historyReport,'reportEvent'=>$event,'reportTitle'=>$reportContext['report_scope']==='all' ? 'All event email history' : ($reportContext['report_scope']==='invitations' ? 'Invitation email history' : 'Selected batch email history')])
<details class="card card-body mb-4" @if($drafts->isNotEmpty()) open @endif><summary class="h5 mb-0">Messages awaiting review</summary><div class="mt-3">
@forelse($drafts as $draft)<div class="mb-3"><strong>{{ $draft->subject }}</strong><p>A player action prepared this email. It has not been sent.</p><form method="post" action="{{ route('backend.event-communications.drafts.preview',[$event,$draft]) }}" data-mail-launch>@csrf<button class="btn btn-outline-primary">Review and approve draft</button></form></div>@empty<p>No system messages awaiting review.</p>@endforelse
@if($drafts instanceof \Illuminate\Contracts\Pagination\Paginator){{ $drafts->withQueryString()->links('pagination::bootstrap-5') }}@endif
</div></details>
<h3 class="h5">Reviewed campaigns</h3>
@forelse($batches as $item)<a class="d-block mb-2 text-break" href="{{ route('backend.event-communications.index',array_merge(['event'=>$event],request()->except(['history_page','batch','report_scope']),['batch'=>$item->id,'report_scope'=>'batch'])) }}#email-history">{{ $item->subject }} - {{ count($item->recipients) }} emails - {{ $item->approved_at ? 'Approved' : 'Awaiting approval' }} - {{ $item->created_at }}</a>@empty<p>No email previews yet.</p>@endforelse
{{ $batches->withQueryString()->links('pagination::bootstrap-5') }}
@if($batch && $batch->issues)<details class="mt-3"><summary>Selected batch: missing contacts / excluded recipients</summary><ul>@foreach($batch->issues as $issue)<li>{{ $issue }}</li>@endforeach</ul></details>@endif
@unless($wrapUp || !empty($composeOptions['followup_nomination_id']))
<script>
const scopeSelect = document.getElementById('communication-scope');
const statusFilter = document.getElementById('communication-filter');
const statusOptions = [...statusFilter.options].map(option => option.cloneNode(true));
let previousStatus = statusFilter.value;
let rosterFilterActive = false;
function updateScope(){
    const roster = @json($event->isTeam()) && ['all', 'region', 'team'].includes(scopeSelect.value);
    if (roster && !rosterFilterActive) {
        previousStatus = statusFilter.value;
        statusFilter.replaceChildren(new Option('All players on the roster', 'all', true, true));
    } else if (!roster && rosterFilterActive) {
        statusFilter.replaceChildren(...statusOptions.map(option => option.cloneNode(true)));
        statusFilter.value = previousStatus;
    }
    rosterFilterActive = roster;
    const ranking=scopeSelect.value==='rankings'; statusFilter.closest('.col-md-4').hidden=ranking; document.getElementById('communication-recipients').closest('.col-md-4').hidden=ranking;document.querySelectorAll('[data-scope]').forEach(el=>{el.hidden=el.dataset.scope!==scopeSelect.value; el.querySelectorAll('select,input').forEach(select=>{select.disabled=el.hidden;});});
}
scopeSelect.addEventListener('change',updateScope); updateScope();
(() => {
    const input = document.getElementById('communication-individual');
    const key = document.getElementById('communication-individual-key');
    const results = document.getElementById('individual-search-results');
    const status = document.getElementById('individual-search-status');
    const searchUrl = @json(route('backend.event-communications.index', $event));
    let timer, controller, requestNumber = 0;
    function closeResults() {
        results.hidden = true;
        input.setAttribute('aria-expanded', 'false');
    }
    function dismissResults() {
        requestNumber++;
        clearTimeout(timer);
        controller?.abort();
        closeResults();
    }
    function showResults(individuals) {
        results.replaceChildren();
        individuals.forEach(individual => {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'list-group-item list-group-item-action';
            button.textContent = individual.name;
            button.addEventListener('click', () => {
                requestNumber++;
                clearTimeout(timer);
                controller?.abort();
                key.value = individual.key;
                input.value = individual.name;
                input.setCustomValidity('');
                status.textContent = 'Selected: ' + individual.name;
                closeResults();
                input.focus();
            });
            results.append(button);
        });
        results.hidden = individuals.length === 0;
        input.setAttribute('aria-expanded', String(individuals.length > 0));
        status.textContent = individuals.length
            ? 'Choose a match below.' + (individuals.length === 100 ? ' Showing up to 100 matches; keep typing to narrow the results.' : '')
            : 'No matching individuals in your event scope.';
    }
    async function search(term, currentRequest) {
        if (!term) {
            status.textContent = 'Type a name to find an individual.';
            return;
        }
        controller = new AbortController();
        status.textContent = 'Searching…';
        const url = new URL(searchUrl, window.location.origin);
        url.searchParams.set('individual_search', term);
        try {
            const response = await fetch(url, {headers: {'Accept': 'application/json'}, signal: controller.signal});
            if (!response.ok) throw new Error('Search failed');
            const data = await response.json();
            if (currentRequest === requestNumber) showResults(data.individuals);
        } catch (error) {
            if (currentRequest === requestNumber && error.name !== 'AbortError') {
                status.textContent = 'Search unavailable. Type again to retry.';
                closeResults();
            }
        }
    }
    input.addEventListener('input', () => {
        key.value = '';
        input.setCustomValidity('');
        clearTimeout(timer);
        controller?.abort();
        closeResults();
        const currentRequest = ++requestNumber;
        const term = input.value.trim();
        status.textContent = term ? 'Searching…' : 'Type a name to find an individual.';
        timer = setTimeout(() => search(term, currentRequest), 250);
    });
    input.addEventListener('keydown', event => {
        if (event.key === 'ArrowDown' && !results.hidden) {
            event.preventDefault();
            results.querySelector('button')?.focus();
        }
        if (event.key === 'Escape') dismissResults();
        if (event.key === 'Enter' && !key.value) event.preventDefault();
    });
    results.addEventListener('keydown', event => {
        const buttons = [...results.querySelectorAll('button')];
        const index = buttons.indexOf(document.activeElement);
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            buttons[index + (event.key === 'ArrowDown' ? 1 : -1)]?.focus();
        }
        if (event.key === 'Escape') {
            dismissResults();
            input.focus();
        }
    });
    input.form.addEventListener('submit', event => {
        if (scopeSelect.value === 'individual' && !key.value) {
            event.preventDefault();
            input.setCustomValidity('Choose an individual from the matching results.');
            input.reportValidity();
        }
    });
    scopeSelect.addEventListener('change', () => {
        input.setCustomValidity('');
        if (scopeSelect.value !== 'individual') {
            requestNumber++;
            clearTimeout(timer);
            controller?.abort();
            closeResults();
        } else if (input.value.trim() && !key.value) {
            search(input.value.trim(), ++requestNumber);
        }
    });
    if (key.value) {
        status.textContent = 'Selected: ' + input.value;
    } else if (input.value.trim()) {
        search(input.value.trim(), ++requestNumber);
    }
})();
</script>
@endunless
@endsection
