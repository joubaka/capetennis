@php
    use App\Http\Controllers\Backend\CavaliersTrialRosterController;
    use App\Services\CavaliersTrialCandidates;
@endphp
<section class="card mb-4" data-cavaliers-roster
    data-selected-limit="{{ CavaliersTrialRosterController::SELECTED_LIMIT }}"
    data-reserve-limit="{{ CavaliersTrialRosterController::RESERVE_LIMIT }}">
    <div class="card-body">
        <h4 class="card-title mb-1">Trials roster draft</h4>
        <p class="text-muted">Private working list. Review selected players and five ordered reserves within each division's limit.</p>
        <div class="small fw-semibold mb-2" id="cavaliers-division-label">Division</div>
        <div class="d-flex flex-wrap gap-2 mb-3" role="group" aria-labelledby="cavaliers-division-label">
            @foreach ($event->eventCategories as $division)
                <button type="button" class="btn btn-sm btn-outline-primary" data-division-choice="{{ $division->id }}" aria-pressed="false">
                    {{ $division->category->name }}
                </button>
            @endforeach
        </div>
        <select data-division hidden>
            @foreach ($event->eventCategories as $division)
                <option value="{{ $division->id }}"
                    data-selected-limit="{{ CavaliersTrialRosterController::selectedLimit($division) }}"
                    data-draft-url="{{ route('backend.cavaliers-roster.show', [$event, $division]) }}"
                    data-nominations-url="{{ route('backend.cavaliers-roster.nominations', [$event, $division]) }}"
                    data-search-url="{{ route('backend.cavaliers-roster.players', [$event, $division]) }}"
                    @if (auth()->user()?->hasRole('super-user'))
                        data-refund-preview-url="{{ route('backend.cavaliers-roster.wallet-refund.preview', [$event, $division, '__PLAYER__']) }}"
                        data-refund-confirm-url="{{ route('backend.cavaliers-roster.wallet-refund.confirm', [$event, $division, '__PLAYER__']) }}"
                    @endif
                    @if ((int) $event->id === CavaliersTrialCandidates::TRIALS_EVENT)
                        data-candidate-url="{{ route('backend.cavaliers-roster.candidates', [$event, $division]) }}"
                        data-setup-url="{{ route('backend.cavaliers-roster.setup', [$event, $division]) }}"
                        data-pdf-url="{{ route('backend.cavaliers-roster.pdf', [$event, $division]) }}"
                    @endif>
                    {{ $division->category->name }}
                </option>
            @endforeach
        </select>
        <p class="small mb-2" data-status role="status" aria-live="polite"></p>
        <button type="button" class="btn btn-sm btn-outline-secondary mb-3 d-none" data-reload>Reload saved draft</button>
        <div data-editor hidden>
            <div class="d-flex flex-wrap gap-2 mb-2">
                <button type="button" class="btn btn-sm btn-outline-primary" data-save disabled>Save draft</button>
                <button type="button" class="btn btn-sm btn-primary" data-publish disabled>Publish selected players</button>
                <button type="button" class="btn btn-sm btn-outline-danger" data-unpublish disabled>Unpublish list</button>
                @if ((int) $event->id === CavaliersTrialCandidates::TRIALS_EVENT)
                    <a class="btn btn-sm btn-primary" href="{{ route('backend.cavaliers-report.index', $event) }}">Share nomination report</a>
                    <a class="btn btn-sm btn-outline-primary" data-export-pdf hidden>Export saved PDF</a>
                @endif
                <button type="button" class="btn btn-sm btn-outline-secondary" data-email-nominees data-bs-target="#sendMailModal"
                    data-bs-toggle="modal">Email event nominees</button>
            </div>
            <p class="small text-muted" data-publication-status></p>
            <p class="small text-muted">Drag the grip beside a player to reorder within nominations or reserves. Dropping saves the draft automatically, including current edits. Publishing remains a separate step. Registration labels refer to this division; pending checkouts still need review before declining.</p>
            @if ((int) $event->id === CavaliersTrialCandidates::TRIALS_EVENT)
                <div class="d-flex flex-wrap gap-2 align-items-center mb-3">
                    <span class="fw-semibold">Step 1 · Inter-Districts</span>
                    <button type="button" class="btn btn-outline-secondary" data-open-setup aria-expanded="false" aria-controls="cavaliers-roster-setup">Setup</button>
                    <button type="button" class="btn btn-outline-primary" data-review-candidates>Review candidates</button>
                </div>
                <form class="border rounded p-3 mb-3" id="cavaliers-roster-setup" data-candidate-setup hidden>
                    <div class="row g-3 mb-3">
                        <fieldset class="col-12 col-md-6" data-setup-fieldset>
                            <legend class="h6">Include players from</legend>
                            <p class="small text-muted">Only published rosters for this division are used.</p>
                            <div data-candidate-regions></div>
                        </fieldset>
                        <fieldset class="col-12 col-md-6" data-setup-fieldset>
                            <legend class="h6">Exclude results against</legend>
                            <p class="small text-muted">Matches involving these regions are left out of the band calculation. A region can still supply candidates.</p>
                            <div data-excluded-regions></div>
                        </fieldset>
                    </div>
                    <button type="submit" class="btn btn-sm btn-primary">Save setup</button>
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-close-setup>Cancel</button>
                </form>
                <section class="border rounded p-3 mb-3" data-candidate-review aria-labelledby="cavaliers-candidate-heading" hidden>
                    <h5 id="cavaliers-candidate-heading" class="h6">Review Inter-Districts and Platteland candidates</h5>
                    <p class="small text-muted">Step 1 uses Inter-Districts results with the Platteland band rules and includes source reserves if you manage that event. Step 2 adds locked Platteland reserves, then additional candidates in the saved order. A new draft starts with suggested players checked. A saved draft starts with its own players checked. Check or uncheck players, then apply the changes and save the draft.</p>
                    <p class="small text-muted" data-candidate-region-summary></p>
                    <p class="small text-warning" data-candidate-notice hidden></p>
                    <p class="small text-warning" data-platteland-notice hidden></p>
                    <ol class="list-group list-group-numbered mb-3" data-candidate-list></ol>
                    <p class="small mb-2" data-candidate-count aria-live="polite"></p>
                    <button type="button" class="btn btn-sm btn-primary" data-add-candidates>Apply to draft</button>
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-close-candidates>Close review</button>
                </section>
            @endif
            <form data-search class="row g-2 align-items-end mb-2">
                <div class="col-12 col-sm">
                    <label class="form-label" for="cavaliers-roster-search">Find a player</label>
                    <input class="form-control" id="cavaliers-roster-search" data-search-input type="search"
                        placeholder="Name or surname" minlength="2" maxlength="80" required autocomplete="off">
                </div>
                <div class="col-auto">
                    <button class="btn btn-outline-primary" type="submit">Search</button>
                </div>
            </form>
            <ul class="list-group mb-3 d-none" data-search-results aria-label="Player search results"></ul>
            <div class="row g-3 mb-3">
                @foreach (['selected' => 'Selected', 'reserves' => 'Reserves'] as $key => $label)
                    <section class="col-12 {{ $key === 'selected' ? 'col-lg-7' : 'col-lg-5' }}" aria-label="{{ $label }}">
                        <h5 class="h6 d-flex flex-wrap gap-2 align-items-center rounded px-2 py-2 mb-2 {{ $key === 'selected' ? 'bg-label-primary' : 'bg-label-info' }}">
                            {{ $label }} <span class="badge bg-white text-dark" data-count="{{ $key }}"></span>
                        </h5>
                        <ol class="list-group list-group-numbered" data-list="{{ $key }}"></ol>
                        <p class="text-muted small mb-0" data-empty="{{ $key }}" hidden>No players added.</p>
                        @if ($key === 'reserves')
                            <h6 class="mt-3 mb-2 rounded px-2 py-2 bg-label-danger">
                                Declined <span class="badge bg-white text-dark" data-declined-count></span>
                            </h6>
                            <ul class="list-group" data-declined-list></ul>
                            <p class="text-muted small mb-0" data-declined-empty>No declines recorded.</p>
                            <h6 class="mt-3">No response <span class="badge bg-label-secondary" data-no_response-count></span></h6>
                            <ul class="list-group" data-no_response-list></ul>
                            <p class="text-muted small mb-0" data-no_response-empty>No unanswered nominations recorded.</p>
                        @endif
                        @if ($key === 'reserves' && (int) $event->id === CavaliersTrialCandidates::TRIALS_EVENT)
                            <h6 class="mt-3 mb-2 rounded px-2 py-2 bg-label-warning">Next 10 in merit order</h6>
                            <p class="text-muted small mb-2">Players outside the selected and reserve lists. Add, move and return actions save immediately, including any current draft edits. New players are added at the bottom of the chosen list. Publishing remains a separate step.</p>
                            <p class="text-muted small mb-0" data-merit-message role="status"></p>
                            <ol class="list-group list-group-numbered" data-merit-list aria-label="Next players in merit order"></ol>
                        @endif
                    </section>
                @endforeach
            </div>
            <form class="border rounded p-3 mb-3" data-swap hidden>
                <label class="form-label" for="cavaliers-roster-swap" data-swap-label>Swap with</label>
                <select class="form-select mb-2" id="cavaliers-roster-swap" data-swap-target required></select>
                <div class="d-flex flex-wrap gap-2">
                    <button type="submit" class="btn btn-sm btn-primary">Swap players</button>
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-cancel-swap>Cancel</button>
                </div>
            </form>
            <dialog class="border-0 rounded shadow p-3" style="width: min(36rem, 90vw); max-height: 80vh" data-publication-review aria-labelledby="cavaliers-publication-title">
                <h5 id="cavaliers-publication-title">Review public nominations</h5>
                <div data-publication-changes></div>
                <form method="dialog" class="d-flex flex-wrap gap-2 mt-3">
                    <button type="submit" value="cancel" class="btn btn-sm btn-outline-secondary" autofocus>Cancel</button>
                    <button type="submit" value="publish" class="btn btn-sm btn-primary">Publish list</button>
                </form>
            </dialog>
            @if (auth()->user()?->hasRole('super-user'))
                <dialog class="border-0 rounded shadow p-3" style="width: min(40rem, 94vw); max-height: 85vh; overflow: auto" data-wallet-refund aria-labelledby="cavaliers-refund-title">
                    <h5 id="cavaliers-refund-title">Full wallet refund</h5>
                    <p data-refund-player class="fw-semibold"></p>
                    <p>This returns the full paid amount to the original payer’s wallet, withdraws the entry, removes this player’s public nomination and marks the saved nomination declined. Other players stay in their current places.</p>
                    <label for="cavaliers-refund-reason" class="form-label">Reason for refund</label>
                    <textarea id="cavaliers-refund-reason" data-refund-reason class="form-control ct-super-admin-control mb-3" maxlength="2000" required></textarea>
                    <button type="button" data-refund-preview class="btn btn-outline-primary ct-super-admin-control mb-2">Preview refund and email</button>
                    <p data-refund-status role="status" aria-live="polite"></p>
                    <section data-refund-review hidden>
                        <p data-refund-recipients class="text-break"></p>
                        <iframe data-refund-email title="Refund confirmation email preview" sandbox="" class="w-100 border rounded mb-2" style="height: 18rem"></iframe>
                        <label class="d-flex gap-2 mb-3"><input type="checkbox" data-refund-checked class="ct-super-admin-control">I checked the full amount, reason, recipients, withdrawal and nomination removal.</label>
                    </section>
                    <div class="d-flex flex-wrap gap-2">
                        <button type="button" data-refund-cancel class="btn btn-outline-secondary ct-super-admin-control">Cancel</button>
                        <button type="button" data-refund-confirm class="btn btn-warning ct-super-admin-control" disabled>Confirm full wallet refund and decline</button>
                    </div>
                </dialog>
            @endif
            @if ((int) $event->id === CavaliersTrialCandidates::TRIALS_EVENT)
                <dialog class="border-0 rounded shadow p-3" style="width: min(32rem, 90vw)" data-player-info aria-labelledby="cavaliers-player-info-title">
                    <div class="d-flex justify-content-between align-items-start gap-3 mb-2">
                        <h5 id="cavaliers-player-info-title" class="h6 mb-0 text-break"></h5>
                        <form method="dialog">
                            <button type="submit" class="btn btn-sm btn-outline-secondary" autofocus>Close</button>
                        </form>
                    </div>
                    <div class="text-break" data-player-info-content></div>
                </dialog>
            @endif
        </div>
    </div>
</section>
<script defer src="{{ asset('assets/js/cavaliers-trial-roster.js') }}?v={{ filemtime(public_path('assets/js/cavaliers-trial-roster.js')) }}"></script>
