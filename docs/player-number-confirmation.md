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
An existing linked account with no family classification or revocation record
can also declare that they are the player or a minor's parent/legal guardian,
enter the exact birth date and confirm the displayed name. Accounts without
a verified mailbox must enter their current password. The declaration is
audited for number issuance only. It grants no family authority, permission
to send reminders or right to approve other accounts. Birth dates can be
edited before issuance, so the declaration cannot prove legal guardianship.
Profiles with pending reviews stay with staff. Use the existing family-access
process for missing links or disputed relationships. See PlayerNumberSelfServiceTest.
On **Add Player Profile**, an account can use an existing CT number with the
player's name and full birth date. An unlinked account proceeds through the
existing mailbox confirmation and relationship approval. Sponsored registration
retains its own permissions. A sponsor may enter an eligible numbered player
without linking them, viewing their number or confirming their date of birth.

## Activating the entry requirement

In **Super Admin → CT player numbers**, review the missing-number and verified
access lists before choosing **Require CT numbers now**. The setting is optional
by default. Activation applies immediately to new entries across events, including
events already open. There is no calendar trigger. The switch does not issue
numbers, send mail or cancel existing entries. **Make numbers optional** stops
enforcement without removing numbers. Each change records the actor and checks
the previous revision so an old page cannot reverse a later choice.

While required, a missing number blocks a new entry even when review is pending.
Use the linked profile to confirm the saved date of birth or request correction.
Creating or linking a profile alone does not establish self or guardian authority.
The number-only declaration does not change family access. A pending
correction to an already numbered player does not itself retire the active number.
After issuance, self-service edits cannot change the confirmed date of birth,
even if numbers become optional again. Send corrections through staff review.
The reminder login return allows only the existing confirmation GET, which still
checks the relationship. The checkout wizard uses the public script directly.
Keep the public and source copies of `wizard-ex-checkout.js` in sync for this flow.
Preserve independent age, nomination, agreement and event checks. Apply
`PlayerNumberRequirement` when creating entries and before reserving money.
Do not put it in shared settlement or reconciliation checks. Existing payments
must be able to settle. Preliminary nominations do not issue numbers.

**Review reminder emails** is a separate action while enforcement is on.
Review up to 25 relationships at a time. Each account must have a verified
email and current self or guardian access. The link requires sign-in and does
not itself confirm the profile. Reviews expire after 15 minutes. The managed
mail worker rechecks eligibility, excludes pending reviews, and rejects messages
older than 24 hours or from a previous switch revision. Prior attempts suppress
repeat reminders for seven days per player and address.

See `PlayerNumberRequirementTest`, `PlayerNumberPromptTest`,
`PlayerNumberReminderTest` and the registration tests matching `ct_number_gate`.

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
