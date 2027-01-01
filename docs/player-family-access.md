# Shared family player access

My Tennis → Overview → My achievements is free for current linked accounts,
excluding technical staff previews. The gallery checks access and published
results on each visit. A player card is always available. Up to twelve result
cards come from the latest twelve eligible individual divisions. Finishes use
the exact registration, event and category. Singles wins require a published
draw in the same event and division, two distinct singles players and completed,
non-void scores confirming the declared winner. A later opponent withdrawal
does not erase a valid played win. An explicit draw division is authoritative.
For a missing division, both registrations must share exactly one division in
the draw's event across all history batches. Carried copies do not count again.
Private Plus records are excluded.

Career cards unlock at 10, 25, 50 and 100 verified singles victories. They
use the same eligibility checks across published Cape Tennis history, beyond
the recent division limit. The gallery recomputes them on each visit and can
stop after confirming 100 wins. Each earned threshold remains selectable.
Corrections and publication changes can remove cards. The cards omit milestone
dates because event finish dates do not establish the order of individual wins.

Names are hidden on the image by default. Sharing and download use the preview
already rendered on the device. No public gallery, stored image or automatic
post is created. Shared copies cannot be recalled if results change.
See PlayerAchievementServiceTest, PlayerAchievementGalleryTest and
`tests/Browser/player-achievements.cjs`.

Family linking is free and specific to one existing player. Separate accounts
may access the same player and that player's active Plus membership. Linking
does not transfer purchases, receipts, wallets, checkout ownership or subscription
cancellation rights from the payer. It does not grant access to siblings.
Shared Plus retains the existing bounded My Tennis public-opponent and comparison
views; it grants neither other players' private profiles nor unrestricted inline
draw ratings, which retain their separate badge authorization rules.

A player has at most two distinct parent or family accounts in total, including
ordinary legacy links and adult family access. A pivot and legacy owner for the
same account consume one place. Unclassified links, including unclassified staff
accounts or historical missing-user references, count conservatively. A verified
player-self account is separate. Only an explicitly marked `staff_preview` link
for a currently authorized admin or Super User is technical access; staff who
are verified guardians or family members still occupy a family place.

The limit is enforced using current locking reads under the player's row lock
at invitation acceptance, request approval, staff verification and ordinary
account linking. Pending invitations and requests do not reserve places. Existing
links above the limit are retained; restoring the same legacy account is not a
new place. Additional accounts and reclassifying an exempt account into a third
family account are blocked. A reviewed unlink frees its place; no account is
removed automatically. Staff may arrange a replacement through the existing
reviewed unlink and linking workflows.

Duplicate merges recheck the combined account set under both player locks and
cannot add a third family account. Either profile having family relationship or
invitation/request history requires separate relationship review before merge;
the merge does not silently transfer or orphan access authority or mailbox proof.

## Access and authority

Existing `user_players` and legacy `players.userId` relationships retain ordinary
access. They are not automatically verified authority to share a player.
`PlayerFamilyRelationship` records separately reviewed guardian, player-self or
nondelegating family authority. Staff review with a recorded reason bootstraps
existing links or resolves unclaimed and disputed relationships. Profile contact
fields, payment history, name matches and editable dates of birth are not proof.
The [Cape Tennis number workflow](player-number-confirmation.md) uses verified
player-self or current guardian authority for family confirmation. The separate
number-only declaration for ordinary links records an attestation without
creating a verified relationship or changing family limits.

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
- `app/Services/PlayerFamilyLinkLimit.php`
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
