@php($campConfiguration = app(\App\Services\Camps\CampAdmission::class)->configuration((int) $campEventId))
@if(array_filter($campConfiguration?->programme ?? []))
<div class="mb-3"><strong>Programme</strong><ul class="mb-0">
@if(data_get($campConfiguration->programme,'morning_start'))<li>Morning camp: {{ data_get($campConfiguration->programme,'morning_start') }}–{{ data_get($campConfiguration->programme,'morning_end') }}</li>@endif
@if(data_get($campConfiguration->programme,'afternoon_start'))<li>Afternoon camp: {{ data_get($campConfiguration->programme,'afternoon_start') }}–{{ data_get($campConfiguration->programme,'afternoon_end') }}</li>@endif
@if(data_get($campConfiguration->programme,'capping_start'))<li>Capping: {{ data_get($campConfiguration->programme,'capping_start') }}@if(data_get($campConfiguration->programme,'capping_end'))–{{ data_get($campConfiguration->programme,'capping_end') }}@endif</li>@endif
</ul></div>
@endif
