# Event email communications

Team events and Interprovincial Trials have a Communications page available to authorised event managers at every event stage. Regional managers remain limited to their assigned region. Closing registration, unpaid entries and unpublished nominations do not disable general communication.

On the Interprovincial Trials Nominations page, **Email nominated players** opens a subject field and a plain-text message box. The review uses the event’s current nominations across all categories and response statuses. It shows the distinct email addresses that will receive the announcement and flags missing or invalid contacts. One approval queues the reviewed batch. This uses the Trials communications workflow for announcements, separate from actionable registration invitations.

Choose everyone, nominees, a region, a team or an individual, then refine the player status. Interpro teams use category and tier selections. Search the bounded individual selectors by name when needed. Player messages include linked parent contacts; manager messages contain only the selected roster. Missing or invalid contacts appear in the preview.

Review the exact recipients and every message before approving. Contact, roster or message changes invalidate a preview. Approval queues the reviewed snapshot once. Transactional messages retain their owning workflow: automatic payment confirmations and withdrawal notices are exceptions to manual review; refund messages remain system drafts. Reminder schedules identify when review is due; they never send automatically. Existing managed mail transport and the `outbound-mail` rate limit remain in use.

## Camp nominee updates

For configured camps, **All event players and approved camp nominees** includes the exact camp's approved nominees in its configured divisions; **Approved camp nominees** limits the audience to those nominees. It does not email everyone in the source ranking or include declined or revoked nominees. Only a Super User or an assigned event administrator with the admin role may access this private nominee audience or its individual search. Other authorised communications users retain their existing registered-player audience.

Contacts use `TeamSelectionContactService::emails()`, including valid, normalized additional notification contacts. Shared addresses receive one message covering their players. Additional-only addresses are marked notification-only in the review and queued payload; this generic message does not add private invitation or decision links. Review the authored message and sender before approval. Approval locks the camp event/configuration and rechecks nominee decisions, divisions and contacts against the reviewed fingerprint before queueing. Registration and publication settings remain independent. Regression coverage: `CampEventCommunicationsTest`.

## Withdrawal notices

Completed team withdrawals automatically queue notification-only notices through managed mail, without a Communications approval step. A paid entry's refund-choice page is not a completed withdrawal: the notice follows actual roster removal. Unpaid team withdrawals use the same completion workflow without creating a payment order. Each completion retains an audit record identifying its event, team, player, actual account actor and completion time; managed mail deduplicates against that record and checks the source and recipients again before transport. Existing drafts are not sent retroactively.

The existing player/team withdrawal email switches continue to apply. Staff copies go to the exact event's assigned administrators and platform super-users; player/payer contacts receive notification-only copies. Notices identify the withdrawn player separately from the account that performed the withdrawal, and show the recorded date and time with the application timezone. Missing historical actor/time evidence is labelled unavailable rather than inferred from the player, payer or current time. Customized individual withdrawal messages retain a factual withdrawal summary.

Local tests use in-memory mail transports. Queuing or transport acceptance does not prove inbox delivery; production deployment, configured switches and working queue processing remain separate requirements.

## Knowing what was sent

Each approved batch has a recipient report. Invitation reports are also available from Communications.

- **Queued / Sending:** awaiting transport or currently processing.
- **Mail server accepted:** the actual SMTP or SES transport returned successfully; the report stores its timestamp and message ID.
- **Sandbox accepted:** the sandbox transport accepted the test message.
- **Acceptance unverified:** an older record, an in-memory/log transport, or successful transport whose receipt could not be stored. This is not proof of server acceptance.
- **Failed / Skipped:** the attempt failed, or eligibility/integrity checks prevented sending.

The batch reports success for every approved recipient only when the expected count matches the server-accepted records. Server acceptance confirms handoff for onward delivery, not arrival in an inbox or reading. Delivery and bounce feedback are not integrated.

Retry only a failed email through its exact preview and fresh approval. Accepted or uncertain attempts cannot be automatically retried. Old invitation logs without an immutable signed snapshot require a fresh message review.

## Event announcement emails

Publishing from **Announcements** makes the post visible immediately. If the event manager also confirms participant email, the application saves the reviewed recipients and message and schedules a database queue job for three minutes after publication. Staff copies are handled separately. The worker starts preparing the participant emails at or after the scheduled time, and the managed mail rate limit still applies.

Before preparing emails, the worker verifies that the announcement is visible, the sender can still manage the event, and the approved contacts still match their player associations. A batch that fails these checks stops before participant mail is queued. Managers with access to the event's **Communications** page can review the batch status there.

## Database changes

The implementation adds only these migrations:

- `2026_10_02_120000_add_transport_evidence_to_bulk_email_logs.php`
- `2026_10_02_120100_create_event_communication_batches_table.php`

Local implementation does not deploy these migrations or send production email.

For isolated local tests, `CT_TEST_ARRAY_TRANSPORTS=1` maps every named mail transport to an in-memory array transport, including names selected by the managed mail service. Use it with an isolated testing database.

## Automatic match result notifications

Event Settings includes two independent switches: **Result emails** defaults on for newly created events after the reviewed November default migration, and **Automatic page refresh** defaults on. Existing event choices remain authoritative. The email switch controls participant notifications; the page refresh switch controls automatic updates while public results or standings pages are open. Neither switch changes saved scores, standings calculations or publication requirements. With page refresh off, parents can still refresh the page manually.

Enabling result emails affects later score entries and corrections, without emailing historical results. Disabling it permanently invalidates outstanding queued result messages. Re-enabling does not revive those old messages.

While enabled, completed match results and corrections automatically queue a separate message for each actual participant contact and linked parent. Partial results, unpublished events/draws/ties, invalid participants and stale results are excluded. Imported participants use their imported contact until linked to a profile, then use the profile's canonical contacts. Score re-saves do not queue duplicate messages; corrections create an immutable new revision and supersede queued older revisions. Match result emails are a narrowly verified system exception to manual communications review. Other event email retains the review workflow above.

Each message identifies the event, draw, players on each side and score, links to the public result, and asks the recipient to check accuracy and contact the court convener about an issue. Valid addresses for this event's administrators appear in Reply-To. Recipients should verify that their mail app includes every listed administrator before sending a reply; this does not use or claim a fan-out email alias. When no administrator has a valid address, the message directs the recipient to the court convener without promising email replies.

### Walkover and retirement notices

A saved walkover or retirement involving two definite assigned entrants queues
an operational result email to both sides, whether scheduled or unscheduled.
All match-result emails share a thirty-minute delay, including ordinary scores,
walkovers and retirements. This correction window lets the convener fix a
result before parents receive it. Each correction starts a new thirty-minute
wait and supersedes the older pending message; clearing a result cancels its
pending notice. Saved current-state checks still run before delivery.
Recipient wording identifies who gave and received the walkover; started
matches retain the accurate retirement label and entered score. A shared
contact address receives one message describing both sides, rather than two
contradictory notices. Resolve valid player and linked-parent contacts through
`TeamSelectionContactService::emails()`, including optional notification-only
addresses; these contacts gain no decision, payment or identity permissions.

Automatic absence progression must preserve the actual assigned pair as
canonical notification evidence before it clears an unavailable participant.
Unknown feeders, byes, both-unavailable matches and carried previous results
must not generate a new walkover email. Repeated reconciliation must not
duplicate notices, and later invalidated pairings or outcomes must suppress
pending notices. This extends `MatchResultNotificationService` and its existing
managed, rate-limited, after-commit delivery; it is not a second transport or
an instruction to backfill old matches. Publication and the event's saved
Result emails switch remain required.

Regression coverage lives in `WalkoverOperationalNotificationTest` and
`MatchResultNotificationTest`: delayed scheduled/unscheduled notices, both
recipient roles and shared contacts, known future pairing, later double
absence, rollback, current-contact revocation, and managed array-transport
authorization without external delivery. Other-format automatic withdrawal
hooks remain in canonical write services; read-only projections do not queue
mail. Transport handoff and actual inbox delivery remain separate evidence.

The required migrations are `database/migrations/2026_10_07_120000_create_match_result_notifications.php` and `database/migrations/2026_10_07_120100_add_event_result_controls.php`. The notifications use the **database** queue after the score transaction commits, even when the web application's default queue is synchronous. A worker processing the database connection/default queue must run for delivery; the existing managed transport and `outbound-mail` limiter apply. No database worker or transport configuration is changed by this implementation.

Notification rows retain pending/sending/sent/superseded state. A transport exception leaves the delivery claim in sending state and fails the job for manual reconciliation. An uncertain delivery is never automatically retried, avoiding duplicate emails. A sent row records successful transport handoff, not proof of inbox delivery or user confirmation. A later correction that returns to an earlier score is a new revision. Score removal suppresses outstanding notifications; removal itself does not send an email.

`CT_TEST_SQLITE_FAST=1` disables synchronous disk writes for disposable SQLite test databases. It is an optional local test-speed setting and must not be used to assess crash durability.
