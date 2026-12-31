'use strict';

/**
 * Min Ekonomi — PC-Dashboard (/, Fas 1.5, v1.0.0)
 * 5 KPI-kort, Budget vs. Utfall & Helårsprognos med 3-nivåers drill-down,
 * Åtgärdskort, Kassaflödes-/prognosgraf, 6 kontoklasser och Nettoförmögenhetskurva.
 */
window.MinEkonomiDashboard = (() => {
  const MONTHS_SV = [
    [1, 'Januari'], [2, 'Februari'], [3, 'Mars'], [4, 'April'],
    [5, 'Maj'], [6, 'Juni'], [7, 'Juli'], [8, 'Augusti'],
    [9, 'September'], [10, 'Oktober'], [11, 'November'], [12, 'December'],
  ];

  const MONTHS_SHORT_SV = ['Jan', 'Feb', 'Mar', 'Apr', 'Maj', 'Jun', 'Jul', 'Aug', 'Sep', 'Okt', 'Nov', 'Dec'];

  function currentYearMonth() {
    const now = new Date();
    return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}`;
  }

  function shiftYearMonth(ym, deltaMonths) {
    const parts = String(ym || currentYearMonth()).split('-');
    const y = Number.parseInt(parts[0], 10);
    const m = Number.parseInt(parts[1], 10);
    if (!Number.isFinite(y) || !Number.isFinite(m)) return currentYearMonth();
    const total = y * 12 + (m - 1) + deltaMonths;
    const ny = Math.floor(total / 12);
    const nm = (total % 12) + 1;
    return `${ny}-${String(nm).padStart(2, '0')}`;
  }

  function formatRangeFallback(endYm) {
    const startYm = shiftYearMonth(endYm, -11);
    const [sy, sm] = startYm.split('-').map((v) => Number.parseInt(v, 10));
    const [ey, em] = endYm.split('-').map((v) => Number.parseInt(v, 10));
    if (!sy || !sm || !ey || !em) return '';
    return `${MONTHS_SHORT_SV[sm - 1]} ${sy} – ${MONTHS_SHORT_SV[em - 1]} ${ey}`;
  }

  const state = {
    container: null,
    loading: false,
    data: null,
    expandedGroups: new Set(),
    chartMode: 'monthly', // monthly | r12
    endMonth: currentYearMonth(),
    filters: {
      year: new Date().getFullYear(),
      period_mode: 'YTD', // YTD | MONTH | FULL_YEAR
      month: new Date().getMonth() + 1,
      budget_version: 'current', // current | initial
      include_extraordinary: false,
      include_real_estate: true,
      include_pension: false,
    },
  };

  function esc(val) {
    return window.MinEkonomiApp.escapeHtml(val);
  }

  function formatKr(value, decimals = 0) {
    const num = Number.parseFloat(String(value ?? '0'));
    if (!Number.isFinite(num)) return decimals > 0 ? '0,00 kr' : '0 kr';
    const isNeg = num < 0;
    const abs = Math.abs(num);
    const fixed = abs.toFixed(decimals);
    const [intPart, decPart] = fixed.split('.');
    const grouped = intPart.replace(/\B(?=(\d{3})+(?!\d))/g, '\u00A0');
    const sign = isNeg ? '\u2212' : '';
    return decimals > 0 ? `${sign}${grouped},${decPart} kr` : `${sign}${grouped} kr`;
  }

  function formatPct(value, decimals = 1) {
    if (value === null || value === undefined || value === '') return '—';
    const num = Number.parseFloat(String(value));
    if (!Number.isFinite(num)) return '—';
    const sign = num < 0 ? '\u2212' : '';
    return `${sign}${Math.abs(num).toFixed(decimals).replace('.', ',')} %`;
  }

  async function loadOverview() {
    if (!state.container) return;
    state.loading = true;
    render();

    try {
      const qs = new URLSearchParams({
        year: String(state.filters.year),
        period_mode: state.filters.period_mode,
        month: String(state.filters.month),
        end_month: state.endMonth,
        budget_version: state.filters.budget_version,
        include_extraordinary: state.filters.include_extraordinary ? '1' : '0',
        include_real_estate: state.filters.include_real_estate ? '1' : '0',
        include_pension: state.filters.include_pension ? '1' : '0',
      });
      const res = await window.MinEkonomiApp.apiFetch(`/api/dashboard/overview.php?${qs.toString()}`);
      state.data = res.data || null;
    } catch (err) {
      window.MinEkonomiApp.toast(err.message || 'Kunde inte ladda ekonomiöversikten.', 'error');
    } finally {
      state.loading = false;
      render();
    }
  }

  function toneBadge(tone, text) {
    const map = {
      favorable: 'bg-emerald-50 border-emerald-200 text-emerald-700',
      warning: 'bg-amber-50 border-amber-200 text-amber-800',
      unfavorable: 'bg-rose-50 border-rose-200 text-rose-700',
      neutral: 'bg-slate-100 border-slate-200 text-slate-600',
    };
    return `<span class="inline-flex items-center rounded-full border px-2 py-0.5 text-[11px] font-semibold tabular-nums ${map[tone] || map.neutral}">${esc(text)}</span>`;
  }

  function renderControlsBar() {
    const availableYears = state.data?.filters?.available_years || [state.filters.year];
    const f = state.filters;

    return `
      <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white px-4 py-3">
        <div class="flex flex-wrap items-center gap-2.5 text-xs">
          <select id="dash-year" class="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs font-medium tabular-nums text-slate-900">
            ${availableYears.map((y) => `<option value="${y}" ${Number(f.year) === Number(y) ? 'selected' : ''}>${y}</option>`).join('')}
          </select>

          <div class="inline-flex rounded-lg border border-slate-200 bg-slate-50 p-0.5">
            ${[['YTD', 'YTD'], ['MONTH', 'Månad'], ['FULL_YEAR', 'Helår']].map(([code, lbl]) => `
              <button type="button" data-dash-period="${code}"
                class="rounded-md px-2.5 py-1 text-xs font-semibold transition-colors ${f.period_mode === code ? 'bg-teal-700 text-white' : 'text-slate-600 hover:text-slate-900'}">
                ${lbl}
              </button>
            `).join('')}
          </div>

          ${f.period_mode === 'MONTH' ? `
            <select id="dash-month" class="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs font-medium text-slate-900">
              ${MONTHS_SV.map(([m, name]) => `<option value="${m}" ${Number(f.month) === m ? 'selected' : ''}>${name}</option>`).join('')}
            </select>
          ` : ''}

          <select id="dash-budget-version" class="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs font-medium text-slate-900">
            <option value="current" ${f.budget_version === 'current' ? 'selected' : ''}>Aktuell budget</option>
            <option value="initial" ${f.budget_version === 'initial' ? 'selected' : ''}>Ursprunglig (v1)</option>
          </select>

          <label class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-slate-50 px-2.5 py-1.5 font-medium text-slate-700 cursor-pointer">
            <input type="checkbox" id="dash-extraordinary" ${f.include_extraordinary ? 'checked' : ''} class="rounded border-slate-300 text-violet-600">
            <span>⚡ Inkl. extraordinära</span>
          </label>

          <label class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-slate-50 px-2.5 py-1.5 font-medium text-slate-700 cursor-pointer">
            <input type="checkbox" id="dash-real-estate" ${f.include_real_estate ? 'checked' : ''} class="rounded border-slate-300 text-teal-700">
            <span>Inkl. fastigheter &amp; bolån</span>
          </label>

          <label class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-slate-50 px-2.5 py-1.5 font-medium text-slate-700 cursor-pointer" title="Inkludera dina privata pensionskonton och konton med beviljad läsfullmakt">
            <input type="checkbox" id="dash-pension" ${f.include_pension ? 'checked' : ''} class="rounded border-slate-300 text-teal-700">
            <span>Inkl. pension</span>
          </label>
        </div>

        <button type="button" id="dash-ask-ai-btn"
          class="inline-flex items-center gap-1.5 rounded-lg border border-indigo-200 bg-indigo-50 px-3.5 py-1.5 text-xs font-semibold text-indigo-700 hover:bg-indigo-100">
          <svg class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 10h.01M12 10h.01M16 10h.01M9 16H5a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v8a2 2 0 01-2 2h-5l-5 5v-5z" />
          </svg>
          Fråga AI om denna vy
        </button>
      </div>
    `;
  }

  function renderKpis(kpis) {
    const inc = kpis.income || {};
    const exp = kpis.expenses || {};
    const fc = kpis.full_year_forecast || {};
    const sav = kpis.savings_rate || {};
    const nw = kpis.net_worth || {};

    return `
      <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-5 gap-4">
        <!-- 1. Inkomster -->
        <div class="rounded-xl border border-slate-200 bg-white p-4">
          <div class="flex items-center justify-between gap-2">
            <span class="text-xs font-medium text-slate-500">Inkomster</span>
            ${toneBadge(inc.favorable ? 'favorable' : 'unfavorable', `${Number(inc.variance_sek || 0) >= 0 ? '+' : ''}${formatKr(inc.variance_sek, 0)}`)}
          </div>
          <div class="mt-2 text-2xl font-bold tracking-tight tabular-nums text-slate-900">${formatKr(inc.actual_sek, 0)}</div>
          <div class="mt-1 text-[11px] tabular-nums text-slate-500">Budget: ${formatKr(inc.budget_sek, 0)} (${formatPct(inc.variance_pct)})</div>
        </div>

        <!-- 2. Utgifter -->
        <div class="rounded-xl border border-slate-200 bg-white p-4">
          <div class="flex items-center justify-between gap-2">
            <span class="text-xs font-medium text-slate-500">Utgifter &amp; Amortering</span>
            ${toneBadge(exp.favorable ? 'favorable' : 'unfavorable', `${exp.favorable ? '+' : ''}${formatKr(exp.variance_sek, 0)}`)}
          </div>
          <div class="mt-2 text-2xl font-bold tracking-tight tabular-nums text-slate-900">${formatKr(exp.actual_sek, 0)}</div>
          <div class="mt-1 text-[11px] tabular-nums text-slate-500">Budget: ${formatKr(exp.budget_sek, 0)}${Number(exp.reimbursable_actual_sek || 0) !== 0 ? ` · Utlägg: ${formatKr(exp.reimbursable_actual_sek, 0)}` : ''}</div>
        </div>

        <!-- 3. Helårsprognos resultat -->
        <div class="rounded-xl border border-slate-200 bg-white p-4">
          <div class="flex items-center justify-between gap-2">
            <span class="text-xs font-medium text-slate-500">Helårsprognos resultat</span>
            ${toneBadge(fc.favorable ? 'favorable' : 'unfavorable', formatPct(fc.variance_pct))}
          </div>
          <div class="mt-2 text-2xl font-bold tracking-tight tabular-nums ${Number(fc.forecast_net_sek || 0) < 0 ? 'text-rose-700' : 'text-slate-900'}">${formatKr(fc.forecast_net_sek, 0)}</div>
          <div class="mt-1 text-[11px] tabular-nums text-slate-500">Helårsbudget: ${formatKr(fc.budget_net_sek, 0)}</div>
        </div>

        <!-- 4. Sparkvot -->
        <div class="rounded-xl border border-slate-200 bg-white p-4">
          <div class="flex items-center justify-between gap-2">
            <span class="text-xs font-medium text-slate-500">Sparkvot</span>
            ${toneBadge(sav.favorable ? 'favorable' : 'warning', sav.diff_pct !== null && sav.diff_pct !== undefined ? `${Number(sav.diff_pct) >= 0 ? '+' : ''}${formatPct(sav.diff_pct)}` : '—')}
          </div>
          <div class="mt-2 text-2xl font-bold tracking-tight tabular-nums text-teal-800">${formatPct(sav.actual_pct)}</div>
          <div class="mt-1 text-[11px] tabular-nums text-slate-500">Budget: ${formatPct(sav.budget_pct)} · Sparat: ${formatKr(sav.saving_actual_sek, 0)}</div>
        </div>

        <!-- 5. Nettoförmögenhet & Likviditet -->
        <div class="rounded-xl border border-teal-200 bg-teal-50/40 p-4">
          <div class="flex items-center justify-between gap-2">
            <span class="text-xs font-medium text-teal-900">Nettoförmögenhet</span>
            <span class="text-[10px] font-medium text-teal-700">${nw.include_real_estate ? 'Inkl. fastigh.' : 'Exkl. fastigh.'}</span>
          </div>
          <div class="mt-2 text-2xl font-bold tracking-tight tabular-nums text-slate-900">${formatKr(nw.net_worth_sek, 0)}</div>
          <div class="mt-1 text-[11px] tabular-nums text-teal-800">Likviditet: <strong>${formatKr(nw.available_liquidity_sek, 0)}</strong></div>
        </div>
      </div>
    `;
  }

  function renderBudgetGroupsCard(groups) {
    const f = state.filters;
    const barColor = (tone) => {
      if (tone === 'unfavorable') return 'bg-rose-500';
      if (tone === 'warning') return 'bg-amber-500';
      return 'bg-emerald-500';
    };

    const buildTxUrl = (catId) => {
      const qs = new URLSearchParams({
        from: 'dashboard',
        year: String(f.year),
        include_extraordinary: f.include_extraordinary ? '1' : '0',
        category_id: String(catId),
      });
      if (f.period_mode === 'MONTH') {
        qs.set('month', String(f.month));
      }
      return `/transactions?${qs.toString()}`;
    };

    return `
      <div class="rounded-xl border border-slate-200 bg-white overflow-hidden">
        <div class="flex items-center justify-between border-b border-slate-200 px-5 py-3.5">
          <div>
            <h2 class="text-sm font-semibold text-slate-900">Budget vs. Utfall &amp; Helårsprognos</h2>
            <p class="text-[11px] text-slate-500">Klicka på en huvudkategori för underkategorier (Nivå 2) och sedan vidare till transaktioner (Nivå 3).</p>
          </div>
          <a href="/budget" data-spa-link class="text-xs font-semibold text-teal-700 hover:text-teal-800">Öppna budget →</a>
        </div>

        ${groups.length === 0 ? `
          <div class="p-8 text-center text-xs text-slate-500">
            Inga kategorier eller budgetrader hittades för valt år.
            <a href="/budget" data-spa-link class="ml-1 font-semibold text-teal-700 underline">Skapa budget</a>
          </div>
        ` : `
          <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-slate-200 text-xs">
              <thead class="bg-slate-50 text-[11px] font-medium uppercase tracking-wider text-slate-500">
                <tr>
                  <th class="px-4 py-2.5 text-left">Kategori</th>
                  <th class="px-3 py-2.5 text-right">Utfall</th>
                  <th class="px-3 py-2.5 text-right">Budget</th>
                  <th class="px-3 py-2.5 w-32 text-left">Förbrukning</th>
                  <th class="px-3 py-2.5 text-right">Prognos helår</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-slate-100">
                ${groups.map((g) => {
                  const expanded = state.expandedGroups.has(g.group_id);
                  const pctNum = g.utilization_pct !== null ? Math.max(0, Math.min(100, Number(g.utilization_pct))) : 0;
                  return `
                    <tr data-dash-group-toggle="${g.group_id}" class="cursor-pointer bg-white hover:bg-slate-50">
                      <td class="px-4 py-2.5 font-semibold text-slate-900">
                        <span class="inline-block w-4 text-slate-400">${expanded ? '▾' : '▸'}</span>
                        <span>${esc(g.name)}</span>
                        <span class="ml-1.5 text-[10px] font-normal text-slate-400">(${(g.subcategories || []).length})</span>
                      </td>
                      <td class="px-3 py-2.5 text-right font-semibold tabular-nums text-slate-900">${formatKr(g.actual_period, 0)}</td>
                      <td class="px-3 py-2.5 text-right tabular-nums text-slate-600">${formatKr(g.budget_period, 0)}</td>
                      <td class="px-3 py-2.5">
                        <div class="flex items-center gap-2">
                          <div class="h-1.5 flex-1 overflow-hidden rounded-full bg-slate-100">
                            <div class="h-full ${barColor(g.status_tone)}" style="width: ${pctNum}%"></div>
                          </div>
                          <span class="w-10 text-right text-[10px] tabular-nums text-slate-600">${g.utilization_pct !== null ? `${Math.round(Number(g.utilization_pct))} %` : '—'}</span>
                        </div>
                      </td>
                      <td class="px-3 py-2.5 text-right tabular-nums text-slate-700">${formatKr(g.forecast_full_year, 0)}</td>
                    </tr>
                    ${expanded ? (g.subcategories || []).map((s) => {
                      const sPct = s.utilization_pct !== null ? Math.max(0, Math.min(100, Number(s.utilization_pct))) : 0;
                      return `
                        <tr class="bg-slate-50/70 hover:bg-teal-50/40">
                          <td class="py-2 pl-10 pr-3">
                            <a href="${esc(buildTxUrl(s.category_id))}" data-spa-link class="font-medium text-teal-800 hover:underline">
                              ${esc(s.name)} →
                            </a>
                          </td>
                          <td class="px-3 py-2 text-right tabular-nums text-slate-800">${formatKr(s.actual_period, 0)}</td>
                          <td class="px-3 py-2 text-right tabular-nums text-slate-500">${formatKr(s.budget_period, 0)}</td>
                          <td class="px-3 py-2">
                            <div class="h-1.5 w-full overflow-hidden rounded-full bg-slate-200/70">
                              <div class="h-full ${barColor(s.status_tone)}" style="width: ${sPct}%"></div>
                            </div>
                          </td>
                          <td class="px-3 py-2 text-right tabular-nums text-slate-600">${formatKr(s.forecast_full_year, 0)}</td>
                        </tr>
                      `;
                    }).join('') : ''}
                  `;
                }).join('')}
              </tbody>
            </table>
          </div>
        `}
      </div>
    `;
  }

  function renderActionItemsCard(items) {
    const toneCls = {
      emerald: 'bg-emerald-50 border-emerald-200 text-emerald-700',
      amber: 'bg-amber-50 border-amber-200 text-amber-800',
      rose: 'bg-rose-50 border-rose-200 text-rose-700',
    };

    return `
      <div class="rounded-xl border border-slate-200 bg-white p-5 space-y-2.5">
        <h2 class="text-sm font-semibold text-slate-900">Att göra &amp; Avstämning</h2>
        <div class="divide-y divide-slate-100">
          ${(items || []).map((it) => `
            <a href="${esc(it.href)}" data-spa-link class="flex items-center justify-between py-2 text-xs hover:bg-slate-50 rounded px-1.5 -mx-1.5 transition-colors">
              <span class="font-medium text-slate-700">${esc(it.label)}</span>
              <span class="rounded-full border px-2 py-0.5 text-[11px] font-semibold tabular-nums ${toneCls[it.tone] || toneCls.emerald}">${it.count}</span>
            </a>
          `).join('')}
        </div>
      </div>
    `;
  }

  function renderAccountsCard(classes) {
    return `
      <div class="rounded-xl border border-slate-200 bg-white overflow-hidden">
        <div class="flex items-center justify-between border-b border-slate-200 px-5 py-3.5">
          <h2 class="text-sm font-semibold text-slate-900">Balans- &amp; Kontostatus</h2>
          <a href="/admin" data-spa-link class="text-xs font-semibold text-teal-700 hover:text-teal-800">Hantera konton →</a>
        </div>
        <div class="divide-y divide-slate-200">
          ${(classes || []).map((cls) => `
            <div class="p-4">
              <div class="flex items-center justify-between text-xs font-semibold text-slate-800 mb-2">
                <span>${esc(cls.label)}</span>
                <span class="tabular-nums ${Number(cls.subtotal_sek) < 0 ? 'text-rose-700' : 'text-slate-900'}">${formatKr(cls.subtotal_sek, 0)}</span>
              </div>
              ${(cls.accounts || []).length === 0 ? '<div class="text-[11px] text-slate-400">Inga aktiva konton i denna klass.</div>' : `
                <div class="space-y-1.5">
                  ${cls.accounts.map((a) => {
                    const dot = a.reconciliation_status === 'OK'
                      ? 'bg-emerald-500'
                      : (a.reconciliation_status === 'DISCREPANCY' ? 'bg-rose-500' : 'bg-amber-400');
                    return `
                      <div class="flex items-center justify-between text-xs pl-1">
                        <div class="flex items-center gap-2 min-w-0">
                          <span class="h-2 w-2 shrink-0 rounded-full ${dot}" title="${esc(a.reconciliation_reason || a.reconciliation_status)}"></span>
                          <span class="truncate text-slate-700">${esc(a.display_name)}</span>
                          ${a.account_number_masked ? `<span class="text-[11px] tabular-nums text-slate-400">(${esc(a.account_number_masked)})</span>` : ''}
                          ${a.needs_reconciliation ? `<span title="${esc(a.reconciliation_reason || 'Behöver stämmas av')}" class="shrink-0 rounded-full border border-amber-200 bg-amber-50 px-1.5 py-0.5 text-[9px] font-semibold text-amber-800">${a.reconciliation_status === 'DISCREPANCY' ? 'Avvikelse' : 'Behöver stämma av'}</span>` : ''}
                          ${cls.class_code === 'PENSION' ? (a.is_owner ? '<span class="shrink-0 rounded-full border border-teal-200 bg-teal-50 px-1.5 py-0.5 text-[9px] font-semibold text-teal-800">Mitt</span>' : `<span class="shrink-0 rounded-full border border-indigo-200 bg-indigo-50 px-1.5 py-0.5 text-[9px] font-semibold text-indigo-800">Delat: ${esc(a.owner_name || '')}</span>`) : ''}
                        </div>
                        <div class="flex items-center gap-3 shrink-0">
                          <span class="text-[10px] tabular-nums text-slate-400">${esc(a.balance_as_of_date || '—')}</span>
                          <span class="w-24 text-right font-medium tabular-nums ${Number(a.current_balance_sek) < 0 ? 'text-rose-700' : 'text-slate-900'}">${formatKr(a.current_balance_sek, 0)}</span>
                        </div>
                      </div>
                    `;
                  }).join('')}
                </div>
              `}
            </div>
          `).join('')}
        </div>
      </div>
    `;
  }

  function renderChartsToolbar(win) {
    const curYm = currentYearMonth();
    const endYm = (win && win.end_month) ? String(win.end_month) : state.endMonth;
    const minYm = (win && win.available_months && win.available_months.min) ? String(win.available_months.min) : '';
    const maxYm = (win && win.available_months && win.available_months.max) ? String(win.available_months.max) : '';
    const rangeLabel = (win && win.range_label) ? String(win.range_label) : formatRangeFallback(endYm);
    const atMin = Boolean(minYm && endYm <= minYm);
    const atMax = Boolean(maxYm && endYm >= maxYm);
    const isNow = endYm === curYm;

    return `
      <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white px-4 py-2.5">
        <div class="flex flex-wrap items-center gap-2.5">
          <span class="text-xs font-semibold text-slate-700">Diagram</span>
          <div class="inline-flex rounded-lg border border-slate-200 bg-slate-50 p-0.5 text-xs" role="group" aria-label="Visningsläge för översiktsdiagram">
            <button type="button" data-dash-chart-mode="monthly"
              class="min-h-[34px] sm:min-h-0 rounded-md px-2.5 py-1 font-semibold transition-colors ${state.chartMode === 'monthly' ? 'bg-teal-700 text-white' : 'text-slate-600 hover:text-slate-900'}">
              Månadsvis
            </button>
            <button type="button" data-dash-chart-mode="r12"
              class="min-h-[34px] sm:min-h-0 rounded-md px-2.5 py-1 font-semibold transition-colors ${state.chartMode === 'r12' ? 'bg-teal-700 text-white' : 'text-slate-600 hover:text-slate-900'}">
              Rullande 12-mån snitt
            </button>
          </div>
        </div>

        <div class="flex flex-wrap items-center gap-2 text-xs">
          <span class="text-[11px] font-medium text-slate-500">12 mån t.o.m.</span>
          <div class="inline-flex items-center rounded-lg border border-slate-300 bg-white overflow-hidden">
            <button type="button" id="dash-chart-prev" ${atMin ? 'disabled' : ''} aria-label="Föregående månad"
              class="min-h-[34px] sm:min-h-0 px-2 py-1 text-sm font-semibold text-slate-600 hover:bg-slate-50 disabled:opacity-40 disabled:cursor-not-allowed">‹</button>
            <input type="month" id="dash-chart-end-month" value="${esc(endYm)}"
              ${minYm ? `min="${esc(minYm)}"` : ''} ${maxYm ? `max="${esc(maxYm)}"` : ''}
              aria-label="Slutmånad för 12-månadersfönster"
              class="min-h-[34px] sm:min-h-0 border-x border-slate-200 bg-white px-2 py-1 text-xs font-semibold tabular-nums text-slate-900 focus:outline-none">
            <button type="button" id="dash-chart-next" ${atMax ? 'disabled' : ''} aria-label="Nästa månad"
              class="min-h-[34px] sm:min-h-0 px-2 py-1 text-sm font-semibold text-slate-600 hover:bg-slate-50 disabled:opacity-40 disabled:cursor-not-allowed">›</button>
          </div>
          ${!isNow ? `
            <button type="button" id="dash-chart-now"
              class="min-h-[34px] sm:min-h-0 rounded-lg border border-teal-200 bg-teal-50 px-2.5 py-1 text-xs font-semibold text-teal-800 hover:bg-teal-100">
              Nu
            </button>
          ` : ''}
          <span class="inline-flex items-center rounded-full border border-slate-200 bg-slate-50 px-2.5 py-1 text-[11px] font-medium tabular-nums text-slate-600">${esc(rangeLabel)}</span>
        </div>
      </div>
    `;
  }

  function render() {
    const c = state.container;
    if (!c) return;

    if (state.loading && !state.data) {
      c.innerHTML = `
        <div class="space-y-5">
          ${renderControlsBar()}
          <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-5 gap-4">
            ${Array.from({ length: 5 }).map(() => '<div class="h-24 animate-pulse rounded-xl border border-slate-200 bg-white"></div>').join('')}
          </div>
          <div class="h-64 animate-pulse rounded-xl border border-slate-200 bg-white"></div>
        </div>
      `;
      bindEvents();
      return;
    }

    const d = state.data || {};
    const isR12 = state.chartMode === 'r12';
    const periodLabel = d.charts?.window?.period_label || d.charts?.window?.range_label || formatRangeFallback(state.endMonth);
    const nwForecastCount = Number(d.charts?.net_worth_series?.forecast_count ?? d.charts?.window?.forecast_count ?? 0);
    const cfTitle = isR12 ? 'Kassaflöde (Rullande 12-mån snitt)' : 'Kassaflöde &amp; Ackumulerad prognos';
    const cfSub = isR12
      ? `Genomsnitt per månad över rullande 12 månader · ${esc(periodLabel)}`
      : `Månadsvis utfall &amp; ackumulerad prognos · ${esc(periodLabel)}`;
    const nwTitle = isR12 ? 'Likviditet &amp; Nettoförmögenhet (Rullande 12-mån snitt)' : 'Likviditet &amp; Nettoförmögenhet';
    const nwSub = isR12
      ? `Genomsnitt per månad över rullande 12 månader · ${esc(periodLabel)}`
      : `${nwForecastCount > 0 ? 'Månadsslutsvärden &amp; budgetprognos' : 'Månadsslutsvärden'} · ${esc(periodLabel)}`;

    c.innerHTML = `
      <div class="space-y-5">
        ${renderControlsBar()}
        ${renderKpis(d.kpis || {})}

        <!-- Gemensam diagramsektion med valbart 12-månadersfönster & R12-växel -->
        <section class="space-y-3">
          ${renderChartsToolbar(d.charts?.window || null)}
          <div class="grid grid-cols-1 lg:grid-cols-2 gap-5">
            <div class="rounded-xl border border-slate-200 bg-white p-5 min-w-0">
              <h2 class="text-sm font-semibold text-slate-900">${cfTitle}</h2>
              <p class="text-[11px] text-slate-500 mb-2 tabular-nums">${cfSub}</p>
              <div id="dash-cashflow-chart" class="min-h-[270px]"></div>
            </div>
            <div class="rounded-xl border border-slate-200 bg-white p-5 min-w-0">
              <h2 class="text-sm font-semibold text-slate-900">${nwTitle}</h2>
              <p class="text-[11px] text-slate-500 mb-2 tabular-nums">${nwSub}</p>
              <div id="dash-networth-chart" class="min-h-[270px]"></div>
            </div>
          </div>
        </section>

        <div class="grid grid-cols-12 gap-5 items-start">
          <div class="col-span-12 xl:col-span-7 space-y-5">
            ${renderBudgetGroupsCard(d.budget_groups || [])}
          </div>
          <div class="col-span-12 xl:col-span-5 space-y-5">
            ${renderActionItemsCard(d.action_items || [])}
            ${renderAccountsCard(d.accounts_by_class || [])}
          </div>
        </div>
      </div>
    `;

    bindEvents();

    if (window.MinEkonomiCharts) {
      window.MinEkonomiCharts.renderCashflowChart(
        document.getElementById('dash-cashflow-chart'),
        d.charts?.monthly_cashflow || [],
        { mode: state.chartMode, r12Data: d.charts?.cashflow_r12 || [], chartKey: 'dash_cashflow', periodLabel }
      );
      window.MinEkonomiCharts.renderNetWorthChart(
        document.getElementById('dash-networth-chart'),
        d.charts?.net_worth_series || null,
        Boolean(state.filters.include_real_estate),
        Boolean(state.filters.include_pension),
        { mode: state.chartMode, chartKey: 'dash_networth', periodLabel }
      );
    }
  }

  function bindEvents() {
    const c = state.container;
    if (!c) return;

    document.getElementById('dash-year')?.addEventListener('change', (e) => {
      state.filters.year = Number(e.target.value);
      loadOverview();
    });
    c.querySelectorAll('[data-dash-period]').forEach((btn) => {
      btn.addEventListener('click', () => {
        state.filters.period_mode = btn.getAttribute('data-dash-period') || 'YTD';
        loadOverview();
      });
    });
    document.getElementById('dash-month')?.addEventListener('change', (e) => {
      state.filters.month = Number(e.target.value);
      loadOverview();
    });
    document.getElementById('dash-budget-version')?.addEventListener('change', (e) => {
      state.filters.budget_version = e.target.value;
      loadOverview();
    });
    document.getElementById('dash-extraordinary')?.addEventListener('change', (e) => {
      state.filters.include_extraordinary = e.target.checked;
      loadOverview();
    });
    document.getElementById('dash-real-estate')?.addEventListener('change', (e) => {
      state.filters.include_real_estate = e.target.checked;
      loadOverview();
    });
    document.getElementById('dash-pension')?.addEventListener('change', (e) => {
      state.filters.include_pension = e.target.checked;
      loadOverview();
    });
    c.querySelectorAll('[data-dash-chart-mode]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const nextMode = btn.getAttribute('data-dash-chart-mode') === 'r12' ? 'r12' : 'monthly';
        if (state.chartMode !== nextMode) {
          state.chartMode = nextMode;
          render();
        }
      });
    });
    document.getElementById('dash-chart-prev')?.addEventListener('click', () => {
      const next = shiftYearMonth(state.endMonth, -1);
      const minYm = state.data?.charts?.window?.available_months?.min || '';
      if (minYm && next < minYm) return;
      state.endMonth = next;
      loadOverview();
    });
    document.getElementById('dash-chart-next')?.addEventListener('click', () => {
      const next = shiftYearMonth(state.endMonth, 1);
      const maxYm = state.data?.charts?.window?.available_months?.max || '';
      if (maxYm && next > maxYm) return;
      state.endMonth = next;
      loadOverview();
    });
    document.getElementById('dash-chart-end-month')?.addEventListener('change', (e) => {
      const val = String(e.target.value || '').trim();
      if (/^\d{4}-(0[1-9]|1[0-2])$/.test(val)) {
        state.endMonth = val;
        loadOverview();
      }
    });
    document.getElementById('dash-chart-now')?.addEventListener('click', () => {
      state.endMonth = currentYearMonth();
      loadOverview();
    });
    document.getElementById('dash-ask-ai-btn')?.addEventListener('click', () => {
      if (typeof window.MinEkonomiApp.openChatDrawer === 'function') {
        window.MinEkonomiApp.openChatDrawer({ ...state.filters });
      }
    });
    c.querySelectorAll('[data-dash-group-toggle]').forEach((row) => {
      row.addEventListener('click', () => {
        const gid = Number(row.getAttribute('data-dash-group-toggle'));
        if (state.expandedGroups.has(gid)) {
          state.expandedGroups.delete(gid);
        } else {
          state.expandedGroups.add(gid);
        }
        render();
      });
    });
  }

  function mount(container) {
    state.container = container;
    loadOverview();
  }

  return { mount, getFilters: () => ({ ...state.filters }) };
})();
