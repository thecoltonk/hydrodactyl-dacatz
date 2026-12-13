{{-- Phone/tablet fixes for the Da Catz admin pages (found by tests/e2e). --}}
<style>
  /* AdminLTE's .small / .label are ~11px: too small to read on a phone. */
  .wrapper .small, .wrapper small, .wrapper .label { font-size: 12px; }
  .wrapper .small code, .wrapper small code { font-size: inherit; }
  .content-wrapper code { font-size: max(12px, 90%); }
  @media (max-width: 767px) {
    /* Bootstrap's .table-responsive stops cells wrapping, which cut descriptions off. */
    .table-responsive > .table.dz-wrap > tbody > tr > td { white-space: normal; }
    .table-responsive > .table.dz-wrap > tbody > tr > td.dz-nowrap { white-space: nowrap; }
  }
  @media (pointer: coarse) {
    /* Touch targets of at least 32px. */
    .content-wrapper .btn-sm, .content-wrapper .btn-xs, .content-wrapper .btn-box-tool {
      min-height: 32px; min-width: 32px; display: inline-flex; align-items: center; justify-content: center;
    }
    .content-header > .breadcrumb > li > a,
    .content-wrapper .table td a,
    .content-wrapper a.dz-tap { display: inline-block; min-height: 32px; line-height: 32px; }
    .main-header .navbar a, .main-header .logo, .main-header .sidebar-toggle { min-height: 32px; min-width: 32px; }
    .content-wrapper .input-sm { height: 34px; }
    /* Styled checkboxes: the label is the target; give the row 32px and keep the box centred in it. */
    .content-wrapper .checkbox label { min-height: 32px; padding-top: 6px; padding-bottom: 6px; }
    .content-wrapper .checkbox label::before, .content-wrapper .checkbox label::after { top: 8px; }
    /* Plain labels that toggle a table row's checkbox (Extensions names, plan pickers). */
    .content-wrapper td > label[for], .content-wrapper td label.small { display: inline-block; min-height: 32px; line-height: 32px; margin-bottom: 0; }
    .content-wrapper td > input[type=checkbox] { width: 20px; height: 20px; margin: 6px 0; }
  }
</style>
