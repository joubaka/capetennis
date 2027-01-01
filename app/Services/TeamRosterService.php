<?php

namespace App\Services;

use App\Domain\Payments\Services\TeamPaymentService;
use App\Models\{Event, EventRegion, NoProfileTeamPlayer, Player, Team, TeamFixturePlayer, TeamPlayer, TeamPaymentOrder, TeamSelectionImport, TeamSelectionInvitation, User};
use App\Services\TeamSelection\{RegionManagerAccessService, TeamSelectionInvitationService, ImportedTeamRosterService};
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TeamRosterService
{
    private int $rosterMutationDepth = 0;

    private function protectOpenRoster(Event $event, Team $team, User $actor, callable $mutation): mixed
    {
        $result = null;
        app(\App\Services\TeamSelection\RosterOrderProtectionService::class)->executeRoster($event->id, $actor->id, $team->id,
            function () use ($mutation, $event, &$result): void {
                $this->rosterMutationDepth++;
                try {
                    $result = app(TeamDrawAdaptationService::class)->withDeferredRosterAdaptation($mutation);
                    app(TeamDrawAdaptationService::class)->adaptEvent($event);
                } finally {
                    $this->rosterMutationDepth--;
                }
            });
        return $result;
    }

    public function authorize(Event $event, ?EventRegion $region, Team $team, User $actor): void
    {
        app(\App\Domain\Teams\Services\ExternalTeamRosterService::class)->assertTeamBelongsToEvent($team, $event);
        if ($region) abort_unless((int) $region->event_id === (int) $event->id && (int) $team->region_id === (int) $region->region_id, 404);
        if ($actor->hasRole('super-user') || \Illuminate\Support\Facades\Gate::forUser($actor)->allows('team.players.manage', $team)) return;
        abort_unless($event->isTeam() && $region && app(RegionManagerAccessService::class)->canManageRoster($actor, $region), 403);
    }

    public function change(Event $event, ?EventRegion $region, Team $team, User $actor, string $action, array $data): void
    {
        if ($action !== 'move' && !$this->rosterMutationDepth && $this->canUpdateRosterAutomatically($event)) {
            $this->protectOpenRoster($event, $team, $actor, fn () => $this->change($event, $region, $team, $actor, $action, $data));
            return;
        }
        DB::transaction(function () use ($event, $region, $team, $actor, $action, $data): void {
            app(\App\Services\TeamDrawAdaptationService::class)->lockEvent($event->id);
            $team = Team::query()->lockForUpdate()->findOrFail($team->id);
            $this->authorize($event, $region?->fresh(), $team, $actor);
            $fullManager = $actor->hasRole('super-user') || \Illuminate\Support\Facades\Gate::forUser($actor)->allows('team.players.manage', $team);
            if (($action !== 'move' || !$this->canUpdateOrderAutomatically($event)) && ($action !== 'add' || !$fullManager)) $this->assertBeforeCompetition($event, $team);
            $selection = app(TeamSelectionInvitationService::class);
            $payments = app(TeamPaymentService::class);
            if ($team->noProfile && $team->category) $selection->assertRosterEditable($team);
            $import = TeamSelectionImport::where('event_id', $event->id)->where('region_id', $team->region_id)
                ->latest('id')->lockForUpdate()->first();
            $managed = $import && in_array($import->status, ['draft', 'sent'], true)
                && $import->invitations()->where('team_id', $team->id)->exists();
            $before = null;

            if ($action === 'add') {
                $reserve = (bool) ($data['reserve'] ?? false);
                if ($reserve) {
                    abort_unless($fullManager, 403);
                    if (!$event->isTeam() || $event->isInterprovincialTrials() || $managed || (int) $team->num_team_members < 1) $this->fail('Use the selection workflow to manage reserves for this team.');
                    $this->assertBeforeCompetition($event, $team);
                }
                $slots = $team->noProfile ? $team->team_players_no_profile()->lockForUpdate()->get()
                    : TeamPlayer::withoutGlobalScopes()->where('team_id', $team->id)->lockForUpdate()->get();
                if ($slots->count() !== $slots->pluck('rank')->unique()->count()) $this->fail('This roster needs administrator review.');
                $used = $slots->filter(fn ($slot) => $team->noProfile || (int) $slot->player_id > 0)->pluck('rank')->all();
                $openMainRank = collect(range(1, max(1, (int) $team->num_team_members)))->first(fn ($rank) => ! in_array($rank, $used));
                $rank = $openMainRank;
                if ($fullManager && !$managed && !$team->noProfile && !isset($data['_replacement_rank'])) $rank = max(0, (int) $slots->max('rank')) + 1;
                if (isset($data['_replacement_rank'])) {
                    $rank = (int) $data['_replacement_rank'];
                    if ($rank < 1 || in_array($rank, $used)) $this->fail('The replacement place changed. Refresh and try again.');
                }
                if ($reserve) $rank = max((int) $team->num_team_members, (int) $slots->max('rank')) + 1;
                if (((int) $team->num_team_members < 1 || ! $rank) && $fullManager && !$managed && !isset($data['_replacement_rank'])) $rank = max(0, (int) $slots->max('rank')) + 1;
                if (! $rank || ((int) $team->num_team_members < 1 && !$fullManager && !isset($data['_replacement_rank']))) $this->fail('This team is full. Ask the event administrator to change its size.');
                if (!$reserve && !isset($data['_replacement_rank']) && !empty($data['player_id'])
                    && $openMainRank && $openMainRank <= (int) $team->num_team_members) {
                    $reserveOrigin = $this->removeOtherTeamReserve($event, $team, $actor, (int) $data['player_id']);
                    if ($reserveOrigin) {
                        $rank = $openMainRank;
                        $data['reserve_origin'] = $reserveOrigin;
                    }
                }
                if ($team->noProfile) {
                    $mirror = TeamPlayer::withoutGlobalScopes()->where('team_id', $team->id)->where('rank', $rank)->lockForUpdate()->get();
                    if ($mirror->count() > 1 || $mirror->contains(fn ($slot) => $slot->pay_status || (int) $slot->player_id > 0)) $this->fail('This roster needs administrator review.');
                    $player = !empty($data['player_id']) ? Player::query()->lockForUpdate()->findOrFail($data['player_id']) : null;
                    if ($player) { $data['name'] = $player->name; $data['surname'] = $player->surname; }
                    $duplicate = $this->hasDuplicateRawName($slots, $data['name'], $data['surname']);
                    if ($duplicate) $this->fail('This player is already on the team.');
                    if ($player) {
                        try { app(PlayerEligibilityService::class)->assertEligible($player, $event); }
                        catch (\RuntimeException $exception) { $this->fail($exception->getMessage()); }
                        $eventTeamIds = app(EventTeamScope::class)->query($event)->select('teams.id');
                        $profilePlaces = TeamPlayer::whereIn('team_id', $eventTeamIds)->where('player_id', $player->id)->lockForUpdate();
                        $importedPlaces = NoProfileTeamPlayer::whereIn('team_id', $eventTeamIds)->where('player_profile', $player->id)->lockForUpdate();
                        $this->assertNoRosterConflict($event, $profilePlaces, $importedPlaces, $actor, isset($data['_replacement_rank']));
                        if (TeamPaymentOrder::where('event_id', $event->id)->forPlayerHistory([$player->id])->lockForUpdate()->exists()
                            || TeamSelectionInvitation::where('event_id', $event->id)->where('player_id', $player->id)->lockForUpdate()->exists()
                            || \App\Models\ClothingOrder::where('event_id', $event->id)->where('player_id', $player->id)->lockForUpdate()->exists()
                            || \App\Models\CategoryEventRegistration::withTrashed()->whereHas('categoryEvent', fn ($query) => $query->where('event_id', $event->id))
                                ->whereHas('registration.players', fn ($query) => $query->where('players.id', $player->id))->lockForUpdate()->exists()) $this->fail('This player has payment, registration, clothing or selection history. Use the existing selection workflow.');
                        if ($mirror->first()) $payments->updateTeamPlayerSlot($mirror->first(), ['player_id' => $player->id, 'pay_status' => 0]);
                        else $payments->createUnpaidTeamPlayerSlot($team, $player, $rank);
                    }
                    $attributes = ['team_id' => $team->id, 'name' => $data['name'], 'surname' => $data['surname'], 'rank' => $rank, 'pay_status' => 0];
                    if ($player) $attributes['player_profile'] = $player->id;
                    NoProfileTeamPlayer::create($attributes);
                } else {
                    $player = Player::query()->lockForUpdate()->findOrFail($data['player_id']);
                    try { app(\App\Services\PlayerEligibilityService::class)->assertEligible($player, $event); }
                    catch (\RuntimeException $exception) { $this->fail($exception->getMessage()); }
                    $eventTeamIds = app(\App\Services\EventTeamScope::class)->query($event)->select('teams.id');
                    $profilePlaces = TeamPlayer::whereIn('team_id', $eventTeamIds)->where('player_id', $player->id);
                    $importedPlaces = NoProfileTeamPlayer::whereIn('team_id', $eventTeamIds)->where('player_profile', $player->id);
                    $this->assertNoRosterConflict($event, $profilePlaces, $importedPlaces, $actor, isset($data['_replacement_rank']));
                    if (TeamPaymentOrder::where('event_id', $event->id)->forPlayerHistory([$player->id])->lockForUpdate()->exists()) $this->fail('This player has checkout history. Ask the event administrator to add them.');
                    if ($managed) {
                        $existing = $import->invitations()->where('team_id', $team->id)->where('player_id', $player->id)->first();
                        if ($existing && $existing->status !== TeamSelectionInvitation::RESERVE) $this->fail('This player has selection history. Ask the event administrator to restore them.');
                        $invitation = $existing ?: $selection->addSystemPlayerAsReserve($import, $team, $player, $actor, 'Added to regional roster');
                        $selection->activateReserveInOpenPlace($invitation, $actor, $rank);
                    } else {
                        if ($team->category) $selection->assertRosterEditable($team);
                        $slot = $slots->firstWhere('rank', $rank);
                        if ($slot?->pay_status) $this->fail('This roster position has payment history. Ask the event administrator.');
                        if ($slot) $payments->updateTeamPlayerSlot($slot, ['player_id' => $player->id, 'pay_status' => 0]);
                        else $payments->createUnpaidTeamPlayerSlot($team, $player, $rank);
                    }
                }
            } else {
                $slot = $team->noProfile ? NoProfileTeamPlayer::where('team_id', $team->id)->lockForUpdate()->findOrFail($data['slot_id'])
                    : TeamPlayer::withoutGlobalScopes()->where('team_id', $team->id)->where('player_id', '>', 0)->lockForUpdate()->findOrFail($data['slot_id']);
                if ((int) $slot->rank !== (int) $data['expected_rank']) $this->fail('The player order changed. Refresh and try again.');
                $playerId = (int) ($team->noProfile ? $slot->player_profile : $slot->player_id);
                if ($playerId !== (int) $data['expected_player_id']) $this->fail('This player changed. Refresh and try again.');
                $before = $slot->getAttributes();
                $invitation = $managed ? $import->invitations()->where('team_id', $team->id)->where('player_id', $playerId)->first() : null;
                if ($action === 'remove') {
                    if ($slot->pay_status) $this->fail('Ask the event administrator to remove a paid player.');
                    if ($playerId && \App\Models\ClothingOrder::where('event_id', $event->id)->where('player_id', $playerId)->lockForUpdate()->exists()) $this->fail('This player has clothing history. Ask the event administrator.');
                    if ($playerId && \App\Models\CategoryEventRegistration::withTrashed()->whereHas('categoryEvent', fn ($query) => $query->where('event_id', $event->id))
                        ->whereHas('registration.players', fn ($query) => $query->where('players.id', $playerId))->lockForUpdate()->exists()) $this->fail('This player has registration history. Ask the event administrator.');
                    $orders = $playerId ? TeamPaymentOrder::where('event_id', $event->id)->forPlayerHistory([$playerId])->lockForUpdate()->get() : collect();
                    foreach ($orders as $order) {
                        if ((int) $order->team_id !== (int) $team->id) $this->fail('This player has checkout history. Ask the event administrator.');
                        $payments->assertUnpaidRosterCheckoutMayBeReset($order);
                    }
                    if ($invitation) {
                        $selection->markUnavailable($invitation, $actor, 'Removed from regional roster', ['expected_team_id' => $team->id, 'expected_player_id' => $playerId, 'expected_roster_rank' => $slot->rank]);
                    } else {
                        if ($team->category) $selection->assertRosterEditable($team);
                        foreach ($orders as $order) $payments->closeUnpaidLifecycle($order, $actor);
                        if ($team->noProfile) {
                            $mirrors = TeamPlayer::withoutGlobalScopes()->where('team_id', $team->id)->where('rank', $slot->rank)->lockForUpdate()->get();
                            if ($mirrors->count() > 1 || $mirrors->contains(fn ($mirror) => $mirror->pay_status || ! in_array((int) $mirror->player_id, [0, $playerId], true))) $this->fail('This roster needs administrator review.');
                            foreach ($mirrors as $mirror) $payments->updateTeamPlayerSlot($mirror, ['player_id' => 0, 'pay_status' => 0]);
                            $slot->delete();
                        } else $payments->updateTeamPlayerSlot($slot, ['player_id' => 0, 'pay_status' => 0]);
                    }
                } else {
                    $orderedSlots = $team->noProfile ? $team->team_players_no_profile()->orderBy('rank')->get()
                        : TeamPlayer::withoutGlobalScopes()->where('team_id', $team->id)->orderBy('rank')->get();
                    $ids = $orderedSlots->pluck('id')->map('intval')->all();
                    $activeIds = $orderedSlots->filter(fn ($candidate) => $team->noProfile || (int) $candidate->player_id > 0)->pluck('id')->map('intval')->all();
                    $index = array_search((int) $slot->id, $activeIds, true);
                    $targetIndex = $index + ($data['direction'] === 'up' ? -1 : 1);
                    if ($index === false || !array_key_exists($targetIndex, $activeIds)) $this->fail('This player is already at the end of the list.');
                    $sourceIndex = array_search((int) $slot->id, $ids, true);
                    $destinationIndex = array_search($activeIds[$targetIndex], $ids, true);
                    [$ids[$sourceIndex], $ids[$destinationIndex]] = [$ids[$destinationIndex], $ids[$sourceIndex]];
                    $this->reorder($event, $region, $team, $actor, $ids);
                }
            }
            activity('team-roster')->performedOn($team)->causedBy($actor)->withProperties(['event_id' => $event->id, 'region_id' => $team->region_id, 'action' => $action, 'before' => $before, 'details' => $data])->log('updated team roster');
        });
    }

    public function editName(Event $event, ?EventRegion $region, Team $team, User $actor, array $data): void
    {
        if (!$this->rosterMutationDepth && $this->canUpdateRosterAutomatically($event)) {
            $this->protectOpenRoster($event, $team, $actor, fn () => $this->editName($event, $region, $team, $actor, $data));
            return;
        }
        DB::transaction(function () use ($event, $region, $team, $actor, $data): void {
            app(TeamDrawAdaptationService::class)->lockEvent($event->id);
            $team = Team::query()->lockForUpdate()->findOrFail($team->id);
            $this->authorize($event, $region, $team, $actor);
            abort_unless($team->noProfile, 403);
            if (!$this->canUpdateOrderAutomatically($event)) $this->assertBeforeCompetition($event, $team);
            if ($team->category) app(TeamSelectionInvitationService::class)->assertRosterEditable($team);
            $slots = NoProfileTeamPlayer::where('team_id', $team->id)->lockForUpdate()->get();
            $slot = $slots->firstWhere('id', $data['slot_id']);
            abort_unless($slot, 404);
            $mirrors = TeamPlayer::withoutGlobalScopes()->where('team_id', $team->id)->where('rank', $slot->rank)->lockForUpdate()->get();
            if ((int) $slot->player_profile !== 0 || (int) $data['expected_player_id'] !== 0
                || $slot->pay_status || $mirrors->count() > 1
                || $mirrors->contains(fn ($mirror) => (int) $mirror->player_id !== 0 || $mirror->pay_status)) {
                $this->fail('Only an unlinked, unpaid name can be corrected here. Refresh the team.');
            }
            if ((int) $slot->rank !== (int) $data['expected_rank'] || $slot->name !== $data['expected_name'] || $slot->surname !== $data['expected_surname']) {
                $this->fail('This name changed. Refresh and try again.');
            }
            $name = trim($data['name']); $surname = trim($data['surname']);
            if ($name === '' || $surname === '') $this->fail('Enter a first name and surname.');
            if ($this->hasDuplicateRawName($slots, $name, $surname, (int) $slot->id)) {
                $this->fail('This player is already on the team.');
            }
            if ($slot->name === $name && $slot->surname === $surname) return;
            app(ImportedTeamRosterService::class)->rename($event, $slot, $name, $surname, $actor);
        });
    }

    public function replace(Event $event, ?EventRegion $region, Team $team, User $actor, array $data): ?TeamPaymentOrder
    {
        if (!$this->rosterMutationDepth && $this->canUpdateRosterAutomatically($event)) {
            return $this->protectOpenRoster($event, $team, $actor, fn () => $this->replace($event, $region, $team, $actor, $data));
        }
        return DB::transaction(function () use ($event, $region, $team, $actor, $data): ?TeamPaymentOrder {
            app(TeamDrawAdaptationService::class)->lockEvent($event->id);
            $team = Team::query()->lockForUpdate()->findOrFail($team->id);
            $this->authorize($event, $region, $team, $actor);
            $slot = $team->noProfile ? NoProfileTeamPlayer::where('team_id', $team->id)->lockForUpdate()->findOrFail($data['slot_id'])
                : TeamPlayer::withoutGlobalScopes()->where('team_id', $team->id)->lockForUpdate()->findOrFail($data['slot_id']);
            $before = $slot->getAttributes();
            $rank = (int) $slot->rank;
            $playerId = (int) ($team->noProfile ? $slot->player_profile : $slot->player_id);
            if ($rank !== (int) $data['expected_rank'] || $playerId !== (int) $data['expected_player_id']) $this->fail('This player changed. Refresh and try again.');
            if (!empty($data['player_id']) && $playerId === (int) $data['player_id']) $this->fail('Choose a different player.');
            if ($team->noProfile && !empty($data['player_id'])) {
                $replacement = Player::query()->lockForUpdate()->findOrFail($data['player_id']);
                $data['name'] = $replacement->name;
                $data['surname'] = $replacement->surname;
            }
            $mirror = $team->noProfile ? TeamPlayer::withoutGlobalScopes()->where('team_id', $team->id)->where('rank', $rank)->lockForUpdate()->first() : $slot;
            $paid = (int) $slot->pay_status === 1 || (int) $mirror?->pay_status === 1;
            $reserveOrigin = null;
            $reserve = null;
            $numberedUnpaidPlace = !$paid && $rank > 0 && $rank <= (int) $team->num_team_members;
            if ($numberedUnpaidPlace && !empty($data['player_id']) && empty($data['refund_action'])) {
                $reserve = $this->replacementReserve($event, $team, (int) $data['player_id']);
                if (!$reserve) {
                    $reserveOrigin = $this->removeOtherTeamReserve($event, $team, $actor, (int) $data['player_id'], $slot);
                }
            }
            $fundReplacement = in_array($data['refund_action'] ?? null, ['replacement', 'transfer'], true);
            if ($fundReplacement
                && TeamSelectionInvitation::where('team_id', $team->id)
                    ->whereHas('selectionImport', fn ($query) => $query->where('event_id', $event->id)->whereIn('status', ['draft', 'sent']))->exists()) {
                $this->fail('Use the selection workflow for this team. Refund funding cannot bypass invitation acceptance.');
            }
            if ($paid) {
                abort_unless($actor->hasRole('super-user'), 403);
                $this->assertBeforeCompetition($event, $team);
                if (empty($data['player_id']) || !in_array($data['refund_action'] ?? null, ['refund', 'waive', 'replacement', 'transfer'], true) || blank($data['reason'] ?? null)) $this->fail('Choose a database player, a payment option, and give a reason for replacing a paid player.');
                if (!$mirror || (int) $mirror->player_id !== $playerId) $this->fail('The paid roster mirror no longer agrees. Refresh the player list.');
                // Check the incoming beneficiary before starting a funded replacement withdrawal.
                if ($fundReplacement) {
                    $replacement = Player::query()->lockForUpdate()->findOrFail($data['player_id']);
                    app(PlayerNumberRequirement::class)->ensure((int) $replacement->id);
                }
                $withdrawals = app(AdminTeamWithdrawalService::class);
                $refundAction = $fundReplacement ? 'refund' : $data['refund_action'];
                $feeMode = $data['refund_action'] === 'transfer' ? 'full' : 'current';
                $deadlineOverride = filter_var($data['deadline_override'] ?? false, FILTER_VALIDATE_BOOLEAN);
                $withdrawalOverride = filter_var($data['withdrawal_override'] ?? false, FILTER_VALIDATE_BOOLEAN);
                $review = $withdrawals->review($event, $team, $mirror, $actor, feeMode: $feeMode, refundAction: $refundAction, deadlineOverride: $deadlineOverride, withdrawalOverride: $withdrawalOverride);
                if ($refundAction === 'refund' && !$review['refundAvailable']) $this->fail('The refund deadline has passed. Explicitly override the refund deadline with a reason, or choose to waive the refund.');
                $withdrawnOrder = $withdrawals->confirm($event, $team, $mirror, $actor, [
                    'order_id' => $review['order']->id, 'fingerprint' => $review['fingerprint'],
                    'reason' => $data['reason'], 'refund_action' => $refundAction,
                    'fee_mode' => $feeMode,
                    'deadline_override' => $deadlineOverride,
                    'withdrawal_override' => $withdrawalOverride,
                ]);
            } else {
                if (!empty($data['refund_action'])) $this->fail('Refresh the player list: this player is unpaid and needs no refund decision.');
                $this->change($event, $region, $team, $actor, 'remove', $data);
            }
            if ($reserve) {
                $this->fillEmptyPlace($event, $region, $team, $actor, [
                    'target_rank' => $rank,
                    'reserve_slot_id' => $reserve->id,
                    'expected_reserve_rank' => $reserve->rank,
                ]);
            } else {
                $this->change($event, $region, $team, $actor, 'add', array_replace($data, ['_replacement_rank' => $rank]));
            }
            $after = $team->noProfile ? NoProfileTeamPlayer::where('team_id', $team->id)->where('rank', $rank)->firstOrFail()
                : TeamPlayer::withoutGlobalScopes()->where('team_id', $team->id)->where('rank', $rank)->firstOrFail();
            $replacementOrder = $fundReplacement
                ? app(TeamPaymentService::class)->applyRefundToReplacement($withdrawnOrder, Player::findOrFail($data['player_id']), $actor) : null;
            $after->refresh();
            activity('team-roster')->performedOn($team)->causedBy($actor)
                ->withProperties(['event_id' => $event->id, 'rank' => $rank, 'before' => $before, 'after' => $after->getAttributes(), 'reserve_origin' => $reserveOrigin, 'replacement_order_id' => $replacementOrder?->id, 'refund_action' => $data['refund_action'] ?? null, 'reason' => $data['reason'] ?? null])
                ->log('changed team roster player');
            return $replacementOrder;
        });
    }

    private function removeOtherTeamReserve(Event $event, Team $destination, User $actor, int $playerId, NoProfileTeamPlayer|TeamPlayer|null $outgoing = null): ?array
    {
        $access = app(RegionManagerAccessService::class);
        if (!$event->isTeam() || $event->isInterprovincialTrials() || !$destination->category
            || !$access->canManageTeam($actor, $destination, $event)) return null;

        $eventTeamIds = app(EventTeamScope::class)->query($event)->select('teams.id');
        $profileTeams = TeamPlayer::withoutGlobalScopes()->whereIn('team_id', $eventTeamIds)->where('player_id', $playerId)->distinct()->limit(2)->pluck('team_id');
        $importedTeams = NoProfileTeamPlayer::whereIn('team_id', $eventTeamIds)->where('player_profile', $playerId)->distinct()->limit(2)->pluck('team_id');
        $teamIds = $profileTeams->concat($importedTeams)->unique()->values();
        $sourceTeam = $teamIds->count() === 1 && (int) $teamIds->first() !== (int) $destination->id
            ? Team::query()->lockForUpdate()->find($teamIds->first()) : null;
        if (!$sourceTeam || !$access->canManageTeam($actor, $sourceTeam, $event)) return null;
        $source = $this->replacementReserve($event, $sourceTeam, $playerId);
        if (!$source || (int) $source->rank < 1) return null;

        app(TeamSelectionInvitationService::class)->assertRosterEditable($destination);
        if ($destination->category->locked_at) $this->fail('The destination category is locked.');
        if ($outgoing) {
            $outgoingPlayerId = (int) ($destination->noProfile ? $outgoing->player_profile : $outgoing->player_id);
            $status = app(SelectedTeamRosterStatus::class)->classify($event, collect([$destination]));
            if ($destination->noProfile ? isset($status['imported'][$destination->id][$outgoing->id]) : isset($status['profile'][$destination->id][$outgoingPlayerId])) {
                $this->fail('Choose a main roster place to move a reserve from another team.');
            }
            if ($outgoingPlayerId && TeamSelectionInvitation::where('event_id', $event->id)->where('player_id', $outgoingPlayerId)->exists()) {
                $this->fail('The player being replaced has selection history. Use the selection workflow.');
            }
        }
        if ($sourceTeam->category?->locked_at) $this->fail('The reserve’s current category is locked.');
        $this->assertReservePromotionAllowed($event, $sourceTeam, $source, $actor);
        if (TeamSelectionInvitation::where('event_id', $event->id)->where('player_id', $playerId)->exists()) {
            $this->fail('This reserve has selection history. Use the selection workflow.');
        }
        $this->assertReserveMatchesDestination($event, $destination, Player::query()->lockForUpdate()->findOrFail($playerId));

        $importedId = $source instanceof NoProfileTeamPlayer ? $source->id : null;
        $profileSlotId = $importedId ? $sourceTeam->team_players->firstWhere('player_id', $playerId)?->id : $source->id;
        if (TeamFixturePlayer::whereHas('fixture.draw', fn ($query) => $query->where('event_id', $event->id))
            ->where(function ($query) use ($playerId, $importedId, $profileSlotId, $sourceTeam) {
                $query->where('team1_id', $playerId)->orWhere('team2_id', $playerId);
                if ($importedId) $query->orWhere('team1_no_profile_id', $importedId)->orWhere('team2_no_profile_id', $importedId);
                foreach ([1, 2] as $side) {
                    $path = "participant_snapshot->{$side}";
                    $query->orWhere("{$path}->profile_id", $playerId)->orWhere("{$path}->linked_profile_id", $playerId);
                    if ($importedId) $query->orWhere("{$path}->imported_id", $importedId);
                    foreach (array_filter(['imported' => $importedId, 'profile' => $profileSlotId]) as $type => $anchorId) {
                        $query->orWhere(fn ($snapshot) => $snapshot->where("{$path}->source_team_id", $sourceTeam->id)
                            ->where("{$path}->anchor_type", $type)->where("{$path}->anchor_id", $anchorId));
                    }
                }
            })->exists()) {
            $this->fail('This reserve is already assigned to a match in this event. Ask the organiser to review the fixture before moving them.');
        }

        $this->change($event, null, $sourceTeam, $actor, 'remove', [
            'slot_id' => $source->id, 'expected_rank' => $source->rank, 'expected_player_id' => $playerId,
        ]);

        return ['team_id' => $sourceTeam->id, 'rank' => $source->rank, 'slot_id' => $source->id, 'player_id' => $playerId];
    }

    private function assertReserveMatchesDestination(Event $event, Team $destination, Player $player): void
    {
        $category = $destination->category->category;
        if (!$category) $this->fail('Set the destination category before moving the reserve.');
        $key = app(TeamDrawSideResolver::class)->categoryKey($category->name);
        $gender = in_array($player->gender, [1, '1', 'male'], true) ? 'boys' : (in_array($player->gender, [2, '2', 'female'], true) ? 'girls' : null);
        if ($key['gender'] && $gender !== $key['gender']) $this->fail('The reserve must meet the destination category gender eligibility.');
        if (preg_match('/^u\s*\/?\s*(\d+)\b/', $key['group'], $age)
            && (!$player->dateOfBirth || !$event->start_date || Carbon::parse($event->start_date)->year - Carbon::parse($player->dateOfBirth)->year > (int) $age[1])) {
            $this->fail('The reserve must meet the destination category age eligibility.');
        }
    }

    private function replacementReserve(Event $event, Team $team, int $playerId): NoProfileTeamPlayer|TeamPlayer|null
    {
        $matches = $team->noProfile
            ? NoProfileTeamPlayer::where('team_id', $team->id)->where('player_profile', $playerId)->lockForUpdate()->get()
            : TeamPlayer::withoutGlobalScopes()->where('team_id', $team->id)->where('player_id', $playerId)->lockForUpdate()->get();
        if ($matches->count() !== 1) return null;

        $source = $matches->first();
        $status = app(SelectedTeamRosterStatus::class)->classify($event, collect([$team]));
        $isReserve = $team->noProfile
            ? isset($status['imported'][$team->id][$source->id])
            : isset($status['profile'][$team->id][$playerId]);

        return $isReserve ? $source : null;
    }

    public function fillEmptyPlace(Event $event, ?EventRegion $region, Team $team, User $actor, array $data): void
    {
        if (!$this->rosterMutationDepth && $this->canUpdateRosterAutomatically($event)) {
            $this->protectOpenRoster($event, $team, $actor, fn () => $this->fillEmptyPlace($event, $region, $team, $actor, $data));
            return;
        }
        DB::transaction(function () use ($event, $region, $team, $actor, $data): void {
            app(TeamDrawAdaptationService::class)->lockEvent($event->id);
            $team = Team::query()->lockForUpdate()->findOrFail($team->id);
            $this->authorize($event, $region?->fresh(), $team, $actor);
            abort_unless($actor->hasRole('super-user') || \Illuminate\Support\Facades\Gate::forUser($actor)->allows('team.players.manage', $team), 403);
            $this->assertBeforeCompetition($event, $team);
            if (!$event->isTeam() || $event->isInterprovincialTrials()) $this->fail('Use the selection workflow for this event.');
            if (TeamSelectionInvitation::where('team_id', $team->id)->whereHas('selectionImport', fn ($query) => $query->whereIn('status', ['draft', 'sent']))->exists()) $this->fail('Use the selection workflow for this team.');
            if ($team->category) app(TeamSelectionInvitationService::class)->assertRosterEditable($team);
            $rank = (int) $data['target_rank'];
            if ($rank < 1 || $rank > (int) $team->num_team_members) $this->fail('This numbered place is outside the configured team.');
            $imported = NoProfileTeamPlayer::where('team_id', $team->id)->lockForUpdate()->get();
            $mirrors = TeamPlayer::withoutGlobalScopes()->where('team_id', $team->id)->lockForUpdate()->get();
            if ($imported->pluck('rank')->unique()->count() !== $imported->count() || $mirrors->pluck('rank')->unique()->count() !== $mirrors->count()) $this->fail('This roster needs administrator review.');
            $target = $mirrors->firstWhere('rank', $rank);
            if ($imported->contains('rank', $rank) || ($target && ((int) $target->player_id !== 0 || (int) $target->pay_status !== 0))) $this->fail('This place is no longer empty. Refresh the player list.');
            $payments = app(TeamPaymentService::class);

            if (!empty($data['reserve_slot_id'])) {
                $source = ($team->noProfile ? $imported : $mirrors)->firstWhere('id', (int) $data['reserve_slot_id']);
                if (!$source || (int) $source->rank !== (int) $data['expected_reserve_rank']) $this->fail('The reserve changed. Refresh the player list.');
                $status = app(SelectedTeamRosterStatus::class)->classify($event, collect([$team]));
                $playerId = (int) ($team->noProfile ? $source->player_profile : $source->player_id);
                $isReserve = $team->noProfile ? isset($status['imported'][$team->id][$source->id]) : isset($status['profile'][$team->id][$playerId]);
                if (!$isReserve || (int) $source->pay_status !== 0) $this->fail('Choose an unpaid reserve from this team.');
                $sourceRank = (int) $source->rank;
                $mirror = $team->noProfile ? $mirrors->firstWhere('rank', $sourceRank) : $source;
                $this->assertReservePromotionAllowed($event, $team, $source, $actor);
                if ($playerId > 0) $player = Player::findOrFail($playerId);
                if ($mirror) {
                    if ($target) {
                        $payments->updateTeamPlayerSlot($mirror, ['rank' => min(0, (int) $mirrors->min('rank')) - 1]);
                        $payments->updateTeamPlayerSlot($target, ['rank' => $sourceRank]);
                    }
                    $payments->updateTeamPlayerSlot($mirror, ['rank' => $rank]);
                } elseif ($playerId > 0) {
                    if ($target) $payments->updateTeamPlayerSlot($target, ['player_id' => $playerId]);
                    else $mirror = $payments->createUnpaidTeamPlayerSlot($team, $player, $rank);
                }
                if ($team->noProfile) $source->update(['rank' => $rank]);
                \App\Models\TeamRosterPromotion::create([
                    'event_id' => $event->id, 'team_id' => $team->id, 'no_profile_slot_id' => $team->noProfile ? $source->id : null,
                    'profile_slot_id' => $team->noProfile ? $mirror?->id : $source->id, 'player_id' => $playerId,
                    'source_rank' => $sourceRank, 'target_rank' => $rank, 'actor_id' => $actor->id, 'created_at' => now(),
                ]);
                activity('team-roster')->performedOn($team)->causedBy($actor)->withProperties([
                    'event_id' => $event->id, 'source_slot_id' => $source->id, 'source_rank' => $sourceRank, 'target_rank' => $rank, 'player_id' => $playerId,
                ])->log('promoted team reserve into empty numbered place');
            } elseif ($team->noProfile && empty($data['player_id'])) {
                $this->change($event, $region, $team, $actor, 'add', [
                    'name' => $data['name'], 'surname' => $data['surname'], '_replacement_rank' => $rank,
                ]);
            } else {
                $player = Player::query()->lockForUpdate()->findOrFail($data['player_id']);
                $reserveOrigin = $this->removeOtherTeamReserve($event, $team, $actor, (int) $player->id);
                if ($reserveOrigin) {
                    $this->change($event, $region, $team, $actor, 'add', ['player_id' => $player->id, '_replacement_rank' => $rank, 'reserve_origin' => $reserveOrigin]);
                } elseif ($team->noProfile) {
                    $eventTeamIds = app(EventTeamScope::class)->query($event)->select('teams.id');
                    $profilePlaces = TeamPlayer::whereIn('team_id', $eventTeamIds)->where('player_id', $player->id)->lockForUpdate();
                    $importedPlaces = NoProfileTeamPlayer::whereIn('team_id', $eventTeamIds)->where('player_profile', $player->id)->lockForUpdate();
                    $this->assertNoRosterConflict($event, $profilePlaces, $importedPlaces, $actor, true);
                    $this->change($event, $region, $team, $actor, 'add', ['name' => $player->name, 'surname' => $player->surname, '_replacement_rank' => $rank]);
                    $newSlot = NoProfileTeamPlayer::where('team_id', $team->id)->where('rank', $rank)->firstOrFail();
                    app(ImportedTeamRosterService::class)->relink($event, $newSlot, $player->id, 0, $rank, $actor);
                } else {
                    $this->change($event, $region, $team, $actor, 'add', ['player_id' => $player->id, '_replacement_rank' => $rank]);
                }
            }
            app(TeamDrawAdaptationService::class)->adaptEvent($event);
        });
    }

    public function assertReservePromotionAllowed(Event $event, Team $team, NoProfileTeamPlayer|TeamPlayer $source, User $actor): void
    {
        abort_unless($actor->hasRole('super-user') || \Illuminate\Support\Facades\Gate::forUser($actor)->allows('team.players.manage', $team), 403);
        if (!$event->isTeam() || $event->isInterprovincialTrials()) $this->fail('Use the selection workflow for this event.');
        abort_unless(app(EventTeamScope::class)->query($event)->whereKey($team->id)->exists(), 404);
        abort_unless((int) $source->team_id === (int) $team->id, 404);
        if ($team->noProfile) {
            $identities = NoProfileTeamPlayer::where('team_id', $team->id)->where('rank', $source->rank)->lockForUpdate()->get();
            if ($identities->count() !== 1 || (int) $identities->first()->id !== (int) $source->id) $this->fail('This roster has duplicate or inconsistent imported positions.');
        }
        if ($team->category) app(TeamSelectionInvitationService::class)->assertRosterEditable($team);
        $this->assertBeforeCompetition($event, $team);
        if (TeamSelectionInvitation::where('team_id', $team->id)->whereHas('selectionImport', fn ($query) => $query->whereIn('status', ['draft', 'sent']))->exists()) $this->fail('Use the selection workflow for this team.');
        $playerId = (int) ($team->noProfile ? $source->player_profile : $source->player_id);
        $mirrors = TeamPlayer::withoutGlobalScopes()->where('team_id', $team->id)->where('rank', $source->rank)->lockForUpdate()->get();
        $mirror = $mirrors->first();
        if ((int) $source->pay_status !== 0 || $mirrors->count() > 1 || ($mirror && ((int) $mirror->pay_status !== 0 || (int) $mirror->player_id !== $playerId))) $this->fail('The reserve profile and roster place are inconsistent or paid.');
        if ($playerId < 1) return;
        $player = Player::query()->lockForUpdate()->findOrFail($playerId);
        try { app(PlayerEligibilityService::class)->assertEligible($player, $event); }
        catch (\RuntimeException $exception) { $this->fail($exception->getMessage()); }
        if (TeamPaymentOrder::where('event_id', $event->id)->forPlayerHistory([$playerId])->lockForUpdate()->exists()
            || \App\Models\ClothingOrder::where('event_id', $event->id)->where('player_id', $playerId)->lockForUpdate()->exists()
            || \App\Models\CategoryEventRegistration::withTrashed()->whereHas('categoryEvent', fn ($query) => $query->where('event_id', $event->id))
                ->whereHas('registration.players', fn ($query) => $query->where('players.id', $playerId))->lockForUpdate()->exists()) $this->fail('This reserve has checkout or registration history. Use the selection workflow.');
        $eventTeamIds = app(EventTeamScope::class)->query($event)->select('teams.id');
        $profilePlaces = TeamPlayer::withoutGlobalScopes()->whereIn('team_id', $eventTeamIds)->where('player_id', $playerId)
            ->when($mirror, fn ($query) => $query->where('id', '!=', $mirror->id));
        $importedPlaces = NoProfileTeamPlayer::whereIn('team_id', $eventTeamIds)->where('player_profile', $playerId)
            ->when($team->noProfile, fn ($query) => $query->where('id', '!=', $source->id));
        $this->assertNoRosterConflict($event, $profilePlaces, $importedPlaces, $actor, true, 'This reserve is also assigned to another place in this event.');
    }

    private function assertNoRosterConflict(Event $event, Builder $profilePlaces, Builder $importedPlaces, User $actor, bool $describe, string $fallback = 'This player is already on a team in this event.'): void
    {
        if (!$profilePlaces->exists() && !$importedPlaces->exists()) return;
        if (!$describe) $this->fail($fallback);

        $profiles = $profilePlaces->limit(2)->get(['id', 'team_id', 'rank', 'player_id']);
        $imports = $importedPlaces->limit(2)->get(['id', 'team_id', 'rank']);
        if ($profiles->count() > 1 || $imports->count() > 1) $this->fail($fallback);
        $places = collect([$profiles->first(), $imports->first()])->filter()
            ->unique(fn ($place) => $place->team_id.':'.$place->rank);
        if ($places->count() !== 1 || (int) $places->first()->rank < 1) $this->fail($fallback);

        $place = $places->first();
        $assignedTeam = Team::find($place->team_id);
        if (!$assignedTeam || !app(RegionManagerAccessService::class)->canManageTeam($actor, $assignedTeam, $event)) {
            $this->fail($fallback);
        }

        $teamName = trim((string) $assignedTeam->name);
        $teamLabel = $teamName === '' ? "team #{$assignedTeam->id}" : "{$teamName} (team #{$assignedTeam->id})";
        $status = app(SelectedTeamRosterStatus::class)->classify($event, collect([$assignedTeam]));
        $importedPlace = $imports->first();
        $isReserve = $importedPlace
            ? isset($status['imported'][$assignedTeam->id][$importedPlace->id])
            : isset($status['profile'][$assignedTeam->id][$place->player_id]);
        $positionLabel = $isReserve ? 'reserve position' : 'position';
        $this->fail("This player is already listed on {$teamLabel} at {$positionLabel} {$place->rank} in this event.");
    }

    public function confirmMainPlace(Event $event, ?EventRegion $region, Team $team, User $actor, int $slotId, int $expectedRank): void
    {
        if (!$this->rosterMutationDepth && $this->canUpdateRosterAutomatically($event)) {
            $this->protectOpenRoster($event, $team, $actor, fn () => $this->confirmMainPlace($event, $region, $team, $actor, $slotId, $expectedRank));
            return;
        }
        DB::transaction(function () use ($event, $region, $team, $actor, $slotId, $expectedRank): void {
            app(TeamDrawAdaptationService::class)->lockEvent($event->id);
            $team = Team::query()->lockForUpdate()->findOrFail($team->id);
            $this->authorize($event, $region?->fresh(), $team, $actor);
            $source = $team->noProfile ? NoProfileTeamPlayer::where('team_id', $team->id)->lockForUpdate()->findOrFail($slotId)
                : TeamPlayer::withoutGlobalScopes()->where('team_id', $team->id)->lockForUpdate()->findOrFail($slotId);
            if ((int) $source->rank !== $expectedRank || $expectedRank < 1 || $expectedRank > $team->num_team_members) $this->fail('This main place changed. Refresh the player list.');
            $this->assertReservePromotionAllowed($event, $team, $source, $actor);
            $captured = app(SelectedTeamRosterStatus::class)->captureMainPromotions($event, $team);
            app(SelectedTeamRosterStatus::class)->continueMainPromotions($event, $team, $actor, array_intersect_key($captured, [$slotId => true]));
        });
    }

    public function reorder(Event $event, ?EventRegion $region, Team $team, User $actor, array $orderedIds): void
    {
        DB::transaction(function () use ($event, $region, $team, $actor, $orderedIds): void {
            $event = app(TeamDrawAdaptationService::class)->lockEvent($event->id);
            if ($this->canUpdateOrderAutomatically($event)) {
                app(\App\Services\TeamSelection\RosterOrderProtectionService::class)->execute(
                    $event->id, $actor->id, ['team_id' => $team->id],
                    function () use ($event, $region, $team, $actor, $orderedIds): void {
                        $this->reorderPositions($event, $region, $team, $actor, $orderedIds);
                        app(TeamDrawAdaptationService::class)->adaptEvent($event);
                    }, false, null);
                return;
            }
            $this->reorderPositions($event, $region, $team, $actor, $orderedIds);
        });
    }

    private function reorderPositions(Event $event, ?EventRegion $region, Team $team, User $actor, array $orderedIds): void
    {
        DB::transaction(function () use ($event, $region, $team, $actor, $orderedIds): void {
            app(TeamDrawAdaptationService::class)->lockEvent($event->id);
            $this->authorize($event, $region, $team, $actor);
            if (!$this->canUpdateOrderAutomatically($event)) $this->assertBeforeCompetition($event, $team);
            $slots = $team->noProfile ? $team->team_players_no_profile()->orderBy('rank')->lockForUpdate()->get()
                : TeamPlayer::withoutGlobalScopes()->where('team_id', $team->id)->orderBy('rank')->lockForUpdate()->get()->filter(fn ($slot) => (int) $slot->player_id > 0 || $slot->rank <= $team->num_team_members)->values();
            $ids = $slots->pluck('id')->map('intval')->all();
            $orderedIds = array_map('intval', $orderedIds);
            if (count(array_unique($orderedIds)) !== count($orderedIds) || collect($ids)->sort()->values()->all() !== collect($orderedIds)->sort()->values()->all()) $this->fail('The player list changed. Refresh and try again.');
            if ($slots->pluck('rank')->unique()->count() !== $slots->count()) $this->fail('This roster needs administrator review.');
            $promotionHistory = app(SelectedTeamRosterStatus::class)->captureMainPromotions($event, $team);
            if ($ids === $orderedIds) {
                app(SelectedTeamRosterStatus::class)->continueMainPromotions($event, $team, $actor, $promotionHistory);
                return;
            }
            $import = TeamSelectionImport::where('event_id', $event->id)->where('region_id', $team->region_id)->latest('id')->first();
            $invitations = $import && in_array($import->status, ['draft', 'sent'], true) ? $import->invitations()->where('team_id', $team->id)
                ->whereNotNull('roster_rank')->whereIn('status', [TeamSelectionInvitation::INVITED, TeamSelectionInvitation::ACCEPTED_PENDING_PAYMENT, TeamSelectionInvitation::PAID_CONFIRMED])->orderBy('roster_rank')->get() : collect();
            if ($invitations->isNotEmpty()) {
                $byPlayer = $invitations->keyBy('player_id');
                $byId = $slots->keyBy('id');
                $selectionIds = collect($orderedIds)->map(fn ($id) => $byPlayer->get($byId->get($id)->player_id)?->id)->filter()->values()->all();
                app(TeamSelectionInvitationService::class)->reorderRoster($import, $team, $selectionIds, $actor, $invitations->pluck('id')->all());
            } elseif ($team->noProfile) {
                $current = $ids;
                foreach ($orderedIds as $position => $id) {
                    $index = array_search($id, $current, true);
                    while ($index > $position) {
                        app(ImportedTeamRosterService::class)->move($event, NoProfileTeamPlayer::findOrFail($id), 'up', $actor, false);
                        [$current[$index - 1], $current[$index]] = [$current[$index], $current[$index - 1]];
                        $index--;
                    }
                }
            } else {
                if ($team->category) app(TeamSelectionInvitationService::class)->assertRosterEditable($team);
                $ranks = $slots->pluck('rank')->all();
                $base = min(0, (int) $slots->min('rank')) - $slots->count() - 1;
                $payments = app(TeamPaymentService::class);
                foreach ($slots as $offset => $slot) $payments->updateTeamPlayerSlot($slot, ['rank' => $base + $offset]);
                foreach ($orderedIds as $position => $id) $payments->updateTeamPlayerSlot($slots->firstWhere('id', $id), ['rank' => $ranks[$position]]);
            }
            app(SelectedTeamRosterStatus::class)->continueMainPromotions($event, $team, $actor, $promotionHistory);
            activity('team-roster')->performedOn($team)->causedBy($actor)->withProperties(['event_id' => $event->id, 'before_ids' => $ids, 'after_ids' => $orderedIds])->log('reordered team roster');
        });
    }

    private function assertBeforeCompetition(Event $event, Team $team): void
    {
        if ($this->rosterMutationDepth && $this->canUpdateRosterAutomatically($event)) return;
        if ($this->isLocked($event, $team)) {
            $this->fail('The competition has fixture history. Ask the event administrator to change this roster.');
        }
    }

    public function isLocked(Event $event, Team $team): bool
    {
        return \App\Models\TeamSubstitution::where('event_id', $event->id)->exists()
            || \App\Models\TeamTie::where(fn ($query) => $query->where('home_team_id', $team->id)->orWhere('away_team_id', $team->id))->exists()
            || \App\Models\TeamFixturePlayer::whereHas('fixture.draw', fn ($query) => $query->where('event_id', $event->id))->exists();
    }

    public function canUpdateOrderAutomatically(Event $event): bool
    {
        return app(\App\Services\TeamSelection\RosterOrderProtectionService::class)->updatesAutomatically($event)
            && !\App\Models\TeamSubstitution::where('event_id', $event->id)->exists();
    }

    public function canUpdateRosterAutomatically(Event $event): bool
    {
        return $this->canUpdateOrderAutomatically($event);
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['roster' => $message]);
    }

    private function hasDuplicateRawName($slots, string $name, string $surname, ?int $exceptId = null): bool
    {
        $normalize = fn (string $first, string $last) => mb_strtolower((string) preg_replace('/\s+/u', ' ', trim($first.' '.$last)));
        $wanted = $normalize($name, $surname);
        $profiles = Player::whereIn('id', $slots->pluck('player_profile')->filter())->lockForUpdate()->get()->keyBy('id');
        return $slots->contains(function ($slot) use ($exceptId, $normalize, $wanted, $profiles): bool {
            if ((int) $slot->id === $exceptId) return false;
            $profile = $profiles->get($slot->player_profile);
            return $normalize($slot->name, $slot->surname) === $wanted
                || ($profile && $normalize($profile->name, $profile->surname) === $wanted);
        });
    }
}
