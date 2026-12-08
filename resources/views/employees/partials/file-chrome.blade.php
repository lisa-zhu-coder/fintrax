<style>
    :is(#employee-file, :is(#employee-edit, #employee-create)) {
        --ef-brand: #25AD9F;
        --ef-ink: #14685e;
        --ef-petrol: #224D5F;
        --ef-muted: #5c7080;
        --ef-line: #d3dee6;
        --ef-header: #e5f4f2;
        --ef-field: #f3f6f8;
        --ef-card: #ffffff;
    }
    .dark :is(#employee-file, :is(#employee-edit, #employee-create)) {
        --ef-ink: #b7f0e8;
        --ef-petrol: #e7eef2;
        --ef-muted: #9aafbc;
        --ef-line: #3a4e5c;
        --ef-header: rgba(37, 173, 159, 0.16);
        --ef-field: #152028;
        --ef-card: #1e2933;
    }
    :is(#employee-file, :is(#employee-edit, #employee-create)) .ef-hero,
    :is(#employee-file, :is(#employee-edit, #employee-create)) .ef-card {
        background: var(--ef-card);
        border: 1px solid var(--ef-line);
        border-radius: 16px;
        box-shadow: 0 1px 2px rgba(34, 77, 95, 0.05), 0 10px 28px rgba(34, 77, 95, 0.045);
    }
    :is(#employee-file, :is(#employee-edit, #employee-create)) .ef-hero {
        background:
            linear-gradient(180deg, rgba(37, 173, 159, 0.1), rgba(37, 173, 159, 0) 68%),
            var(--ef-card);
    }
    .dark :is(#employee-file, :is(#employee-edit, #employee-create)) .ef-hero,
    .dark :is(#employee-file, :is(#employee-edit, #employee-create)) .ef-card {
        box-shadow: none;
    }
    .dark :is(#employee-file, :is(#employee-edit, #employee-create)) .ef-hero {
        background:
            linear-gradient(180deg, rgba(37, 173, 159, 0.16), rgba(37, 173, 159, 0) 70%),
            var(--ef-card);
    }
    :is(#employee-file, :is(#employee-edit, #employee-create)) .ef-pad {
        padding: 1rem 1.05rem 1.1rem;
    }
    @media (min-width: 640px) {
        :is(#employee-file, :is(#employee-edit, #employee-create)) .ef-pad {
            padding: 1.15rem 1.25rem 1.25rem;
        }
    }
    :is(#employee-file, :is(#employee-edit, #employee-create)) .ef-tabs {
        display: flex;
        gap: 0.25rem;
        overflow-x: auto;
        padding: 0.25rem;
        border: 1px solid var(--ef-line);
        border-radius: 14px;
        background: #e6eef2;
    }
    .dark :is(#employee-file, :is(#employee-edit, #employee-create)) .ef-tabs {
        background: #172229;
    }
    :is(#employee-file, :is(#employee-edit, #employee-create)) .ef-tab {
        flex: 0 0 auto;
        border: 1px solid transparent;
        border-radius: 10px;
        background: transparent;
        padding: 0.4rem 0.75rem;
        color: var(--ef-muted);
        font-size: 0.875rem;
        font-weight: 650;
        line-height: 1.25;
        white-space: nowrap;
    }
    :is(#employee-file, :is(#employee-edit, #employee-create)) .ef-tab:hover {
        background: rgba(255, 255, 255, 0.72);
        color: var(--ef-petrol);
    }
    .dark :is(#employee-file, :is(#employee-edit, #employee-create)) .ef-tab:hover {
        background: rgba(255, 255, 255, 0.05);
        color: #d5e4ea;
    }
    :is(#employee-file, :is(#employee-edit, #employee-create)) .ef-tab:focus-visible {
        outline: none;
        box-shadow: inset 0 0 0 2px var(--ef-brand);
    }
    :is(#employee-file, :is(#employee-edit, #employee-create)) .ef-tab[aria-selected="true"] {
        background: #dff4f1;
        border-color: #b7e4de;
        color: var(--ef-ink);
        box-shadow: inset 0 -2px 0 var(--ef-brand);
    }
    .dark :is(#employee-file, :is(#employee-edit, #employee-create)) .ef-tab[aria-selected="true"] {
        background: rgba(37, 173, 159, 0.18);
        border-color: rgba(37, 173, 159, 0.45);
        color: #d7fff8;
    }
    :is(#employee-file, :is(#employee-edit, #employee-create)) .ef-tab[aria-selected="true"]:focus-visible {
        box-shadow: inset 0 -2px 0 var(--ef-brand), inset 0 0 0 2px var(--ef-ink);
    }
    :is(#employee-file, :is(#employee-edit, #employee-create)) .ef-section-row {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        justify-content: space-between;
        gap: 0.5rem 0.75rem;
    }
    :is(#employee-file, :is(#employee-edit, #employee-create)) .ef-section-head {
        display: inline-flex;
        align-items: center;
        gap: 0.4rem;
        min-height: 1.65rem;
        margin: 0 0 0.7rem;
        padding: 0.15rem 0.6rem 0.15rem 0.35rem;
        border-radius: 8px;
        background: var(--ef-header);
        color: var(--ef-petrol);
    }
    :is(#employee-file, :is(#employee-edit, #employee-create)) .ef-section-row .ef-section-head,
    :is(#employee-file, :is(#employee-edit, #employee-create)) .ef-group .ef-section-head {
        margin-bottom: 0;
    }
    :is(#employee-file, :is(#employee-edit, #employee-create)) .ef-section-title {
        margin: 0;
        font-size: 12px;
        font-weight: 680;
        letter-spacing: 0.01em;
        line-height: 1.2;
    }
    :is(#employee-file, :is(#employee-edit, #employee-create)) .ef-section-mark {
        display: inline-flex;
        width: 1.15rem;
        height: 1.15rem;
        align-items: center;
        justify-content: center;
        color: #1a8f84;
    }
    .dark :is(#employee-file, :is(#employee-edit, #employee-create)) .ef-section-mark {
        color: #7ddecf;
    }
    :is(#employee-file, :is(#employee-edit, #employee-create)) .ef-section-mark svg {
        width: 14px;
        height: 14px;
    }
    :is(#employee-file, :is(#employee-edit, #employee-create)) .ef-group {
        margin-top: 0.9rem;
    }
    :is(#employee-edit, #employee-create) #labor-contract-block {
        grid-column: 1 / -1;
    }
    :is(#employee-file, :is(#employee-edit, #employee-create)) .ef-fields {
        display: grid;
        grid-template-columns: 1fr;
        gap: 0.7rem 1.75rem;
        align-items: start;
    }
    @media (min-width: 640px) {
        :is(#employee-file, :is(#employee-edit, #employee-create)) .ef-fields {
            grid-template-columns: 1fr 1fr;
        }
        :is(#employee-file, :is(#employee-edit, #employee-create)) .ef-fields-3 {
            grid-template-columns: 1fr 1fr 1fr;
        }
    }
    :is(#employee-file, :is(#employee-edit, #employee-create)) .ef-fields > .sm\:col-span-2,
    :is(#employee-file, :is(#employee-edit, #employee-create)) .ef-fields > .ef-span {
        grid-column: 1 / -1;
    }
    :is(#employee-file, :is(#employee-edit, #employee-create)) .ef-fields dt,
    :is(#employee-file, :is(#employee-edit, #employee-create)) .ef-label {
        display: block;
        margin-bottom: 0.28rem;
        color: var(--ef-muted);
        font-size: 11px;
        font-weight: 650;
        line-height: 1.3;
    }
    :is(#employee-file, :is(#employee-edit, #employee-create)) .ef-fields dd {
        margin-top: 0.05rem;
        color: var(--ef-petrol);
        font-size: 0.875rem;
        line-height: 1.4;
    }
    :is(#employee-edit, #employee-create) input:not([type="checkbox"]):not([type="radio"]):not([type="hidden"]):not([type="file"]),
    :is(#employee-edit, #employee-create) select,
    :is(#employee-edit, #employee-create) textarea {
        display: block;
        width: 100%;
        margin-top: 0;
        border: 1px solid #c5d2db;
        border-radius: 11px;
        background: var(--ef-field);
        padding: 0.48rem 0.72rem;
        color: var(--ef-petrol);
        font-size: 0.875rem;
        line-height: 1.35;
        outline: none;
        box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.45);
    }
    .dark :is(#employee-edit, #employee-create) input:not([type="checkbox"]):not([type="radio"]):not([type="hidden"]):not([type="file"]),
    .dark :is(#employee-edit, #employee-create) select,
    .dark :is(#employee-edit, #employee-create) textarea {
        border-color: #3d5160;
        box-shadow: none;
    }
    :is(#employee-edit, #employee-create) input:not([type="checkbox"]):not([type="radio"]):not([type="hidden"]):not([type="file"]):hover,
    :is(#employee-edit, #employee-create) select:hover,
    :is(#employee-edit, #employee-create) textarea:hover {
        border-color: #9eb1be;
    }
    :is(#employee-edit, #employee-create) input:not([type="checkbox"]):not([type="radio"]):not([type="hidden"]):not([type="file"]):focus,
    :is(#employee-edit, #employee-create) select:focus,
    :is(#employee-edit, #employee-create) textarea:focus {
        border-color: var(--ef-brand);
        background: #ffffff;
        box-shadow: 0 0 0 3px rgba(37, 173, 159, 0.18);
    }
    .dark :is(#employee-edit, #employee-create) input:not([type="checkbox"]):not([type="radio"]):not([type="hidden"]):not([type="file"]):focus,
    .dark :is(#employee-edit, #employee-create) select:focus,
    .dark :is(#employee-edit, #employee-create) textarea:focus {
        background: #101920;
        box-shadow: 0 0 0 3px rgba(37, 173, 159, 0.28);
    }
    :is(#employee-edit, #employee-create) input:disabled,
    :is(#employee-edit, #employee-create) select:disabled,
    :is(#employee-edit, #employee-create) textarea:disabled {
        border-color: #d5dee4;
        background: #e7edf0;
        color: #7b8c98;
        cursor: not-allowed;
        box-shadow: none;
    }
    .dark :is(#employee-edit, #employee-create) input:disabled,
    .dark :is(#employee-edit, #employee-create) select:disabled,
    .dark :is(#employee-edit, #employee-create) textarea:disabled {
        border-color: #334654;
        background: #24313b;
        color: #8aa0ae;
    }
    :is(#employee-file, :is(#employee-edit, #employee-create)) .ef-help {
        margin-top: 0.35rem;
        color: var(--ef-muted);
        font-size: 12px;
        line-height: 1.4;
    }
    :is(#employee-file, :is(#employee-edit, #employee-create)) .ef-error {
        display: block;
        margin-top: 0.28rem;
        color: #be123c;
        font-size: 12px;
        line-height: 1.35;
    }
    .dark :is(#employee-file, :is(#employee-edit, #employee-create)) .ef-error {
        color: #fda4af;
    }
    :is(#employee-file, :is(#employee-edit, #employee-create)) .ef-alert {
        margin-bottom: 0.85rem;
        border: 1px solid #fecdd3;
        border-radius: 12px;
        background: #fff1f2;
        padding: 0.65rem 0.75rem;
        color: #9f1239;
        font-size: 0.875rem;
    }
    .dark :is(#employee-file, :is(#employee-edit, #employee-create)) .ef-alert {
        border-color: rgba(251, 113, 133, 0.35);
        background: rgba(136, 19, 55, 0.35);
        color: #fecdd3;
    }
    :is(#employee-file, :is(#employee-edit, #employee-create)) .ef-shortcut:not(.hidden):not([hidden]) {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        justify-content: space-between;
        gap: 0.45rem 1rem;
        border: 1px solid var(--ef-line);
        border-radius: 12px;
        background: var(--ef-card);
        padding: 0.7rem 0.9rem;
    }
    :is(#employee-file, :is(#employee-edit, #employee-create)) .ef-shortcut p {
        margin: 0;
        color: var(--ef-muted);
        font-size: 0.875rem;
    }
    :is(#employee-file, :is(#employee-edit, #employee-create)) a:focus-visible,
    :is(#employee-file, :is(#employee-edit, #employee-create)) button:focus-visible {
        outline: 2px solid var(--ef-brand);
        outline-offset: 2px;
    }
    :is(#employee-file, :is(#employee-edit, #employee-create)) .ef-tab:focus-visible {
        outline: none;
    }

    :is(#employee-edit, #employee-create) {
        --ef-line: #d5dfe6;
        --ef-field: #ffffff;
        --ef-field-line: #bccbd5;
        --ef-surface: #ffffff;
        --ef-rule: #e4ebf0;
        max-width: 940px;
        margin-inline: auto;
    }
    .dark :is(#employee-edit, #employee-create) {
        --ef-line: #33444f;
        --ef-field: #243240;
        --ef-field-line: #3d5160;
        --ef-surface: #1a242c;
        --ef-rule: #2c3b46;
    }
    :is(#employee-edit, #employee-create) .ef-hero {
        background: var(--ef-surface);
        box-shadow: 0 1px 2px rgba(34, 77, 95, 0.06);
    }
    :is(#employee-edit, #employee-create) .ef-card {
        background: var(--ef-surface);
        box-shadow: 0 1px 2px rgba(34, 77, 95, 0.06), 0 6px 18px rgba(34, 77, 95, 0.05);
    }
    .dark :is(#employee-edit, #employee-create) .ef-hero,
    .dark :is(#employee-edit, #employee-create) .ef-card {
        background: var(--ef-surface);
        box-shadow: none;
    }
    :is(#employee-edit, #employee-create) .ef-pad {
        padding: 1.35rem 1.5rem 1.5rem;
    }
    @media (max-width: 639px) {
        :is(#employee-edit, #employee-create) .ef-pad {
            padding: 1.1rem 1rem 1.2rem;
        }
    }
    :is(#employee-edit, #employee-create) .ef-tabs {
        gap: 0.35rem;
        padding: 0;
        border: 0;
        border-bottom: 1px solid var(--ef-line);
        border-radius: 0;
        background: transparent;
    }
    .dark :is(#employee-edit, #employee-create) .ef-tabs {
        background: transparent;
    }
    :is(#employee-edit, #employee-create) .ef-tab {
        margin-bottom: -1px;
        border: 1px solid transparent;
        border-bottom: 2px solid transparent;
        border-radius: 9px 9px 0 0;
        padding: 0.5rem 0.85rem;
        font-weight: 600;
    }
    :is(#employee-edit, #employee-create) .ef-tab:hover,
    .dark :is(#employee-edit, #employee-create) .ef-tab:hover {
        background: rgba(37, 173, 159, 0.06);
        color: var(--ef-petrol);
    }
    :is(#employee-edit, #employee-create) .ef-tab[aria-selected="true"] {
        background: #e8f6f4;
        border-color: transparent;
        border-bottom-color: var(--ef-brand);
        color: var(--ef-ink);
        box-shadow: none;
    }
    .dark :is(#employee-edit, #employee-create) .ef-tab[aria-selected="true"] {
        background: rgba(37, 173, 159, 0.14);
        border-color: transparent;
        border-bottom-color: var(--ef-brand);
        color: #c9f5ee;
    }
    :is(#employee-edit, #employee-create) .ef-tabs .ef-tab:focus-visible,
    .dark :is(#employee-edit, #employee-create) .ef-tabs .ef-tab:focus-visible {
        box-shadow: inset 0 0 0 2px var(--ef-brand);
    }
    :is(#employee-edit, #employee-create) .ef-title {
        margin: 0 0 1.1rem;
        color: var(--ef-petrol);
        font-size: 15px;
        font-weight: 650;
        letter-spacing: -0.005em;
        line-height: 1.3;
    }
    :is(#employee-edit, #employee-create) .ef-subtitle {
        margin: 0 0 0.8rem;
        color: var(--ef-petrol);
        font-size: 13.5px;
        font-weight: 640;
        line-height: 1.3;
    }
    :is(#employee-edit, #employee-create) .ef-section-row .ef-subtitle {
        margin-bottom: 0;
    }
    :is(#employee-edit, #employee-create) .ef-group {
        margin-top: 0.6rem;
        padding-top: 1.15rem;
        border-top: 1px solid var(--ef-rule);
    }
    :is(#employee-edit, #employee-create) .ef-fields {
        gap: 0.95rem 1.75rem;
    }
    :is(#employee-edit, #employee-create) .ef-label {
        margin-bottom: 0.35rem;
        color: var(--ef-muted);
        font-size: 12px;
        font-weight: 600;
    }
    :is(#employee-edit, #employee-create) .ef-value {
        margin: 0 0 0.75rem;
        color: var(--ef-petrol);
        font-size: 0.875rem;
    }
    :is(#employee-edit, #employee-create) input:not([type="checkbox"]):not([type="radio"]):not([type="hidden"]):not([type="file"]),
    :is(#employee-edit, #employee-create) select,
    :is(#employee-edit, #employee-create) textarea {
        min-height: 2.4rem;
        border-color: var(--ef-field-line);
        border-radius: 9px;
        background: var(--ef-field);
        box-shadow: 0 1px 1px rgba(34, 77, 95, 0.04);
    }
    .dark :is(#employee-edit, #employee-create) input:not([type="checkbox"]):not([type="radio"]):not([type="hidden"]):not([type="file"]),
    .dark :is(#employee-edit, #employee-create) select,
    .dark :is(#employee-edit, #employee-create) textarea {
        border-color: var(--ef-field-line);
        background: var(--ef-field);
        color: #e7eef2;
    }
    :is(#employee-edit, #employee-create) input:not([type="checkbox"]):not([type="radio"]):not([type="hidden"]):not([type="file"]):hover,
    :is(#employee-edit, #employee-create) select:hover,
    :is(#employee-edit, #employee-create) textarea:hover {
        border-color: #93a8b6;
    }
    .dark :is(#employee-edit, #employee-create) input:not([type="checkbox"]):not([type="radio"]):not([type="hidden"]):not([type="file"]):hover,
    .dark :is(#employee-edit, #employee-create) select:hover,
    .dark :is(#employee-edit, #employee-create) textarea:hover {
        border-color: #56707f;
    }
    .dark :is(#employee-edit, #employee-create) input:not([type="checkbox"]):not([type="radio"]):not([type="hidden"]):not([type="file"]):focus,
    .dark :is(#employee-edit, #employee-create) select:focus,
    .dark :is(#employee-edit, #employee-create) textarea:focus {
        border-color: var(--ef-brand);
        background: #1f2c38;
    }
    .dark :is(#employee-edit, #employee-create) input[type="date"]::-webkit-calendar-picker-indicator {
        filter: invert(0.8);
    }
    :is(#employee-edit, #employee-create) #employeeForm input:disabled,
    :is(#employee-edit, #employee-create) #employeeForm select:disabled,
    :is(#employee-edit, #employee-create) #employeeForm textarea:disabled {
        border-style: dashed;
        border-color: #cbd6de;
        background: #eef2f5;
        color: #7b8c98;
        box-shadow: none;
    }
    .dark :is(#employee-edit, #employee-create) #employeeForm input:disabled,
    .dark :is(#employee-edit, #employee-create) #employeeForm select:disabled,
    .dark :is(#employee-edit, #employee-create) #employeeForm textarea:disabled {
        border-color: #334654;
        background: #1c2730;
        color: #7f95a3;
    }
    :is(#employee-edit, #employee-create) input[type="checkbox"] {
        width: 1rem;
        height: 1rem;
        border-radius: 4px;
        border-color: var(--ef-field-line);
        accent-color: var(--ef-brand);
    }
    :is(#employee-edit, #employee-create) .ef-alert {
        margin-bottom: 0;
    }
    :is(#employee-edit, #employee-create) .ef-btn-primary,
    :is(#employee-edit, #employee-create) .ef-btn-secondary {
        display: inline-flex;
        align-items: center;
        min-height: 2.25rem;
        border-radius: 9px;
        padding: 0.45rem 0.95rem;
        font-size: 0.875rem;
        font-weight: 600;
        line-height: 1.2;
        white-space: nowrap;
    }
    :is(#employee-edit, #employee-create) .ef-btn-primary {
        border: 1px solid #1F8F84;
        background: var(--ef-brand);
        color: #ffffff;
        box-shadow: 0 1px 2px rgba(31, 143, 132, 0.25);
    }
    :is(#employee-edit, #employee-create) .ef-btn-primary:hover {
        background: #1F8F84;
    }
    :is(#employee-edit, #employee-create) .ef-btn-primary:disabled {
        cursor: wait;
        opacity: 0.6;
    }
    :is(#employee-edit, #employee-create) .ef-btn-secondary {
        border: 1px solid var(--ef-field-line);
        background: var(--ef-surface);
        color: var(--ef-petrol);
    }
    :is(#employee-edit, #employee-create) .ef-btn-secondary:hover {
        background: #f1f5f8;
    }
    .dark :is(#employee-edit, #employee-create) .ef-btn-secondary:hover {
        background: #24313b;
    }
    :is(#employee-edit, #employee-create) .ef-shortcut:not(.hidden):not([hidden]) {
        gap: 0.5rem 1.25rem;
        border-color: var(--ef-line);
        border-radius: 12px;
        background: var(--ef-surface);
        padding: 0.9rem 1.1rem;
    }
    :is(#employee-edit, #employee-create) .ef-shortcut p {
        font-size: 0.8125rem;
    }
    :is(#employee-edit, #employee-create) .ef-shortcut .ef-shortcut-title {
        margin-bottom: 0.15rem;
        color: var(--ef-petrol);
        font-size: 13.5px;
        font-weight: 640;
    }
    :is(#employee-edit, #employee-create) .ef-shortcut-link {
        color: #1F8F84;
        font-size: 0.875rem;
        font-weight: 600;
    }
    :is(#employee-edit, #employee-create) .ef-shortcut-link:hover {
        text-decoration: underline;
    }
    .dark :is(#employee-edit, #employee-create) .ef-shortcut-link {
        color: #7ddecf;
    }
    :is(#employee-edit, #employee-create) .ef-savebar:not([hidden]) {
        position: fixed;
        bottom: 0.75rem;
        z-index: 30;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 1rem;
        border: 1px solid var(--ef-line);
        border-radius: 12px;
        background: color-mix(in srgb, var(--ef-surface) 94%, transparent);
        padding: 0.55rem 0.65rem 0.55rem 1rem;
        box-shadow: 0 8px 24px rgba(34, 77, 95, 0.12);
        backdrop-filter: blur(6px);
    }
    .dark :is(#employee-edit, #employee-create) .ef-savebar:not([hidden]) {
        box-shadow: 0 8px 24px rgba(0, 0, 0, 0.35);
    }
    :is(#employee-edit, #employee-create) .ef-savebar-name {
        overflow: hidden;
        color: var(--ef-muted);
        font-size: 0.8125rem;
        font-weight: 600;
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    #employee-file {
        --ef-line: #d5dfe6;
        --ef-surface: #ffffff;
        --ef-card: #ffffff;
        --ef-rule: #e4ebf0;
        max-width: 940px;
        margin-inline: auto;
    }
    .dark #employee-file {
        --ef-line: #33444f;
        --ef-surface: #1a242c;
        --ef-card: #1a242c;
        --ef-rule: #2c3b46;
    }
    #employee-file .ef-hero {
        background: var(--ef-surface);
        box-shadow: 0 1px 2px rgba(34, 77, 95, 0.06);
    }
    #employee-file .ef-card {
        background: var(--ef-surface);
        box-shadow: 0 1px 2px rgba(34, 77, 95, 0.06), 0 6px 18px rgba(34, 77, 95, 0.05);
    }
    .dark #employee-file .ef-hero,
    .dark #employee-file .ef-card {
        background: var(--ef-surface);
        box-shadow: none;
    }
    #employee-file .ef-pad {
        padding: 1.35rem 1.5rem 1.5rem;
    }
    @media (max-width: 639px) {
        #employee-file .ef-pad {
            padding: 1.1rem 1rem 1.2rem;
        }
    }
    #employee-file .ef-tabs {
        gap: 0.35rem;
        padding: 0;
        border: 0;
        border-bottom: 1px solid var(--ef-line);
        border-radius: 0;
        background: transparent;
    }
    .dark #employee-file .ef-tabs {
        background: transparent;
    }
    #employee-file .ef-tab {
        margin-bottom: -1px;
        border: 1px solid transparent;
        border-bottom: 2px solid transparent;
        border-radius: 9px 9px 0 0;
        padding: 0.5rem 0.85rem;
        font-weight: 600;
    }
    #employee-file .ef-tab:hover,
    .dark #employee-file .ef-tab:hover {
        background: rgba(37, 173, 159, 0.06);
        color: var(--ef-petrol);
    }
    #employee-file .ef-tab[aria-selected="true"] {
        background: #e8f6f4;
        border-color: transparent;
        border-bottom-color: var(--ef-brand);
        color: var(--ef-ink);
        box-shadow: none;
    }
    .dark #employee-file .ef-tab[aria-selected="true"] {
        background: rgba(37, 173, 159, 0.14);
        border-color: transparent;
        border-bottom-color: var(--ef-brand);
        color: #c9f5ee;
    }
    #employee-file .ef-tabs .ef-tab:focus-visible,
    .dark #employee-file .ef-tabs .ef-tab:focus-visible {
        box-shadow: inset 0 0 0 2px var(--ef-brand);
    }
    #employee-file .ef-title {
        margin: 0 0 1.1rem;
        color: var(--ef-petrol);
        font-size: 15px;
        font-weight: 650;
        letter-spacing: -0.005em;
        line-height: 1.3;
    }
    #employee-file .ef-subtitle {
        margin: 0 0 0.8rem;
        color: var(--ef-petrol);
        font-size: 13.5px;
        font-weight: 640;
        line-height: 1.3;
    }
    #employee-file .ef-section-row {
        margin-bottom: 1.1rem;
    }
    #employee-file .ef-section-row .ef-title,
    #employee-file .ef-section-row .ef-subtitle {
        margin-bottom: 0;
    }
    #employee-file .ef-group {
        margin-top: 0.6rem;
        padding-top: 1.15rem;
        border-top: 1px solid var(--ef-rule);
    }
    #employee-file .employee-panel > section.ef-group:first-child {
        margin-top: 0;
        padding-top: 0;
        border-top: 0;
    }
    #employee-file .ef-fields {
        gap: 0.95rem 1.75rem;
    }
    #employee-file .ef-fields dt {
        margin-bottom: 0.35rem;
        font-size: 12px;
        font-weight: 600;
    }
    #employee-file .ef-fields dd {
        font-weight: 600;
    }
    #employee-file .ef-fields dd .text-slate-400,
    #employee-file .ef-fields dd .text-slate-500 {
        font-weight: 500;
    }
    #employee-file .ef-sep {
        border-color: var(--ef-rule);
    }
    #employee-file .divide-y > :not([hidden]) ~ :not([hidden]) {
        border-color: var(--ef-rule);
    }
    #employee-file .ef-btn-primary,
    #employee-file .ef-btn-secondary,
    #employee-file .ef-btn-danger {
        display: inline-flex;
        align-items: center;
        min-height: 2.25rem;
        border-radius: 9px;
        padding: 0.45rem 0.95rem;
        font-size: 0.875rem;
        font-weight: 600;
        line-height: 1.2;
        white-space: nowrap;
    }
    #employee-file .ef-btn-primary {
        border: 1px solid #1F8F84;
        background: var(--ef-brand);
        color: #ffffff;
        box-shadow: 0 1px 2px rgba(31, 143, 132, 0.25);
    }
    #employee-file .ef-btn-primary:hover {
        background: #1F8F84;
    }
    #employee-file .ef-btn-secondary {
        border: 1px solid #bccbd5;
        background: var(--ef-surface);
        color: var(--ef-petrol);
    }
    .dark #employee-file .ef-btn-secondary {
        border-color: #3d5160;
    }
    #employee-file .ef-btn-secondary:hover {
        background: #f1f5f8;
    }
    .dark #employee-file .ef-btn-secondary:hover {
        background: #24313b;
    }
    #employee-file .ef-btn-danger {
        border: 1px solid #fecdd3;
        background: var(--ef-surface);
        color: #be123c;
    }
    #employee-file .ef-btn-danger:hover {
        background: #fff1f2;
    }
    .dark #employee-file .ef-btn-danger {
        border-color: rgba(251, 113, 133, 0.35);
        color: #fda4af;
    }
    .dark #employee-file .ef-btn-danger:hover {
        background: rgba(136, 19, 55, 0.35);
    }
    #employee-file .ef-shortcut-link {
        color: #1F8F84;
        font-size: 0.875rem;
        font-weight: 600;
    }
    #employee-file .ef-shortcut-link:hover {
        text-decoration: underline;
    }
    .dark #employee-file .ef-shortcut-link {
        color: #7ddecf;
    }

    #employee-create .ef-alert {
        margin-bottom: 0.85rem;
    }
    #employee-create #hours-summary {
        border-radius: 0;
        background: transparent;
        padding: 0.75rem 0 0;
        color: var(--ef-petrol);
    }
    .dark #employee-create #hours-summary {
        background: transparent;
        color: var(--ef-petrol);
    }
</style>
