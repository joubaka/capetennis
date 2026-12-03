# Shared family player access

Family linking is free and specific to one existing player. Separate accounts
may access the same player and that player's active Plus membership. Linking
does not transfer purchases, receipts, wallets, checkout ownership or subscription
cancellation rights from the payer. It does not grant access to siblings.

## Access and authority

Existing `user_players` and legacy `players.userId` relationships retain ordinary
access. They are not automatically verified authority to share a player.
`PlayerFamilyRelationship` records separately reviewed guardian, player-self or
nondelegating family authority. Staff review with a recorded reason bootstraps
existing links or resolves unclaimed and disputed relationships. Profile contact
fields, payment history, name matches and editable dates of birth are not proof.

Verified guardians may invite another account or approve a confirmed access
request for that child. Delegated guardians inherit the original verified
adulthood cutoff; changing a profile's date of birth cannot extend that authority.
The cutoff affects sharing authority, not existing profile access. Verified
player-self accounts may share nondelegating family access; an editable date of
birth must not turn this into guardian delegation. Removing another account's
access requires staff review. Users may unlink themselves in My Tennis.

## Invitations and requests

My Tennis → Manage players → Link a player leads to the family-access page.
An invitation names the recipient's account email. A request first confirms the
requester's mailbox, then awaits an authorized guardian or staff decision.
Reviewers see the confirmed requester email; requesters do not see guardians'
contact details. Staff can review confirmed requests or explicitly verify an
existing relationship on the same page.

Proof links expire after seven days and require both the random mailbox token
and a signed-in account with the exact normalized recipient email. GET only
previews; a CSRF-protected POST confirms. Invitation acceptance rechecks current
sender authority; request approval rechecks confirmed requester email. Pending
items can be cancelled and replaced. Player-row locking and mandatory audit
writes protect grants and revocation. Both single and bulk unlink revoke verified
metadata and pending incoming/outgoing items while removing pivot and legacy
access. A later link must not revive an old invitation.

Mail uses `PlayerFamilyAccessMail`, the managed outbox and existing outbound rate
limit, with delivery-time authorization. Local tests fake mail and queue dispatch;
they do not demonstrate delivery or authorize sending messages.

## Owning sources and verification

- `app/Services/PlayerFamilyAccessService.php`
- `app/Services/PlayerFamilyAccessMail.php`
- `app/Http/Controllers/Frontend/PlayerFamilyAccessController.php`
- `app/Http/Controllers/Backend/UserPlayerController.php`
- `app/Services/Performance/PlayerPlusEntitlement.php`
- `tests/Feature/Authorization/PlayerFamilyAccessTest.php`
- `tests/Feature/Authorization/UserPlayerLinkAuthorizationTest.php`

Required schema is the exact allowlisted migration
`database/migrations/2026_12_03_120000_create_player_family_access.php`.
Apply it only to the intended authorized environment. Local implementation,
test results, migration application, release and actual email delivery are
separate evidence states.
