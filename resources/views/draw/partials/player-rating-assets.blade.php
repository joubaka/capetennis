{{-- Layout callers may contain a draw summary array; invalid contexts must not grant rating access. --}}
@if((!isset($draw) || $draw instanceof \App\Models\Draw || $draw instanceof \App\Models\CategoryEvent || $draw instanceof \App\Models\Category) && \App\Services\Performance\PlayerRatingBadgeService::visible($draw ?? null))
@once('ct-player-rating-assets')
<style>@media print { .player-rating-badge { display:none !important; } }</style>
@php
    // Use the same component for server-rendered badges and badges for dynamically loaded rows; only escaped data is substituted in JS.
    $stampTemplates = [];
    foreach (['unknown' => null, 'red' => 'red', 'orange' => 'orange', 'green' => 'green', 'yellow' => 'yellow', 'standard' => 'standard'] as $stageKey => $ballStage) {
        foreach ([false, true] as $localStamp) {
            foreach ([false, true] as $suggestedStamp) {
                $variant = ($suggestedStamp ? 'suggested_' : '').($localStamp ? 'local' : 'shared');
                $stampTemplates[$stageKey][$variant] = str_replace(['98.7', '__CTR_TITLE__ '.\App\Services\Performance\SuggestedCtrPresentation::EXPLANATION], ['__CTR_SCORE__', '__CTR_TITLE__'],
                    \Illuminate\Support\Facades\Blade::render('<x-ctr-badge size="inline" class="badge player-rating-badge ms-1" :score="98.7" :local="$local" :suggested="$suggested" :stage="$stage" title="__CTR_TITLE__" />', ['local' => $localStamp, 'suggested' => $suggestedStamp, 'stage' => $ballStage]));
            }
        }
    }
@endphp
<script>
window.CTPlayerRatingConfig = {
  endpoint: @json(route('backend.player-performance.badges')),
  drawId: @json(isset($draw) && $draw instanceof \App\Models\Draw ? $draw->id : null),
  stampTemplates: @json($stampTemplates)
};
</script>
<script src="{{ asset('assets/js/player-rating-badges.js') }}?v={{ filemtime(public_path('assets/js/player-rating-badges.js')) }}"></script>
@endonce
@endif
