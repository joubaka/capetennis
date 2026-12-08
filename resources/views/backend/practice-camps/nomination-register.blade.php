@php
 $filterLabels = \App\Services\Camps\CampNominationRegister::FILTERS;
 $mailLabels = ['not_sent'=>'Not sent','queued'=>'Queued','sending'=>'Sending','sent'=>'Sent','acceptance_unknown'=>'Needs delivery review','failed'=>'Failed','skipped'=>'Skipped'];
 $responseLabels = ['approved'=>'Not registered','paid'=>'Registered','checkout_pending'=>'Checkout in progress','declined'=>'Declined','withdrawn'=>'Withdrawn','revoked'=>'Revoked'];
 $filterUrl = fn ($changes) => route('backend.camps.show',[$plan]+array_filter(array_merge(request()->except(['nominees_page','links_page','submissions_page','mail_page']),$changes),fn($value)=>$value!==null&&$value!=='')) .'#camp-register';
 $mailOpen = $plan->event->published && $plan->event->registrationIsOpen() && (!$config?->registration_closes_at || now()->lte($config->registration_closes_at));
@endphp
<section class="card" id="camp-register" aria-labelledby="camp-register-title"><div class="card-body">
<h2 class="h4" id="camp-register-title">Nominations &amp; invitations</h2>
<p>Choose a division, review each player’s response, then select ready nominees to review their invitations.</p>
<div class="d-flex flex-wrap gap-2 mb-3" aria-label="Event-wide nomination counts">
@foreach(['all','ready','registered','declined'] as $key)<a class="btn btn-sm {{ $filters['nominee_status']===$key?'btn-primary':'btn-outline-primary' }}" href="{{ $filterUrl(['nominee_status'=>$key]) }}">{{ $filterLabels[$key] }} <span class="badge bg-white text-dark ms-1">{{ $register['counts'][$key] }}</span></a>@endforeach
</div>
<nav class="d-flex flex-wrap gap-2 mb-3" aria-label="Camp divisions"><a class="btn btn-sm {{ empty($filters['division_id'])?'btn-secondary':'btn-outline-secondary' }}" href="{{ $filterUrl(['division_id'=>null]) }}">All divisions ({{ $register['counts']['all'] }})</a>@foreach($divisions as $division)<a class="btn btn-sm {{ (int)($filters['division_id']??0)===(int)$division->id?'btn-secondary':'btn-outline-secondary' }}" href="{{ $filterUrl(['division_id'=>$division->id]) }}">{{ $division->category?->name }} ({{ $register['division_counts'][$division->id]??0 }})</a>@endforeach</nav>
<form method="GET" action="{{ route('backend.camps.show',$plan) }}#camp-register" class="row g-3 mb-3">
@if(!empty($filters['division_id']))<input type="hidden" name="division_id" value="{{ $filters['division_id'] }}">@endif
<div class="col-12 col-md-5"><label class="form-label" for="camp-nominee-search">Find a player or contact</label><input class="form-control" id="camp-nominee-search" type="search" name="nominee_search" value="{{ $filters['nominee_search']??'' }}" maxlength="100"></div>
<div class="col-12 col-md-4"><label class="form-label" for="camp-nominee-status">Status</label><select class="form-select" id="camp-nominee-status" name="nominee_status">@foreach($filterLabels as $key=>$label)<option value="{{ $key }}" @selected($filters['nominee_status']===$key)>{{ $label }} ({{ $register['counts'][$key] }})</option>@endforeach</select></div>
<div class="col-12 col-md-3 d-flex align-items-end gap-2"><button class="btn btn-primary">Apply</button><a class="btn btn-outline-secondary" href="{{ route('backend.camps.show',$plan) }}#camp-register">Clear</a></div>
</form>
<p class="small text-muted">{{ $nominees->total() }} matching nominees · {{ $register['counts']['all'] }} in this event. Counts above cover the whole event. Invitation delivery and registration are separate.</p>
@unless($mailOpen)<p class="alert alert-info">Invitation sending is unavailable while this event is private or registration is closed. You can still review the nomination register.</p>@endunless
<form method="POST" action="{{ route('backend.camps.mail-review',$plan) }}" data-camp-selection="ids[]" data-camp-selection-closed="{{ $mailOpen?'0':'1' }}">@csrf
<label class="mb-2"><input type="checkbox" data-camp-select-all="ids[]"> Select all ready nominees on this page</label>
<div class="table-responsive"><table class="table table-sm camp-register-table"><thead><tr><th scope="col">Select</th><th scope="col">Rank</th><th scope="col">Player / contact</th><th scope="col">Invitation</th><th scope="col">Registration</th>@if($config?->participation_fees)<th scope="col">Attendance</th>@endif</tr></thead><tbody>
@forelse($nominees as $row)<tr data-camp-nominee="{{ $row['id'] }}">
<td class="camp-register-select"><label class="d-inline-flex align-items-center justify-content-center" style="min-width:44px;min-height:44px"><input type="checkbox" name="ids[]" value="{{ $row['id'] }}" aria-label="Select {{ $row['name'] }} for invitation review" @disabled(!$row['ready'])></label></td>
<td data-label="Rank">{{ $row['rank']??'—' }}</td>
<td><a href="{{ $row['url'] }}" class="d-inline-block py-2 fw-semibold">{{ $row['name'] }}</a><div class="small">{{ $row['division'] }}</div><div class="small text-muted">{{ $row['primary']??'No actionable email' }}</div></td>
<td data-label="Invitation"><span class="badge {{ $row['delivery']==='sent'?'bg-label-success':($row['delivery']==='not_sent'?'bg-label-secondary':'bg-label-warning') }}">{{ $mailLabels[$row['delivery']]??$row['delivery'] }}</span>@foreach($row['copies'] as $status=>$count)<div class="small mt-1">{{ $count }} notification {{ \Illuminate\Support\Str::plural('copy',$count) }}: {{ strtolower($mailLabels[$status]??$status) }}</div>@endforeach</td>
<td data-label="Registration"><span class="badge {{ $row['participation']==='paid'?'bg-label-success':'bg-label-secondary' }}">{{ $responseLabels[$row['participation']]??$row['participation'] }}</span>@if($row['decision']!=='approved' && $row['decision']!==$row['participation'])<div class="small">Nomination: {{ $row['decision'] }}</div>@endif</td>
@if($config?->participation_fees)<td data-label="Attendance">{{ $row['choice']??'Not selected' }}</td>@endif
</tr>@empty<tr><td colspan="{{ $config?->participation_fees?6:5 }}">No nominees match these filters. <a href="{{ route('backend.camps.show',$plan) }}#camp-register">View all nominees</a>.</td></tr>@endforelse
</tbody></table></div>
{{ $nominees->fragment('camp-register')->links('pagination::bootstrap-5') }}
<details class="mt-3" @if(old('_camp_form')===route('backend.camps.mail-review',$plan)) open @endif><summary>Review invitations for selected players</summary><div class="pt-3">
<p>Messages already queued, sent, or awaiting delivery confirmation are skipped. A previously sent primary invitation may still have a notification copy ready for retry. Review the exact recipients before queueing.</p>
<label class="form-label" for="mail-subject">Email subject</label><input class="form-control mb-3" name="subject" id="mail-subject" maxlength="200" value="Invitation to {{ $plan->event->name }}" required><label class="form-label" for="mail-message">Message</label><textarea class="form-control mb-3" id="mail-message" name="message" rows="3" required maxlength="10000">{{ $config?->participation_fees ? 'You are invited to register for the camp, the capping, or both. Please review the event details and choose your attendance before registration closes.' : 'You are invited to enter our practice camp. Please review the camp details and complete registration before the closing date.' }}</textarea><button class="btn btn-primary" @disabled(!$mailOpen)>Review recipients and email</button><p class="small mt-2" data-camp-selection-count aria-live="polite">Choose nominees to continue.</p>
</div></details></form>
<details class="mt-3"><summary>Change a nomination</summary>@foreach($nominees->where('decision','approved') as $row)<form class="mt-2" method="POST" action="{{ route('backend.camps.revoke-nominee',[$plan,$row['id']]) }}">@csrf<button class="btn btn-sm btn-outline-danger">Revoke {{ $row['name'] }} nomination</button></form>@endforeach</details>
</div></section>
