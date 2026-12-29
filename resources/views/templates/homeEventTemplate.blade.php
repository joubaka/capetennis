<div class="d-none" id="eventInfo">
  <article class="card event-card mb-4">
    <header class="event-card-header d-flex align-items-center gap-2">
      <h2 class="h4 mb-0"><a class="eventName event-name stretched-link"></a></h2>
      <x-ctr-approved class="d-none" />
    </header>
    <div class="card-body p-3 p-lg-4">
      <div class="event-card-body">
        <div class="event-logo-wrap logo">
          <i class="ti ti-ball-tennis event-logo-placeholder" aria-hidden="true"></i>
        </div>
        <div class="event-details">
          <p class="event-calendar-region text-muted small fw-semibold mb-2 d-none"></p>
          <div class="event-pathway-badges d-flex flex-wrap gap-2 mb-3" aria-label="Tournament pathway divisions"></div>
          <dl class="event-dates">
            <div class="event-date">
              <dt>Event start:</dt>
              <dd><span class="event-date-value start_date"></span></dd>
            </div>
            <div class="event-date">
              <dt>Event end:</dt>
              <dd><span class="event-date-value end_date"></span></dd>
            </div>
            <div class="event-date deadline-date">
              <dt>Deadline:</dt>
              <dd><span class="event-date-value deadline"></span></dd>
            </div>
          </dl>
          <div class="event-card-footer">
            <span class="text-muted small">View tournament details and entry information</span>
            <div class="buttons"></div>
          </div>
        </div>
      </div>
    </div>
  </article>
</div>
