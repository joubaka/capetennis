<?php

namespace App\Services;

use App\Models\{Player, PlayerFamilyRelationship, User};
use App\Support\Audit\AuditWriter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{DB, Hash, Schema};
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
        $details = [$player->id, $player->name, $player->surname, $player->dateOfBirth];
        if ($this->requiresBirthDateConfirmation($player)) {
            $details[] = [$player->userId, $player->email, $player->cellNr];
        }

        return hash_hmac('sha256', serialize($details), config('app.key'));
    }

    public function requiresBirthDateConfirmation(Player $player): bool
    {
        return in_array((int) $player->id, config('player_numbers.missing_birth_date_ids', []), true);
    }

    private function eligibleForCompletion(User $actor, Player $player): bool
    {
        if ((int) $player->userId !== (int) $actor->id || blank($player->name) || blank($player->surname)
            || blank($actor->getAuthPassword()) || blank($actor->email)
            || mb_strtolower(trim((string) $player->email)) !== $this->family->email($actor)) {
            return false;
        }

        // During submission the player and account are already locked. Recheck all links.
        $links = DB::table('user_players')->where('player_id', $player->id)->lockForUpdate()->pluck('user_id');

        return $links->count() === 1 && (int) $links->first() === (int) $actor->id
            && ! PlayerFamilyRelationship::where('player_id', $player->id)->lockForUpdate()->exists()
            && ! DB::table('player_number_reviews')->where('player_id', $player->id)->lockForUpdate()->exists()
            && ! DB::table('player_numbers')->where('player_id', $player->id)->lockForUpdate()->exists();
    }

    public function canDeclare(User $actor, Player $player): bool
    {
        // A profile or registration edit must not bypass the reviewed cohort's stronger checks.
        if ($this->requiresBirthDateConfirmation($player)) {
            return ($player->dateOfBirth === null || $this->birthYear($player) !== null)
                && $this->eligibleForCompletion($actor, $player);
        }

        return app(PlayerRelationshipAccess::class)->related($actor, $player)
            && ! PlayerFamilyRelationship::where('player_id', $player->id)->where('user_id', $actor->id)->exists()
            && $this->birthYear($player) !== null
            && filled($player->name) && filled($player->surname);
    }

    public function submit(Player $player, User $actor, string $snapshot, bool $correction = false, ?string $staffReason = null, #[\SensitiveParameter] ?array $declaration = null): ?string
    {
        return DB::transaction(function () use ($player, $actor, $snapshot, $correction, $staffReason, $declaration) {
            $player = Player::whereKey($player->id)->lockForUpdate()->firstOrFail();
            $staff = $staffReason !== null && $actor->hasRole('super-user');
            $completing = $declaration !== null && $player->dateOfBirth === null;
            if ($declaration !== null) {
                abort_if($correction || $staffReason !== null, 403);
                $actor = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
                abort_unless($this->canDeclare($actor, $player), 403);
            } else {
                abort_unless($staff || $this->family->canShare($actor, $player), 403);
            }
            if (! hash_equals($this->snapshot($player), $snapshot)) {
                throw ValidationException::withMessages(['snapshot' => 'The player details changed. Review the current profile and try again.']);
            }

            $number = $this->activeNumber($player);
            $pendingReason = DB::table('player_number_reviews')->where('player_id', $player->id)->value('reason');
            if ($declaration !== null) {
                $this->checkDeclaration($actor, $player, $declaration, $completing);
                if ($number !== null || $pendingReason !== null) {
                    return $number;
                }
                if ($completing && ! $player->save()) {
                    throw ValidationException::withMessages(['birth_date' => 'The birth date could not be saved.']);
                }
                $audit = app(AuditWriter::class)->record([
                    'category' => 'authorization', 'action' => 'player-number.relationship-declared',
                    'actor' => $actor, 'subject' => $player,
                    'metadata' => ['relationship' => $declaration['relationship'],
                        'basis' => ! $this->requiresBirthDateConfirmation($player) && $actor->email_verified_at ? 'verified_email' : 'current_password',
                        'birth_date_completed' => $completing],
                ], true);
                if (! $audit) {
                    throw new \RuntimeException('Unable to record the player number declaration.');
                }
            }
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
                if ($completing) {
                    // Roll back the proposed date, derived identity keys and declaration together.
                    throw ValidationException::withMessages(['number' => 'Cape Tennis needs to review this profile. Your date was not saved. Please contact support.']);
                }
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

    private function checkDeclaration(User $actor, Player $player, #[\SensitiveParameter] array $input, bool $completing): void
    {
        $dateRules = ['required', 'string', 'date_format:Y-m-d'];
        $reviewed = $this->requiresBirthDateConfirmation($player);
        if ($reviewed) {
            $dateRules = [...$dateRules, 'confirmed', 'after_or_equal:1900-01-01', 'before:today'];
            if ($player->created_at) {
                $dateRules[] = 'before_or_equal:'.$player->created_at->toDateString();
            }
        }
        validator($input, [
            'relationship' => ['required', 'string', 'in:self,guardian'],
            'declaration' => ['accepted'],
            'birth_date' => $dateRules,
        ])->validate();
        if (($reviewed || ! $actor->email_verified_at) && (! is_string($input['password'] ?? null)
            || blank($input['password']) || ! Hash::check($input['password'], $actor->getAuthPassword()))) {
            throw ValidationException::withMessages(['password' => 'Enter your current account password.']);
        }
        if ($completing) {
            $player->dateOfBirth = $input['birth_date'];
        }
        abort_if($input['relationship'] === 'guardian' && ! $this->family->minor($player), 403);
        if ($input['birth_date'] !== (string) $player->dateOfBirth) {
            throw ValidationException::withMessages(['birth_date' => 'The birth date does not match. Check the date or contact Cape Tennis for a correction.']);
        }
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
