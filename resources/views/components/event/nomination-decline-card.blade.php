@props(['name', 'division', 'eventName', 'actionUrl', 'backUrl', 'description', 'alreadyDeclined' => false])
<div class="card mx-auto" style="max-width:42rem;overflow-wrap:anywhere" data-nomination-decline-card><div class="card-body">
<h3>{{ $alreadyDeclined ? 'Nomination declined' : 'Decline nomination?' }}</h3><p><strong>{{ $name }}</strong> · {{ $division }}</p><p>{{ $eventName }}</p>
@if($alreadyDeclined)
  <p>This nomination has already been declined.</p><a href="{{ $backUrl }}" class="btn btn-outline-secondary" style="min-height:44px">Back to event</a>
@else
  <p>{{ $description }}</p>
  <form method="POST" action="{{ $actionUrl }}">@csrf
    {{ $slot }}
    <label class="d-flex align-items-center gap-2 mb-3" style="min-height:44px"><input type="checkbox" name="confirmed" value="1" required> I confirm that this player declines the nomination.</label>
    @if($errors->any())<p class="text-danger" role="alert">{{ $errors->first() }}</p>@endif
    <div class="d-flex flex-wrap gap-2"><a href="{{ $backUrl }}" class="btn btn-outline-secondary" style="min-height:44px">Keep nomination</a><button type="submit" class="btn btn-danger" style="min-height:44px">Confirm decline</button></div>
  </form>
@endif
</div></div>
