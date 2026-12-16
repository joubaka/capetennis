<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Fixture;
use App\Models\Player;
use App\Services\Integrations\JtaPlusAccountLink;
use App\Services\Performance\AbilityConfidenceDisplay;
use App\Services\Performance\PlayerAbilitySnapshotStore;
use App\Services\Performance\PlayerPlusEntitlement;
use App\Services\Performance\PlusDrawRatingAccess;
use App\Services\Performance\SuggestedCtrPresentation;
use Illuminate\Http\Request;

class JtaPlusMatchRatingsController extends Controller
{
    public function __invoke(Request $request, Player $player, JtaPlusAccountLink $links,
        PlayerPlusEntitlement $entitlement, PlusDrawRatingAccess $access)
    {
        $request->attributes->set('jta_linked_player_id', (int) $player->id);
        $data = $request->validate([
            'jta_subject' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            'account_assertion' => ['required', 'string', 'max:4096'],
            'fixtures' => ['required', 'array', 'list', 'max:100'],
            'fixtures.*' => ['required', 'integer', 'min:1'],
        ]);
        $actor = $links->resolve($data['account_assertion'], $data['jta_subject']);
        abort_unless($actor && $entitlement->forPlayer($actor, $player), 403);

        $snapshot = app(PlayerAbilitySnapshotStore::class)->current();
        $ratings = [];
        if (array_key_exists('reason', $snapshot) && $snapshot['reason'] === null && isset($snapshot['ball_ratings'])) {
            $fixtures = Fixture::query()->with('draw')->whereKey($data['fixtures'])
                ->whereIn('match_status', [1, 3])->whereHas('fixtureResults')->get();
            foreach ($fixtures->groupBy('draw_id') as $matches) {
                $draw = $matches->first()->draw;
                if (!$draw) {
                    continue;
                }
                $scope = $access->scopeForLinkedAccount($draw, $actor, (int) $player->id);
                foreach ($matches->whereIn('id', $scope['fixtures']) as $fixture) {
                    $first = $scope['registrations'][$fixture->registration1_id] ?? [];
                    $second = $scope['registrations'][$fixture->registration2_id] ?? [];
                    $anchor = (int) $player->id;
                    if (!in_array($anchor, $first, true) && !in_array($anchor, $second, true)) {
                        continue;
                    }
                    $opponents = array_intersect(
                        in_array($anchor, $first, true) ? $second : $first,
                        $scope['opponents'][$anchor] ?? [],
                    );
                    $pool = $scope['stage'];
                    foreach ([$anchor, ...$opponents] as $id) {
                        $raw = $snapshot['ball_ratings'][$pool]['ratings'][$id] ?? [];
                        $score = $raw['score'] ?? null;
                        if (!is_numeric($score) || !is_finite((float) $score) || $score < 0 || $score > 100) {
                            continue;
                        }
                        $rating = AbilityConfidenceDisplay::normalize($raw + ['rating_scope' => 'ball', 'comparable' => false]);
                        $ratings[$fixture->id]['pool'] = $pool;
                        $ratings[$fixture->id]['players'][$id] = [
                            'score' => round((float) $score, 1),
                            'suggested' => SuggestedCtrPresentation::isSuggested($rating),
                            'stale' => !empty($snapshot['snapshot_stale']),
                        ];
                    }
                }
            }
        }

        return response()->json(['data' => (object) $ratings])->header('Cache-Control', 'private, no-store');
    }
}
