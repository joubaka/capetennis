# Event setup and draw choices

Reviewed against owning code on 8 December 2026. The local selectors now group
existing choices without migrating event or draw records. Local implementation
and tests do not establish deployment or live changes.

## Keep the choices separate

- Event setup governs entry, nominations, invitations, rosters and applicable payments.
- Draw discipline means singles or doubles; team rubbers also include reverse singles and mixed doubles.
- Competition format governs groups, progression and winner/loser routes.
- Scoring format governs how a match is scored, separately for groups and playoffs where supported.
- Team tie composition is the saved set of rubbers, not another event setup.

## Draw selector

`DrawSetupController::OPTIONS` retains nine individual workflows.
`DrawSetupChoices` groups them into three initial families, followed by the
appropriate progression or preset. The canonical submitted `workflow` values
and owning engines remain unchanged:

| Family | Existing workflow keys | Distinction to preserve |
| --- | --- | --- |
| Round robin | `round_robin` | Group standings without playoffs |
| Round robin | `round_robin_playoffs` | Configured playoff qualification |
| Round robin | `round_robin_round_robin` | Equal-position, top/bottom and hybrid second stages |
| Round robin, advanced | `qualification_round_robin_playoffs` | Linked qualifying match and reserved main-group place |
| Round robin, advanced | `interpro_rr_feed_in` | Preset over RR/playoffs with exact feed-in routes and carried results |
| Knockout | `playoffs` | Winners continue; eliminated players do not play for positions |
| Monrad / placement | `monrad` | Winners and losers continue for finishing positions |
| Monrad / placement | `feed_in_monrad` | Different loser feed-in routes and optional challenges |
| Monrad / placement, advanced | `custom_monrad` | Players can enter different starting rounds |

The shared Flexible Monrad engine does not make its knockout and placement
semantics interchangeable. Preserve existing keys, fixture identities, routes,
results, carries, schedules, reset guards and publication state.

Sources: `DrawSetupController`, `FlexibleMonradService`, `InterproRoundRobinFormat`,
`QualificationDrawService`, `TwoStageRoundRobinService`, `HybridRoundRobinService`,
`TopBottomRoundRobinService`, `Draw` and `TeamDrawSelectionService`.

## Event setup selector

`EventSetupPresentation` groups the common choices into Individual tournament,
Team tournament, Selection trials, Interprovincial trials, Masters, Tennis camp
and Parent-child doubles. Team event (3), High School Team (4) and Platteland
(7/8) remain distinct saved presets under Team tournament. New ordinary individual
events default to Individual (1). Individual PDF (6) remains an explicit Advanced
setup; existing, cloned and validation-return selections retain the exact ID.
Other unknown or non-default setups remain available under Advanced. The
submitted field is still `eventType`; the family choice is presentation only.

Individual (1) and Individual PDF (6) share the individual public template and
dashboard family, but are not behaviourally identical: `CtrPlannerAccess` and
`CtrDrawPlanner::certify` currently require raw ID 1. Team ID 3 also has a
dedicated `VenueScoringController::printVenue` dispatch. These are reasons to
preserve saved identities, not automatically convert events between presets.
Preserve dedicated Cavaliers nomination/roster, Interprovincial, Masters, camp
and parent-child workflows. Cavaliers nomination-only admission
currently has an exact-event scope in `CavaliersNominationEligibility`; it must
not be inferred for every event using that presentation.

Interoro Trials (12) has legacy/default presentation; its intended modern use is
unverified. Do not reinterpret it as Interpro. Stored names are not safe rename
targets: `Event::isCamp()` and `Event::isInterprovincialTrials()` retain name
fallbacks. Use display labels without changing stored identities.

The local database usage inventory could not connect. No stored option was
declared unused or removed. Legacy database draw formats and editing paths
remain intact; grouping the modern setup choices does not establish that the
old records can be merged. Historical records must stay readable.

The selector preservation regressions are `EventSetupPresentationTest`,
`DrawSetupChoicesTest`, `tests/Frontend/event-setup-family.test.cjs` and
`tests/Frontend/draw-format-families.test.cjs`. They cover exact saved values,
family switching, advanced selections, no-JavaScript event fallback and the
existing Interpro step script. For future selector changes, also start with
`DrawSetupTest`, `DrawSetupGuideTest`, Flexible Monrad, Interpro RR, linked
qualification, two-stage RR and team format regressions. Grouping is a
presentation change; it must not change admission or automatically regenerate
a saved draw.
