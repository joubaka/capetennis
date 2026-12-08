<h3 class="h6">Choose from published rankings</h3>
<p>Use the saved Primary School ranking list. Positions 1–20 in each selected age/gender division qualify for both activities. Missing positions are not replaced by players ranked below 20.</p>
<form method="GET" class="row g-3 mb-3"><div class="col-12 col-md-8"><label class="form-label" for="camp-ranking">Saved ranking list</label><select class="form-select" name="ranking_id" id="camp-ranking" required><option value="">Choose a published ranking</option>@foreach($rankings as $option)<option value="{{ $option->id }}" @selected($ranking?->id===$option->id)>{{ $option->title }} ({{ $option->year }})</option>@endforeach</select></div><div class="col-12"><button class="btn btn-outline-primary">Load ranking divisions</button></div></form>
@if($rankingProjection)
<form method="POST" action="{{ route('backend.camps.ranking-preview',$plan) }}" class="mb-4">@csrf<input type="hidden" name="ranking_id" value="{{ $ranking->id }}">
<p><strong>{{ $rankingProjection['title'] }}</strong> · {{ $rankingProjection['year'] }}. Match each source division to its camp division. Check ages against the camp year, {{ $plan->event->start_date->year }}.</p>
@foreach($rankingProjection['divisions'] as $source)
<div class="row g-2 mb-3"><div class="col-12 col-md-6"><label class="form-label" for="rank-map-{{ $source['id'] }}">{{ $source['name'] }} → camp division</label><select class="form-select" id="rank-map-{{ $source['id'] }}" name="mapping[{{ $source['id'] }}]" @disabled(!$source['complete'])><option value="">Skip this division</option>@foreach($divisions as $division)<option value="{{ $division->id }}" @selected($source['name']===$division->category?->name)>{{ $division->category?->name }}</option>@endforeach</select></div><div class="col-12 col-md-6 small align-self-end">{{ $source['complete'] ? collect($source['rows'])->where('position','<=',20)->count().' available players at positions 1–20' : 'Finishing positions are not available for invitation.' }}</div></div>
@endforeach
<button class="btn btn-primary" @disabled(!$config)>Preview top 20 in each division</button></form>
@endif
