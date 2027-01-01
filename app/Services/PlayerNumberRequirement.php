<?php

namespace App\Services;

use App\Models\{Player, SiteSetting, User};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class PlayerNumberRequirement
{
    private const KEY = 'player_number_requirement';

    /** Read directly so a switch change takes effect without a cache delay. */
    public function state(): array
    {
        $raw = SiteSetting::where('key', self::KEY)->useWritePdo()->value('value');

        return $raw === null
            ? ['enabled' => false, 'revision' => 'initial']
            : json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
    }

    public function enabled(): bool
    {
        return $this->state()['enabled'];
    }

    public function change(User $actor, bool $enabled, string $revision): void
    {
        abort_unless($actor->hasRole('super-user'), 403);

        DB::transaction(function () use ($actor, $enabled, $revision) {
            $settings = DB::table('site_settings');
            $settings->insertOrIgnore([
                'key' => self::KEY, 'group' => 'player_numbers', 'created_at' => now(),
            ]);
            $row = $settings->where('key', self::KEY)->lockForUpdate()->firstOrFail();
            $old = $row->value === null ? ['enabled' => false, 'revision' => 'initial']
                : json_decode($row->value, true, flags: JSON_THROW_ON_ERROR);
            if ($old['revision'] !== $revision) {
                throw ValidationException::withMessages(['revision' => 'The requirement changed. Refresh and review the current setting.']);
            }
            if ($enabled === $old['enabled']) {
                return;
            }
            $settings->update([
                'value' => json_encode(['enabled' => $enabled, 'revision' => Str::uuid()->toString()], JSON_THROW_ON_ERROR),
                'updated_at' => now(),
            ]);
            activity('player-number')->causedBy($actor)
                ->withProperties(['before' => $old['enabled'], 'after' => $enabled])
                ->log('CT number requirement changed');
        }, 3);
    }

    /** @return list<int> */
    public function missingIds(iterable $playerIds): array
    {
        $ids = collect($playerIds)->map(fn ($id) => (int) $id)->unique();
        $issued = DB::table('player_numbers')->whereIn('active_player_id', $ids)->pluck('active_player_id');

        return $ids->diff($issued)->values()->all();
    }

    /** Caller holds the player lock. Turning the entry switch off must not undo a confirmation. */
    public function checkBirthDate(Player $player, string $submitted): void
    {
        if ($submitted !== (string) $player->dateOfBirth
            && DB::table('player_numbers')->where('active_player_id', $player->id)->lockForUpdate()->first()) {
            throw ValidationException::withMessages([
                'dateOfBirth' => 'This date was confirmed for a CT number. Request a correction in My Tennis → Profile.',
            ]);
        }
    }

    public function ensure(int $playerId): void
    {
        $this->ensureAll([$playerId]);
    }

    public function ensureAll(iterable $playerIds): void
    {
        if ($this->enabled() && $this->missingIds($playerIds)) {
            throw ValidationException::withMessages([
                'player_number' => 'A Cape Tennis number is required. The player or verified guardian can confirm the date of birth in My Tennis → Profile. If you are sponsoring an entry, ask them to confirm first.',
            ]);
        }
    }
}
