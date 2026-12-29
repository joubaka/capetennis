<style>
  .event-wrap-preview { --wrap-navy: #102b4d; --wrap-orange: #e77825; --wrap-line: #d6e2ef; }
  .event-wrap-preview .card-body { min-width: 0; }
  .event-wrap-track {
    display: flex; gap: .75rem; overflow-x: auto; scroll-snap-type: x mandatory;
    max-width: 31rem; margin: 0 auto; padding-bottom: .25rem; overscroll-behavior-x: contain; container-type: inline-size;
  }
  .event-wrap-slide {
    flex: 0 0 100%; min-width: 0; min-height: 125cqw; box-sizing: border-box; scroll-snap-align: start;
    border: 1px solid var(--wrap-line); border-radius: .7rem; background: white; color: var(--wrap-navy);
  }
  .event-wrap-slide-header {
    display: flex; align-items: center; gap: .65rem; padding: clamp(.65rem, 2vw, 1.1rem);
    background: var(--wrap-navy); border-bottom: 4px solid var(--wrap-orange); border-radius: .65rem .65rem 0 0; color: white; line-height: 1.2;
  }
  .event-wrap-slide-header img { border-radius: 50%; flex: none; object-fit: contain; }
  .event-wrap-slide-count { margin-inline-start: auto; white-space: nowrap; font-variant-numeric: tabular-nums; }
  .event-wrap-slide-body { padding: clamp(.7rem, 2.2vw, 1.3rem); }
  .event-wrap-slide-body p { margin: 0 0 .55rem; font-size: .85rem; overflow-wrap: anywhere; }
  .event-wrap-divisions { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: .55rem; }
  .event-wrap-divisions-single { grid-template-columns: minmax(0, 1fr); }
  .event-wrap-division { min-width: 0; border: 1px solid var(--wrap-line); border-radius: .4rem; overflow: hidden; }
  .event-wrap-division h3 { margin: 0; padding: .35rem .4rem; background: var(--wrap-navy); color: white; font-size: clamp(.76rem, 1.8vw, 1rem); }
  .event-wrap-places { width: 100%; table-layout: fixed; border-collapse: collapse; text-align: start; font-size: clamp(.72rem, 1.55vw, .85rem); line-height: 1.2; }
  .event-wrap-places th, .event-wrap-places td { padding: .23rem .25rem; border-bottom: 1px solid var(--wrap-line); text-align: start; vertical-align: top; }
  .event-wrap-places th:first-child { width: 2.15rem; }
  .event-wrap-places th.text-end { width: 2.65rem; }
  .event-wrap-places td:nth-child(2) { overflow-wrap: anywhere; }
  .event-wrap-places .text-end { text-align: end; }
  .event-wrap-places td:first-child { font-weight: 700; }
  .event-wrap-places tbody tr:nth-child(odd) { background: #edf4fb; }
  .event-wrap-jumps { display: flex; flex-wrap: wrap; justify-content: center; gap: .35rem; margin: .6rem 0 1rem; }
  .event-wrap-jumps a {
    display: grid; place-items: center; min-width: 2.5rem; min-height: 2.5rem;
    border: 1px solid var(--wrap-line); border-radius: .5rem; color: var(--wrap-navy); font-weight: 600; text-decoration: none;
  }
  .event-wrap-caption { max-width: 31rem; margin: 1rem auto 0; border-top: 1px solid var(--wrap-line); padding-top: 1rem; overflow-wrap: anywhere; }
</style>
