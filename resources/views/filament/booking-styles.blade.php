<style>
    /* Filament ships a prebuilt stylesheet, so the booking views bring their own classes. */
    .bk-stack { display: flex; flex-direction: column; gap: 1rem; }
    .bk-card { border: 1px solid rgb(127 127 127 / 0.25); border-radius: 0.75rem; }
    .bk-card-head, .bk-row { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 0.5rem; }
    .bk-card-head { padding: 0.5rem 1rem; font-weight: 600; border-bottom: 1px solid rgb(127 127 127 / 0.25); }
    .bk-item { padding: 0.75rem 1rem; font-size: 0.875rem; }
    .bk-item + .bk-item { border-top: 1px solid rgb(127 127 127 / 0.25); }
    .bk-file { margin-top: 0.5rem; }
    .bk-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 0.75rem; }
    .bk-muted { color: rgb(107 114 128); font-size: 0.875rem; font-weight: 400; }
    .bk-danger { display: block; color: rgb(220 38 38); }

    .bk-message { display: flex; }
    .bk-message.bk-mine { justify-content: flex-end; }
    .bk-bubble { max-width: min(36rem, 100%); padding: 0.5rem 1rem; font-size: 0.875rem; border: 1px solid rgb(127 127 127 / 0.25); border-radius: 0.75rem; background: rgb(127 127 127 / 0.08); }
    .bk-mine .bk-bubble { border-color: color-mix(in oklab, var(--primary-500) 35%, transparent); background: color-mix(in oklab, var(--primary-500) 10%, transparent); }
    .bk-body { margin-top: 0.25rem; white-space: pre-line; overflow-wrap: anywhere; }

    .bk-quote { width: 100%; font-size: 0.875rem; }
    .bk-quote td { padding: 0.25rem 1rem 0.25rem 0; vertical-align: top; }
    .bk-quote td + td { padding-right: 0; text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
    .bk-quote tr.bk-strong td { border-top: 1px solid rgb(127 127 127 / 0.25); font-weight: 600; }
    .bk-quote td.bk-saving { color: rgb(22 163 74); }
</style>
