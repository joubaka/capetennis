@php
  $calendarOptions = \App\Models\CalendarRegion::activeOptions();
  $selectedCalendarRegion = old('calendar_region', $calendarRegion);
  $retiredCalendarRegion = null;
  if (($preserveCalendarRegion ?? true) && $calendarRegion && !array_key_exists($calendarRegion, $calendarOptions)) {
    $retiredCalendarRegion = \App\Models\CalendarRegion::where('slug', $calendarRegion)->value('name') ?? $calendarRegion;
  }
@endphp

<label class="form-label" for="calendar-region">Calendar region</label>
<select id="calendar-region" name="calendar_region"
        @class(['form-select', 'is-invalid' => $errors->has('calendar_region')])
        aria-describedby="calendar-region-help">
  <option value="">Unassigned</option>
  @if ($retiredCalendarRegion)
    <option value="{{ $calendarRegion }}" disabled @selected($selectedCalendarRegion === $calendarRegion)>{{ $retiredCalendarRegion }} (inactive)</option>
  @endif
  @foreach ($calendarOptions as $slug => $label)
    <option value="{{ $slug }}" @selected($selectedCalendarRegion === (string) $slug)>{{ $label }}</option>
  @endforeach
</select>
<div class="form-text" id="calendar-region-help">Unassigned events appear under All regions.</div>
@if ($calendarRegionAutosave ?? false)
  <div class="form-text" id="calendar-region-status" role="status"></div>
@endif
@error('calendar_region')
  <div class="invalid-feedback">{{ $message }}</div>
@enderror
