'use strict';

/**
 * Min Ekonomi — Delad modal och resultatbanner för omkörning av kategoriseringsregler
 * Används från både /admin (Inställningar → Kategoriseringsregler) och /transactions.
 */
window.MinEkonomiRecategorizeModal = (() => {
  let rootEl = null;
  let busy = false;
  let keyHandler = null;

  function esc(val) {
    return window.MinEkonomiApp.escapeHtml(val);
  }

  function close() {
    if (busy) return;
    if (keyHandler) {
      document.removeEventListener('keydown', keyHandler);
      keyHandler = null;
    }
    if (rootEl) {
      rootEl.remove();
      rootEl = null;
    }
  }

  function renderResultBanner(result, dismissBtnId) {
    if (!result) return '';
    return `
      <div class="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-xs text-emerald-950">
        <div class="flex items-start justify-between gap-3">
          <div>
            <div class="text-sm font-semibold text-emerald-900">Regelomkörning slutförd</div>
            <p class="mt-1 tabular-nums text-emerald-900">
              Skannade: <strong>${result.scanned_count ?? 0}</strong> ·
              Uppdaterade av regel: <strong>${result.updated_by_rule_count ?? 0}</strong> ·
              Flaggade för granskning: <strong>${result.flagged_always_review_count ?? 0}</strong> ·
              Nollställda (saknade regel): <strong>${result.reset_unmatched_count ?? 0}</strong> ·
              AI-kategoriserade: <strong>${result.ai_categorized_count ?? 0}</strong> ·
              Skyddade (manuell/split): <strong>${result.skipped_locked_or_split_count ?? 0}</strong>
            </p>
            ${result.ai_skipped ? '<p class="mt-1 text-amber-800">Obs: AI-kategorisering hoppades över eftersom MindStudio API inte är konfigurerat.</p>' : ''}
            ${result.ai_error ? `<p class="mt-1 text-rose-700 font-medium">AI-fel: ${esc(result.ai_error)}</p>` : ''}
          </div>
          ${dismissBtnId ? `<button type="button" id="${esc(dismissBtnId)}" class="rounded px-2 py-1 text-xs font-medium text-emerald-800 hover:bg-emerald-100">Stäng</button>` : ''}
        </div>
      </div>
    `;
  }

  function open(opts = {}) {
    close();

    const accounts = Array.isArray(opts.accounts) ? opts.accounts : [];
    const defaults = opts.defaultFilters || {};
    const onComplete = typeof opts.onComplete === 'function' ? opts.onComplete : null;

    rootEl = document.createElement('div');
    rootEl.id = 'recategorize-modal-root';
    rootEl.className = 'fixed inset-0 z-50 flex items-center justify-center bg-slate-900/40 p-4';
    rootEl.innerHTML = `
      <div class="w-full max-w-lg rounded-xl border border-slate-200 bg-white p-6 shadow-xl">
        <div class="flex items-start justify-between gap-3">
          <div>
            <h3 class="text-base font-semibold text-slate-900">Kör om kategoriseringsregler på transaktioner</h3>
            <p class="mt-1 text-xs text-slate-500">Utvärderar familjens aktiva regler i prioritetsordning mot befintliga transaktioner.</p>
          </div>
          <button type="button" id="recat-close-x" class="rounded p-1 text-slate-400 hover:bg-slate-100 hover:text-slate-700" aria-label="Stäng">✕</button>
        </div>

        <div class="mt-4 space-y-4">
          <div class="rounded-lg border border-slate-200 bg-slate-50 p-3 text-xs text-slate-700 space-y-2">
            <p>
              <strong>Standardomfattning:</strong> Körs på alla ej manuellt godkända transaktioner
              (<span class="font-medium">Regel</span>, <span class="font-medium">AI-förslag</span> och <span class="font-medium">Okategoriserad</span>).
              Splittade transaktioner och interna överföringar skyddas alltid.
            </p>
            <label class="flex items-start gap-2 font-medium text-slate-800 cursor-pointer pt-1">
              <input type="checkbox" id="recat-include-manual" class="mt-0.5 rounded border-slate-300 text-amber-600 focus:ring-amber-500">
              <span>Inkludera även manuellt godkända (<code>VERIFIED</code> / <code>MANUAL</code>)</span>
            </label>
            <p id="recat-manual-warning" class="hidden rounded border border-amber-200 bg-amber-50 px-2.5 py-1.5 text-[11px] text-amber-900">
              Varning: Manuella kategorier som matchar en aktiv regel skrivs över, och manuella poster utan regelträff återställs till granskningskön. Splittade transaktioner är fortfarande skyddade.
            </p>
          </div>

          <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
            <div>
              <label for="recat-account-id" class="block text-xs font-medium text-slate-600">Konto (valfritt)</label>
              <select id="recat-account-id" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm text-slate-900 focus:border-teal-600 focus:outline-none">
                <option value="">Alla konton</option>
                ${accounts.map((a) => `
                  <option value="${a.id}" ${String(defaults.account_id || '') === String(a.id) ? 'selected' : ''}>
                    ${esc(a.display_name)}${a.account_number_masked ? ` (${esc(a.account_number_masked)})` : ''}
                  </option>
                `).join('')}
              </select>
            </div>
            <div>
              <label for="recat-date-from" class="block text-xs font-medium text-slate-600">Från datum</label>
              <input type="date" id="recat-date-from" value="${esc(defaults.date_from || '')}" title="T.ex. 2026-01-01"
                class="mt-1 w-full rounded-lg border border-slate-300 px-2.5 py-1.5 text-sm tabular-nums text-slate-900 focus:border-teal-600 focus:outline-none">
            </div>
            <div>
              <label for="recat-date-to" class="block text-xs font-medium text-slate-600">Till datum</label>
              <input type="date" id="recat-date-to" value="${esc(defaults.date_to || '')}"
                class="mt-1 w-full rounded-lg border border-slate-300 px-2.5 py-1.5 text-sm tabular-nums text-slate-900 focus:border-teal-600 focus:outline-none">
            </div>
          </div>

          <div class="rounded-lg border border-slate-200 bg-white p-3">
            <label class="flex items-start gap-2.5 text-xs font-medium text-slate-800 cursor-pointer">
              <input type="checkbox" id="recat-run-ai" class="mt-0.5 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500">
              <span class="flex-1">
                <span>Kör även AI-kategorisering på rader som saknar regelträff</span>
                <span id="recat-ai-cost-badge" class="ml-1.5 inline-flex items-center rounded-full border border-emerald-200 bg-emerald-50 px-2 py-0.5 text-[10px] font-semibold text-emerald-800">
                  0 kr AI-kostnad när avbockad
                </span>
              </span>
            </label>
          </div>

          <div id="recat-preview-box" class="hidden rounded-lg border border-teal-200 bg-teal-50/70 p-3 text-xs text-teal-950"></div>
        </div>

        <div class="mt-5 flex flex-wrap items-center justify-end gap-2 border-t border-slate-100 pt-4">
          <button type="button" id="recat-cancel-btn"
            class="rounded-lg border border-slate-300 bg-white px-3.5 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50">
            Avbryt
          </button>
          <button type="button" id="recat-dryrun-btn"
            class="rounded-lg border border-teal-300 bg-teal-50 px-3.5 py-2 text-xs font-semibold text-teal-800 hover:bg-teal-100">
            Förhandsgranska (Dry-run)
          </button>
          <button type="button" id="recat-execute-btn"
            class="rounded-lg bg-teal-700 px-4 py-2 text-xs font-semibold text-white hover:bg-teal-800">
            Kör om regler nu
          </button>
        </div>
      </div>
    `;

    document.body.appendChild(rootEl);

    const includeManualEl = rootEl.querySelector('#recat-include-manual');
    const manualWarnEl = rootEl.querySelector('#recat-manual-warning');
    const runAiEl = rootEl.querySelector('#recat-run-ai');
    const aiBadgeEl = rootEl.querySelector('#recat-ai-cost-badge');
    const previewBoxEl = rootEl.querySelector('#recat-preview-box');
    const dryRunBtn = rootEl.querySelector('#recat-dryrun-btn');
    const execBtn = rootEl.querySelector('#recat-execute-btn');
    const cancelBtn = rootEl.querySelector('#recat-cancel-btn');

    includeManualEl?.addEventListener('change', () => {
      manualWarnEl?.classList.toggle('hidden', !includeManualEl.checked);
    });

    runAiEl?.addEventListener('change', () => {
      if (!aiBadgeEl) return;
      if (runAiEl.checked) {
        aiBadgeEl.textContent = 'Använder MindStudio AI-tokens';
        aiBadgeEl.className = 'ml-1.5 inline-flex items-center rounded-full border border-indigo-200 bg-indigo-50 px-2 py-0.5 text-[10px] font-semibold text-indigo-700';
      } else {
        aiBadgeEl.textContent = '0 kr AI-kostnad när avbockad';
        aiBadgeEl.className = 'ml-1.5 inline-flex items-center rounded-full border border-emerald-200 bg-emerald-50 px-2 py-0.5 text-[10px] font-semibold text-emerald-800';
      }
    });

    function buildPayload(dryRun) {
      const accVal = rootEl.querySelector('#recat-account-id')?.value || '';
      const fromVal = rootEl.querySelector('#recat-date-from')?.value || '';
      const toVal = rootEl.querySelector('#recat-date-to')?.value || '';
      return {
        include_manual: Boolean(includeManualEl?.checked),
        account_id: accVal ? Number(accVal) : null,
        date_from: fromVal || null,
        date_to: toVal || null,
        run_ai: Boolean(runAiEl?.checked),
        dry_run: Boolean(dryRun),
      };
    }

    function setBusyState(isBusy, label) {
      busy = isBusy;
      [dryRunBtn, execBtn, cancelBtn].forEach((b) => {
        if (b) b.disabled = isBusy;
      });
      if (execBtn) {
        execBtn.textContent = isBusy && label === 'exec' ? 'Kör om…' : 'Kör om regler nu';
      }
      if (dryRunBtn) {
        dryRunBtn.textContent = isBusy && label === 'dry' ? 'Beräknar…' : 'Förhandsgranska (Dry-run)';
      }
    }

    async function run(dryRun) {
      setBusyState(true, dryRun ? 'dry' : 'exec');
      try {
        const res = await window.MinEkonomiApp.apiFetch('/api/transactions/recategorize.php', {
          method: 'POST',
          body: buildPayload(dryRun),
        });
        const d = res.data || {};
        if (dryRun) {
          if (previewBoxEl) {
            previewBoxEl.classList.remove('hidden');
            previewBoxEl.innerHTML = `
              <div class="font-semibold text-teal-900">Förhandsgranskning (inga ändringar sparade)</div>
              <div class="mt-1.5 grid grid-cols-2 gap-x-4 gap-y-1 tabular-nums">
                <span>Skannade transaktioner: <strong>${d.scanned_count ?? 0}</strong></span>
                <span>Skulle uppdateras av regel: <strong>${d.updated_by_rule_count ?? 0}</strong></span>
                <span>Flaggas för granskning: <strong>${d.flagged_always_review_count ?? 0}</strong></span>
                <span>Nollställs (saknar regel): <strong>${d.reset_unmatched_count ?? 0}</strong></span>
                <span>Skyddade (manuell/split): <strong>${d.skipped_locked_or_split_count ?? 0}</strong></span>
                ${runAiEl?.checked ? `<span>Kandidater för AI: <strong>${d.ai_candidates_count ?? 0}</strong></span>` : ''}
              </div>
            `;
          }
          setBusyState(false);
          return;
        }

        setBusyState(false);
        close();
        window.MinEkonomiApp.toast(
          `Regelomkörning klar: ${d.updated_by_rule_count ?? 0} uppdaterade, ${d.reset_unmatched_count ?? 0} nollställda, ${d.ai_categorized_count ?? 0} via AI.`,
          'success'
        );
        if (onComplete) {
          onComplete(d);
        }
      } catch (err) {
        setBusyState(false);
        window.MinEkonomiApp.toast(err.message || 'Kunde inte köra om regler.', 'error');
      }
    }

    dryRunBtn?.addEventListener('click', () => run(true));
    execBtn?.addEventListener('click', () => run(false));
    cancelBtn?.addEventListener('click', close);
    rootEl.querySelector('#recat-close-x')?.addEventListener('click', close);
    rootEl.addEventListener('click', (e) => {
      if (e.target === rootEl) close();
    });

    keyHandler = (e) => {
      if (e.key === 'Escape') close();
    };
    document.addEventListener('keydown', keyHandler);
  }

  return { open, close, renderResultBanner };
})();
