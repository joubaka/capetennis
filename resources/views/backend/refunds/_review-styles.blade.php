<style>
  .refund-review { overflow-wrap: anywhere; }
  .refund-review .btn { white-space: normal; }
  .refund-review .card-header { flex-wrap: wrap; gap: .5rem; }
  .refund-review .pagination { flex-wrap: wrap; }
  .refund-review .refund-actions { display: flex; gap: .5rem; flex-wrap: wrap; justify-content: flex-end; }
  .refund-review .refund-actions > * { margin: 0 !important; }
  .refund-review .refund-actions .btn { width: 100%; }
  .refund-review .refund-select { display: inline-flex; align-items: center; gap: .5rem; min-width: 44px; min-height: 44px; cursor: pointer; }
  .refund-review input[type=checkbox] { width: 1.25rem; height: 1.25rem; }
  @media (max-width: 1199.98px) {
    .refund-review .btn { min-height: 44px; }
    .refund-review .table, .refund-review tbody { display: block; }
    .refund-review thead { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); }
    .refund-review tbody tr { display: block; padding: .75rem; border-bottom: 1px solid var(--bs-border-color); }
    .refund-review tbody td {
      display: block; white-space: normal; min-width: 0 !important; padding: .35rem 0;
      border: 0; background: transparent; box-shadow: none;
    }
    .refund-review td[data-label] { padding-left: 36%; position: relative; min-height: 2rem; }
    .refund-review td[data-label]::before {
      content: attr(data-label); position: absolute; left: 0; width: 34%;
      font-size: .8125rem; font-weight: 500; color: var(--bs-secondary-color);
    }
    .refund-review .refund-actions { justify-content: flex-start; }
    .refund-review .refund-actions > * { flex: 1 1 13rem; }
  }
  @media (max-width: 575.98px) {
    .refund-review .card-body { padding: .9rem; }
    .refund-review td[data-label] { padding-left: 0; }
    .refund-review td[data-label]::before { position: static; display: block; width: auto; }
    .refund-review .refund-actions > *, .refund-review td .btn { width: 100%; flex-basis: 100%; }
  }
</style>
