# Event workflow capabilities

Administrator workspaces share five presentation profiles with a safe unknown-format
fallback. See [event dashboard presentation](event-dashboard-presentation.md) for
the profile precedence, legacy-tool preservation and read-only progress summaries.
These profiles do not replace the workflow capabilities or authorization below.

`EventSetupPresentation` supplies display-only labels and explanations for the
Event setup selector and workspace badges. It does not rename stored event-type
records or change their IDs, codes, family, admission, capabilities or templates.
In particular, Individual PDF remains a distinct legacy option labelled as direct
individual registration; Selection trials explicitly mentions nominations and a
roster without claiming that every such event is nominee-only. Unclassified
legacy options retain their stored name and a review explanation. Event setup is
separate from a draw's format and scoring rules. See `EventSetupPresentationTest`.

New-event creation defaults to the canonical ordinary Individual setup (ID 1).
The visible selector offers seven event families; Team tournament reveals the
existing team/school/Platteland presets. Advanced retains legacy and other stored
setups, including ID 6 (Individual PDF), which is not a second ordinary new-event
choice. Existing/edit/copied/rejected-form selections keep their exact stored ID
and automatically show Advanced when needed. A missing catalogue selection is
retained visibly for review rather than silently replaced. The submitted field
remains `eventType`; only the canonical control autosaves. Assistant-filled drafts
still set that exact control and its change event synchronizes the visible family.
Neither ID 1/6 nor the team preset IDs are merged: active capabilities can still
depend on their original identities (for example CTR planning uses ID 1).
The simplified family control is progressive enhancement: until its script
initializes, the original exact-ID selector stays visible and the family control
is disabled. A script failure must not display a new family while submitting an
unchanged hidden event type.

Competition family and admission workflow are separate. `isIndividual()` is
not permission to nominate or invite players: Masters, Cavaliers Trials and
camps reuse individual competition or payment behavior while retaining their
own admission rules. Interprovincial Trials has a dedicated workflow even when
its stored base family is team.

Ordinary individual events support entries, individual draws and results,
participant communications and the corresponding entry finances. They must
not expose nomination management, nominee communication audiences, invitation
operations or team clothing actions. Reject unsupported direct requests as
well as omitting their controls.

Keep the specialized workflows intact:

- Cavaliers Trials uses published category nominations and its private roster.
- Interprovincial Trials uses exact published nominees, sponsored registration,
  payer-scoped orders, linked-account decline and separate regional participation.
- Masters uses its qualified invitation queue and reserves with individual
  checkout. Determine Masters identity from its type, never its event name.
- Team events retain their roster, selection, team-player payments and applicable
  clothing workflow.
- Camps retain individual checkout with their dedicated approved nominees and
  optional invitation admission. Camp nominees are not generic event nominations.

Financial history follows actual source records, not merely the event's current
format. Preserve receipts, original payer, withdrawals, refund snapshots and
reversals when hiding irrelevant operational tools. Completed refunds reduce
realized net income; pending refunds remain a separate liability display.
Ordinary team refunds and Trials participation refunds must each appear once.
Their ledger rows must also supply the finance view's `paid_at` compatibility
field, explicitly null when no verified original payment date is available.
A missing payment date must not be inferred from a refund, handoff or
last-update timestamp.
An authorized recorded cash refund can retain the player's entry, so accounting
refunds must not require a withdrawal timestamp. Showing historical evidence
never grants a new entry or clothing purchase permission; existing canonical
refund and settlement reconciliation retains its own authorization.

Changing an established event's format requires protection against stranding
entries, orders, nominations, invitations, rosters, camp configuration or draws.
Do not resolve an incompatible transition by deleting these records. Dedicated
canonical workflow setup remains separate from a generic format selector.

This document grants no publication, sending, financial execution, migration or
deployment authority. See [event type preservation](architecture/event-type-template-parity.md)
and [camp workflow](practice-camp-planner.md) for existing specialized contracts.

Owning boundaries are `EventCapabilities`, `EventFormatTransition`,
`NominateController`, `EventCommunicationService`, `NomineeFollowUpService`,
`EventFinanceController` and `FinancialLedgerService`. Keep their server checks
and corresponding Blade controls aligned. `EventFormatCapabilitiesTest` covers
ordinary-event rejection and reporting; existing camp, Masters, Trials and team
workflow tests protect the specialized admission and payment behavior.
