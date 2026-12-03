@props(['title', 'count' => null, 'label' => 'View players', 'collapsible' => true])
@if($collapsible)
<details {{ $attributes->class(['event-category', 'border', 'rounded', 'p-2', 'mb-3']) }}>
  <summary class="d-flex align-items-center justify-content-between gap-2" style="cursor:pointer">
    <span class="badge bg-label-primary text-wrap text-start" style="min-width:0;overflow-wrap:anywhere">{{ $title }}@if($count !== null) ({{ $count }})@endif</span>
    <span class="small text-muted">{{ $label }}</span>
  </summary>
@else
<section {{ $attributes->class(['event-category', 'border', 'rounded', 'p-2', 'mb-3']) }}>
  <h3 class="h6">{{ $title }}@if($count !== null) ({{ $count }})@endif</h3>
@endif
  {{ $slot }}
@if($collapsible)</details>@else</section>@endif
