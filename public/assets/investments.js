'use strict';

/**
 * Min Ekonomi — Investeringsportfölj (/investments & /investments/asset/{id})
 * Nordisk Fintech (PC-först >= 1280px, tabular-nums, högerjusterade belopp,
 * 5-stegs status, certifikatlänkar, MA50/MA200/GAV/RSI(14), köpkandidater).
 */
window.MinEkonomiInvestments = (() => {
  const STATUS_META = {
    ACTIVE: { label: 'Aktiv', pill: 'Aktiva', cls: 'bg-emerald-50 text-emerald-700 border-emerald-200' },
    WATCHLIST: { label: 'Bevakning', pill: 'Bevakning', cls: 'bg-blue-50 text-blue-700 border-blue-200' },
    INDIRECT_HOLDING: { label: 'Indirekt', pill: 'Indirekta', cls: 'bg-violet-50 text-violet-700 border-violet-200' },
    EXITED: { label: 'Avslutad', pill: 'Avslutade', cls: 'bg-slate-100 text-slate-600 border-slate-200' },
    DELISTED_FROZEN: { label: 'Avnoterad', pill: 'Avnoterade', cls: 'bg-rose-50 text-rose-700 border-rose-200' },
  };

  const state = {
    assetId: null,
    loading: false,
    loadError: null,
    syncing: false,
    refreshingAnalysis: false,
    accountId: '',
    pensionMode: 'exclude', // exclude | include | only
    statusFilter: 'ACTIVE', // ACTIVE | WATCHLIST | INDIRECT_HOLDING | EXITED | DELISTED_FROZEN | ALL
    periodFilter: 'ALL', // 1M | 3M | 6M | YTD | 1Y | 3Y | ALL | CUSTOM
    customFromDate: '',
    customToDate: '',
    search: '',
    sortKey: 'market_value_sek',
    sortDir: 'desc',
    overview: null,
    detail: null,
    sectors: [],
    allAssets: [],
    container: null,
    chartInstance: null,
    chartToggles: {
      gav: true,
      ma50: true,
      ma200: false,
      trades: true,
    },
    valuationBandMode: 'off', // 'off' | 'latest' | 'step'
    assetModal: null, // null | { mode: 'create' | 'edit', asset: obj | null }
  };

  function esc(val) {
    return window.MinEkonomiApp.escapeHtml(val);
  }

  function currentUser() {
    return window.MinEkonomiApp.getUser();
  }

  function isAdmin() {
    const u = currentUser();
    return u?.family_role === 'FAMILY_ADMIN' || u?.is_system_admin;
  }

  function isMobile() {
    return Boolean(window.MinEkonomiApp?.isMobileMode?.());
  }

  const PERIOD_OPTIONS = [
    ['1M', '1M'],
    ['3M', '3M'],
    ['6M', '6M'],
    ['YTD', 'YTD'],
    ['1Y', '1Å'],
    ['3Y', '3Å'],
    ['ALL', 'Alla'],
    ['CUSTOM', 'Eget intervall'],
  ];

  function todayIso() {
    const d = new Date();
    const y = d.getFullYear();
    const m = String(d.getMonth() + 1).padStart(2, '0');
    const day = String(d.getDate()).padStart(2, '0');
    return `${y}-${m}-${day}`;
  }

  function startOfYearIso() {
    return `${new Date().getFullYear()}-01-01`;
  }

  function formatPerformanceMeta(series) {
    const pRet = series?.portfolio_return_pct !== null && series?.portfolio_return_pct !== undefined
      ? Number.parseFloat(String(series.portfolio_return_pct))
      : null;
    const oRet = series?.omxspi_return_pct !== null && series?.omxspi_return_pct !== undefined
      ? Number.parseFloat(String(series.omxspi_return_pct))
      : null;
    return {
      portReturnPct: Number.isFinite(pRet) ? pRet : null,
      omxReturnPct: Number.isFinite(oRet) ? oRet : null,
      startDate: series?.start_date || (Array.isArray(series?.labels) && series.labels[0]) || null,
      endDate: series?.end_date || (Array.isArray(series?.labels) && series.labels[series.labels.length - 1]) || null,
    };
  }

  function renderPeriodSelectorBar(compact = false) {
    const showCustom = state.periodFilter === 'CUSTOM';
    const pillCls = (active) => compact
      ? `shrink-0 min-h-[36px] rounded-full border px-2.5 text-xs font-semibold transition-colors ${active ? 'border-teal-700 bg-teal-700 text-white' : 'border-slate-200 bg-white text-slate-600'}`
      : `rounded-md px-2.5 py-1 text-xs font-semibold transition-colors ${active ? 'bg-teal-700 text-white shadow-sm' : 'text-slate-600 hover:bg-slate-200/70 hover:text-slate-900'}`;
    const wrapperCls = compact
      ? 'flex items-center gap-1.5 overflow-x-auto no-scrollbar pb-0.5'
      : 'inline-flex flex-wrap items-center gap-0.5 rounded-lg border border-slate-200 bg-slate-50 p-0.5';

    return `
      <div class="${compact ? 'space-y-2' : 'flex flex-wrap items-center justify-between gap-3'}">
        <div class="${compact ? 'flex flex-col gap-2' : 'flex flex-wrap items-center gap-2.5'}">
          ${compact ? '' : '<span class="text-xs font-medium text-slate-500">Tidsspann:</span>'}
          <div class="${wrapperCls}" role="group" aria-label="Tidsspann för graf och kontomatris">
            ${PERIOD_OPTIONS.map(([key, lbl]) => `
              <button type="button" data-inv-period="${key}" class="${pillCls(state.periodFilter === key)}">${esc(lbl)}</button>
            `).join('')}
          </div>
          ${showCustom ? `
            <div class="flex flex-wrap items-center gap-2">
              <label class="inline-flex items-center gap-1.5 text-xs text-slate-600">
                <span>Från</span>
                <input type="date" id="inv-custom-from" value="${esc(state.customFromDate)}"
                  class="${compact ? 'min-h-[38px] text-xs' : 'py-1 text-xs'} rounded-lg border border-slate-300 bg-white px-2 text-slate-900 tabular-nums focus:border-teal-600 focus:outline-none">
              </label>
              <label class="inline-flex items-center gap-1.5 text-xs text-slate-600">
                <span>Till</span>
                <input type="date" id="inv-custom-to" value="${esc(state.customToDate)}"
                  class="${compact ? 'min-h-[38px] text-xs' : 'py-1 text-xs'} rounded-lg border border-slate-300 bg-white px-2 text-slate-900 tabular-nums focus:border-teal-600 focus:outline-none">
              </label>
              <button type="button" id="inv-custom-apply-btn"
                class="${compact ? 'min-h-[38px]' : 'py-1'} rounded-lg bg-teal-700 px-3 text-xs font-semibold text-white hover:bg-teal-800">
                Visa
              </button>
            </div>
          ` : ''}
        </div>
      </div>
    `;
  }

  function renderValuationGaugeHtml(assetType, currentPriceNative, currency, lv, range52w, compact) {
    if (!window.MinEkonomiValuationGauge?.renderValuationGauge) return '';
    const valObj = lv ? {
      negMin: Number(lv.neg_min),
      negMax: Number(lv.neg_max),
      neuMax: Number(lv.neutral_max),
      posMax: Number(lv.pos_max),
      currency: lv.valuation_currency || currency || 'SEK',
      basis: lv.period_label || 'Senaste rapport',
    } : null;
    const r52 = range52w ? { low: Number(range52w.low), high: Number(range52w.high) } : null;
    if (!valObj && !r52) return '';
    return window.MinEkonomiValuationGauge.renderValuationGauge(
      {
        assetType,
        currentPrice: currentPriceNative,
        currency: currency || 'SEK',
        valuation: valObj,
        range52W: r52,
        valuationBasis: lv?.period_label || '',
      },
      { compact: Boolean(compact) }
    );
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

  function statusBadge(status) {
    const m = STATUS_META[status] || { label: status || '—', cls: 'bg-slate-100 text-slate-600 border-slate-200' };
    return `<span class="inline-flex rounded-full border px-2 py-0.5 text-[10px] font-semibold ${m.cls}">${esc(m.label)}</span>`;
  }

  function formatQty(value) {
    const num = Number.parseFloat(String(value ?? '0'));
    if (!Number.isFinite(num)) return '0';
    const isWhole = Math.abs(num - Math.round(num)) < 0.00001;
    return isWhole
      ? Math.round(num).toLocaleString('sv-SE')
      : num.toLocaleString('sv-SE', { minimumFractionDigits: 2, maximumFractionDigits: 4 });
  }

  function destroyChart() {
    if (state.chartInstance) {
      try {
        state.chartInstance.destroy();
      } catch {
        // Ignorera
      }
      state.chartInstance = null;
    }
    if (window.MinEkonomiCharts) {
      window.MinEkonomiCharts.destroyKey('asset_detail_price');
    }
  }

  async function ensureModalMeta() {
    try {
      const [secRes, astRes] = await Promise.all([
        window.MinEkonomiApp.apiFetch('/api/admin/sectors.php'),
        window.MinEkonomiApp.apiFetch('/api/investments/assets.php?status=ALL'),
      ]);
      state.sectors = secRes.data?.sectors || [];
      state.allAssets = astRes.data?.assets || [];
    } catch {
      // Fortsätt ändå med befintlig lista
    }
  }

  function renderErrorFallback(message) {
    const c = state.container;
    if (!c) return;
    const msg = String(message || 'Ett oväntat fel inträffade vid visning av investeringsdata.');
    c.innerHTML = `
      <div class="space-y-4">
        ${state.assetId ? `
          <a href="/investments" data-spa-link class="inline-flex items-center gap-1.5 text-xs font-semibold text-teal-700 hover:text-teal-900">
            ← Tillbaka till Investeringsportfölj
          </a>
        ` : ''}
        <div class="rounded-xl border border-rose-200 bg-rose-50 p-6">
          <h3 class="text-sm font-semibold text-rose-900">Kunde inte visa investeringsvyn</h3>
          <p class="mt-1.5 text-xs text-rose-800">${esc(msg)}</p>
          <div class="mt-4 flex flex-wrap items-center gap-2">
            <button type="button" id="inv-error-retry-btn" class="rounded-lg border border-rose-300 bg-white px-3.5 py-1.5 text-xs font-semibold text-rose-800 hover:bg-rose-100">
              Försök igen
            </button>
          </div>
        </div>
      </div>
    `;
    document.getElementById('inv-error-retry-btn')?.addEventListener('click', () => loadView());
  }

  async function loadView() {
    if (!state.container) return;
    state.loading = true;
    state.loadError = null;
    destroyChart();
    render();

    try {
      if (state.assetId) {
        const res = await window.MinEkonomiApp.apiFetch(`/api/investments/asset.php?id=${state.assetId}`);
        state.detail = res.data;
        state.overview = null;
      } else {
        const qs = new URLSearchParams();
        if (state.accountId) qs.set('account_id', state.accountId);
        qs.set('status', state.statusFilter);
        qs.set('pension_mode', state.pensionMode || 'exclude');
        qs.set('period', state.periodFilter || 'ALL');
        if (state.periodFilter === 'CUSTOM' && state.customFromDate && state.customToDate) {
          qs.set('from_date', state.customFromDate);
          qs.set('to_date', state.customToDate);
        }
        if (state.statusFilter === 'ALL' || state.statusFilter === 'EXITED') {
          qs.set('include_exited', '1');
        }
        const res = await window.MinEkonomiApp.apiFetch(`/api/investments/overview.php?${qs.toString()}`);
        state.overview = res.data;
        state.detail = null;
      }
    } catch (err) {
      console.error('[MinEkonomiInvestments] loadView error:', err);
      state.loadError = err?.message || 'Kunde inte hämta investeringsdata.';
      window.MinEkonomiApp.toast(state.loadError, 'error');
    } finally {
      state.loading = false;
      try {
        render();
      } catch (renderErr) {
        console.error('[MinEkonomiInvestments] render error after loadView:', renderErr);
        renderErrorFallback(renderErr?.message || 'Ett oväntat renderingsfel inträffade.');
      }
    }
  }

  async function syncPrices() {
    state.syncing = true;
    render();
    try {
      const res = await window.MinEkonomiApp.apiFetch('/api/investments/sync-prices.php', {
        method: 'POST',
        body: { force: true },
      });
      const d = res.data || {};
      window.MinEkonomiApp.toast(
        `Kurssynk klar: ${d.assets_synced || 0} uppdaterade, ${d.assets_fallback || 0} fallback, FX ${d.fx_updated || 0}.`,
        'success'
      );
      await loadView();
    } catch (err) {
      window.MinEkonomiApp.toast(err.message || 'Kurssynk misslyckades.', 'error');
    } finally {
      state.syncing = false;
      render();
    }
  }

  function sortHoldings(list) {
    const key = state.sortKey;
    const dir = state.sortDir === 'asc' ? 1 : -1;
    const numericKeys = new Set([
      'quantity', 'avg_cost_sek', 'current_price_sek', 'market_value_sek',
      'unrealized_pnl_sek', 'dividends_sek', 'weight_pct',
      'change_1v_pct', 'change_1m_pct', 'rsi_14',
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
    return `<th class="px-3 py-3 ${alignCls} cursor-pointer select-none hover:text-slate-900 ${active ? 'text-teal-800' : ''}" data-sort-key="${key}">${esc(label)}${arrow}</th>`;
  }

  function render() {
    const c = state.container;
    if (!c) return;

    if (state.loading) {
      const skelCols = isMobile() ? 'grid-cols-2 gap-2.5' : 'grid-cols-4 gap-4';
      c.innerHTML = `
        <div class="space-y-4 animate-pulse">
          <div class="grid ${skelCols}">
            <div class="h-24 rounded-xl bg-white border border-slate-200"></div>
            <div class="h-24 rounded-xl bg-white border border-slate-200"></div>
            <div class="h-24 rounded-xl bg-white border border-slate-200"></div>
            <div class="h-24 rounded-xl bg-white border border-slate-200"></div>
          </div>
          <div class="h-64 rounded-xl bg-white border border-slate-200"></div>
        </div>
      `;
      return;
    }

    if (state.loadError) {
      renderErrorFallback(state.loadError);
      return;
    }

    try {
      const mobile = isMobile();
      if (state.assetId) {
        if (!state.detail) {
          renderErrorFallback('Värdepappersdatan saknas eller kunde inte hämtas.');
          return;
        }
        c.innerHTML = (mobile ? renderMobileAssetDetail(state.detail) : renderAssetDetail(state.detail)) + renderAssetModal();
        bindDetailEvents();
        bindModalEvents();
        renderDetailChart(state.detail);
        return;
      }

      c.innerHTML = (mobile ? renderMobileOverview(state.overview || {}) : renderOverview(state.overview || {})) + renderAssetModal();
      bindOverviewEvents();
      bindModalEvents();
      renderOverviewChart(state.overview || {});
    } catch (err) {
      console.error('[MinEkonomiInvestments] render error:', err);
      renderErrorFallback(err?.message || 'Ett oväntat renderingsfel inträffade.');
    }
  }

  function renderOverview(data) {
    const kpis = data.kpis || {};
    const statusCounts = data.status_counts || {};
    const accounts = data.accounts_matrix || [];
    const rawHoldings = data.holdings || [];
    const q = state.search.trim().toLowerCase();
    const filtered = rawHoldings.filter((h) => {
      if (!q) return true;
      return (h.name || '').toLowerCase().includes(q)
        || (h.isin || '').toLowerCase().includes(q)
        || (h.ticker || '').toLowerCase().includes(q)
        || (h.sector_name || '').toLowerCase().includes(q);
    });
    const holdings = sortHoldings(filtered);

    const unrealNum = Number.parseFloat(kpis.unrealized_pnl_sek || '0');
    const unrealCls = unrealNum >= 0 ? 'text-emerald-600' : 'text-rose-600';
    const realNum = Number.parseFloat(kpis.realized_plus_dividends_sek || '0');
    const realCls = realNum >= 0 ? 'text-emerald-600' : 'text-rose-600';
    const canSync = isAdmin();
    const periodInfo = data.period_info || { period: state.periodFilter, label: state.periodFilter === 'ALL' ? 'Totalt' : state.periodFilter };
    const perfSeries = data.performance_series || {};
    const perfMeta = formatPerformanceMeta(perfSeries);

    const pills = [
      { key: 'ACTIVE', label: 'Aktiva', count: statusCounts.ACTIVE ?? 0 },
      { key: 'WATCHLIST', label: 'Bevakning', count: statusCounts.WATCHLIST ?? 0 },
      { key: 'INDIRECT_HOLDING', label: 'Indirekta', count: statusCounts.INDIRECT_HOLDING ?? 0 },
      { key: 'EXITED', label: 'Avslutade', count: statusCounts.EXITED ?? 0 },
      { key: 'DELISTED_FROZEN', label: 'Avnoterade', count: statusCounts.DELISTED_FROZEN ?? 0 },
      { key: 'ALL', label: 'Alla', count: statusCounts.ALL ?? rawHoldings.length },
    ];

    return `
      <div class="space-y-5">
        <!-- Toppverktyg -->
        <div class="flex flex-wrap items-center justify-between gap-3">
          <div class="flex flex-wrap items-center gap-2.5">
            <div class="inline-flex rounded-lg border border-slate-200 bg-slate-50 p-0.5 text-xs" role="group" aria-label="Pensionsfilter">
              ${[['exclude', 'Exkl. pension'], ['include', 'Inkl. pension'], ['only', 'Endast pension']].map(([mode, lbl]) => `
                <button type="button" data-inv-pension-mode="${mode}"
                  class="rounded-md px-2.5 py-1 font-semibold transition-colors ${state.pensionMode === mode ? 'bg-teal-700 text-white' : 'text-slate-600 hover:text-slate-900'}">
                  ${lbl}
                </button>
              `).join('')}
            </div>
            <p class="text-xs text-slate-500">
              ${state.pensionMode === 'exclude'
                ? 'Visar endast familjens ordinarie investeringskonton.'
                : state.pensionMode === 'include'
                  ? 'Inkluderar dina privata pensionskonton och konton med läsfullmakt.'
                  : 'Visar enbart synliga pensionskonton (se även <a href="/pension" data-spa-link class="font-semibold text-teal-700 underline">Pensionsöversikt</a>).'}
            </p>
          </div>
          <div class="flex items-center gap-2">
            <button type="button" id="new-watchlist-btn"
              class="rounded-lg border border-teal-200 bg-teal-50 px-3.5 py-2 text-xs font-semibold text-teal-800 hover:bg-teal-100">
              + Ny köpkandidat
            </button>
            <a href="/import" data-spa-link class="rounded-lg border border-slate-300 bg-white px-3.5 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50">
              Importera fil (CSV / PDF)
            </a>
            ${canSync ? `
              <button type="button" id="sync-prices-btn" ${state.syncing ? 'disabled' : ''}
                class="rounded-lg bg-teal-700 px-4 py-2 text-xs font-semibold text-white hover:bg-teal-800 disabled:opacity-50">
                ${state.syncing ? 'Synkar kurser…' : 'Synka kurser nu'}
              </button>
            ` : ''}
          </div>
        </div>

        <!-- 4 KPI-kort -->
        <div class="grid grid-cols-4 gap-4">
          <div class="rounded-xl border border-slate-200 bg-white p-5">
            <div class="text-xs font-medium uppercase tracking-wider text-slate-500">Totalt portföljvärde</div>
            <div class="mt-2 text-2xl font-bold tabular-nums text-slate-900">${formatKr(kpis.total_portfolio_value_sek || 0, 0)}</div>
            <div class="mt-1 text-xs tabular-nums text-slate-500">Innehav: ${formatKr(kpis.total_market_value_sek || 0, 0)} · Anskaffat: ${formatKr(kpis.total_cost_basis_sek || 0, 0)}</div>
          </div>
          <div class="rounded-xl border border-slate-200 bg-white p-5">
            <div class="text-xs font-medium uppercase tracking-wider text-slate-500">Orealiserat resultat</div>
            <div class="mt-2 text-2xl font-bold tabular-nums ${unrealCls}">${formatSignedKr(kpis.unrealized_pnl_sek || 0, 0)}</div>
            <div class="mt-1 text-xs font-semibold tabular-nums ${unrealCls}">${formatPct(kpis.unrealized_pnl_pct || 0)}</div>
          </div>
          <div class="rounded-xl border border-slate-200 bg-white p-5">
            <div class="text-xs font-medium uppercase tracking-wider text-slate-500">Realiserat + Utdelningar</div>
            <div class="mt-2 text-2xl font-bold tabular-nums ${realCls}">${formatSignedKr(kpis.realized_plus_dividends_sek || 0, 0)}</div>
            <div class="mt-1 text-xs tabular-nums text-slate-500">Realiserat: ${formatSignedKr(kpis.realized_pnl_sek || 0, 0)} · Utdelning: ${formatKr(kpis.dividends_sek || 0, 0)}</div>
          </div>
          <div class="rounded-xl border border-slate-200 bg-white p-5">
            <div class="text-xs font-medium uppercase tracking-wider text-slate-500">Kontant saldo</div>
            <div class="mt-2 text-2xl font-bold tabular-nums text-slate-900">${formatKr(kpis.cash_balance_sek || 0, 0)}</div>
            <div class="mt-1 text-xs tabular-nums text-slate-500">${kpis.active_holdings_count || 0} aktiva innehav i ${accounts.length} konton</div>
          </div>
        </div>

        <!-- Tidsspannsfilter för Kontomatris & Graf -->
        <div class="rounded-xl border border-slate-200 bg-white px-4 py-2.5">
          ${renderPeriodSelectorBar(false)}
        </div>

        <!-- Kontomatris & Avkastningsgraf mot OMXSPI -->
        <div class="grid grid-cols-12 gap-5">
          <div class="col-span-5 rounded-xl border border-slate-200 bg-white p-5 space-y-3">
            <div class="flex items-center justify-between gap-2">
              <div class="flex flex-wrap items-center gap-2">
                <h2 class="text-sm font-semibold text-slate-900">Kontomatris (Familjens Avanza)</h2>
                <span class="rounded-full border border-slate-200 bg-slate-50 px-2 py-0.5 text-[10px] font-semibold text-slate-600 tabular-nums">${esc(periodInfo.label || 'Totalt')}</span>
              </div>
              ${state.accountId ? `<button type="button" id="clear-acc-filter-btn" class="text-xs font-medium text-teal-700 hover:underline">Visa alla</button>` : ''}
            </div>
            ${accounts.length === 0 ? `
              <div class="py-8 text-center text-xs text-slate-500">
                Inga investeringskonton tillagda ännu. Ladda upp en Avanza-fil under <a href="/import" data-spa-link class="text-teal-700 underline">Import &amp; Avstämning</a>.
              </div>
            ` : `
              <div class="space-y-2.5">
                ${accounts.map((a) => {
                  const selected = String(state.accountId) === String(a.id);
                  const isAllPeriod = (periodInfo.period || 'ALL') === 'ALL';
                  const hasPeriodHist = isAllPeriod ? (a.has_imported_data !== false) : Boolean(a.period_has_history);
                  const pSek = a.period_return_sek ?? a.unrealized_pnl_sek ?? '0.00';
                  const pPct = a.period_return_pct ?? a.unrealized_pnl_pct ?? '0.00';
                  const uNum = Number.parseFloat(String(pSek || '0'));
                  const uCls = uNum > 0 ? 'text-emerald-600' : (uNum < 0 ? 'text-rose-600' : 'text-slate-600');
                  return `
                    <button type="button" data-select-account="${a.id}"
                      class="w-full rounded-xl border p-3.5 text-left transition-colors ${
                        selected ? 'border-teal-600 bg-teal-50/50' : 'border-slate-200 bg-white hover:bg-slate-50'
                      }">
                      <div class="flex items-center justify-between">
                        <div>
                          <span class="text-sm font-semibold text-slate-900">${esc(a.display_name)}</span>
                          ${a.account_number_masked ? `<span class="ml-1.5 text-xs text-slate-400 tabular-nums">(${esc(a.account_number_masked)})</span>` : ''}
                          ${a.account_category === 'PENSION' ? `<span class="ml-1.5 inline-flex rounded-full border px-1.5 py-0.5 text-[9px] font-semibold ${a.is_owner ? 'border-teal-200 bg-teal-50 text-teal-800' : 'border-indigo-200 bg-indigo-50 text-indigo-800'}">${a.is_owner ? 'Pension · Mitt' : `Pension · ${esc(a.owner_name || 'Delat')}`}</span>` : ''}
                        </div>
                        <span class="text-sm font-bold tabular-nums text-slate-900">${formatKr(a.total_value_sek, 0)}</span>
                      </div>
                      <div class="mt-1.5 flex items-center justify-between text-xs text-slate-500 tabular-nums">
                        ${a.has_imported_data === false ? `
                          <span>Manuellt saldo (ej importerat)${a.last_activity_date ? ` · ${esc(a.last_activity_date)}` : ''}</span>
                          <span class="text-slate-400">Väntar på Avanza-import</span>
                        ` : `
                          <span>${a.holdings_count} innehav · Likvid ${formatKr(a.cash_balance_sek, 0)}${a.last_activity_date ? ` · ${esc(a.last_activity_date)}` : ''}</span>
                          ${hasPeriodHist
                            ? `<span class="font-semibold ${uCls}">${formatSignedKr(pSek, 0)} (${formatPct(pPct)})</span>`
                            : `<span class="text-slate-400" title="Färre än 2 snapshots i valt intervall">0 kr (0,00 %)</span>`}
                        `}
                      </div>
                    </button>
                  `;
                }).join('')}
              </div>
            `}
          </div>

          <div class="col-span-7 rounded-xl border border-slate-200 bg-white p-5">
            <div class="mb-2 flex flex-wrap items-start justify-between gap-2">
              <div>
                <h2 class="text-sm font-semibold text-slate-900">Portföljutveckling vs. OMXSPI</h2>
                <p class="text-xs text-slate-500 tabular-nums">
                  ${perfMeta.startDate && perfMeta.endDate
                    ? `${esc(perfMeta.startDate)} – ${esc(perfMeta.endDate)} · Omindexerad till 0,0 % vid startdatum`
                    : 'Omindexerad till 0,0 % vid startdatum.'}
                </p>
              </div>
              ${perfMeta.portReturnPct !== null ? `
                <div class="flex items-center gap-3 text-xs tabular-nums">
                  <span class="font-semibold ${pctClass(perfMeta.portReturnPct)}">Portfölj: ${formatPct(perfMeta.portReturnPct)}</span>
                  <span class="font-medium text-slate-500">OMXSPI: <span class="${pctClass(perfMeta.omxReturnPct)}">${formatPct(perfMeta.omxReturnPct)}</span></span>
                </div>
              ` : ''}
            </div>
            <div id="portfolio-omxspi-chart" class="h-64"></div>
          </div>
        </div>

        <!-- Innehavstabell med statusfilter & kolumnsortering -->
        <div class="rounded-xl border border-slate-200 bg-white overflow-hidden">
          <div class="border-b border-slate-200 bg-slate-50/70 px-4 py-3 space-y-2.5">
            <div class="flex flex-wrap items-center justify-between gap-3">
              <div class="flex flex-wrap items-center gap-1.5">
                ${pills.map((p) => {
                  const active = state.statusFilter === p.key;
                  return `
                    <button type="button" data-status-pill="${p.key}"
                      class="rounded-full border px-3 py-1 text-xs font-semibold transition-colors ${
                        active
                          ? 'border-teal-700 bg-teal-700 text-white'
                          : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-100'
                      }">
                      ${esc(p.label)} <span class="ml-1 tabular-nums opacity-80">${p.count}</span>
                    </button>
                  `;
                }).join('')}
              </div>
              <div class="flex items-center gap-2.5">
                <input type="text" id="inv-search-input" value="${esc(state.search)}" placeholder="Sök bolag, sektor, ISIN…"
                  class="w-56 rounded-lg border border-slate-300 bg-white px-3 py-1 text-xs text-slate-900 focus:border-teal-600 focus:outline-none">
                <select id="inv-account-filter" class="rounded-lg border border-slate-300 bg-white px-2.5 py-1 text-xs text-slate-900 focus:border-teal-600 focus:outline-none">
                  <option value="">Alla familjekonton</option>
                  ${accounts.map((a) => `
                    <option value="${a.id}" ${String(state.accountId) === String(a.id) ? 'selected' : ''}>
                      ${esc(a.display_name)}${a.account_number_masked ? ' (' + esc(a.account_number_masked) + ')' : ''}
                    </option>
                  `).join('')}
                </select>
              </div>
            </div>
          </div>

          ${holdings.length === 0 ? `
            <div class="p-12 text-center">
              <p class="text-sm font-medium text-slate-700">Inga värdepapper i vald kategori.</p>
              <p class="mt-1 text-xs text-slate-500">Byt filter ovan, lägg till en <button type="button" id="empty-new-watchlist-btn" class="text-teal-700 underline">ny köpkandidat</button> eller importera Avanza CSV.</p>
            </div>
          ` : `
            <div class="overflow-x-auto">
              <table class="min-w-full divide-y divide-slate-200 text-sm">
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
                    const isActive = h.status === 'ACTIVE';
                    const isFrozen = h.status === 'DELISTED_FROZEN';
                    const uNum = Number.parseFloat(h.unrealized_pnl_sek || '0');
                    const uCls = uNum >= 0 ? 'text-emerald-600' : 'text-rose-600';
                    const linkedCerts = h.linked_certificates || [];
                    const uAsset = h.underlying_asset || null;
                    return `
                      <tr data-open-asset="${h.id}" class="cursor-pointer hover:bg-teal-50/40 ${h.status === 'EXITED' ? 'opacity-65' : ''}">
                        <td class="px-4 py-3">
                          <div class="flex flex-wrap items-center gap-1.5">
                            <span class="font-semibold text-slate-900">${esc(h.name)}</span>
                            ${h.status !== 'ACTIVE' ? statusBadge(h.status) : ''}
                            ${h.exposure_direction ? `<span class="rounded border px-1.5 py-0.5 text-[10px] font-semibold ${h.exposure_direction === 'INVERSE' ? 'border-rose-200 bg-rose-50 text-rose-700' : 'border-emerald-200 bg-emerald-50 text-emerald-700'}">${h.exposure_direction === 'INVERSE' ? 'Bear / INVERSE' : 'Bull / LONG'}</span>` : ''}
                            ${h.merged_child_count > 0 ? `<span title="Sammanlänkad historik via Parent_Asset_ID" class="rounded-full bg-teal-50 border border-teal-200 px-1.5 py-0.5 text-[10px] font-medium text-teal-800">+${h.merged_child_count} ISIN</span>` : ''}
                          </div>
                          <div class="mt-0.5 flex flex-wrap items-center gap-x-2 text-xs text-slate-400 tabular-nums">
                            <span>${esc(h.isin || h.ticker || '—')} · ${esc(h.currency)}</span>
                            ${h.sector_name ? `<span class="text-slate-500">· ${esc(h.sector_name)}</span>` : ''}
                            ${uAsset ? `<button type="button" data-jump-asset="${uAsset.id}" class="text-teal-700 hover:underline">↗ ${esc(uAsset.name)}</button>` : ''}
                            ${linkedCerts.length > 0 ? `<span class="text-violet-700">${linkedCerts.length} certifikat</span>` : ''}
                          </div>
                        </td>
                        <td class="px-3 py-3 text-right text-xs font-medium tabular-nums text-slate-800">${isActive || isFrozen ? formatQty(h.quantity) : '—'}</td>
                        <td class="px-3 py-3 text-right text-xs tabular-nums text-slate-700">${isActive ? formatKr(h.avg_cost_sek, 2) : '—'}</td>
                        <td class="px-3 py-3 text-right text-xs tabular-nums text-slate-700">
                          ${isFrozen ? '<span class="text-rose-600 font-semibold">0,00 kr</span>' : (h.current_price_sek ? formatKr(h.current_price_sek, 2) : '<span class="text-slate-400">—</span>')}
                        </td>
                        <td class="px-3 py-3 text-right text-xs font-medium tabular-nums ${pctClass(h.change_1v_pct)}">${formatPct(h.change_1v_pct, 1)}</td>
                        <td class="px-3 py-3 text-right text-xs font-medium tabular-nums ${pctClass(h.change_1m_pct)}">${formatPct(h.change_1m_pct, 1)}</td>
                        <td class="px-3 py-3 text-right">${rsiBadge(h.rsi_14)}</td>
                        <td class="px-3 py-2.5">
                          ${(() => {
                            if (!window.MinEkonomiValuationGauge?.renderValuationGauge) return '<span class="text-xs text-slate-400">—</span>';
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
                            if (!valObj && !r52) return '<span class="text-xs text-slate-400">—</span>';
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
                        <td class="px-3 py-3 text-right font-semibold tabular-nums text-slate-900">${isFrozen ? '0 kr' : (isActive ? formatKr(h.market_value_sek, 0) : '—')}</td>
                        <td class="px-3 py-3 text-right text-xs font-semibold tabular-nums ${!isActive ? 'text-slate-400' : uCls}">
                          ${!isActive ? '—' : `${formatSignedKr(h.unrealized_pnl_sek, 0)}<div class="text-[11px]">${formatPct(h.unrealized_pnl_pct)}</div>`}
                        </td>
                        <td class="px-3 py-3 text-right text-xs tabular-nums text-slate-500">${isActive ? `${esc(String(h.weight_pct).replace('.', ','))} %` : '—'}</td>
                      </tr>
                    `;
                  }).join('')}
                </tbody>
              </table>
            </div>
          `}
        </div>

        <!-- Kompakt Nyhetsremsa (Fas 2.1c) -->
        ${(() => {
          const recentNews = Array.isArray(data.recent_news) ? data.recent_news : [];
          if (recentNews.length === 0) return '';
          const sentBadge = (s) => {
            const up = String(s || 'NEUTRAL').toUpperCase();
            if (up === 'POSITIVE') return '<span class="inline-flex rounded px-1.5 py-0.5 text-[10px] font-semibold badge-positive">Positiv</span>';
            if (up === 'NEGATIVE') return '<span class="inline-flex rounded px-1.5 py-0.5 text-[10px] font-semibold badge-negative">Negativ</span>';
            return '<span class="inline-flex rounded px-1.5 py-0.5 text-[10px] font-semibold badge-neutral">Neutral</span>';
          };
          return `
            <div class="rounded-xl border border-slate-200 bg-white overflow-hidden">
              <div class="flex items-center justify-between border-b border-slate-200 bg-slate-50/70 px-4 py-2.5">
                <div class="flex items-center gap-2">
                  <h3 class="text-sm font-semibold text-slate-900">Senaste nyheter &amp; makro</h3>
                  <span class="rounded-full bg-slate-200/80 px-2 py-0.5 text-[10px] font-semibold text-slate-600">${recentNews.length}</span>
                </div>
                <a href="/news" data-spa-link class="text-xs font-semibold text-teal-700 hover:text-teal-800 hover:underline">Visa alla nyheter →</a>
              </div>
              <div class="divide-y divide-slate-100">
                ${recentNews.slice(0, 6).map((item) => {
                  const links = Array.isArray(item.linked_assets) ? item.linked_assets : [];
                  return `
                    <div class="flex flex-wrap items-center justify-between gap-2 px-4 py-2.5 hover:bg-slate-50/70">
                      <div class="min-w-0 flex-1">
                        <div class="flex flex-wrap items-center gap-1.5">
                          ${sentBadge(item.overall_sentiment)}
                          <a href="${esc(item.source_url || '#')}" target="_blank" rel="noopener noreferrer" class="truncate text-xs font-semibold text-slate-900 hover:text-teal-700 hover:underline">${esc(item.headline)}</a>
                          ${links.slice(0, 3).map((la) => `<button type="button" data-jump-asset="${la.family_asset_id}" class="rounded border border-teal-200 bg-teal-50 px-1.5 py-0.5 text-[10px] font-medium text-teal-800 hover:bg-teal-100">${esc(la.asset_ticker || la.asset_name)}</button>`).join('')}
                        </div>
                        ${item.news_summary ? `<p class="mt-0.5 truncate text-[11px] text-slate-500">${esc(item.news_summary)}</p>` : ''}
                      </div>
                      <span class="whitespace-nowrap text-[11px] tabular-nums text-slate-400">${esc(String(item.published_at || '').slice(0, 10))}</span>
                    </div>
                  `;
                }).join('')}
              </div>
            </div>
          `;
        })()}
      </div>
    `;
  }

  function renderAssetDetail(detail) {
    const a = detail.asset || {};
    const s = detail.summary || {};
    const ind = s.indicators || {};
    const txs = detail.transactions || [];
    const perAcc = detail.per_account || [];
    const merged = a.merged_children || [];
    const switcher = detail.switcher_assets || [];
    const linkedCerts = a.linked_certificates || [];
    const uAsset = a.underlying_asset || null;
    const range52w = ind.range_52w || null;

    const uNum = Number.parseFloat(s.unrealized_pnl_sek || '0');
    const uCls = uNum >= 0 ? 'text-emerald-600' : 'text-rose-600';
    const rNum = Number.parseFloat(s.realized_pnl_sek || '0');
    const rCls = rNum >= 0 ? 'text-emerald-600' : 'text-rose-600';
    const canEdit = isAdmin() || (a.status === 'WATCHLIST' && Number(a.tx_count || 0) === 0);
    const canDelete = (isAdmin() || a.status === 'WATCHLIST') && Number(a.tx_count || 0) === 0;

    // Gruppera switcher per status
    const groups = ['ACTIVE', 'INDIRECT_HOLDING', 'WATCHLIST', 'EXITED', 'DELISTED_FROZEN'];
    const switcherHtml = groups.map((g) => {
      const items = switcher.filter((x) => x.status === g);
      if (items.length === 0) return '';
      const meta = STATUS_META[g] || { pill: g };
      return `<optgroup label="${esc(meta.pill)}">${items.map((x) =>
        `<option value="${x.id}" ${Number(x.id) === Number(a.id) ? 'selected' : ''}>${esc(x.name)}${x.ticker ? ' (' + esc(x.ticker) + ')' : ''}</option>`
      ).join('')}</optgroup>`;
    }).join('');

    return `
      <div class="space-y-5">
        <!-- Header & Asset-switcher -->
        <div class="flex flex-wrap items-start justify-between gap-4">
          <div>
            <a href="/investments" data-spa-link class="inline-flex items-center gap-1.5 text-xs font-semibold text-teal-700 hover:text-teal-900">
              ← Tillbaka till Investeringsportfölj
            </a>
            <div class="mt-1.5 flex flex-wrap items-center gap-2.5">
              <h2 class="text-xl font-bold text-slate-900">${esc(a.name)}</h2>
              ${statusBadge(a.status)}
              ${a.exposure_direction ? `<span class="rounded-full border px-2.5 py-0.5 text-xs font-semibold ${a.exposure_direction === 'INVERSE' ? 'border-rose-200 bg-rose-50 text-rose-700' : 'border-emerald-200 bg-emerald-50 text-emerald-700'}">${a.exposure_direction === 'INVERSE' ? 'Bear / INVERSE' : 'Bull / LONG'}</span>` : ''}
            </div>
            <p class="mt-0.5 text-xs text-slate-500 tabular-nums">
              ISIN: ${esc(a.isin || '—')} · Sektor: ${esc(a.sector_name || 'Övrigt')} · Valuta: ${esc(a.currency || 'SEK')}
              ${a.country ? ` · Land: ${esc(a.country)}` : ''}
              ${a.price_symbol ? ` · Symbol: <code>${esc(a.price_symbol)}</code>` : ''}
              ${merged.length > 0 ? ` · Sammanlänkad med: ${merged.map((m) => esc(m.isin || m.name)).join(', ')}` : ''}
            </p>
          </div>
          <div class="flex flex-wrap items-center gap-2">
            <button type="button" id="detail-ask-ai-btn"
              class="inline-flex items-center gap-1.5 rounded-lg bg-indigo-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-indigo-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500">
              <span>Fråga AI om detta bolag</span>
            </button>
            ${switcher.length > 1 ? `
              <select id="asset-switcher-select" class="max-w-[260px] rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-medium text-slate-800 focus:border-teal-600 focus:outline-none">
                ${switcherHtml}
              </select>
            ` : ''}
            ${canEdit ? `
              <button type="button" id="edit-detail-asset-btn" class="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50">
                Redigera
              </button>
            ` : ''}
            ${canDelete ? `
              <button type="button" id="delete-detail-asset-btn" class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-1.5 text-xs font-semibold text-rose-700 hover:bg-rose-100">
                Ta bort
              </button>
            ` : ''}
          </div>
        </div>

        <!-- Indikator-pills: 1D, 1V, 1M, YTD, RSI(14), 52V-spann -->
        <div class="flex flex-wrap items-center gap-3 rounded-xl border border-slate-200 bg-white px-4 py-3">
          <div class="flex items-center gap-1.5 text-xs">
            <span class="text-slate-500">1D</span>
            <span class="font-semibold tabular-nums ${pctClass(ind.change_1d_pct)}">${formatPct(ind.change_1d_pct, 2)}</span>
          </div>
          <span class="text-slate-200">|</span>
          <div class="flex items-center gap-1.5 text-xs">
            <span class="text-slate-500">1V</span>
            <span class="font-semibold tabular-nums ${pctClass(ind.change_1v_pct)}">${formatPct(ind.change_1v_pct, 2)}</span>
          </div>
          <span class="text-slate-200">|</span>
          <div class="flex items-center gap-1.5 text-xs">
            <span class="text-slate-500">1M</span>
            <span class="font-semibold tabular-nums ${pctClass(ind.change_1m_pct)}">${formatPct(ind.change_1m_pct, 2)}</span>
          </div>
          <span class="text-slate-200">|</span>
          <div class="flex items-center gap-1.5 text-xs">
            <span class="text-slate-500">I år</span>
            <span class="font-semibold tabular-nums ${pctClass(ind.change_ytd_pct)}">${formatPct(ind.change_ytd_pct, 2)}</span>
          </div>
          <span class="text-slate-200">|</span>
          <div class="flex items-center gap-1.5 text-xs">
            <span class="text-slate-500">RSI(14)</span>
            ${rsiBadge(ind.rsi_14)}
          </div>
          ${range52w ? `
            <span class="text-slate-200">|</span>
            <div class="flex items-center gap-2 text-xs min-w-[230px]">
              <span class="text-slate-500 whitespace-nowrap">52V-spann</span>
              <span class="tabular-nums text-slate-600">${esc(String(range52w.low).replace('.', ','))}</span>
              <div class="relative h-2 w-24 rounded-full bg-slate-200">
                <div class="absolute top-1/2 h-3 w-3 -translate-x-1/2 -translate-y-1/2 rounded-full border-2 border-white bg-teal-700 shadow" style="left: ${Math.max(0, Math.min(100, Number(range52w.position_pct || 50)))}%"></div>
              </div>
              <span class="tabular-nums text-slate-600">${esc(String(range52w.high).replace('.', ','))}</span>
            </div>
          ` : ''}
        </div>

        <!-- Värderingsmätare (3-zons Negativ/Neutral/Positiv eller 52V-spann) -->
        ${(() => {
          if (!window.MinEkonomiValuationGauge?.renderValuationGauge) return '';
          const lv = detail.latest_valuation || null;
          const valObj = lv ? {
            negMin: Number(lv.neg_min),
            negMax: Number(lv.neg_max),
            neuMax: Number(lv.neutral_max),
            posMax: Number(lv.pos_max),
            currency: lv.valuation_currency || a.currency || 'SEK',
            basis: lv.period_label || 'Senaste rapport',
          } : null;
          const r52 = range52w ? { low: Number(range52w.low), high: Number(range52w.high) } : null;
          if (!valObj && !r52) return '';
          return window.MinEkonomiValuationGauge.renderValuationGauge(
            {
              assetType: a.asset_type,
              currentPrice: s.current_price_native,
              currency: a.currency || 'SEK',
              valuation: valObj,
              range52W: r52,
              valuationBasis: lv?.period_label || '',
            },
            { compact: false }
          );
        })()}

        <!-- Nyckeltal -->
        <div class="grid grid-cols-5 gap-3.5">
          <div class="rounded-xl border border-slate-200 bg-white p-4">
            <div class="text-[11px] font-medium uppercase tracking-wider text-slate-500">Antal</div>
            <div class="mt-1.5 text-xl font-bold tabular-nums text-slate-900">${formatQty(s.quantity)}</div>
            <div class="mt-0.5 text-xs tabular-nums text-slate-500">GAV: ${formatKr(s.avg_cost_sek, 2)}</div>
          </div>
          <div class="rounded-xl border border-slate-200 bg-white p-4">
            <div class="text-[11px] font-medium uppercase tracking-wider text-slate-500">Marknadsvärde</div>
            <div class="mt-1.5 text-xl font-bold tabular-nums text-slate-900">${a.status === 'DELISTED_FROZEN' ? '0 kr' : formatKr(s.market_value_sek, 0)}</div>
            <div class="mt-0.5 text-xs tabular-nums text-slate-500">Kurs: ${s.current_price_sek ? formatKr(s.current_price_sek, 2) : '—'}</div>
          </div>
          <div class="rounded-xl border border-slate-200 bg-white p-4">
            <div class="text-[11px] font-medium uppercase tracking-wider text-slate-500">Orealiserat</div>
            <div class="mt-1.5 text-xl font-bold tabular-nums ${uCls}">${formatSignedKr(s.unrealized_pnl_sek, 0)}</div>
            <div class="mt-0.5 text-xs font-semibold tabular-nums ${uCls}">${formatPct(s.unrealized_pnl_pct)}</div>
          </div>
          <div class="rounded-xl border border-slate-200 bg-white p-4">
            <div class="text-[11px] font-medium uppercase tracking-wider text-slate-500">Realiserat resultat</div>
            <div class="mt-1.5 text-xl font-bold tabular-nums ${rCls}">${formatSignedKr(s.realized_pnl_sek, 0)}</div>
            <div class="mt-0.5 text-xs tabular-nums text-slate-500">Courtage: ${formatKr(s.fees_sek, 0)}</div>
          </div>
          <div class="rounded-xl border border-slate-200 bg-white p-4">
            <div class="text-[11px] font-medium uppercase tracking-wider text-slate-500">Utdelningar</div>
            <div class="mt-1.5 text-xl font-bold tabular-nums text-emerald-700">${formatKr(s.dividends_sek, 0)}</div>
            <div class="mt-0.5 text-xs tabular-nums text-slate-500">Källskatt: ${formatKr(s.taxes_sek, 0)}</div>
          </div>
        </div>

        <!-- Kurshistorik + Högerkolumn -->
        <div class="grid grid-cols-12 gap-5">
          <div class="col-span-8 rounded-xl border border-slate-200 bg-white p-5">
            <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
              <h3 class="text-sm font-semibold text-slate-900">Kurshistorik (${esc(a.currency || 'SEK')})</h3>
              <div class="flex flex-wrap items-center gap-3 text-xs">
                <label class="inline-flex items-center gap-1.5 cursor-pointer text-slate-700">
                  <input type="checkbox" data-chart-toggle="gav" ${state.chartToggles.gav ? 'checked' : ''} class="rounded border-slate-300 text-slate-700"> GAV
                </label>
                <label class="inline-flex items-center gap-1.5 cursor-pointer text-blue-700">
                  <input type="checkbox" data-chart-toggle="ma50" ${state.chartToggles.ma50 ? 'checked' : ''} class="rounded border-slate-300 text-blue-600"> MA50
                </label>
                <label class="inline-flex items-center gap-1.5 cursor-pointer text-amber-700">
                  <input type="checkbox" data-chart-toggle="ma200" ${state.chartToggles.ma200 ? 'checked' : ''} class="rounded border-slate-300 text-amber-600"> MA200
                </label>
                <label class="inline-flex items-center gap-1.5 cursor-pointer text-emerald-700">
                  <input type="checkbox" data-chart-toggle="trades" ${state.chartToggles.trades ? 'checked' : ''} class="rounded border-slate-300 text-emerald-600"> Köp/Sälj
                </label>
                ${(detail.valuation_bands || []).length > 0 ? `
                  <span class="text-slate-200">|</span>
                  <label class="inline-flex items-center gap-1.5 text-slate-600">
                    <span>Band:</span>
                    <select id="asset-val-band-mode" class="rounded border border-slate-300 bg-white px-2 py-0.5 text-[11px] font-medium text-slate-700">
                      <option value="off" ${state.valuationBandMode === 'off' ? 'selected' : ''}>Av</option>
                      <option value="latest" ${state.valuationBandMode === 'latest' ? 'selected' : ''}>Senaste</option>
                      <option value="step" ${state.valuationBandMode === 'step' ? 'selected' : ''}>Stegvis</option>
                    </select>
                  </label>
                ` : ''}
              </div>
            </div>
            <div id="asset-price-chart" class="h-72"></div>
          </div>

          <div class="col-span-4 space-y-4">
            ${uAsset ? `
              <div class="rounded-xl border border-violet-200 bg-violet-50/50 p-4">
                <div class="text-[11px] font-semibold uppercase tracking-wider text-violet-700">Underliggande bolag</div>
                <button type="button" data-jump-asset="${uAsset.id}" class="mt-1 text-sm font-bold text-slate-900 hover:text-teal-700 hover:underline">
                  ${esc(uAsset.name)} →
                </button>
                <div class="mt-0.5 text-xs text-slate-600 tabular-nums">${esc(uAsset.isin || uAsset.ticker || '—')} · ${esc(uAsset.status)}</div>
                <p class="mt-2 text-[11px] text-slate-500">Räknas inte dubbelt i familjens totala portföljvärde.</p>
              </div>
            ` : ''}

            ${linkedCerts.length > 0 ? `
              <div class="rounded-xl border border-slate-200 bg-white p-4">
                <h3 class="text-sm font-semibold text-slate-900 mb-2">Länkade certifikat (${linkedCerts.length})</h3>
                <div class="space-y-2">
                  ${linkedCerts.map((lc) => `
                    <button type="button" data-jump-asset="${lc.id}" class="w-full rounded-lg border border-slate-200 bg-slate-50/70 p-2.5 text-left hover:bg-teal-50/40">
                      <div class="flex items-center justify-between gap-2">
                        <span class="text-xs font-semibold text-slate-900">${esc(lc.name)}</span>
                        <span class="rounded border px-1.5 py-0.5 text-[10px] font-semibold ${lc.exposure_direction === 'INVERSE' ? 'border-rose-200 bg-rose-50 text-rose-700' : 'border-emerald-200 bg-emerald-50 text-emerald-700'}">${esc(lc.exposure_direction)}</span>
                      </div>
                      <div class="mt-1 flex justify-between text-[11px] text-slate-500 tabular-nums">
                        <span>Antal: ${formatQty(lc.quantity)}</span>
                        <span>${formatKr(lc.market_value_sek, 0)}</span>
                      </div>
                    </button>
                  `).join('')}
                </div>
              </div>
            ` : ''}

            <div class="rounded-xl border border-slate-200 bg-white p-4">
              <h3 class="text-sm font-semibold text-slate-900 mb-2.5">Fördelning per familjekonto</h3>
              <div class="space-y-2">
                ${perAcc.map((pa) => `
                  <div class="rounded-lg border border-slate-200 bg-slate-50/70 p-3 text-xs">
                    <div class="flex items-center justify-between font-semibold text-slate-900">
                      <span>
                        ${esc(pa.display_name)} (${esc(pa.account_number_masked)})
                        ${pa.account_category === 'PENSION' ? `<span class="ml-1 inline-flex rounded-full border px-1.5 py-0.5 text-[9px] font-semibold ${pa.is_owner ? 'border-teal-200 bg-teal-50 text-teal-800' : 'border-indigo-200 bg-indigo-50 text-indigo-800'}">${pa.is_owner ? 'Pension' : `Delat: ${esc(pa.owner_name || '')}`}</span>` : ''}
                      </span>
                      <span class="tabular-nums">${formatKr(pa.market_value_sek, 0)}</span>
                    </div>
                    <div class="mt-1 flex justify-between text-slate-500 tabular-nums">
                      <span>Antal: ${formatQty(pa.quantity)} · GAV ${formatKr(pa.avg_cost_sek, 2)}</span>
                      <span>Utdelning: ${formatKr(pa.dividends_sek, 0)}</span>
                    </div>
                  </div>
                `).join('') || '<div class="text-xs text-slate-400">Ingen kontodata (bevakning eller indirekt exponering).</div>'}
              </div>
            </div>
          </div>
        </div>

        <!-- Senaste analys & Senaste nyheter (Fas 2.1c) -->
        ${(() => {
          const card = detail.latest_analysis_card || null;
          const cardData = card;
          const assetNews = Array.isArray(detail.news) ? detail.news : [];
          const sentBadge = (s) => {
            const up = String(s || 'NEUTRAL').toUpperCase();
            if (up === 'POSITIVE') return '<span class="inline-flex rounded-md px-2 py-0.5 text-[11px] font-semibold badge-positive">Positiv</span>';
            if (up === 'NEGATIVE') return '<span class="inline-flex rounded-md px-2 py-0.5 text-[11px] font-semibold badge-negative">Negativ</span>';
            return '<span class="inline-flex rounded-md px-2 py-0.5 text-[11px] font-semibold badge-neutral">Neutral</span>';
          };
          const signalArrow = (sig) => {
            const u = String(sig || '').toUpperCase();
            if (u.includes('POSITIV') || u.includes('BULL') || u.includes('UP')) return '↗';
            if (u.includes('NEGATIV') || u.includes('BEAR') || u.includes('DOWN')) return '↘';
            return '→';
          };
          const sourceBadge = card
            ? (card.source === 'ON_DEMAND'
              ? '<span class="rounded-full border border-teal-200 bg-teal-50 px-2 py-0.5 text-[10px] font-semibold text-teal-800">On-demand</span>'
              : `<span class="rounded-full border border-blue-200 bg-blue-50 px-2 py-0.5 text-[10px] font-semibold text-blue-800">Veckobrev ${esc(card.year_week || '')}</span>`)
            : '';
          const rawCard = card?.raw_card || {};
          const bullets = Array.isArray(rawCard.key_points || rawCard.bullets)
            ? (rawCard.key_points || rawCard.bullets)
            : [];
          return `
            <div class="grid grid-cols-12 gap-5">
              <div class="col-span-6 rounded-xl border border-slate-200 bg-white p-5 flex flex-col">
                <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
                  <div class="flex flex-wrap items-center gap-2">
                    <h3 class="text-sm font-semibold text-slate-900">Senaste analys</h3>
                    ${sourceBadge}
                    ${cardData?.sentiment ? sentBadge(cardData.sentiment) : ''}
                  </div>
                  <button type="button" id="detail-refresh-analysis-btn" ${state.refreshingAnalysis ? 'disabled' : ''} class="rounded-lg border border-teal-200 bg-teal-50 px-3 py-1.5 text-xs font-semibold text-teal-800 hover:bg-teal-100 disabled:opacity-50">
                    ${state.refreshingAnalysis ? 'Analyserar…' : '↻ Uppdatera analys'}
                  </button>
                </div>
                ${card && cardData ? `
                  <div class="space-y-2.5 text-xs text-slate-700 flex-1">
                    ${cardData.signal_label || cardData.signal ? `
                      <div class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-slate-50 px-2.5 py-1 font-semibold text-slate-800">
                        <span>${esc(cardData.signal_arrow || signalArrow(cardData.signal_label || cardData.signal || cardData.sentiment))}</span>
                        <span>${esc(cardData.signal_label || cardData.signal)}</span>
                      </div>
                    ` : ''}
                    <p class="leading-relaxed text-slate-700">${esc(cardData.summary || cardData.comment || cardData.conclusion || 'Ingen sammanfattning tillgänglig.')}</p>
                    ${bullets.length > 0 ? `
                      <ul class="list-disc pl-4 space-y-1 text-slate-600">
                        ${bullets.slice(0, 5).map((b) => `<li>${esc(b)}</li>`).join('')}
                      </ul>
                    ` : ''}
                    <div class="pt-2 border-t border-slate-100 flex items-center justify-between text-[11px] text-slate-400">
                      <span>Uppdaterad: <span class="tabular-nums">${esc(String(card.analysis_date || '').slice(0, 16))}</span></span>
                      <a href="/news" data-spa-link class="font-medium text-teal-700 hover:underline">Öppna veckobrev →</a>
                    </div>
                  </div>
                ` : `
                  <div class="rounded-lg border border-dashed border-slate-200 bg-slate-50/70 p-6 text-center text-xs text-slate-500">
                    Ingen on-demand- eller veckobrevsanalys sparad ännu. Klicka på <strong>↻ Uppdatera analys</strong> för att skapa en första AI-bedömning.
                  </div>
                `}
              </div>

              <div class="col-span-6 rounded-xl border border-slate-200 bg-white overflow-hidden flex flex-col">
                <div class="flex items-center justify-between border-b border-slate-200 bg-slate-50/70 px-4 py-3">
                  <h3 class="text-sm font-semibold text-slate-900">Senaste nyheter (${assetNews.length})</h3>
                  <a href="/news" data-spa-link class="text-xs font-semibold text-teal-700 hover:underline">Visa alla i /news →</a>
                </div>
                ${assetNews.length === 0 ? `
                  <div class="p-6 text-center text-xs text-slate-400">Inga kopplade bolagsnyheter ännu.</div>
                ` : `
                  <div class="divide-y divide-slate-100 max-h-80 overflow-y-auto">
                    ${assetNews.slice(0, 8).map((n) => `
                      <div class="p-3.5 hover:bg-slate-50/70">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                          <div class="flex items-center gap-1.5 min-w-0">
                            ${sentBadge(n.asset_impact_sentiment || n.overall_sentiment)}
                            <a href="${esc(n.source_url || '#')}" target="_blank" rel="noopener noreferrer" class="truncate text-xs font-semibold text-slate-900 hover:text-teal-700 hover:underline">${esc(n.headline)}</a>
                          </div>
                          <span class="text-[10px] tabular-nums text-slate-400 whitespace-nowrap">${esc(String(n.published_at || '').slice(0, 10))}</span>
                        </div>
                        ${n.news_summary ? `<p class="mt-1 text-[11px] leading-relaxed text-slate-600">${esc(n.news_summary)}</p>` : ''}
                        ${n.asset_impact_note ? `<p class="mt-1 text-[11px] text-teal-800 bg-teal-50/70 rounded px-2 py-1">${esc(n.asset_impact_note)}</p>` : ''}
                      </div>
                    `).join('')}
                  </div>
                `}
              </div>
            </div>
          `;
        })()}

        <!-- Kvartalsrapporter & 6-sektions analys (Fas 2.1b) -->
        <div id="asset-report-viewer-mount"></div>

        <!-- Transaktions- & Corporate Action-historik -->
        <div class="rounded-xl border border-slate-200 bg-white overflow-hidden">
          <div class="border-b border-slate-200 bg-slate-50/70 px-4 py-3">
            <h3 class="text-sm font-semibold text-slate-900">Transaktioner &amp; Corporate Actions (${txs.length} st)</h3>
          </div>
          ${txs.length === 0 ? `
            <div class="p-8 text-center text-xs text-slate-400">Inga importerade transaktioner kopplade till detta värdepapper.</div>
          ` : `
            <div class="overflow-x-auto">
              <table class="min-w-full divide-y divide-slate-200 text-xs">
                <thead class="bg-slate-50 text-[11px] font-medium uppercase tracking-wider text-slate-500">
                  <tr>
                    <th class="px-4 py-2.5 text-left">Datum</th>
                    <th class="px-3 py-2.5 text-left">Konto</th>
                    <th class="px-3 py-2.5 text-left">Typ / Beteende</th>
                    <th class="px-3 py-2.5 text-right">Antal</th>
                    <th class="px-3 py-2.5 text-right">Belopp (SEK)</th>
                    <th class="px-3 py-2.5 text-right">Antal efter</th>
                    <th class="px-3 py-2.5 text-right">GAV efter</th>
                    <th class="px-4 py-2.5 text-right">Realiserat</th>
                  </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                  ${txs.map((t) => {
                    const rVal = Number.parseFloat(t.realized_pnl_sek || '0');
                    return `
                      <tr class="hover:bg-slate-50/70">
                        <td class="px-4 py-2.5 tabular-nums text-slate-600">${esc(t.transaction_date)}</td>
                        <td class="px-3 py-2.5 text-slate-700">${esc(t.account_display_name)} <span class="text-slate-400 tabular-nums">(${esc(t.account_number_masked)})</span></td>
                        <td class="px-3 py-2.5">
                          <span class="font-semibold text-slate-900">${esc(t.broker_type_raw)}</span>
                          <span class="ml-1 rounded bg-slate-100 px-1.5 py-0.5 text-[10px] text-slate-600">${esc(t.canonical_behavior_code)}</span>
                          ${t.asset_isin && t.asset_isin !== a.isin ? `<div class="text-[10px] text-teal-700">Tidigare ISIN: ${esc(t.asset_isin)}</div>` : ''}
                        </td>
                        <td class="px-3 py-2.5 text-right tabular-nums text-slate-800">${formatQty(t.quantity)}</td>
                        <td class="px-3 py-2.5 text-right font-medium tabular-nums text-slate-900">${formatKr(t.amount_sek, 2)}</td>
                        <td class="px-3 py-2.5 text-right tabular-nums text-slate-600">${formatQty(t.quantity_after)}</td>
                        <td class="px-3 py-2.5 text-right tabular-nums text-slate-700">${formatKr(t.avg_cost_sek_after, 2)}</td>
                        <td class="px-4 py-2.5 text-right font-semibold tabular-nums ${rVal > 0 ? 'text-emerald-600' : (rVal < 0 ? 'text-rose-600' : 'text-slate-400')}">
                          ${rVal !== 0 ? formatSignedKr(t.realized_pnl_sek, 2) : '—'}
                        </td>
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

  function renderMobileOverview(data) {
    const kpis = data.kpis || {};
    const statusCounts = data.status_counts || {};
    const accounts = data.accounts_matrix || [];
    const rawHoldings = data.holdings || [];
    const q = state.search.trim().toLowerCase();
    const filtered = rawHoldings.filter((h) => {
      if (!q) return true;
      return (h.name || '').toLowerCase().includes(q)
        || (h.isin || '').toLowerCase().includes(q)
        || (h.ticker || '').toLowerCase().includes(q)
        || (h.sector_name || '').toLowerCase().includes(q);
    });
    const holdings = sortHoldings(filtered);

    const unrealNum = Number.parseFloat(kpis.unrealized_pnl_sek || '0');
    const unrealCls = unrealNum >= 0 ? 'text-emerald-700' : 'text-rose-700';
    const periodInfo = data.period_info || { period: state.periodFilter, label: state.periodFilter === 'ALL' ? 'Totalt' : state.periodFilter };
    const perfMeta = formatPerformanceMeta(data.performance_series || {});
    const hasPeriodCmp = perfMeta.portReturnPct !== null;
    const periodDiff = (perfMeta.portReturnPct !== null && perfMeta.omxReturnPct !== null)
      ? (perfMeta.portReturnPct - perfMeta.omxReturnPct)
      : null;
    const canSync = isAdmin();

    const pills = [
      { key: 'ACTIVE', label: 'Aktiva', count: statusCounts.ACTIVE ?? 0 },
      { key: 'WATCHLIST', label: 'Bevakning', count: statusCounts.WATCHLIST ?? 0 },
      { key: 'INDIRECT_HOLDING', label: 'Indirekta', count: statusCounts.INDIRECT_HOLDING ?? 0 },
      { key: 'EXITED', label: 'Avslutade', count: statusCounts.EXITED ?? 0 },
      { key: 'DELISTED_FROZEN', label: 'Avnoterade', count: statusCounts.DELISTED_FROZEN ?? 0 },
      { key: 'ALL', label: 'Alla', count: statusCounts.ALL ?? rawHoldings.length },
    ];

    const recentNews = Array.isArray(data.recent_news) ? data.recent_news : [];
    const sentBadge = (s) => {
      const up = String(s || 'NEUTRAL').toUpperCase();
      if (up === 'POSITIVE') return '<span class="inline-flex rounded px-1.5 py-0.5 text-[10px] font-semibold badge-positive">Positiv</span>';
      if (up === 'NEGATIVE') return '<span class="inline-flex rounded px-1.5 py-0.5 text-[10px] font-semibold badge-negative">Negativ</span>';
      return '<span class="inline-flex rounded px-1.5 py-0.5 text-[10px] font-semibold badge-neutral">Neutral</span>';
    };

    const sortOptions = [
      ['market_value_sek:desc', 'Marknadsvärde (högst)'],
      ['unrealized_pnl_sek:desc', 'Orealiserat (högst)'],
      ['change_1v_pct:desc', '1V utveckling (bäst)'],
      ['change_1m_pct:desc', '1M utveckling (bäst)'],
      ['rsi_14:asc', 'RSI(14) (lägst först)'],
      ['name:asc', 'Namn (A–Ö)'],
    ];
    const currentSortVal = `${state.sortKey}:${state.sortDir}`;

    return `
      <div class="space-y-3.5 w-full max-w-full min-w-0">
        <!-- Mobil kontrollrad -->
        <div class="rounded-2xl border border-slate-200 bg-white p-3 space-y-2.5">
          <div class="grid grid-cols-3 gap-1 rounded-xl border border-slate-200 bg-slate-50 p-1" role="group" aria-label="Pensionsfilter">
            ${[['exclude', 'Exkl. pen.'], ['include', 'Inkl. pen.'], ['only', 'Pension']].map(([mode, lbl]) => `
              <button type="button" data-inv-pension-mode="${mode}"
                class="min-h-[40px] rounded-lg px-2 text-xs font-semibold transition-colors ${state.pensionMode === mode ? 'bg-teal-700 text-white' : 'text-slate-600'}">
                ${lbl}
              </button>
            `).join('')}
          </div>

          ${renderPeriodSelectorBar(true)}

          <select id="inv-account-filter" class="w-full min-h-[44px] rounded-xl border border-slate-300 bg-white px-3 text-slate-900">
            <option value="">Alla familjekonton</option>
            ${accounts.map((a) => `
              <option value="${a.id}" ${String(state.accountId) === String(a.id) ? 'selected' : ''}>
                ${esc(a.display_name)}${a.account_number_masked ? ' (' + esc(a.account_number_masked) + ')' : ''}
              </option>
            `).join('')}
          </select>

          <div class="flex items-center gap-2">
            <button type="button" id="new-watchlist-btn"
              class="flex-1 min-h-[44px] rounded-xl border border-teal-200 bg-teal-50 px-3 text-xs font-semibold text-teal-800">
              + Köpkandidat
            </button>
            ${canSync ? `
              <button type="button" id="sync-prices-btn" ${state.syncing ? 'disabled' : ''}
                class="flex-1 min-h-[44px] rounded-xl bg-teal-700 px-3 text-xs font-semibold text-white disabled:opacity-50">
                ${state.syncing ? 'Synkar…' : 'Synka kurser'}
              </button>
            ` : ''}
          </div>
        </div>

        <!-- 2x2 KPI-kort -->
        <div class="grid grid-cols-2 gap-2.5">
          <div class="rounded-2xl border border-slate-200 bg-white p-3.5 min-w-0">
            <div class="text-[11px] font-medium text-slate-500">Totalt marknadsvärde</div>
            <div class="mt-1 text-lg font-bold tabular-nums text-slate-900 truncate">${formatKr(kpis.total_portfolio_value_sek || 0, 0)}</div>
            <div class="mt-0.5 text-[11px] tabular-nums text-slate-500 truncate">Innehav: ${formatKr(kpis.total_market_value_sek || 0, 0)}</div>
          </div>
          <div class="rounded-2xl border border-slate-200 bg-white p-3.5 min-w-0">
            <div class="text-[11px] font-medium text-slate-500">Total avkastning</div>
            <div class="mt-1 text-lg font-bold tabular-nums ${unrealCls} truncate">${formatSignedKr(kpis.unrealized_pnl_sek || 0, 0)}</div>
            <div class="mt-0.5 text-[11px] font-semibold tabular-nums ${unrealCls}">${formatPct(kpis.unrealized_pnl_pct || 0)}</div>
          </div>
          <div class="rounded-2xl border border-slate-200 bg-white p-3.5 min-w-0">
            <div class="text-[11px] font-medium text-slate-500">${hasPeriodCmp ? `Period (${esc(periodInfo.label || 'Alla')}) vs. OMXSPI` : 'Realiserat + Utd.'}</div>
            ${hasPeriodCmp ? `
              <div class="mt-1 text-lg font-bold tabular-nums ${pctClass(perfMeta.portReturnPct)} truncate">${formatPct(perfMeta.portReturnPct, 1)}</div>
              <div class="mt-0.5 text-[11px] tabular-nums text-slate-500 truncate">OMX: ${formatPct(perfMeta.omxReturnPct, 1)}${periodDiff !== null ? ` (${formatPct(periodDiff, 1)})` : ''}</div>
            ` : `
              <div class="mt-1 text-lg font-bold tabular-nums ${Number.parseFloat(kpis.realized_plus_dividends_sek || '0') >= 0 ? 'text-emerald-700' : 'text-rose-700'} truncate">${formatSignedKr(kpis.realized_plus_dividends_sek || 0, 0)}</div>
              <div class="mt-0.5 text-[11px] tabular-nums text-slate-500 truncate">Utd: ${formatKr(kpis.dividends_sek || 0, 0)}</div>
            `}
          </div>
          <div class="rounded-2xl border border-slate-200 bg-white p-3.5 min-w-0">
            <div class="text-[11px] font-medium text-slate-500">Kassa / Likviditet</div>
            <div class="mt-1 text-lg font-bold tabular-nums text-slate-900 truncate">${formatKr(kpis.cash_balance_sek || 0, 0)}</div>
            <div class="mt-0.5 text-[11px] tabular-nums text-slate-500 truncate">${kpis.active_holdings_count || 0} innehav · ${accounts.length} konton</div>
          </div>
        </div>

        <!-- Responsiv OMXSPI-graf -->
        <div class="rounded-2xl border border-slate-200 bg-white p-3.5 overflow-hidden">
          <div class="mb-1.5 space-y-1">
            <h2 class="text-sm font-semibold text-slate-900">Portföljutveckling vs. OMXSPI</h2>
            <p class="text-[11px] text-slate-500 tabular-nums">
              ${perfMeta.startDate && perfMeta.endDate
                ? `${esc(perfMeta.startDate)} – ${esc(perfMeta.endDate)} · Omindexerad till 0,0 % vid startdatum`
                : `Omindexerad till 0,0 % vid startdatum (${esc(periodInfo.label || 'Totalt')})`}
            </p>
            ${perfMeta.portReturnPct !== null ? `
              <div class="flex flex-wrap items-center gap-x-3 gap-y-0.5 text-[11px] tabular-nums">
                <span class="font-semibold ${pctClass(perfMeta.portReturnPct)}">Portfölj: ${formatPct(perfMeta.portReturnPct)}</span>
                <span class="font-medium text-slate-500">OMXSPI: <span class="${pctClass(perfMeta.omxReturnPct)}">${formatPct(perfMeta.omxReturnPct)}</span></span>
              </div>
            ` : ''}
          </div>
          <div id="portfolio-omxspi-chart" class="h-52 w-full min-w-0"></div>
        </div>

        <!-- Konton (kompakta tryckbara kort) -->
        ${accounts.length > 0 ? `
          <div class="rounded-2xl border border-slate-200 bg-white p-3.5 space-y-2">
            <div class="flex items-center justify-between gap-2">
              <div class="flex items-center gap-1.5">
                <h2 class="text-sm font-semibold text-slate-900">Konton (${accounts.length})</h2>
                <span class="rounded-full border border-slate-200 bg-slate-50 px-2 py-0.5 text-[10px] font-semibold text-slate-600">${esc(periodInfo.label || 'Totalt')}</span>
              </div>
              ${state.accountId ? '<button type="button" id="clear-acc-filter-btn" class="text-xs font-semibold text-teal-700">Visa alla</button>' : ''}
            </div>
            <div class="space-y-2">
              ${accounts.map((a) => {
                const selected = String(state.accountId) === String(a.id);
                const pSek = a.period_return_sek ?? a.unrealized_pnl_sek ?? '0.00';
                const pPct = a.period_return_pct ?? a.unrealized_pnl_pct ?? '0.00';
                const uNum = Number.parseFloat(String(pSek || '0'));
                return `
                  <button type="button" data-select-account="${a.id}"
                    class="w-full min-h-[52px] rounded-xl border p-3 text-left ${selected ? 'border-teal-600 bg-teal-50/50' : 'border-slate-200 bg-slate-50/50'}">
                    <div class="flex items-center justify-between gap-2">
                      <div class="min-w-0">
                        <div class="truncate text-sm font-semibold text-slate-900">${esc(a.display_name)}</div>
                        <div class="flex flex-wrap items-center gap-1.5 text-[11px] text-slate-500 tabular-nums">
                          ${a.account_number_masked ? `<span>${esc(a.account_number_masked)}</span>` : ''}
                          ${a.account_category === 'PENSION' ? `<span class="rounded-full border px-1.5 py-0.5 text-[10px] font-semibold ${a.is_owner ? 'border-teal-200 bg-teal-50 text-teal-800' : 'border-indigo-200 bg-indigo-50 text-indigo-800'}">Pension</span>` : ''}
                          ${a.has_imported_data === false ? '<span>Manuellt saldo</span>' : `<span>${a.holdings_count} innehav</span>`}
                        </div>
                      </div>
                      <div class="shrink-0 text-right tabular-nums">
                        <div class="text-sm font-bold text-slate-900">${formatKr(a.total_value_sek, 0)}</div>
                        ${a.has_imported_data !== false ? `<div class="text-[11px] font-semibold ${uNum > 0 ? 'text-emerald-700' : (uNum < 0 ? 'text-rose-700' : 'text-slate-500')}">${formatPct(pPct)}</div>` : ''}
                      </div>
                    </div>
                  </button>
                `;
              }).join('')}
            </div>
          </div>
        ` : ''}

        <!-- Statusfilter, sök & sortering -->
        <div class="space-y-2">
          <div class="flex items-center gap-1.5 overflow-x-auto no-scrollbar pb-0.5">
            ${pills.map((p) => {
              const active = state.statusFilter === p.key;
              return `
                <button type="button" data-status-pill="${p.key}"
                  class="shrink-0 min-h-[40px] rounded-full border px-3 text-xs font-semibold ${active ? 'border-teal-700 bg-teal-700 text-white' : 'border-slate-200 bg-white text-slate-600'}">
                  ${esc(p.label)} <span class="ml-0.5 tabular-nums opacity-80">${p.count}</span>
                </button>
              `;
            }).join('')}
          </div>
          <div class="grid grid-cols-1 gap-2">
            <input type="text" id="inv-search-input" value="${esc(state.search)}" placeholder="Sök bolag, sektor, ISIN…"
              class="w-full min-h-[44px] rounded-xl border border-slate-300 bg-white px-3.5 text-slate-900">
            <select id="inv-mobile-sort" aria-label="Sortera innehav" class="w-full min-h-[44px] rounded-xl border border-slate-300 bg-white px-3 text-slate-900">
              ${sortOptions.map(([val, lbl]) => `<option value="${val}" ${currentSortVal === val ? 'selected' : ''}>Sortera: ${esc(lbl)}</option>`).join('')}
            </select>
          </div>
        </div>

        <!-- Kortbaserad innehavslista -->
        ${holdings.length === 0 ? `
          <div class="rounded-2xl border border-slate-200 bg-white p-8 text-center space-y-2">
            <p class="text-sm font-medium text-slate-700">Inga värdepapper i vald kategori.</p>
            <button type="button" id="empty-new-watchlist-btn" class="min-h-[44px] rounded-xl border border-teal-200 bg-teal-50 px-4 text-xs font-semibold text-teal-800">+ Lägg till köpkandidat</button>
          </div>
        ` : `
          <div class="space-y-2.5">
            ${holdings.map((h) => {
              const isActive = h.status === 'ACTIVE';
              const isFrozen = h.status === 'DELISTED_FROZEN';
              const uNum = Number.parseFloat(h.unrealized_pnl_sek || '0');
              const uCls = uNum >= 0 ? 'text-emerald-700' : 'text-rose-700';
              const gaugeHtml = renderValuationGaugeHtml(h.asset_type, h.current_price_native, h.currency, h.latest_valuation || null, h.range_52w || null, true);
              return `
                <div data-open-asset="${h.id}" role="button" tabindex="0"
                  class="rounded-2xl border border-slate-200 bg-white p-3.5 space-y-2.5 active:bg-teal-50/40 ${h.status === 'EXITED' ? 'opacity-70' : ''}">
                  <div class="flex items-start justify-between gap-2.5">
                    <div class="min-w-0">
                      <div class="flex flex-wrap items-center gap-1.5">
                        <span class="text-sm font-bold text-slate-900 break-words">${esc(h.name)}</span>
                        ${h.status !== 'ACTIVE' ? statusBadge(h.status) : ''}
                        ${h.exposure_direction ? `<span class="rounded border px-1.5 py-0.5 text-[10px] font-semibold ${h.exposure_direction === 'INVERSE' ? 'border-rose-200 bg-rose-50 text-rose-700' : 'border-emerald-200 bg-emerald-50 text-emerald-700'}">${h.exposure_direction === 'INVERSE' ? 'Bear' : 'Bull'}</span>` : ''}
                      </div>
                      <div class="mt-0.5 text-xs text-slate-500 tabular-nums truncate">
                        ${esc(h.ticker || h.isin || '—')} · ${esc(h.currency)}${h.sector_name ? ` · ${esc(h.sector_name)}` : ''}
                      </div>
                    </div>
                    <div class="shrink-0 text-right tabular-nums">
                      <div class="text-sm font-bold text-slate-900">${isFrozen ? '0 kr' : (isActive ? formatKr(h.market_value_sek, 0) : (h.current_price_sek ? formatKr(h.current_price_sek, 2) : '—'))}</div>
                      <div class="text-[11px] text-slate-500">${isActive ? `${esc(String(h.weight_pct).replace('.', ','))} %` : 'Ej innehav'}</div>
                    </div>
                  </div>

                  <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="text-xs font-semibold tabular-nums ${!isActive ? 'text-slate-400' : uCls}">
                      ${isActive ? `${formatSignedKr(h.unrealized_pnl_sek, 0)} (${formatPct(h.unrealized_pnl_pct)})` : '—'}
                    </div>
                    <div class="flex flex-wrap items-center gap-1">
                      <span class="rounded-md bg-slate-100 px-1.5 py-0.5 text-[10px] font-semibold tabular-nums ${pctClass(h.change_1v_pct)}">1V ${formatPct(h.change_1v_pct, 1)}</span>
                      <span class="rounded-md bg-slate-100 px-1.5 py-0.5 text-[10px] font-semibold tabular-nums ${pctClass(h.change_1m_pct)}">1M ${formatPct(h.change_1m_pct, 1)}</span>
                      <span class="rounded-md bg-slate-100 px-1.5 py-0.5 text-[10px] font-semibold tabular-nums text-slate-700">RSI ${h.rsi_14 !== null && h.rsi_14 !== undefined ? String(Number(h.rsi_14).toFixed(0)) : '—'}</span>
                    </div>
                  </div>

                  ${gaugeHtml ? `<div class="pt-1 border-t border-slate-100 w-full min-w-0">${gaugeHtml}</div>` : ''}
                </div>
              `;
            }).join('')}
          </div>
        `}

        <!-- Kompakt nyhetsremsa -->
        ${recentNews.length > 0 ? `
          <div class="rounded-2xl border border-slate-200 bg-white overflow-hidden">
            <div class="flex items-center justify-between border-b border-slate-200 bg-slate-50/70 px-3.5 py-2.5">
              <h3 class="text-sm font-semibold text-slate-900">Senaste nyheter</h3>
              <a href="/news" data-spa-link class="text-xs font-semibold text-teal-700">Visa alla →</a>
            </div>
            <div class="divide-y divide-slate-100">
              ${recentNews.slice(0, 5).map((item) => {
                const links = Array.isArray(item.linked_assets) ? item.linked_assets : [];
                return `
                  <div class="p-3.5 space-y-1.5">
                    <div class="flex items-center justify-between gap-2">
                      ${sentBadge(item.overall_sentiment)}
                      <span class="text-[11px] tabular-nums text-slate-400">${esc(String(item.published_at || '').slice(0, 10))}</span>
                    </div>
                    <a href="${esc(item.source_url || '#')}" target="_blank" rel="noopener noreferrer" class="block text-sm font-semibold leading-snug text-slate-900 break-words">${esc(item.headline)}</a>
                    ${item.news_summary ? `<p class="text-xs leading-relaxed text-slate-500">${esc(item.news_summary)}</p>` : ''}
                    ${links.length > 0 ? `
                      <div class="flex flex-wrap gap-1 pt-0.5">
                        ${links.slice(0, 4).map((la) => `<button type="button" data-jump-asset="${la.family_asset_id}" class="rounded-md border border-teal-200 bg-teal-50 px-2 py-0.5 text-[11px] font-medium text-teal-800">${esc(la.asset_ticker || la.asset_name)}</button>`).join('')}
                      </div>
                    ` : ''}
                  </div>
                `;
              }).join('')}
            </div>
          </div>
        ` : ''}
      </div>
    `;
  }

  function renderMobileAssetDetail(detail) {
    const a = detail.asset || {};
    const s = detail.summary || {};
    const ind = s.indicators || {};
    const txs = detail.transactions || [];
    const perAcc = detail.per_account || [];
    const switcher = detail.switcher_assets || [];
    const linkedCerts = a.linked_certificates || [];
    const uAsset = a.underlying_asset || null;
    const range52w = ind.range_52w || null;
    const uNum = Number.parseFloat(s.unrealized_pnl_sek || '0');
    const uCls = uNum >= 0 ? 'text-emerald-700' : 'text-rose-700';
    const rNum = Number.parseFloat(s.realized_pnl_sek || '0');
    const rCls = rNum >= 0 ? 'text-emerald-700' : 'text-rose-700';
    const canEdit = isAdmin() || (a.status === 'WATCHLIST' && Number(a.tx_count || 0) === 0);
    const canDelete = (isAdmin() || a.status === 'WATCHLIST') && Number(a.tx_count || 0) === 0;

    const groups = ['ACTIVE', 'INDIRECT_HOLDING', 'WATCHLIST', 'EXITED', 'DELISTED_FROZEN'];
    const switcherHtml = groups.map((g) => {
      const items = switcher.filter((x) => x.status === g);
      if (items.length === 0) return '';
      const meta = STATUS_META[g] || { pill: g };
      return `<optgroup label="${esc(meta.pill)}">${items.map((x) =>
        `<option value="${x.id}" ${Number(x.id) === Number(a.id) ? 'selected' : ''}>${esc(x.name)}${x.ticker ? ' (' + esc(x.ticker) + ')' : ''}</option>`
      ).join('')}</optgroup>`;
    }).join('');

    const gaugeHtml = renderValuationGaugeHtml(a.asset_type, s.current_price_native, a.currency, detail.latest_valuation || null, range52w, false);

    const card = detail.latest_analysis_card || null;
    const assetNews = Array.isArray(detail.news) ? detail.news : [];
    const sentBadge = (sent) => {
      const up = String(sent || 'NEUTRAL').toUpperCase();
      if (up === 'POSITIVE') return '<span class="inline-flex rounded-md px-2 py-0.5 text-[11px] font-semibold badge-positive">Positiv</span>';
      if (up === 'NEGATIVE') return '<span class="inline-flex rounded-md px-2 py-0.5 text-[11px] font-semibold badge-negative">Negativ</span>';
      return '<span class="inline-flex rounded-md px-2 py-0.5 text-[11px] font-semibold badge-neutral">Neutral</span>';
    };
    const rawCard = card?.raw_card || {};
    const bullets = Array.isArray(rawCard.key_points || rawCard.bullets) ? (rawCard.key_points || rawCard.bullets) : [];

    return `
      <div class="space-y-3.5 w-full max-w-full min-w-0">
        <!-- Headerkort -->
        <div class="rounded-2xl border border-slate-200 bg-white p-4 space-y-3">
          <div class="flex items-center justify-between gap-2">
            <a href="/investments" data-spa-link class="inline-flex min-h-[40px] items-center rounded-xl border border-slate-200 bg-slate-50 px-3 text-xs font-semibold text-teal-800">
              ← Investeringar
            </a>
            ${statusBadge(a.status)}
          </div>

          ${switcher.length > 1 ? `
            <select id="asset-switcher-select" aria-label="Byt värdepapper" class="w-full min-h-[44px] rounded-xl border border-slate-300 bg-white px-3 text-slate-900">
              ${switcherHtml}
            </select>
          ` : ''}

          <div>
            <div class="flex flex-wrap items-center gap-2">
              <h2 class="text-xl font-bold leading-tight text-slate-900 break-words">${esc(a.name)}</h2>
              ${a.exposure_direction ? `<span class="rounded-full border px-2 py-0.5 text-[10px] font-semibold ${a.exposure_direction === 'INVERSE' ? 'border-rose-200 bg-rose-50 text-rose-700' : 'border-emerald-200 bg-emerald-50 text-emerald-700'}">${a.exposure_direction === 'INVERSE' ? 'Bear' : 'Bull'}</span>` : ''}
            </div>
            <p class="mt-0.5 text-xs text-slate-500 tabular-nums">
              ${esc(a.ticker || a.isin || '—')} · ${esc(a.sector_name || 'Övrigt')} · ${esc(a.currency || 'SEK')}
            </p>
            <div class="mt-2.5 flex items-baseline gap-2.5">
              <span class="text-2xl font-bold tabular-nums text-slate-900">${a.status === 'DELISTED_FROZEN' ? '0,00 kr' : (s.current_price_sek ? formatKr(s.current_price_sek, 2) : '—')}</span>
              <span class="text-sm font-semibold tabular-nums ${pctClass(ind.change_1d_pct)}">1D ${formatPct(ind.change_1d_pct, 2)}</span>
            </div>
          </div>

          <div class="flex flex-wrap items-center gap-1.5">
            <span class="rounded-lg bg-slate-100 px-2.5 py-1 text-xs font-semibold tabular-nums ${pctClass(ind.change_1v_pct)}">1V ${formatPct(ind.change_1v_pct, 1)}</span>
            <span class="rounded-lg bg-slate-100 px-2.5 py-1 text-xs font-semibold tabular-nums ${pctClass(ind.change_1m_pct)}">1M ${formatPct(ind.change_1m_pct, 1)}</span>
            <span class="rounded-lg bg-slate-100 px-2.5 py-1 text-xs font-semibold tabular-nums ${pctClass(ind.change_ytd_pct)}">I år ${formatPct(ind.change_ytd_pct, 1)}</span>
            <span class="rounded-lg bg-slate-100 px-2.5 py-1 text-xs font-semibold text-slate-700">RSI ${rsiBadge(ind.rsi_14)}</span>
          </div>

          <button type="button" id="detail-ask-ai-btn"
            class="flex min-h-[46px] w-full items-center justify-center gap-2 rounded-xl bg-indigo-600 px-4 text-sm font-semibold text-white">
            Fråga AI om detta bolag
          </button>

          ${(canEdit || canDelete) ? `
            <div class="flex gap-2">
              ${canEdit ? '<button type="button" id="edit-detail-asset-btn" class="flex-1 min-h-[44px] rounded-xl border border-slate-300 bg-white text-xs font-semibold text-slate-700">Redigera</button>' : ''}
              ${canDelete ? '<button type="button" id="delete-detail-asset-btn" class="flex-1 min-h-[44px] rounded-xl border border-rose-200 bg-rose-50 text-xs font-semibold text-rose-700">Ta bort</button>' : ''}
            </div>
          ` : ''}
        </div>

        <!-- 2x2 KPI-grid -->
        <div class="grid grid-cols-2 gap-2.5">
          <div class="rounded-2xl border border-slate-200 bg-white p-3.5 min-w-0">
            <div class="text-[11px] font-medium text-slate-500">Innehav / Antal</div>
            <div class="mt-1 text-lg font-bold tabular-nums text-slate-900">${formatQty(s.quantity)}</div>
            <div class="mt-0.5 text-[11px] tabular-nums text-slate-500 truncate">GAV: ${formatKr(s.avg_cost_sek, 2)}</div>
          </div>
          <div class="rounded-2xl border border-slate-200 bg-white p-3.5 min-w-0">
            <div class="text-[11px] font-medium text-slate-500">Marknadsvärde</div>
            <div class="mt-1 text-lg font-bold tabular-nums text-slate-900 truncate">${a.status === 'DELISTED_FROZEN' ? '0 kr' : formatKr(s.market_value_sek, 0)}</div>
            <div class="mt-0.5 text-[11px] tabular-nums text-slate-500 truncate">Kurs: ${s.current_price_sek ? formatKr(s.current_price_sek, 2) : '—'}</div>
          </div>
          <div class="rounded-2xl border border-slate-200 bg-white p-3.5 min-w-0">
            <div class="text-[11px] font-medium text-slate-500">Orealiserat</div>
            <div class="mt-1 text-lg font-bold tabular-nums ${uCls} truncate">${formatSignedKr(s.unrealized_pnl_sek, 0)}</div>
            <div class="mt-0.5 text-[11px] font-semibold tabular-nums ${uCls}">${formatPct(s.unrealized_pnl_pct)}</div>
          </div>
          <div class="rounded-2xl border border-slate-200 bg-white p-3.5 min-w-0">
            <div class="text-[11px] font-medium text-slate-500">Realiserat / Utd.</div>
            <div class="mt-1 text-lg font-bold tabular-nums ${rCls} truncate">${formatSignedKr(s.realized_pnl_sek, 0)}</div>
            <div class="mt-0.5 text-[11px] tabular-nums text-emerald-700 truncate">Utd: ${formatKr(s.dividends_sek, 0)}</div>
          </div>
        </div>

        <!-- Värderingsmätare & 52V-spann -->
        ${gaugeHtml ? `<div class="w-full min-w-0">${gaugeHtml}</div>` : ''}
        ${range52w ? `
          <div class="rounded-2xl border border-slate-200 bg-white p-3.5 space-y-2">
            <div class="flex items-center justify-between text-xs font-semibold text-slate-700">
              <span>52V-spann</span>
              <span class="tabular-nums text-slate-500">${esc(String(range52w.low).replace('.', ','))} – ${esc(String(range52w.high).replace('.', ','))} ${esc(a.currency || 'SEK')}</span>
            </div>
            <div class="relative h-2.5 w-full rounded-full bg-slate-200">
              <div class="absolute top-1/2 h-3.5 w-3.5 -translate-x-1/2 -translate-y-1/2 rounded-full border-2 border-white bg-teal-700 shadow" style="left: ${Math.max(2, Math.min(98, Number(range52w.position_pct || 50)))}%"></div>
            </div>
          </div>
        ` : ''}

        <!-- Responsiv kursgraf -->
        <div class="rounded-2xl border border-slate-200 bg-white p-3.5 space-y-2.5 overflow-hidden">
          <div class="text-sm font-semibold text-slate-900">Kurshistorik (${esc(a.currency || 'SEK')})</div>
          <div class="flex flex-wrap items-center gap-x-3 gap-y-1.5 text-xs">
            <label class="inline-flex items-center gap-1.5 text-slate-700"><input type="checkbox" data-chart-toggle="gav" ${state.chartToggles.gav ? 'checked' : ''} class="rounded border-slate-300"> GAV</label>
            <label class="inline-flex items-center gap-1.5 text-blue-700"><input type="checkbox" data-chart-toggle="ma50" ${state.chartToggles.ma50 ? 'checked' : ''} class="rounded border-slate-300"> MA50</label>
            <label class="inline-flex items-center gap-1.5 text-amber-700"><input type="checkbox" data-chart-toggle="ma200" ${state.chartToggles.ma200 ? 'checked' : ''} class="rounded border-slate-300"> MA200</label>
            <label class="inline-flex items-center gap-1.5 text-emerald-700"><input type="checkbox" data-chart-toggle="trades" ${state.chartToggles.trades ? 'checked' : ''} class="rounded border-slate-300"> Köp/Sälj</label>
          </div>
          ${(detail.valuation_bands || []).length > 0 ? `
            <select id="asset-val-band-mode" aria-label="Värderingsband" class="w-full min-h-[42px] rounded-xl border border-slate-300 bg-white px-3 text-slate-800">
              <option value="off" ${state.valuationBandMode === 'off' ? 'selected' : ''}>Värderingsband: Av</option>
              <option value="latest" ${state.valuationBandMode === 'latest' ? 'selected' : ''}>Värderingsband: Senaste</option>
              <option value="step" ${state.valuationBandMode === 'step' ? 'selected' : ''}>Värderingsband: Stegvis</option>
            </select>
          ` : ''}
          <div id="asset-price-chart" class="h-60 w-full min-w-0"></div>
        </div>

        ${uAsset ? `
          <div class="rounded-2xl border border-violet-200 bg-violet-50/60 p-3.5">
            <div class="text-[11px] font-semibold uppercase tracking-wider text-violet-700">Underliggande bolag</div>
            <button type="button" data-jump-asset="${uAsset.id}" class="mt-1 text-sm font-bold text-slate-900">${esc(uAsset.name)} →</button>
          </div>
        ` : ''}

        ${linkedCerts.length > 0 ? `
          <div class="rounded-2xl border border-slate-200 bg-white p-3.5 space-y-2">
            <h3 class="text-sm font-semibold text-slate-900">Länkade certifikat (${linkedCerts.length})</h3>
            ${linkedCerts.map((lc) => `
              <button type="button" data-jump-asset="${lc.id}" class="w-full rounded-xl border border-slate-200 bg-slate-50 p-3 text-left">
                <div class="flex items-center justify-between gap-2">
                  <span class="text-xs font-semibold text-slate-900">${esc(lc.name)}</span>
                  <span class="rounded border px-1.5 py-0.5 text-[10px] font-semibold ${lc.exposure_direction === 'INVERSE' ? 'border-rose-200 bg-rose-50 text-rose-700' : 'border-emerald-200 bg-emerald-50 text-emerald-700'}">${esc(lc.exposure_direction)}</span>
                </div>
                <div class="mt-1 flex justify-between text-[11px] text-slate-500 tabular-nums">
                  <span>Antal: ${formatQty(lc.quantity)}</span>
                  <span>${formatKr(lc.market_value_sek, 0)}</span>
                </div>
              </button>
            `).join('')}
          </div>
        ` : ''}

        <!-- Senaste analys -->
        <div class="rounded-2xl border border-slate-200 bg-white p-4 space-y-3">
          <div class="flex items-center justify-between gap-2">
            <div class="flex flex-wrap items-center gap-1.5">
              <h3 class="text-sm font-semibold text-slate-900">Senaste analys</h3>
              ${card?.sentiment ? sentBadge(card.sentiment) : ''}
            </div>
            <button type="button" id="detail-refresh-analysis-btn" ${state.refreshingAnalysis ? 'disabled' : ''}
              class="min-h-[40px] rounded-xl border border-teal-200 bg-teal-50 px-3 text-xs font-semibold text-teal-800 disabled:opacity-50">
              ${state.refreshingAnalysis ? 'Analyserar…' : '↻ Uppdatera analys'}
            </button>
          </div>
          ${card ? `
            <p class="text-xs leading-relaxed text-slate-700">${esc(card.summary || card.comment || card.conclusion || 'Ingen sammanfattning tillgänglig.')}</p>
            ${bullets.length > 0 ? `<ul class="list-disc pl-4 space-y-1 text-xs text-slate-600">${bullets.slice(0, 5).map((b) => `<li>${esc(b)}</li>`).join('')}</ul>` : ''}
            <div class="text-[11px] text-slate-400 tabular-nums">Uppdaterad: ${esc(String(card.analysis_date || '').slice(0, 16))}</div>
          ` : '<div class="text-xs text-slate-500">Ingen analys sparad ännu.</div>'}
        </div>

        <!-- Kvartalsrapporter -->
        <div id="asset-report-viewer-mount" class="w-full min-w-0"></div>

        <!-- Kontofördelning -->
        <div class="rounded-2xl border border-slate-200 bg-white p-4 space-y-2.5">
          <h3 class="text-sm font-semibold text-slate-900">Kontofördelning</h3>
          ${perAcc.map((pa) => `
            <div class="rounded-xl border border-slate-200 bg-slate-50/70 p-3 text-xs space-y-1">
              <div class="flex items-start justify-between gap-2">
                <div class="min-w-0">
                  <div class="font-semibold text-slate-900 break-words">${esc(pa.display_name)}</div>
                  <div class="flex flex-wrap items-center gap-1.5 text-[11px] text-slate-500 tabular-nums">
                    ${pa.account_number_masked ? `<span>${esc(pa.account_number_masked)}</span>` : ''}
                    ${pa.account_category === 'PENSION' ? `<span class="rounded-full border px-1.5 py-0.5 text-[10px] font-semibold ${pa.is_owner ? 'border-teal-200 bg-teal-50 text-teal-800' : 'border-indigo-200 bg-indigo-50 text-indigo-800'}">Pension</span>` : ''}
                  </div>
                </div>
                <span class="shrink-0 font-bold tabular-nums text-slate-900">${formatKr(pa.market_value_sek, 0)}</span>
              </div>
              <div class="flex justify-between text-[11px] text-slate-500 tabular-nums">
                <span>Antal: ${formatQty(pa.quantity)} · GAV ${formatKr(pa.avg_cost_sek, 2)}</span>
                <span>Utd: ${formatKr(pa.dividends_sek, 0)}</span>
              </div>
            </div>
          `).join('') || '<div class="text-xs text-slate-400">Ingen kontodata ännu.</div>'}
        </div>

        <!-- Transaktioner som kort -->
        <div class="rounded-2xl border border-slate-200 bg-white overflow-hidden">
          <div class="border-b border-slate-200 bg-slate-50/70 px-4 py-3 text-sm font-semibold text-slate-900">
            Transaktioner (${txs.length})
          </div>
          ${txs.length === 0 ? '<div class="p-6 text-center text-xs text-slate-400">Inga importerade transaktioner.</div>' : `
            <div class="divide-y divide-slate-100">
              ${txs.map((t) => {
                const rVal = Number.parseFloat(t.realized_pnl_sek || '0');
                return `
                  <div class="p-3.5 text-xs space-y-1">
                    <div class="flex items-start justify-between gap-2">
                      <div class="min-w-0">
                        <span class="font-semibold text-slate-900">${esc(t.broker_type_raw)}</span>
                        <span class="ml-1 rounded bg-slate-100 px-1.5 py-0.5 text-[10px] text-slate-600">${esc(t.canonical_behavior_code)}</span>
                      </div>
                      <span class="shrink-0 font-bold tabular-nums text-slate-900">${formatKr(t.amount_sek, 2)}</span>
                    </div>
                    <div class="flex flex-wrap items-center justify-between gap-2 text-[11px] text-slate-500 tabular-nums">
                      <span>${esc(t.transaction_date)} · ${esc(t.account_display_name)}</span>
                      <span>Antal: ${formatQty(t.quantity)} (efter: ${formatQty(t.quantity_after)})</span>
                    </div>
                    ${rVal !== 0 ? `<div class="text-[11px] font-semibold tabular-nums ${rVal > 0 ? 'text-emerald-700' : 'text-rose-700'}">Realiserat: ${formatSignedKr(t.realized_pnl_sek, 2)}</div>` : ''}
                  </div>
                `;
              }).join('')}
            </div>
          `}
        </div>

        <!-- Senaste nyheter -->
        <div class="rounded-2xl border border-slate-200 bg-white overflow-hidden">
          <div class="flex items-center justify-between border-b border-slate-200 bg-slate-50/70 px-4 py-3">
            <h3 class="text-sm font-semibold text-slate-900">Senaste nyheter (${assetNews.length})</h3>
            <a href="/news" data-spa-link class="text-xs font-semibold text-teal-700">Alla →</a>
          </div>
          ${assetNews.length === 0 ? '<div class="p-6 text-center text-xs text-slate-400">Inga kopplade bolagsnyheter ännu.</div>' : `
            <div class="divide-y divide-slate-100">
              ${assetNews.slice(0, 8).map((n) => `
                <div class="p-3.5 space-y-1.5">
                  <div class="flex items-center justify-between gap-2">
                    ${sentBadge(n.asset_impact_sentiment || n.overall_sentiment)}
                    <span class="text-[11px] tabular-nums text-slate-400">${esc(String(n.published_at || '').slice(0, 10))}</span>
                  </div>
                  <a href="${esc(n.source_url || '#')}" target="_blank" rel="noopener noreferrer" class="block text-sm font-semibold leading-snug text-slate-900 break-words">${esc(n.headline)}</a>
                  ${n.news_summary ? `<p class="text-xs leading-relaxed text-slate-600">${esc(n.news_summary)}</p>` : ''}
                </div>
              `).join('')}
            </div>
          `}
        </div>
      </div>
    `;
  }

  function renderAssetModal() {
    if (!state.assetModal) return '';
    const isEdit = state.assetModal.mode === 'edit';
    const a = state.assetModal.asset || {};
    const admin = isAdmin();
    const lockWatchlist = !admin;

    return `
      <div class="fixed inset-0 z-40 flex items-center justify-center drawer-backdrop p-4">
        <div class="w-full max-w-xl max-h-[90vh] overflow-y-auto rounded-xl border border-slate-200 bg-white p-5 sm:p-6 shadow-xl">
          <div class="flex items-center justify-between">
            <h3 class="text-base font-semibold text-slate-900">${isEdit ? 'Redigera värdepapper' : 'Ny köpkandidat / Värdepapper'}</h3>
            <button type="button" data-close-inv-modal class="min-h-[40px] min-w-[40px] rounded p-1 text-slate-400 hover:bg-slate-100 hover:text-slate-700">✕</button>
          </div>
          <form id="inv-asset-form" class="mt-4 space-y-3">
            <input type="hidden" name="id" value="${a.id || ''}">
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
              <div class="sm:col-span-2">
                <label class="block text-xs font-medium text-slate-600">Namn *</label>
                <input type="text" name="name" required value="${esc(a.name || '')}" placeholder="t.ex. Evolution AB" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm">
              </div>
              <div>
                <label class="block text-xs font-medium text-slate-600">ISIN (12 tecken, valfri)</label>
                <input type="text" name="isin" maxlength="12" ${isEdit ? 'readonly' : ''} value="${esc(a.isin || '')}" placeholder="SE0012673267" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm uppercase tabular-nums ${isEdit ? 'bg-slate-50 text-slate-500' : ''}">
              </div>
              <div>
                <label class="block text-xs font-medium text-slate-600">Ticker</label>
                <input type="text" name="ticker" value="${esc(a.ticker || '')}" placeholder="EVO" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm uppercase">
              </div>
              <div>
                <label class="block text-xs font-medium text-slate-600">Typ</label>
                <select name="asset_type" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm">
                  ${['STOCK', 'FUND', 'ETF', 'CERTIFICATE', 'BOND', 'OTHER'].map((t) =>
                    `<option value="${t}" ${(a.asset_type || 'STOCK') === t ? 'selected' : ''}>${t}</option>`
                  ).join('')}
                </select>
              </div>
              <div>
                <label class="block text-xs font-medium text-slate-600">Status</label>
                <select name="status" ${lockWatchlist ? 'disabled' : ''} class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm disabled:bg-slate-50">
                  ${Object.entries(STATUS_META).map(([k, m]) =>
                    `<option value="${k}" ${(a.status || 'WATCHLIST') === k ? 'selected' : ''}>${esc(m.label)} (${k})</option>`
                  ).join('')}
                </select>
              </div>
              <div>
                <label class="block text-xs font-medium text-slate-600">Valuta</label>
                <input type="text" name="currency" maxlength="3" required value="${esc(a.currency || 'SEK')}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm uppercase tabular-nums">
              </div>
              <div>
                <label class="block text-xs font-medium text-slate-600">Land</label>
                <input type="text" name="country" value="${esc(a.country || '')}" placeholder="Sverige" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm">
              </div>
              <div>
                <label class="block text-xs font-medium text-slate-600">Sektor</label>
                <select name="sector_id" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm">
                  <option value="">Ingen / Övrigt</option>
                  ${state.sectors.map((sec) =>
                    `<option value="${sec.id}" ${Number(a.sector_id) === Number(sec.id) ? 'selected' : ''}>${esc(sec.name)}</option>`
                  ).join('')}
                </select>
              </div>
              <div>
                <label class="block text-xs font-medium text-slate-600">Kurssymbol</label>
                <input type="text" name="price_symbol" value="${esc(a.price_symbol || '')}" placeholder="STO:EVO eller AVANZA:947022" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm">
                <p class="mt-0.5 text-[10px] text-slate-400">T.ex. <code>STO:BOL</code>, <code>NASDAQ:FLEX</code>, <code>005930.KS</code>, <code>AVANZA:&lt;id&gt;</code></p>
              </div>
              ${admin ? `
                <div class="sm:col-span-2">
                  <label class="block text-xs font-medium text-slate-600">Underliggande bolag (för certifikat)</label>
                  <select name="underlying_asset_id" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm">
                    <option value="">Ingen koppling</option>
                    ${state.allAssets.filter((x) => Number(x.id) !== Number(a.id)).map((x) =>
                      `<option value="${x.id}" ${Number(a.underlying_asset_id) === Number(x.id) ? 'selected' : ''}>${esc(x.name)} (${esc(x.status)})</option>`
                    ).join('')}
                  </select>
                </div>
              ` : ''}
            </div>
            ${lockWatchlist ? '<p class="text-[11px] text-slate-500">Som familjemedlem kan du skapa och ändra bevakningskandidater (<code>WATCHLIST</code>) utan transaktioner.</p>' : ''}
            <div class="flex justify-end gap-2 pt-3 border-t border-slate-100">
              <button type="button" data-close-inv-modal class="rounded-lg border border-slate-300 bg-white px-3.5 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50">Avbryt</button>
              <button type="submit" class="rounded-lg bg-teal-700 px-4 py-2 text-xs font-semibold text-white hover:bg-teal-800">Spara</button>
            </div>
          </form>
        </div>
      </div>
    `;
  }

  function formatSignedChartPct(val, decimals = 2) {
    const num = Number(val);
    if (!Number.isFinite(num)) return '';
    const rounded = Number(num.toFixed(decimals));
    const normalized = Math.abs(rounded) === 0 ? 0 : rounded;
    const sign = normalized > 0 ? '+' : (normalized < 0 ? '\u2212' : '');
    return `${sign}${Math.abs(normalized).toFixed(decimals).replace('.', ',')} %`;
  }

  function renderOverviewChart(data) {
    const el = document.getElementById('portfolio-omxspi-chart');
    if (!el) return;
    const series = data.performance_series || {};
    const mobile = isMobile();
    const labels = series.labels || [];
    if (labels.length === 0 || typeof window.ApexCharts === 'undefined') {
      el.innerHTML = '<div class="flex h-full items-center justify-center text-center text-xs text-slate-400 px-2">Ingen avkastningshistorik ännu — importera transaktioner eller synka kurser för att skapa första datapunkten.</div>';
      return;
    }

    const toPctSeries = (pctArr, idxArr) => {
      if (Array.isArray(pctArr) && pctArr.length > 0) {
        return pctArr.map((v) => (v !== null && Number.isFinite(Number(v)) ? Number(v) : 0));
      }
      return (Array.isArray(idxArr) ? idxArr : []).map((v) =>
        (v !== null && Number.isFinite(Number(v)) ? Number((Number(v) - 100).toFixed(2)) : 0)
      );
    };
    const portData = toPctSeries(series.portfolio_pct, series.portfolio_index);
    const omxData = toPctSeries(series.omxspi_pct, series.omxspi_index);

    const allVals = [0, ...portData, ...omxData].filter((v) => Number.isFinite(v));
    const minVal = Math.min(...allVals);
    const maxVal = Math.max(...allVals);
    const yDecimals = (maxVal - minVal) < 5 ? 1 : 0;

    state.chartInstance = new window.ApexCharts(el, {
      chart: {
        type: 'line',
        height: mobile ? 205 : 245,
        toolbar: { show: false },
        fontFamily: 'Inter, sans-serif',
      },
      series: [
        { name: 'Familjens portfölj', data: portData },
        { name: 'OMXSPI', data: omxData },
      ],
      colors: ['#0F766E', '#64748B'],
      stroke: { width: [2.5, 2], dashArray: [0, 4], curve: 'smooth' },
      annotations: {
        yaxis: [
          {
            y: 0,
            borderColor: '#94A3B8',
            strokeDashArray: 4,
            borderWidth: 1.5,
            opacity: 0.9,
          },
        ],
      },
      xaxis: {
        categories: labels,
        tickAmount: mobile ? 4 : undefined,
        labels: {
          hideOverlappingLabels: true,
          rotate: mobile ? -25 : 0,
          style: { fontSize: mobile ? '10px' : '11px', colors: '#64748B' },
        },
      },
      yaxis: {
        labels: {
          formatter: (v) => formatSignedChartPct(v, yDecimals),
          style: { fontSize: mobile ? '10px' : '11px', colors: '#64748B' },
        },
      },
      grid: { borderColor: '#E2E8F0', strokeDashArray: 4 },
      legend: { position: 'top', horizontalAlign: mobile ? 'left' : 'right', fontSize: mobile ? '11px' : '12px' },
      tooltip: {
        shared: true,
        intersect: false,
        y: {
          formatter: (v) => formatSignedChartPct(v, 2),
        },
      },
    });
    state.chartInstance.render();
  }

  function renderDetailChart(detail) {
    const el = document.getElementById('asset-price-chart');
    if (!el) return;
    const hist = detail.price_history || [];
    if (hist.length === 0) {
      el.innerHTML = '<div class="flex h-full items-center justify-center text-xs text-slate-400">Ingen kurshistorik lagrad ännu. Kör 90d backfill i Admin → Investeringsregister &amp; Sektorer.</div>';
      return;
    }

    const avgCostNative = (() => {
      const avgSek = Number.parseFloat(detail.summary?.avg_cost_sek || '0');
      const curSek = Number.parseFloat(detail.summary?.current_price_sek || '0');
      const curNat = Number.parseFloat(detail.summary?.current_price_native || '0');
      if (avgSek <= 0) return 0;
      if (String(detail.asset?.currency || 'SEK') === 'SEK') return avgSek;
      if (curSek > 0 && curNat > 0) return (avgSek / curSek) * curNat;
      return 0;
    })();

    if (window.MinEkonomiCharts?.renderAssetDetailChart) {
      state.chartInstance = window.MinEkonomiCharts.renderAssetDetailChart(el, {
        points: hist,
        ma50Series: detail.ma50_series || [],
        ma200Series: detail.ma200_series || [],
        currency: detail.asset?.currency || 'SEK',
        showGav: state.chartToggles.gav && detail.asset?.status === 'ACTIVE',
        gavValue: avgCostNative,
        showMa50: state.chartToggles.ma50,
        showMa200: state.chartToggles.ma200,
        showTrades: state.chartToggles.trades,
        tradeMarkers: detail.trade_markers || [],
        valuationBandMode: state.valuationBandMode,
        valuationBands: detail.valuation_bands || [],
      });
    }
  }

  function bindOverviewEvents() {
    const c = state.container;
    if (!c) return;

    document.getElementById('sync-prices-btn')?.addEventListener('click', syncPrices);

    const openCreateModal = async () => {
      await ensureModalMeta();
      state.assetModal = { mode: 'create', asset: { status: 'WATCHLIST', asset_type: 'STOCK', currency: 'SEK' } };
      render();
    };
    document.getElementById('new-watchlist-btn')?.addEventListener('click', openCreateModal);
    document.getElementById('empty-new-watchlist-btn')?.addEventListener('click', openCreateModal);

    document.getElementById('clear-acc-filter-btn')?.addEventListener('click', () => {
      state.accountId = '';
      loadView();
    });

    c.querySelectorAll('[data-select-account]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const aid = btn.getAttribute('data-select-account') || '';
        state.accountId = state.accountId === aid ? '' : aid;
        loadView();
      });
    });

    c.querySelectorAll('[data-inv-pension-mode]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const nextMode = btn.getAttribute('data-inv-pension-mode') || 'exclude';
        if (state.pensionMode === nextMode) return;
        state.pensionMode = nextMode;
        state.accountId = '';
        loadView();
      });
    });

    c.querySelectorAll('[data-inv-period]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const nextPeriod = btn.getAttribute('data-inv-period') || 'ALL';
        if (nextPeriod === 'CUSTOM') {
          if (!state.customFromDate) state.customFromDate = startOfYearIso();
          if (!state.customToDate) state.customToDate = todayIso();
          state.periodFilter = 'CUSTOM';
          if (state.customFromDate && state.customToDate && state.customFromDate <= state.customToDate) {
            loadView();
          } else {
            render();
          }
          return;
        }
        if (state.periodFilter === nextPeriod) return;
        state.periodFilter = nextPeriod;
        loadView();
      });
    });

    const applyCustomPeriod = () => {
      const fromVal = (document.getElementById('inv-custom-from')?.value || '').trim();
      const toVal = (document.getElementById('inv-custom-to')?.value || '').trim();
      if (!fromVal || !toVal) {
        window.MinEkonomiApp.toast('Välj både från-datum och till-datum.', 'error');
        return;
      }
      if (fromVal > toVal) {
        window.MinEkonomiApp.toast('Från-datum får inte vara senare än till-datum.', 'error');
        return;
      }
      state.periodFilter = 'CUSTOM';
      state.customFromDate = fromVal;
      state.customToDate = toVal;
      loadView();
    };
    document.getElementById('inv-custom-apply-btn')?.addEventListener('click', applyCustomPeriod);
    ['inv-custom-from', 'inv-custom-to'].forEach((id) => {
      document.getElementById(id)?.addEventListener('change', (e) => {
        if (id === 'inv-custom-from') state.customFromDate = e.target.value;
        else state.customToDate = e.target.value;
        if (state.customFromDate && state.customToDate && state.customFromDate <= state.customToDate) {
          state.periodFilter = 'CUSTOM';
          loadView();
        }
      });
    });

    document.getElementById('inv-mobile-sort')?.addEventListener('change', (e) => {
      const [key, dir] = String(e.target.value || 'market_value_sek:desc').split(':');
      if (key) {
        state.sortKey = key;
        state.sortDir = dir === 'asc' ? 'asc' : 'desc';
        render();
      }
    });

    c.querySelectorAll('[data-status-pill]').forEach((btn) => {
      btn.addEventListener('click', () => {
        state.statusFilter = btn.getAttribute('data-status-pill') || 'ACTIVE';
        loadView();
      });
    });

    c.querySelectorAll('[data-sort-key]').forEach((th) => {
      th.addEventListener('click', () => {
        const key = th.getAttribute('data-sort-key');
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

    document.getElementById('inv-account-filter')?.addEventListener('change', (e) => {
      state.accountId = e.target.value;
      loadView();
    });

    document.getElementById('inv-search-input')?.addEventListener('input', (e) => {
      state.search = e.target.value;
      render();
      const inp = document.getElementById('inv-search-input');
      if (inp) {
        inp.focus();
        inp.setSelectionRange(inp.value.length, inp.value.length);
      }
    });

    c.querySelectorAll('[data-jump-asset]').forEach((btn) => {
      btn.addEventListener('click', (e) => {
        e.stopPropagation();
        const aid = btn.getAttribute('data-jump-asset');
        if (aid) window.MinEkonomiApp.navigate(`/investments/asset/${aid}`);
      });
    });

    c.querySelectorAll('[data-open-asset]').forEach((row) => {
      row.addEventListener('click', () => {
        const aid = row.getAttribute('data-open-asset');
        if (aid) window.MinEkonomiApp.navigate(`/investments/asset/${aid}`);
      });
    });
  }

  function bindDetailEvents() {
    const c = state.container;
    if (!c) return;

    document.getElementById('detail-ask-ai-btn')?.addEventListener('click', () => {
      const a = state.detail?.asset;
      if (!a?.id) return;
      if (window.MinEkonomiChat?.openDrawer) {
        window.MinEkonomiChat.openDrawer({
          contextAssetId: Number(a.id),
          contextAssetName: String(a.name || ''),
          contextAssetTicker: String(a.ticker || ''),
        });
      }
    });

    document.getElementById('asset-switcher-select')?.addEventListener('change', (e) => {
      const nextId = e.target.value;
      if (nextId) window.MinEkonomiApp.navigate(`/investments/asset/${nextId}`);
    });

    c.querySelectorAll('[data-chart-toggle]').forEach((chk) => {
      chk.addEventListener('change', () => {
        const k = chk.getAttribute('data-chart-toggle');
        if (k && k in state.chartToggles) {
          state.chartToggles[k] = chk.checked;
          renderDetailChart(state.detail);
        }
      });
    });

    document.getElementById('asset-val-band-mode')?.addEventListener('change', (e) => {
      state.valuationBandMode = e.target.value || 'off';
      renderDetailChart(state.detail);
    });

    // Montera 6-sektions kvartalsrapportläsare (Fas 2.1b)
    const rvMount = document.getElementById('asset-report-viewer-mount');
    if (rvMount && window.MinEkonomiReportViewer?.mount) {
      window.MinEkonomiReportViewer.mount(rvMount, state.detail, () => loadView());
    }

    document.getElementById('detail-refresh-analysis-btn')?.addEventListener('click', async () => {
      const assetId = state.detail?.asset?.id;
      if (!assetId || state.refreshingAnalysis) return;
      state.refreshingAnalysis = true;
      render();
      try {
        await window.MinEkonomiApp.apiFetch('/api/investments/refresh-analysis.php', {
          method: 'POST',
          body: { family_asset_id: assetId },
        });
        window.MinEkonomiApp.toast('Bolagsanalysen uppdaterades.', 'success');
        await loadView();
      } catch (err) {
        window.MinEkonomiApp.toast(err.message || 'Kunde inte uppdatera bolagsanalysen.', 'error');
      } finally {
        state.refreshingAnalysis = false;
        render();
      }
    });

    c.querySelectorAll('[data-jump-asset]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const aid = btn.getAttribute('data-jump-asset');
        if (aid) window.MinEkonomiApp.navigate(`/investments/asset/${aid}`);
      });
    });

    document.getElementById('edit-detail-asset-btn')?.addEventListener('click', async () => {
      await ensureModalMeta();
      state.assetModal = { mode: 'edit', asset: { ...(state.detail?.asset || {}) } };
      render();
    });

    document.getElementById('delete-detail-asset-btn')?.addEventListener('click', async () => {
      const a = state.detail?.asset;
      if (!a) return;
      if (!window.confirm(`Vill du ta bort "${a.name}" från familjens register?`)) return;
      try {
        await window.MinEkonomiApp.apiFetch(`/api/investments/assets.php?id=${a.id}`, { method: 'DELETE' });
        window.MinEkonomiApp.toast('Värdepapperet togs bort.', 'success');
        window.MinEkonomiApp.navigate('/investments');
      } catch (err) {
        window.MinEkonomiApp.toast(err.message || 'Kunde inte ta bort värdepapperet.', 'error');
      }
    });
  }

  function bindModalEvents() {
    const c = state.container;
    if (!c) return;

    c.querySelectorAll('[data-close-inv-modal]').forEach((btn) => {
      btn.addEventListener('click', () => {
        state.assetModal = null;
        render();
      });
    });

    document.getElementById('inv-asset-form')?.addEventListener('submit', async (e) => {
      e.preventDefault();
      const fd = new FormData(e.target);
      const isEdit = state.assetModal?.mode === 'edit';
      const payload = {
        name: String(fd.get('name') || '').trim(),
        ticker: String(fd.get('ticker') || '').trim() || null,
        asset_type: String(fd.get('asset_type') || 'STOCK'),
        currency: String(fd.get('currency') || 'SEK').trim().toUpperCase(),
        country: String(fd.get('country') || '').trim() || null,
        sector_id: fd.get('sector_id') ? Number(fd.get('sector_id')) : null,
        price_symbol: String(fd.get('price_symbol') || '').trim() || null,
      };
      if (isAdmin()) {
        payload.status = String(fd.get('status') || 'WATCHLIST');
        payload.underlying_asset_id = fd.get('underlying_asset_id') ? Number(fd.get('underlying_asset_id')) : null;
      } else {
        payload.status = 'WATCHLIST';
      }
      if (isEdit) {
        payload.id = Number(fd.get('id'));
      } else {
        payload.isin = String(fd.get('isin') || '').trim().toUpperCase() || null;
      }

      try {
        await window.MinEkonomiApp.apiFetch('/api/investments/assets.php', {
          method: isEdit ? 'PATCH' : 'POST',
          body: payload,
        });
        state.assetModal = null;
        window.MinEkonomiApp.toast(isEdit ? 'Värdepapperet uppdaterades.' : 'Köpkandidat tillagd.', 'success');
        await loadView();
      } catch (err) {
        window.MinEkonomiApp.toast(err.message || 'Kunde inte spara värdepapperet.', 'error');
      }
    });
  }

  function mount(container, assetId = null) {
    state.container = container;
    state.assetId = assetId;
    loadView();
  }

  return { mount };
})();
