<style>
    /* Shell: tipografía tipo Skello; sin zoom CSS global */
    .tc-compact {
        --tc-row: 2.75rem;
        font-size: 14px;
        margin-left: -0.25rem;
        margin-right: -0.25rem;
    }
    @media (min-width: 768px) {
        .tc-compact { margin-left: -0.5rem; margin-right: -0.5rem; }
    }
    .tc-icon-btn {
        display: inline-flex; align-items: center; justify-content: center;
        height: 2.35rem; min-width: 2.35rem; padding: 0 0.5rem;
        border-radius: 0.5rem; color: #475569; font-weight: 700; font-size: 14px;
    }
    .tc-icon-btn:hover { background: #f1f5f9; }
    .dark .tc-icon-btn { color: #cbd5e1; }
    .dark .tc-icon-btn:hover { background: #334155; }
    .tc-mini-input {
        border-radius: 0.5rem; border: 1px solid #e2e8f0; background: #fff;
        padding: 0.4rem 0.65rem; font-size: 13px; color: #334155;
    }
    .dark .tc-mini-input { border-color: #475569; background: #334155; color: #e2e8f0; }
    .tc-day-check {
        display: inline-flex; width: 1.25rem; height: 1.25rem; align-items: center; justify-content: center;
        border-radius: 9999px; border: 1.5px solid #cbd5e1; color: transparent; font-size: 11px; font-weight: 800; flex-shrink: 0;
    }
    .tc-day-check.is-done { border-color: #059669; background: #059669; color: #fff; }
    .tc-day-check.is-empty { opacity: 0.35; }

    /* Lista empleados — selección Skello */
    .tc-emp-link {
        display: flex; align-items: center; justify-content: space-between; gap: 0.5rem;
        padding: 0.7rem 0.8rem; font-size: 14px; color: #334155; border-left: 3px solid transparent;
        text-decoration: none; outline: none;
    }
    .dark .tc-emp-link { color: #e2e8f0; }
    .tc-emp-link:hover { background: #f8fafc; }
    .dark .tc-emp-link:hover { background: rgba(51,65,85,.45); }
    .tc-emp-link.is-selected {
        background: #dbeafe; border-left-color: #2563eb; color: #1e3a8a; font-weight: 700;
    }
    .dark .tc-emp-link.is-selected {
        background: rgba(37,99,235,.28); border-left-color: #60a5fa; color: #bfdbfe;
    }
    .tc-emp-link:focus-visible {
        outline: 2px solid #2563eb; outline-offset: -2px;
    }
    .tc-emp-link .tc-emp-name { font-size: 14.5px; line-height: 1.3; font-weight: 650; }

    .wv-table { min-width: 1520px; width: 100%; border-collapse: separate; border-spacing: 0; table-layout: fixed; }
    .wv-table th, .wv-table td { padding: 0.55rem 0.5rem; vertical-align: top; overflow: hidden; }
    .wv-table th { vertical-align: middle; }
    .wv-table tbody tr { border-bottom: 1px solid #eef2f7; }
    .dark .wv-table tbody tr { border-bottom-color: #334155; }
    .wv-table tbody tr:hover { background: #f8fafc; }
    .dark .wv-table tbody tr:hover { background: rgba(51, 65, 85, 0.35); }
    .wv-table tbody tr.wv-day-first { border-top: 1px solid #e2e8f0; }
    .dark .wv-table tbody tr.wv-day-first { border-top-color: #475569; }

    /* Anchos estables: Validado horario y descanso no se pisan */
    .wv-col-check { width: 2.25rem; }
    .wv-col-emp { width: 10.5rem; }
    .wv-col-day { width: 7.25rem; }
    .wv-col-time { width: 9.75rem; }
    .wv-col-break { width: 4.75rem; }
    .wv-col-valid-time { width: 14.75rem; min-width: 14.75rem; }
    .wv-col-valid-break { width: 6.25rem; min-width: 6.25rem; }
    .wv-col-dur { width: 5.5rem; }
    .wv-col-comp { width: 6.25rem; }
    .wv-col-det { width: 4.5rem; }
    .wv-col-act { width: 7rem; }

    .wv-sticky-check, .wv-sticky-emp {
        position: sticky; z-index: 12; background: #fff;
    }
    .dark .wv-sticky-check, .dark .wv-sticky-emp { background: #1e293b; }
    .wv-sticky-check { left: 0; width: 2.25rem; }
    .wv-sticky-emp { left: 2.25rem; box-shadow: 3px 0 6px -5px rgba(15, 23, 42, 0.3); }

    .wv-group-plan { background: transparent; color: #334155; }
    .wv-group-punch { background: transparent; color: #334155; }
    .wv-group-valid { background: transparent; color: #0F8F82; font-weight: 800; }
    .dark .wv-group-valid { color: #2dd4bf; }
    .wv-sep-start { border-left: 1px solid #e2e8f0 !important; }
    .dark .wv-sep-start { border-left-color: #334155 !important; }
    /* Critico: no dejar que horario se derrame sobre descanso */
    td.wv-col-valid-time, th.wv-col-valid-time,
    td.wv-col-valid-break, th.wv-col-valid-break {
        overflow: hidden;
        isolation: isolate;
    }

    thead .wv-sticky-check, thead .wv-sticky-emp { z-index: 14; background: #fff; }
    .dark thead .wv-sticky-check, .dark thead .wv-sticky-emp { background: #1e293b; }
    .wv-head th { font-size: 12px; letter-spacing: 0.03em; text-transform: uppercase; padding-top: 0.65rem; padding-bottom: 0.3rem; }
    .wv-subhead th { font-size: 11px; font-weight: 600; color: #64748b; padding-top: 0; padding-bottom: 0.5rem; }

    .wv-stack { display: flex; flex-direction: column; gap: 0.3rem; min-width: 0; width: 100%; }
    .wv-pair {
        display: flex; flex-wrap: nowrap; align-items: center; gap: 0.28rem;
        white-space: nowrap; width: 100%; max-width: 100%; min-width: 0; overflow: hidden;
    }
    .wv-dash { color: #94a3b8; font-weight: 600; font-size: 12px; flex-shrink: 0; }
    .wv-plus1 { font-size: 11px; font-weight: 700; color: #4338ca; }
    .dark .wv-plus1 { color: #a5b4fc; }
    .wv-empty { color: #94a3b8; font-size: 13px; white-space: nowrap; }
    .wv-rule { font-size: 11px; line-height: 1.2; color: #0F8F82; max-width: 12rem; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .dark .wv-rule { color: #5eead4; }
    .wv-emp-name { font-size: 14px; font-weight: 700; line-height: 1.25; color: #0f172a; }
    .dark .wv-emp-name { color: #f1f5f9; }

    /* Entrada = verde/turquesa · Salida = índigo · Descanso = ámbar */
    .time-chip {
        display: inline-flex; align-items: center; justify-content: center;
        min-width: 3.55rem; min-height: 1.85rem; border-radius: 0.45rem;
        padding: 0.22rem 0.5rem; font-size: 13.5px; font-weight: 700;
        font-variant-numeric: tabular-nums; border: 0; cursor: pointer;
        line-height: 1.2; white-space: nowrap; flex-shrink: 0;
    }
    .time-chip.static { cursor: default; font-weight: 650; min-width: 3.1rem; }
    .time-chip.chip-in { background: #14b8a6; color: #fff; }
    .time-chip.chip-out { background: #4338ca; color: #fff; }
    .time-chip.chip-break { background: #f59e0b; color: #fff; min-width: 3.4rem; }
    .time-chip.chip-plan.chip-in { background: #10b981; color: #fff; box-shadow: none; }
    .time-chip.chip-plan.chip-out { background: #4f46e5; color: #fff; box-shadow: none; }
    .time-chip.chip-punch.chip-in { background: #0d9488; color: #fff; }
    .time-chip.chip-punch.chip-out { background: #3730a3; color: #fff; }
    .time-chip.is-selected { outline: 2px solid #25AD9F; outline-offset: 2px; }
    .dark .time-chip.chip-in { background: #0f766e; color: #ecfdf5; }
    .dark .time-chip.chip-out { background: #3730a3; color: #e0e7ff; }
    .dark .time-chip.chip-break { background: #c2410c; color: #ffedd5; }
    .dark .time-chip.chip-plan.chip-in { background: #047857; color: #ecfdf5; box-shadow: none; }
    .dark .time-chip.chip-plan.chip-out { background: #4338ca; color: #eef2ff; box-shadow: none; }

    .wv-input-valid {
        width: 6.1rem; max-width: 6.1rem; flex: 0 0 6.1rem; box-sizing: border-box;
        border-radius: 0.45rem; border: 1.5px solid #25AD9F;
        background: #ecfdf9; padding: 0.28rem 0.2rem 0.28rem 0.35rem; font-size: 13.5px; font-weight: 700;
        font-variant-numeric: tabular-nums; line-height: 1.2; color: #0F8F82; min-height: 1.85rem;
    }
    .wv-input-valid::-webkit-calendar-picker-indicator {
        width: 0.85rem; height: 0.85rem; margin: 0 0 0 0.1rem; padding: 0; cursor: pointer; opacity: 0.7;
    }
    .wv-input-valid.proposal-start { border-color: #0d9488; color: #0f766e; background: #f0fdfa; }
    .wv-input-valid.proposal-end { border-color: #4f46e5; color: #3730a3; background: #eef2ff; }
    .dark .wv-input-valid { background: rgba(37,173,159,.15); border-color: #2dd4bf; color: #5eead4; }
    .dark .wv-input-valid.proposal-start { border-color: #2dd4bf; color: #99f6e4; background: rgba(13,148,136,.2); }
    .dark .wv-input-valid.proposal-end { border-color: #818cf8; color: #c7d2fe; background: rgba(79,70,229,.2); }
    .wv-input-break {
        width: 3.5rem; max-width: 3.5rem; flex: 0 0 3.5rem; box-sizing: border-box;
        border-radius: 0.45rem; border: 1.5px solid #fdba74;
        background: #fff7ed; padding: 0.28rem 0.3rem; font-size: 13.5px; font-weight: 700; color: #c2410c; min-height: 1.85rem;
    }
    .dark .wv-input-break { background: rgba(194,65,12,.15); border-color: #fb923c; color: #fed7aa; }
    .wv-break-edit {
        display: inline-flex; align-items: center; gap: 0.25rem; white-space: nowrap;
        max-width: 100%; position: relative; z-index: 0;
    }
    .wv-break-unit { font-size: 12px; color: #94a3b8; font-weight: 600; flex-shrink: 0; }
    .wv-break-total { font-size: 11px; color: #c2410c; font-weight: 600; }
    .wv-dur-sub { font-size: 11px; color: #94a3b8; }
    .wv-inc-mini { color: #e11d48; font-weight: 800; font-size: 13px; }

    .wv-btn-primary, .wv-btn-secondary, .wv-btn-ghost {
        border-radius: 0.5rem; padding: 0.4rem 0.75rem; font-size: 13px; font-weight: 700; line-height: 1.2; min-height: 2rem;
    }
    .wv-btn-primary { background: #25AD9F; color: #fff; }
    .wv-btn-primary:disabled { opacity: 0.45; cursor: not-allowed; }
    .wv-btn-secondary { background: #224D5F; color: #fff; }
    .wv-btn-ghost { background: transparent; color: #64748b; border: 1px solid #e2e8f0; }
    .dark .wv-btn-ghost { border-color: #475569; color: #94a3b8; }

    .wv-details { display: inline-flex; align-items: center; gap: 0.25rem; }
    .wv-icon-btn {
        position: relative; display: inline-flex; align-items: center; justify-content: center;
        width: 1.7rem; height: 1.7rem; border-radius: 0.4rem; border: 0; cursor: pointer;
        color: #64748b; background: transparent;
    }
    .wv-icon-btn:hover { background: #f1f5f9; }
    .dark .wv-icon-btn:hover { background: #334155; }
    .wv-inc-btn.wv-inc-warn { color: #ea580c; }
    .wv-inc-btn.wv-inc-danger { color: #e11d48; }
    .wv-icon-badge {
        position: absolute; top: -0.2rem; right: -0.25rem;
        min-width: 0.9rem; height: 0.9rem; border-radius: 9999px;
        background: #e11d48; color: #fff; font-size: 8px; font-weight: 800;
        display: inline-flex; align-items: center; justify-content: center; padding: 0 0.15rem;
    }

    .wv-popover {
        position: fixed; z-index: 60; max-width: 18rem;
        background: #fff; border: 1px solid #e2e8f0; border-radius: 0.75rem;
        box-shadow: 0 12px 28px -12px rgba(15,23,42,.35); padding: 0.65rem 0.75rem;
    }
    .dark .wv-popover { background: #1e293b; border-color: #334155; }
    .wv-popover-title { font-size: 12px; font-weight: 700; color: #0f172a; }
    .dark .wv-popover-title { color: #f8fafc; }
    .wv-popover-body { margin-top: 0.25rem; font-size: 11px; color: #475569; }
    .dark .wv-popover-body { color: #cbd5e1; }
    .wv-popover-more { margin-top: 0.4rem; font-size: 11px; font-weight: 700; color: #25AD9F; background: none; border: 0; cursor: pointer; }

    .wv-dialog { border: 0; padding: 0; background: transparent; max-width: 26rem; width: calc(100vw - 2rem); }
    .wv-bulk-dialog { max-width: 32rem; }
    .wv-bulk-row {
        display: flex; align-items: flex-start; gap: 0.5rem;
        border-radius: 0.5rem; padding: 0.4rem 0.5rem;
        background: #f8fafc; font-size: 12px;
    }
    .dark .wv-bulk-row { background: rgba(15,23,42,.35); }
    .wv-bulk-row .wv-bulk-meta { min-width: 0; flex: 1; }
    .wv-bulk-row .wv-bulk-name { font-weight: 700; color: #0f172a; }
    .dark .wv-bulk-row .wv-bulk-name { color: #f1f5f9; }
    .wv-bulk-badge {
        display: inline-flex; border-radius: 999px; padding: 0.1rem 0.4rem;
        font-size: 9px; font-weight: 700; background: #fff7ed; color: #c2410c;
    }
    .dark .wv-bulk-badge { background: rgba(154,52,18,.25); color: #fdba74; }
    .wv-dialog::backdrop { background: rgba(15,23,42,.45); }
    .wv-dialog-card {
        border-radius: 1rem; background: #fff; box-shadow: 0 20px 40px -20px rgba(15,23,42,.5);
        overflow: hidden; border: 1px solid #e2e8f0;
    }
    .dark .wv-dialog-card { background: #1e293b; border-color: #334155; }
    .wv-dialog-head {
        display: flex; align-items: flex-start; justify-content: space-between; gap: 0.75rem;
        padding: 0.75rem 0.9rem 0.45rem; border-bottom: 1px solid #f1f5f9;
    }
    .dark .wv-dialog-head { border-bottom-color: #334155; }
    .wv-dialog-title { font-size: 0.95rem; font-weight: 700; color: #0f172a; }
    .dark .wv-dialog-title { color: #f8fafc; }
    .wv-dialog-sub { margin-top: 0.15rem; font-size: 11px; color: #64748b; }
    .wv-dialog-close { border: 0; background: transparent; font-size: 1.25rem; color: #64748b; cursor: pointer; }
    .wv-dialog-body { padding: 0.75rem 0.9rem; font-size: 13px; color: #334155; }
    .dark .wv-dialog-body { color: #cbd5e1; }
    .wv-dialog-foot {
        display: flex; align-items: center; justify-content: flex-end; gap: 0.5rem;
        padding: 0.55rem 0.9rem 0.75rem; border-top: 1px solid #f1f5f9;
    }
    .dark .wv-dialog-foot { border-top-color: #334155; }
    .wv-dialog-link { margin-right: auto; font-size: 12px; font-weight: 700; color: #25AD9F; text-decoration: none; }
    .wv-inc-row { display: flex; gap: 0.5rem; align-items: flex-start; padding: 0.4rem 0; border-bottom: 1px solid #f1f5f9; font-size: 12px; }
    .dark .wv-inc-row { border-bottom-color: #334155; }
    .wv-inc-row:last-child { border-bottom: 0; }
    .wv-inc-dot { margin-top: 0.3rem; width: 0.4rem; height: 0.4rem; border-radius: 9999px; flex-shrink: 0; background: #f97316; }
    .wv-inc-dot.is-danger { background: #ef4444; }
    .wv-inc-block-tag {
        display: inline-block; margin-top: 0.15rem; font-size: 9px; font-weight: 800;
        text-transform: uppercase; color: #b91c1c; background: #fee2e2; border-radius: 9999px; padding: 0.1rem 0.35rem;
    }
    .dark .wv-inc-block-tag { background: rgba(244,63,94,0.25); color: #fda4af; }

    .wv-scroll { -webkit-overflow-scrolling: touch; }
    details > summary { list-style: none; cursor: pointer; }
    details > summary::-webkit-details-marker { display: none; }

    /* Calendario semanal / rango */
    .tc-week-wrap { position: relative; display: inline-flex; align-items: center; gap: 0.25rem; }
    .tc-week-trigger {
        display: inline-flex; align-items: center; gap: 0.35rem;
        border-radius: 0.5rem; padding: 0.25rem 0.45rem; font-size: 13.5px; font-weight: 700;
        color: #224D5F; background: transparent; border: 0; cursor: pointer;
    }
    .dark .tc-week-trigger { color: #e2e8f0; }
    .tc-week-trigger:hover, .tc-week-trigger[aria-expanded="true"] { background: #f1f5f9; }
    .dark .tc-week-trigger:hover, .dark .tc-week-trigger[aria-expanded="true"] { background: #334155; }
    .tc-cal-pop {
        position: absolute; z-index: 70; top: calc(100% + 0.35rem); left: 0;
        width: 18.5rem; background: #fff; border: 1px solid #e2e8f0; border-radius: 0.85rem;
        box-shadow: 0 16px 40px -16px rgba(15,23,42,.4); padding: 0.75rem; display: none;
    }
    .dark .tc-cal-pop { background: #1e293b; border-color: #334155; }
    .tc-cal-pop.is-open { display: block; }
    .tc-cal-nav { display: flex; align-items: center; justify-content: space-between; margin-bottom: 0.5rem; }
    .tc-cal-nav strong { font-size: 13px; text-transform: capitalize; }
    .tc-cal-grid { display: grid; grid-template-columns: 2rem repeat(7, 1fr); gap: 0.15rem; font-size: 11px; text-align: center; }
    .tc-cal-grid .hd { color: #94a3b8; font-weight: 600; padding: 0.2rem 0; }
    .tc-cal-week { font-size: 10px; color: #64748b; font-weight: 700; display: flex; align-items: center; justify-content: center; }
    .tc-cal-day {
        border: 0; background: transparent; border-radius: 0.4rem; padding: 0.35rem 0; cursor: pointer;
        font-size: 12px; font-weight: 600; color: #334155;
    }
    .dark .tc-cal-day { color: #e2e8f0; }
    .tc-cal-day:hover { background: #f1f5f9; }
    .dark .tc-cal-day:hover { background: #334155; }
    .tc-cal-day.is-muted { color: #cbd5e1; font-weight: 500; }
    .dark .tc-cal-day.is-muted { color: #64748b; }
    .tc-cal-day.is-in-week { background: #dbeafe; color: #1e40af; }
    .dark .tc-cal-day.is-in-week { background: rgba(37,99,235,.3); color: #bfdbfe; }
    .tc-cal-day.is-selected { background: #2563eb; color: #fff; }
    .tc-cal-day.is-range { background: #e0f2fe; }
    .dark .tc-cal-day.is-range { background: rgba(14,165,233,.25); }
    .tc-cal-day.is-range-start, .tc-cal-day.is-range-end { background: #0284c7; color: #fff; }
</style>
