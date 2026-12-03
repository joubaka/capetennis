@once
<style>
  .event-play-card { border: 1px solid #dce4ee; border-radius: 12px; overflow: hidden; box-shadow: 0 3px 14px rgba(24, 47, 78, .04); }
  .event-play-card > .card-header { padding: 20px 24px 0; border: 0; background: transparent; }
  .event-play-card > .card-header + .card-body { padding: 24px; }
  .event-play-title { margin: 0; color: #243b55; font-size: 1.125rem; font-weight: 700; line-height: 1.4; }
  .event-play-section-title { color: #243b55; font-size: .9375rem; font-weight: 700; margin-bottom: 12px; }
  .event-play-group-title, .event-published-draw-list { --format-accent: #475569; --format-tint: #f1f5f9; }
  .event-published-draw-list + .event-play-group-title { margin-top: 24px; }
  .event-play-card .format-singles { --format-accent: #233d66; --format-tint: #eef3fa; }
  .event-play-card .format-reverse-singles { --format-accent: #854315; --format-tint: #fff3df; }
  .event-play-card .format-doubles { --format-accent: #15594c; --format-tint: #e7f6ef; }
  .event-play-card .format-mixed-doubles { --format-accent: #762a54; --format-tint: #fbedf5; }
  .event-play-group-title { margin: 0 0 10px; padding: 10px 14px; border-radius: 8px; background: var(--format-accent); font-size: .9375rem; font-weight: 700; line-height: 1.4; overflow-wrap: anywhere; }
  .event-play-card h6.event-play-group-title { color: #fff; }
  .event-published-draw-list { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 230px), 1fr)); gap: 6px; }
  .event-published-draw-row { --draw-accent: #344d69; --draw-tint: #edf2f7; --draw-edge: #cbd5e1; display: flex; min-width: 0; border: 1px solid var(--draw-edge); border-radius: 7px; overflow: hidden; }
  .event-published-draw-row.draw-cobalt { --draw-accent: #184a9c; --draw-tint: #edf3ff; --draw-edge: #bfd0ed; }
  .event-published-draw-row.draw-plum { --draw-accent: #733b83; --draw-tint: #f7effa; --draw-edge: #dbc5e2; }
  .event-published-draw-row.draw-teal { --draw-accent: #11665e; --draw-tint: #eaf7f4; --draw-edge: #b9dbd4; }
  .event-published-draw-row.is-scheduled { border-left: 3px solid var(--draw-accent); background: var(--draw-tint); }
  .event-published-draw-row.is-unscheduled { --draw-accent: #475569; --draw-edge: #94a3b8; border-style: dashed; background: #fff; }
  .event-play-card .event-published-draw-link.btn { display: flex; flex: 1; align-items: center; justify-content: space-between; gap: 6px; padding: 6px 8px; color: var(--draw-accent); border: 0; border-radius: 0; min-height: 44px; min-width: 0; white-space: normal; text-align: left; }
  .event-draw-summary { display: grid; gap: 3px; min-width: 0; overflow-wrap: anywhere; }
  .event-published-draw-name { font-size: .875rem; font-weight: 700; line-height: 1.25; }
  .event-draw-details { display: flex; flex-wrap: wrap; align-items: baseline; gap: 2px 6px; color: #40536b; font-size: .75rem; line-height: 1.3; }
  .event-draw-format { border-radius: 3px; padding: 1px 4px; background: var(--format-tint); color: var(--format-accent); font-size: .6875rem; font-weight: 700; }
  .event-play-card .event-draw-score.btn { display: inline-flex; align-items: center; flex-shrink: 0; min-height: 44px; padding: 0 8px; color: var(--draw-accent); border: 0; border-left: 1px solid var(--draw-edge); border-radius: 0; font-size: .75rem; }
  .event-play-card .event-published-draw-link.btn:hover, .event-play-card .event-draw-score.btn:hover { color: var(--draw-accent); background: rgba(15, 23, 42, .06); }
  .event-play-card .event-published-draw-link.btn, .event-play-card .event-draw-score.btn { box-shadow: none; }
  .event-play-card a:focus-visible { outline: 3px solid #6b9cd3; outline-offset: 3px; }
  .event-play-card .event-published-draw-row a:focus-visible { outline: 3px solid var(--draw-accent); outline-offset: -4px; }
  @media (max-width: 575.98px) { .event-play-card > .card-header { padding: 18px 18px 0; } .event-play-card > .card-header + .card-body { padding: 18px; } }
</style>
@endonce
