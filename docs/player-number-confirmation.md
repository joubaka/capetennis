# Cape Tennis player numbers

A Cape Tennis player number has two birth-year digits and five sequence digits,
for example `CT-7911111`. Each birth-year prefix starts at `11111` and ends at
`99999`, which provides 88,889 numbers. Birth years a century apart share one
sequence because their displayed prefix is identical. The full birth year at
issuance is recorded separately. Issuance order determines the sequence. The
corrected full date of birth is the source for age eligibility. A correction
within the same birth year keeps the current number. When the saved birth year
changes, a Super User can explicitly replace the current number from the staff
review page. The action requires a reason, a fresh review of the saved details,
and clearance of possible duplicates. The old number remains a retired lookup
reference. If the target range is exhausted, the existing number stays active.
Keep government ID and identity document numbers out of the replacement reason.

## Confirmation and review

Existing profiles start without a number. New profiles use the same confirmation
workflow as existing profiles. In My Tennis, a verified player or authorized
guardian opens **Profile → Confirm player profile or view CT number**, reviews
the saved name and birth date, and confirms the details or requests a correction.
The existing family-access process handles missing or unverified relationships.
On **Add Player Profile**, an account can use an existing CT number with the
player's name and full birth date. An unlinked account proceeds through the
existing mailbox confirmation and relationship approval. Sponsored registration
retains its own permissions and continues while confirmation or review is pending.

Use existing identity matching before creating a profile, and check for likely
duplicates before issuing a number. Staff resolve possible duplicates through the
existing reviewed duplicate workflow. Shared family contact details can help
identify candidates for review. A distinct-player decision clears the pair for
the identity details staff reviewed. If those details change, recheck the pair.
An older duplicate decision without those recorded details needs fresh review
if it comes up during CT number confirmation.
On MySQL, issuance and replacement use current locking reads of the indexed
name, email and date-of-birth, and phone and date-of-birth duplicate keys. The
player table must use InnoDB with repeatable-read or serializable isolation.
A competing profile write is ordered before the duplicate check or after that
number transaction commits. Later edits can still create a candidate for review.
The **Cape Tennis player numbers** page in Super Admin lists review requests and
supports exact lookup. A Super User can also open number review from the player
edit page. Resolve missing or disputed dates before issuance. This workflow does
not collect identity numbers or identity document copies.

If a reviewed merge leaves a single previously issued number, preserve that
number for the surviving profile. If both profiles had numbers, keep one current
number and resolve the retired number to the surviving profile. Retired numbers
remain reserved. A lookup uses existing authorization to control access to the
player's private data.

The allocation and merge behavior lives in `PlayerNumberService`. Regression
coverage lives in `PlayerNumberConfirmationTest` and `PlayerFamilyAccessTest`.
The two-connection regression is `tests/Support/mysql-player-number-locks.php`.
Run it against a migrated disposable loopback MySQL 8.4 test schema with
`APP_ENV=testing`, `CT_TEST_ALLOW_MYSQL=1`, and `CT_STALE_SAVE_MYSQL_DATABASE`
set to the exact `ct_testing_stale_save_*` schema name. It requires access to
Performance Schema lock waits.
