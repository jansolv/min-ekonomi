'use strict';

/**
 * Min Ekonomi — Budget & Helårsprognos (/budget)
 * 12-månaders matris med sticky kolumner, tangentbordsnavigering, budgetrevidering (v1/v2+),
 * jämförelse mot ursprunglig budget och deterministisk helårsprognos (Zero AI Math).
 */
window.MinEkonomiBudget = (() => {
  const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'Maj', 'Jun', 'Jul', 'Aug', 'Sep', 'Okt', 'Nov', 'Dec'];

  const state = {
    year: new Date().getFullYear(),
    extraordinary: 'exclude',
    compareV1: false,
    loading: false,
    saving: false,
    copying: false,
    data: null,
    activeMenuCatId: null,
    revisionModalOpen: false,
    copyMenuOpen: false,
    copyConfirmSourceYear: null,
  };

  let activeContainer = null;
  let globalListenersBound = false;

  function ensureGlobalListeners() {
    if (globalListenersBound) return;
    globalListenersBound = true;

    document.addEventListener('click', (e) => {
      if (!activeContainer || !state.copyMenuOpen) return;
      const wrap = activeContainer.querySelector('#copy-year-menu-wrap');
      if (wrap && !wrap.contains(e.target)) {
        state.copyMenuOpen = false;
        render(activeContainer);
      }
    });

    document.addEventListener('keydown', (e) => {
      if (e.key !== 'Escape' || !activeContainer) return;
      if (state.copyConfirmSourceYear !== null) {
        state.copyConfirmSourceYear = null;
        render(activeContainer);
      } else if (state.copyMenuOpen) {
        state.copyMenuOpen = false;
        render(activeContainer);
      }
    });
  }

  function getCopyableYears(data) {
    const raw = Array.isArray(data?.available_budget_years) ? data.available_budget_years : [];
    const seen = new Set();
    const out = [];
    for (const val of raw) {
      const y = Number.parseInt(String(val), 10);
      if (Number.isFinite(y) && y !== state.year && !seen.has(y)) {
        seen.add(y);
        out.push(y);
      }
    }
    return out.sort((a, b) => b - a);
  }

  function requestCopyFromYear(container, sourceYear) {
    const y = Number.parseInt(String(sourceYear), 10);
    if (!Number.isFinite(y) || y === state.year || state.copying) return;
    state.copyMenuOpen = false;

    if (Boolean(state.data?.has_budget)) {
      state.copyConfirmSourceYear = y;
      render(container);
      return;
    }

    executeCopyFromYear(container, y);
  }

  async function executeCopyFromYear(container, sourceYear) {
    if (state.copying) return;
    state.copying = true;
    state.copyMenuOpen = false;
    state.copyConfirmSourceYear = null;
    render(container);

    try {
      const res = await window.MinEkonomiApp.apiFetch('/api/budget/revisions.php', {
        method: 'POST',
        body: {
          action: 'copy_year',
          source_year: sourceYear,
          target_year: state.year,
        },
      });
      state.compareV1 = false;
      const linesCount = res?.data?.copied_lines ?? 0;
      const toastMsg = res?.data?.created_revision
        ? `Budget kopierad från ${sourceYear} till ${state.year} som revidering v${res.data.version_no} (${linesCount} celler).`
        : `Budget kopierad från ${sourceYear} till ${state.year} (${linesCount} celler).`;
      await loadBudget(container);
      window.MinEkonomiApp.toast(toastMsg, 'success');
    } catch (err) {
      window.MinEkonomiApp.toast(err.message || `Kunde inte kopiera budget från ${sourceYear}.`, 'error');
    } finally {
      state.copying = false;
      render(container);
    }
  }

  function esc(val) {
    return window.MinEkonomiApp.escapeHtml(val);
  }

  function formatKr(value, decimals = 0) {
    const num = Number.parseFloat(String(value ?? '0'));
    if (!Number.isFinite(num)) return '0 kr';
    const isNeg = num < 0;
    const abs = Math.abs(num);
    const fixed = abs.toFixed(decimals);
    const [intPart, decPart] = fixed.split('.');
    const grouped = intPart.replace(/\B(?=(\d{3})+(?!\d))/g, '\u00A0');
    const sign = isNeg ? '\u2212' : '';
    return decimals > 0 ? `${sign}${grouped},${decPart} kr` : `${sign}${grouped} kr`;
  }

  function formatCellValue(value) {
    const num = Number.parseFloat(String(value ?? '0'));
    if (!Number.isFinite(num) || num === 0) return '0';
    return Number.isInteger(num) ? String(num) : num.toFixed(2).replace('.', ',');
  }

  function formatSignedDelta(value) {
    const num = Number.parseFloat(String(value ?? '0'));
    if (!Number.isFinite(num) || Math.abs(num) < 0.005) return '0 kr';
    const prefix = num > 0 ? '+' : '';
    return prefix + formatKr(num, 0);
  }

  function formatPct(value) {
    if (value === null || value === undefined || value === '') return '—';
    const num = Number.parseFloat(String(value));
    if (!Number.isFinite(num)) return '—';
    const isNeg = num < 0;
    const abs = Math.abs(num).toFixed(1).replace('.', ',');
    return `${isNeg ? '\u2212' : ''}${abs} %`;
  }

  async function loadBudget(container) {
    state.loading = true;
    render(container);

    try {
      const qs = new URLSearchParams({
        year: String(state.year),
        extraordinary: state.extraordinary,
      });
      const res = await window.MinEkonomiApp.apiFetch(`/api/budget/index.php?${qs.toString()}`);
      state.data = res.data;
    } catch (err) {
      window.MinEkonomiApp.toast(err.message || 'Kunde inte hämta budgetdata.', 'error');
    } finally {
      state.loading = false;
      render(container);
    }
  }

  async function saveCells(container, cells) {
    if (!cells || cells.length === 0) return;
    state.saving = true;
    updateSaveIndicator(container);

    try {
      await window.MinEkonomiApp.apiFetch('/api/budget/index.php', {
        method: 'PATCH',
        body: {
          budget_year: state.year,
          cells,
        },
      });
      await loadBudget(container);
      window.MinEkonomiApp.toast(
        cells.length === 1 ? 'Budgetcell sparad.' : `${cells.length} budgetceller sparade.`,
        'success'
      );
    } catch (err) {
      window.MinEkonomiApp.toast(err.message || 'Kunde inte spara budgetändring.', 'error');
    } finally {
      state.saving = false;
      updateSaveIndicator(container);
    }
  }

  function updateSaveIndicator(container) {
    const el = container.querySelector('#budget-save-status');
    if (!el) return;
    el.textContent = state.saving ? 'Sparar…' : '';
  }

  function render(container) {
    const d = state.data;
    const canManage = Boolean(d?.can_manage);
    const splitMonth =
      d?.active_revision_split_month && d.active_revision_split_month > 1
        ? d.active_revision_split_month
        : null;
    const latestVer = d?.latest_version || null;
    const hasRevisions = Boolean(latestVer && latestVer.version_no > 1);
    const groups = d?.groups || [];
    const summary = d?.summary || null;

    const currentYear = new Date().getFullYear();
    const yearSet = new Set([currentYear - 1, currentYear, currentYear + 1, state.year, ...(d?.available_years || [])]);
    const yearOptions = Array.from(yearSet)
      .sort((a, b) => b - a)
      .map((y) => `<option value="${y}" ${y === state.year ? 'selected' : ''}>${y}</option>`)
      .join('');

    const copyableYears = getCopyableYears(d);
    let copyControlHtml = '';
    if (canManage) {
      if (copyableYears.length === 0) {
        copyControlHtml = `
          <button
            type="button"
            id="copy-year-disabled-btn"
            disabled
            aria-disabled="true"
            title="Inga andra budgetår att kopiera ifrån"
            class="min-h-[40px] sm:min-h-0 cursor-not-allowed rounded-lg border border-slate-200 bg-slate-50 px-3 py-1.5 text-xs font-medium text-slate-400"
          >
            Kopiera från år
          </button>`;
      } else if (copyableYears.length === 1) {
        const onlyYear = copyableYears[0];
        copyControlHtml = `
          <button
            type="button"
            id="copy-budget-single-btn"
            data-copy-source-year="${onlyYear}"
            ${state.copying ? 'disabled' : ''}
            class="min-h-[40px] sm:min-h-0 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium tabular-nums text-slate-700 hover:bg-slate-50 disabled:opacity-60 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600"
          >
            ${state.copying ? 'Kopierar…' : `Kopiera ${onlyYear}`}
          </button>`;
      } else {
        copyControlHtml = `
          <div id="copy-year-menu-wrap" class="relative">
            <button
              type="button"
              id="copy-year-menu-btn"
              aria-haspopup="menu"
              aria-expanded="${state.copyMenuOpen ? 'true' : 'false'}"
              ${state.copying ? 'disabled' : ''}
              class="inline-flex min-h-[40px] sm:min-h-0 items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-60 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600"
            >
              <span>${state.copying ? 'Kopierar…' : 'Kopiera från år'}</span>
              <span class="text-[10px] text-slate-400" aria-hidden="true">▾</span>
            </button>
            ${
              state.copyMenuOpen
                ? `
              <div
                role="menu"
                aria-label="Välj budgetår att kopiera ifrån"
                class="absolute left-0 sm:left-auto sm:right-0 top-full mt-1.5 z-30 w-52 max-w-[calc(100vw-2rem)] rounded-xl border border-slate-200 bg-white p-1.5 shadow-lg"
              >
                <div class="px-2.5 py-1 text-[10px] font-semibold uppercase tracking-wider text-slate-400">
                  Kopiera till ${state.year}
                </div>
                ${copyableYears
                  .map(
                    (y) => `
                  <button
                    type="button"
                    role="menuitem"
                    data-copy-source-year="${y}"
                    class="flex min-h-[44px] sm:min-h-[36px] w-full items-center justify-between rounded-lg px-2.5 py-1.5 text-left text-xs font-medium tabular-nums text-slate-700 hover:bg-teal-50 hover:text-teal-800 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600"
                  >
                    <span>Kopiera ${y}</span>
                    <span class="text-[11px] text-slate-400">→ ${state.year}</span>
                  </button>`
                  )
                  .join('')}
              </div>`
                : ''
            }
          </div>`;
      }
    }

    const versionBadge = latestVer
      ? hasRevisions
        ? `<span class="inline-flex items-center gap-1 rounded-full border border-teal-200 bg-teal-50 px-2.5 py-0.5 text-xs font-medium text-teal-800 tabular-nums">v${latestVer.version_no} fr.o.m. ${MONTHS[(latestVer.effective_from_month || 1) - 1].toLowerCase()}</span>`
        : `<span class="inline-flex items-center rounded-full border border-slate-200 bg-slate-100 px-2.5 py-0.5 text-xs font-medium text-slate-700 tabular-nums">v1 (ursprunglig)</span>`
      : `<span class="inline-flex items-center rounded-full border border-amber-200 bg-amber-50 px-2.5 py-0.5 text-xs font-medium text-amber-800">Ingen budget skapad för ${state.year}</span>`;

    const monthHeaders = MONTHS.map((mName, idx) => {
      const mNo = idx + 1;
      const isSplit = splitMonth === mNo;
      return `<th class="px-2 py-2.5 text-right text-xs font-medium uppercase tracking-wider text-slate-500 min-w-[78px] ${
        isSplit ? 'border-l-2 border-dashed border-teal-500 bg-teal-50/40 text-teal-800' : ''
      }">${mName}</th>`;
    }).join('');

    let tableBody = '';
    if (state.loading && !d) {
      tableBody = `<tr><td colspan="16" class="px-4 py-10"><div class="animate-pulse space-y-3"><div class="h-4 w-1/3 rounded bg-slate-200"></div><div class="h-4 w-2/3 rounded bg-slate-100"></div><div class="h-4 w-1/2 rounded bg-slate-100"></div></div></td></tr>`;
    } else if (groups.length === 0) {
      tableBody = `
        <tr>
          <td colspan="16" class="px-6 py-12 text-center">
            <p class="text-sm font-medium text-slate-800">Inga kategorier finns ännu i din familj.</p>
            <p class="mt-1 text-xs text-slate-500">Gå till Inställningar → Kategorier (eller Excel Seed-import) för att ladda svensk standardmall eller importera dina befintliga budgetar.</p>
            <a href="/admin" data-spa-link class="mt-4 inline-flex items-center rounded-lg bg-teal-700 px-4 py-2 text-xs font-semibold text-white hover:bg-teal-800">Gå till Inställningar →</a>
          </td>
        </tr>
      `;
    } else {
      let rowIndex = 0;
      tableBody = groups
        .map((g) => {
          const groupMonthCells = MONTHS.map((_, idx) => {
            const mNo = idx + 1;
            const val = state.compareV1 ? g.months_v1[mNo] : g.months[mNo];
            const isSplit = splitMonth === mNo;
            return `<td class="px-2 py-2 text-right text-xs font-semibold tabular-nums text-slate-800 ${
              isSplit ? 'border-l-2 border-dashed border-teal-500/80' : ''
            }">${formatKr(val, 0).replace(' kr', '')}</td>`;
          }).join('');

          const groupHeaderRow = `
            <tr class="border-t border-slate-200 bg-slate-50/90">
              <td class="sticky left-0 z-10 bg-slate-50 px-3 py-2 border-r border-slate-200">
                <div class="flex items-center gap-2">
                  <span class="h-2.5 w-2.5 rounded-full shrink-0" style="background-color:${esc(g.color_hex)}"></span>
                  <span class="text-xs font-semibold uppercase tracking-wide text-slate-800 truncate">${esc(g.name)}</span>
                </div>
              </td>
              ${groupMonthCells}
              <td class="sticky right-[196px] z-10 bg-slate-50 px-2.5 py-2 text-right text-xs font-semibold tabular-nums text-slate-900 border-l border-slate-200">
                ${formatKr(state.compareV1 ? g.annual_budget_v1_sek : g.annual_budget_sek, 0)}
              </td>
              <td class="sticky right-[98px] z-10 bg-slate-50 px-2.5 py-2 text-right text-xs font-medium tabular-nums text-slate-600">
                ${formatKr(g.monthly_avg_sek, 0)}
              </td>
              <td class="sticky right-0 z-10 bg-slate-50 px-2.5 py-2 text-right text-xs font-semibold tabular-nums text-slate-900">
                ${formatKr(g.full_year_forecast_sek, 0)}
              </td>
            </tr>
          `;

          const catRows = g.categories
            .map((c) => {
              const currentRowIdx = rowIndex++;
              const monthCells = MONTHS.map((_, idx) => {
                const mNo = idx + 1;
                const val = c.months[mNo] || '0.00';
                const v1Val = c.months_v1[mNo] || '0.00';
                const isSplit = splitMonth === mNo;
                const diffFromV1 = Number.parseFloat(val) - Number.parseFloat(v1Val);

                if (canManage && !state.compareV1) {
                  return `
                    <td class="px-1 py-1 text-right ${isSplit ? 'border-l-2 border-dashed border-teal-500/80 bg-teal-50/20' : ''}">
                      <input
                        type="text"
                        inputmode="decimal"
                        data-budget-cell="1"
                        data-row="${currentRowIdx}"
                        data-col="${mNo}"
                        data-cat-id="${c.id}"
                        data-month="${mNo}"
                        data-orig="${esc(formatCellValue(val))}"
                        value="${esc(formatCellValue(val))}"
                        class="w-full rounded border border-transparent bg-transparent px-1.5 py-1 text-right text-sm tabular-nums text-slate-900 hover:border-slate-200 focus:border-teal-600 focus:bg-white focus:outline-none focus:ring-2 focus:ring-teal-600/20"
                      >
                    </td>
                  `;
                }

                return `
                  <td class="px-2 py-1.5 text-right text-sm tabular-nums text-slate-700 ${
                    isSplit ? 'border-l-2 border-dashed border-teal-500/80' : ''
                  }">
                    <div>${formatKr(state.compareV1 ? v1Val : val, 0).replace(' kr', '')}</div>
                    ${
                      state.compareV1 && Math.abs(diffFromV1) >= 0.01
                        ? `<div class="text-[10px] ${diffFromV1 > 0 ? 'text-amber-700' : 'text-teal-700'}">${formatSignedDelta(diffFromV1).replace(' kr', '')}</div>`
                        : ''
                    }
                  </td>
                `;
              }).join('');

              const deltaNum = Number.parseFloat(c.revision_delta_sek || '0');
              const menuOpen = state.activeMenuCatId === c.id;

              return `
                <tr class="border-t border-slate-100 hover:bg-slate-50/70">
                  <td class="sticky left-0 z-10 bg-white px-3 py-1.5 border-r border-slate-200">
                    <div class="flex items-center justify-between gap-1.5">
                      <span class="truncate pl-4 text-sm text-slate-700">${esc(c.name)}</span>
                      ${
                        canManage
                          ? `
                        <div class="relative shrink-0">
                          <button
                            type="button"
                            data-row-menu-btn="${c.id}"
                            title="Snabbverktyg för rad"
                            class="rounded px-1.5 py-0.5 text-xs text-slate-400 hover:bg-slate-100 hover:text-slate-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600"
                          >⋯</button>
                          ${
                            menuOpen
                              ? `
                            <div class="absolute left-full top-0 ml-1 z-30 w-60 rounded-lg border border-slate-200 bg-white p-3 shadow-lg text-left">
                              <div class="text-xs font-semibold text-slate-800 truncate">${esc(c.name)}</div>
                              <div class="mt-2">
                                <label class="block text-[11px] text-slate-500">Belopp per period (kr)</label>
                                <input
                                  type="text"
                                  inputmode="decimal"
                                  id="quick-fill-amount-${c.id}"
                                  value="${esc(formatCellValue(c.months[1] !== '0.00' ? c.months[1] : c.monthly_avg_sek))}"
                                  class="mt-1 w-full rounded border border-slate-300 px-2 py-1 text-right text-xs tabular-nums focus:border-teal-600 focus:outline-none"
                                >
                              </div>
                              <div class="mt-2.5 flex flex-col gap-1.5">
                                <button type="button" data-quick-fill="all" data-cat-id="${c.id}" class="w-full rounded bg-teal-700 px-2.5 py-1.5 text-xs font-medium text-white hover:bg-teal-800">
                                  Samma alla månader (Jan–Dec)
                                </button>
                                <button type="button" data-quick-fill="quarterly" data-cat-id="${c.id}" class="w-full rounded border border-slate-200 bg-slate-50 px-2.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-100">
                                  Fördela kvartalsvis (Jan/Apr/Jul/Okt)
                                </button>
                              </div>
                            </div>`
                              : ''
                          }
                        </div>`
                          : ''
                      }
                    </div>
                  </td>
                  ${monthCells}
                  <td class="sticky right-[196px] z-10 bg-white px-2.5 py-1.5 text-right text-sm font-medium tabular-nums text-slate-900 border-l border-slate-200">
                    <div>${formatKr(state.compareV1 ? c.annual_budget_v1_sek : c.annual_budget_sek, 0)}</div>
                    ${
                      state.compareV1 && Math.abs(deltaNum) >= 0.01
                        ? `<div class="text-[10px] text-slate-500">Aktuell: ${formatSignedDelta(deltaNum)}</div>`
                        : ''
                    }
                  </td>
                  <td class="sticky right-[98px] z-10 bg-white px-2.5 py-1.5 text-right text-xs tabular-nums text-slate-500">
                    ${formatKr(c.monthly_avg_sek, 0)}
                  </td>
                  <td class="sticky right-0 z-10 bg-white px-2.5 py-1.5 text-right text-sm font-medium tabular-nums text-slate-900">
                    ${formatKr(c.full_year_forecast_sek, 0)}
                  </td>
                </tr>
              `;
            })
            .join('');

          return groupHeaderRow + catRows;
        })
        .join('');
    }

    const summaryRows =
      summary && groups.length > 0
        ? `
        <tfoot class="border-t-2 border-slate-300 bg-slate-50 font-semibold">
          ${renderSummaryRow('Totala intäkter', summary.income, splitMonth, 'text-emerald-700')}
          ${renderSummaryRow('Totala utgifter (inkl. amortering)', summary.expense, splitMonth, 'text-slate-900')}
          ${renderSummaryRow('Budgeterat resultat', summary.net_result, splitMonth, Number.parseFloat(summary.net_result.annual_budget_sek) >= 0 ? 'text-emerald-700' : 'text-rose-700')}
          ${renderSummaryRow('Sparande', summary.saving, splitMonth, 'text-teal-700')}
          <tr class="border-t border-slate-200 bg-slate-100/80">
            <td class="sticky left-0 z-10 bg-slate-100 px-3 py-2 text-xs font-semibold uppercase tracking-wider text-slate-700 border-r border-slate-200">Sparkvot (%)</td>
            ${MONTHS.map((_, idx) => {
              const mNo = idx + 1;
              const isSplit = splitMonth === mNo;
              return `<td class="px-2 py-2 text-right text-xs font-semibold tabular-nums text-teal-800 ${
                isSplit ? 'border-l-2 border-dashed border-teal-500/80' : ''
              }">${formatPct(summary.savings_rate_pct.months[mNo])}</td>`;
            }).join('')}
            <td class="sticky right-[196px] z-10 bg-slate-100 px-2.5 py-2 text-right text-xs font-bold tabular-nums text-teal-800 border-l border-slate-200">
              ${formatPct(summary.savings_rate_pct.annual_budget_pct)}
            </td>
            <td class="sticky right-[98px] z-10 bg-slate-100 px-2.5 py-2 text-right text-xs text-slate-400">—</td>
            <td class="sticky right-0 z-10 bg-slate-100 px-2.5 py-2 text-right text-xs font-bold tabular-nums text-teal-800">
              ${formatPct(summary.savings_rate_pct.forecast_pct)}
            </td>
          </tr>
        </tfoot>
      `
        : '';

    const revisionModal = state.revisionModalOpen
      ? `
        <div id="revision-modal-overlay" class="fixed inset-0 z-40 flex items-center justify-center drawer-backdrop p-4">
          <div class="w-full max-w-md rounded-xl border border-slate-200 bg-white p-6 shadow-xl">
            <div class="flex items-center justify-between">
              <h3 class="text-base font-semibold text-slate-900">Skapa budgetrevidering (${state.year})</h3>
              <button type="button" id="close-revision-modal" class="rounded p-1 text-slate-400 hover:bg-slate-100 hover:text-slate-700">✕</button>
            </div>
            <p class="mt-1.5 text-xs leading-relaxed text-slate-600">
              Vill du bara justera din ursprungliga årsbudget (v1)? Redigera cellerna direkt i tabellen utan att skapa en revidering. En budgetrevidering skapar en ny version (v2+) från vald startmånad medan tidigare månader och ursprunglig v1 bevaras för jämförelse.
            </p>
            <form id="create-revision-form" class="mt-4 space-y-3.5">
              <div>
                <label for="rev-start-month" class="block text-xs font-medium uppercase tracking-wider text-slate-600">Gäller fr.o.m. månad</label>
                <select id="rev-start-month" name="effective_from_month" required class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 focus:border-teal-600 focus:outline-none">
                  ${MONTHS.map((mName, i) => `<option value="${i + 1}" ${i + 1 === 7 ? 'selected' : ''}>${mName} (${state.year})</option>`).join('')}
                </select>
              </div>
              <div>
                <label for="rev-label" class="block text-xs font-medium uppercase tracking-wider text-slate-600">Benämning</label>
                <input id="rev-label" name="label" type="text" maxlength="100" placeholder="t.ex. Halvårsrevidering juli" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 focus:border-teal-600 focus:outline-none">
              </div>
              <div>
                <label for="rev-note" class="block text-xs font-medium uppercase tracking-wider text-slate-600">Anteckning (valfritt)</label>
                <input id="rev-note" name="note" type="text" maxlength="255" placeholder="t.ex. Ny räntebindning och höjt sparande" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 focus:border-teal-600 focus:outline-none">
              </div>
              <div class="flex justify-end gap-2 pt-2">
                <button type="button" id="cancel-revision-btn" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50">Avbryt</button>
                <button type="submit" class="rounded-lg bg-teal-700 px-4 py-2 text-xs font-semibold text-white hover:bg-teal-800">Skapa revidering</button>
              </div>
            </form>
          </div>
        </div>
      `
      : '';

    const copyConfirmModal =
      state.copyConfirmSourceYear !== null
        ? `
        <div id="copy-confirm-modal-overlay" class="fixed inset-0 z-50 flex items-center justify-center drawer-backdrop p-4">
          <div role="dialog" aria-modal="true" aria-labelledby="copy-confirm-title" class="w-full max-w-md rounded-xl border border-slate-200 bg-white p-5 sm:p-6 shadow-xl">
            <div class="flex items-start justify-between gap-3">
              <h3 id="copy-confirm-title" class="text-base font-semibold text-slate-900">Kopiera budget från ${state.copyConfirmSourceYear} till ${state.year}?</h3>
              <button type="button" id="close-copy-confirm-modal" aria-label="Stäng" class="rounded p-1 text-slate-400 hover:bg-slate-100 hover:text-slate-700">✕</button>
            </div>
            <p class="mt-2 text-xs leading-relaxed text-slate-600">
              ${state.year} har redan en budget (<span class="font-medium tabular-nums">v${latestVer?.version_no || 1}</span>). När du fortsätter skapas en ny budgetrevidering för samtliga 12 månader baserad på den effektiva budgeten från <span class="font-medium tabular-nums">${state.copyConfirmSourceYear}</span>, medan ursprunglig version (v1) bevaras för jämförelse.
            </p>
            <div class="mt-5 flex flex-wrap justify-end gap-2">
              <button type="button" id="cancel-copy-confirm-btn" class="min-h-[44px] sm:min-h-[38px] rounded-lg border border-slate-200 bg-white px-4 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50">Avbryt</button>
              <button type="button" id="confirm-copy-year-btn" ${state.copying ? 'disabled' : ''} class="min-h-[44px] sm:min-h-[38px] rounded-lg bg-teal-700 px-4 py-2 text-xs font-semibold text-white hover:bg-teal-800 disabled:opacity-60">
                ${state.copying ? 'Kopierar…' : 'Kopiera & skapa revidering'}
              </button>
            </div>
          </div>
        </div>
      `
        : '';

    container.innerHTML = `
      <div class="space-y-4">
        <!-- Kontrollrad -->
        <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white px-4 py-3">
          <div class="flex flex-wrap items-center gap-3">
            <div class="flex items-center gap-2">
              <label for="budget-year-select" class="text-xs font-medium uppercase tracking-wider text-slate-500">År</label>
              <select id="budget-year-select" class="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-sm font-semibold tabular-nums text-slate-900 focus:border-teal-600 focus:outline-none">
                ${yearOptions}
              </select>
            </div>
            ${versionBadge}
            ${
              hasRevisions
                ? `
              <div class="inline-flex rounded-lg border border-slate-200 bg-slate-50 p-0.5 text-xs">
                <button type="button" data-compare-toggle="0" class="rounded-md px-2.5 py-1 font-medium ${
                  !state.compareV1 ? 'bg-white text-teal-800 shadow-sm' : 'text-slate-600 hover:text-slate-900'
                }">Aktuell budget</button>
                <button type="button" data-compare-toggle="1" class="rounded-md px-2.5 py-1 font-medium ${
                  state.compareV1 ? 'bg-white text-teal-800 shadow-sm' : 'text-slate-600 hover:text-slate-900'
                }">Jämför med ursprunglig (v1)</button>
              </div>`
                : ''
            }
            <span id="budget-save-status" class="text-xs font-medium text-teal-700">${state.saving ? 'Sparar…' : ''}</span>
          </div>

          <div class="flex flex-wrap items-center gap-2.5">
            <!-- Extraordinära-filter för Utfall YTD & Helårsprognos -->
            <div class="inline-flex rounded-lg border border-slate-200 bg-slate-50 p-0.5 text-xs" title="Styr vilka transaktioner som ingår i Utfall YTD och Helårsprognos">
              <button type="button" data-extra-mode="exclude" class="rounded-md px-2.5 py-1 font-medium ${
                state.extraordinary === 'exclude' ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-600 hover:text-slate-900'
              }">Exkl. extraordinära</button>
              <button type="button" data-extra-mode="include" class="rounded-md px-2.5 py-1 font-medium ${
                state.extraordinary === 'include' ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-600 hover:text-slate-900'
              }">Inkl.</button>
              <button type="button" data-extra-mode="only" class="rounded-md px-2.5 py-1 font-medium ${
                state.extraordinary === 'only' ? 'bg-violet-50 text-violet-800 shadow-sm' : 'text-slate-600 hover:text-slate-900'
              }">⚡ Endast</button>
            </div>

            ${
              canManage
                ? `
              ${copyControlHtml}
              <button type="button" id="open-revision-modal-btn" class="min-h-[40px] sm:min-h-0 rounded-lg bg-teal-700 px-3.5 py-1.5 text-xs font-semibold text-white hover:bg-teal-800 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600">
                + Skapa budgetrevidering
              </button>`
                : ''
            }
          </div>
        </div>

        ${
          canManage && latestVer && !hasRevisions
            ? `
        <div id="budget-v1-hint" class="flex items-start gap-2 rounded-xl border border-teal-200/70 bg-teal-50/50 px-3.5 py-2 text-xs text-teal-900">
          <span class="mt-0.5 text-teal-700" aria-hidden="true">ℹ</span>
          <span>Du redigerar den ursprungliga budgeten (<strong>v1</strong>). Ändringar sparas direkt — använd bara <strong>+ Skapa budgetrevidering</strong> om du vill spara en ny version senare under året och behålla v1 som referens.</span>
        </div>`
            : ''
        }

        <!-- 12-månaders Budgetmatris -->
        <div class="rounded-xl border border-slate-200 bg-white overflow-hidden">
          <div class="overflow-x-auto">
            <table class="w-full border-collapse text-left">
              <thead>
                <tr class="border-b border-slate-200 bg-slate-50">
                  <th class="sticky left-0 z-20 bg-slate-50 px-3 py-2.5 text-xs font-medium uppercase tracking-wider text-slate-500 min-w-[230px] border-r border-slate-200">
                    Kategori
                  </th>
                  ${monthHeaders}
                  <th class="sticky right-[196px] z-20 bg-slate-50 px-2.5 py-2.5 text-right text-xs font-medium uppercase tracking-wider text-slate-600 min-w-[98px] border-l border-slate-200">
                    Helår
                  </th>
                  <th class="sticky right-[98px] z-20 bg-slate-50 px-2.5 py-2.5 text-right text-xs font-medium uppercase tracking-wider text-slate-500 min-w-[98px]">
                    Snitt/mån
                  </th>
                  <th class="sticky right-0 z-20 bg-slate-50 px-2.5 py-2.5 text-right text-xs font-medium uppercase tracking-wider text-teal-700 min-w-[98px]">
                    Prognos
                  </th>
                </tr>
              </thead>
              <tbody>${tableBody}</tbody>
              ${summaryRows}
            </table>
          </div>
          <div class="flex flex-wrap items-center justify-between gap-2 border-t border-slate-200 bg-slate-50/60 px-4 py-2.5 text-xs text-slate-500">
            <span>Navigera celler med piltangenter, <kbd class="rounded border border-slate-300 bg-white px-1 py-0.5 text-[10px]">Tab</kbd> och <kbd class="rounded border border-slate-300 bg-white px-1 py-0.5 text-[10px]">Enter</kbd>. Helårsprognos = Utfall YTD + återstående budget (0 AI-tokens).</span>
            <span class="tabular-nums">YTD t.o.m. månad ${d?.ytd_month ?? '—'}</span>
          </div>
        </div>
      </div>
      ${revisionModal}
      ${copyConfirmModal}
    `;

    bindEvents(container);
  }

  function renderSummaryRow(label, metric, splitMonth, accentClass) {
    const mData = state.compareV1 ? metric.months_v1 : metric.months;
    const annualVal = state.compareV1 ? metric.annual_budget_v1_sek : metric.annual_budget_sek;

    return `
      <tr class="border-t border-slate-200 bg-slate-50">
        <td class="sticky left-0 z-10 bg-slate-50 px-3 py-2 text-xs font-semibold text-slate-800 border-r border-slate-200">${esc(label)}</td>
        ${MONTHS.map((_, idx) => {
          const mNo = idx + 1;
          const isSplit = splitMonth === mNo;
          return `<td class="px-2 py-2 text-right text-xs font-semibold tabular-nums ${accentClass} ${
            isSplit ? 'border-l-2 border-dashed border-teal-500/80' : ''
          }">${formatKr(mData[mNo], 0).replace(' kr', '')}</td>`;
        }).join('')}
        <td class="sticky right-[196px] z-10 bg-slate-50 px-2.5 py-2 text-right text-xs font-bold tabular-nums ${accentClass} border-l border-slate-200">
          ${formatKr(annualVal, 0)}
        </td>
        <td class="sticky right-[98px] z-10 bg-slate-50 px-2.5 py-2 text-right text-xs font-medium tabular-nums text-slate-600">
          ${formatKr(metric.monthly_avg_sek, 0)}
        </td>
        <td class="sticky right-0 z-10 bg-slate-50 px-2.5 py-2 text-right text-xs font-bold tabular-nums ${accentClass}">
          ${formatKr(metric.full_year_forecast_sek, 0)}
        </td>
      </tr>
    `;
  }

  function bindEvents(container) {
    container.querySelector('#budget-year-select')?.addEventListener('change', (e) => {
      state.year = Number.parseInt(e.target.value, 10);
      state.compareV1 = false;
      state.activeMenuCatId = null;
      state.copyMenuOpen = false;
      state.copyConfirmSourceYear = null;
      loadBudget(container);
    });

    container.querySelectorAll('[data-compare-toggle]').forEach((btn) => {
      btn.addEventListener('click', () => {
        state.compareV1 = btn.getAttribute('data-compare-toggle') === '1';
        render(container);
      });
    });

    container.querySelectorAll('[data-extra-mode]').forEach((btn) => {
      btn.addEventListener('click', () => {
        state.extraordinary = btn.getAttribute('data-extra-mode') || 'exclude';
        loadBudget(container);
      });
    });

    container.querySelector('#copy-year-menu-btn')?.addEventListener('click', (e) => {
      e.stopPropagation();
      state.copyMenuOpen = !state.copyMenuOpen;
      render(container);
    });

    container.querySelectorAll('[data-copy-source-year]').forEach((btn) => {
      btn.addEventListener('click', (e) => {
        e.stopPropagation();
        const srcYear = Number.parseInt(btn.getAttribute('data-copy-source-year') || '', 10);
        requestCopyFromYear(container, srcYear);
      });
    });

    const closeCopyConfirm = () => {
      state.copyConfirmSourceYear = null;
      render(container);
    };
    container.querySelector('#close-copy-confirm-modal')?.addEventListener('click', closeCopyConfirm);
    container.querySelector('#cancel-copy-confirm-btn')?.addEventListener('click', closeCopyConfirm);
    container.querySelector('#copy-confirm-modal-overlay')?.addEventListener('click', (e) => {
      if (e.target.id === 'copy-confirm-modal-overlay') closeCopyConfirm();
    });
    container.querySelector('#confirm-copy-year-btn')?.addEventListener('click', () => {
      if (state.copyConfirmSourceYear !== null) {
        executeCopyFromYear(container, state.copyConfirmSourceYear);
      }
    });

    container.querySelector('#open-revision-modal-btn')?.addEventListener('click', () => {
      state.revisionModalOpen = true;
      render(container);
    });

    const closeModal = () => {
      state.revisionModalOpen = false;
      render(container);
    };
    container.querySelector('#close-revision-modal')?.addEventListener('click', closeModal);
    container.querySelector('#cancel-revision-btn')?.addEventListener('click', closeModal);
    container.querySelector('#revision-modal-overlay')?.addEventListener('click', (e) => {
      if (e.target.id === 'revision-modal-overlay') closeModal();
    });

    container.querySelector('#create-revision-form')?.addEventListener('submit', async (e) => {
      e.preventDefault();
      const fd = new FormData(e.target);
      const effMonth = Number.parseInt(String(fd.get('effective_from_month') || '7'), 10);
      const label = String(fd.get('label') || '').trim();
      const note = String(fd.get('note') || '').trim();
      const btn = e.target.querySelector('button[type="submit"]');
      btn.disabled = true;

      try {
        const res = await window.MinEkonomiApp.apiFetch('/api/budget/revisions.php', {
          method: 'POST',
          body: {
            action: 'create_revision',
            budget_year: state.year,
            effective_from_month: effMonth,
            label,
            note,
          },
        });
        state.revisionModalOpen = false;
        window.MinEkonomiApp.toast(
          `Skapade budgetrevidering v${res.data.revision.version_no} fr.o.m. ${MONTHS[effMonth - 1]}.`,
          'success'
        );
        await loadBudget(container);
      } catch (err) {
        window.MinEkonomiApp.toast(err.message || 'Kunde inte skapa budgetrevidering.', 'error');
        btn.disabled = false;
      }
    });

    // Radmeny (Samma alla månader / Fördela kvartalsvis)
    container.querySelectorAll('[data-row-menu-btn]').forEach((btn) => {
      btn.addEventListener('click', (e) => {
        e.stopPropagation();
        const cid = Number.parseInt(btn.getAttribute('data-row-menu-btn') || '0', 10);
        state.activeMenuCatId = state.activeMenuCatId === cid ? null : cid;
        render(container);
      });
    });

    container.querySelectorAll('[data-quick-fill]').forEach((btn) => {
      btn.addEventListener('click', async () => {
        const mode = btn.getAttribute('data-quick-fill');
        const cid = Number.parseInt(btn.getAttribute('data-cat-id') || '0', 10);
        const amountInput = container.querySelector(`#quick-fill-amount-${cid}`);
        const rawAmount = amountInput ? amountInput.value.trim() : '0';

        const cells = [];
        for (let m = 1; m <= 12; m++) {
          const isQuarterMonth = [1, 4, 7, 10].includes(m);
          const amt = mode === 'all' ? rawAmount : isQuarterMonth ? rawAmount : '0';
          cells.push({ category_id: cid, month_no: m, amount_sek: amt });
        }
        state.activeMenuCatId = null;
        await saveCells(container, cells);
      });
    });

    // Cellredigering + Excel-lik tangentbordsnavigering
    container.querySelectorAll('[data-budget-cell="1"]').forEach((input) => {
      input.addEventListener('focus', () => input.select());

      input.addEventListener('blur', async () => {
        const current = input.value.trim();
        const orig = input.getAttribute('data-orig') || '0';
        if (current === orig) return;

        const cid = Number.parseInt(input.getAttribute('data-cat-id') || '0', 10);
        const month = Number.parseInt(input.getAttribute('data-month') || '0', 10);
        await saveCells(container, [{ category_id: cid, month_no: month, amount_sek: current || '0' }]);
      });

      input.addEventListener('keydown', (e) => {
        const row = Number.parseInt(input.getAttribute('data-row') || '0', 10);
        const col = Number.parseInt(input.getAttribute('data-col') || '1', 10);
        let nextRow = row;
        let nextCol = col;

        if (e.key === 'Enter' || e.key === 'ArrowDown') {
          e.preventDefault();
          nextRow = row + 1;
        } else if (e.key === 'ArrowUp') {
          e.preventDefault();
          nextRow = Math.max(0, row - 1);
        } else if (e.key === 'ArrowRight' && input.selectionStart === input.value.length) {
          e.preventDefault();
          nextCol = Math.min(12, col + 1);
        } else if (e.key === 'ArrowLeft' && input.selectionStart === 0) {
          e.preventDefault();
          nextCol = Math.max(1, col - 1);
        } else {
          return;
        }

        const nextEl = container.querySelector(`[data-budget-cell="1"][data-row="${nextRow}"][data-col="${nextCol}"]`);
        if (nextEl) {
          nextEl.focus();
        } else if (e.key === 'Enter') {
          input.blur();
        }
      });
    });
  }

  return {
    mount(container) {
      activeContainer = container;
      ensureGlobalListeners();
      state.activeMenuCatId = null;
      state.revisionModalOpen = false;
      state.copyMenuOpen = false;
      state.copyConfirmSourceYear = null;
      loadBudget(container);
    },
  };
})();
