<?php

namespace App\Services;

use App\Models\{Player, User};
use App\Support\Audit\AuditWriter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Validation\ValidationException;

class PlayerNumberService
{
    public function __construct(
        private PlayerFamilyAccessService $family,
        private PlayerDuplicateService $duplicates,
    ) {}

    public function activeNumber(Player $player): ?string
    {
        return DB::table('player_numbers')->where('active_player_id', $player->id)->value('number');
    }

    public function findByNumber(string $number): ?Player
    {
        if (! preg_match('/^CT-[0-9]{7}$/D', $number)) {
            return null;
        }

        return Player::find(DB::table('player_numbers')->where('number', $number)->value('player_id'));
    }

    public function snapshot(Player $player): string
    {
        return hash('sha256', serialize([$player->id, $player->name, $player->surname, $player->dateOfBirth]));
    }

    public function submit(Player $player, User $actor, string $snapshot, bool $correction = false, ?string $staffReason = null): ?string
    {
        return DB::transaction(function () use ($player, $actor, $snapshot, $correction, $staffReason) {
            $player = Player::whereKey($player->id)->lockForUpdate()->firstOrFail();
            $staff = $staffReason !== null && $actor->hasRole('super-user');
            abort_unless($staff || $this->family->canShare($actor, $player), 403);
            if (! hash_equals($this->snapshot($player), $snapshot)) {
                throw ValidationException::withMessages(['snapshot' => 'The player details changed. Review the current profile and try again.']);
            }

            $number = $this->activeNumber($player);
            $pendingReason = DB::table('player_number_reviews')->where('player_id', $player->id)->value('reason');
            $birthYear = $this->birthYear($player);
            $reason = match (true) {
                $correction => 'correction',
                $pendingReason === 'correction' && ! $staff => 'correction',
                $number !== null => null,
                $birthYear === null || blank($player->name) || blank($player->surname) => 'details',
                $this->duplicates->hasUnresolvedForNumberIssuance($player) => 'duplicate',
                default => null,
            };

            if ($reason === null && $number === null) {
                $number = $this->allocate($player, $actor, $birthYear);
                $reason = $number === null ? 'exhausted' : null;
            }

            if ($reason !== null) {
                DB::table('player_number_reviews')->updateOrInsert(['player_id' => $player->id], [
                    'reason' => $reason, 'requested_by' => $actor->id, 'requested_at' => now(),
                ]);

                return null;
            }

            DB::table('player_number_reviews')->where('player_id', $player->id)->delete();
            if ($staff) {
                activity('player-number')->causedBy($actor)->performedOn($player)
                    ->withProperties(['reason' => $staffReason])->log('Player profile confirmed by staff');
            }

            return $number;
        }, 3);
    }

    public function replacementSnapshot(Player $player, ?string $number): ?string
    {
        if ($number === null || ($birthYear = $this->birthYear($player)) === null) {
            return null;
        }

        $issuedYear = DB::table('player_numbers')->where('number', $number)
            ->where('active_player_id', $player->id)->value('birth_year');

        return $issuedYear !== null && (int) $issuedYear !== $birthYear
            ? hash('sha256', $this->snapshot($player).'|'.$number)
            : null;
    }

    public function replaceAfterBirthYearCorrection(Player $player, User $actor, string $snapshot, string $reason): string
    {
        abort_unless($actor->hasRole('super-user'), 403);

        return DB::transaction(function () use ($player, $actor, $snapshot, $reason) {
            $player = Player::whereKey($player->id)->lockForUpdate()->firstOrFail();
            $oldNumber = $this->activeNumber($player);
            $currentSnapshot = $this->replacementSnapshot($player, $oldNumber);
            if ($currentSnapshot === null || ! hash_equals($currentSnapshot, $snapshot)) {
                throw ValidationException::withMessages(['replacement_snapshot' => 'The profile or current CT number changed. Review the current details before replacing the number.']);
            }
            if (blank($player->name) || blank($player->surname) || $this->duplicates->hasUnresolvedForNumberIssuance($player)) {
                throw ValidationException::withMessages(['number' => 'Resolve incomplete details and possible duplicates before replacing the CT number.']);
            }

            $number = $this->allocate($player, $actor, $this->birthYear($player), $oldNumber);
            if ($number === null) {
                throw ValidationException::withMessages(['number' => 'The corrected birth-year range is exhausted. The current CT number is still active.']);
            }

            DB::table('player_number_reviews')->where('player_id', $player->id)->delete();
            $audit = app(AuditWriter::class)->record([
                'category' => 'player-identity',
                'action' => 'player.ct-number-replaced',
                'actor' => $actor,
                'subject' => $player,
                'before' => ['ct_number' => $oldNumber],
                'after' => ['ct_number' => $number],
                'reason' => $reason,
            ], true);
            if (! $audit) {
                throw ValidationException::withMessages(['number' => 'The number replacement could not be audited. The current CT number is still active.']);
            }

            return $number;
        }, 3);
    }

    public function merge(Player $keep, Player $remove): void
    {
        if (! Schema::hasTable('player_numbers')) {
            return;
        }

        DB::table('player_numbers')->where('active_player_id', $remove->id)->update([
            'active_player_id' => $this->activeNumber($keep) === null ? $keep->id : null,
        ]);
        DB::table('player_numbers')->where('player_id', $remove->id)->update(['player_id' => $keep->id]);

        $reviews = DB::table('player_number_reviews');
        $removedReview = (clone $reviews)->where('player_id', $remove->id)->first();
        $keptReview = (clone $reviews)->where('player_id', $keep->id)->first();
        if ($removedReview && (! $keptReview || $removedReview->reason === 'correction')) {
            $reviews->updateOrInsert(['player_id' => $keep->id], [
                'reason' => $removedReview->reason,
                'requested_by' => $removedReview->requested_by,
                'requested_at' => $removedReview->requested_at,
            ]);
        }
        $reviews->where('player_id', $remove->id)->delete();
    }

    private function birthYear(Player $player): ?int
    {
        $value = (string) $player->dateOfBirth;
        if (! preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $value, $parts)
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
            || $value > CarbonImmutable::today()->toDateString()) {
            return null;
        }

        return (int) $parts[1];
    }

    private function allocate(Player $player, User $actor, int $birthYear, ?string $replacedNumber = null): ?string
    {
        // Birth years one century apart share the displayed namespace.
        $prefix = $birthYear % 100;
        $counters = DB::table('player_number_sequences');
        $counters->insertOrIgnore(['prefix' => $prefix, 'next_sequence' => 11111]);
        $counter = $counters->where('prefix', $prefix);
        $sequence = (int) $counter->lockForUpdate()->first()->next_sequence;
        if ($sequence > 99999) {
            return null;
        }

        if ($replacedNumber !== null) {
            DB::table('player_numbers')->where('number', $replacedNumber)->update(['active_player_id' => null]);
        }

        $number = sprintf('CT-%02d%05d', $prefix, $sequence);
        DB::table('player_numbers')->insert([
            'number' => $number, 'birth_year' => $birthYear, 'player_id' => $player->id,
            'active_player_id' => $player->id, 'issued_by' => $actor->id, 'issued_at' => now(),
        ]);
        $counter->update(['next_sequence' => $sequence + 1]);

        return $number;
    }
}
