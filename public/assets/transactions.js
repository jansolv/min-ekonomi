'use strict';

/**
 * Min Ekonomi — Transaktioner & Granskningskö (/transactions)
 * Nordisk Fintech (PC-först >= 1280px, tabular-nums, svensk talformatering).
 */
window.MinEkonomiTransactions = (() => {
  const state = {
    loading: false,
    tab: 'all', // all | review | extraordinary | transfers
    filters: {
      q: '',
      account_id: '',
      category_id: '',
      category_group_id: '',
      date_from: '',
      date_to: '',
      year: '',
      month: '',
      include_extraordinary: '',
      needs_review: '',
      source: '',
      min_amount: '',
      max_amount: '',
      abs_amount: false,
    },
    sort: {
      sort_by: 'date',
      sort_dir: 'desc',
    },
    drilldownContext: null, // { from: 'dashboard' }
    mode: 'BANK', // BANK | INVESTMENT
    selectedAccount: null,
    page: 1,
    transactions: [],
    counts: { all: 0, review: 0, extraordinary: 0, transfers: 0 },
    pagination: { total: 0, page: 1, per_page: 50, pages: 1 },
    accounts: [],
    categoryTree: [],
    flatCategories: [],
    selectedIds: new Set(),
    expandedSplits: new Set(),
    // Modaler & popovers
    categoryPickerTxId: null,
    categoryPickerAnchor: null, // { left, top, bottom, width }
    categorySearch: '',
    extraModal: null, // { tx }
    splitModal: null, // { tx, rows: [{category_id, amount_sek, note, is_extraordinary, extraordinary_note}] }
    ruleModal: null,  // { tx }
    costBasisModal: null, // { tx, lastEdited: 'total' | 'unit', saving: false }
    lastRecategorizeResult: null,
    container: null,
  };

  function esc(val) {
    return window.MinEkonomiApp.escapeHtml(val);
  }

  function formatKr(value, decimals = 2) {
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

  function formatNumberSv(value, decimals = 2) {
    const num = Number.parseFloat(String(value ?? '0'));
    if (!Number.isFinite(num)) return '0';
    const isNeg = num < 0;
    const abs = Math.abs(num);
    const fixed = abs.toFixed(decimals);
    const [intPart, decPart] = fixed.split('.');
    const grouped = intPart.replace(/\B(?=(\d{3})+(?!\d))/g, '\u00A0');
    const sign = isNeg ? '\u2212' : '';
    return decimals > 0 ? `${sign}${grouped},${decPart}` : `${sign}${grouped}`;
  }

  function formatQtySv(value) {
    const num = Number.parseFloat(String(value ?? '0'));
    if (!Number.isFinite(num) || num === 0) return '—';
    const isWhole = Math.abs(num - Math.round(num)) < 0.00001;
    if (isWhole) {
      return formatNumberSv(Math.round(num), 0);
    }
    return num.toLocaleString('sv-SE', { minimumFractionDigits: 2, maximumFractionDigits: 4 }).replace('-', '\u2212');
  }

  function toCents(val) {
    const str = String(val ?? '0')
      .replace(/\u2212/g, '-')
      .replace(/[\s\u00A0\u202F]/g, '')
      .replace(',', '.');
    const num = Number.parseFloat(str);
    if (!Number.isFinite(num)) return 0;
    return Math.round(num * 100);
  }

  function centsToDecimalStr(cents) {
    const sign = cents < 0 ? '-' : '';
    const abs = Math.abs(cents);
    const whole = Math.floor(abs / 100);
    const dec = String(abs % 100).padStart(2, '0');
    return `${sign}${whole}.${dec}`;
  }

  function flattenCategories(tree) {
    const list = [];
    for (const g of tree || []) {
      for (const c of g.categories || []) {
        list.push({
          id: c.id,
          name: c.name,
          group_id: g.id,
          group_name: g.name,
          flow_type: g.flow_type,
          label: `${g.name} › ${c.name}`,
        });
      }
    }
    return list;
  }

  function defaultFilters() {
    return {
      q: '',
      account_id: '',
      category_id: '',
      category_group_id: '',
      date_from: '',
      date_to: '',
      year: '',
      month: '',
      include_extraordinary: '',
      needs_review: '',
      source: '',
      min_amount: '',
      max_amount: '',
      abs_amount: false,
    };
  }

  function hasActiveFilters() {
    const f = state.filters;
    return Boolean(
      f.q || f.account_id || f.category_id || f.category_group_id
      || f.date_from || f.date_to || f.year || f.month
      || f.include_extraordinary || f.needs_review || f.source
      || f.min_amount || f.max_amount || f.abs_amount
      || state.sort.sort_by !== 'date' || state.sort.sort_dir !== 'desc'
    );
  }

  function defaultDirForColumn(colKey) {
    return ['date', 'amount', 'quantity', 'price'].includes(colKey) ? 'desc' : 'asc';
  }

  function renderSortableTh(colKey, label, align = 'left', extraClass = '') {
    const isActive = state.sort.sort_by === colKey;
    const ariaSort = isActive ? (state.sort.sort_dir === 'asc' ? 'ascending' : 'descending') : 'none';
    const icon = isActive ? (state.sort.sort_dir === 'asc' ? '↑' : '↓') : '↕';
    const alignCls = align === 'right' ? 'text-right' : 'text-left';
    const btnJustify = align === 'right' ? 'justify-end ml-auto' : 'justify-start';
    const iconCls = isActive ? 'text-teal-700 font-bold' : 'text-slate-400';
    return `<th class="px-3 py-3 ${alignCls} ${extraClass}" aria-sort="${ariaSort}">
      <button type="button" data-sort-col="${esc(colKey)}" class="th-sort-btn ${btnJustify} ${isActive ? 'text-teal-800' : ''}">
        <span>${esc(label)}</span>
        <span class="th-sort-icon ${iconCls}" aria-hidden="true">${icon}</span>
      </button>
    </th>`;
  }

  function resetFiltersAndReload() {
    state.drilldownContext = null;
    state.filters = defaultFilters();
    state.sort = { sort_by: 'date', sort_dir: 'desc' };
    state.page = 1;
    if (window.location.search) {
      window.history.replaceState({}, '', '/transactions');
    }
    loadData(false);
  }

  async function loadData(includeMeta = false) {
    if (!state.container) return;
    state.loading = true;
    render();

    try {
      const qs = new URLSearchParams();
      qs.set('tab', state.tab);
      qs.set('page', String(state.page));
      qs.set('per_page', '50');
      qs.set('sort_by', state.sort.sort_by || 'date');
      qs.set('sort_dir', state.sort.sort_dir || 'desc');
      if (includeMeta || state.categoryTree.length === 0) {
        qs.set('include_meta', '1');
      }
      for (const [k, v] of Object.entries(state.filters)) {
        if (k === 'abs_amount') {
          if (v) qs.set('abs_amount', '1');
        } else if (v) {
          qs.set(k, String(v));
        }
      }

      const res = await window.MinEkonomiApp.apiFetch(`/api/transactions/index.php?${qs.toString()}`);
      const d = res.data || {};
      state.mode = d.mode || 'BANK';
      state.selectedAccount = d.selected_account || null;
      state.transactions = d.transactions || [];
      state.counts = d.counts || { all: 0, review: 0, extraordinary: 0, transfers: 0 };
      state.pagination = d.pagination || { total: 0, page: 1, per_page: 50, pages: 1 };
      if (d.sort_by) state.sort.sort_by = d.sort_by;
      if (d.sort_dir) state.sort.sort_dir = d.sort_dir;

      if (d.accounts) state.accounts = d.accounts;
      if (d.category_tree) {
        state.categoryTree = d.category_tree;
        state.flatCategories = flattenCategories(d.category_tree);
      }
      state.selectedIds.clear();
    } catch (err) {
      window.MinEkonomiApp.toast(err.message || 'Kunde inte hämta transaktioner.', 'error');
    } finally {
      state.loading = false;
      render();
    }
  }

  function renderStatusBadges(tx) {
    const badges = [];

    if (tx.is_internal_transfer) {
      badges.push('<span class="inline-flex items-center gap-1 rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-medium text-slate-600">⇄ Intern överföring</span>');
    } else if (tx.is_split) {
      const cnt = (tx.splits || []).length;
      const expanded = state.expandedSplits.has(tx.id);
      badges.push(`
        <button type="button" data-toggle-split="${tx.id}"
          class="inline-flex items-center gap-1 rounded-full border border-teal-600/40 bg-teal-50/70 px-2 py-0.5 text-[11px] font-semibold text-teal-800 hover:bg-teal-100">
          ✂ Splittad (${cnt}) ${expanded ? '▴' : '▾'}
        </button>
      `);
    } else if (tx.is_ambiguous) {
      const reason = tx.ai_suggestion?.reason || 'Tvetydig leverantör (kräver manuell kontroll av belopp/bostad)';
      badges.push(`<span title="${esc(reason)}" class="inline-flex items-center rounded-full bg-amber-50 border border-amber-200 px-2 py-0.5 text-[11px] font-medium text-amber-800">Tvetydig</span>`);
    } else if (tx.categorization_source === 'AUTO_RULE') {
      badges.push('<span class="inline-flex items-center rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-medium text-slate-600">Regel</span>');
    } else if (tx.categorization_source === 'AI_PENDING' || tx.categorization_source === 'AI_AUTO') {
      const conf = tx.ai_suggestion?.confidence_pct ?? 0;
      const reason = tx.ai_suggestion?.reason || 'AI-förslag baserat på historik och kategoriträd';
      const label = conf > 0 ? `AI ${conf} %` : 'AI-förslag';
      badges.push(`<span title="${esc(reason)}" class="inline-flex items-center rounded-full bg-indigo-50 border border-indigo-200 px-2 py-0.5 text-[11px] font-medium text-indigo-700 tabular-nums">${esc(label)}</span>`);
    } else if (tx.categorization_source === 'MANUAL') {
      badges.push('<span class="inline-flex items-center rounded-full bg-emerald-50 px-2 py-0.5 text-[11px] font-medium text-emerald-700">Verifierad</span>');
    } else {
      badges.push('<span class="inline-flex items-center rounded-full bg-rose-50 px-2 py-0.5 text-[11px] font-medium text-rose-700">Okategoriserad</span>');
    }

    if (tx.is_extraordinary) {
      badges.push(`<span title="${esc(tx.extraordinary_note || 'Extraordinär engångspost')}" class="inline-flex items-center rounded-full bg-violet-50 border border-violet-200 px-2 py-0.5 text-[11px] font-medium text-violet-700">⚡ Extraordinär</span>`);
    }

    return badges.join(' ');
  }

  function renderCategoryOptions(selectedId, inactiveFallback = null) {
    let html = '<option value="">Välj kategori…</option>';
    let foundSelected = false;
    let bodyHtml = '';
    for (const g of state.categoryTree) {
      const activeCats = (g.categories || []).filter((c) => c.is_active !== false);
      if (activeCats.length === 0) continue;
      bodyHtml += `<optgroup label="${esc(g.name)}">`;
      for (const c of activeCats) {
        const isSel = Number(selectedId) === Number(c.id);
        if (isSel) foundSelected = true;
        bodyHtml += `<option value="${c.id}" ${isSel ? 'selected' : ''}>${esc(c.name)}</option>`;
      }
      bodyHtml += '</optgroup>';
    }
    if (inactiveFallback && Number(inactiveFallback.id) > 0 && Number(selectedId) === Number(inactiveFallback.id) && !foundSelected) {
      html += `<option value="${esc(inactiveFallback.id)}" selected disabled>${esc(inactiveFallback.name || 'Kategori')} (Inaktiv — välj aktiv)</option>`;
    }
    return html + bodyHtml;
  }

  function render() {
    const container = state.container;
    if (!container) return;

    const tabs = [
      { id: 'all', label: 'Alla transaktioner', count: state.counts.all },
      { id: 'review', label: 'Att granska', count: state.counts.review, warn: state.counts.review > 0 },
      { id: 'extraordinary', label: 'Extraordinära', count: state.counts.extraordinary },
      { id: 'transfers', label: 'Interna överföringar', count: state.counts.transfers },
    ];

    const isInvestmentMode = state.mode === 'INVESTMENT';
    const selectedCount = state.selectedIds.size;
    const recatBanner = !isInvestmentMode && window.MinEkonomiRecategorizeModal
      ? window.MinEkonomiRecategorizeModal.renderResultBanner(state.lastRecategorizeResult, 'dismiss-tx-recat-banner')
      : '';

    const invAcctLabel = state.selectedAccount
      ? `${esc(state.selectedAccount.display_name)}${state.selectedAccount.account_number_masked ? ` (${esc(state.selectedAccount.account_number_masked)})` : ''}`
      : 'Avanza-konto';

    container.innerHTML = `
      <div class="space-y-4">
        ${state.drilldownContext ? `
          <div class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-teal-200 bg-teal-50/70 px-4 py-2 text-xs text-teal-900">
            <div class="flex items-center gap-2">
              <a href="/" data-spa-link class="font-semibold text-teal-800 hover:underline">← Tillbaka till Ekonomiöversikt</a>
              <span class="text-teal-400">·</span>
              <span>Filtrerade transaktioner från drill-down${state.filters.year ? ` (${esc(state.filters.year)}${state.filters.month ? '-' + String(state.filters.month).padStart(2, '0') : ''})` : ''}</span>
            </div>
            <button type="button" id="clear-drilldown-btn" class="rounded border border-teal-300 bg-white px-2.5 py-1 text-[11px] font-semibold text-teal-800 hover:bg-teal-50">
              Rensa filter
            </button>
          </div>
        ` : ''}
        <!-- Flikar & Toppåtgärder -->
        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 pb-3">
          <div class="flex flex-wrap items-center gap-1.5">
            ${tabs.map((t) => {
              const active = !isInvestmentMode && state.tab === t.id;
              return `
                <button type="button" data-tx-tab="${t.id}" ${isInvestmentMode ? 'disabled' : ''}
                  class="inline-flex items-center gap-2 rounded-lg px-3.5 py-2 text-xs font-semibold transition-colors ${
                    isInvestmentMode
                      ? 'bg-slate-50 border border-slate-200 text-slate-400 cursor-not-allowed'
                      : (active
                          ? 'bg-teal-700 text-white'
                          : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-50')
                  }">
                  <span>${esc(t.label)}</span>
                  <span class="rounded-full px-1.5 py-0.5 text-[11px] tabular-nums ${
                    active
                      ? 'bg-teal-800 text-teal-50'
                      : (t.warn && !isInvestmentMode ? 'bg-amber-100 text-amber-800' : 'bg-slate-100 text-slate-600')
                  }">${t.count}</span>
                </button>
              `;
            }).join('')}
          </div>

          <div class="flex flex-wrap items-center gap-2">
            ${isInvestmentMode ? `
              <span class="inline-flex items-center rounded-full border border-teal-200 bg-teal-50 px-2.5 py-1 text-xs font-semibold text-teal-800">
                Investering (skrivskyddad)
              </span>
              <a href="/investments" data-spa-link
                class="rounded-lg bg-teal-700 px-3.5 py-2 text-xs font-semibold text-white hover:bg-teal-800">
                Gå till Investeringar →
              </a>
            ` : `
              ${selectedCount > 0 ? `
                <button type="button" id="batch-approve-btn"
                  class="rounded-lg bg-emerald-600 px-3 py-2 text-xs font-semibold text-white hover:bg-emerald-700">
                  ✓ Godkänn markerade (${selectedCount})
                </button>
              ` : ''}
              <button type="button" id="tx-recategorize-btn"
                class="rounded-lg border border-teal-300 bg-teal-50 px-3 py-2 text-xs font-semibold text-teal-800 hover:bg-teal-100">
                Kör om regler
              </button>
              <button type="button" id="rerun-pipeline-btn"
                class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50">
                Kör regler &amp; AI på okategoriserade
              </button>
            `}
          </div>
        </div>

        ${recatBanner}

        ${isInvestmentMode ? `
          <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-teal-200 bg-teal-50/70 px-4 py-3 text-xs text-teal-900">
            <div class="flex items-center gap-2.5">
              <span class="inline-flex items-center rounded-full bg-teal-700 px-2 py-0.5 text-[11px] font-semibold text-white">Investering</span>
              <span>
                Visar värdepapperstransaktioner för detta Avanza-konto (<strong>${invAcctLabel}</strong>). För GAV, innehav och avkastning, gå till
                <a href="/investments" data-spa-link class="font-semibold text-teal-800 underline hover:text-teal-950">Investeringar →</a>
              </span>
            </div>
            <span class="text-[11px] text-teal-700">Skrivskyddat läge · Räknas ej i månadsbudget</span>
          </div>
        ` : ''}

        <!-- Sök- och filterrad (2-rads layout, Nordisk Fintech) -->
        <form id="tx-filter-form" class="space-y-2.5 rounded-xl border border-slate-200 bg-white p-3.5">
          <div class="grid grid-cols-12 gap-2.5">
            <div class="col-span-5">
              <input type="text" id="filter-q" value="${esc(state.filters.q)}" placeholder="${isInvestmentMode ? 'Sök värdepapper, ISIN, typ…' : 'Sök beskrivning, kategori, anteckning…'}"
                class="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm text-slate-900 placeholder:text-slate-400 focus:border-teal-600 focus:outline-none">
            </div>
            <div class="col-span-3">
              <select id="filter-account" class="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm text-slate-900 focus:border-teal-600 focus:outline-none">
                <option value="">Alla konton</option>
                ${state.accounts.map((a) => `
                  <option value="${a.id}" ${String(state.filters.account_id) === String(a.id) ? 'selected' : ''}>
                    ${esc(a.display_name)}${a.account_number_masked ? ' (' + esc(a.account_number_masked) + ')' : ''}
                  </option>
                `).join('')}
              </select>
            </div>
            <div class="col-span-2">
              <select id="filter-category" ${isInvestmentMode ? 'disabled' : ''} class="w-full rounded-lg border border-slate-300 px-2.5 py-1.5 text-sm focus:border-teal-600 focus:outline-none ${isInvestmentMode ? 'bg-slate-100 text-slate-400 cursor-not-allowed' : 'bg-white text-slate-900'}">
                <option value="">${isInvestmentMode ? 'Ej tillgängligt (Avanza)' : 'Alla kategorier'}</option>
                ${state.categoryTree.map((g) => `
                  <optgroup label="${esc(g.name)}">
                    ${(g.categories || []).map((c) => `
                      <option value="${c.id}" ${String(state.filters.category_id) === String(c.id) ? 'selected' : ''}>${esc(c.name)}</option>
                    `).join('')}
                  </optgroup>
                `).join('')}
              </select>
            </div>
            <div class="col-span-2">
              <select id="filter-source" ${isInvestmentMode ? 'disabled' : ''} class="w-full rounded-lg border border-slate-300 px-2.5 py-1.5 text-sm focus:border-teal-600 focus:outline-none ${isInvestmentMode ? 'bg-slate-100 text-slate-400 cursor-not-allowed' : 'bg-white text-slate-900'}">
                <option value="">${isInvestmentMode ? 'Investering (skrivskyddad)' : 'Alla statusar'}</option>
                <option value="UNASSIGNED" ${state.filters.source === 'UNASSIGNED' ? 'selected' : ''}>Okategoriserad</option>
                <option value="AI_PENDING" ${state.filters.source === 'AI_PENDING' ? 'selected' : ''}>AI / Tvetydig</option>
                <option value="AUTO_RULE" ${state.filters.source === 'AUTO_RULE' ? 'selected' : ''}>Regel</option>
                <option value="MANUAL" ${state.filters.source === 'MANUAL' ? 'selected' : ''}>Manuell</option>
              </select>
            </div>
          </div>
          <div class="grid grid-cols-12 items-center gap-2.5">
            <div class="col-span-4 flex gap-1.5">
              <input type="date" id="filter-from" value="${esc(state.filters.date_from)}" title="Från datum" aria-label="Från datum"
                class="w-1/2 rounded-lg border border-slate-300 px-2 py-1.5 text-xs tabular-nums text-slate-900 focus:border-teal-600 focus:outline-none">
              <input type="date" id="filter-to" value="${esc(state.filters.date_to)}" title="Till datum" aria-label="Till datum"
                class="w-1/2 rounded-lg border border-slate-300 px-2 py-1.5 text-xs tabular-nums text-slate-900 focus:border-teal-600 focus:outline-none">
            </div>
            <div class="col-span-3 flex gap-1.5">
              <input type="text" id="filter-min-amount" inputmode="decimal" value="${esc(state.filters.min_amount)}" placeholder="Min kr" title="Min belopp (SEK)" aria-label="Min belopp"
                class="w-1/2 rounded-lg border border-slate-300 px-2.5 py-1.5 text-right text-xs tabular-nums text-slate-900 placeholder:text-left placeholder:text-slate-400 focus:border-teal-600 focus:outline-none">
              <input type="text" id="filter-max-amount" inputmode="decimal" value="${esc(state.filters.max_amount)}" placeholder="Max kr" title="Max belopp (SEK)" aria-label="Max belopp"
                class="w-1/2 rounded-lg border border-slate-300 px-2.5 py-1.5 text-right text-xs tabular-nums text-slate-900 placeholder:text-left placeholder:text-slate-400 focus:border-teal-600 focus:outline-none">
            </div>
            <div class="col-span-2">
              <label title="Filtrera oavsett plus/minus" class="inline-flex items-center gap-1.5 text-xs font-medium text-slate-700 cursor-pointer select-none whitespace-nowrap">
                <input type="checkbox" id="filter-abs-amount" ${state.filters.abs_amount ? 'checked' : ''} class="rounded border-slate-300 text-teal-700 focus:ring-teal-600">
                <span>Absolutbelopp (±)</span>
              </label>
            </div>
            <div class="col-span-3 flex items-center justify-end gap-2">
              <button type="button" id="filter-reset-btn" ${hasActiveFilters() ? '' : 'disabled'}
                class="rounded-lg border px-3 py-1.5 text-xs font-semibold transition-colors ${
                  hasActiveFilters()
                    ? 'border-slate-300 bg-white text-slate-700 hover:bg-slate-50'
                    : 'border-slate-200 bg-slate-50 text-slate-400 cursor-not-allowed'
                }">
                Nollställ
              </button>
              <button type="submit" class="rounded-lg bg-teal-700 px-4 py-1.5 text-xs font-semibold text-white hover:bg-teal-800">
                Filtrera
              </button>
            </div>
          </div>
        </form>

        <!-- Transaktionstabell -->
        <div class="overflow-hidden rounded-xl border border-slate-200 bg-white">
          ${state.loading ? `
            <div class="p-8 space-y-3 animate-pulse">
              <div class="h-4 w-1/3 rounded bg-slate-200"></div>
              <div class="h-8 w-full rounded bg-slate-100"></div>
              <div class="h-8 w-full rounded bg-slate-100"></div>
            </div>
          ` : state.transactions.length === 0 ? `
            <div class="p-12 text-center">
              <p class="text-sm font-medium text-slate-700">${isInvestmentMode ? 'Inga värdepapperstransaktioner hittades för detta Avanza-konto.' : 'Inga transaktioner matchar aktuellt filter.'}</p>
              <p class="mt-1 text-xs text-slate-500">Importera ${isInvestmentMode ? 'Avanza CSV' : 'banktransaktioner'} under <a href="/import" data-spa-link class="text-teal-700 underline">Import &amp; Avstämning</a> eller ändra filter.</p>
            </div>
          ` : isInvestmentMode ? `
            <table class="min-w-full divide-y divide-slate-200 text-sm">
              <thead class="bg-slate-50 text-xs font-medium uppercase tracking-wider text-slate-500">
                <tr>
                  ${renderSortableTh('date', 'Datum', 'left')}
                  ${renderSortableTh('description', 'Värdepapper / Beskrivning', 'left')}
                  ${renderSortableTh('status', 'Transaktionstyp', 'left')}
                  ${renderSortableTh('quantity', 'Antal', 'right', 'tabular-nums')}
                  ${renderSortableTh('price', 'Kurs', 'right', 'tabular-nums')}
                  ${renderSortableTh('amount', 'Belopp (SEK)', 'right', 'tabular-nums')}
                </tr>
              </thead>
              <tbody class="divide-y divide-slate-100 bg-white">
                ${state.transactions.map((tx) => renderInvestmentTransactionRow(tx)).join('')}
              </tbody>
            </table>
          ` : `
            <table class="min-w-full divide-y divide-slate-200 text-sm">
              <thead class="bg-slate-50 text-xs font-medium uppercase tracking-wider text-slate-500">
                <tr>
                  <th class="w-9 px-3 py-3 text-left">
                    <input type="checkbox" id="tx-select-all" class="rounded border-slate-300 text-teal-700 focus:ring-teal-600">
                  </th>
                  ${renderSortableTh('date', 'Datum', 'left')}
                  ${renderSortableTh('account', 'Konto', 'left')}
                  ${renderSortableTh('description', 'Beskrivning', 'left')}
                  ${renderSortableTh('category', 'Kategori', 'left')}
                  ${renderSortableTh('status', 'Status', 'left')}
                  ${renderSortableTh('amount', 'Belopp', 'right', 'tabular-nums')}
                  <th class="px-3 py-3 text-right">Åtgärder</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-slate-100 bg-white">
                ${state.transactions.map((tx) => renderTransactionRow(tx)).join('')}
              </tbody>
            </table>
          `}

          <!-- Paginering -->
          ${state.pagination.pages > 1 ? `
            <div class="flex items-center justify-between border-t border-slate-200 bg-slate-50 px-4 py-2.5 text-xs text-slate-600">
              <span class="tabular-nums">Visar sida ${state.pagination.page} av ${state.pagination.pages} (${state.pagination.total} st)</span>
              <div class="flex gap-1.5">
                <button type="button" data-page="${state.pagination.page - 1}" ${state.pagination.page <= 1 ? 'disabled' : ''}
                  class="rounded border border-slate-300 bg-white px-2.5 py-1 font-medium disabled:opacity-40">Föregående</button>
                <button type="button" data-page="${state.pagination.page + 1}" ${state.pagination.page >= state.pagination.pages ? 'disabled' : ''}
                  class="rounded border border-slate-300 bg-white px-2.5 py-1 font-medium disabled:opacity-40">Nästa</button>
              </div>
            </div>
          ` : ''}
        </div>
      </div>

      ${renderModals()}
    `;

    bindEvents();
  }

  function parseSvDecimalInput(raw) {
    const clean = String(raw ?? '').trim().replace(/[\u00A0\u202F\s]|kr|SEK/gi, '').replace(',', '.');
    if (clean === '') return null;
    if (!/^\d+(?:\.\d+)?$/.test(clean)) return NaN;
    return Number.parseFloat(clean);
  }

  function renderInKindCostPill(tx) {
    if (!tx || !tx.is_external_in_kind_deposit) return '';
    const isManual = String(tx.cost_basis_source || '').toUpperCase() === 'MANUAL';
    const effVal = tx.effective_cost_basis_sek !== null && tx.effective_cost_basis_sek !== undefined
      ? tx.effective_cost_basis_sek
      : '0';
    const label = `Anskaffning: ${formatKr(effVal, 0)} · ${isManual ? 'Manuellt' : 'Auto'}`;
    const pillCls = isManual
      ? 'border-teal-200 bg-teal-50 text-teal-800'
      : 'border-slate-200 bg-slate-50 text-slate-700';
    return `
      <div class="mt-1 flex flex-wrap items-center gap-1">
        <span class="inline-flex items-center rounded-full border px-2 py-0.5 text-[10px] font-medium tabular-nums ${pillCls}">${esc(label)}</span>
        ${tx.can_edit_cost_basis ? `<button type="button" data-edit-cost-basis="${tx.id}" title="Justera anskaffningsvärde" class="inline-flex h-5 w-5 items-center justify-center rounded border border-slate-200 bg-white text-[11px] leading-none text-slate-600 hover:border-teal-300 hover:text-teal-800" aria-label="Justera anskaffningsvärde">✎</button>` : ''}
      </div>
    `;
  }

  function renderInvestmentTransactionRow(tx) {
    const amtNum = Number.parseFloat(tx.amount_sek || '0');
    const amtCls = amtNum > 0 ? 'text-emerald-700' : (amtNum < 0 ? 'text-slate-900' : 'text-slate-500');
    const qtyStr = formatQtySv(tx.quantity);
    const hasPrice = tx.price_native !== null && Number.parseFloat(String(tx.price_native)) !== 0;
    const priceStr = hasPrice
      ? `${formatNumberSv(tx.price_native, 2)} ${esc(tx.currency || 'SEK')}`
      : '—';

    const titleHtml = tx.family_asset_id
      ? `<a href="/investments/asset/${tx.family_asset_id}" data-spa-link class="font-medium text-teal-800 hover:underline">${esc(tx.description_clean)}</a>`
      : `<span class="font-medium text-slate-900">${esc(tx.description_clean)}</span>`;

    return `
      <tr class="hover:bg-slate-50/70">
        <td class="whitespace-nowrap px-3 py-2.5 text-xs tabular-nums text-slate-600">${esc(tx.booking_date)}</td>
        <td class="px-3 py-2.5">
          <div>${titleHtml}</div>
          ${tx.asset_isin ? `<div class="text-[11px] tabular-nums text-slate-400">${esc(tx.asset_isin)}</div>` : ''}
        </td>
        <td class="px-3 py-2.5">
          <div class="flex flex-wrap items-center gap-1.5">
            <span class="inline-flex items-center rounded-full border border-teal-200 bg-teal-50 px-2 py-0.5 text-[11px] font-medium text-teal-800">Investering</span>
            <span class="text-xs font-medium text-slate-700">${esc(tx.broker_type_raw || tx.canonical_behavior_code || '—')}</span>
          </div>
          ${renderInKindCostPill(tx)}
        </td>
        <td class="whitespace-nowrap px-3 py-2.5 text-right text-xs tabular-nums text-slate-700">${qtyStr}</td>
        <td class="whitespace-nowrap px-3 py-2.5 text-right text-xs tabular-nums text-slate-600">${priceStr}</td>
        <td class="whitespace-nowrap px-3 py-2.5 text-right font-semibold tabular-nums ${amtCls}">${formatKr(tx.amount_sek, 2)}</td>
      </tr>
    `;
  }

  function renderTransactionRow(tx) {
    const isNeg = Number.parseFloat(tx.amount_sek) < 0;
    const acctMask = tx.account_number_masked ? ` (${esc(tx.account_number_masked)})` : '';
    const canApprove = tx.review_status === 'NEEDS_REVIEW' && tx.category_id && !tx.is_internal_transfer;
    const isChecked = state.selectedIds.has(tx.id);

    let categoryCell = '';
    if (tx.is_split) {
      categoryCell = `<span class="text-xs font-medium text-teal-800">Uppdelad på ${(tx.splits || []).length} kategorier</span>`;
    } else if (tx.category_name) {
      const inactiveBadge = tx.category_is_active === false
        ? ' <span class="inline-flex items-center rounded border border-slate-200 bg-slate-100 px-1 py-0.5 text-[10px] font-medium text-slate-500 ml-1">Inaktiv</span>'
        : '';
      categoryCell = `
        <div class="text-xs font-medium ${tx.category_is_active === false ? 'text-slate-500' : 'text-slate-900'}">${esc(tx.category_name)}${inactiveBadge}</div>
        <div class="text-[11px] text-slate-500">${esc(tx.group_name || '')}</div>
      `;
    } else {
      categoryCell = '<span class="text-xs text-slate-400 italic">Saknar kategori</span>';
    }

    let html = `
      <tr class="hover:bg-slate-50/70 ${tx.is_internal_transfer ? 'text-slate-500' : ''}">
        <td class="px-3 py-2.5">
          <input type="checkbox" data-tx-select="${tx.id}" ${isChecked ? 'checked' : ''} class="rounded border-slate-300 text-teal-700 focus:ring-teal-600">
        </td>
        <td class="whitespace-nowrap px-3 py-2.5 text-xs tabular-nums text-slate-600">${esc(tx.booking_date)}</td>
        <td class="whitespace-nowrap px-3 py-2.5 text-xs text-slate-600">
          ${esc(tx.account_display_name)}<span class="text-slate-400 tabular-nums">${acctMask}</span>
        </td>
        <td class="max-w-xs truncate px-3 py-2.5 font-medium text-slate-900" title="${esc(tx.description_clean)}">
          ${esc(tx.description_clean)}
        </td>
        <td class="px-3 py-2.5" data-tx-catcell="${tx.id}">
          ${categoryCell}
        </td>
        <td class="px-3 py-2.5">
          <div class="flex flex-wrap items-center gap-1">${renderStatusBadges(tx)}</div>
        </td>
        <td class="whitespace-nowrap px-3 py-2.5 text-right font-semibold tabular-nums ${
          tx.is_internal_transfer ? 'text-slate-500' : (isNeg ? 'text-slate-900' : 'text-emerald-700')
        }">
          ${formatKr(tx.amount_sek, 2)}
        </td>
        <td class="whitespace-nowrap px-3 py-2.5 text-right">
          <div class="inline-flex items-center gap-1">
            ${canApprove ? `
              <button type="button" data-tx-approve="${tx.id}" title="Godkänn förslag"
                class="rounded border border-emerald-200 bg-emerald-50 px-2 py-1 text-xs font-semibold text-emerald-700 hover:bg-emerald-100">✓</button>
            ` : ''}
            ${!tx.is_split && !tx.is_internal_transfer ? `
              <button type="button" data-tx-catpicker="${tx.id}" title="Byt kategori"
                class="rounded border border-slate-200 bg-white px-2 py-1 text-xs text-slate-700 hover:bg-slate-50">✎</button>
            ` : ''}
            <button type="button" data-tx-extra="${tx.id}" title="Markera som extraordinär"
              class="rounded border ${tx.is_extraordinary ? 'border-violet-300 bg-violet-50 text-violet-700' : 'border-slate-200 bg-white text-slate-600'} px-2 py-1 text-xs hover:bg-violet-50">⚡</button>
            ${!tx.is_internal_transfer ? `
              <button type="button" data-tx-split="${tx.id}" title="Splitta transaktion"
                class="rounded border ${tx.is_split ? 'border-teal-300 bg-teal-50 text-teal-800' : 'border-slate-200 bg-white text-slate-600'} px-2 py-1 text-xs hover:bg-teal-50">✂</button>
            ` : ''}
            <button type="button" data-tx-rule="${tx.id}" title="Skapa regel av transaktion"
              class="rounded border border-slate-200 bg-white px-2 py-1 text-xs font-medium text-slate-700 hover:bg-slate-50">+</button>
          </div>
        </td>
      </tr>
    `;

    // Expanderade split-rader direkt under huvudraden
    if (tx.is_split && state.expandedSplits.has(tx.id) && (tx.splits || []).length > 0) {
      for (const s of tx.splits) {
        html += `
          <tr class="bg-teal-50/30 text-xs">
            <td></td>
            <td class="px-3 py-1.5 text-slate-400">↳</td>
            <td class="px-3 py-1.5 text-slate-500">Delrad</td>
            <td class="px-3 py-1.5 text-slate-700">${esc(s.note || '—')}</td>
            <td class="px-3 py-1.5 font-medium ${s.category_is_active === false ? 'text-slate-500' : 'text-slate-800'}">${esc(s.group_name)} › ${esc(s.category_name)}${s.category_is_active === false ? ' <span class="rounded border border-slate-200 bg-slate-100 px-1 py-0.5 text-[10px] text-slate-500 ml-1">Inaktiv</span>' : ''}</td>
            <td class="px-3 py-1.5">
              ${s.is_extraordinary ? `<span title="${esc(s.extraordinary_note || '')}" class="inline-flex items-center rounded-full bg-violet-50 border border-violet-200 px-2 py-0.5 text-[10px] font-medium text-violet-700">⚡ Extraordinär</span>` : ''}
            </td>
            <td class="px-3 py-1.5 text-right font-medium tabular-nums text-slate-800">${formatKr(s.amount_sek, 2)}</td>
            <td></td>
          </tr>
        `;
      }
    }

    return html;
  }

  function renderCategoryPickerListItems(tx) {
    const q = state.categorySearch.trim().toLowerCase();
    const filtered = state.flatCategories.filter((c) => !q || c.label.toLowerCase().includes(q));
    return filtered.slice(0, 40).map((c) => `
      <button type="button" data-pick-cat="${c.id}" data-pick-tx="${tx.id}"
        class="flex w-full items-center justify-between gap-2 px-2 py-1.5 text-left text-xs hover:bg-teal-50 rounded">
        <span class="font-medium text-slate-800 truncate">${esc(c.name)}</span>
        <span class="text-[11px] text-slate-400 shrink-0">${esc(c.group_name)}</span>
      </button>
    `).join('') || '<div class="p-2 text-xs text-slate-400">Ingen träff</div>';
  }

  function computeCategoryPickerStyle() {
    const margin = 8;
    const panelWidth = 288; // Tailwind w-72
    const estHeight = 320;
    const vw = window.innerWidth || 1280;
    const vh = window.innerHeight || 720;
    const anchor = state.categoryPickerAnchor;

    if (!anchor) {
      const left = Math.max(margin, Math.round((vw - panelWidth) / 2));
      const top = Math.max(margin, Math.round((vh - estHeight) / 2));
      return `left:${left}px;top:${top}px;`;
    }

    let left = Math.round(anchor.left);
    if (left + panelWidth > vw - margin) {
      left = Math.max(margin, vw - panelWidth - margin);
    }
    if (left < margin) {
      left = margin;
    }

    const spaceBelow = vh - anchor.bottom - margin;
    const spaceAbove = anchor.top - margin;
    let posStyle = '';
    if (spaceBelow >= estHeight || spaceBelow >= spaceAbove) {
      const top = Math.max(margin, Math.min(Math.round(anchor.bottom + 4), vh - margin - 160));
      posStyle = `top:${top}px;`;
    } else {
      const bottom = Math.max(margin, Math.round(vh - anchor.top + 4));
      posStyle = `bottom:${bottom}px;`;
    }

    return `left:${left}px;${posStyle}`;
  }

  function renderCategoryPickerPopover(tx) {
    const posStyle = computeCategoryPickerStyle();
    return `
      <div id="cat-picker-backdrop" class="fixed inset-0 z-40"></div>
      <div id="cat-picker-popover" style="${posStyle}" class="fixed z-50 w-72 max-w-[calc(100vw-16px)] max-h-[calc(100vh-16px)] flex flex-col rounded-xl border border-slate-200 bg-white p-2.5 shadow-xl">
        <div class="mb-2 border-b border-slate-100 pb-1.5">
          <div class="text-[11px] font-semibold text-slate-800 truncate" title="${esc(tx.description_clean)}">${esc(tx.booking_date)} · ${esc(tx.description_clean)}</div>
          ${tx.category_is_active === false && tx.category_name ? `<div class="mt-0.5 text-[10px] text-amber-700">Nuvarande: ${esc(tx.category_name)} (Inaktiv — välj en aktiv kategori nedan)</div>` : ''}
        </div>
        <input type="text" id="cat-picker-search" value="${esc(state.categorySearch)}" placeholder="Sök kategori…" autofocus
          class="mb-2 w-full rounded-md border border-slate-300 px-2.5 py-1.5 text-xs text-slate-900 focus:border-teal-600 focus:outline-none">
        <div id="cat-picker-list" class="max-h-60 overflow-y-auto divide-y divide-slate-100">
          ${renderCategoryPickerListItems(tx)}
        </div>
        <div class="mt-2 border-t border-slate-100 pt-1.5 text-right">
          <button type="button" id="close-cat-picker" class="text-[11px] font-medium text-slate-500 hover:text-slate-800">Stäng</button>
        </div>
      </div>
    `;
  }

  function renderModals() {
    let html = '';

    // Kategoriväljare (fixed overlay utanför overflow-hidden så den aldrig klipps)
    if (state.categoryPickerTxId !== null) {
      const pickerTx = findTx(state.categoryPickerTxId);
      if (pickerTx) {
        html += renderCategoryPickerPopover(pickerTx);
      }
    }

    // Extraordinär-modal
    if (state.extraModal) {
      const tx = state.extraModal.tx;
      html += `
        <div id="extra-modal-backdrop" class="fixed inset-0 z-40 flex items-center justify-center bg-slate-900/40 p-4">
          <div class="w-full max-w-md rounded-xl border border-slate-200 bg-white p-6 shadow-xl">
            <h3 class="text-base font-semibold text-slate-900">⚡ Extraordinär post</h3>
            <p class="mt-1 text-xs text-slate-500">${esc(tx.booking_date)} · ${esc(tx.description_clean)} (${formatKr(tx.amount_sek, 2)})</p>
            <form id="extra-modal-form" class="mt-4 space-y-4">
              <label class="flex items-center gap-2.5 text-sm font-medium text-slate-800">
                <input type="checkbox" id="extra-flag-input" ${tx.is_extraordinary ? 'checked' : ''} class="rounded border-slate-300 text-violet-700 focus:ring-violet-600">
                Markera som extraordinär engångspost (exkluderas från ordinarie budgetutfall)
              </label>
              <div>
                <label class="block text-xs font-medium text-slate-600">Anteckning (valfri)</label>
                <input type="text" id="extra-note-input" value="${esc(tx.extraordinary_note || '')}" placeholder="T.ex. Badrumsrenovering, engångskostnad"
                  class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-teal-600 focus:outline-none">
              </div>
              <div class="flex justify-end gap-2 pt-2">
                <button type="button" data-close-modal="1" class="rounded-lg border border-slate-300 bg-white px-3.5 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50">Avbryt</button>
                <button type="submit" class="rounded-lg bg-violet-700 px-4 py-2 text-xs font-semibold text-white hover:bg-violet-800">Spara</button>
              </div>
            </form>
          </div>
        </div>
      `;
    }

    // Split-modal med live-räknare
    if (state.splitModal) {
      const tx = state.splitModal.tx;
      const targetCents = toCents(tx.amount_sek);
      const rows = state.splitModal.rows;
      let sumCents = 0;
      for (const r of rows) {
        sumCents += toCents(r.amount_sek);
      }
      const remainingCents = targetCents - sumCents;
      const balanced = remainingCents === 0 && rows.length >= 2 && rows.every((r) => Number(r.category_id) > 0 && toCents(r.amount_sek) !== 0);

      html += `
        <div id="split-modal-backdrop" class="fixed inset-0 z-40 flex items-center justify-center bg-slate-900/40 p-4">
          <div class="w-full max-w-2xl rounded-xl border border-slate-200 bg-white p-6 shadow-xl">
            <div class="flex items-start justify-between">
              <div>
                <h3 class="text-base font-semibold text-slate-900">✂ Splitta transaktion</h3>
                <p class="mt-0.5 text-xs text-slate-500">${esc(tx.booking_date)} · ${esc(tx.description_clean)}</p>
              </div>
              <div class="text-right">
                <div class="text-[11px] uppercase tracking-wider text-slate-500">Originalbelopp</div>
                <div class="text-base font-bold tabular-nums text-slate-900">${formatKr(tx.amount_sek, 2)}</div>
              </div>
            </div>

            <div class="mt-4 space-y-2 max-h-72 overflow-y-auto pr-1">
              ${rows.map((r, idx) => `
                <div class="grid grid-cols-12 items-center gap-2 rounded-lg border border-slate-200 bg-slate-50 p-2">
                  <div class="col-span-4">
                    <select data-split-field="category_id" data-split-idx="${idx}"
                      class="w-full rounded-md border border-slate-300 bg-white px-2 py-1.5 text-xs focus:border-teal-600 focus:outline-none">
                      ${renderCategoryOptions(r.category_id, r.category_is_active === false ? { id: r.category_id, name: r.category_name } : null)}
                    </select>
                  </div>
                  <div class="col-span-3">
                    <input type="text" data-split-field="amount_sek" data-split-idx="${idx}" value="${esc(r.amount_sek)}" placeholder="-100,00"
                      class="w-full rounded-md border border-slate-300 bg-white px-2 py-1.5 text-right text-xs tabular-nums focus:border-teal-600 focus:outline-none">
                  </div>
                  <div class="col-span-3">
                    <input type="text" data-split-field="note" data-split-idx="${idx}" value="${esc(r.note)}" placeholder="Anteckning…"
                      class="w-full rounded-md border border-slate-300 bg-white px-2 py-1.5 text-xs focus:border-teal-600 focus:outline-none">
                  </div>
                  <div class="col-span-1 text-center">
                    <label title="Extraordinär delrad" class="inline-flex items-center gap-1 text-xs cursor-pointer">
                      <input type="checkbox" data-split-field="is_extraordinary" data-split-idx="${idx}" ${r.is_extraordinary ? 'checked' : ''} class="rounded border-slate-300 text-violet-700">
                      <span>⚡</span>
                    </label>
                  </div>
                  <div class="col-span-1 text-right">
                    ${rows.length > 2 ? `<button type="button" data-split-remove="${idx}" class="text-xs text-rose-600 hover:text-rose-800">✕</button>` : ''}
                  </div>
                </div>
              `).join('')}
            </div>

            <div class="mt-3 flex items-center justify-between border-t border-slate-100 pt-3">
              <button type="button" id="split-add-row-btn" class="text-xs font-semibold text-teal-700 hover:text-teal-800">+ Lägg till delrad</button>
              <div class="text-right">
                <span class="text-xs text-slate-600">Återstår att fördela: </span>
                <span id="split-remaining-display" class="text-sm font-bold tabular-nums ${remainingCents === 0 ? 'text-emerald-700' : 'text-rose-600'}">
                  ${formatKr(centsToDecimalStr(remainingCents), 2)}
                </span>
              </div>
            </div>

            <div class="mt-5 flex items-center justify-between">
              <div>
                ${tx.is_split ? `<button type="button" id="split-remove-all-btn" class="text-xs font-semibold text-rose-600 hover:text-rose-800">Ta bort split</button>` : ''}
              </div>
              <div class="flex gap-2">
                <button type="button" data-close-modal="1" class="rounded-lg border border-slate-300 bg-white px-3.5 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50">Avbryt</button>
                <button type="button" id="split-save-btn" ${balanced ? '' : 'disabled'}
                  class="rounded-lg bg-teal-700 px-4 py-2 text-xs font-semibold text-white hover:bg-teal-800 disabled:opacity-40 disabled:cursor-not-allowed">
                  Spara splittar
                </button>
              </div>
            </div>
          </div>
        </div>
      `;
    }

    // Skapa regel-modal
    if (state.ruleModal) {
      const tx = state.ruleModal.tx;
      const absAmt = Math.abs(Number.parseFloat(tx.amount_sek) || 0);
      const suggestedMin = Math.max(0, Math.floor(absAmt * 0.8));
      const suggestedMax = Math.ceil(absAmt * 1.2);

      html += `
        <div id="rule-modal-backdrop" class="fixed inset-0 z-40 flex items-center justify-center bg-slate-900/40 p-4">
          <div class="w-full max-w-lg max-h-[90vh] overflow-y-auto rounded-xl border border-slate-200 bg-white p-6 shadow-xl">
            <h3 class="text-base font-semibold text-slate-900">+ Skapa regel av transaktion</h3>
            <p class="mt-1 text-xs text-slate-500">Automatisera framtida importer (0 AI-tokens).</p>
            <form id="tx-create-rule-form" class="mt-4 space-y-3.5">
              <div>
                <label class="block text-xs font-medium text-slate-600">Regeltyp</label>
                <select id="rule-mode-input" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2.5 py-2 text-sm focus:border-teal-600 focus:outline-none">
                  <option value="SINGLE">Enkel regel</option>
                  <option value="PAIR_BY_AMOUNT">Parregel (största / lägre belopp)</option>
                </select>
              </div>

              <div class="grid grid-cols-3 gap-3">
                <div class="col-span-2">
                  <label class="block text-xs font-medium text-slate-600">Nyckelord / Mönster</label>
                  <input type="text" id="rule-pattern-input" value="${esc(tx.description_clean)}" required
                    class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-teal-600 focus:outline-none">
                </div>
                <div>
                  <label class="block text-xs font-medium text-slate-600">Matchning</label>
                  <select id="rule-matchtype-input" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2.5 py-2 text-sm focus:border-teal-600 focus:outline-none">
                    <option value="CONTAINS">Innehåller</option>
                    <option value="STARTS_WITH">Börjar med</option>
                    <option value="EXACT">Exakt</option>
                    <option value="REGEX">Regex</option>
                  </select>
                </div>
              </div>

              <div>
                <div class="flex items-center justify-between gap-2">
                  <label for="rule-account-input" class="block text-xs font-medium text-slate-600">Konto (valfritt)</label>
                  ${tx.account_id ? `
                    <button type="button" id="rule-only-this-account-btn" data-tx-account-id="${esc(tx.account_id)}"
                      class="text-[11px] font-semibold text-teal-700 hover:text-teal-900">
                      Endast detta konto
                    </button>
                  ` : ''}
                </div>
                <select id="rule-account-input" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm focus:border-teal-600 focus:outline-none">
                  <option value="">Alla konton</option>
                  ${state.accounts.map((a) => `
                    <option value="${a.id}">${esc(a.display_name)}${a.account_number_masked ? ' (' + esc(a.account_number_masked) + ')' : ''}</option>
                  `).join('')}
                </select>
                ${tx.account_display_name ? `<p class="mt-1 text-[11px] text-slate-500">Aktuell transaktion hör till ${esc(tx.account_display_name)}${tx.account_number_masked ? ' (' + esc(tx.account_number_masked) + ')' : ''}. Kontospecifika regler prioriteras före generella regler.</p>` : ''}
              </div>

              <div>
                <label id="rule-primary-cat-label" class="block text-xs font-medium text-slate-600">Målkategori</label>
                <select id="rule-category-input" required class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm focus:border-teal-600 focus:outline-none">
                  ${renderCategoryOptions(tx.category_is_active === false ? null : tx.category_id)}
                </select>
              </div>

              <div id="rule-pair-fields" class="hidden grid grid-cols-3 gap-3 rounded-lg border border-teal-200 bg-teal-50/50 p-3">
                <div class="col-span-2">
                  <label class="block text-xs font-medium text-teal-900">Kategori för lägre beloppet</label>
                  <select id="rule-secondary-category-input" class="mt-1 w-full rounded-lg border border-teal-300 bg-white px-2.5 py-1.5 text-sm focus:border-teal-600 focus:outline-none">
                    ${renderCategoryOptions(null)}
                  </select>
                </div>
                <div>
                  <label class="block text-xs font-medium text-teal-900">Tidsfönster (dagar)</label>
                  <input type="number" id="rule-pair-window-input" value="0" min="0" max="14"
                    class="mt-1 w-full rounded-lg border border-teal-300 bg-white px-3 py-1.5 text-sm tabular-nums focus:border-teal-600 focus:outline-none">
                </div>
                <p class="col-span-3 text-[11px] text-teal-800">0 = samma datum, 3 = inom ±3 dagar. Om endast 1 eller fler än 2 rader matchar, eller om beloppen är lika stora, faller transaktionerna vidare.</p>
              </div>

              <div class="grid grid-cols-3 gap-3">
                <div>
                  <label class="block text-xs font-medium text-slate-600">Min belopp (valfri)</label>
                  <input type="text" id="rule-min-input" value="" placeholder="${suggestedMin}"
                    class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm tabular-nums focus:border-teal-600 focus:outline-none">
                </div>
                <div>
                  <label class="block text-xs font-medium text-slate-600">Max belopp (valfri)</label>
                  <input type="text" id="rule-max-input" value="" placeholder="${suggestedMax}"
                    class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm tabular-nums focus:border-teal-600 focus:outline-none">
                </div>
                <div>
                  <label class="block text-xs font-medium text-slate-600">Prioritet</label>
                  <input type="number" id="rule-prio-input" value="100" min="1" max="65000"
                    class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm tabular-nums focus:border-teal-600 focus:outline-none">
                </div>
              </div>

              <label class="flex items-center gap-2 text-xs font-medium text-slate-700">
                <input type="checkbox" id="rule-always-review-input" class="rounded border-slate-300 text-amber-600 focus:ring-amber-500">
                Kräv alltid manuell granskning (always_review — t.ex. tvetydig leverantör som Ellevio/Fortum)
              </label>

              <label class="flex items-start gap-2 rounded-lg border border-teal-200 bg-teal-50/60 p-2.5 text-xs font-medium text-teal-950">
                <input type="checkbox" id="rule-apply-existing-input" checked class="mt-0.5 rounded border-slate-300 text-teal-700 focus:ring-teal-600">
                <span>
                  Applicera den nya regeln direkt på befintliga liknande transaktioner
                  <span class="block text-[11px] font-normal text-teal-800">Körs direkt med 0 kr AI-kostnad på ej låsta transaktioner.</span>
                </span>
              </label>

              <div class="flex justify-end gap-2 pt-2">
                <button type="button" data-close-modal="1" class="rounded-lg border border-slate-300 bg-white px-3.5 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50">Avbryt</button>
                <button type="submit" class="rounded-lg bg-teal-700 px-4 py-2 text-xs font-semibold text-white hover:bg-teal-800">Spara regel</button>
              </div>
            </form>
          </div>
        </div>
      `;
    }

    if (state.costBasisModal && state.costBasisModal.tx) {
      const m = state.costBasisModal;
      const t = m.tx;
      const isManual = String(t.cost_basis_source || '').toUpperCase() === 'MANUAL';
      const qty = Number.parseFloat(String(t.quantity || '0')) || 0;
      const initTotal = t.effective_cost_basis_sek !== null && t.effective_cost_basis_sek !== undefined
        ? Number.parseFloat(String(t.effective_cost_basis_sek))
        : 0;
      const initUnit = t.effective_unit_cost_sek !== null && t.effective_unit_cost_sek !== undefined
        ? Number.parseFloat(String(t.effective_unit_cost_sek))
        : (qty > 0 ? initTotal / qty : 0);
      const totalValStr = Number.isFinite(initTotal) ? initTotal.toFixed(2).replace('.', ',') : '';
      const unitValStr = Number.isFinite(initUnit) ? initUnit.toFixed(4).replace(/\.?0+$/, '').replace('.', ',') : '';

      html += `
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/40 p-4">
          <div class="w-full max-w-md rounded-xl border border-slate-200 bg-white p-5 shadow-xl">
            <div class="flex items-start justify-between gap-2">
              <div>
                <h3 class="text-sm font-semibold text-slate-900">Anskaffningsvärde för inbokning</h3>
                <p class="mt-0.5 text-xs text-slate-500">
                  ${esc(t.description_clean || 'Värdepapper')} · <span class="tabular-nums">${esc(t.booking_date)}</span>
                </p>
              </div>
              <button type="button" data-close-modal="1" class="rounded-md p-1 text-slate-400 hover:bg-slate-100 hover:text-slate-700" aria-label="Stäng">✕</button>
            </div>
            <div class="mt-3 flex flex-wrap items-center gap-2 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-[11px] text-slate-600 tabular-nums">
              <span>Typ: <strong class="text-slate-800">${esc(t.broker_type_raw || '')}</strong></span>
              <span>·</span>
              <span>Antal: <strong class="text-slate-800">${formatQtySv(t.quantity)} st</strong></span>
              <span>·</span>
              <span>Källa: <strong class="${isManual ? 'text-teal-700' : 'text-slate-800'}">${isManual ? 'Manuellt' : 'Auto'}</strong></span>
            </div>
            <form id="tx-cb-form" class="mt-4 space-y-3">
              <div>
                <label for="tx-cb-total-input" class="block text-xs font-medium text-slate-700">Totalt anskaffningsvärde (SEK)</label>
                <input id="tx-cb-total-input" type="text" inputmode="decimal" value="${esc(totalValStr)}" placeholder="t.ex. 25 000,00"
                  class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm tabular-nums focus:border-teal-600 focus:outline-none">
              </div>
              <div>
                <label for="tx-cb-unit-input" class="block text-xs font-medium text-slate-700">GAV per aktie (SEK)</label>
                <input id="tx-cb-unit-input" type="text" inputmode="decimal" value="${esc(unitValStr)}" placeholder="t.ex. 47,17"
                  class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm tabular-nums focus:border-teal-600 focus:outline-none">
              </div>
              <p class="text-[11px] leading-relaxed text-slate-500">
                Påverkar endast GAV, Realiserat och kapitalmatrisens <strong>Insatt</strong> — importerat <code>amount_sek</code> och kontosaldo förblir helt oförändrade.
              </p>
              <div class="flex flex-wrap items-center justify-between gap-2 pt-2">
                <div>
                  ${isManual ? `<button type="button" id="tx-cb-reset-btn" ${m.saving ? 'disabled' : ''} class="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50 disabled:opacity-50">Återställ till Auto</button>` : ''}
                </div>
                <div class="flex gap-2">
                  <button type="button" data-close-modal="1" class="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50">Avbryt</button>
                  <button type="submit" id="tx-cb-save-btn" ${m.saving ? 'disabled' : ''} class="rounded-lg bg-teal-700 px-3.5 py-1.5 text-xs font-semibold text-white hover:bg-teal-800 disabled:opacity-50">${m.saving ? 'Sparar…' : 'Spara'}</button>
                </div>
              </div>
            </form>
          </div>
        </div>
      `;
    }

    return html;
  }

  function findTx(id) {
    return state.transactions.find((t) => Number(t.id) === Number(id)) || null;
  }

  function bindEvents() {
    const c = state.container;
    if (!c) return;

    c.querySelectorAll('[data-tx-tab]').forEach((btn) => {
      btn.addEventListener('click', () => {
        if (state.mode === 'INVESTMENT') return;
        state.tab = btn.getAttribute('data-tx-tab') || 'all';
        state.page = 1;
        loadData();
      });
    });

    document.getElementById('filter-account')?.addEventListener('change', (e) => {
      state.filters.account_id = e.target.value || '';
      state.page = 1;
      loadData();
    });

    document.getElementById('tx-filter-form')?.addEventListener('submit', (e) => {
      e.preventDefault();
      state.filters.q = document.getElementById('filter-q')?.value || '';
      state.filters.account_id = document.getElementById('filter-account')?.value || '';
      state.filters.category_id = document.getElementById('filter-category')?.value || '';
      state.filters.date_from = document.getElementById('filter-from')?.value || '';
      state.filters.date_to = document.getElementById('filter-to')?.value || '';
      state.filters.source = document.getElementById('filter-source')?.value || '';
      state.filters.min_amount = (document.getElementById('filter-min-amount')?.value || '').trim();
      state.filters.max_amount = (document.getElementById('filter-max-amount')?.value || '').trim();
      state.filters.abs_amount = Boolean(document.getElementById('filter-abs-amount')?.checked);
      state.page = 1;
      loadData();
    });

    document.getElementById('filter-abs-amount')?.addEventListener('change', (e) => {
      state.filters.abs_amount = Boolean(e.target.checked);
      state.filters.min_amount = (document.getElementById('filter-min-amount')?.value || '').trim();
      state.filters.max_amount = (document.getElementById('filter-max-amount')?.value || '').trim();
      if (state.filters.min_amount || state.filters.max_amount) {
        state.page = 1;
        loadData();
      } else {
        render();
      }
    });

    document.getElementById('filter-reset-btn')?.addEventListener('click', () => {
      resetFiltersAndReload();
    });

    c.querySelectorAll('[data-sort-col]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const col = btn.getAttribute('data-sort-col') || 'date';
        if (state.sort.sort_by === col) {
          state.sort.sort_dir = state.sort.sort_dir === 'asc' ? 'desc' : 'asc';
        } else {
          state.sort.sort_by = col;
          state.sort.sort_dir = defaultDirForColumn(col);
        }
        state.page = 1;
        loadData(false);
      });
    });

    c.querySelectorAll('[data-page]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const p = Number.parseInt(btn.getAttribute('data-page') || '1', 10);
        if (p >= 1) {
          state.page = p;
          loadData();
        }
      });
    });

    document.getElementById('tx-select-all')?.addEventListener('change', (e) => {
      const checked = e.target.checked;
      state.selectedIds.clear();
      if (checked) {
        state.transactions.forEach((t) => state.selectedIds.add(t.id));
      }
      render();
    });

    c.querySelectorAll('[data-tx-select]').forEach((cb) => {
      cb.addEventListener('change', () => {
        const id = Number(cb.getAttribute('data-tx-select'));
        if (cb.checked) state.selectedIds.add(id);
        else state.selectedIds.delete(id);
        render();
      });
    });

    document.getElementById('batch-approve-btn')?.addEventListener('click', async () => {
      try {
        const ids = Array.from(state.selectedIds);
        const res = await window.MinEkonomiApp.apiFetch('/api/transactions/review.php', {
          method: 'POST',
          body: { transaction_ids: ids, action: 'VERIFIED' },
        });
        window.MinEkonomiApp.toast(`${res.data.updated_count} transaktioner godkändes.`, 'success');
        loadData();
      } catch (err) {
        window.MinEkonomiApp.toast(err.message || 'Kunde inte godkänna markerade.', 'error');
      }
    });

    document.getElementById('tx-recategorize-btn')?.addEventListener('click', () => {
      window.MinEkonomiRecategorizeModal?.open({
        accounts: state.accounts,
        defaultFilters: {
          account_id: state.filters.account_id,
          date_from: state.filters.date_from,
          date_to: state.filters.date_to,
        },
        onComplete: (result) => {
          state.lastRecategorizeResult = result;
          loadData();
        },
      });
    });

    document.getElementById('dismiss-tx-recat-banner')?.addEventListener('click', () => {
      state.lastRecategorizeResult = null;
      render();
    });

    document.getElementById('rerun-pipeline-btn')?.addEventListener('click', async (e) => {
      const btn = e.currentTarget;
      const origLabel = btn ? btn.textContent : '';
      if (btn) {
        btn.disabled = true;
        btn.textContent = 'Kör regler & AI…';
      }
      try {
        const res = await window.MinEkonomiApp.apiFetch('/api/transactions/index.php', {
          method: 'POST',
          body: { use_ai: true },
        });
        const cat = res.data.categorization || {};
        if (cat.ai_error) {
          window.MinEkonomiApp.toast(
            `AI-kategorisering misslyckades: ${cat.ai_error}`,
            'error'
          );
        } else if (cat.ai_skipped) {
          window.MinEkonomiApp.toast(
            'MindStudio API är inte konfigurerat i config/.env.php. Endast regler kördes.',
            'info'
          );
        } else {
          window.MinEkonomiApp.toast(
            `Kategorisering klar: ${cat.static_matched || 0} statiska, ${cat.context_matched || 0} kontextuella, ${cat.ai_auto || 0} AI-auto, ${cat.ai_pending || 0} att granska.`,
            'success'
          );
        }
        await loadData();
      } catch (err) {
        window.MinEkonomiApp.toast(err.message || 'Kunde inte köra kategorisering.', 'error');
      } finally {
        if (btn && btn.isConnected) {
          btn.disabled = false;
          btn.textContent = origLabel;
        }
      }
    });

    c.querySelectorAll('[data-toggle-split]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const id = Number(btn.getAttribute('data-toggle-split'));
        if (state.expandedSplits.has(id)) state.expandedSplits.delete(id);
        else state.expandedSplits.add(id);
        render();
      });
    });

    c.querySelectorAll('[data-tx-approve]').forEach((btn) => {
      btn.addEventListener('click', async () => {
        const id = Number(btn.getAttribute('data-tx-approve'));
        try {
          await window.MinEkonomiApp.apiFetch('/api/transactions/review.php', {
            method: 'POST',
            body: { transaction_id: id, action: 'VERIFIED' },
          });
          window.MinEkonomiApp.toast('Transaktion godkänd.', 'success');
          loadData();
        } catch (err) {
          window.MinEkonomiApp.toast(err.message || 'Kunde inte godkänna.', 'error');
        }
      });
    });

    const bindPickCategoryButtons = (scopeEl) => {
      (scopeEl || c).querySelectorAll('[data-pick-cat]').forEach((btn) => {
        btn.addEventListener('click', async () => {
          const catId = Number(btn.getAttribute('data-pick-cat'));
          const txId = Number(btn.getAttribute('data-pick-tx'));
          state.categoryPickerTxId = null;
          state.categoryPickerAnchor = null;
          try {
            await window.MinEkonomiApp.apiFetch('/api/transactions/review.php', {
              method: 'POST',
              body: { transaction_id: txId, action: 'MANUAL', category_id: catId },
            });
            window.MinEkonomiApp.toast('Kategori uppdaterad.', 'success');
            loadData();
          } catch (err) {
            window.MinEkonomiApp.toast(err.message || 'Kunde inte byta kategori.', 'error');
          }
        });
      });
    };

    c.querySelectorAll('[data-tx-catpicker]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const id = Number(btn.getAttribute('data-tx-catpicker'));
        if (state.categoryPickerTxId === id) {
          state.categoryPickerTxId = null;
          state.categoryPickerAnchor = null;
        } else {
          const cell = c.querySelector(`[data-tx-catcell="${id}"]`) || btn;
          const rect = cell.getBoundingClientRect();
          state.categoryPickerAnchor = {
            left: rect.left,
            top: rect.top,
            bottom: rect.bottom,
            width: rect.width,
          };
          state.categoryPickerTxId = id;
          state.categorySearch = '';
        }
        render();
        if (state.categoryPickerTxId !== null) {
          document.getElementById('cat-picker-search')?.focus();
        }
      });
    });

    document.getElementById('cat-picker-search')?.addEventListener('input', (e) => {
      state.categorySearch = e.target.value;
      const listEl = document.getElementById('cat-picker-list');
      const pickerTx = state.categoryPickerTxId !== null ? findTx(state.categoryPickerTxId) : null;
      if (listEl && pickerTx) {
        listEl.innerHTML = renderCategoryPickerListItems(pickerTx);
        bindPickCategoryButtons(listEl);
      }
    });

    const closeCategoryPicker = () => {
      state.categoryPickerTxId = null;
      state.categoryPickerAnchor = null;
      render();
    };
    document.getElementById('close-cat-picker')?.addEventListener('click', closeCategoryPicker);
    document.getElementById('cat-picker-backdrop')?.addEventListener('click', closeCategoryPicker);

    bindPickCategoryButtons(c);

    c.querySelectorAll('[data-tx-extra]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const tx = findTx(btn.getAttribute('data-tx-extra'));
        if (tx) {
          state.extraModal = { tx };
          render();
        }
      });
    });

    document.getElementById('extra-modal-form')?.addEventListener('submit', async (e) => {
      e.preventDefault();
      const tx = state.extraModal?.tx;
      if (!tx) return;
      const isExtra = Boolean(document.getElementById('extra-flag-input')?.checked);
      const note = document.getElementById('extra-note-input')?.value || '';
      try {
        await window.MinEkonomiApp.apiFetch('/api/transactions/update.php', {
          method: 'PATCH',
          body: { id: tx.id, is_extraordinary: isExtra, extraordinary_note: note },
        });
        state.extraModal = null;
        window.MinEkonomiApp.toast('Extraordinär-status sparad.', 'success');
        loadData();
      } catch (err) {
        window.MinEkonomiApp.toast(err.message || 'Kunde inte spara.', 'error');
      }
    });

    c.querySelectorAll('[data-tx-split]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const tx = findTx(btn.getAttribute('data-tx-split'));
        if (!tx) return;
        let rows;
        if (tx.is_split && (tx.splits || []).length >= 2) {
          rows = tx.splits.map((s) => ({
            category_id: s.category_id,
            category_name: s.category_name || '',
            category_is_active: s.category_is_active !== false,
            amount_sek: s.amount_sek,
            note: s.note || '',
            is_extraordinary: Boolean(s.is_extraordinary),
            extraordinary_note: s.extraordinary_note || '',
          }));
        } else {
          rows = [
            { category_id: tx.category_is_active === false ? '' : (tx.category_id || ''), amount_sek: tx.amount_sek, note: '', is_extraordinary: false, extraordinary_note: '' },
            { category_id: '', amount_sek: '0.00', note: '', is_extraordinary: false, extraordinary_note: '' },
          ];
        }
        state.splitModal = { tx, rows };
        render();
      });
    });

    c.querySelectorAll('[data-split-field]').forEach((el) => {
      const handler = () => {
        const idx = Number(el.getAttribute('data-split-idx'));
        const field = el.getAttribute('data-split-field');
        const row = state.splitModal?.rows?.[idx];
        if (!row) return;
        if (field === 'is_extraordinary') {
          row.is_extraordinary = el.checked;
        } else {
          row[field] = el.value;
        }
        updateSplitRemainingDisplay();
      };
      el.addEventListener('input', handler);
      el.addEventListener('change', handler);
    });

    c.querySelectorAll('[data-split-remove]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const idx = Number(btn.getAttribute('data-split-remove'));
        state.splitModal?.rows.splice(idx, 1);
        render();
      });
    });

    document.getElementById('split-add-row-btn')?.addEventListener('click', () => {
      state.splitModal?.rows.push({ category_id: '', amount_sek: '0.00', note: '', is_extraordinary: false, extraordinary_note: '' });
      render();
    });

    document.getElementById('split-save-btn')?.addEventListener('click', async () => {
      const m = state.splitModal;
      if (!m) return;
      try {
        await window.MinEkonomiApp.apiFetch('/api/transactions/split.php', {
          method: 'POST',
          body: { bank_transaction_id: m.tx.id, splits: m.rows },
        });
        state.expandedSplits.add(m.tx.id);
        state.splitModal = null;
        window.MinEkonomiApp.toast('Transaktionen splittades.', 'success');
        loadData();
      } catch (err) {
        window.MinEkonomiApp.toast(err.message || 'Kunde inte spara splittar.', 'error');
      }
    });

    document.getElementById('split-remove-all-btn')?.addEventListener('click', async () => {
      const m = state.splitModal;
      if (!m) return;
      try {
        await window.MinEkonomiApp.apiFetch('/api/transactions/split.php', {
          method: 'DELETE',
          body: { bank_transaction_id: m.tx.id },
        });
        state.splitModal = null;
        window.MinEkonomiApp.toast('Splittar borttagna.', 'success');
        loadData();
      } catch (err) {
        window.MinEkonomiApp.toast(err.message || 'Kunde inte ta bort splittar.', 'error');
      }
    });

    c.querySelectorAll('[data-tx-rule]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const tx = findTx(btn.getAttribute('data-tx-rule'));
        if (tx) {
          state.ruleModal = { tx };
          render();
        }
      });
    });

    document.getElementById('rule-mode-input')?.addEventListener('change', (e) => {
      const isPair = e.target.value === 'PAIR_BY_AMOUNT';
      const pairFields = document.getElementById('rule-pair-fields');
      const primaryLabel = document.getElementById('rule-primary-cat-label');
      const secSelect = document.getElementById('rule-secondary-category-input');
      if (pairFields) pairFields.classList.toggle('hidden', !isPair);
      if (primaryLabel) primaryLabel.textContent = isPair ? 'Kategori för största beloppet' : 'Målkategori';
      if (secSelect) secSelect.required = isPair;
    });

    document.getElementById('rule-only-this-account-btn')?.addEventListener('click', (e) => {
      const btn = e.currentTarget;
      const acctSel = document.getElementById('rule-account-input');
      const targetId = btn.getAttribute('data-tx-account-id') || '';
      if (!acctSel || !targetId) return;
      const isAlreadySelected = String(acctSel.value) === String(targetId);
      acctSel.value = isAlreadySelected ? '' : String(targetId);
      btn.textContent = isAlreadySelected ? 'Endast detta konto' : 'Gäller alla konton';
    });

    document.getElementById('rule-account-input')?.addEventListener('change', (e) => {
      const btn = document.getElementById('rule-only-this-account-btn');
      if (!btn) return;
      const targetId = btn.getAttribute('data-tx-account-id') || '';
      btn.textContent = (String(e.target.value) === String(targetId) && targetId !== '')
        ? 'Gäller alla konton'
        : 'Endast detta konto';
    });

    document.getElementById('tx-create-rule-form')?.addEventListener('submit', async (e) => {
      e.preventDefault();
      try {
        const applyExisting = Boolean(document.getElementById('rule-apply-existing-input')?.checked);
        const ruleMode = document.getElementById('rule-mode-input')?.value || 'SINGLE';
        const isPair = ruleMode === 'PAIR_BY_AMOUNT';
        const targetCatId = Number(document.getElementById('rule-category-input')?.value || 0);
        const secondaryCatId = isPair ? Number(document.getElementById('rule-secondary-category-input')?.value || 0) : null;
        const pairWindowDays = isPair ? Number(document.getElementById('rule-pair-window-input')?.value || 0) : 0;
        const accountIdRaw = (document.getElementById('rule-account-input')?.value || '').trim();
        const selectedAccountId = accountIdRaw !== '' ? Number(accountIdRaw) : null;

        if (isPair) {
          if (!secondaryCatId || secondaryCatId <= 0) {
            window.MinEkonomiApp.toast('Välj en kategori för det lägre beloppet.', 'error');
            return;
          }
          if (secondaryCatId === targetCatId) {
            window.MinEkonomiApp.toast('Kategori för största och lägre beloppet måste vara olika.', 'error');
            return;
          }
          if (!Number.isInteger(pairWindowDays) || pairWindowDays < 0 || pairWindowDays > 14) {
            window.MinEkonomiApp.toast('Tidsfönster (dagar) måste vara mellan 0 och 14.', 'error');
            return;
          }
        }

        const payload = {
          pattern: document.getElementById('rule-pattern-input')?.value || '',
          match_type: document.getElementById('rule-matchtype-input')?.value || 'CONTAINS',
          rule_mode: ruleMode,
          target_category_id: targetCatId,
          secondary_category_id: isPair ? secondaryCatId : null,
          pair_window_days: isPair ? pairWindowDays : 0,
          account_id: selectedAccountId,
          min_amount: document.getElementById('rule-min-input')?.value || null,
          max_amount: document.getElementById('rule-max-input')?.value || null,
          priority: Number(document.getElementById('rule-prio-input')?.value || 100),
          always_review: Boolean(document.getElementById('rule-always-review-input')?.checked),
        };
        const createdRes = await window.MinEkonomiApp.apiFetch('/api/rules/index.php', {
          method: 'POST',
          body: payload,
        });
        state.ruleModal = null;
        const createdRuleId = createdRes.data?.rule?.id;

        if (applyExisting && createdRuleId) {
          const recatRes = await window.MinEkonomiApp.apiFetch('/api/transactions/recategorize.php', {
            method: 'POST',
            body: {
              rule_id: createdRuleId,
              account_id: selectedAccountId,
              include_manual: false,
              run_ai: false,
              dry_run: false,
            },
          });
          state.lastRecategorizeResult = recatRes.data || null;
          const updCount = recatRes.data?.updated_by_rule_count ?? 0;
          window.MinEkonomiApp.toast(
            `Regel skapad och applicerad på ${updCount} befintliga transaktioner.`,
            'success'
          );
          loadData();
          return;
        }

        window.MinEkonomiApp.toast('Kategoriseringsregel skapad.', 'success');
        render();
      } catch (err) {
        window.MinEkonomiApp.toast(err.message || 'Kunde inte skapa regel.', 'error');
      }
    });

    c.querySelectorAll('[data-edit-cost-basis]').forEach((btn) => {
      btn.addEventListener('click', (e) => {
        e.stopPropagation();
        const tx = findTx(btn.getAttribute('data-edit-cost-basis'));
        if (!tx) return;
        state.costBasisModal = { tx, lastEdited: 'total', saving: false };
        render();
        document.getElementById('tx-cb-total-input')?.focus();
      });
    });

    const txCbTotalInp = document.getElementById('tx-cb-total-input');
    const txCbUnitInp = document.getElementById('tx-cb-unit-input');
    if (txCbTotalInp && txCbUnitInp && state.costBasisModal?.tx) {
      const cbQty = Number.parseFloat(String(state.costBasisModal.tx.quantity || '0')) || 0;
      txCbTotalInp.addEventListener('input', () => {
        if (!state.costBasisModal) return;
        state.costBasisModal.lastEdited = 'total';
        const v = parseSvDecimalInput(txCbTotalInp.value);
        if (v !== null && Number.isFinite(v) && cbQty > 0) {
          txCbUnitInp.value = (v / cbQty).toFixed(4).replace(/\.?0+$/, '').replace('.', ',');
        }
      });
      txCbUnitInp.addEventListener('input', () => {
        if (!state.costBasisModal) return;
        state.costBasisModal.lastEdited = 'unit';
        const v = parseSvDecimalInput(txCbUnitInp.value);
        if (v !== null && Number.isFinite(v) && cbQty > 0) {
          txCbTotalInp.value = (v * cbQty).toFixed(2).replace('.', ',');
        }
      });
    }

    document.getElementById('tx-cb-reset-btn')?.addEventListener('click', async () => {
      const m = state.costBasisModal;
      if (!m?.tx || m.saving) return;
      m.saving = true;
      render();
      try {
        await window.MinEkonomiApp.apiFetch('/api/investments/transaction-cost-basis.php', {
          method: 'PATCH',
          body: { transaction_id: Number(m.tx.id), manual_cost_basis_sek: null },
        });
        state.costBasisModal = null;
        window.MinEkonomiApp.toast('Anskaffningsvärdet återställdes till Auto.', 'success');
        await loadData();
      } catch (err) {
        if (state.costBasisModal) state.costBasisModal.saving = false;
        window.MinEkonomiApp.toast(err.message || 'Kunde inte återställa anskaffningsvärdet.', 'error');
        render();
      }
    });

    document.getElementById('tx-cb-form')?.addEventListener('submit', async (e) => {
      e.preventDefault();
      const m = state.costBasisModal;
      if (!m?.tx || m.saving) return;
      const totalRaw = String(document.getElementById('tx-cb-total-input')?.value || '').trim();
      const unitRaw = String(document.getElementById('tx-cb-unit-input')?.value || '').trim();
      const payload = { transaction_id: Number(m.tx.id) };
      if (totalRaw === '' && unitRaw === '') {
        payload.manual_cost_basis_sek = null;
      } else if (m.lastEdited === 'unit' && unitRaw !== '') {
        payload.unit_cost_sek = unitRaw;
      } else {
        payload.manual_cost_basis_sek = totalRaw;
      }
      m.saving = true;
      render();
      try {
        await window.MinEkonomiApp.apiFetch('/api/investments/transaction-cost-basis.php', {
          method: 'PATCH',
          body: payload,
        });
        state.costBasisModal = null;
        window.MinEkonomiApp.toast('Anskaffningsvärdet uppdaterades.', 'success');
        await loadData();
      } catch (err) {
        if (state.costBasisModal) state.costBasisModal.saving = false;
        window.MinEkonomiApp.toast(err.message || 'Kunde inte spara anskaffningsvärdet.', 'error');
        render();
      }
    });

    c.querySelectorAll('[data-close-modal]').forEach((btn) => {
      btn.addEventListener('click', () => {
        state.extraModal = null;
        state.splitModal = null;
        state.ruleModal = null;
        state.costBasisModal = null;
        render();
      });
    });

    document.getElementById('clear-drilldown-btn')?.addEventListener('click', () => {
      state.tab = 'all';
      resetFiltersAndReload();
    });
  }

  function updateSplitRemainingDisplay() {
    const m = state.splitModal;
    if (!m) return;
    const targetCents = toCents(m.tx.amount_sek);
    let sumCents = 0;
    for (const r of m.rows) {
      sumCents += toCents(r.amount_sek);
    }
    const remainingCents = targetCents - sumCents;
    const balanced = remainingCents === 0 && m.rows.length >= 2 && m.rows.every((r) => Number(r.category_id) > 0 && toCents(r.amount_sek) !== 0);

    const disp = document.getElementById('split-remaining-display');
    if (disp) {
      disp.textContent = formatKr(centsToDecimalStr(remainingCents), 2);
      disp.className = `text-sm font-bold tabular-nums ${remainingCents === 0 ? 'text-emerald-700' : 'text-rose-600'}`;
    }
    const saveBtn = document.getElementById('split-save-btn');
    if (saveBtn) {
      saveBtn.disabled = !balanced;
    }
  }

  let escListenerBound = false;

  function ensureEscListener() {
    if (escListenerBound) return;
    escListenerBound = true;
    document.addEventListener('keydown', (e) => {
      if (e.key === 'Escape' && state.categoryPickerTxId !== null) {
        state.categoryPickerTxId = null;
        state.categoryPickerAnchor = null;
        render();
      }
    });
  }

  function mount(container) {
    ensureEscListener();
    state.container = container;
    const qs = new URLSearchParams(window.location.search);
    const hasDrill = qs.get('from') === 'dashboard';
    state.drilldownContext = hasDrill ? { from: 'dashboard' } : null;

    const tabParam = qs.get('tab');
    if (tabParam && ['all', 'review', 'extraordinary', 'transfers'].includes(tabParam)) {
      state.tab = tabParam;
    } else if (qs.get('needs_review') === '1') {
      state.tab = 'review';
    } else {
      state.tab = 'all';
    }

    const uncatAlias = ['1', 'true', 'yes'].includes(String(qs.get('uncategorized') || '').toLowerCase());
    state.filters = {
      q: qs.get('q') || '',
      account_id: qs.get('account_id') || '',
      category_id: qs.get('category_id') || '',
      category_group_id: qs.get('category_group_id') || qs.get('group_id') || '',
      date_from: qs.get('date_from') || '',
      date_to: qs.get('date_to') || '',
      year: qs.get('year') || '',
      month: qs.get('month') || '',
      include_extraordinary: qs.get('include_extraordinary') ?? '',
      needs_review: qs.get('needs_review') || '',
      source: qs.get('source') || (uncatAlias ? 'UNASSIGNED' : ''),
      min_amount: qs.get('min_amount') || '',
      max_amount: qs.get('max_amount') || '',
      abs_amount: ['1', 'true', 'yes'].includes(String(qs.get('abs_amount') || '').toLowerCase()),
    };
    const qsSortBy = (qs.get('sort_by') || '').toLowerCase();
    const qsSortDir = (qs.get('sort_dir') || '').toLowerCase();
    state.sort = {
      sort_by: ['date', 'account', 'description', 'category', 'status', 'amount', 'quantity', 'price'].includes(qsSortBy) ? qsSortBy : 'date',
      sort_dir: qsSortDir === 'asc' ? 'asc' : 'desc',
    };
    state.page = 1;
    loadData(true);
  }

  return { mount };
})();
