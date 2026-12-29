@extends('layouts.backend')

@section('title', 'Edit Event')

{{-- =========================
   VENDOR STYLES
========================= --}}
@section('vendor-style')
  <link rel="stylesheet" href="{{ asset('assets/vendor/libs/quill/typography.css') }}">
  <link rel="stylesheet" href="{{ asset('assets/vendor/libs/quill/editor.css') }}">
  <link rel="stylesheet" href="{{ asset('assets/vendor/libs/select2/select2.css') }}">
  <link rel="stylesheet" href="{{ asset('assets/vendor/libs/toastr/toastr.min.css') }}">
@endsection


{{-- =========================
   VENDOR SCRIPTS
========================= --}}
@section('vendor-script')
  <script src="{{ asset('assets/vendor/libs/quill/quill.js') }}"></script>
  <script src="{{ asset('assets/vendor/libs/select2/select2.js') }}"></script>
<script src="{{ asset('assets/vendor/libs/toastr/toastr.js') }}"></script>

@endsection


@section('content')
<div class="operational-page">
@include('backend.partials.operational-controls')

<div class="container-xl event-edit-page">

  <style>
    .event-edit-page .card { border: 1px solid #ebeaf0; box-shadow: 0 .25rem 1rem rgba(47,43,61,.05); }
    .event-edit-page .card-header { background: #fff; border-bottom: 1px solid #ebeaf0; }
    .event-edit-page .setup-status { display:inline-flex; align-items:center; gap:.35rem; font-size:.75rem; font-weight:600; border-radius:999px; padding:.35rem .65rem; }
    .event-edit-page .setup-status.ready { background:#e8f8ef; color:#198754; }
    .event-edit-page .setup-status.warning { background:#fff4dd; color:#9a6700; }
    .event-edit-page .setup-status.blocked { background:#fde8e7; color:#b42318; }
    .event-edit-page .mapping-row { border-bottom:1px solid #f0eff3; padding:.65rem 0; }
    .event-edit-page .mapping-row:last-child { border-bottom:0; }
  </style>

  {{-- HEADER --}}
  <div class="d-flex justify-content-between align-items-center mb-3">
    <h4 class="mb-0">Edit Event</h4>

    @if($event->series_id)
      <a href="{{ route('series.events', $event->series_id) }}"
         class="btn btn-outline-secondary">
        Back to Series
      </a>
    @endif
  </div>

  @if(auth()->user()->hasRole('super-user') && app(\App\Services\Draw\CtrCertificationStatus::class)->publicApprovalsAvailable())
    @php($explicitApproval = app(\App\Services\Draw\CtrCertificationStatus::class)->explicitlyApproved($event))
    <form id="ctr-public-approval" class="d-flex flex-wrap gap-2 align-items-center mb-3" method="POST"
          action="{{ route('backend.events.ctr-public-approval', $event) }}">
      @csrf
      @method('PUT')
      <input type="hidden" name="approved" value="{{ $explicitApproval ? 0 : 1 }}">
      <button type="submit" class="btn btn-sm btn-outline-secondary" data-super-admin-only>
        {{ $explicitApproval ? 'Remove manual CTR approval' : 'Approve for CTR' }}
      </button>
      <small class="text-muted">Public badge only. Automatic approvals still apply.</small>
      <small role="status"></small>
    </form>
  @endif

  <div class="row g-4 mb-4">
    <div class="col-xl-8">
      <div class="card h-100">
        <div class="card-header d-flex justify-content-between align-items-center">
          <div>
            <h5 class="mb-1">Series and category setup</h5>
            <p class="text-muted small mb-0">Confirm the event is connected to the correct ranking structure.</p>
          </div>
          @if($event->series)
            <span class="setup-status ready"><i class="ti ti-check"></i> Series linked</span>
          @else
            <span class="setup-status blocked"><i class="ti ti-alert-circle"></i> No series linked</span>
          @endif
        </div>
        <div class="card-body">
          <div class="row g-3 mb-3">
            <div class="col-md-7"><span class="text-muted small d-block">Parent series</span><strong>{{ $event->series?->name ?? 'Not linked' }}</strong></div>
            <div class="col-md-2"><span class="text-muted small d-block">Series year</span><strong>{{ $event->series?->year ?? '—' }}</strong></div>
            <div class="col-md-3"><span class="text-muted small d-block">Ranking type</span><strong>{{ $event->series?->rank_type ?? '—' }}</strong></div>
          </div>
          <div class="d-flex justify-content-between align-items-center mb-2">
            <h6 class="mb-0">Configured categories</h6>
            <span class="badge bg-label-secondary">{{ $event->categoryEvents->count() }}</span>
          </div>
          @forelse($event->categoryEvents as $categoryEvent)
            <div class="mapping-row d-flex justify-content-between align-items-center">
              <div><strong>{{ $categoryEvent->category?->name ?? 'Unnamed category' }}</strong><span class="text-muted small ms-2">Category event #{{ $categoryEvent->id }}</span></div>
              <span class="text-muted">R {{ number_format((float)($categoryEvent->entry_fee ?? $event->entryFee ?? 0), 2) }}</span>
            </div>
          @empty
            <div class="alert alert-danger mb-0">Blocked: no age-group categories are attached to this event.</div>
          @endforelse
        </div>
      </div>
    </div>
    @if($event->isMasters())
    <div class="col-xl-4">
      <div class="card h-100">
        <div class="card-header d-flex justify-content-between align-items-center">
          <div><h5 class="mb-1">Masters readiness</h5><p class="text-muted small mb-0">Invitation and replacement status.</p></div>
          @if($mastersReadiness)
            <span class="setup-status {{ $mastersReadiness['status'] }}">{{ ucfirst($mastersReadiness['status']) }}</span>
          @else
            <span class="setup-status warning">Not generated</span>
          @endif
        </div>
        <div class="card-body">
          @if(!$event->series)
            <p class="text-danger mb-2"><i class="ti ti-alert-circle me-1"></i> Link this event to a series first.</p>
          @elseif($event->categoryEvents->isEmpty())
            <p class="text-danger mb-2"><i class="ti ti-alert-circle me-1"></i> Add at least one Masters age group.</p>
          @elseif(!$mastersBatch)
            <p class="text-warning mb-3"><i class="ti ti-alert-triangle me-1"></i> Event exists, but no invitation batch has been generated.</p>
            <a href="{{ route('series.events', $event->series_id) }}" class="btn btn-outline-primary btn-sm">Return to series setup</a>
          @else
            <p class="small mb-2">Batch #{{ $mastersBatch->id }} · ranking run <code>{{ $mastersBatch->ranking_run_id }}</code></p>
            @foreach($mastersReadiness['groups'] as $group)
              <div class="d-flex justify-content-between border-bottom py-2 small"><span>{{ $group['label'] ?? 'Age group' }}</span><strong class="{{ $group['status'] === 'blocked' ? 'text-danger' : ($group['status'] === 'warning' ? 'text-warning' : 'text-success') }}">{{ ucfirst($group['status']) }}</strong></div>
            @endforeach
            <div class="d-flex flex-wrap gap-2 mt-3">
              <a href="{{ route('backend.masters.show', $mastersBatch) }}" class="btn btn-primary btn-sm">Open Masters readiness</a>
              @if($mastersBatch->status === 'sent')
                <form method="POST" action="{{ route('backend.masters.public-list.toggle', $mastersBatch) }}" onsubmit="return confirm('{{ $mastersBatch->public_list_published ? 'Hide the Masters player names from the public list?' : 'Publish the Masters player names publicly now?' }}');">
                  @csrf
                  <input type="hidden" name="published" value="{{ $mastersBatch->public_list_published ? 0 : 1 }}">
                  <button class="btn btn-sm {{ $mastersBatch->public_list_published ? 'btn-outline-warning' : 'btn-outline-success' }}" type="submit">
                    <i class="ti ti-world me-1"></i>{{ $mastersBatch->public_list_published ? 'Unpublish public player list' : 'Publish public player list' }}
                  </button>
                </form>
                <form method="POST" action="{{ route('backend.masters.registration.toggle', $mastersBatch) }}" onsubmit="return confirm('{{ $mastersBatch->registration_open ? 'Close Masters registration now?' : 'Open Masters registration now?' }}');">
                  @csrf
                  <input type="hidden" name="open" value="{{ $mastersBatch->registration_open ? 0 : 1 }}">
                  <button class="btn btn-sm {{ $mastersBatch->registration_open ? 'btn-outline-danger' : 'btn-outline-success' }}" type="submit">
                    <i class="ti ti-lock{{ $mastersBatch->registration_open ? '-open' : '' }} me-1"></i>{{ $mastersBatch->registration_open ? 'Close registration' : 'Open registration' }}
                  </button>
                </form>
              @endif
            </div>
            @if($mastersBatch->status === 'sent')
              <p class="small text-muted mt-2 mb-0">Public list: <strong>{{ $mastersBatch->public_list_published ? 'Published' : 'Unpublished' }}</strong> · Registration: <strong>{{ $mastersBatch->registration_open ? 'Open' : 'Closed' }}</strong></p>
            @endif
          @endif
        </div>
      </div>
    </div>
  @endif
  </div>

  <form id="event-edit-form"
        method="POST"
        action="{{ route('backend.events.update', $event) }}"
        enctype="multipart/form-data">

    @csrf
    @method('PATCH')

    <div class="row g-4">

      {{-- ================= LEFT SIDE ================= --}}
      <div class="col-xl-8">
        <div class="card mb-4">
          <div class="card-header">
            <h5 class="mb-0">Event Details</h5>
          </div>

          <div class="card-body">

            {{-- Name --}}
            <div class="mb-3">
              <label for="event-field-1" class="form-label">Event Name</label>
              <input id="event-field-1" name="name"
                     class="form-control"
                     value="{{ old('name', $event->name) }}"
                     required>
            </div>

            {{-- Dates --}}
            <div class="row g-2 mb-3">
              <div class="col">
                <label for="event-field-2" class="form-label">Start Date</label>
                <input id="event-field-2" type="date"
                       name="start_date"
                       class="form-control"
                       value="{{ old('start_date', optional($event->start_date)->format('Y-m-d')) }}">
              </div>
              <div class="col">
                <label for="event-field-3" class="form-label">End Date</label>
                <input id="event-field-3" type="date"
                       name="end_date"
                       class="form-control"
                       value="{{ old('end_date', optional($event->end_date)->format('Y-m-d')) }}">
              </div>
            </div>

            @include('backend.event.partials.pathway-level-field', ['pathwayValue' => $event->pathway_level])

            {{-- Event Type --}}
            <div class="mb-3">
              @include('backend.event.partials.setup-field', [
                'setupId' => 'event-field-4', 'setupTypes' => $eventTypes,
                'setupSelected' => old('eventType', $event->eventType),
              ])
            </div>

            {{-- QUILL --}}
            <div class="mb-3">
              <label id="event-information-label" class="form-label">Information</label>
              <div id="information-editor" aria-labelledby="event-information-label" class="border rounded">
                {!! app(\App\Services\RichTextSanitizer::class)->sanitizeEventContent(old('information', $event->information)) !!}
              </div>

              <input type="hidden"
                     name="information"
                     id="information-input"
                     value="{{ old('information', $event->information) }}">
            </div>

            {{-- Venue Notes --}}
            <div class="mb-3">
              <label for="event-field-5" class="form-label">Venue Notes</label>
              <textarea id="event-field-5" name="venue_notes"
                        rows="3"
                        class="form-control">{{ old('venue_notes', $event->venue_notes) }}</textarea>
            </div>

            <div class="mb-3">
              @include('backend.event.partials.calendar-region-field', [
                'calendarRegion' => $event->calendar_region,
              ])
            </div>

          </div>
        </div>
      </div>

      {{-- ================= RIGHT SIDE ================= --}}
      <div class="col-xl-4">

        {{-- LOGO --}}
        <div class="card mb-4">
          <div class="card-header">
            <h5 class="mb-0">Event Logo</h5>
          </div>

          <div class="card-body">

            <div class="mb-3">
              <img id="logo-preview"
                   src="{{ $event->logo ? asset('assets/img/logos/'.$event->logo) : '' }}"
                   class="img-thumbnail {{ $event->logo ? '' : 'd-none' }}"
                   style="max-height:120px">
            </div>

            <div class="mb-3">
              <label for="event-field-6" class="form-label">Select Existing Logo</label>
              <select id="event-field-6" name="logo_existing" class="form-select">
                <option value="">— Select existing logo —</option>
                @foreach(File::files(public_path('assets/img/logos')) as $file)
                  <option value="{{ $file->getFilename() }}"
                    @selected($event->logo === $file->getFilename())>
                    {{ $file->getFilename() }}
                  </option>
                @endforeach
              </select>
            </div>

            <div class="mb-2">
              <label for="event-field-7" class="form-label">Upload New Logo</label>
              <input id="event-field-7" type="file"
                     name="logo_upload"
                     class="form-control"
                     accept="image/*">
            </div>

          </div>
        </div>

        {{-- SETTINGS --}}
        <div class="card mb-4">
          <div class="card-header">
            <h5 class="mb-0">Settings</h5>
          </div>

          <div class="card-body">

            {{-- Entry Fee --}}
            <div class="mb-3">
              <label for="event-field-8" class="form-label">Entry Fee</label>
              <input id="event-field-8" type="number"
                     name="entryFee"
                     class="form-control"
                     value="{{ old('entryFee', $event->entryFee) }}">
            </div>

            {{-- Deadline --}}
            <div class="mb-3">
              <label for="event-field-9" class="form-label">Deadline (days before start)</label>
              <input id="event-field-9" type="number"
                     name="deadline"
                     class="form-control"
                     value="{{ old('deadline', $event->deadline) }}">
            </div>

            {{-- Withdrawal Deadline --}}
            <div class="mb-3">
              <label for="event-field-10" class="form-label">Withdrawal Deadline</label>
              <input id="event-field-10" type="datetime-local"
                     name="withdrawal_deadline"
                     class="form-control"
                     value="{{ old('withdrawal_deadline', optional($event->withdrawal_deadline)->format('Y-m-d\TH:i')) }}">
            </div>

            {{-- Organizer --}}
            <div class="mb-3">
              <label for="event-field-11" class="form-label">Organizer</label>
              <input id="event-field-11" type="text"
                     name="organizer"
                     class="form-control"
                     value="{{ old('organizer', $event->organizer) }}">
            </div>

            {{-- Email --}}
            <div class="mb-3">
              <label for="event-field-12" class="form-label">Contact Email</label>
              <input id="event-field-12" type="email"
                     name="email"
                     class="form-control"
                     value="{{ old('email', $event->email) }}">
            </div>

            {{-- Admins --}}
            <div class="mb-3">
              <label for="event-field-13" class="form-label">Event Admins</label>
              <select id="event-field-13" name="admins[]"
                      class="form-select select2"
                      multiple
                      data-placeholder="Select admins">
                @foreach($users as $user)
                  <option value="{{ $user->id }}"
                    @selected(in_array($user->id, $adminIds))>
                    {{ $user->name }} (#{{ $user->id }})
                  </option>
                @endforeach
              </select>
            </div>

            {{-- Published --}}
            <div class="form-check mb-2">
              <input class="form-check-input"
                     type="checkbox"
                     name="published"
                     value="1"
                     @checked($event->published)>
              <label class="form-check-label">Published</label>
            </div>

            {{-- SignUp --}}
            <div class="form-check">
              <input class="form-check-input"
                     type="checkbox"
                     name="signUp"
                     value="1"
                     @checked($event->signUp)>
              <label class="form-check-label">Registration open</label>
            </div>

          </div>
        </div>

      </div>
    </div>

    {{-- BUTTONS --}}
    <div class="d-flex justify-content-end mt-4 gap-2">
      <a href="{{ url()->previous() }}" class="btn btn-outline-secondary">
        Cancel
      </a>
      <button type="submit" class="btn btn-primary">
        Save Changes
      </button>
    </div>

  </form>
</div>
</div>
@endsection

@section('page-script')
<link rel="stylesheet" href="{{ asset('css/event-rich-text.css') }}">
<script src="{{ asset('js/event-rich-text.js') }}"></script>
<script>
@isset($explicitApproval)
document.getElementById('ctr-public-approval')?.addEventListener('submit', async function (event) {
    event.preventDefault();
    const button = this.querySelector('button');
    const status = this.querySelector('[role="status"]');
    button.disabled = true;
    status.textContent = 'Saving…';
    try {
        const response = await fetch(this.action, {
            method: 'POST',
            headers: { Accept: 'application/json' },
            body: new FormData(this)
        });
        if (!response.ok) throw new Error();
        const { approved } = await response.json();
        if (typeof approved !== 'boolean') throw new Error();
        this.elements.approved.value = approved ? '0' : '1';
        button.textContent = approved ? 'Remove manual CTR approval' : 'Approve for CTR';
        status.textContent = 'Saved';
    } catch {
        status.textContent = 'Could not confirm approval. Refresh to check.';
    } finally {
        button.disabled = false;
    }
});
@endisset

window.eventConfig = {
    logoBaseUrl: "{{ asset('assets/img/logos') }}/"
};

if (window.toastr) {
    toastr.options = {
        closeButton: true,
        progressBar: true,
        positionClass: "toast-top-right",
        timeOut: 2500
    };
}
</script>

<script src="{{ asset(mix('js/eventEdit.js')) }}"></script>
@endsection

