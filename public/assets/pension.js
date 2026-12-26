'use strict';

/**
 * Min Ekonomi — Dedikerad Pensionsöversikt (/pension, Fas 2.2, v2.2.0)
 * Två flikar:
 *   1. Översikt & Innehav (Strikt filtrerad på egna + fullmaktsgivna PENSION-konton)
 *   2. Fullmakter & Delning (Ge/återkalla läsfullmakt READ_ONLY för egna pensionskonton)
 *
 * 100 % Vanilla JS IIFE (0 ES-moduler), feltolerant laddning med Promise.allSettled,
 * ApexCharts destroy-before-create och svensk talformatering (tabular-nums, −, NBSP).
 */
window.MinEkonomiPension = (() => {
  const state = {
    container: null,
    activeTab: 'overview', // overview | grants
    loading: false,
    overview: null,
    overviewError: null,
    grantsData: null,
    grantsError: null,
    ownerFilter: '', // '' = alla synliga ägare
    accountFilter: '', // '' = alla synliga konton
    sortKey: 'market_value_sek',
    sortDir: 'desc',
    charts: {
      alloc: null,
      history: null,
    },
    snapshotModal: null, // null | { account, saving }
    createAccountModal: null, // null | { saving }
    grantBusy: false,
  };

  function esc(val) {
    return window.MinEkonomiApp.escapeHtml(val);
  }

  function currentUser() {
    return window.MinEkonomiApp.getUser();
  }

  function isFamilyAdmin() {
    return currentUser()?.family_role === 'FAMILY_ADMIN';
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

  function formatSignedKr(value, decimals = 0) {
    const num = Number.parseFloat(String(value ?? '0'));
    if (!Number.isFinite(num) || num === 0) return formatKr(0, decimals);
    return (num > 0 ? '+' : '') + formatKr(num, decimals);
  }

  function formatPct(value, decimals = 2) {
    if (value === null || value === undefined || value === '') return '—';
    const num = Number.parseFloat(String(value));
    if (!Number.isFinite(num)) return '—';
    const sign = num > 0 ? '+' : (num < 0 ? '\u2212' : '');
    return `${sign}${Math.abs(num).toFixed(decimals).replace('.', ',')} %`;
  }

  function pctClass(value) {
    if (value === null || value === undefined || value === '') return 'text-slate-400';
    const num = Number.parseFloat(String(value));
    if (!Number.isFinite(num) || num === 0) return 'text-slate-600';
    return num > 0 ? 'text-emerald-600' : 'text-rose-600';
  }

  function formatQty(value) {
    const num = Number.parseFloat(String(value ?? '0'));
    if (!Number.isFinite(num)) return '0';
    const isWhole = Math.abs(num - Math.round(num)) < 0.00001;
    return isWhole
      ? Math.round(num).toLocaleString('sv-SE')
      : num.toLocaleString('sv-SE', { minimumFractionDigits: 2, maximumFractionDigits: 4 });
  }

  function rsiBadge(value) {
    if (value === null || value === undefined || value === '') return '<span class="text-slate-400">—</span>';
    const num = Number.parseFloat(String(value));
    if (!Number.isFinite(num)) return '<span class="text-slate-400">—</span>';
    const formatted = num.toFixed(1).replace('.', ',');
    if (num >= 70) {
      return `<span class="inline-flex rounded border border-rose-200 bg-rose-50 px-1.5 py-0.5 text-[11px] font-semibold tabular-nums text-rose-700" title="Överköpt (≥ 70)">${formatted}</span>`;
    }
    if (num <= 30) {
      return `<span class="inline-flex rounded border border-emerald-200 bg-emerald-50 px-1.5 py-0.5 text-[11px] font-semibold tabular-nums text-emerald-700" title="Översåld (≤ 30)">${formatted}</span>`;
    }
    return `<span class="text-xs tabular-nums text-slate-700">${formatted}</span>`;
  }

  function destroyCharts() {
    Object.keys(state.charts).forEach((k) => {
      if (state.charts[k]) {
        try {
          state.charts[k].destroy();
        } catch {
          // Ignorera
        }
        state.charts[k] = null;
      }
    });
  }

  async function loadAll() {
    if (!state.container) return;
    state.loading = true;
    state.overviewError = null;
    state.grantsError = null;
    destroyCharts();
    render();

    const qs = new URLSearchParams();
    if (state.ownerFilter) qs.set('owner_user_id', String(state.ownerFilter));
    if (state.accountFilter) qs.set('account_id', String(state.accountFilter));
    const ovUrl = `/api/pension/overview.php${qs.toString() ? `?${qs.toString()}` : ''}`;

    const [ovRes, grRes] = await Promise.allSettled([
      window.MinEkonomiApp.apiFetch(ovUrl),
      window.MinEkonomiApp.apiFetch('/api/accounts/pension-grants.php'),
    ]);

    if (ovRes.status === 'fulfilled') {
      state.overview = ovRes.value?.data || null;
    } else {
      state.overviewError = {
        message: ovRes.reason?.message || 'Kunde inte hämta pensionsöversikten.',
        errorId: ovRes.reason?.errorId || null,
      };
    }

    if (grRes.status === 'fulfilled') {
      state.grantsData = grRes.value?.data || null;
    } else {
      state.grantsError = {
        message: grRes.reason?.message || 'Kunde inte hämta fullmaktsöversikten.',
        errorId: grRes.reason?.errorId || null,
      };
    }

    state.loading = false;
    render();
  }

  function ownerBadge(acc) {
    if (acc.is_owner) {
      return '<span class="inline-flex items-center rounded-full border border-teal-200 bg-teal-50 px-2 py-0.5 text-[10px] font-semibold text-teal-800">Mitt konto</span>';
    }
    return `<span class="inline-flex items-center rounded-full border border-indigo-200 bg-indigo-50 px-2 py-0.5 text-[10px] font-semibold text-indigo-800">Delat av ${esc(acc.owner_name || 'familjemedlem')}</span>`;
  }

  function sortHoldings(list) {
    const key = state.sortKey;
    const dir = state.sortDir === 'asc' ? 1 : -1;
    const numericKeys = new Set([
      'quantity', 'avg_cost_sek', 'current_price_sek', 'market_value_sek',
      'unrealized_pnl_sek', 'change_1v_pct', 'change_1m_pct', 'rsi_14', 'weight_pct',
    ]);
    return [...list].sort((a, b) => {
      if (numericKeys.has(key)) {
        const av = a[key] === null || a[key] === undefined || a[key] === '' ? Number.NEGATIVE_INFINITY : Number.parseFloat(String(a[key]));
        const bv = b[key] === null || b[key] === undefined || b[key] === '' ? Number.NEGATIVE_INFINITY : Number.parseFloat(String(b[key]));
        if (av === bv) return String(a.name || '').localeCompare(String(b.name || ''), 'sv');
        return (av > bv ? 1 : -1) * dir;
      }
      return String(a[key] || '').localeCompare(String(b[key] || ''), 'sv') * dir;
    });
  }

  function sortTh(label, key, align = 'right') {
    const active = state.sortKey === key;
    const arrow = active ? (state.sortDir === 'asc' ? ' ▲' : ' ▼') : '';
    const alignCls = align === 'left' ? 'text-left' : 'text-right';
    return `<th class="px-3 py-2.5 ${alignCls} cursor-pointer select-none hover:text-slate-900 ${active ? 'text-teal-800' : ''}" data-p-sort="${key}">${esc(label)}${arrow}</th>`;
  }

  function renderErrorBanner(err, retryId) {
    if (!err) return '';
    return `
      <div class="rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-xs text-rose-900 flex flex-wrap items-center justify-between gap-2">
        <div>
          <strong>Kunde inte ladda data:</strong> ${esc(err.message)}
          ${err.errorId ? `<span class="ml-1 font-mono text-[11px] text-rose-700">(${esc(err.errorId)})</span>` : ''}
        </div>
        ${retryId ? `<button type="button" id="${retryId}" class="rounded-lg border border-rose-300 bg-white px-3 py-1 font-semibold text-rose-800 hover:bg-rose-100">Försök igen</button>` : ''}
      </div>
    `;
  }

  function render() {
    const c = state.container;
    if (!c) return;
    destroyCharts();

    const grantsCount = (state.grantsData?.own_accounts || []).length;
    const tabs = [
      { id: 'overview', label: 'Översikt & Innehav' },
      { id: 'grants', label: 'Fullmakter & Delning', count: grantsCount },
    ];

    let bodyHtml = '';
    if (state.loading && !state.overview && !state.grantsData) {
      bodyHtml = `
        <div class="space-y-4 animate-pulse">
          <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4">
            <div class="h-24 rounded-xl border border-slate-200 bg-white"></div>
            <div class="h-24 rounded-xl border border-slate-200 bg-white"></div>
            <div class="h-24 rounded-xl border border-slate-200 bg-white"></div>
            <div class="h-24 rounded-xl border border-slate-200 bg-white"></div>
          </div>
          <div class="h-64 rounded-xl border border-slate-200 bg-white"></div>
        </div>
      `;
    } else if (state.activeTab === 'grants') {
      bodyHtml = renderGrantsTab();
    } else {
      bodyHtml = renderOverviewTab();
    }

    c.innerHTML = `
      <div class="space-y-5">
        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 pb-3">
          <div class="flex flex-wrap items-center gap-1.5">
            ${tabs.map((t) => {
              const active = state.activeTab === t.id;
              return `
                <button type="button" data-pension-tab="${t.id}"
                  class="inline-flex items-center gap-2 rounded-lg px-3.5 py-2 text-xs font-semibold transition-colors ${
                    active
                      ? 'bg-teal-700 text-white'
                      : 'border border-slate-200 bg-white text-slate-700 hover:bg-slate-50'
                  }">
                  <span>${esc(t.label)}</span>
                  ${t.count !== undefined ? `
                    <span class="rounded-full px-1.5 py-0.5 text-[11px] tabular-nums ${active ? 'bg-teal-800 text-teal-50' : 'bg-slate-100 text-slate-600'}">${t.count}</span>
                  ` : ''}
                </button>
              `;
            }).join('')}
          </div>

          <div class="flex flex-wrap items-center gap-2">
            <button type="button" id="pension-ask-ai-btn"
              class="inline-flex items-center gap-1.5 rounded-lg border border-indigo-200 bg-indigo-50 px-3 py-2 text-xs font-semibold text-indigo-700 hover:bg-indigo-100">
              <span>Fråga AI om min pension</span>
            </button>
            <button type="button" id="pension-new-account-btn"
              class="rounded-lg bg-teal-700 px-3.5 py-2 text-xs font-semibold text-white hover:bg-teal-800">
              + Nytt pensionskonto
            </button>
          </div>
        </div>

        ${bodyHtml}
      </div>

      ${renderSnapshotModal()}
      ${renderCreateAccountModal()}
    `;

    bindEvents();

    if (state.activeTab === 'overview' && state.overview && !state.overviewError) {
      renderCharts(state.overview);
    }
  }

  function renderOverviewTab() {
    if (state.overviewError && !state.overview) {
      return renderErrorBanner(state.overviewError, 'pension-retry-btn');
    }

    const d = state.overview || {};
    const k = d.kpis || {};
    const owners = Array.isArray(d.owners) ? d.owners : [];
    const accounts = Array.isArray(d.accounts) ? d.accounts : [];
    const rawHoldings = Array.isArray(d.holdings) ? d.holdings : [];
    const holdings = sortHoldings(rawHoldings);

    const hasAnyPension = Number(k.total_account_count || 0) > 0;
    const secUnrealNum = Number.parseFloat(k.securities_unrealized_sek || '0');
    const secUnrealCls = secUnrealNum >= 0 ? 'text-emerald-600' : 'text-rose-600';

    if (!hasAnyPension) {
      return `
        ${renderErrorBanner(state.overviewError, 'pension-retry-btn')}
        <div class="rounded-xl border border-slate-200 bg-white p-10 text-center space-y-4">
          <div class="mx-auto flex h-12 w-12 items-center justify-center rounded-xl border border-teal-100 bg-teal-50 text-teal-700">
            <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z" />
            </svg>
          </div>
          <div class="max-w-lg mx-auto space-y-1.5">
            <h2 class="text-base font-semibold text-slate-900">Inga privata pensionskonton ännu</h2>
            <p class="text-xs leading-relaxed text-slate-500">
              Pensionskonton är <strong>strikt privata som standard</strong> — inte ens familjeadministratören ser dina pensionskonton om du inte själv ger läsfullmakt under fliken <em>Fullmakter &amp; Delning</em>.
            </p>
          </div>
          <div class="flex flex-wrap items-center justify-center gap-2.5">
            <button type="button" id="pension-empty-new-btn" class="rounded-lg bg-teal-700 px-4 py-2 text-xs font-semibold text-white hover:bg-teal-800">
              + Lägg till pensionskonto
            </button>
            <a href="/import" data-spa-link class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50">
              Importera Avanza CSV eller MinPension-saldo →
            </a>
          </div>
        </div>
      `;
    }

    return `
      <div class="space-y-5">
        ${renderErrorBanner(state.overviewError, 'pension-retry-btn')}

        <!-- Integritetsinfo & ägarfilter -->
        <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white px-4 py-3">
          <div class="flex flex-wrap items-center gap-1.5 text-xs">
            <span class="font-medium text-slate-500 mr-1">Visa ägare:</span>
            <button type="button" data-owner-filter=""
              class="rounded-full border px-3 py-1 font-semibold transition-colors ${!state.ownerFilter ? 'border-teal-700 bg-teal-700 text-white' : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-100'}">
              Alla synliga <span class="ml-1 tabular-nums opacity-80">${k.total_account_count || 0}</span>
            </button>
            ${owners.map((o) => {
              const active = String(state.ownerFilter) === String(o.user_id);
              return `
                <button type="button" data-owner-filter="${o.user_id}"
                  class="rounded-full border px-3 py-1 font-semibold transition-colors ${active ? 'border-teal-700 bg-teal-700 text-white' : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-100'}">
                  ${esc(o.is_self ? 'Mina konton' : o.display_name)} <span class="ml-1 tabular-nums opacity-80">${o.account_count}</span>
                </button>
              `;
            }).join('')}
          </div>
          <div class="text-[11px] text-slate-500">
            Privata pensionskonton hålls isolerade från familjens ordinarie översikt och nyhetssvep.
          </div>
        </div>

        <!-- 4 KPI-kort -->
        <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4">
          <div class="rounded-xl border border-teal-200 bg-teal-50/40 p-5">
            <div class="text-xs font-medium uppercase tracking-wider text-teal-900">Totalt pensionskapital</div>
            <div class="mt-2 text-2xl font-bold tabular-nums text-slate-900">${formatKr(k.total_pension_sek || 0, 0)}</div>
            <div class="mt-1 text-xs tabular-nums text-teal-800">${k.filtered_account_count || 0} konton i urvalet (egna: ${k.own_account_count || 0}, delade: ${k.granted_account_count || 0})</div>
          </div>

          <div class="rounded-xl border border-slate-200 bg-white p-5">
            <div class="text-xs font-medium uppercase tracking-wider text-slate-500">Värdepapperspension</div>
            <div class="mt-2 text-2xl font-bold tabular-nums text-slate-900">${formatKr(k.securities_pension_sek || 0, 0)}</div>
            <div class="mt-1 text-xs font-semibold tabular-nums ${secUnrealCls}">
              ${Number.parseFloat(k.securities_cost_basis_sek || '0') > 0
                ? `${formatSignedKr(k.securities_unrealized_sek || 0, 0)} (${formatPct(k.securities_unrealized_pct || 0)})`
                : 'Importera innehav för avkastning'}
            </div>
          </div>

          <div class="rounded-xl border border-slate-200 bg-white p-5">
            <div class="text-xs font-medium uppercase tracking-wider text-slate-500">Saldobaserad pension</div>
            <div class="mt-2 text-2xl font-bold tabular-nums text-slate-900">${formatKr(k.balance_pension_sek || 0, 0)}</div>
            <div class="mt-1 text-xs text-slate-500">MinPension, Alecta, AMF m.fl.</div>
          </div>

          <div class="rounded-xl border border-slate-200 bg-white p-5">
            <div class="text-xs font-medium uppercase tracking-wider text-slate-500">Likvida medel</div>
            <div class="mt-2 text-2xl font-bold tabular-nums text-slate-900">${formatKr(k.cash_sek || 0, 0)}</div>
            <div class="mt-1 text-xs tabular-nums text-slate-500">${rawHoldings.length} aktiva innehav i värdepapperskonton</div>
          </div>
        </div>

        <!-- Kontomatris & Grafer -->
        <div class="grid grid-cols-12 gap-5 items-start">
          <div class="col-span-12 xl:col-span-5 rounded-xl border border-slate-200 bg-white p-5 space-y-3">
            <div class="flex items-center justify-between">
              <h2 class="text-sm font-semibold text-slate-900">Pensionskonton (${accounts.length})</h2>
              ${state.accountFilter ? '<button type="button" id="pension-clear-acc-btn" class="text-xs font-medium text-teal-700 hover:underline">Visa alla</button>' : ''}
            </div>
            <div class="space-y-2.5">
              ${accounts.map((a) => {
                const selected = String(state.accountFilter) === String(a.id);
                const uNum = Number.parseFloat(a.unrealized_pnl_sek || '0');
                const uCls = uNum >= 0 ? 'text-emerald-600' : 'text-rose-600';
                return `
                  <div class="rounded-xl border p-3.5 transition-colors ${selected ? 'border-teal-600 bg-teal-50/50' : 'border-slate-200 bg-white hover:bg-slate-50'}">
                    <div class="flex items-start justify-between gap-2 cursor-pointer" data-pension-select-acc="${a.id}">
                      <div class="min-w-0">
                        <div class="flex flex-wrap items-center gap-1.5">
                          <span class="text-sm font-semibold text-slate-900 truncate">${esc(a.display_name)}</span>
                          ${a.account_number_masked ? `<span class="text-xs text-slate-400 tabular-nums">(${esc(a.account_number_masked)})</span>` : ''}
                        </div>
                        <div class="mt-1 flex flex-wrap items-center gap-1.5">
                          <span class="text-[11px] text-slate-500">${esc(a.institution)}</span>
                          ${ownerBadge(a)}
                        </div>
                      </div>
                      <span class="text-sm font-bold tabular-nums text-slate-900 whitespace-nowrap">${formatKr(a.total_value_sek, 0)}</span>
                    </div>
                    <div class="mt-2 flex flex-wrap items-center justify-between gap-2 border-t border-slate-100 pt-2 text-[11px] text-slate-500 tabular-nums">
                      <div>
                        ${a.is_securities_account ? `
                          <span>${a.holdings_count} innehav · Likvid ${formatKr(a.cash_balance_sek, 0)}</span>
                          ${a.unrealized_pnl_sek !== null ? `<span class="ml-1.5 font-semibold ${uCls}">${formatSignedKr(a.unrealized_pnl_sek, 0)} (${formatPct(a.unrealized_pnl_pct)})</span>` : ''}
                        ` : `
                          <span>Saldobaserad · Per ${esc(a.last_updated_date || '—')}</span>
                        `}
                      </div>
                      ${a.is_owner ? `
                        <button type="button" data-pension-update-bal="${a.id}" class="font-semibold text-teal-700 hover:underline">
                          Uppdatera saldo
                        </button>
                      ` : '<span class="text-slate-400">Endast läsning</span>'}
                    </div>
                  </div>
                `;
              }).join('')}
            </div>
          </div>

          <div class="col-span-12 xl:col-span-7 grid grid-cols-1 lg:grid-cols-2 gap-5">
            <div class="rounded-xl border border-slate-200 bg-white p-5">
              <h2 class="text-sm font-semibold text-slate-900 mb-1">Fördelning per tillgångsslag</h2>
              <p class="text-[11px] text-slate-500 mb-2">Aktier, fonder, ETF/certifikat, likvid och saldobaserad pension.</p>
              <div id="pension-alloc-chart" class="h-60"></div>
            </div>

            <div class="rounded-xl border border-slate-200 bg-white p-5">
              <h2 class="text-sm font-semibold text-slate-900 mb-1">Kapitalutveckling (SEK)</h2>
              <p class="text-[11px] text-slate-500 mb-2">Utan dubbelräkning mellan importerade innehav och manuella snapshots.</p>
              <div id="pension-history-chart" class="h-60"></div>
            </div>
          </div>
        </div>

        <!-- Innehavstabell (endast pension) -->
        <div class="rounded-xl border border-slate-200 bg-white overflow-hidden">
          <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 bg-slate-50/70 px-4 py-3">
            <div>
              <h2 class="text-sm font-semibold text-slate-900">Innehav i pensionskonton (${holdings.length})</h2>
              <p class="text-[11px] text-slate-500">Klicka på ett värdepapper för detaljvy, kurshistorik och kvartalsrapporter.</p>
            </div>
            <a href="/import" data-spa-link class="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50">
              Importera Avanza CSV →
            </a>
          </div>
          ${holdings.length === 0 ? `
            <div class="p-8 text-center text-xs text-slate-500">
              Inga värdepappersinnehav registrerade på valda pensionskonton ännu. Saldobaserade konton (t.ex. MinPension, Alecta, AMF) visas i kortet ovan.
            </div>
          ` : `
            <div class="overflow-x-auto">
              <table class="min-w-full divide-y divide-slate-200 text-xs">
                <thead class="bg-slate-50 text-[11px] font-medium uppercase tracking-wider text-slate-500">
                  <tr>
                    ${sortTh('Värdepapper', 'name', 'left')}
                    ${sortTh('Antal', 'quantity')}
                    ${sortTh('GAV', 'avg_cost_sek')}
                    ${sortTh('Kurs', 'current_price_sek')}
                    ${sortTh('1V', 'change_1v_pct')}
                    ${sortTh('1M', 'change_1m_pct')}
                    ${sortTh('RSI(14)', 'rsi_14')}
                    <th class="px-3 py-2.5 text-left font-medium">Värdering</th>
                    ${sortTh('Marknadsvärde', 'market_value_sek')}
                    ${sortTh('Orealiserat', 'unrealized_pnl_sek')}
                    ${sortTh('Andel', 'weight_pct')}
                  </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 bg-white">
                  ${holdings.map((h) => {
                    const uNum = Number.parseFloat(h.unrealized_pnl_sek || '0');
                    const uCls = uNum >= 0 ? 'text-emerald-600' : 'text-rose-600';
                    return `
                      <tr data-pension-open-asset="${h.id}" class="cursor-pointer hover:bg-teal-50/40">
                        <td class="px-4 py-3">
                          <div class="font-semibold text-slate-900">${esc(h.name)}</div>
                          <div class="text-[11px] text-slate-400 tabular-nums">${esc(h.isin || h.ticker || '—')} · ${esc(h.currency || 'SEK')}${h.sector_name ? ` · ${esc(h.sector_name)}` : ''}</div>
                        </td>
                        <td class="px-3 py-3 text-right font-medium tabular-nums text-slate-800">${formatQty(h.quantity)}</td>
                        <td class="px-3 py-3 text-right tabular-nums text-slate-700">${formatKr(h.avg_cost_sek, 2)}</td>
                        <td class="px-3 py-3 text-right tabular-nums text-slate-700">${h.current_price_sek ? formatKr(h.current_price_sek, 2) : '—'}</td>
                        <td class="px-3 py-3 text-right font-medium tabular-nums ${pctClass(h.change_1v_pct)}">${formatPct(h.change_1v_pct, 1)}</td>
                        <td class="px-3 py-3 text-right font-medium tabular-nums ${pctClass(h.change_1m_pct)}">${formatPct(h.change_1m_pct, 1)}</td>
                        <td class="px-3 py-3 text-right">${rsiBadge(h.rsi_14)}</td>
                        <td class="px-3 py-2.5">
                          ${(() => {
                            if (!window.MinEkonomiValuationGauge?.renderValuationGauge) return '<span class="text-slate-400">—</span>';
                            const lv = h.latest_valuation || null;
                            const valObj = lv ? {
                              negMin: Number(lv.neg_min),
                              negMax: Number(lv.neg_max),
                              neuMax: Number(lv.neutral_max),
                              posMax: Number(lv.pos_max),
                              currency: lv.valuation_currency || h.currency || 'SEK',
                              basis: lv.period_label || 'Senaste rapport',
                            } : null;
                            const r52 = h.range_52w ? { low: Number(h.range_52w.low), high: Number(h.range_52w.high) } : null;
                            if (!valObj && !r52) return '<span class="text-slate-400">—</span>';
                            return window.MinEkonomiValuationGauge.renderValuationGauge(
                              {
                                assetType: h.asset_type,
                                currentPrice: h.current_price_native,
                                currency: h.currency || 'SEK',
                                valuation: valObj,
                                range52W: r52,
                                valuationBasis: lv?.period_label || '',
                              },
                              { compact: true }
                            );
                          })()}
                        </td>
                        <td class="px-3 py-3 text-right font-semibold tabular-nums text-slate-900">${formatKr(h.market_value_sek, 0)}</td>
                        <td class="px-3 py-3 text-right font-semibold tabular-nums ${uCls}">
                          ${formatSignedKr(h.unrealized_pnl_sek, 0)}
                          <div class="text-[10px]">${formatPct(h.unrealized_pnl_pct)}</div>
                        </td>
                        <td class="px-3 py-3 text-right tabular-nums text-slate-500">${esc(String(h.weight_pct ?? '0').replace('.', ','))} %</td>
                      </tr>
                    `;
                  }).join('')}
                </tbody>
              </table>
            </div>
          `}
        </div>
      </div>
    `;
  }

  function renderGrantsTab() {
    if (state.grantsError && !state.grantsData) {
      return renderErrorBanner(state.grantsError, 'pension-retry-btn');
    }

    const g = state.grantsData || {};
    const ownAccounts = Array.isArray(g.own_accounts) ? g.own_accounts : [];
    const familyMembers = Array.isArray(g.other_members) ? g.other_members : (Array.isArray(g.family_members) ? g.family_members : []);
    const activeGrants = Array.isArray(g.granted_by_me) ? g.granted_by_me : [];
    const receivedGrants = Array.isArray(g.granted_to_me) ? g.granted_to_me : [];

    const hasGrant = (accountId, userId) => activeGrants.some(
      (gr) => Number(gr.account_id) === Number(accountId) && Number(gr.granted_to_user_id) === Number(userId)
    );

    const otherMembers = familyMembers.filter((m) => Number(m.user_id || m.id) !== Number(currentUser()?.id));

    return `
      <div class="space-y-5">
        ${renderErrorBanner(state.grantsError, 'pension-retry-btn')}

        <div class="rounded-xl border border-teal-200 bg-teal-50/50 px-4 py-3 text-xs text-teal-950">
          <strong>Integritet &amp; fullmakter (READ_ONLY):</strong> Alla pensionskonton är helt privata som standard. Du väljer själv vilka familjemedlemmar som ska få läsbehörighet till dina konton. En fullmakt ger aldrig rätt att ändra konton, transaktioner eller saldon.
        </div>

        <!-- Snabbknappar: Mina pensionskonton -->
        <div class="rounded-xl border border-slate-200 bg-white overflow-hidden">
          <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 bg-slate-50/70 px-5 py-3.5">
            <div>
              <h2 class="text-sm font-semibold text-slate-900">Mina pensionskonton &amp; delning (${ownAccounts.length})</h2>
              <p class="text-[11px] text-slate-500">Ge eller återkalla läsfullmakt per konto eller för alla dina pensionskonton på en gång.</p>
            </div>
          </div>

          ${ownAccounts.length === 0 ? `
            <div class="p-8 text-center text-xs text-slate-500">
              Du äger inga pensionskonton ännu. Klicka på <strong>+ Nytt pensionskonto</strong> för att komma igång.
            </div>
          ` : otherMembers.length === 0 ? `
            <div class="p-8 text-center text-xs text-slate-500">
              Det finns inga andra aktiva familjemedlemmar att dela dina pensionskonton med ännu. Bjud in en familjemedlem under <em>Inställningar → Familjemedlemmar</em>.
            </div>
          ` : `
            <div class="p-5 space-y-4">
              <div class="flex flex-wrap items-center gap-2 rounded-lg border border-slate-200 bg-slate-50 p-3 text-xs">
                <span class="font-semibold text-slate-700 mr-1">Dela / återkalla alla mina (${ownAccounts.length}) konton:</span>
                ${otherMembers.map((m) => {
                  const uid = Number(m.user_id || m.id);
                  const nm = m.display_name || m.email;
                  return `
                    <div class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-2.5 py-1.5">
                      <span class="font-medium text-slate-800">${esc(nm)}</span>
                      <button type="button" data-bulk-grant="grant" data-target-user="${uid}" ${state.grantBusy ? 'disabled' : ''}
                        class="rounded border border-emerald-200 bg-emerald-50 px-2 py-0.5 text-[11px] font-semibold text-emerald-700 hover:bg-emerald-100 disabled:opacity-50">
                        Dela alla
                      </button>
                      <button type="button" data-bulk-grant="revoke" data-target-user="${uid}" ${state.grantBusy ? 'disabled' : ''}
                        class="rounded border border-rose-200 bg-rose-50 px-2 py-0.5 text-[11px] font-semibold text-rose-700 hover:bg-rose-100 disabled:opacity-50">
                        Återkalla alla
                      </button>
                    </div>
                  `;
                }).join('')}
              </div>

              <div class="overflow-x-auto rounded-lg border border-slate-200">
                <table class="min-w-full divide-y divide-slate-200 text-xs">
                  <thead class="bg-slate-50 text-[11px] font-medium uppercase tracking-wider text-slate-500">
                    <tr>
                      <th class="px-4 py-2.5 text-left">Pensionskonto</th>
                      ${otherMembers.map((m) => `<th class="px-4 py-2.5 text-center">${esc(m.display_name || m.email)}</th>`).join('')}
                    </tr>
                  </thead>
                  <tbody class="divide-y divide-slate-100 bg-white">
                    ${ownAccounts.map((acc) => `
                      <tr>
                        <td class="px-4 py-3">
                          <div class="font-semibold text-slate-900">${esc(acc.display_name)} ${acc.account_number_masked ? `<span class="font-normal text-slate-400 tabular-nums">(${esc(acc.account_number_masked)})</span>` : ''}</div>
                          <div class="text-[11px] text-slate-500">${esc(acc.institution)} · ${formatKr(acc.current_balance_sek ?? acc.total_value_sek ?? 0, 0)}</div>
                        </td>
                        ${otherMembers.map((m) => {
                          const uid = Number(m.user_id || m.id);
                          const granted = hasGrant(acc.id, uid);
                          return `
                            <td class="px-4 py-3 text-center">
                              <button type="button"
                                data-toggle-grant="${granted ? 'revoke' : 'grant'}"
                                data-account-id="${acc.id}"
                                data-target-user="${uid}"
                                ${state.grantBusy ? 'disabled' : ''}
                                class="inline-flex items-center gap-1.5 rounded-full border px-3 py-1 text-[11px] font-semibold transition-colors disabled:opacity-50 ${
                                  granted
                                    ? 'border-emerald-200 bg-emerald-50 text-emerald-800 hover:bg-rose-50 hover:border-rose-200 hover:text-rose-700'
                                    : 'border-slate-200 bg-white text-slate-600 hover:border-teal-300 hover:bg-teal-50 hover:text-teal-800'
                                }">
                                ${granted ? '✓ Delat (läs)' : 'Privat — Dela'}
                              </button>
                            </td>
                          `;
                        }).join('')}
                      </tr>
                    `).join('')}
                  </tbody>
                </table>
              </div>
            </div>
          `}
        </div>

        <!-- Konton delade med mig -->
        <div class="rounded-xl border border-slate-200 bg-white overflow-hidden">
          <div class="border-b border-slate-200 bg-slate-50/70 px-5 py-3.5">
            <h2 class="text-sm font-semibold text-slate-900">Pensionskonton delade med mig (${receivedGrants.length})</h2>
            <p class="text-[11px] text-slate-500">Konton där en annan familjemedlem har gett dig läsfullmakt.</p>
          </div>
          ${receivedGrants.length === 0 ? `
            <div class="p-6 text-center text-xs text-slate-400">Inga andra familjemedlemmars pensionskonton är delade med dig.</div>
          ` : `
            <div class="divide-y divide-slate-100">
              ${receivedGrants.map((rg) => `
                <div class="flex flex-wrap items-center justify-between gap-2 px-5 py-3 text-xs">
                  <div>
                    <span class="font-semibold text-slate-900">${esc(rg.display_name)}</span>
                    ${rg.account_number_masked ? `<span class="ml-1 text-slate-400 tabular-nums">(${esc(rg.account_number_masked)})</span>` : ''}
                    <span class="ml-2 text-slate-500">${esc(rg.institution)}</span>
                  </div>
                  <div class="flex items-center gap-2">
                    <span class="rounded-full border border-indigo-200 bg-indigo-50 px-2.5 py-0.5 text-[10px] font-semibold text-indigo-800">
                      Ägs av ${esc(rg.owner_name || 'Familjemedlem')} · READ_ONLY
                    </span>
                  </div>
                </div>
              `).join('')}
            </div>
          `}
        </div>
      </div>
    `;
  }

  function renderSnapshotModal() {
    const m = state.snapshotModal;
    if (!m || !m.account) return '';
    const a = m.account;
    const today = new Date().toISOString().slice(0, 10);
    return `
      <div class="fixed inset-0 z-50 flex items-center justify-center drawer-backdrop p-4">
        <div class="w-full max-w-md rounded-xl border border-slate-200 bg-white p-6 shadow-xl">
          <div class="flex items-center justify-between">
            <h3 class="text-base font-semibold text-slate-900">Uppdatera pensionssaldo</h3>
            <button type="button" data-close-pension-modals class="rounded p-1 text-slate-400 hover:bg-slate-100">✕</button>
          </div>
          <p class="mt-1 text-xs text-slate-500">${esc(a.display_name)} (${esc(a.institution)})</p>
          <form id="pension-snapshot-form" class="mt-4 space-y-3.5">
            <input type="hidden" name="account_id" value="${a.id}">
            <div>
              <label class="block text-xs font-medium text-slate-600">Datum</label>
              <input type="date" name="date" required value="${today}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm tabular-nums">
            </div>
            <div>
              <label class="block text-xs font-medium text-slate-600">Nytt saldo (SEK)</label>
              <input type="text" inputmode="decimal" name="balance_sek" required value="${esc(a.total_value_sek || '0.00')}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-right text-sm tabular-nums">
            </div>
            <div>
              <label class="block text-xs font-medium text-slate-600">Notering (valfri)</label>
              <input type="text" name="note" placeholder="t.ex. MinPension / Alecta årsbesked" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
            </div>
            <div class="flex justify-end gap-2 border-t border-slate-100 pt-3">
              <button type="button" data-close-pension-modals class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50">Avbryt</button>
              <button type="submit" ${m.saving ? 'disabled' : ''} class="rounded-lg bg-teal-700 px-4 py-2 text-xs font-semibold text-white hover:bg-teal-800 disabled:opacity-50">
                ${m.saving ? 'Sparar…' : 'Spara saldo'}
              </button>
            </div>
          </form>
        </div>
      </div>
    `;
  }

  function renderCreateAccountModal() {
    const m = state.createAccountModal;
    if (!m) return '';
    const admin = isFamilyAdmin();
    const members = state.grantsData?.family_members || state.grantsData?.other_members || [];
    const selfId = Number(currentUser()?.id || 0);
    const allOwnerOpts = members.some((x) => Number(x.user_id || x.id) === selfId)
      ? members
      : [{ user_id: selfId, display_name: currentUser()?.display_name || currentUser()?.email || 'Jag' }, ...members];

    return `
      <div class="fixed inset-0 z-50 flex items-center justify-center drawer-backdrop p-4">
        <div class="w-full max-w-md rounded-xl border border-slate-200 bg-white p-6 shadow-xl">
          <div class="flex items-center justify-between">
            <h3 class="text-base font-semibold text-slate-900">Nytt pensionskonto</h3>
            <button type="button" data-close-pension-modals class="rounded p-1 text-slate-400 hover:bg-slate-100">✕</button>
          </div>
          <p class="mt-1 text-xs text-slate-500">Kontot skapas som <strong>PENSION</strong> och är strikt privat för vald ägare tills ägaren själv ger läsfullmakt.</p>
          <form id="pension-create-acc-form" class="mt-4 space-y-3">
            <div>
              <label class="block text-xs font-medium text-slate-600">Visningsnamn *</label>
              <input type="text" name="display_name" required placeholder="t.ex. Tjänstepension Avanza, Alecta ITP1" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
            </div>
            <div>
              <label class="block text-xs font-medium text-slate-600">Institut / Bolag *</label>
              <input type="text" name="institution" required placeholder="t.ex. Avanza, MinPension, Alecta, AMF" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
            </div>
            ${admin && allOwnerOpts.length > 1 ? `
              <div>
                <label class="block text-xs font-medium text-slate-600">Ägare (familjemedlem) *</label>
                <select name="owner_user_id" required class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm">
                  ${allOwnerOpts.map((u) => {
                    const uid = Number(u.user_id || u.id);
                    return `<option value="${uid}" ${uid === selfId ? 'selected' : ''}>${esc(u.display_name || u.email)}${uid === selfId ? ' (jag)' : ''}</option>`;
                  }).join('')}
                </select>
                <p class="mt-1 text-[11px] text-amber-700">Obs: Väljer du en annan familjemedlem blir kontot helt privat för denne tills fullmakt ges.</p>
              </div>
            ` : `<input type="hidden" name="owner_user_id" value="${selfId}">`}
            <div>
              <label class="block text-xs font-medium text-slate-600">Kontonummer / Försäkringsnr (krypteras, valfritt)</label>
              <input type="text" name="account_number" autocomplete="off" placeholder="Krypteras med AES-256-GCM" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm tabular-nums">
            </div>
            <div class="grid grid-cols-2 gap-3">
              <div>
                <label class="block text-xs font-medium text-slate-600">Ingående saldo (kr)</label>
                <input type="text" inputmode="decimal" name="opening_balance_sek" value="0.00" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-right text-sm tabular-nums">
              </div>
              <div>
                <label class="block text-xs font-medium text-slate-600">Ingående datum</label>
                <input type="date" name="opening_balance_date" value="${new Date().toISOString().slice(0, 10)}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm tabular-nums">
              </div>
            </div>
            <div class="flex justify-end gap-2 border-t border-slate-100 pt-3">
              <button type="button" data-close-pension-modals class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50">Avbryt</button>
              <button type="submit" ${m.saving ? 'disabled' : ''} class="rounded-lg bg-teal-700 px-4 py-2 text-xs font-semibold text-white hover:bg-teal-800 disabled:opacity-50">
                ${m.saving ? 'Skapar…' : 'Skapa pensionskonto'}
              </button>
            </div>
          </form>
        </div>
      </div>
    `;
  }

  function renderCharts(d) {
    if (typeof window.ApexCharts === 'undefined') return;

    const allocEl = document.getElementById('pension-alloc-chart');
    const alloc = Array.isArray(d.allocation_by_asset_class) ? d.allocation_by_asset_class : [];
    if (allocEl) {
      if (alloc.length === 0) {
        allocEl.innerHTML = '<div class="flex h-full items-center justify-center text-xs text-slate-400">Ingen fördelning att visa ännu.</div>';
      } else {
        state.charts.alloc = new window.ApexCharts(allocEl, {
          chart: { type: 'donut', height: 235, fontFamily: 'Inter, sans-serif' },
          labels: alloc.map((x) => x.label),
          series: alloc.map((x) => Number(x.value_sek || 0)),
          colors: ['#0F766E', '#2563EB', '#7C3AED', '#64748B', '#D97706'],
          legend: { position: 'bottom', fontSize: '11px' },
          dataLabels: { enabled: true, formatter: (val) => `${Math.round(val)} %` },
          tooltip: { y: { formatter: (v) => formatKr(v, 0) } },
        });
        state.charts.alloc.render();
      }
    }

    const histEl = document.getElementById('pension-history-chart');
    const hist = d.history_series || { labels: [], total_sek: [] };
    if (histEl) {
      if (!Array.isArray(hist.labels) || hist.labels.length === 0) {
        histEl.innerHTML = '<div class="flex h-full items-center justify-center text-xs text-slate-400">Ingen historik ännu — uppdatera saldo eller importera transaktioner.</div>';
      } else {
        state.charts.history = new window.ApexCharts(histEl, {
          chart: { type: 'area', height: 235, toolbar: { show: false }, fontFamily: 'Inter, sans-serif' },
          series: [{ name: 'Pensionskapital', data: hist.total_sek || [] }],
          colors: ['#0F766E'],
          fill: { type: 'gradient', gradient: { opacityFrom: 0.35, opacityTo: 0.05 } },
          stroke: { width: 2.5, curve: 'smooth' },
          dataLabels: { enabled: false },
          xaxis: { categories: hist.labels, labels: { style: { fontSize: '10px', colors: '#64748B' } } },
          yaxis: { labels: { formatter: (v) => formatKr(v, 0), style: { fontSize: '10px', colors: '#64748B' } } },
          grid: { borderColor: '#E2E8F0', strokeDashArray: 4 },
          tooltip: { y: { formatter: (v) => formatKr(v, 0) } },
        });
        state.charts.history.render();
      }
    }
  }

  function bindEvents() {
    const c = state.container;
    if (!c) return;

    c.querySelectorAll('[data-pension-tab]').forEach((btn) => {
      btn.addEventListener('click', () => {
        state.activeTab = btn.getAttribute('data-pension-tab') || 'overview';
        render();
      });
    });

    document.getElementById('pension-retry-btn')?.addEventListener('click', () => loadAll());

    document.getElementById('pension-ask-ai-btn')?.addEventListener('click', () => {
      if (window.MinEkonomiApp?.openChatDrawer) {
        window.MinEkonomiApp.openChatDrawer({
          include_pension: true,
          pension_only: true,
        });
      }
    });

    const openCreateModal = () => {
      state.createAccountModal = { saving: false };
      render();
    };
    document.getElementById('pension-new-account-btn')?.addEventListener('click', openCreateModal);
    document.getElementById('pension-empty-new-btn')?.addEventListener('click', openCreateModal);

    c.querySelectorAll('[data-close-pension-modals]').forEach((btn) => {
      btn.addEventListener('click', () => {
        state.snapshotModal = null;
        state.createAccountModal = null;
        render();
      });
    });

    c.querySelectorAll('[data-owner-filter]').forEach((btn) => {
      btn.addEventListener('click', () => {
        state.ownerFilter = btn.getAttribute('data-owner-filter') || '';
        state.accountFilter = '';
        loadAll();
      });
    });

    document.getElementById('pension-clear-acc-btn')?.addEventListener('click', () => {
      state.accountFilter = '';
      loadAll();
    });

    c.querySelectorAll('[data-pension-select-acc]').forEach((el) => {
      el.addEventListener('click', () => {
        const aid = el.getAttribute('data-pension-select-acc') || '';
        state.accountFilter = state.accountFilter === aid ? '' : aid;
        loadAll();
      });
    });

    c.querySelectorAll('[data-pension-update-bal]').forEach((btn) => {
      btn.addEventListener('click', (e) => {
        e.stopPropagation();
        const aid = Number(btn.getAttribute('data-pension-update-bal'));
        const acc = (state.overview?.accounts || []).find((a) => Number(a.id) === aid);
        if (acc) {
          state.snapshotModal = { account: acc, saving: false };
          render();
        }
      });
    });

    c.querySelectorAll('[data-p-sort]').forEach((th) => {
      th.addEventListener('click', () => {
        const key = th.getAttribute('data-p-sort');
        if (!key) return;
        if (state.sortKey === key) {
          state.sortDir = state.sortDir === 'asc' ? 'desc' : 'asc';
        } else {
          state.sortKey = key;
          state.sortDir = key === 'name' ? 'asc' : 'desc';
        }
        render();
      });
    });

    c.querySelectorAll('[data-pension-open-asset]').forEach((row) => {
      row.addEventListener('click', () => {
        const aid = row.getAttribute('data-pension-open-asset');
        if (aid) window.MinEkonomiApp.navigate(`/investments/asset/${aid}`);
      });
    });

    document.getElementById('pension-snapshot-form')?.addEventListener('submit', async (e) => {
      e.preventDefault();
      if (!state.snapshotModal) return;
      const fd = new FormData(e.target);
      state.snapshotModal.saving = true;
      render();
      try {
        await window.MinEkonomiApp.apiFetch('/api/accounts/snapshots.php', {
          method: 'POST',
          body: {
            account_id: Number(fd.get('account_id')),
            type: 'SNAPSHOT',
            date: String(fd.get('date') || ''),
            balance_sek: String(fd.get('balance_sek') || '').trim(),
            note: String(fd.get('note') || '').trim(),
          },
        });
        state.snapshotModal = null;
        window.MinEkonomiApp.toast('Pensionssaldot uppdaterades.', 'success');
        await loadAll();
      } catch (err) {
        if (state.snapshotModal) state.snapshotModal.saving = false;
        window.MinEkonomiApp.toast(err.message || 'Kunde inte uppdatera saldot.', 'error');
        render();
      }
    });

    document.getElementById('pension-create-acc-form')?.addEventListener('submit', async (e) => {
      e.preventDefault();
      if (!state.createAccountModal) return;
      const fd = new FormData(e.target);
      state.createAccountModal.saving = true;
      render();
      try {
        const res = await window.MinEkonomiApp.apiFetch('/api/accounts/index.php', {
          method: 'POST',
          body: {
            account_category: 'PENSION',
            display_name: String(fd.get('display_name') || '').trim(),
            institution: String(fd.get('institution') || '').trim(),
            owner_user_id: Number(fd.get('owner_user_id') || 0) || undefined,
            account_number: String(fd.get('account_number') || '').trim(),
            opening_balance_sek: String(fd.get('opening_balance_sek') || '0').trim(),
            opening_balance_date: String(fd.get('opening_balance_date') || '').trim() || null,
            include_in_net_worth: true,
          },
        });
        state.createAccountModal = null;
        const privNotice = res?.data?.private_to_owner
          ? ' Kontot är nu privat för vald ägare tills fullmakt ges.'
          : '';
        window.MinEkonomiApp.toast(`Pensionskontot skapades.${privNotice}`, 'success');
        await loadAll();
      } catch (err) {
        if (state.createAccountModal) state.createAccountModal.saving = false;
        window.MinEkonomiApp.toast(err.message || 'Kunde inte skapa pensionskontot.', 'error');
        render();
      }
    });

    const performGrant = async (body) => {
      if (state.grantBusy) return;
      state.grantBusy = true;
      render();
      try {
        const res = await window.MinEkonomiApp.apiFetch('/api/accounts/pension-grants.php', {
          method: 'POST',
          body,
        });
        state.grantsData = res?.data || state.grantsData;
        window.MinEkonomiApp.toast(
          body.action === 'grant' ? 'Läsfullmakt aktiverad.' : 'Läsfullmakt återkallad.',
          'success'
        );
      } catch (err) {
        window.MinEkonomiApp.toast(err.message || 'Kunde inte uppdatera fullmakt.', 'error');
      } finally {
        state.grantBusy = false;
        render();
      }
    };

    c.querySelectorAll('[data-toggle-grant]').forEach((btn) => {
      btn.addEventListener('click', () => {
        performGrant({
          action: btn.getAttribute('data-toggle-grant'),
          scope: 'SINGLE',
          account_id: Number(btn.getAttribute('data-account-id')),
          target_user_id: Number(btn.getAttribute('data-target-user')),
        });
      });
    });

    c.querySelectorAll('[data-bulk-grant]').forEach((btn) => {
      btn.addEventListener('click', () => {
        performGrant({
          action: btn.getAttribute('data-bulk-grant'),
          scope: 'ALL_OWN_PENSION',
          target_user_id: Number(btn.getAttribute('data-target-user')),
        });
      });
    });
  }

  function mount(container) {
    state.container = container;
    loadAll();
  }

  return { mount };
})();
