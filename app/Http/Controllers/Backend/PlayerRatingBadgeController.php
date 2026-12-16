<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\{Category, CategoryEvent, Draw, Fixture, Registration};
use App\Services\Performance\{PlayerAbilityRefreshState, PlayerRatingBadgeService, PlusDrawRatingAccess};
use Illuminate\Http\Request;

class PlayerRatingBadgeController extends Controller
{
    public function __invoke(Request $request, PlayerRatingBadgeService $badges, PlayerAbilityRefreshState $state)
    {
        $regional = !$request->user()?->hasRole('super-user');
        $data = $request->validate([
            'players' => ['sometimes', 'array', 'max:100'], 'players.*' => ['integer', 'min:1'],
            'registrations' => ['sometimes', 'array', 'max:100'], 'registrations.*' => ['integer', 'min:1'],
            'fixtures' => ['sometimes', 'array', 'max:100'], 'fixtures.*' => ['integer', 'min:1'],
            'draw_id' => ['nullable', 'integer', 'min:1', 'prohibits:category_event_id,category_id'],
            'category_event_id' => ['nullable', 'integer', 'min:1', 'prohibits:draw_id,category_id'],
            'category_id' => ['nullable', 'integer', 'min:1', 'prohibits:draw_id,category_event_id'],
        ]);
        if ($regional && !empty($data['draw_id'])) {
            return $this->plusDraw($data, $badges);
        }
        if ($regional) {
            abort_unless(!empty($data['category_event_id']) && empty($data['draw_id']) && empty($data['category_id'])
                && empty($data['registrations']) && empty($data['fixtures']), 403);
            $field = CategoryEvent::findOrFail($data['category_event_id']);
            $allowed = app(\App\Services\Performance\RegionalRatingAccess::class)->playerIds($field);
            abort_unless($allowed && !array_diff(array_map('intval', $data['players'] ?? []), $allowed), 403);
        }
        $status = $state->status();
        $context = isset($data['category_event_id']) ? CategoryEvent::with(['category', 'event'])->findOrFail($data['category_event_id'])
            : (isset($data['draw_id']) ? Draw::with(['categoryEvent.category', 'categoryEvent.event'])->findOrFail($data['draw_id'])
                : (isset($data['category_id']) ? Category::findOrFail($data['category_id']) : null));
        $ratings = [];
        foreach (array_unique($data['players'] ?? []) as $id) { $ratings['p:'.$id] = array_values(array_filter([$badges->forPlayer((int) $id, $context)])); }
        foreach (Registration::with(['players' => fn ($query) => $query->limit(3)])->whereIn('id', array_unique($data['registrations'] ?? []))->get() as $registration) {
            if ($registration->players->count() > 2) { $ratings['r:'.$registration->id] = []; continue; }
            $ratings['r:'.$registration->id] = $registration->players->map(function ($player) use ($badges, $context) {
                $rating = $badges->forPlayer($player->id, $context);
                return $rating ? array_merge($rating, ['title' => $player->full_name.' · '.$rating['title']]) : null;
            })->filter()->values()->all();
        }
        foreach (Fixture::with(['draw.categoryEvent.category', 'draw.event',
            'registration1.players' => fn ($query) => $query->limit(3), 'registration2.players' => fn ($query) => $query->limit(3)])
            ->whereIn('id', array_unique($data['fixtures'] ?? []))->get() as $fixture) {
            foreach ([1, 2] as $side) {
                $players = $fixture->{'registration'.$side}?->players ?? collect();
                $ratings['f:'.$fixture->id.':'.$side] = !$fixture->draw || ($context instanceof Draw && (int) $context->id !== (int) $fixture->draw_id)
                    || ($context instanceof CategoryEvent && (int) $context->id !== (int) $fixture->draw->category_event_id)
                    || ($context instanceof Category && (int) $context->id !== (int) $fixture->draw->categoryEvent?->category_id) || $players->count() > 2 ? []
                    : $players->map(fn ($player) => $badges->forPlayer($player->id, $fixture->draw))->filter()->values()->all();
            }
        }
        return response()->json(['ratings' => $ratings, 'status' => $status], options: JSON_PRESERVE_ZERO_FRACTION)->header('Cache-Control', 'private, no-store');
    }

    private function plusDraw(array $data, PlayerRatingBadgeService $badges)
    {
        $draw = Draw::findOrFail($data['draw_id']);
        $scope = app(PlusDrawRatingAccess::class)->scope($draw);
        abort_unless($scope['players'], 403);
        $ratings = [];
        foreach (array_intersect(array_unique($data['players'] ?? []), $scope['players']) as $id) {
            if ($rating = $badges->forPlayer((int) $id, $draw)) $ratings['p:'.$id] = [$rating];
        }
        // The lazy renderer batches a full public bracket. Omit unauthorized entries instead of rejecting the allowed subset.
        foreach (array_unique($data['registrations'] ?? []) as $id) {
            $rows = [];
            foreach (array_intersect($scope['registrations'][(int) $id] ?? [], $scope['players']) as $playerId) {
                if ($rating = $badges->forPlayer($playerId, $draw)) $rows[] = $rating;
            }
            if ($rows) $ratings['r:'.$id] = $rows;
        }
        foreach (Fixture::where('draw_id', $draw->id)->whereIn('id', array_intersect(array_unique($data['fixtures'] ?? []), $scope['fixtures']))
            ->get(['id', 'registration1_id', 'registration2_id']) as $fixture) {
            foreach ([1, 2] as $side) {
                $rows = [];
                foreach (array_intersect($scope['registrations'][(int) $fixture->{'registration'.$side.'_id'}] ?? [], $scope['players']) as $playerId) {
                    if ($rating = $badges->forPlayer($playerId, $draw)) $rows[] = $rating;
                }
                if ($rows) $ratings['f:'.$fixture->id.':'.$side] = $rows;
            }
        }
        return response()->json(['ratings' => (object) $ratings])->header('Cache-Control', 'private, no-store')->header('Vary', 'Cookie, Authorization');
    }
}
