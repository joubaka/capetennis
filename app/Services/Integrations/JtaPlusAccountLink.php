<?php

namespace App\Services\Integrations;

use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * An account assertion signed by Cape Tennis after its own sign-in and consent.
 * It is scoped to a single JTA account reference and cannot authenticate to Sanctum.
 */
class JtaPlusAccountLink
{
    public function issue(User $capeAccount, string $jtaSubject): string
    {
        return Crypt::encryptString(json_encode([
            'purpose' => 'jta-plus-match-ratings',
            'cape_account' => (int) $capeAccount->getKey(),
            'jta_subject' => $jtaSubject,
            'expires' => now()->addDays(90)->timestamp,
        ], JSON_THROW_ON_ERROR));
    }

    public function resolve(string $assertion, string $jtaSubject): ?User
    {
        try {
            $claims = json_decode(Crypt::decryptString($assertion), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException | \JsonException) {
            return null;
        }

        if (!is_array($claims) || ($claims['purpose'] ?? null) !== 'jta-plus-match-ratings'
            || !is_string($claims['jta_subject'] ?? null)
            || !hash_equals($claims['jta_subject'], $jtaSubject)
            || !is_int($claims['expires'] ?? null) || $claims['expires'] <= now()->timestamp
            || !is_int($claims['cape_account'] ?? null)) {
            return null;
        }

        return User::find($claims['cape_account']);
    }
}
