# Event dashboard presentation

`EventDashboardProfile` describes five workspace profiles: individual, team,
Trials, Masters and camp, with an unknown-format fallback. It never authorizes
an action or changes stored event types. Capability labels are a read-only
snapshot of `EventCapabilities`; policies and canonical workflow services remain
the authority.

Explicit Interprovincial Trials identity takes precedence, followed by the
Masters code and stored team/camp families. The existing Cavaliers presentation
adapter retains its nomination workspace. A legacy Interpro or Masters ID alone
does not establish the corresponding invitation workflow. Existing legacy
individual/team presentation fallbacks are descriptive only. Types 10, 11 and
12 retain their existing tournament-tools destination and all of its existing
endpoint and screen permissions. Public templates and backend controller dispatch
remain unchanged, including parent-child and specialized admissions.

The common header displays the descriptive event setup label from
`EventSetupPresentation`, while retaining its `data-event-dashboard-profile`
attribute for the existing workspace profile. Setup labels and explanations are
also shared by creation, editing, settings and dashboard event badges. The More menu groups its existing
links into Competition, Administration and Series without replacing their gates.
Regional and roster-only navigation retains its narrower scope.

Ordinary individual overviews show event-scoped aggregate counts and links for
entries, draws, saved match times and results. A saved-time count requires a
non-null order-of-play time; it is not a scheduling-completion percentage.
Automatic byes and carried outcomes may correctly have no court time. Recorded
winners include automatic outcomes and are not a count of played matches.
Draw publication, saved times and final-position publication remain separate.
The cards perform no preparation, scoring, scheduling or publication actions.
Operational warnings remain first when present; otherwise registration/payment
details start collapsed. Existing result-publication confirmation remains intact.

Regression coverage: `EventDashboardProfileTest`, `EventDashboardPresentationTest`,
`EventOverviewPresentationTest`, `BackendWorkspacePresentationTest`,
`TeamEventDashboardPresentationTest` and `TeamEventOverviewStatsTest`.

## Team overview

`TeamEventDashboard` is limited to canonical team events with the team profile;
Trials, Masters and camps keep their specialized overviews. It consumes
`TeamEventOverviewStats`, including authoritative imported roster slots and
their matched payment mirrors, rather than counting nominations as players.
Completed fixture counts keep the canonical team-result calculation. Saved
team times require `scheduled_at`; neither count is a publication/readiness claim.

Review links lead to the existing Teams players, order and campaign panels,
the invitation/reserve workspace, communications, clothing, draws/scoring,
schedule and tournament results. Sources and campaign states vary by region;
an absent import is never labelled an event-wide disabled campaign. The
existing region-manager resolver and action policies govern these links.
Restricted regional/roster-only views do not gain event-wide dashboard tools.

Authorized Super Users and assigned administrators also have a read-only,
ten-row-per-page category nomination register. Both the nomination and its
category must belong to this event; archived rows are omitted and the register
is labelled accordingly. It selects player/category names without contacts.
The register does not establish selection, roster membership, reserve status,
an invitation response, registration or payment. Opening it never calls
entry-expiry or mail workflows.
The register requires the existing archive columns introduced by
`database/migrations/2026_11_19_130000_add_archive_to_event_nominations.php`.
Rendering never migrates the database or substitutes older nomination semantics.

Operational warnings remain first and open. Quiet registration/payment details
start collapsed, while every existing Team Stats field, Setup sync handler,
confirmation/CSRF contract and detailed-finance form/modal/print behavior remain.
On phones, team-overview header actions use an accessible Event actions collapse;
desktop keeps them visible. Every existing header link/form and role gate remains
inside that group. Other event pages keep their existing header behavior.
