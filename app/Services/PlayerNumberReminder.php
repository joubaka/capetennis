<?php

namespace App\Services;

use App\Mail\BulkEventMail;
use App\Models\{BulkEmailLog, Player, PlayerFamilyRelationship, User};
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PlayerNumberReminder
{
    private const TYPE = 'player_number_reminder';
    private const SUBJECT = 'Confirm your player details for a Cape Tennis number';

    public function __construct(
        private PlayerNumberRequirement $requirement,
        private PlayerFamilyAccessService $family,
        private BulkMailDispatcher $mail,
    ) {}

    public function preview(User $actor, int $page): array
    {
        abort_unless($actor->hasRole('super-user'), 403);
        $state = $this->requirement->state();
        abort_unless($state['enabled'], 409, 'CT number enforcement is off.');
        $links = PlayerFamilyRelationship::with(['player', 'user'])
            ->whereNull('revoked_at')
            ->whereIn('kind', ['self', 'guardian'])
            ->whereHas('user', fn ($q) => $q->whereNotNull('email_verified_at'))
            ->whereNotIn('player_id', DB::table('player_numbers')->whereNotNull('active_player_id')->select('active_player_id'))
            ->whereNotIn('player_id', DB::table('player_number_reviews')->select('player_id'))
            ->orderBy('id')->simplePaginate(25, ['*'], 'page', $page);

        $rows = [];
        foreach ($links as $link) {
            if (!$this->eligible($link)) {
                continue;
            }
            $address = $this->family->email($link->user);
            $key = $link->player_id.'|'.$address;
            if (isset($rows[$key]) || BulkEmailLog::where('mail_type', self::TYPE)
                ->where('related_type', Player::class)->where('related_id', $link->player_id)
                ->where('recipient_email', $address)->where('created_at', '>=', now()->subDays(7))->exists()) {
                continue;
            }
            $rows[$key] = [
                'id' => $link->id,
                'player' => $link->player,
                'email' => $address,
                'kind' => $link->kind,
                'signature' => $this->signature($actor, $link, $state['revision']),
            ];
        }
        $subject = self::SUBJECT;
        $body = $rows ? $this->body(reset($rows)['player']) : null;
        $expires = now()->addMinutes(15)->timestamp;
        $snapshot = $expires.'.'.$this->batchSignature($rows, $expires);

        return compact('links', 'rows', 'subject', 'body', 'snapshot');
    }

    public function queue(User $actor, int $page, string $snapshot): int
    {
        return DB::transaction(function () use ($actor, $page, $snapshot) {
            $preview = $this->preview($actor, $page);
            [$expires, $signature] = array_pad(explode('.', $snapshot, 2), 2, '');
            if (!$preview['rows'] || (int) $expires <= now()->timestamp
                || !hash_equals($this->batchSignature($preview['rows'], (int) $expires), $signature)) {
                throw ValidationException::withMessages(['snapshot' => 'The audience or message changed. Review the current list before sending.']);
            }
            foreach ($preview['rows'] as $row) {
                // Keep the reservation independent of which administrator confirmed this page.
                $result = $this->mail->dispatch(self::TYPE, $row['player'], [['email' => $row['email']]], [
                    'campaign_key' => 'ct-number:'.now()->toDateString(),
                    'approved_by' => $actor->id,
                    'relationship_id' => $row['id'],
                    'review_signature' => $row['signature'],
                    'manual_retry_only' => true,
                ], atomicDatabaseQueue: true);
                if ($result['queued'] !== 1) {
                    throw ValidationException::withMessages(['snapshot' => 'A reminder was already reserved. Review the updated list.']);
                }
            }

            return count($preview['rows']);
        }, 3);
    }

    public function authorizedMailable(BulkEmailLog $log): ?BulkEventMail
    {
        $state = $this->requirement->state();
        if (!$state['enabled'] || $log->mail_type !== self::TYPE || $log->related_type !== Player::class
            || $log->created_at->lt(now()->subDay())) {
            return null;
        }
        $actor = User::find($log->payload['approved_by'] ?? 0);
        $link = PlayerFamilyRelationship::with(['player', 'user'])->find($log->payload['relationship_id'] ?? 0);
        if (!$actor?->hasRole('super-user') || !$link || (int) $link->player_id !== (int) $log->related_id
            || !$this->eligible($link) || $this->family->email($link->user) !== $log->recipient_email
            || !hash_equals($this->signature($actor, $link, $state['revision']), $log->payload['review_signature'] ?? '')
            || DB::table('player_numbers')->where('active_player_id', $link->player_id)->exists()
            || DB::table('player_number_reviews')->where('player_id', $link->player_id)->exists()) {
            return null;
        }
        $from = config('mail.from.address');

        return (new BulkEventMail(self::SUBJECT, $this->body($link->player), 'Cape Tennis', $from, $from))
            ->with('player_number_reminder_log_id', $log->id);
    }

    private function eligible(PlayerFamilyRelationship $link): bool
    {
        return !$link->revoked_at && $link->player && $link->user?->email_verified_at
            && filter_var($this->family->email($link->user), FILTER_VALIDATE_EMAIL)
            && $this->family->canShare($link->user, $link->player);
    }

    private function batchSignature(array $rows, int $expires): string
    {
        return hash_hmac('sha256', serialize([$expires, array_column($rows, 'signature')]), config('app.key'));
    }

    private function signature(User $actor, PlayerFamilyRelationship $link, string $revision): string
    {
        return hash_hmac('sha256', serialize([
            $revision, $actor->id, $link->id, $link->kind, $link->user_id, $link->player_id,
            $this->family->email($link->user), $link->player->full_name, config('mail.from.address'),
            self::SUBJECT, $this->body($link->player),
        ]), config('app.key'));
    }

    private function body(Player $player): string
    {
        $url = rtrim(config('app.url'), '/').route('my.tennis.player-number.show', $player, false);

        return '<p>A free Cape Tennis number is required for new entries.</p>'
            .'<p>Sign in to My Tennis and check the player’s name and date of birth. Confirm the details if correct, or request a correction.</p>'
            .'<p><a href="'.e($url).'">Review player details</a></p>';
    }
}
