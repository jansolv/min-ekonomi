'use strict';

/**
 * Min Ekonomi — Dedikerad Pensionsöversikt (/pension, Fas 2.2 + v2.19.0)
 * Tre flikar:
 *   1. Översikt & Innehav (Strikt filtrerad på egna + fullmaktsgivna PENSION-konton, inkl. fonder & ISIN)
 *   2. Uttagsprognos (Stackat diagram enligt minPensions modell med manuellt justerbara uttagsplaner)
 *   3. Fullmakter & Delning (Ge/återkalla läsfullmakt READ_ONLY för egna pensionskonton)
 *
 * 100 % Vanilla JS IIFE (0 ES-moduler), feltolerant laddning med Promise.allSettled,
 * ApexCharts destroy-before-create och svensk talformatering (tabular-nums, −, NBSP).
 */
window.MinEkonomiPension = (() => {
  const CATEGORY_META = {
    PUBLIC: { label: 'Allmän', full: 'Allmän pension', cls: 'border-blue-200 bg-blue-50 text-blue-800', color: '#2563EB' },
    OCCUPATIONAL: { label: 'Tjänstepension', full: 'Tjänstepension', cls: 'border-teal-200 bg-teal-50 text-teal-800', color: '#0F766E' },
    PRIVATE: { label: 'Privat', full: 'Privat pension', cls: 'border-amber-200 bg-amber-50 text-amber-800', color: '#D97706' },
    UNCLASSIFIED: { label: 'Ej kat.', full: 'Ej kategoriserad', cls: 'border-slate-200 bg-slate-100 text-slate-700', color: '#64748B' },
  };

  const HISTORY_PERIODS = [
    ['1M', '1M'],
    ['3M', '3M'],
    ['6M', '6M'],
    ['YTD', 'YTD'],
    ['1Y', '1Å'],
    ['3Y', '3Å'],
    ['ALL', 'Allt'],
    ['CUSTOM', 'Eget'],
  ];

  const ASSET_CLASS_COLORS = ['#0F766E', '#2563EB', '#7C3AED', '#64748B', '#D97706'];

  const SUBTYPE_LABELS = {
    INCOME_PENSION: 'Inkomstpension',
    PREMIUM_PENSION: 'Premiepension',
    DEFINED_BENEFIT: 'Förmånsbestämd',
    TRADITIONAL: 'Traditionell',
    FUND: 'Fond',
    DEPOT: 'Depå',
  };

  const state = {
    container: null,
    activeTab: 'overview', // overview | projection | grants
    loading: false,
    overview: null,
    overviewError: null,
    grantsData: null,
    grantsError: null,
    projection: null,
    projectionError: null,
    projectionLoading: false,
    projFromYear: null,
    projToYear: null,
    activeWindowPreset: '25', // '5' | '10' | '20' | '25' | 'custom'
    projViewMode: 'monthly', // monthly | yearly_avg
    projDisplayMode: null, // null = från profil | 'REAL' | 'NOMINAL'
    projValueMode: 'gross', // gross | net
    macroExpanded: false,
    projAbort: null,
    projSeq: 0,
    ovAbort: null,
    ovSeq: 0,
    allAbort: null,
    allSeq: 0,
    hasRenderedOverviewCharts: false,
    hasRenderedProjectionChart: false,
    ownerFilter: '', // '' = alla synliga ägare
    accountFilter: '', // '' = alla synliga konton
    historyPeriod: 'ALL', // 1M | 3M | 6M | YTD | 1Y | 3Y | ALL | CUSTOM
    historyFromDate: '',
    historyToDate: '',
    allocMode: 'asset_class', // asset_class | category
    overviewReloading: false,
    sortKey: 'market_value_sek',
    sortDir: 'desc',
    charts: {
      alloc: null,
      history: null,
    },
    snapshotModal: null, // null | { account, saving }
    createAccountModal: null, // null | { saving }
    planModal: null, // null | { account, draft, saving }
    isinModal: null, // null | { holding, isin, yahoo_symbol, saving }
    scenarioModal: null, // null | { mode: 'create'|'rename', scenarioId, sourceScenarioId, name, description, work_end_month_override, saving }
    optimizerModal: null, // null | { step: 1|2, loading, saving, error, draft, result, planName }
    activeScenarioId: null, // null = Basplan | int = alternativt scenario
    compareScenarioId: '', // '' | 'BASE' | '<scenario_id>'
    profileSaving: false,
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

  function formatPlainPct(value, decimals = 2) {
    const num = Number.parseFloat(String(value ?? '0'));
    if (!Number.isFinite(num)) return '—';
    return `${num.toFixed(decimals).replace('.', ',')} %`;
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

  function categoryBadge(cat) {
    const meta = CATEGORY_META[String(cat || 'OCCUPATIONAL').toUpperCase()] || CATEGORY_META.OCCUPATIONAL;
    return `<span class="inline-flex items-center rounded-full border px-2 py-0.5 text-[10px] font-semibold ${meta.cls}">${esc(meta.label)}</span>`;
  }

  function formatDurationLabel(acc) {
    if (String(acc.payout_duration_type || 'LIFETIME') === 'FIXED_YEARS' && acc.payout_duration_years) {
      return `${acc.payout_duration_years} år`;
    }
    return 'Livet ut';
  }

  function formatContributionSummary(pl) {
    const mode = String(pl.contribution_mode || 'NONE').toUpperCase();
    if (mode === 'NONE') {
      return '<span class="text-slate-400">Fribrev</span>';
    }
    if (mode === 'DEFINED_BENEFIT_TARGET') {
      const target = pl.target_monthly_pension_sek;
      if (target !== null && target !== undefined && Number.parseFloat(String(target)) > 0) {
        const endTxt = pl.effective_contribution_end_month ? ` t.o.m. ${esc(pl.effective_contribution_end_month)}` : '';
        return `<span class="text-indigo-700 font-medium">Slutmål ${formatKr(target, 0)}/mån</span>${endTxt ? `<div class="text-[10px] text-slate-400 tabular-nums">${endTxt}</div>` : ''}`;
      }
      return '<span class="text-slate-400">Slutmål ej satt</span>';
    }
    const amt = Number.parseFloat(String(pl.monthly_contribution_sek || '0'));
    if (amt <= 0) {
      const hint = mode === 'PUBLIC_INCOME' ? '16 % PGI (fyll i lön)' : (mode === 'PUBLIC_PPM' ? '2,5 % PGI (fyll i lön)' : (mode === 'ITP1' ? 'ITP1 (fyll i lön)' : 'Fyll i belopp/lön'));
      return `<span class="text-amber-700 text-[10px]">${esc(hint)}</span>`;
    }
    const endTxt = pl.effective_contribution_end_month ? `t.o.m. ${esc(pl.effective_contribution_end_month)}` : '';
    return `<span class="text-emerald-700 font-semibold tabular-nums">+${formatKr(amt, 0)}/mån</span>${endTxt ? `<div class="text-[10px] text-slate-400 tabular-nums">${endTxt}</div>` : ''}`;
  }

  function contribSelectValueFromPlan(mode, salaryPct) {
    const m = String(mode || 'NONE').toUpperCase();
    if (m === 'SALARY_PCT' && salaryPct !== null && salaryPct !== undefined && Math.abs(Number.parseFloat(String(salaryPct)) - 2.0) < 0.001) {
      return 'ITPK_PRESET';
    }
    return m;
  }

  function renderPayoutStartCell(pl) {
    const sched = Array.isArray(pl.payout_schedule) ? pl.payout_schedule : [];
    if (sched.length === 0) {
      return pl.payout_start_month ? esc(pl.payout_start_month) : '<span class="text-amber-700 font-medium">Ej satt</span>';
    }
    const fmtStep = (s) => `${s.start_month}: ${Number(s.payout_pct) === 0 ? '0 % (paus)' : `${s.payout_pct} %`}`;
    const fullTitle = sched.map(fmtStep).join(' → ');
    if (sched.length <= 2) {
      return `<div class="space-y-0.5 text-[11px] tabular-nums" title="${esc(fullTitle)}">${sched.map((s) => `
        <div class="${Number(s.payout_pct) === 0 ? 'text-amber-700 font-medium' : 'text-slate-800'}">${esc(fmtStep(s))}</div>
      `).join('')}</div>`;
    }
    const first = sched[0];
    return `
      <div class="space-y-0.5 tabular-nums cursor-help" title="${esc(fullTitle)}">
        <div class="text-[11px] text-slate-800">${esc(fmtStep(first))}</div>
        <span class="inline-flex items-center rounded-full border border-blue-200 bg-blue-50 px-2 py-0.5 text-[10px] font-semibold text-blue-800">
          ${sched.length} uttagssteg
        </span>
      </div>
    `;
  }

  function renderPayoutEventsRowHtml(ev, idx) {
    const type = String(ev?.type || 'PAUSE').toUpperCase();
    if (type === 'EXTEND') {
      return `
        <div class="flex flex-wrap items-center gap-2 rounded-lg border border-amber-200 bg-white px-2.5 py-2" data-event-row="${idx}" data-event-type="EXTEND">
          <span class="rounded bg-amber-100 px-1.5 py-0.5 text-[10px] font-semibold text-amber-900">Förläng</span>
          <input type="month" data-event-month value="${esc(ev?.effective_month || '')}" required title="Gäller från månad"
            class="w-36 rounded border border-slate-300 bg-white px-2 py-1 text-xs tabular-nums text-slate-900">
          <span class="text-[11px] text-slate-500">→ ny återstående tid</span>
          <input type="number" data-event-years min="1" max="60" value="${esc(ev?.new_remaining_years ?? '')}" required placeholder="år"
            class="w-16 rounded border border-slate-300 bg-white px-2 py-1 text-right text-xs tabular-nums text-slate-900">
          <span class="text-[11px] text-slate-500">år</span>
          <button type="button" data-event-remove="${idx}" title="Ta bort händelse"
            class="ml-auto rounded border border-slate-200 bg-white px-2 py-1 text-xs text-slate-500 hover:border-rose-200 hover:bg-rose-50 hover:text-rose-700">✕</button>
        </div>
      `;
    }
    return `
      <div class="flex flex-wrap items-center gap-2 rounded-lg border border-amber-200 bg-white px-2.5 py-2" data-event-row="${idx}" data-event-type="PAUSE">
        <span class="rounded bg-slate-200 px-1.5 py-0.5 text-[10px] font-semibold text-slate-800">Pausa</span>
        <input type="month" data-event-month value="${esc(ev?.start_month || '')}" required title="Paus från månad"
          class="w-36 rounded border border-slate-300 bg-white px-2 py-1 text-xs tabular-nums text-slate-900">
        <span class="text-[11px] text-slate-500">i</span>
        <input type="number" data-event-months min="1" max="240" value="${esc(ev?.duration_months ?? 12)}" required placeholder="mån"
          class="w-16 rounded border border-slate-300 bg-white px-2 py-1 text-right text-xs tabular-nums text-slate-900">
        <span class="text-[11px] text-slate-500">månader</span>
        <button type="button" data-event-remove="${idx}" title="Ta bort händelse"
          class="ml-auto rounded border border-slate-200 bg-white px-2 py-1 text-xs text-slate-500 hover:border-rose-200 hover:bg-rose-50 hover:text-rose-700">✕</button>
      </div>
    `;
  }

  function formatPayoutEventsBadges(pl) {
    const evs = Array.isArray(pl.payout_events) ? pl.payout_events : [];
    if (evs.length === 0) return '';
    const desc = evs.map((e) => (
      e.type === 'PAUSE'
        ? `Paus ${e.start_month} (${e.duration_months} mån)`
        : `Förläng ${e.effective_month} → ${e.new_remaining_years} år`
    )).join(' · ');
    return `<div class="mt-0.5"><span class="inline-flex items-center rounded-full border border-amber-200 bg-amber-50 px-1.5 py-0.5 text-[9.5px] font-semibold text-amber-900 cursor-help" title="${esc(desc)}">${evs.length} flexhändelse${evs.length > 1 ? 'r' : ''}</span></div>`;
  }

  function renderScheduleRowHtml(row, idx) {
    const pct = Number(row?.payout_pct ?? 25);
    const month = String(row?.start_month || '');
    return `
      <div class="flex items-center gap-2" data-sched-row="${idx}">
        <input type="month" data-sched-month value="${esc(month)}" required
          class="flex-1 rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs tabular-nums text-slate-900">
        <select data-sched-pct class="flex-1 rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs text-slate-900">
          <option value="25" ${pct === 25 ? 'selected' : ''}>25 %</option>
          <option value="50" ${pct === 50 ? 'selected' : ''}>50 %</option>
          <option value="75" ${pct === 75 ? 'selected' : ''}>75 %</option>
          <option value="100" ${pct === 100 ? 'selected' : ''}>100 %</option>
          <option value="0" ${pct === 0 ? 'selected' : ''}>0 % — Pausa uttag</option>
        </select>
        <button type="button" data-sched-remove="${idx}" title="Ta bort steg"
          class="rounded-lg border border-slate-200 bg-white px-2 py-1.5 text-xs text-slate-500 hover:border-rose-200 hover:bg-rose-50 hover:text-rose-700">
          ✕
        </button>
      </div>
    `;
  }

  function priceSourceLabel(src) {
    const s = String(src || '').toUpperCase();
    if (s === 'MINPENSION_SNAPSHOT') return 'minPension';
    if (s === 'FT_NAV') return 'FT NAV';
    if (s === 'YAHOO') return 'Yahoo';
    if (s === 'AVANZA_API') return 'Avanza';
    if (s === 'AVANZA_FUND') return 'Avanza fond';
    if (s === 'AVANZA_POSITION' || s === 'AVANZA_SNAPSHOT') return 'Avanza snap';
    if (s === 'FALLBACK_LAST_KNOWN') return 'Senast känd';
    return s || '';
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
    if (window.MinEkonomiCharts?.destroyKey) {
      window.MinEkonomiCharts.destroyKey('pension_payout_projection');
      window.MinEkonomiCharts.destroyKey('pension_history');
      window.MinEkonomiCharts.destroyKey('pension_alloc');
    }
  }

  function buildOverviewUrl() {
    const qs = new URLSearchParams();
    if (state.ownerFilter) qs.set('owner_user_id', String(state.ownerFilter));
    if (state.accountFilter) qs.set('account_id', String(state.accountFilter));
    // Hämta alltid full kompakt tidsserie en gång så tidsspannsbyten sker lokalt på 0 ms
    qs.set('period', 'ALL');
    return `/api/pension/overview.php?${qs.toString()}`;
  }

  function formatIsoDateUtc(dateObj) {
    const y = dateObj.getUTCFullYear();
    const m = String(dateObj.getUTCMonth() + 1).padStart(2, '0');
    const d = String(dateObj.getUTCDate()).padStart(2, '0');
    return `${y}-${m}-${d}`;
  }

  function shiftIsoMonths(isoDate, monthsDelta) {
    const parts = String(isoDate || '').split('-').map((x) => Number.parseInt(x, 10));
    if (parts.length !== 3 || parts.some((n) => !Number.isFinite(n))) return isoDate;
    const d = new Date(Date.UTC(parts[0], parts[1] - 1, parts[2], 12, 0, 0));
    const targetDay = d.getUTCDate();
    d.setUTCDate(1);
    d.setUTCMonth(d.getUTCMonth() + monthsDelta);
    const maxDay = new Date(Date.UTC(d.getUTCFullYear(), d.getUTCMonth() + 1, 0, 12, 0, 0)).getUTCDate();
    d.setUTCDate(Math.min(targetDay, maxDay));
    return formatIsoDateUtc(d);
  }

  function filterHistorySeriesLocally(rawSeries, period, customFrom, customTo) {
    const labels = Array.isArray(rawSeries?.labels) ? rawSeries.labels : [];
    const totals = Array.isArray(rawSeries?.total_sek) ? rawSeries.total_sek : [];
    if (labels.length === 0 || totals.length === 0) {
      return {
        labels: [],
        total_sek: [],
        period,
        from_date: customFrom || null,
        to_date: customTo || null,
        period_change_sek: null,
        period_change_pct: null,
        available_min_date: rawSeries?.available_min_date || null,
        available_max_date: rawSeries?.available_max_date || null,
      };
    }

    const availMin = rawSeries?.available_min_date || labels[0];
    const availMax = rawSeries?.available_max_date || labels[labels.length - 1];
    const p = String(period || 'ALL').toUpperCase();
    let effFrom = availMin;
    let effTo = availMax;

    if (p === '1M') effFrom = shiftIsoMonths(availMax, -1);
    else if (p === '3M') effFrom = shiftIsoMonths(availMax, -3);
    else if (p === '6M') effFrom = shiftIsoMonths(availMax, -6);
    else if (p === 'YTD') effFrom = `${String(availMax).slice(0, 4)}-01-01`;
    else if (p === '1Y') effFrom = shiftIsoMonths(availMax, -12);
    else if (p === '3Y') effFrom = shiftIsoMonths(availMax, -36);
    else if (p === 'CUSTOM') {
      effFrom = customFrom || availMin;
      effTo = customTo || availMax;
    }

    const fLabels = [];
    const fTotals = [];
    for (let i = 0; i < labels.length; i++) {
      const dt = String(labels[i] || '');
      if (dt >= effFrom && dt <= effTo) {
        fLabels.push(dt);
        fTotals.push(Number(totals[i] ?? 0));
      }
    }

    let changeSek = null;
    let changePct = null;
    if (fTotals.length >= 2) {
      const firstVal = fTotals[0];
      const lastVal = fTotals[fTotals.length - 1];
      changeSek = Math.round((lastVal - firstVal) * 100) / 100;
      if (firstVal > 0) {
        changePct = Math.round(((changeSek / firstVal) * 100) * 100) / 100;
      }
    }

    return {
      labels: fLabels,
      total_sek: fTotals,
      period: p,
      from_date: effFrom,
      to_date: effTo,
      period_change_sek: changeSek,
      period_change_pct: changePct,
      available_min_date: availMin,
      available_max_date: availMax,
    };
  }

  function isAbortError(err) {
    return Boolean(err && (err.name === 'AbortError' || String(err.message || '').toLowerCase().includes('abort')));
  }

  function applyOverviewPendingVisuals() {
    const c = state.container;
    if (!c) return;
    const row = document.getElementById('pension-charts-row');
    if (row) row.classList.add('opacity-60');
    const hCard = document.getElementById('pension-holdings-card');
    if (hCard) hCard.classList.add('opacity-60');
    const status = document.getElementById('pension-overview-reloading');
    if (status) status.classList.remove('hidden');
    c.querySelectorAll('[data-pension-select-acc]').forEach((el) => {
      const aid = el.getAttribute('data-pension-select-acc') || '';
      const card = el.closest('[data-pension-acc-card]');
      if (!card) return;
      const selected = String(state.accountFilter) === String(aid);
      card.className = `rounded-xl border p-3.5 transition-colors flex flex-col justify-between ${selected ? 'border-teal-600 bg-teal-50/50 ring-1 ring-teal-600/20' : 'border-slate-200 bg-white hover:bg-slate-50'}`;
    });
  }

  function clearOverviewPendingVisuals() {
    ['pension-charts-row', 'pension-holdings-card'].forEach((id) => {
      const el = document.getElementById(id);
      if (el) el.classList.remove('opacity-60');
    });
    const status = document.getElementById('pension-overview-reloading');
    if (status) status.classList.add('hidden');
  }

  function applyProjectionPendingVisuals() {
    const c = state.container;
    if (!c) return;
    const fromInp = document.getElementById('proj-from-year');
    const toInp = document.getElementById('proj-to-year');
    if (fromInp && state.projFromYear) fromInp.value = String(state.projFromYear);
    if (toInp && state.projToYear) toInp.value = String(state.projToYear);
    c.querySelectorAll('[data-proj-preset]').forEach((btn) => {
      const span = btn.getAttribute('data-proj-preset') || '';
      const isActive = String(state.activeWindowPreset) === String(span);
      btn.setAttribute('aria-pressed', isActive ? 'true' : 'false');
      btn.className = `rounded-full border px-2.5 py-1 text-[11px] font-semibold transition-colors ${
        isActive
          ? 'border-teal-700 bg-teal-700 text-white shadow-sm'
          : 'border-slate-200 bg-slate-50 text-slate-700 hover:border-teal-500 hover:bg-teal-50 hover:text-teal-800'
      }`;
    });
    const chartCard = document.getElementById('pension-payout-card');
    if (chartCard) chartCard.classList.add('opacity-60');
    const status = document.getElementById('pension-projection-status');
    if (status) status.classList.remove('hidden');
  }

  function clearProjectionPendingVisuals() {
    const chartCard = document.getElementById('pension-payout-card');
    if (chartCard) chartCard.classList.remove('opacity-60');
    const status = document.getElementById('pension-projection-status');
    if (status) status.classList.add('hidden');
  }

  async function reloadOverviewOnly() {
    if (!state.container) return;
    if (state.ovAbort) {
      try { state.ovAbort.abort(); } catch { /* Ignorera */ }
    }
    const ctrl = typeof AbortController === 'function' ? new AbortController() : null;
    state.ovAbort = ctrl;
    const seq = ++state.ovSeq;
    const targetContainer = state.container;

    state.overviewReloading = true;
    state.overviewError = null;
    if (!state.overview) {
      render({ animateCharts: false });
    } else {
      applyOverviewPendingVisuals();
    }
    try {
      const res = await window.MinEkonomiApp.apiFetch(
        buildOverviewUrl(),
        ctrl ? { signal: ctrl.signal } : {}
      );
      if (seq !== state.ovSeq || state.container !== targetContainer || !document.body.contains(targetContainer)) return;
      state.overview = res?.data || null;
      state.overviewReloading = false;
      state.ovAbort = null;
      render({ animateCharts: false });
    } catch (err) {
      if (isAbortError(err) || seq !== state.ovSeq || state.container !== targetContainer || !document.body.contains(targetContainer)) return;
      state.overviewReloading = false;
      state.ovAbort = null;
      state.overviewError = {
        message: err.message || 'Kunde inte uppdatera pensionsöversikten.',
        errorId: err.errorId || null,
      };
      clearOverviewPendingVisuals();
      window.MinEkonomiApp.toast(err.message || 'Kunde inte uppdatera pensionsöversikten.', 'error');
      if (!state.overview) {
        render({ animateCharts: false });
      }
    }
  }

  async function loadAll() {
    if (!state.container) return;
    if (state.allAbort) {
      try { state.allAbort.abort(); } catch { /* Ignorera */ }
    }
    if (state.ovAbort) {
      try { state.ovAbort.abort(); } catch { /* Ignorera */ }
      state.ovAbort = null;
    }
    if (state.projAbort) {
      try { state.projAbort.abort(); } catch { /* Ignorera */ }
      state.projAbort = null;
    }
    const ctrl = typeof AbortController === 'function' ? new AbortController() : null;
    state.allAbort = ctrl;
    const seq = ++state.allSeq;
    const targetContainer = state.container;

    state.loading = true;
    state.overviewError = null;
    state.grantsError = null;
    state.projectionError = null;
    if (!state.overview && !state.grantsData) {
      destroyCharts();
      render({ animateCharts: false });
    } else {
      applyOverviewPendingVisuals();
      applyProjectionPendingVisuals();
    }

    const ovUrl = buildOverviewUrl();

    const projQs = new URLSearchParams();
    if (state.projFromYear) projQs.set('from_year', String(state.projFromYear));
    if (state.projToYear) projQs.set('to_year', String(state.projToYear));
    if (state.projDisplayMode) projQs.set('display_mode', String(state.projDisplayMode));
    if (state.activeScenarioId) projQs.set('scenario_id', String(state.activeScenarioId));
    if (state.compareScenarioId) projQs.set('compare_scenario_id', String(state.compareScenarioId));
    const projUrl = `/api/pension/payout-projection.php${projQs.toString() ? `?${projQs.toString()}` : ''}`;
    const fetchOpts = ctrl ? { signal: ctrl.signal } : {};

    const [ovRes, grRes, prRes] = await Promise.allSettled([
      window.MinEkonomiApp.apiFetch(ovUrl, fetchOpts),
      window.MinEkonomiApp.apiFetch('/api/accounts/pension-grants.php', fetchOpts),
      window.MinEkonomiApp.apiFetch(projUrl, fetchOpts),
    ]);

    if (seq !== state.allSeq || state.container !== targetContainer || !document.body.contains(targetContainer)) {
      return;
    }

    if (ovRes.status === 'fulfilled') {
      state.overview = ovRes.value?.data || null;
    } else if (!isAbortError(ovRes.reason)) {
      state.overviewError = {
        message: ovRes.reason?.message || 'Kunde inte hämta pensionsöversikten.',
        errorId: ovRes.reason?.errorId || null,
      };
    }

    if (grRes.status === 'fulfilled') {
      state.grantsData = grRes.value?.data || null;
    } else if (!isAbortError(grRes.reason)) {
      state.grantsError = {
        message: grRes.reason?.message || 'Kunde inte hämta fullmaktsöversikten.',
        errorId: grRes.reason?.errorId || null,
      };
    }

    if (prRes.status === 'fulfilled') {
      state.projection = prRes.value?.data || null;
      if (state.projection) {
        if (!state.projFromYear) state.projFromYear = state.projection.from_year;
        if (!state.projToYear) state.projToYear = state.projection.to_year;
      }
    } else if (!isAbortError(prRes.reason)) {
      state.projectionError = {
        message: prRes.reason?.message || 'Kunde inte hämta uttagsprognosen.',
        errorId: prRes.reason?.errorId || null,
      };
    }

    state.allAbort = null;
    state.loading = false;
    const isFirstRender = state.activeTab === 'overview'
      ? !state.hasRenderedOverviewCharts
      : !state.hasRenderedProjectionChart;
    render({ animateCharts: isFirstRender });
  }

  async function reloadProjection() {
    if (state.projAbort) {
      try { state.projAbort.abort(); } catch { /* Ignorera */ }
    }
    const ctrl = typeof AbortController === 'function' ? new AbortController() : null;
    state.projAbort = ctrl;
    const seq = ++state.projSeq;
    const targetContainer = state.container;

    state.projectionLoading = true;
    state.projectionError = null;
    if (!state.projection) {
      render({ animateCharts: false });
    } else {
      applyProjectionPendingVisuals();
    }
    try {
      const projQs = new URLSearchParams();
      if (state.projFromYear) projQs.set('from_year', String(state.projFromYear));
      if (state.projToYear) projQs.set('to_year', String(state.projToYear));
      if (state.projDisplayMode) projQs.set('display_mode', String(state.projDisplayMode));
      if (state.activeScenarioId) projQs.set('scenario_id', String(state.activeScenarioId));
      if (state.compareScenarioId) projQs.set('compare_scenario_id', String(state.compareScenarioId));
      const res = await window.MinEkonomiApp.apiFetch(
        `/api/pension/payout-projection.php${projQs.toString() ? `?${projQs.toString()}` : ''}`,
        ctrl ? { signal: ctrl.signal } : {}
      );
      if (seq !== state.projSeq || state.container !== targetContainer || !document.body.contains(targetContainer)) return;
      state.projection = res?.data || null;
      if (state.projection) {
        state.projFromYear = state.projection.from_year;
        state.projToYear = state.projection.to_year;
      }
      state.projectionLoading = false;
      state.projAbort = null;
      render({ animateCharts: false });
    } catch (err) {
      if (isAbortError(err) || seq !== state.projSeq || state.container !== targetContainer || !document.body.contains(targetContainer)) return;
      state.projectionLoading = false;
      state.projAbort = null;
      state.projectionError = {
        message: err.message || 'Kunde inte hämta uttagsprognosen.',
        errorId: err.errorId || null,
      };
      clearProjectionPendingVisuals();
      render({ animateCharts: false });
    }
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

  function render(opts = {}) {
    const c = state.container;
    if (!c) return;
    const animateCharts = opts.animateCharts !== false;
    destroyCharts();

    const grantsCount = (state.grantsData?.own_accounts || []).length;
    const tabs = [
      { id: 'overview', label: 'Översikt & Innehav' },
      { id: 'projection', label: 'Uttagsprognos' },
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
    } else if (state.activeTab === 'projection') {
      bodyHtml = renderProjectionTab();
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
            <a href="/import" data-spa-link
              class="inline-flex items-center gap-1.5 rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50">
              Importera pensionsdokument
            </a>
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
      ${renderPlanModal()}
      ${renderIsinModal()}
      ${renderScenarioModal()}
      ${renderOptimizerModal()}
    `;

    bindEvents();

    if (state.activeTab === 'overview' && state.overview && !state.overviewError) {
      renderCharts(state.overview, { animate: animateCharts });
      state.hasRenderedOverviewCharts = true;
    } else if (state.activeTab === 'projection' && state.projection && !state.projectionError) {
      const el = document.getElementById('pension-payout-chart');
      if (el && window.MinEkonomiCharts?.renderPensionPayoutChart) {
        window.MinEkonomiCharts.renderPensionPayoutChart(el, state.projection, state.projViewMode, {
          animate: animateCharts,
          valueMode: state.projValueMode,
        });
        state.hasRenderedProjectionChart = true;
      }
    }
  }

  function renderAllocLegendHtml(allocItems, allocTotal) {
    if (!Array.isArray(allocItems) || allocItems.length === 0) return '';
    return `
      <div class="mt-3 pt-3 border-t border-slate-100 space-y-1.5 text-xs">
        ${allocItems.map((item, idx) => {
          const val = Number(item.value_sek ?? item.amount_sek ?? 0);
          const pctVal = item.share_pct !== undefined && item.share_pct !== null
            ? Number.parseFloat(String(item.share_pct))
            : (allocTotal > 0 ? (val / allocTotal) * 100 : 0);
          const color = state.allocMode === 'category'
            ? (CATEGORY_META[String(item.key || '').toUpperCase()]?.color || '#64748B')
            : ASSET_CLASS_COLORS[idx % ASSET_CLASS_COLORS.length];
          return `
            <div class="flex items-center justify-between gap-2">
              <div class="flex items-center gap-2 min-w-0">
                <span class="h-2.5 w-2.5 rounded-full shrink-0" style="background:${color};"></span>
                <span class="truncate text-slate-700">${esc(item.label)}</span>
              </div>
              <div class="flex items-center gap-2.5 shrink-0 tabular-nums">
                <span class="font-semibold text-slate-900">${formatKr(item.amount_sek ?? val, 0)}</span>
                <span class="w-12 text-right text-[11px] text-slate-500">${formatPlainPct(pctVal, 1)}</span>
              </div>
            </div>
          `;
        }).join('')}
      </div>
    `;
  }

  function renderHoldingsCardInner(holdings) {
    return `
      <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 bg-slate-50/70 px-4 py-3">
        <div>
          <h2 class="text-sm font-semibold text-slate-900">Innehav &amp; fonder i pensionskonton (${holdings.length})</h2>
          <p class="text-[11px] text-slate-500">Ange ISIN på importerade minPension-fonder för att aktivera daglig kurssynk (FT NAV / Yahoo).</p>
        </div>
        <a href="/import" data-spa-link class="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50">
          Importera PDF / Avanza CSV →
        </a>
      </div>
      ${holdings.length === 0 ? `
        <div class="p-8 text-center text-xs text-slate-500">
          Inga värdepappers- eller fondinnehav registrerade på valda pensionskonton ännu. Saldobaserade konton visas i listan ovan.
        </div>
      ` : `
        <div class="overflow-x-auto">
          <table class="min-w-full divide-y divide-slate-200 text-xs">
            <thead class="bg-slate-50 text-[11px] font-medium uppercase tracking-wider text-slate-500">
              <tr>
                ${sortTh('Värdepapper / Fond', 'name', 'left')}
                ${sortTh('Antal', 'quantity')}
                ${sortTh('GAV', 'avg_cost_sek')}
                ${sortTh('Kurs', 'current_price_sek')}
                <th class="px-3 py-2.5 text-left font-medium">Källa / Datum</th>
                ${sortTh('1V', 'change_1v_pct')}
                ${sortTh('1M', 'change_1m_pct')}
                ${sortTh('RSI(14)', 'rsi_14')}
                ${sortTh('Marknadsvärde', 'market_value_sek')}
                ${sortTh('Orealiserat', 'unrealized_pnl_sek')}
                ${sortTh('Andel', 'weight_pct')}
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100 bg-white">
              ${holdings.map((h) => {
                const hasCost = Number.parseFloat(h.cost_basis_sek || '0') > 0;
                const uNum = Number.parseFloat(h.unrealized_pnl_sek || '0');
                const uCls = uNum >= 0 ? 'text-emerald-600' : 'text-rose-600';
                const isFundMissingIsin = String(h.asset_type || '').toUpperCase() === 'FUND' && !h.isin && Boolean(h.can_edit_isin);
                return `
                  <tr data-pension-open-asset="${h.id}" class="cursor-pointer hover:bg-teal-50/40">
                    <td class="px-4 py-3">
                      <div class="flex flex-wrap items-center gap-1.5">
                        <span class="font-semibold text-slate-900">${esc(h.name)}</span>
                        ${isFundMissingIsin ? `
                          <button type="button" data-pension-set-isin="${h.id}"
                            class="rounded border border-indigo-200 bg-indigo-50 px-2 py-0.5 text-[10px] font-semibold text-indigo-700 hover:bg-indigo-100">
                            Ange ISIN
                          </button>
                        ` : ''}
                      </div>
                      <div class="text-[11px] text-slate-400 tabular-nums">${esc(h.isin || h.ticker || 'Saknar ISIN')} · ${esc(h.currency || 'SEK')}${h.sector_name ? ` · ${esc(h.sector_name)}` : ''}</div>
                    </td>
                    <td class="px-3 py-3 text-right font-medium tabular-nums text-slate-800">${formatQty(h.quantity)}</td>
                    <td class="px-3 py-3 text-right tabular-nums text-slate-700">${hasCost ? formatKr(h.avg_cost_sek, 2) : '<span class="text-slate-400">—</span>'}</td>
                    <td class="px-3 py-3 text-right tabular-nums text-slate-700">${h.current_price_sek ? formatKr(h.current_price_sek, 2) : '—'}</td>
                    <td class="px-3 py-3 text-left text-[11px] text-slate-500 tabular-nums">
                      <div>${esc(priceSourceLabel(h.price_source) || '—')}</div>
                      <div class="text-[10px] text-slate-400">${esc(h.price_date || '')}</div>
                    </td>
                    <td class="px-3 py-3 text-right font-medium tabular-nums ${pctClass(h.change_1v_pct)}">${formatPct(h.change_1v_pct, 1)}</td>
                    <td class="px-3 py-3 text-right font-medium tabular-nums ${pctClass(h.change_1m_pct)}">${formatPct(h.change_1m_pct, 1)}</td>
                    <td class="px-3 py-3 text-right">${rsiBadge(h.rsi_14)}</td>
                    <td class="px-3 py-3 text-right font-semibold tabular-nums text-slate-900">${formatKr(h.market_value_sek, 0)}</td>
                    <td class="px-3 py-3 text-right font-semibold tabular-nums ${hasCost ? uCls : 'text-slate-400'}">
                      ${hasCost ? `${formatSignedKr(h.unrealized_pnl_sek, 0)}<div class="text-[10px]">${formatPct(h.unrealized_pnl_pct)}</div>` : '—'}
                    </td>
                    <td class="px-3 py-3 text-right tabular-nums text-slate-500">${esc(String(h.weight_pct ?? '0').replace('.', ','))} %</td>
                  </tr>
                `;
              }).join('')}
            </tbody>
          </table>
        </div>
      `}
    `;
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
              Importera minPension PDF eller Avanza CSV →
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
            <div class="text-xs font-medium uppercase tracking-wider text-slate-500">Värdepappers- &amp; fondpension</div>
            <div class="mt-2 text-2xl font-bold tabular-nums text-slate-900">${formatKr(k.securities_pension_sek || 0, 0)}</div>
            <div class="mt-1 text-xs font-semibold tabular-nums ${secUnrealCls}">
              ${Number.parseFloat(k.securities_cost_basis_sek || '0') > 0
                ? `${formatSignedKr(k.securities_unrealized_sek || 0, 0)} (${formatPct(k.securities_unrealized_pct || 0)})`
                : 'Importerade fond-snapshots'}
            </div>
          </div>

          <div class="rounded-xl border border-slate-200 bg-white p-5">
            <div class="text-xs font-medium uppercase tracking-wider text-slate-500">Saldobaserad pension</div>
            <div class="mt-2 text-2xl font-bold tabular-nums text-slate-900">${formatKr(k.balance_pension_sek || 0, 0)}</div>
            <div class="mt-1 text-xs text-slate-500">Inkomstpension, Traditionell, Förmånsbestämd</div>
          </div>

          <div class="rounded-xl border border-slate-200 bg-white p-5">
            <div class="text-xs font-medium uppercase tracking-wider text-slate-500">Likvida medel</div>
            <div class="mt-2 text-2xl font-bold tabular-nums text-slate-900">${formatKr(k.cash_sek || 0, 0)}</div>
            <div class="mt-1 text-xs tabular-nums text-slate-500">${rawHoldings.length} aktiva innehav i värdepapperskonton</div>
          </div>
        </div>

        <!-- Fullbredds diagramrad: Kapitalutveckling (~67%) + Fördelning (~33%) -->
        ${(() => {
          const hs = filterHistorySeriesLocally(
            d.history_series || {},
            state.historyPeriod,
            state.historyFromDate,
            state.historyToDate
          );
          const selectedAcc = state.accountFilter
            ? accounts.find((x) => String(x.id) === String(state.accountFilter))
            : null;
          const hasPeriodChg = hs.period_change_sek !== null && hs.period_change_sek !== undefined;
          const pChgNum = hasPeriodChg ? Number.parseFloat(String(hs.period_change_sek)) : 0;
          const pChgCls = pChgNum > 0
            ? 'border-emerald-200 bg-emerald-50 text-emerald-700'
            : (pChgNum < 0 ? 'border-rose-200 bg-rose-50 text-rose-700' : 'border-slate-200 bg-slate-50 text-slate-600');
          const pChgPctText = (hs.period_change_pct !== null && hs.period_change_pct !== undefined)
            ? ` (${formatPct(hs.period_change_pct, 2)})`
            : '';

          const allocItems = state.allocMode === 'category'
            ? (Array.isArray(d.allocation_by_category) ? d.allocation_by_category : [])
            : (Array.isArray(d.allocation_by_asset_class) ? d.allocation_by_asset_class : []);
          const allocTotal = allocItems.reduce((sum, it) => sum + Number(it.value_sek ?? it.amount_sek ?? 0), 0);

          const customFrom = state.historyFromDate || hs.from_date || hs.available_min_date || '';
          const customTo = state.historyToDate || hs.to_date || hs.available_max_date || '';

          return `
            <div id="pension-charts-row" class="grid grid-cols-1 lg:grid-cols-3 gap-6 items-stretch transition-opacity">
              <div class="lg:col-span-2 flex flex-col rounded-xl border border-slate-200 bg-white p-5">
                <div class="flex flex-wrap items-start justify-between gap-3 mb-2">
                  <div class="space-y-1.5 min-w-0">
                    <div class="flex flex-wrap items-center gap-2">
                      <h2 class="text-sm font-semibold text-slate-900">Kapitalutveckling (SEK)</h2>
                      <span id="pension-period-badge" class="${hasPeriodChg ? 'inline-flex' : 'hidden'} items-center rounded-full border px-2 py-0.5 text-[11px] font-semibold tabular-nums ${pChgCls}">
                        ${hasPeriodChg ? `${formatSignedKr(hs.period_change_sek, 0)}${pChgPctText}` : ''}
                      </span>
                      ${selectedAcc ? `
                        <button type="button" id="pension-clear-acc-pill"
                          class="inline-flex items-center gap-1 rounded-full border border-teal-200 bg-teal-50 px-2.5 py-0.5 text-[11px] font-semibold text-teal-800 hover:bg-teal-100"
                          title="Klicka för att visa alla synliga pensionskonton">
                          <span>Konto: ${esc(selectedAcc.display_name)}${selectedAcc.account_number_masked ? ` (${esc(selectedAcc.account_number_masked)})` : ''}</span>
                          <span aria-hidden="true">✕</span>
                        </button>
                      ` : ''}
                      <span id="pension-overview-reloading" class="${state.overviewReloading ? '' : 'hidden'} text-[11px] text-slate-400">Uppdaterar…</span>
                    </div>
                    <p class="text-[11px] text-slate-500">Utan dubbelräkning mellan importerade innehav och manuella snapshots.</p>
                  </div>

                  <div class="inline-flex flex-wrap rounded-lg border border-slate-200 bg-slate-50 p-0.5 text-[11px]" role="group" aria-label="Tidsspann">
                    ${HISTORY_PERIODS.map(([code, lbl]) => {
                      const active = state.historyPeriod === code;
                      return `
                        <button type="button" data-pension-period="${code}"
                          class="rounded-md px-2.5 py-1 font-semibold transition-colors ${
                            active
                              ? 'bg-teal-700 text-white shadow-sm'
                              : 'text-slate-600 hover:bg-white hover:text-slate-900'
                          }">${lbl}</button>
                      `;
                    }).join('')}
                  </div>
                </div>

                <div id="pension-custom-date-bar" class="${state.historyPeriod === 'CUSTOM' ? '' : 'hidden'} mb-3 flex flex-wrap items-center gap-2 rounded-lg border border-slate-200 bg-slate-50/70 px-3 py-2 text-xs">
                  <label class="inline-flex items-center gap-1.5 font-medium text-slate-600">
                    Från
                    <input type="date" id="pension-custom-from" value="${esc(customFrom)}"
                      class="rounded-md border border-slate-300 bg-white px-2 py-1 text-xs tabular-nums text-slate-900">
                  </label>
                  <label class="inline-flex items-center gap-1.5 font-medium text-slate-600">
                    Till
                    <input type="date" id="pension-custom-to" value="${esc(customTo)}"
                      class="rounded-md border border-slate-300 bg-white px-2 py-1 text-xs tabular-nums text-slate-900">
                  </label>
                  <button type="button" id="pension-custom-apply-btn"
                    class="rounded-md bg-teal-700 px-3 py-1 text-xs font-semibold text-white hover:bg-teal-800">
                    Visa
                  </button>
                  ${hs.available_min_date && hs.available_max_date ? `
                    <span class="text-[11px] text-slate-400 tabular-nums">Tillgängligt: ${esc(hs.available_min_date)} – ${esc(hs.available_max_date)}</span>
                  ` : ''}
                </div>

                <div id="pension-history-chart" class="flex-1 min-h-[300px] lg:min-h-[350px]"></div>
              </div>

              <div class="lg:col-span-1 flex flex-col rounded-xl border border-slate-200 bg-white p-5">
                <div class="flex flex-wrap items-start justify-between gap-2 mb-2">
                  <div>
                    <h2 class="text-sm font-semibold text-slate-900">Fördelning</h2>
                    <p id="pension-alloc-subtitle" class="text-[11px] text-slate-500">${state.allocMode === 'category' ? 'Allmän, tjänste- och privat pension.' : 'Tillgångsslag inkl. likvid och saldobaserad pension.'}</p>
                  </div>
                  <div class="inline-flex rounded-lg border border-slate-200 bg-slate-50 p-0.5 text-[11px]" role="group" aria-label="Fördelningsläge">
                    <button type="button" data-pension-alloc-mode="asset_class"
                      class="rounded-md px-2.5 py-1 font-semibold transition-colors ${state.allocMode === 'asset_class' ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-600 hover:text-slate-900'}">
                      Tillgångsslag
                    </button>
                    <button type="button" data-pension-alloc-mode="category"
                      class="rounded-md px-2.5 py-1 font-semibold transition-colors ${state.allocMode === 'category' ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-600 hover:text-slate-900'}">
                      Pensionskategori
                    </button>
                  </div>
                </div>

                <div id="pension-alloc-chart" class="min-h-[235px]"></div>

                <div id="pension-alloc-legend">${renderAllocLegendHtml(allocItems, allocTotal)}</div>
              </div>
            </div>
          `;
        })()}

        <!-- Pensionskonton i full bredd (kompakt flerkolumns-grid) -->
        <div class="rounded-xl border border-slate-200 bg-white p-5 space-y-3">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <div>
              <h2 class="text-sm font-semibold text-slate-900">Pensionskonton (${accounts.length})</h2>
              <p class="text-[11px] text-slate-500">Klicka på ett konto för att filtrera diagram, fördelning och innehavstabell.</p>
            </div>
            ${state.accountFilter ? '<button type="button" id="pension-clear-acc-btn" class="rounded-lg border border-teal-200 bg-teal-50 px-3 py-1 text-xs font-semibold text-teal-800 hover:bg-teal-100">Visa alla konton</button>' : ''}
          </div>
          <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-3">
            ${accounts.map((a) => {
              const selected = String(state.accountFilter) === String(a.id);
              const uNum = Number.parseFloat(a.unrealized_pnl_sek || '0');
              const uCls = uNum >= 0 ? 'text-emerald-600' : 'text-rose-600';
              return `
                <div data-pension-acc-card="${a.id}" class="rounded-xl border p-3.5 transition-colors flex flex-col justify-between ${selected ? 'border-teal-600 bg-teal-50/50 ring-1 ring-teal-600/20' : 'border-slate-200 bg-white hover:bg-slate-50'}">
                  <div class="flex items-start justify-between gap-2 cursor-pointer" data-pension-select-acc="${a.id}">
                    <div class="min-w-0">
                      <div class="flex flex-wrap items-center gap-1.5">
                        <span class="text-sm font-semibold text-slate-900 truncate">${esc(a.display_name)}</span>
                        ${a.account_number_masked ? `<span class="text-xs text-slate-400 tabular-nums">(${esc(a.account_number_masked)})</span>` : ''}
                      </div>
                      <div class="mt-1 flex flex-wrap items-center gap-1.5">
                        <span class="text-[11px] text-slate-500">${esc(a.institution)}</span>
                        ${categoryBadge(a.pension_category)}
                        ${ownerBadge(a)}
                      </div>
                    </div>
                    <span class="text-sm font-bold tabular-nums text-slate-900 whitespace-nowrap">${formatKr(a.total_value_sek, 0)}</span>
                  </div>
                  <div class="mt-2.5 flex flex-wrap items-end justify-between gap-2 border-t border-slate-100 pt-2 text-[11px] text-slate-500 tabular-nums">
                    <div class="min-w-0">
                      ${a.is_securities_account ? `
                        <span>${a.holdings_count} innehav</span>
                        ${Number.parseFloat(a.cash_balance_sek || '0') !== 0 ? `<span> · Likvid ${formatKr(a.cash_balance_sek, 0)}</span>` : ''}
                        ${a.unrealized_pnl_sek !== null ? `<span class="ml-1 font-semibold ${uCls}">${formatSignedKr(a.unrealized_pnl_sek, 0)} (${formatPct(a.unrealized_pnl_pct)})</span>` : ''}
                      ` : `
                        <span>${esc(SUBTYPE_LABELS[a.pension_subtype] || 'Saldobaserad')} · Per ${esc(a.last_updated_date || '—')}</span>
                      `}
                      <div class="mt-0.5 text-[10px] text-slate-400">
                        Avkastn. ${formatPlainPct(a.expected_annual_return_pct || 2.1, 2)} · Uttag: ${a.payout_start_month ? `${esc(a.payout_start_month)} (${esc(formatDurationLabel(a))})` : 'Ej planerat'}
                      </div>
                    </div>
                    ${a.is_owner ? `
                      <div class="flex items-center gap-2.5 shrink-0">
                        <button type="button" data-pension-edit-plan="${a.id}" class="font-semibold text-indigo-700 hover:underline">
                          Inställningar
                        </button>
                        <button type="button" data-pension-update-bal="${a.id}" class="font-semibold text-teal-700 hover:underline">
                          Uppdatera saldo
                        </button>
                      </div>
                    ` : '<span class="text-slate-400">Endast läsning</span>'}
                  </div>
                </div>
              `;
            }).join('')}
          </div>
        </div>

        <!-- Innehavstabell (endast pension) -->
        <div id="pension-holdings-card" class="rounded-xl border border-slate-200 bg-white overflow-hidden transition-opacity">
          ${renderHoldingsCardInner(holdings)}
        </div>
      </div>
    `;
  }

  function renderProjectionTab() {
    if (state.projectionError && !state.projection) {
      return renderErrorBanner(state.projectionError, 'pension-retry-btn');
    }

    const p = state.projection || {};
    const prof = p.profile || {
      birth_month: '',
      monthly_gross_salary_sek: '',
      work_end_month: '',
      ibb_sek: '86600.00',
      estimated_tax_rate_pct: '',
      display_mode: 'REAL',
      inflation_rate_pct: '2.00',
      slr_rate_pct: '2.50',
      target_retirement_age: null,
      resolved_target_retirement_age: 67,
      municipal_tax_rate_pct: '32.40',
      state_tax_threshold_sek: '643100.00',
      pbb_sek: '59600.00',
      can_edit: true,
    };
    const canEditProfile = prof.can_edit !== false;
    const plans = Array.isArray(p.accounts_plan) ? p.accounts_plan : [];
    const unplanned = Array.isArray(p.unplanned_accounts) ? p.unplanned_accounts : [];
    const yearly = Array.isArray(p.yearly_summary) ? p.yearly_summary : [];
    const fromYr = Number(state.projFromYear || p.from_year || new Date().getFullYear());
    const toYr = Number(state.projToYear || p.to_year || (fromYr + 25));
    const hasTaxFree = Boolean(p.has_tax_free_accounts);
    const activeDisplayMode = String(state.projDisplayMode || p.display_mode || prof.display_mode || 'REAL').toUpperCase() === 'NOMINAL' ? 'NOMINAL' : 'REAL';
    const isReal = activeDisplayMode === 'REAL';
    const usesSwTax = Boolean(p.uses_swedish_tax_module);
    const hasFlatTaxRate = prof.estimated_tax_rate_pct !== null && prof.estimated_tax_rate_pct !== undefined && String(prof.estimated_tax_rate_pct) !== '';
    const hasTaxCalc = usesSwTax || hasFlatTaxRate;
    const taxWarnings = Array.isArray(p.tax_warning_years) ? p.tax_warning_years : [];
    const resolvedTargetAge = Number(p.target_retirement_age ?? prof.resolved_target_retirement_age ?? 67);
    const totalContribNum = Number.parseFloat(String(p.total_projected_contributions_sek || '0'));
    const scenarios = Array.isArray(p.scenarios) ? p.scenarios : [];
    const activeScen = p.active_scenario || null;
    const isScenarioActive = Boolean(activeScen && activeScen.id);
    const cmp = p.comparison || null;
    const curKpis = p.summary_kpis || null;

    // Jämförelseväljarens alternativ (exkludera det aktiva scenariot)
    const compareOptions = [];
    if (isScenarioActive) {
      compareOptions.push({ value: 'BASE', label: 'Basplan' });
    }
    scenarios.forEach((sc) => {
      if (!isScenarioActive || Number(sc.id) !== Number(activeScen.id)) {
        compareOptions.push({
          value: String(sc.id),
          label: `${sc.name}${sc.source_type === 'AI_OPTIMIZER' ? ' (AI)' : ''}`,
        });
      }
    });

    const formatDiffBadge = (val, { isMoney = true, invertGood = false, suffix = '' } = {}) => {
      const n = Number.parseFloat(String(val ?? '0'));
      if (!Number.isFinite(n) || Math.abs(n) < 0.005) {
        return `<span class="rounded-full border border-slate-200 bg-slate-50 px-2 py-0.5 text-[10px] font-semibold text-slate-500 tabular-nums">0${esc(suffix)}</span>`;
      }
      const isGood = invertGood ? n < 0 : n > 0;
      const cls = isGood
        ? 'border-emerald-200 bg-emerald-50 text-emerald-800'
        : 'border-rose-200 bg-rose-50 text-rose-800';
      const txt = isMoney
        ? `${formatSignedKr(n, 0)}${suffix}`
        : `${n > 0 ? '+' : '\u2212'}${Math.abs(Math.round(n))}${suffix}`;
      return `<span class="rounded-full border px-2 py-0.5 text-[10px] font-semibold tabular-nums ${cls}">${esc(txt)}</span>`;
    };

    const activeAiRationale = (isScenarioActive && activeScen.ai_rationale && typeof activeScen.ai_rationale === 'object')
      ? activeScen.ai_rationale
      : null;

    const scenarioBarHtml = `
      <div class="rounded-xl border border-slate-200 bg-white p-4 space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <div class="flex flex-wrap items-center gap-1.5 text-xs">
            <span class="font-semibold text-slate-600 mr-1">Uttagsplan:</span>
            <button type="button" data-select-scenario=""
              class="inline-flex items-center gap-1.5 rounded-full border px-3 py-1 font-semibold transition-colors ${!isScenarioActive ? 'border-teal-700 bg-teal-700 text-white shadow-sm' : 'border-slate-200 bg-white text-slate-700 hover:bg-slate-50'}">
              Basplan
            </button>
            ${scenarios.map((sc) => {
              const active = isScenarioActive && Number(activeScen.id) === Number(sc.id);
              const isAi = sc.source_type === 'AI_OPTIMIZER';
              return `
                <button type="button" data-select-scenario="${sc.id}"
                  class="inline-flex items-center gap-1.5 rounded-full border px-3 py-1 font-semibold transition-colors ${active ? 'border-teal-700 bg-teal-700 text-white shadow-sm' : 'border-slate-200 bg-white text-slate-700 hover:bg-slate-50'}">
                  <span class="max-w-[180px] truncate">${esc(sc.name)}</span>
                  ${isAi ? `<span class="rounded px-1 py-0.5 text-[9.5px] font-bold ${active ? 'bg-white/20 text-white' : 'bg-violet-100 text-violet-800'}">AI</span>` : ''}
                </button>
              `;
            }).join('')}
          </div>

          <div class="flex flex-wrap items-center gap-2 text-xs">
            <label class="inline-flex items-center gap-1.5 text-slate-600 font-medium">
              <span>Jämför med</span>
              <select id="proj-compare-select" class="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs font-medium text-slate-800">
                <option value="">Ingen jämförelse</option>
                ${compareOptions.map((opt) => `<option value="${esc(opt.value)}" ${String(state.compareScenarioId) === String(opt.value) ? 'selected' : ''}>${esc(opt.label)}</option>`).join('')}
              </select>
            </label>
            <button type="button" id="proj-new-scenario-btn"
              class="rounded-lg border border-slate-300 bg-white px-3 py-1.5 font-semibold text-slate-700 hover:bg-slate-50">
              + Ny alternativ plan
            </button>
            <button type="button" id="proj-open-optimizer-btn"
              class="inline-flex items-center gap-1.5 rounded-lg bg-violet-700 px-3 py-1.5 font-semibold text-white hover:bg-violet-800 shadow-sm">
              <span aria-hidden="true">✦</span>
              <span>AI-pensionsoptimerare</span>
            </button>
          </div>
        </div>

        <div class="flex flex-wrap items-center justify-between gap-2 text-[11px] text-slate-500">
          <span>Uttagsprognosen visar enbart dina egna pensionskonton (delade fullmaktskonton exkluderas).</span>
          ${isScenarioActive ? `
            <div class="flex flex-wrap items-center gap-2">
              <button type="button" id="proj-rename-scenario-btn" class="font-semibold text-slate-700 hover:text-teal-800 hover:underline">Byt namn</button>
              <button type="button" id="proj-promote-scenario-btn" class="font-semibold text-teal-700 hover:underline">Gör till basplan</button>
              <button type="button" id="proj-delete-scenario-btn" class="font-semibold text-rose-700 hover:underline">Radera</button>
            </div>
          ` : ''}
        </div>

        ${isScenarioActive ? `
          <div class="rounded-lg border border-violet-200 bg-violet-50/60 px-3.5 py-2.5 text-xs text-violet-950 space-y-1.5">
            <div class="flex flex-wrap items-center justify-between gap-2">
              <div>
                <strong>Redigerar alternativ plan: ${esc(activeScen.name)}</strong>
                — ändringar i uttag påverkar inte din Basplan.
                ${activeScen.work_end_month_override ? ` <span class="rounded border border-violet-200 bg-white px-1.5 py-0.5 text-[10px] font-semibold tabular-nums">Sista arbetsmånad: ${esc(activeScen.work_end_month_override)}</span>` : ''}
              </div>
              ${activeScen.source_type === 'AI_OPTIMIZER' ? '<span class="rounded-full border border-violet-300 bg-white px-2 py-0.5 text-[10px] font-semibold text-violet-800">Skapad med AI-optimerare</span>' : ''}
            </div>
            ${(activeScen.description || activeAiRationale?.strategy_summary) ? `
              <p class="text-[11px] text-violet-900/85">${esc(activeScen.description || activeAiRationale.strategy_summary)}</p>
            ` : ''}
            ${Array.isArray(activeAiRationale?.applied_rules) && activeAiRationale.applied_rules.length > 0 ? `
              <div class="flex flex-wrap gap-1 pt-0.5">
                ${activeAiRationale.applied_rules.map((r) => `<span class="rounded-full border border-violet-200 bg-white px-2 py-0.5 text-[10px] text-violet-800">${esc(r)}</span>`).join('')}
              </div>
            ` : ''}
          </div>
        ` : ''}

        ${cmp && curKpis ? `
          <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 pt-1">
            <div class="rounded-lg border border-violet-200 bg-white p-3">
              <div class="flex items-center justify-between gap-1">
                <span class="text-[10.5px] font-medium uppercase tracking-wider text-slate-500">Snitt netto/mån</span>
                ${formatDiffBadge(cmp.diffs?.avg_monthly_net_diff_sek)}
              </div>
              <div class="mt-1 text-base font-bold tabular-nums text-slate-900">${formatKr(curKpis.avg_monthly_net_sek, 0)}</div>
              <div class="text-[10.5px] tabular-nums text-slate-500">vs ${esc(cmp.label)}: ${formatKr(cmp.summary_kpis?.avg_monthly_net_sek, 0)}</div>
            </div>
            <div class="rounded-lg border border-violet-200 bg-white p-3">
              <div class="flex items-center justify-between gap-1">
                <span class="text-[10.5px] font-medium uppercase tracking-wider text-slate-500">Total statlig skatt</span>
                ${formatDiffBadge(cmp.diffs?.total_state_tax_diff_sek, { invertGood: true })}
              </div>
              <div class="mt-1 text-base font-bold tabular-nums text-slate-900">${formatKr(curKpis.total_state_tax_sek, 0)}</div>
              <div class="text-[10.5px] tabular-nums text-slate-500">vs ${esc(cmp.label)}: ${formatKr(cmp.summary_kpis?.total_state_tax_sek, 0)}</div>
            </div>
            <div class="rounded-lg border border-violet-200 bg-white p-3">
              <div class="flex items-center justify-between gap-1">
                <span class="text-[10.5px] font-medium uppercase tracking-wider text-slate-500">År över brytpunkt</span>
                ${formatDiffBadge(cmp.diffs?.years_above_state_tax_diff, { isMoney: false, invertGood: true, suffix: ' år' })}
              </div>
              <div class="mt-1 text-base font-bold tabular-nums text-slate-900">${curKpis.years_above_state_tax_count} år</div>
              <div class="text-[10.5px] tabular-nums text-slate-500">vs ${esc(cmp.label)}: ${cmp.summary_kpis?.years_above_state_tax_count ?? 0} år</div>
            </div>
            <div class="rounded-lg border border-violet-200 bg-white p-3">
              <div class="flex items-center justify-between gap-1">
                <span class="text-[10.5px] font-medium uppercase tracking-wider text-slate-500">Kvarvarande kapital vid slut</span>
                ${formatDiffBadge(cmp.diffs?.ending_remaining_capital_diff_sek)}
              </div>
              <div class="mt-1 text-base font-bold tabular-nums text-slate-900">${formatKr(curKpis.ending_remaining_capital_sek, 0)}</div>
              <div class="text-[10.5px] tabular-nums text-slate-500">vs ${esc(cmp.label)}: ${formatKr(cmp.summary_kpis?.ending_remaining_capital_sek, 0)}</div>
            </div>
          </div>
        ` : ''}
      </div>
    `;

    const firstPositiveYr = yearly.find((y) => Number.parseFloat(y.avg_monthly_total_sek || '0') > 0);
    const peakYr = yearly.reduce((best, cur) => (
      Number.parseFloat(cur.avg_monthly_total_sek || '0') > Number.parseFloat(best?.avg_monthly_total_sek || '0') ? cur : best
    ), null);

    const fmtInputNum = (v, fallback = '') => {
      if (v === null || v === undefined || String(v) === '') return fallback;
      const n = Number.parseFloat(String(v));
      return Number.isFinite(n) ? String(n) : fallback;
    };
    const fmtInputDec = (v, fallback = '') => {
      if (v === null || v === undefined || String(v) === '') return fallback;
      const n = Number.parseFloat(String(v));
      return Number.isFinite(n) ? String(n).replace('.', ',') : fallback;
    };

    const salaryDisplay = fmtInputNum(prof.monthly_gross_salary_sek, '');
    const ibbDisplay = fmtInputNum(prof.ibb_sek, '86600');
    const pbbDisplay = fmtInputNum(prof.pbb_sek, '59600');
    const stateThrDisplay = fmtInputNum(prof.state_tax_threshold_sek, '643100');
    const inflDisplay = fmtInputDec(prof.inflation_rate_pct, '2');
    const slrDisplay = fmtInputDec(prof.slr_rate_pct, '2,5');
    const munTaxDisplay = fmtInputDec(prof.municipal_tax_rate_pct, '32,4');
    const taxDisplay = hasFlatTaxRate ? fmtInputDec(prof.estimated_tax_rate_pct, '') : '';
    const targetAgeDisplay = prof.target_retirement_age !== null && prof.target_retirement_age !== undefined ? String(prof.target_retirement_age) : '';

    let taxWarningBannerHtml = '';
    if (taxWarnings.length > 0) {
      const warnYears = taxWarnings.map((w) => Number(w.year));
      const firstWarnYr = Math.min(...warnYears);
      const lastWarnYr = Math.max(...warnYears);
      const maxStateTaxM = Math.max(...taxWarnings.map((w) => Number.parseFloat(String(w.state_tax_monthly_sek || '0'))));
      const yrSpan = firstWarnYr === lastWarnYr ? `${firstWarnYr}` : `${firstWarnYr}–${lastWarnYr}`;
      taxWarningBannerHtml = `
        <div class="rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-xs text-rose-950 flex flex-wrap items-start gap-2">
          <span class="font-bold text-rose-700" aria-hidden="true">⚠</span>
          <div>
            <strong>Statlig inkomstskatt (+20 %) utlöses ${esc(yrSpan)}</strong>
            (upp till <span class="font-semibold tabular-nums">${formatKr(maxStateTaxM, 0)}/mån</span> i statlig skatt${isReal ? ', realt' : ', nominellt'}).
            Överväg att pausa eller förlänga uttagstiden på ett tjänstepensionskonto eller sänka uttagsgraden på allmän pension.
          </div>
        </div>
      `;
    }

    return `
      <div class="space-y-5">
        ${renderErrorBanner(state.projectionError, 'pension-retry-btn')}

        ${scenarioBarHtml}

        <!-- Kompakt & ihopfällbar profilpanel: Inkomst, Makro & Skatteantaganden -->
        <div class="rounded-xl border border-slate-200 bg-white p-4">
          <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
            <div>
              <h2 class="text-sm font-semibold text-slate-900">Inkomst, Makro &amp; Skatteantaganden</h2>
              <p class="text-[11px] text-slate-500">Styr framtida inbetalningar, riktålder (förhöjt grundavdrag vid ${resolvedTargetAge} år), svensk inkomstskatt (+20 % statlig) och avkastningsskatt.</p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
              <button type="button" id="pension-macro-toggle-btn" aria-expanded="${state.macroExpanded ? 'true' : 'false'}"
                class="rounded-lg border border-slate-200 bg-slate-50 px-2.5 py-1 text-[11px] font-semibold text-slate-700 hover:bg-slate-100">
                ${state.macroExpanded ? 'Dölj makro- & skattedetaljer ▲' : 'Makro- & skattedetaljer ▼'}
              </button>
              ${!canEditProfile ? '<span class="rounded-full border border-indigo-200 bg-indigo-50 px-2.5 py-0.5 text-[11px] font-semibold text-indigo-800">Endast läsning (delad profil)</span>' : ''}
            </div>
          </div>
          <form id="pension-profile-form" class="space-y-3 text-xs">
            <input type="hidden" name="display_mode" value="${esc(activeDisplayMode)}">
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-6 gap-3 items-end">
              <div>
                <label class="block font-medium text-slate-600">Födelsemånad</label>
                <input type="month" name="birth_month" value="${esc(prof.birth_month || '')}" ${!canEditProfile ? 'disabled' : ''}
                  class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs tabular-nums text-slate-900 disabled:bg-slate-100 disabled:text-slate-500">
              </div>
              <div>
                <label class="block font-medium text-slate-600">Riktålder (auto/egen)</label>
                <input type="number" name="target_retirement_age" min="60" max="75" value="${esc(targetAgeDisplay)}" placeholder="Auto (${resolvedTargetAge} år)" ${!canEditProfile ? 'disabled' : ''}
                  class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-right text-xs tabular-nums text-slate-900 disabled:bg-slate-100 disabled:text-slate-500">
              </div>
              <div>
                <label class="block font-medium text-slate-600">Bruttolön/mån (kr)</label>
                <input type="text" inputmode="decimal" name="monthly_gross_salary_sek" value="${esc(salaryDisplay)}" placeholder="t.ex. 55000" ${!canEditProfile ? 'disabled' : ''}
                  class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-right text-xs tabular-nums text-slate-900 disabled:bg-slate-100 disabled:text-slate-500">
              </div>
              <div>
                <label class="block font-medium text-slate-600">Sista arbetsmånad</label>
                <input type="month" name="work_end_month" value="${esc(prof.work_end_month || '')}" ${!canEditProfile ? 'disabled' : ''}
                  class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs tabular-nums text-slate-900 disabled:bg-slate-100 disabled:text-slate-500">
              </div>
              <div>
                <label class="block font-medium text-slate-600">Kommunalskatt (%)</label>
                <input type="text" inputmode="decimal" name="municipal_tax_rate_pct" value="${esc(munTaxDisplay)}" placeholder="32,4" ${!canEditProfile ? 'disabled' : ''}
                  class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-right text-xs tabular-nums text-slate-900 disabled:bg-slate-100 disabled:text-slate-500">
              </div>
              <div>
                ${canEditProfile ? `
                  <button type="submit" id="pension-profile-save-btn" ${state.profileSaving ? 'disabled' : ''}
                    class="w-full rounded-lg bg-teal-700 px-3 py-2 text-xs font-semibold text-white hover:bg-teal-800 disabled:opacity-50">
                    ${state.profileSaving ? 'Sparar…' : 'Spara antaganden'}
                  </button>
                ` : '<div class="py-2 text-center text-[11px] text-slate-400">Endast ägaren ändrar</div>'}
              </div>
            </div>

            <div id="pension-macro-panel" class="${state.macroExpanded ? '' : 'hidden'} rounded-lg border border-slate-200 bg-slate-50/70 p-3 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-6 gap-3 items-end">
              <div>
                <label class="block font-medium text-slate-600">Inflation (%)</label>
                <input type="text" inputmode="decimal" name="inflation_rate_pct" value="${esc(inflDisplay)}" placeholder="2,0" ${!canEditProfile ? 'disabled' : ''}
                  class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-right text-xs tabular-nums text-slate-900 disabled:bg-slate-100">
              </div>
              <div>
                <label class="block font-medium text-slate-600">Statslåneränta SLR (%)</label>
                <input type="text" inputmode="decimal" name="slr_rate_pct" value="${esc(slrDisplay)}" placeholder="2,5" ${!canEditProfile ? 'disabled' : ''}
                  class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-right text-xs tabular-nums text-slate-900 disabled:bg-slate-100">
              </div>
              <div>
                <label class="block font-medium text-slate-600">Skiktgräns statlig (kr/år)</label>
                <input type="text" inputmode="decimal" name="state_tax_threshold_sek" value="${esc(stateThrDisplay)}" placeholder="643100" ${!canEditProfile ? 'disabled' : ''}
                  class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-right text-xs tabular-nums text-slate-900 disabled:bg-slate-100">
              </div>
              <div>
                <label class="block font-medium text-slate-600">IBB (kr)</label>
                <input type="text" inputmode="decimal" name="ibb_sek" value="${esc(ibbDisplay)}" placeholder="86600" ${!canEditProfile ? 'disabled' : ''}
                  class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-right text-xs tabular-nums text-slate-900 disabled:bg-slate-100">
              </div>
              <div>
                <label class="block font-medium text-slate-600">PBB (kr)</label>
                <input type="text" inputmode="decimal" name="pbb_sek" value="${esc(pbbDisplay)}" placeholder="59600" ${!canEditProfile ? 'disabled' : ''}
                  class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-right text-xs tabular-nums text-slate-900 disabled:bg-slate-100">
              </div>
              <div>
                <label class="block font-medium text-slate-600" title="Lämna tomt för att använda den svenska skattemodulen med grundavdrag och statlig skatt">Platt skatt-override (%)</label>
                <input type="text" inputmode="decimal" name="estimated_tax_rate_pct" value="${esc(taxDisplay)}" placeholder="Auto (sv. skatt)" ${!canEditProfile ? 'disabled' : ''}
                  class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-right text-xs tabular-nums text-slate-900 disabled:bg-slate-100">
              </div>
            </div>
          </form>
          <p class="mt-2 text-[11px] text-slate-500">
            Simuleringen räknar internt nominellt med bruttoavkastning, avgifter, årlig avkastningsskatt (15 % × max(SLR, 0,5 %)) och ev. arvsvinst — och deflaterar tillbaka till dagens värde i <em>Realt</em>-läget.
            ${hasFlatTaxRate ? ` <strong>Manuell platt skatt (${formatPlainPct(prof.estimated_tax_rate_pct, 1)})</strong> är aktiv.` : ''}
          </p>
        </div>

        ${unplanned.length > 0 ? `
          <div class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs text-amber-950">
            <strong>${unplanned.length} konto(n) saknar uttagsstart</strong> och ingår därför inte i diagrammet ännu:
            ${unplanned.map((u) => esc(u.display_name)).join(', ')}. Klicka på <em>Ändra uttag</em> i tabellen nedan för att lägga till startmånad.
          </div>
        ` : ''}

        <!-- Kontrollrad -->
        <div class="rounded-xl border border-slate-200 bg-white p-4 flex flex-wrap items-center justify-between gap-3">
          <div class="flex flex-wrap items-center gap-2 text-xs">
            <label class="inline-flex items-center gap-1.5 text-slate-600 font-medium">
              Från år
              <input type="number" id="proj-from-year" min="1990" max="2120" value="${fromYr}"
                class="w-20 rounded-lg border border-slate-300 px-2 py-1.5 text-xs tabular-nums text-slate-900">
            </label>
            <label class="inline-flex items-center gap-1.5 text-slate-600 font-medium">
              Till år
              <input type="number" id="proj-to-year" min="1990" max="2130" value="${toYr}"
                class="w-20 rounded-lg border border-slate-300 px-2 py-1.5 text-xs tabular-nums text-slate-900">
            </label>
            <button type="button" id="proj-apply-range-btn" class="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50">
              Visa
            </button>
            <div class="flex flex-wrap items-center gap-1 pl-1">
              ${[[5, '5 år'], [10, '10 år'], [20, '20 år'], [25, '25 år / till 90']].map(([span, lbl]) => {
                const isActive = String(state.activeWindowPreset) === String(span);
                return `
                  <button type="button" data-proj-preset="${span}" aria-pressed="${isActive ? 'true' : 'false'}"
                    class="rounded-full border px-2.5 py-1 text-[11px] font-semibold transition-colors ${
                      isActive
                        ? 'border-teal-700 bg-teal-700 text-white shadow-sm'
                        : 'border-slate-200 bg-slate-50 text-slate-700 hover:border-teal-500 hover:bg-teal-50 hover:text-teal-800'
                    }">
                    ${lbl}
                  </button>
                `;
              }).join('')}
            </div>
          </div>

          <div class="flex flex-wrap items-center gap-2">
            <div class="inline-flex rounded-lg border border-slate-200 bg-slate-50 p-0.5 text-xs" role="group" aria-label="Penningvärde">
              <button type="button" data-proj-display="REAL"
                class="rounded-md px-2.5 py-1 font-semibold transition-colors ${isReal ? 'bg-teal-700 text-white shadow-sm' : 'text-slate-600 hover:text-slate-900'}">
                Realt (dagens värde)
              </button>
              <button type="button" data-proj-display="NOMINAL"
                class="rounded-md px-2.5 py-1 font-semibold transition-colors ${!isReal ? 'bg-teal-700 text-white shadow-sm' : 'text-slate-600 hover:text-slate-900'}">
                Nominellt
              </button>
            </div>
            <div class="inline-flex rounded-lg border border-slate-200 bg-slate-50 p-0.5 text-xs" role="group" aria-label="Brutto eller netto">
              <button type="button" data-proj-value-mode="gross"
                class="rounded-md px-2.5 py-1 font-semibold transition-colors ${state.projValueMode === 'gross' ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-600 hover:text-slate-900'}">
                Brutto (före skatt)
              </button>
              <button type="button" data-proj-value-mode="net"
                class="rounded-md px-2.5 py-1 font-semibold transition-colors ${state.projValueMode === 'net' ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-600 hover:text-slate-900'}">
                Netto (efter skatt)
              </button>
            </div>
            <div class="inline-flex rounded-lg border border-slate-200 bg-slate-50 p-0.5 text-xs" role="group" aria-label="Tidsupplösning">
              <button type="button" data-proj-mode="monthly"
                class="rounded-md px-2.5 py-1 font-semibold transition-colors ${state.projViewMode === 'monthly' ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-600 hover:text-slate-900'}">
                Månadsvis
              </button>
              <button type="button" data-proj-mode="yearly_avg"
                class="rounded-md px-2.5 py-1 font-semibold transition-colors ${state.projViewMode === 'yearly_avg' ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-600 hover:text-slate-900'}">
                Årssnitt/mån
              </button>
            </div>
          </div>
        </div>

        <!-- Nyckeltal -->
        <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
          <div class="rounded-xl border border-slate-200 bg-white p-4">
            <div class="text-[11px] font-medium uppercase tracking-wider text-slate-500">Första uttagsår</div>
            <div class="mt-1 text-xl font-bold tabular-nums text-slate-900">${firstPositiveYr ? `${firstPositiveYr.year}${firstPositiveYr.age_at_year_end !== null && firstPositiveYr.age_at_year_end !== undefined ? ` (${firstPositiveYr.age_at_year_end} år)` : ''}` : '—'}</div>
            <div class="text-[11px] tabular-nums text-slate-500">
              ${firstPositiveYr ? `Brutto ${formatKr(firstPositiveYr.avg_monthly_total_sek, 0)}/mån${hasTaxCalc && firstPositiveYr.avg_monthly_estimated_net_sek !== null ? ` · netto ${formatKr(firstPositiveYr.avg_monthly_estimated_net_sek, 0)}` : ''}` : 'Ange uttagsstart på ett konto'}
            </div>
          </div>
          <div class="rounded-xl border border-slate-200 bg-white p-4">
            <div class="text-[11px] font-medium uppercase tracking-wider text-slate-500">Högsta prognos / mån</div>
            <div class="mt-1 text-xl font-bold tabular-nums text-teal-800">${peakYr ? formatKr(state.projValueMode === 'net' && peakYr.avg_monthly_estimated_net_sek !== null ? peakYr.avg_monthly_estimated_net_sek : peakYr.avg_monthly_total_sek, 0) : '0 kr'}</div>
            <div class="text-[11px] tabular-nums text-slate-500">
              ${peakYr ? `År ${peakYr.year} (${isReal ? 'realt' : 'nominellt'})${hasTaxCalc && peakYr.avg_monthly_estimated_net_sek !== null ? ` · netto ${formatKr(peakYr.avg_monthly_estimated_net_sek, 0)}/mån` : ''}` : '—'}
            </div>
          </div>
          <div class="rounded-xl border border-slate-200 bg-white p-4">
            <div class="text-[11px] font-medium uppercase tracking-wider text-slate-500">Framtida inbetalningar</div>
            <div class="mt-1 text-xl font-bold tabular-nums text-emerald-700">${totalContribNum > 0 ? `+${formatKr(totalContribNum, 0)}` : '0 kr'}</div>
            <div class="text-[11px] text-slate-500">${totalContribNum > 0 ? `Före avkastning (${isReal ? 'realt' : 'nominellt'}, bcmath)` : 'Fribrev / ej angivet på konton'}</div>
          </div>
        </div>

        ${taxWarningBannerHtml}

        <!-- Stackat diagram -->
        <div id="pension-payout-card" class="rounded-xl border border-slate-200 bg-white p-5 transition-opacity">
          <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
            <div>
              <h2 class="text-sm font-semibold text-slate-900">
                Planerad månatlig pensionsutbetalning — ${state.projValueMode === 'net' ? 'Netto (efter skatt)' : (hasTaxFree ? 'Brutto (skattepliktig & skattefri)' : 'Brutto (före skatt)')} · ${isReal ? 'Realt' : 'Nominellt'}
              </h2>
              <p class="text-[11px] text-slate-500">
                ${state.projValueMode === 'net' ? `
                  <span class="inline-block h-2 w-2 rounded-sm mr-1" style="background:#0F766E;"></span>Netto skattepliktig pension
                  ${hasTaxFree ? ' · <span class="inline-block h-2 w-2 rounded-sm mx-1" style="background:#10B981;"></span>Skattefritt uttag' : ''}
                ` : `
                  <span class="inline-block h-2 w-2 rounded-sm mr-1" style="background:#2563EB;"></span>Allmän pension ·
                  <span class="inline-block h-2 w-2 rounded-sm mx-1" style="background:#0F766E;"></span>Tjänstepension ·
                  <span class="inline-block h-2 w-2 rounded-sm mx-1" style="background:#D97706;"></span>${hasTaxFree ? 'Privat (skattepliktig)' : 'Privat pension'}
                  ${hasTaxFree ? ' · <span class="inline-block h-2 w-2 rounded-sm mx-1" style="background:#10B981;"></span>Skattefritt uttag' : ''}
                `}
                ${cmp ? ` · <span class="inline-block h-0.5 w-3 align-middle mx-1 border-t-2 border-dashed border-violet-600"></span>Jämförelse: ${esc(cmp.label)} (netto)` : ''}
              </p>
            </div>
            <span id="pension-projection-status" class="${state.projectionLoading ? '' : 'hidden'} text-xs text-slate-400">Räknar om…</span>
          </div>
          <div id="pension-payout-chart" class="min-h-[340px]"></div>
        </div>

        <!-- Kompakt uttagsplan-tabell -->
        <div class="rounded-xl border border-slate-200 bg-white overflow-hidden">
          <div class="border-b border-slate-200 bg-slate-50/70 px-5 py-3">
            <h2 class="text-sm font-semibold text-slate-900">Uttagsplan per pensionskonto (${plans.length})</h2>
            <p class="text-[11px] text-slate-500">Testa olika uttagsstarter, längd (Livet ut eller t.ex. 5/10/20 år), inbetalningar, skattefritt uttag, avkastning eller delningstal — diagrammet uppdateras direkt.</p>
          </div>
          <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-slate-200 text-xs">
              <thead class="bg-slate-50 text-[11px] font-medium uppercase tracking-wider text-slate-500">
                <tr>
                  <th class="px-4 py-2.5 text-left">Konto</th>
                  <th class="px-3 py-2.5 text-left">Kategori / Typ</th>
                  <th class="px-3 py-2.5 text-right">Kapital idag</th>
                  <th class="px-3 py-2.5 text-left">Framtida inbet.</th>
                  <th class="px-3 py-2.5 text-right">Kapital vid start</th>
                  <th class="px-3 py-2.5 text-right">Avkastn./år</th>
                  <th class="px-3 py-2.5 text-left">Uttagsstart</th>
                  <th class="px-3 py-2.5 text-left">Längd</th>
                  <th class="px-3 py-2.5 text-right cursor-help underline decoration-dotted decoration-slate-300 underline-offset-2" title="Livsvarigt delningstal. Fond/Trad./Premiepension använder rent livslängdsdelningstal (standard 22,00) + månatlig uppräkning utan dubbelräkning. Inkomstpension använder Pensionsmyndighetens delningstal inkl. 1,60 % förskottsränta (~17,71 vid 65 år).">Delningstal</th>
                  <th class="px-3 py-2.5 text-right">Prognos / mån</th>
                  <th class="px-4 py-2.5 text-right">Åtgärd</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-slate-100 bg-white">
                ${plans.length === 0 ? `
                  <tr><td colspan="11" class="px-4 py-8 text-center text-slate-400">Inga pensionskonton att planera ännu.</td></tr>
                ` : plans.map((pl) => {
                  const startCap = pl.projected_start_capital_sek ?? pl.projected_capital_at_start_sek;
                  const hasStartCap = startCap !== null && startCap !== undefined && Number.parseFloat(String(startCap)) > 0;
                  const hasPosRet = Number.parseFloat(String(pl.expected_annual_return_pct || '0')) > 0;
                  return `
                  <tr class="hover:bg-slate-50/60">
                    <td class="px-4 py-2.5">
                      <div class="flex flex-wrap items-center gap-1.5">
                        <span class="font-semibold text-slate-900">${esc(pl.display_name)}</span>
                        ${pl.is_tax_free_payout ? '<span class="rounded-full border border-emerald-200 bg-emerald-50 px-2 py-0.5 text-[10px] font-semibold text-emerald-800">Skattefri</span>' : ''}
                      </div>
                      <div class="text-[11px] text-slate-400">${esc(pl.institution)}${pl.account_number_masked ? ` · ${esc(pl.account_number_masked)}` : ''}</div>
                      ${pl.rationale ? `<div class="mt-0.5 text-[10.5px] text-violet-700">${esc(pl.rationale)}</div>` : ''}
                    </td>
                    <td class="px-3 py-2.5">
                      ${categoryBadge(pl.pension_category)}
                      <div class="mt-0.5 text-[10px] text-slate-500">${esc(SUBTYPE_LABELS[pl.pension_subtype] || pl.pension_subtype)}</div>
                    </td>
                    <td class="px-3 py-2.5 text-right tabular-nums text-slate-700">${formatKr(pl.current_value_sek, 0)}</td>
                    <td class="px-3 py-2.5 text-[11px]">${formatContributionSummary(pl)}</td>
                    <td class="px-3 py-2.5 text-right tabular-nums font-medium text-slate-800">${hasStartCap ? formatKr(startCap, 0) : '—'}</td>
                    <td class="px-3 py-2.5 text-right tabular-nums text-slate-700">${formatPlainPct(pl.expected_annual_return_pct, 2)}</td>
                    <td class="px-3 py-2.5 tabular-nums text-slate-800">${renderPayoutStartCell(pl)}</td>
                    <td class="px-3 py-2.5 text-slate-700">${esc(formatDurationLabel(pl))}${pl.payout_end_month ? `<div class="text-[10px] text-slate-400 tabular-nums">t.o.m. ${esc(pl.payout_end_month)}</div>` : ''}${formatPayoutEventsBadges(pl)}</td>
                    <td class="px-3 py-2.5 text-right tabular-nums text-slate-600">${pl.effective_divisor ? esc(String(pl.effective_divisor).replace('.', ',')) : '—'}</td>
                    <td class="px-3 py-2.5 text-right font-semibold tabular-nums text-teal-800">
                      ${pl.estimated_monthly_payout_sek !== null ? `${formatKr(pl.estimated_monthly_payout_sek, 0)}${hasPosRet ? '<div class="text-[10px] font-normal text-slate-400">vid start</div>' : ''}` : '—'}
                    </td>
                    <td class="px-4 py-2.5 text-right">
                      ${pl.is_owner ? `
                        <button type="button" data-pension-edit-plan="${pl.account_id}"
                          class="rounded-lg border border-teal-200 bg-teal-50 px-2.5 py-1 text-[11px] font-semibold text-teal-800 hover:bg-teal-100">
                          Ändra uttag
                        </button>
                      ` : '<span class="text-[11px] text-slate-400">Endast läsning</span>'}
                    </td>
                  </tr>
                `;
                }).join('')}
              </tbody>
            </table>
          </div>
        </div>

        <!-- Årssummeringstabell -->
        <div class="rounded-xl border border-slate-200 bg-white overflow-hidden">
          <div class="border-b border-slate-200 bg-slate-50/70 px-5 py-3">
            <h2 class="text-sm font-semibold text-slate-900">Årssummering (${fromYr}–${toYr}) — ${isReal ? 'Realt (dagens värde)' : 'Nominellt'}</h2>
            <p class="text-[11px] text-slate-500">
              Genomsnittlig månadsutbetalning (brutto &amp; netto)${usesSwTax ? ` med svensk skattemodul (${formatPlainPct(prof.municipal_tax_rate_pct, 1)} kommunal + 20 % statlig över brytpunkt, förhöjt grundavdrag fr.o.m. ${resolvedTargetAge} år)` : (hasFlatTaxRate ? ` med platt override (${formatPlainPct(prof.estimated_tax_rate_pct, 1)})` : '')} samt kvarvarande kapital vid årsskifte.
            </p>
          </div>
          <div class="overflow-x-auto max-h-96 overflow-y-auto">
            <table class="min-w-full divide-y divide-slate-200 text-xs">
              <thead class="bg-slate-50 text-[11px] font-medium uppercase tracking-wider text-slate-500 sticky top-0">
                <tr>
                  <th class="px-4 py-2.5 text-left">År (ålder)</th>
                  <th class="px-3 py-2.5 text-right" style="color:#2563EB;">Allmän / mån</th>
                  <th class="px-3 py-2.5 text-right" style="color:#0F766E;">Tjänstep. / mån</th>
                  <th class="px-3 py-2.5 text-right" style="color:#D97706;">Privat / mån</th>
                  <th class="px-3 py-2.5 text-right" style="color:#059669;">Skattefritt / mån</th>
                  <th class="px-3 py-2.5 text-right">Totalt brutto / mån</th>
                  ${hasTaxCalc ? '<th class="px-3 py-2.5 text-right text-rose-800">Skatt / mån</th>' : ''}
                  ${hasTaxCalc ? '<th class="px-3 py-2.5 text-right text-emerald-800">Netto / mån</th>' : ''}
                  <th class="px-4 py-2.5 text-right">Kvarvarande kapital</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-slate-100 bg-white tabular-nums">
                ${yearly.map((y) => {
                  const tfVal = Number.parseFloat(String(y.avg_monthly_tax_free_payout_sek || '0'));
                  const taxVal = y.estimated_tax_monthly_sek ?? y.avg_monthly_estimated_tax_sek;
                  const netVal = y.estimated_net_monthly_sek ?? y.avg_monthly_estimated_net_sek;
                  const isState = Boolean(y.is_above_state_tax_threshold);
                  const isEnh = Boolean(y.has_enhanced_basic_deduction);
                  const ageTxt = (y.age_at_year_end !== null && y.age_at_year_end !== undefined) ? ` (${y.age_at_year_end} år)` : '';
                  const effPct = (y.effective_tax_rate_pct !== null && y.effective_tax_rate_pct !== undefined) ? ` (${formatPlainPct(y.effective_tax_rate_pct, 1)})` : '';
                  return `
                  <tr class="hover:bg-slate-50/60">
                    <td class="px-4 py-2 font-semibold text-slate-900 whitespace-nowrap">
                      ${y.year}<span class="font-normal text-slate-400">${esc(ageTxt)}</span>
                      ${isEnh ? '<span class="ml-1 inline-flex items-center rounded-full border border-emerald-200 bg-emerald-50 px-1.5 py-0.5 text-[9.5px] font-semibold text-emerald-800" title="Förhöjt grundavdrag gäller fr.o.m. detta år">Förhöjt GA</span>' : ''}
                    </td>
                    <td class="px-3 py-2 text-right text-slate-700">${formatKr(y.avg_monthly_public_sek, 0)}</td>
                    <td class="px-3 py-2 text-right text-slate-700">${formatKr(y.avg_monthly_occupational_sek, 0)}</td>
                    <td class="px-3 py-2 text-right text-slate-700">${formatKr(y.avg_monthly_private_taxable_sek ?? y.avg_monthly_private_sek, 0)}</td>
                    <td class="px-3 py-2 text-right ${tfVal > 0 ? 'font-semibold text-emerald-700' : 'text-slate-400'}">${formatKr(tfVal, 0)}</td>
                    <td class="px-3 py-2 text-right font-semibold text-slate-900">${formatKr(y.avg_monthly_total_sek, 0)}</td>
                    ${hasTaxCalc ? `
                      <td class="px-3 py-2 text-right">
                        <div class="font-medium text-rose-700">${taxVal !== null && taxVal !== undefined ? `\u2212${formatKr(taxVal, 0)}` : '—'}</div>
                        <div class="text-[10px] text-slate-400">${esc(effPct.trim())}${isState ? ' <span class="rounded bg-rose-100 px-1 py-0.5 font-semibold text-rose-800">+20 % statlig</span>' : ''}</div>
                      </td>
                    ` : ''}
                    ${hasTaxCalc ? `<td class="px-3 py-2 text-right font-semibold text-emerald-800">${netVal !== null && netVal !== undefined ? formatKr(netVal, 0) : '—'}</td>` : ''}
                    <td class="px-4 py-2 text-right font-medium text-slate-800">${formatKr(y.remaining_capital_year_end_sek ?? 0, 0)}</td>
                  </tr>
                `;
                }).join('')}
              </tbody>
            </table>
          </div>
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
          <strong>Integritet &amp; fullmakter (READ_ONLY):</strong> Alla pensionskonton är helt privata som standard. Du väljer själv vilka familjemedlemmar som ska få läsbehörighet till dina konton. En fullmakt ger aldrig rätt att ändra konton, transaktioner, uttagsplaner eller saldon.
        </div>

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

  function renderPlanModal() {
    const m = state.planModal;
    if (!m || !m.account) return '';
    const d = m.draft;
    const isFixed = d.payout_duration_type === 'FIXED_YEARS';
    const isDefBen = d.pension_subtype === 'DEFINED_BENEFIT';
    const isTrad = d.pension_subtype === 'TRADITIONAL';
    const isPublic = d.pension_category === 'PUBLIC';
    const cSel = d.contribution_select || contribSelectValueFromPlan(d.contribution_mode, d.contribution_salary_pct);
    const showPct = cSel === 'SALARY_PCT' || cSel === 'ITPK_PRESET';
    const showMonthly = cSel === 'FIXED_MONTHLY';
    const showTarget = cSel === 'DEFINED_BENEFIT_TARGET';
    const showEndMonth = cSel !== 'NONE';
    const autoEndHint = d.auto_contribution_end_month ? `Auto: ${d.auto_contribution_end_month}` : 'Auto från profil';
    const capFeeDisplay = String(d.capital_fee_pct ?? '0.000').replace('.', ',');
    const fixFeeDisplay = String(d.fixed_annual_fee_sek ?? '0.00').replace('.', ',');
    const fcRateDisplay = d.forecast_rate_pct !== null && d.forecast_rate_pct !== undefined && String(d.forecast_rate_pct) !== ''
      ? String(d.forecast_rate_pct).replace('.', ',')
      : '';
    const guarDisplay = d.guaranteed_monthly_sek !== null && d.guaranteed_monthly_sek !== undefined && String(d.guaranteed_monthly_sek) !== ''
      ? String(d.guaranteed_monthly_sek).replace('.', ',')
      : '';
    const eventsList = Array.isArray(d.payout_events) ? d.payout_events : [];

    return `
      <div class="fixed inset-0 z-50 flex items-center justify-center drawer-backdrop p-4 overflow-y-auto">
        <div class="w-full max-w-2xl rounded-xl border border-slate-200 bg-white p-6 shadow-xl my-6 max-h-[92vh] overflow-y-auto">
          <div class="flex items-center justify-between">
            <h3 class="text-base font-semibold text-slate-900">Uttags- &amp; avkastningsplan</h3>
            <button type="button" data-close-pension-modals class="rounded p-1 text-slate-400 hover:bg-slate-100">✕</button>
          </div>
          <p class="mt-1 text-xs text-slate-500">${esc(m.account.display_name)} (${esc(m.account.institution)})</p>
          ${m.scenarioName ? `
            <div class="mt-2 rounded-lg border border-violet-200 bg-violet-50 px-3 py-2 text-[11px] text-violet-950">
              <strong>Alternativ plan: ${esc(m.scenarioName)}</strong> — uttagsstart, längd, delningstal, pauser/förlängningar och deluttagsschema sparas enbart i denna plan. Kontots grunddata (avkastning, avgifter, skydd, skattefri, inbetalning) delas med Basplanen.
            </div>
          ` : ''}
          ${m.rationale ? `
            <div class="mt-2 rounded-lg border border-indigo-200 bg-indigo-50/60 px-3 py-1.5 text-[11px] text-indigo-900">
              <strong>AI-motivering:</strong> ${esc(m.rationale)}
            </div>
          ` : ''}

          <form id="pension-plan-form" class="mt-4 space-y-4 text-xs">
            <!-- Avsnitt 1: Avkastning, avgifter & skydd -->
            <div class="rounded-lg border border-slate-200 bg-slate-50/60 p-3.5 space-y-3">
              <div class="text-[11px] font-semibold uppercase tracking-wider text-slate-600">1. Avkastning, avgifter &amp; skydd</div>
              <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                  <label class="block font-medium text-slate-600">Kategori</label>
                  <select name="pension_category" id="plan-category-select" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2.5 py-2 text-sm">
                    <option value="PUBLIC" ${isPublic ? 'selected' : ''}>Allmän pension</option>
                    <option value="OCCUPATIONAL" ${d.pension_category === 'OCCUPATIONAL' ? 'selected' : ''}>Tjänstepension</option>
                    <option value="PRIVATE" ${d.pension_category === 'PRIVATE' ? 'selected' : ''}>Privat pension</option>
                  </select>
                </div>
                <div>
                  <label class="block font-medium text-slate-600">Typ</label>
                  <select name="pension_subtype" id="plan-subtype-select" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2.5 py-2 text-sm">
                    <option value="INCOME_PENSION" ${d.pension_subtype === 'INCOME_PENSION' ? 'selected' : ''}>Inkomstpension</option>
                    <option value="PREMIUM_PENSION" ${d.pension_subtype === 'PREMIUM_PENSION' ? 'selected' : ''}>Premiepension</option>
                    <option value="DEFINED_BENEFIT" ${d.pension_subtype === 'DEFINED_BENEFIT' ? 'selected' : ''}>Förmånsbestämd</option>
                    <option value="TRADITIONAL" ${isTrad ? 'selected' : ''}>Traditionell</option>
                    <option value="FUND" ${d.pension_subtype === 'FUND' ? 'selected' : ''}>Fond</option>
                    <option value="DEPOT" ${d.pension_subtype === 'DEPOT' ? 'selected' : ''}>Depå</option>
                  </select>
                </div>
              </div>

              <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                <div>
                  <label class="block font-medium text-slate-600">Bruttoavkastning / återbäring (%)</label>
                  <input type="text" inputmode="decimal" name="expected_annual_return_pct" value="${esc(d.expected_annual_return_pct)}" required
                    class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-right text-sm tabular-nums">
                </div>
                <div>
                  <label class="block font-medium text-slate-600">Kapitalavgift (%/år)</label>
                  <input type="text" inputmode="decimal" name="capital_fee_pct" value="${esc(capFeeDisplay)}" placeholder="t.ex. 0,40"
                    class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-right text-sm tabular-nums">
                </div>
                <div>
                  <label class="block font-medium text-slate-600">Fast årsavgift (kr/år)</label>
                  <input type="text" inputmode="decimal" name="fixed_annual_fee_sek" value="${esc(fixFeeDisplay)}" placeholder="0"
                    class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-right text-sm tabular-nums">
                </div>
              </div>

              <div id="plan-trad-section" class="${isTrad ? '' : 'hidden'} grid grid-cols-1 sm:grid-cols-2 gap-3 rounded-lg border border-indigo-200 bg-indigo-50/50 p-2.5">
                <div>
                  <label class="block font-medium text-indigo-900">Prognosränta (%, trad.)</label>
                  <input type="text" inputmode="decimal" name="forecast_rate_pct" value="${esc(fcRateDisplay)}" placeholder="t.ex. 2,00"
                    class="mt-1 w-full rounded-lg border border-indigo-200 bg-white px-2.5 py-1.5 text-right text-sm tabular-nums">
                </div>
                <div>
                  <label class="block font-medium text-indigo-900">Garanterat månadsbelopp (kr, valfritt)</label>
                  <input type="text" inputmode="decimal" name="guaranteed_monthly_sek" value="${esc(guarDisplay)}" placeholder="Golv"
                    class="mt-1 w-full rounded-lg border border-indigo-200 bg-white px-2.5 py-1.5 text-right text-sm tabular-nums">
                </div>
              </div>

              <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                <label class="flex items-start gap-2 rounded-lg border border-slate-200 bg-white px-3 py-2 cursor-pointer">
                  <input type="checkbox" name="has_repayment_protection" value="1" ${d.has_repayment_protection !== false ? 'checked' : ''}
                    class="mt-0.5 h-4 w-4 rounded border-slate-300 text-teal-700 focus:ring-teal-600">
                  <span class="text-[11px] text-slate-700">
                    <strong>Återbetalningsskydd</strong><br>
                    Avbockad lägger på åldersbaserad arvsvinst.
                  </span>
                </label>
                <label class="flex items-start gap-2 rounded-lg border border-emerald-200 bg-emerald-50/60 px-3 py-2 cursor-pointer">
                  <input type="checkbox" name="is_tax_free_payout" value="1" ${d.is_tax_free_payout ? 'checked' : ''}
                    class="mt-0.5 h-4 w-4 rounded border-emerald-300 text-emerald-700 focus:ring-emerald-600">
                  <span class="text-[11px] text-emerald-950">
                    <strong>Skattefritt uttag</strong><br>
                    Redan skattade medel (t.ex. ISK/KF).
                  </span>
                </label>
              </div>
            </div>

            <!-- Avsnitt 2: Framtida inbetalningar -->
            <div class="rounded-lg border border-slate-200 bg-slate-50/60 p-3.5 space-y-3">
              <div class="text-[11px] font-semibold uppercase tracking-wider text-slate-600">2. Framtida inbetalningar</div>
              <div>
                <select name="contribution_select" id="plan-contrib-mode" class="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-2 text-sm">
                  <option value="NONE" ${cSel === 'NONE' ? 'selected' : ''}>Inga fler inbetalningar (Fribrev)</option>
                  <option value="PUBLIC_INCOME" ${cSel === 'PUBLIC_INCOME' ? 'selected' : ''}>Allmän inkomstpension (16 % av PGI upp till 7,5 IBB)</option>
                  <option value="PUBLIC_PPM" ${cSel === 'PUBLIC_PPM' ? 'selected' : ''}>Premiepension (2,5 % av PGI upp till 7,5 IBB)</option>
                  <option value="ITPK_PRESET" ${cSel === 'ITPK_PRESET' ? 'selected' : ''}>ITPK (2 % av bruttolön)</option>
                  <option value="ITP1" ${cSel === 'ITP1' ? 'selected' : ''}>ITP1 (4,5 % / 30 % av bruttolön)</option>
                  <option value="SALARY_PCT" ${cSel === 'SALARY_PCT' ? 'selected' : ''}>Egen procentsats av bruttolön (%)</option>
                  <option value="FIXED_MONTHLY" ${cSel === 'FIXED_MONTHLY' ? 'selected' : ''}>Fast månadsbelopp (kr/mån)</option>
                  <option value="DEFINED_BENEFIT_TARGET" ${cSel === 'DEFINED_BENEFIT_TARGET' ? 'selected' : ''}>Förmånsbestämt slutmål (kr/mån vid 65)</option>
                </select>
              </div>

              <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div id="plan-contrib-pct-wrap" class="${showPct ? '' : 'hidden'}">
                  <label class="block font-medium text-slate-600">Procentsats av bruttolön (%)</label>
                  <input type="text" inputmode="decimal" name="contribution_salary_pct" id="plan-contrib-pct"
                    value="${esc(d.contribution_salary_pct ?? (cSel === 'ITPK_PRESET' ? '2,0' : ''))}"
                    placeholder="t.ex. 2,0"
                    class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-right text-sm tabular-nums">
                </div>
                <div id="plan-contrib-monthly-wrap" class="${showMonthly ? '' : 'hidden'}">
                  <label class="block font-medium text-slate-600">Fast månadsinbetalning (kr/mån)</label>
                  <input type="text" inputmode="decimal" name="contribution_monthly_sek" id="plan-contrib-monthly"
                    value="${esc(d.contribution_monthly_sek ?? '')}"
                    placeholder="t.ex. 1500"
                    class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-right text-sm tabular-nums">
                </div>
                <div id="plan-contrib-target-wrap" class="${showTarget ? '' : 'hidden'}">
                  <label class="block font-medium text-slate-600">Slutmål månadspension (kr/mån)</label>
                  <input type="text" inputmode="decimal" name="target_monthly_pension_sek" id="plan-contrib-target"
                    value="${esc(d.target_monthly_pension_sek ?? '')}"
                    placeholder="t.ex. 6200"
                    class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-right text-sm tabular-nums">
                </div>
                <div id="plan-contrib-end-wrap" class="${showEndMonth ? '' : 'hidden'}">
                  <label class="block font-medium text-slate-600">Stoppmånad inbetalning (valfri)</label>
                  <input type="month" name="contribution_end_month" id="plan-contrib-end"
                    value="${esc(d.contribution_end_month ?? '')}"
                    title="Lämna tomt för automatiskt stopp (${esc(autoEndHint)})"
                    class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-sm tabular-nums">
                  <p class="mt-0.5 text-[10px] text-slate-500">Lämna tomt för ${esc(autoEndHint)}.</p>
                </div>
              </div>
            </div>

            <!-- Avsnitt 3: Uttagsplan & flexibilitet -->
            <div class="rounded-lg border border-slate-200 bg-slate-50/60 p-3.5 space-y-3">
              <div class="text-[11px] font-semibold uppercase tracking-wider text-slate-600">3. Uttagsplan &amp; flexibilitet</div>

              <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                <div>
                  <label class="block font-medium text-slate-600">Uttagsstart (YYYY-MM)</label>
                  <input type="month" name="payout_start_month" id="plan-start-month" value="${esc(d.payout_start_month || '')}"
                    class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm tabular-nums">
                </div>
                <div>
                  <label class="block font-medium text-slate-600">Uttagslängd</label>
                  <select name="payout_duration_type" id="plan-duration-type" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm">
                    <option value="LIFETIME" ${!isFixed ? 'selected' : ''}>Livet ut</option>
                    <option value="FIXED_YEARS" ${isFixed ? 'selected' : ''}>Tidsbegränsat (antal år)</option>
                  </select>
                </div>
                <div>
                  <label class="block font-medium text-slate-600">Antal år ${isFixed ? '*' : ''}</label>
                  <input type="number" name="payout_duration_years" id="plan-duration-years" min="1" max="60"
                    value="${esc(d.payout_duration_years ?? (isFixed ? '10' : ''))}" ${!isFixed ? 'disabled' : ''}
                    placeholder="t.ex. 5, 10, 20"
                    class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-right text-sm tabular-nums disabled:bg-slate-100 disabled:text-slate-400">
                </div>
              </div>

              <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                  <label class="block font-medium text-slate-600">Delningstal (valfritt, Livet ut)</label>
                  <input type="text" inputmode="decimal" name="divisor_override" value="${esc(d.divisor_override ?? '')}"
                    placeholder="Auto (minPension)"
                    class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-right text-sm tabular-nums">
                </div>
                <div>
                  <label class="block font-medium text-slate-600">Fast månadsbelopp (kr)${isDefBen ? ' *' : ''}</label>
                  <input type="text" inputmode="decimal" name="fixed_monthly_payout_sek" value="${esc(d.fixed_monthly_payout_sek ?? '')}"
                    placeholder="t.ex. Alecta ITP2"
                    class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-right text-sm tabular-nums">
                </div>
              </div>

              <!-- Flerstegs-, del- och pausbart uttagsschema (endast Allmän pension / PUBLIC) -->
              <div id="plan-schedule-section" class="${isPublic ? '' : 'hidden'} rounded-lg border border-blue-200 bg-blue-50/50 p-3 space-y-2.5">
                <div class="flex flex-wrap items-center justify-between gap-2">
                  <span class="font-semibold text-blue-950">Uttagsschema (deluttag, ändringar &amp; paus)</span>
                  <button type="button" id="plan-schedule-add-btn"
                    class="rounded-md border border-blue-300 bg-white px-2.5 py-1 text-[11px] font-semibold text-blue-800 hover:bg-blue-100">
                    + Lägg till ändring
                  </button>
                </div>
                <div id="plan-schedule-rows" class="space-y-2">
                  ${(Array.isArray(d.payout_schedule) && d.payout_schedule.length > 0)
                    ? d.payout_schedule.map((row, idx) => renderScheduleRowHtml(row, idx)).join('')
                    : '<p id="plan-schedule-empty" class="text-[11px] text-blue-900/70">Inget flerstegsschema angivet — vanliga <em>Uttagsstart (YYYY-MM)</em> med 100 % används.</p>'
                  }
                </div>
                <p class="text-[10.5px] leading-relaxed text-blue-900/80">
                  Du kan ändra uttaget (25, 50, 75, 100 %) eller pausa (0 %) hur många gånger du vill — separat för Inkomstpension och Premiepension.
                </p>
              </div>

              <!-- 2025 års flexibla uttagshändelser (OCCUPATIONAL & PRIVATE) -->
              <div id="plan-events-section" class="${!isPublic ? '' : 'hidden'} rounded-lg border border-amber-200 bg-amber-50/50 p-3 space-y-2.5">
                <div class="flex flex-wrap items-center justify-between gap-2">
                  <span class="font-semibold text-amber-950">Ändringar under uttag (2025 års regler)</span>
                  <div class="flex items-center gap-1.5">
                    <button type="button" id="plan-event-add-pause-btn"
                      class="rounded-md border border-amber-300 bg-white px-2 py-1 text-[11px] font-semibold text-amber-900 hover:bg-amber-100">
                      + Pausa uttag
                    </button>
                    <button type="button" id="plan-event-add-extend-btn"
                      class="rounded-md border border-amber-300 bg-white px-2 py-1 text-[11px] font-semibold text-amber-900 hover:bg-amber-100">
                      + Förläng uttagstid
                    </button>
                  </div>
                </div>
                <div id="plan-events-rows" class="space-y-2">
                  ${eventsList.length > 0
                    ? eventsList.map((ev, idx) => renderPayoutEventsRowHtml(ev, idx)).join('')
                    : '<p id="plan-events-empty" class="text-[11px] text-amber-900/75">Inga pauser eller förlängningar tillagda ännu.</p>'
                  }
                </div>
                <p class="text-[10.5px] leading-relaxed text-amber-900/80">
                  En paus stoppar utbetalningar (0 kr) utan att förbruka utbetalningsmånader medan kapitalet fortsätter förräntas. Vid förlängning måste ny återstående tid vara minst lika lång som redan återstående tid (förkortning är inte tillåten).
                </p>
              </div>
            </div>

            <p class="text-[11px] text-slate-500">
              Manuellt ändrade inställningar skrivs aldrig över vid framtida PDF-importer.
            </p>

            <div class="flex justify-end gap-2 border-t border-slate-100 pt-3">
              <button type="button" data-close-pension-modals class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50">Avbryt</button>
              <button type="submit" ${m.saving ? 'disabled' : ''} class="rounded-lg bg-teal-700 px-4 py-2 text-xs font-semibold text-white hover:bg-teal-800 disabled:opacity-50">
                ${m.saving ? 'Sparar…' : 'Spara plan'}
              </button>
            </div>
          </form>
        </div>
      </div>
    `;
  }

  function renderScenarioModal() {
    const m = state.scenarioModal;
    if (!m) return '';
    const isRename = m.mode === 'rename';
    return `
      <div class="fixed inset-0 z-50 flex items-center justify-center drawer-backdrop p-4">
        <div class="w-full max-w-md rounded-xl border border-slate-200 bg-white p-6 shadow-xl">
          <div class="flex items-center justify-between">
            <h3 class="text-base font-semibold text-slate-900">${isRename ? 'Byt namn på alternativ plan' : 'Ny alternativ uttagsplan'}</h3>
            <button type="button" data-close-pension-modals class="rounded p-1 text-slate-400 hover:bg-slate-100">✕</button>
          </div>
          <p class="mt-1 text-xs text-slate-500">
            ${isRename
              ? 'Uppdatera namn, beskrivning eller scenariosspecifik sista arbetsmånad.'
              : `Klonar uttagsinställningarna från <strong>${esc(m.sourceLabel || 'Basplan')}</strong> så att du kan testa ändringar utan att påverka din Basplan.`}
          </p>
          <form id="pension-scenario-form" class="mt-4 space-y-3 text-xs">
            <div>
              <label class="block font-medium text-slate-600">Plannamn *</label>
              <input type="text" name="name" required maxlength="120" value="${esc(m.name || '')}"
                placeholder="t.ex. Tidig pension vid 63"
                class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-900">
            </div>
            <div>
              <label class="block font-medium text-slate-600">Beskrivning / anteckning (valfri)</label>
              <textarea name="description" rows="2" maxlength="1000" placeholder="Kort notering om strategin..."
                class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-900">${esc(m.description || '')}</textarea>
            </div>
            <div>
              <label class="block font-medium text-slate-600">Sista arbetsmånad i denna plan (valfri)</label>
              <input type="month" name="work_end_month_override" value="${esc(m.work_end_month_override || '')}"
                class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm tabular-nums text-slate-900">
              <p class="mt-0.5 text-[10.5px] text-slate-500">Lämna tomt för att använda profilens ordinarie sista arbetsmånad.</p>
            </div>
            <div class="flex justify-end gap-2 border-t border-slate-100 pt-3">
              <button type="button" data-close-pension-modals class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50">Avbryt</button>
              <button type="submit" ${m.saving ? 'disabled' : ''} class="rounded-lg bg-teal-700 px-4 py-2 text-xs font-semibold text-white hover:bg-teal-800 disabled:opacity-50">
                ${m.saving ? 'Sparar…' : (isRename ? 'Spara ändringar' : 'Skapa & öppna plan')}
              </button>
            </div>
          </form>
        </div>
      </div>
    `;
  }

  function renderOptimizerModal() {
    const m = state.optimizerModal;
    if (!m) return '';
    const d = m.draft || {};
    const rules = d.optimization_rules || {};

    if (m.step === 2 && m.result) {
      const prop = m.result.proposal || {};
      const cmp = m.result.comparison || {};
      const baseKpis = cmp.baseline_kpis || {};
      const propKpis = cmp.proposed_kpis || {};
      const diffs = cmp.diffs || {};
      const changes = Array.isArray(prop.account_changes) ? prop.account_changes : [];
      const appliedRules = Array.isArray(prop.applied_rules) ? prop.applied_rules : [];
      const warnings = Array.isArray(prop.warnings) ? prop.warnings : [];

      const diffPill = (val, { isMoney = true, invertGood = false, suffix = '' } = {}) => {
        const n = Number.parseFloat(String(val ?? '0'));
        if (!Number.isFinite(n) || Math.abs(n) < 0.005) {
          return `<span class="rounded-full border border-slate-200 bg-slate-50 px-2 py-0.5 text-[10px] font-semibold text-slate-500 tabular-nums">0${esc(suffix)}</span>`;
        }
        const good = invertGood ? n < 0 : n > 0;
        const cls = good ? 'border-emerald-200 bg-emerald-50 text-emerald-800' : 'border-rose-200 bg-rose-50 text-rose-800';
        const txt = isMoney ? `${formatSignedKr(n, 0)}${suffix}` : `${n > 0 ? '+' : '\u2212'}${Math.abs(Math.round(n))}${suffix}`;
        return `<span class="rounded-full border px-2 py-0.5 text-[10px] font-semibold tabular-nums ${cls}">${esc(txt)}</span>`;
      };

      const fmtPlanSummary = (startM, durType, durYrs, events, sched) => {
        const parts = [];
        if (Array.isArray(sched) && sched.length > 0) {
          parts.push(sched.map((s) => `${s.start_month}: ${s.payout_pct} %`).join(' → '));
        } else {
          parts.push(startM ? `Start ${startM}` : 'Ingen start');
          if (durType === 'FIXED_YEARS' && durYrs) parts.push(`${durYrs} år`);
          else if (durType === 'LIFETIME') parts.push('Livet ut');
        }
        if (Array.isArray(events) && events.length > 0) {
          parts.push(`${events.length} flexhänd.`);
        }
        return parts.join(' · ');
      };

      return `
        <div class="fixed inset-0 z-50 flex items-center justify-center drawer-backdrop p-4 overflow-y-auto">
          <div class="w-full max-w-3xl rounded-xl border border-slate-200 bg-white p-6 shadow-xl my-6 max-h-[92vh] overflow-y-auto space-y-4">
            <div class="flex items-start justify-between gap-3">
              <div>
                <div class="inline-flex items-center gap-1.5 rounded-full border border-violet-200 bg-violet-50 px-2.5 py-0.5 text-[10.5px] font-semibold text-violet-800">
                  <span>✦</span> AI-förslag verifierat deterministiskt i PHP (bcmath)
                </div>
                <h3 class="mt-1.5 text-base font-semibold text-slate-900">Granska &amp; spara alternativ uttagsplan</h3>
              </div>
              <button type="button" data-close-pension-modals class="rounded p-1 text-slate-400 hover:bg-slate-100">✕</button>
            </div>

            ${prop.strategy_summary ? `
              <div class="rounded-lg border border-violet-200 bg-violet-50/50 p-3 text-xs text-violet-950">
                <strong>Strategisammanfattning:</strong> ${esc(prop.strategy_summary)}
              </div>
            ` : ''}

            ${appliedRules.length > 0 ? `
              <div class="flex flex-wrap gap-1.5">
                ${appliedRules.map((r) => `<span class="rounded-full border border-slate-200 bg-slate-50 px-2.5 py-0.5 text-[10.5px] font-medium text-slate-700">${esc(r)}</span>`).join('')}
              </div>
            ` : ''}

            ${warnings.length > 0 ? `
              <div class="rounded-lg border border-amber-200 bg-amber-50 p-3 text-[11px] text-amber-950 space-y-1">
                <strong>Justeringar &amp; varningar från servervalideringen:</strong>
                <ul class="list-disc pl-4 space-y-0.5">
                  ${warnings.map((w) => `<li>${esc(w)}</li>`).join('')}
                </ul>
              </div>
            ` : ''}

            <!-- 4 PHP-verifierade jämförelsekort mot Basplan -->
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
              <div class="rounded-lg border border-slate-200 bg-slate-50/60 p-3">
                <div class="flex items-center justify-between gap-1">
                  <span class="text-[10.5px] font-medium uppercase text-slate-500">Snitt netto/mån</span>
                  ${diffPill(diffs.avg_monthly_net_diff_sek)}
                </div>
                <div class="mt-1 text-base font-bold tabular-nums text-slate-900">${formatKr(propKpis.avg_monthly_net_sek, 0)}</div>
                <div class="text-[10.5px] tabular-nums text-slate-500">Basplan: ${formatKr(baseKpis.avg_monthly_net_sek, 0)}</div>
              </div>
              <div class="rounded-lg border border-slate-200 bg-slate-50/60 p-3">
                <div class="flex items-center justify-between gap-1">
                  <span class="text-[10.5px] font-medium uppercase text-slate-500">Statlig skatt</span>
                  ${diffPill(diffs.total_state_tax_diff_sek, { invertGood: true })}
                </div>
                <div class="mt-1 text-base font-bold tabular-nums text-slate-900">${formatKr(propKpis.total_state_tax_sek, 0)}</div>
                <div class="text-[10.5px] tabular-nums text-slate-500">Basplan: ${formatKr(baseKpis.total_state_tax_sek, 0)}</div>
              </div>
              <div class="rounded-lg border border-slate-200 bg-slate-50/60 p-3">
                <div class="flex items-center justify-between gap-1">
                  <span class="text-[10.5px] font-medium uppercase text-slate-500">År över brytpunkt</span>
                  ${diffPill(diffs.years_above_state_tax_diff, { isMoney: false, invertGood: true, suffix: ' år' })}
                </div>
                <div class="mt-1 text-base font-bold tabular-nums text-slate-900">${propKpis.years_above_state_tax_count ?? 0} år</div>
                <div class="text-[10.5px] tabular-nums text-slate-500">Basplan: ${baseKpis.years_above_state_tax_count ?? 0} år</div>
              </div>
              <div class="rounded-lg border border-slate-200 bg-slate-50/60 p-3">
                <div class="flex items-center justify-between gap-1">
                  <span class="text-[10.5px] font-medium uppercase text-slate-500">Slutkapital</span>
                  ${diffPill(diffs.ending_remaining_capital_diff_sek)}
                </div>
                <div class="mt-1 text-base font-bold tabular-nums text-slate-900">${formatKr(propKpis.ending_remaining_capital_sek, 0)}</div>
                <div class="text-[10.5px] tabular-nums text-slate-500">Basplan: ${formatKr(baseKpis.ending_remaining_capital_sek, 0)}</div>
              </div>
            </div>

            <!-- Föreslagna ändringar per konto -->
            <div class="overflow-x-auto rounded-lg border border-slate-200">
              <table class="min-w-full divide-y divide-slate-200 text-xs">
                <thead class="bg-slate-50 text-[10.5px] font-medium uppercase tracking-wider text-slate-500">
                  <tr>
                    <th class="px-3 py-2 text-left">Konto</th>
                    <th class="px-3 py-2 text-left">Före (Basplan)</th>
                    <th class="px-3 py-2 text-left">Efter (Förslag)</th>
                    <th class="px-3 py-2 text-left">Motivering</th>
                  </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 bg-white">
                  ${changes.length === 0 ? `
                    <tr><td colspan="4" class="px-3 py-4 text-center text-slate-400">AI-förslaget ändrade inga uttagsinställningar jämfört med Basplanen.</td></tr>
                  ` : changes.map((ch) => `
                    <tr>
                      <td class="px-3 py-2">
                        <div class="font-semibold text-slate-900">${esc(ch.display_name)}</div>
                        <div class="text-[10.5px] text-slate-400">${esc(ch.institution)}</div>
                      </td>
                      <td class="px-3 py-2 text-[11px] text-slate-500 tabular-nums">${esc(fmtPlanSummary(ch.before_start_month, ch.before_duration_type, ch.before_duration_years, null, null))}</td>
                      <td class="px-3 py-2 text-[11px] font-medium text-teal-800 tabular-nums">${esc(fmtPlanSummary(ch.after_start_month, ch.after_duration_type, ch.after_duration_years, ch.after_payout_events, ch.after_payout_schedule))}</td>
                      <td class="px-3 py-2 text-[11px] text-slate-600">${esc(ch.rationale || '—')}</td>
                    </tr>
                  `).join('')}
                </tbody>
              </table>
            </div>

            <form id="pension-optimizer-save-form" class="space-y-3 border-t border-slate-100 pt-3">
              <div>
                <label class="block text-xs font-medium text-slate-600">Namn på den nya alternativa planen *</label>
                <input type="text" name="plan_name" required maxlength="120" value="${esc(m.planName || prop.name || 'AI-optimerad uttagsplan')}"
                  class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-900">
              </div>
              <div class="flex flex-wrap items-center justify-between gap-2">
                <button type="button" id="optimizer-back-btn" class="rounded-lg border border-slate-300 bg-white px-3.5 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50">
                  ← Ändra mål / regler
                </button>
                <div class="flex items-center gap-2">
                  <button type="button" data-close-pension-modals class="rounded-lg border border-slate-300 bg-white px-3.5 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50">Avbryt</button>
                  <button type="submit" ${m.saving ? 'disabled' : ''} class="rounded-lg bg-violet-700 px-4 py-2 text-xs font-semibold text-white hover:bg-violet-800 disabled:opacity-50">
                    ${m.saving ? 'Sparar…' : 'Spara & öppna som alternativ plan'}
                  </button>
                </div>
              </div>
            </form>
          </div>
        </div>
      `;
    }

    const chips = [
      'Jämn nettoinkomst utan statlig skatt',
      'Maximal trygghet tidigt — ta ut försäkringar utan återbetalningsskydd först',
      'Flexibel nedtrappning vid 63 med bevarad ISK-buffert',
    ];

    return `
      <div class="fixed inset-0 z-50 flex items-center justify-center drawer-backdrop p-4 overflow-y-auto">
        <div class="w-full max-w-2xl rounded-xl border border-slate-200 bg-white p-6 shadow-xl my-6 max-h-[92vh] overflow-y-auto">
          <div class="flex items-center justify-between">
            <div class="flex items-center gap-2">
              <span class="inline-flex h-7 w-7 items-center justify-center rounded-lg bg-violet-100 text-violet-700 font-bold">✦</span>
              <h3 class="text-base font-semibold text-slate-900">AI-pensionsoptimerare</h3>
            </div>
            <button type="button" data-close-pension-modals class="rounded p-1 text-slate-400 hover:bg-slate-100">✕</button>
          </div>
          <p class="mt-1 text-xs text-slate-500">
            Skickar en anonymiserad sammanställning (inga personnummer, kontonummer eller försäkringsnummer) till MindStudio och verifierar alltid förslaget matematiskt i PHP (bcmath) innan du sparar det som en ny alternativ plan.
          </p>

          ${m.error ? `
            <div class="mt-3 rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-900">
              ${esc(m.error)}
            </div>
          ` : ''}

          <form id="pension-optimizer-generate-form" class="mt-4 space-y-4 text-xs">
            <div>
              <label class="block font-medium text-slate-700">Beskriv vad du vill uppnå med ditt pensionsuttag</label>
              <textarea name="goal_description" id="optimizer-goal-input" rows="3" maxlength="1500"
                placeholder="t.ex. Jag vill gå i pension 2028-06, ha jämn nettoinkomst och helst undvika statlig skatt."
                class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-900">${esc(d.goal_description || '')}</textarea>
              <div class="mt-1.5 flex flex-wrap gap-1.5">
                ${chips.map((ch) => `
                  <button type="button" data-optimizer-chip="${esc(ch)}"
                    class="rounded-full border border-violet-200 bg-violet-50 px-2.5 py-0.5 text-[10.5px] font-medium text-violet-800 hover:bg-violet-100">
                    ${esc(ch)}
                  </button>
                `).join('')}
              </div>
            </div>

            <div class="rounded-lg border border-slate-200 bg-slate-50/70 p-3.5 space-y-2">
              <div class="text-[11px] font-semibold uppercase tracking-wider text-slate-600">Optimeringsregler</div>
              <label class="flex items-start gap-2 cursor-pointer">
                <input type="checkbox" name="withdraw_no_repayment_protection_first" value="1" ${rules.withdraw_no_repayment_protection_first !== false ? 'checked' : ''}
                  class="mt-0.5 h-4 w-4 rounded border-slate-300 text-violet-700 focus:ring-violet-600">
                <span>Ta ut pensioner utan återbetalningsskydd först om möjligt</span>
              </label>
              <label class="flex items-start gap-2 cursor-pointer">
                <input type="checkbox" name="avoid_state_tax" value="1" ${rules.avoid_state_tax !== false ? 'checked' : ''}
                  class="mt-0.5 h-4 w-4 rounded border-slate-300 text-violet-700 focus:ring-violet-600">
                <span>Undvik statlig inkomstskatt (+20 %) så långt det går</span>
              </label>
              <label class="flex items-start gap-2 cursor-pointer">
                <input type="checkbox" name="preserve_tax_free_as_buffer" value="1" ${rules.preserve_tax_free_as_buffer !== false ? 'checked' : ''}
                  class="mt-0.5 h-4 w-4 rounded border-slate-300 text-violet-700 focus:ring-violet-600">
                <span>Använd skattefria uttag (t.ex. ISK/KF) som utjämningsbuffert</span>
              </label>
              <label class="flex items-start gap-2 cursor-pointer">
                <input type="checkbox" name="defer_high_return_funds" value="1" ${rules.defer_high_return_funds ? 'checked' : ''}
                  class="mt-0.5 h-4 w-4 rounded border-slate-300 text-violet-700 focus:ring-violet-600">
                <span>Låt fonder med högst förväntad avkastning växa längst</span>
              </label>
              <label class="flex items-start gap-2 cursor-pointer">
                <input type="checkbox" name="smooth_net_income" value="1" ${rules.smooth_net_income !== false ? 'checked' : ''}
                  class="mt-0.5 h-4 w-4 rounded border-slate-300 text-violet-700 focus:ring-violet-600">
                <span>Eftersträva jämn nettoinkomst över uttagsåren</span>
              </label>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
              <div>
                <label class="block font-medium text-slate-600">Önskat nettomål (kr/mån, valfritt)</label>
                <input type="text" inputmode="decimal" name="target_net_monthly_sek" value="${esc(rules.target_net_monthly_sek || '')}" placeholder="t.ex. 35000"
                  class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-1.5 text-right text-sm tabular-nums">
              </div>
              <div>
                <label class="block font-medium text-slate-600">Sista arbetsmånad (valfritt)</label>
                <div class="mt-1 flex items-center gap-1.5">
                  <input type="month" name="work_end_month" id="optimizer-work-end-input" value="${esc(rules.work_end_month || '')}"
                    class="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm tabular-nums">
                  <button type="button" id="optimizer-clear-work-end-btn" title="Rensa sista arbetsmånad" aria-label="Rensa sista arbetsmånad"
                    class="shrink-0 rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs font-semibold text-slate-600 hover:bg-slate-50 hover:text-slate-900">
                    ✕
                  </button>
                </div>
                <p class="mt-0.5 text-[10.5px] text-slate-500">Lämnas tomt = använder profilens sista arbetsmånad</p>
              </div>
            </div>

            <div>
              <label class="block font-medium text-slate-600">Egna tilläggsregler (valfritt)</label>
              <input type="text" name="custom_rules" maxlength="600" value="${esc(rules.custom_rules || '')}"
                placeholder="t.ex. Pausa inte tjänstepension under 2029..."
                class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm">
            </div>

            <div class="flex justify-end gap-2 border-t border-slate-100 pt-3">
              <button type="button" data-close-pension-modals class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50">Avbryt</button>
              <button type="submit" ${m.loading ? 'disabled' : ''} class="inline-flex items-center gap-2 rounded-lg bg-violet-700 px-4 py-2 text-xs font-semibold text-white hover:bg-violet-800 disabled:opacity-60">
                ${m.loading ? '<span>Analyserar &amp; räknar om i PHP…</span>' : '<span>✦ Generera planförslag med AI</span>'}
              </button>
            </div>
          </form>
        </div>
      </div>
    `;
  }

  function renderIsinModal() {
    const m = state.isinModal;
    if (!m || !m.holding) return '';
    return `
      <div class="fixed inset-0 z-50 flex items-center justify-center drawer-backdrop p-4">
        <div class="w-full max-w-md rounded-xl border border-slate-200 bg-white p-6 shadow-xl">
          <div class="flex items-center justify-between">
            <h3 class="text-base font-semibold text-slate-900">Ange ISIN för daglig kurssynk</h3>
            <button type="button" data-close-pension-modals class="rounded p-1 text-slate-400 hover:bg-slate-100">✕</button>
          </div>
          <p class="mt-1 text-xs text-slate-500">${esc(m.holding.name)}</p>
          <form id="pension-isin-form" class="mt-4 space-y-3.5">
            <div>
              <label class="block text-xs font-medium text-slate-600">ISIN (12 tecken) *</label>
              <input type="text" name="isin" required maxlength="12" value="${esc(m.isin || '')}" placeholder="t.ex. SE0000123456"
                class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm uppercase tabular-nums">
            </div>
            <div>
              <label class="block text-xs font-medium text-slate-600">Yahoo-symbol (valfri)</label>
              <input type="text" name="yahoo_symbol" value="${esc(m.yahoo_symbol || '')}" placeholder="t.ex. 0P00000N6S.ST"
                class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
            </div>
            <p class="text-[11px] text-slate-500">
              När ISIN är sparat hämtar den dagliga kurssynken automatiskt NAV-kurs via FT NAV / Yahoo. Senaste kända minPension-kurs behålls alltid om hämtningen misslyckas.
            </p>
            <div class="flex justify-end gap-2 border-t border-slate-100 pt-3">
              <button type="button" data-close-pension-modals class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50">Avbryt</button>
              <button type="submit" ${m.saving ? 'disabled' : ''} class="rounded-lg bg-teal-700 px-4 py-2 text-xs font-semibold text-white hover:bg-teal-800 disabled:opacity-50">
                ${m.saving ? 'Sparar…' : 'Spara ISIN'}
              </button>
            </div>
          </form>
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

  function renderCharts(d, opts = {}) {
    if (typeof window.ApexCharts === 'undefined') return;
    const animate = opts.animate !== false;

    const allocEl = document.getElementById('pension-alloc-chart');
    if (allocEl) {
      const slices = state.allocMode === 'category'
        ? (Array.isArray(d.allocation_by_category) ? d.allocation_by_category : [])
        : (Array.isArray(d.allocation_by_asset_class) ? d.allocation_by_asset_class : []);
      if (window.MinEkonomiCharts?.renderPensionAllocationDonut) {
        window.MinEkonomiCharts.renderPensionAllocationDonut(allocEl, slices, {
          chartKey: 'pension_alloc',
          mode: state.allocMode,
          height: 235,
          animate,
        });
      }
    }

    const histEl = document.getElementById('pension-history-chart');
    if (histEl && window.MinEkonomiCharts?.renderPensionHistoryChart) {
      const filtered = filterHistorySeriesLocally(
        d.history_series || { labels: [], total_sek: [] },
        state.historyPeriod,
        state.historyFromDate,
        state.historyToDate
      );
      window.MinEkonomiCharts.renderPensionHistoryChart(histEl, filtered, {
        chartKey: 'pension_history',
        height: 350,
        animate,
      });
    }
  }

  function openPlanModalForAccountId(aid) {
    const ovAcc = (state.overview?.accounts || []).find((a) => Number(a.id) === aid);
    const prAcc = (state.projection?.accounts_plan || []).find((a) => Number(a.account_id) === aid);
    const src = prAcc || ovAcc;
    if (!src) return;
    const cMode = src.contribution_mode || 'NONE';
    const cPct = src.contribution_salary_pct ?? '';
    const activeScen = (state.activeTab === 'projection' && state.activeScenarioId && state.projection?.active_scenario)
      ? state.projection.active_scenario
      : null;
    state.planModal = {
      account: {
        id: aid,
        display_name: src.display_name,
        institution: src.institution,
      },
      scenarioId: activeScen ? Number(activeScen.id) : null,
      scenarioName: activeScen ? String(activeScen.name || '') : null,
      rationale: activeScen && prAcc?.rationale ? String(prAcc.rationale) : null,
      draft: {
        pension_category: src.pension_category || 'OCCUPATIONAL',
        pension_subtype: src.pension_subtype || 'FUND',
        expected_annual_return_pct: src.expected_annual_return_pct ?? (src.pension_subtype === 'INCOME_PENSION' ? '0.00' : '2.10'),
        payout_start_month: src.payout_start_month || '',
        payout_duration_type: src.payout_duration_type || 'LIFETIME',
        payout_duration_years: src.payout_duration_years ?? '',
        divisor_override: src.divisor_override ?? '',
        fixed_monthly_payout_sek: src.fixed_monthly_payout_sek ?? '',
        is_tax_free_payout: Boolean(src.is_tax_free_payout),
        capital_fee_pct: src.capital_fee_pct ?? '0.000',
        fixed_annual_fee_sek: src.fixed_annual_fee_sek ?? '0.00',
        has_repayment_protection: src.has_repayment_protection !== false,
        forecast_rate_pct: src.forecast_rate_pct ?? '',
        guaranteed_monthly_sek: src.guaranteed_monthly_sek ?? '',
        payout_events: Array.isArray(src.payout_events)
          ? src.payout_events.map((ev) => ({ ...ev }))
          : [],
        contribution_mode: cMode,
        contribution_select: contribSelectValueFromPlan(cMode, cPct),
        contribution_monthly_sek: src.contribution_monthly_sek ?? '',
        contribution_salary_pct: cPct !== '' && cPct !== null ? String(Number.parseFloat(String(cPct))).replace('.', ',') : '',
        contribution_end_month: src.contribution_end_month || '',
        auto_contribution_end_month: src.auto_contribution_end_month || '',
        target_monthly_pension_sek: src.target_monthly_pension_sek ?? '',
        payout_schedule: Array.isArray(src.payout_schedule)
          ? src.payout_schedule.map((s) => ({ start_month: String(s.start_month || ''), payout_pct: Number(s.payout_pct ?? 100) }))
          : [],
      },
      saving: false,
    };
    render({ animateCharts: false });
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
        state.planModal = null;
        state.isinModal = null;
        state.scenarioModal = null;
        state.optimizerModal = null;
        render({ animateCharts: false });
      });
    });

    c.querySelectorAll('[data-owner-filter]').forEach((btn) => {
      btn.addEventListener('click', () => {
        state.ownerFilter = btn.getAttribute('data-owner-filter') || '';
        state.accountFilter = '';
        loadAll();
      });
    });

    const clearAcc = () => {
      state.accountFilter = '';
      reloadOverviewOnly();
    };
    document.getElementById('pension-clear-acc-btn')?.addEventListener('click', clearAcc);
    document.getElementById('pension-clear-acc-pill')?.addEventListener('click', clearAcc);

    c.querySelectorAll('[data-pension-select-acc]').forEach((el) => {
      el.addEventListener('click', () => {
        const aid = el.getAttribute('data-pension-select-acc') || '';
        state.accountFilter = state.accountFilter === aid ? '' : aid;
        reloadOverviewOnly();
      });
    });

    const updateLocalHistoryChartUI = (filtered) => {
      const badge = document.getElementById('pension-period-badge');
      if (badge) {
        const hasChg = filtered.period_change_sek !== null && filtered.period_change_sek !== undefined;
        badge.className = `${hasChg ? 'inline-flex' : 'hidden'} items-center rounded-full border px-2 py-0.5 text-[11px] font-semibold tabular-nums`;
        if (hasChg) {
          const n = Number.parseFloat(String(filtered.period_change_sek));
          const tone = n > 0
            ? 'border-emerald-200 bg-emerald-50 text-emerald-700'
            : (n < 0 ? 'border-rose-200 bg-rose-50 text-rose-700' : 'border-slate-200 bg-slate-50 text-slate-600');
          badge.classList.add(...tone.split(' '));
          const pctTxt = (filtered.period_change_pct !== null && filtered.period_change_pct !== undefined)
            ? ` (${formatPct(filtered.period_change_pct, 2)})`
            : '';
          badge.textContent = `${formatSignedKr(filtered.period_change_sek, 0)}${pctTxt}`;
        } else {
          badge.textContent = '';
        }
      }
      c.querySelectorAll('[data-pension-period]').forEach((b) => {
        const isAct = (b.getAttribute('data-pension-period') || '') === state.historyPeriod;
        b.className = `rounded-md px-2.5 py-1 font-semibold transition-colors ${
          isAct
            ? 'bg-teal-700 text-white shadow-sm'
            : 'text-slate-600 hover:bg-white hover:text-slate-900'
        }`;
      });
      const histEl = document.getElementById('pension-history-chart');
      if (window.MinEkonomiCharts?.updatePensionHistoryChart) {
        window.MinEkonomiCharts.updatePensionHistoryChart('pension_history', filtered, histEl);
      } else if (histEl && window.MinEkonomiCharts?.renderPensionHistoryChart) {
        window.MinEkonomiCharts.renderPensionHistoryChart(histEl, filtered, { chartKey: 'pension_history', height: 350, animate: false });
      }
    };

    c.querySelectorAll('[data-pension-period]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const nextPeriod = btn.getAttribute('data-pension-period') || 'ALL';
        state.historyPeriod = nextPeriod;
        const customBar = document.getElementById('pension-custom-date-bar');
        const hs = state.overview?.history_series || {};
        if (nextPeriod === 'CUSTOM') {
          if (!state.historyFromDate) state.historyFromDate = hs.available_min_date || hs.from_date || '';
          if (!state.historyToDate) state.historyToDate = hs.available_max_date || hs.to_date || '';
          const fInp = document.getElementById('pension-custom-from');
          const tInp = document.getElementById('pension-custom-to');
          if (fInp) fInp.value = state.historyFromDate;
          if (tInp) tInp.value = state.historyToDate;
          if (customBar) customBar.classList.remove('hidden');
        } else if (customBar) {
          customBar.classList.add('hidden');
        }
        const filtered = filterHistorySeriesLocally(
          hs,
          nextPeriod,
          state.historyFromDate,
          state.historyToDate
        );
        updateLocalHistoryChartUI(filtered);
      });
    });

    document.getElementById('pension-custom-apply-btn')?.addEventListener('click', () => {
      const f = String(document.getElementById('pension-custom-from')?.value || '').trim();
      const t = String(document.getElementById('pension-custom-to')?.value || '').trim();
      if (f && t && f > t) {
        window.MinEkonomiApp.toast('Från-datum får inte vara efter till-datum.', 'error');
        return;
      }
      state.historyPeriod = 'CUSTOM';
      state.historyFromDate = f;
      state.historyToDate = t;
      const filtered = filterHistorySeriesLocally(
        state.overview?.history_series || {},
        'CUSTOM',
        f,
        t
      );
      updateLocalHistoryChartUI(filtered);
    });

    c.querySelectorAll('[data-pension-alloc-mode]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const nextMode = btn.getAttribute('data-pension-alloc-mode') === 'category' ? 'category' : 'asset_class';
        if (state.allocMode === nextMode) return;
        state.allocMode = nextMode;
        const d = state.overview || {};
        const allocItems = nextMode === 'category'
          ? (Array.isArray(d.allocation_by_category) ? d.allocation_by_category : [])
          : (Array.isArray(d.allocation_by_asset_class) ? d.allocation_by_asset_class : []);
        const allocTotal = allocItems.reduce((sum, it) => sum + Number(it.value_sek ?? it.amount_sek ?? 0), 0);

        c.querySelectorAll('[data-pension-alloc-mode]').forEach((b) => {
          const active = (b.getAttribute('data-pension-alloc-mode') === 'category') === (nextMode === 'category');
          b.className = `rounded-md px-2.5 py-1 font-semibold transition-colors ${active ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-600 hover:text-slate-900'}`;
        });
        const subEl = document.getElementById('pension-alloc-subtitle');
        if (subEl) {
          subEl.textContent = nextMode === 'category'
            ? 'Allmän, tjänste- och privat pension.'
            : 'Tillgångsslag inkl. likvid och saldobaserad pension.';
        }
        const legEl = document.getElementById('pension-alloc-legend');
        if (legEl) {
          legEl.innerHTML = renderAllocLegendHtml(allocItems, allocTotal);
        }
        const allocEl = document.getElementById('pension-alloc-chart');
        if (allocEl && window.MinEkonomiCharts?.renderPensionAllocationDonut) {
          window.MinEkonomiCharts.renderPensionAllocationDonut(allocEl, allocItems, {
            chartKey: 'pension_alloc',
            mode: nextMode,
            height: 235,
            animate: false,
          });
        }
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

    c.querySelectorAll('[data-pension-edit-plan]').forEach((btn) => {
      btn.addEventListener('click', (e) => {
        e.stopPropagation();
        const aid = Number(btn.getAttribute('data-pension-edit-plan'));
        if (aid > 0) openPlanModalForAccountId(aid);
      });
    });

    const bindHoldingsCardEvents = (scopeEl) => {
      if (!scopeEl) return;
      scopeEl.querySelectorAll('[data-pension-set-isin]').forEach((btn) => {
        btn.addEventListener('click', (e) => {
          e.stopPropagation();
          const hid = Number(btn.getAttribute('data-pension-set-isin'));
          const h = (state.overview?.holdings || []).find((x) => Number(x.id) === hid);
          if (h) {
            state.isinModal = {
              holding: h,
              isin: h.isin || '',
              yahoo_symbol: '',
              saving: false,
            };
            render({ animateCharts: false });
          }
        });
      });

      scopeEl.querySelectorAll('[data-p-sort]').forEach((th) => {
        th.addEventListener('click', () => {
          const key = th.getAttribute('data-p-sort');
          if (!key) return;
          if (state.sortKey === key) {
            state.sortDir = state.sortDir === 'asc' ? 'desc' : 'asc';
          } else {
            state.sortKey = key;
            state.sortDir = key === 'name' ? 'asc' : 'desc';
          }
          const hCard = document.getElementById('pension-holdings-card');
          if (hCard && state.overview) {
            const sorted = sortHoldings(Array.isArray(state.overview.holdings) ? state.overview.holdings : []);
            hCard.innerHTML = renderHoldingsCardInner(sorted);
            bindHoldingsCardEvents(hCard);
          }
        });
      });

      scopeEl.querySelectorAll('[data-pension-open-asset]').forEach((row) => {
        row.addEventListener('click', () => {
          const aid = row.getAttribute('data-pension-open-asset');
          if (aid) window.MinEkonomiApp.navigate(`/investments/asset/${aid}`);
        });
      });
    };

    bindHoldingsCardEvents(document.getElementById('pension-holdings-card'));

    // Prognoskontroller
    c.querySelectorAll('[data-select-scenario]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const raw = btn.getAttribute('data-select-scenario') || '';
        const nextId = raw ? Number.parseInt(raw, 10) : null;
        if (nextId === state.activeScenarioId) return;
        state.activeScenarioId = Number.isFinite(nextId) && nextId > 0 ? nextId : null;
        if (state.compareScenarioId && String(state.compareScenarioId) === String(state.activeScenarioId || 'BASE')) {
          state.compareScenarioId = '';
        }
        reloadProjection();
      });
    });

    document.getElementById('proj-compare-select')?.addEventListener('change', (e) => {
      state.compareScenarioId = String(e.target.value || '');
      reloadProjection();
    });

    document.getElementById('proj-new-scenario-btn')?.addEventListener('click', () => {
      const activeScen = state.projection?.active_scenario;
      state.scenarioModal = {
        mode: 'create',
        scenarioId: null,
        sourceScenarioId: activeScen?.id || null,
        sourceLabel: activeScen?.name || 'Basplan',
        name: '',
        description: '',
        work_end_month_override: activeScen?.work_end_month_override || '',
        saving: false,
      };
      render({ animateCharts: false });
    });

    document.getElementById('proj-rename-scenario-btn')?.addEventListener('click', () => {
      const activeScen = state.projection?.active_scenario;
      if (!activeScen?.id) return;
      state.scenarioModal = {
        mode: 'rename',
        scenarioId: Number(activeScen.id),
        sourceScenarioId: null,
        sourceLabel: activeScen.name,
        name: activeScen.name || '',
        description: activeScen.description || '',
        work_end_month_override: activeScen.work_end_month_override || '',
        saving: false,
      };
      render({ animateCharts: false });
    });

    document.getElementById('proj-promote-scenario-btn')?.addEventListener('click', async () => {
      const activeScen = state.projection?.active_scenario;
      if (!activeScen?.id) return;
      if (!window.confirm(`Vill du kopiera uttagsinställningarna från "${activeScen.name}" till din ordinarie Basplan? Befintliga uttagsinställningar i Basplanen skrivs över (grunddata som avkastning, avgifter och inbetalningar bevaras).`)) {
        return;
      }
      try {
        await window.MinEkonomiApp.apiFetch('/api/pension/scenarios.php', {
          method: 'POST',
          body: { action: 'promote_to_base', scenario_id: Number(activeScen.id) },
        });
        window.MinEkonomiApp.toast(`"${activeScen.name}" har nu gjorts till din Basplan.`, 'success');
        state.activeScenarioId = null;
        if (state.compareScenarioId === 'BASE') state.compareScenarioId = '';
        await loadAll();
      } catch (err) {
        window.MinEkonomiApp.toast(err.message || 'Kunde inte göra planen till Basplan.', 'error');
      }
    });

    document.getElementById('proj-delete-scenario-btn')?.addEventListener('click', async () => {
      const activeScen = state.projection?.active_scenario;
      if (!activeScen?.id) return;
      if (!window.confirm(`Vill du radera den alternativa planen "${activeScen.name}"? Din Basplan påverkas inte.`)) {
        return;
      }
      try {
        await window.MinEkonomiApp.apiFetch('/api/pension/scenarios.php', {
          method: 'POST',
          body: { action: 'delete', scenario_id: Number(activeScen.id) },
        });
        window.MinEkonomiApp.toast(`Planen "${activeScen.name}" raderades.`, 'success');
        if (String(state.compareScenarioId) === String(activeScen.id)) state.compareScenarioId = '';
        state.activeScenarioId = null;
        await reloadProjection();
      } catch (err) {
        window.MinEkonomiApp.toast(err.message || 'Kunde inte radera planen.', 'error');
      }
    });

    document.getElementById('pension-scenario-form')?.addEventListener('submit', async (e) => {
      e.preventDefault();
      const m = state.scenarioModal;
      if (!m || m.saving) return;
      const fd = new FormData(e.target);
      const name = String(fd.get('name') || '').trim();
      if (!name) return;
      const body = {
        action: m.mode === 'rename' ? 'rename' : 'clone',
        scenario_id: m.mode === 'rename' ? m.scenarioId : undefined,
        source_scenario_id: m.mode === 'create' ? (m.sourceScenarioId || null) : undefined,
        name,
        description: String(fd.get('description') || '').trim() || null,
        work_end_month_override: String(fd.get('work_end_month_override') || '').trim() || null,
      };
      m.saving = true;
      render({ animateCharts: false });
      try {
        const res = await window.MinEkonomiApp.apiFetch('/api/pension/scenarios.php', {
          method: 'POST',
          body,
        });
        const savedId = Number(res?.data?.scenario?.id || 0);
        state.scenarioModal = null;
        if (m.mode === 'create' && savedId > 0) {
          state.activeScenarioId = savedId;
          state.compareScenarioId = 'BASE';
          window.MinEkonomiApp.toast(`Ny alternativ plan "${name}" skapad och öppnad (jämförs mot Basplan).`, 'success');
        } else {
          window.MinEkonomiApp.toast('Alternativ plan uppdaterades.', 'success');
        }
        await reloadProjection();
      } catch (err) {
        if (state.scenarioModal) state.scenarioModal.saving = false;
        window.MinEkonomiApp.toast(err.message || 'Kunde inte spara planen.', 'error');
        render({ animateCharts: false });
      }
    });

    document.getElementById('proj-open-optimizer-btn')?.addEventListener('click', () => {
      const prof = state.projection?.profile || {};
      state.optimizerModal = {
        step: 1,
        loading: false,
        saving: false,
        error: null,
        draft: {
          goal_description: '',
          optimization_rules: {
            withdraw_no_repayment_protection_first: true,
            avoid_state_tax: true,
            preserve_tax_free_as_buffer: true,
            defer_high_return_funds: false,
            smooth_net_income: true,
            target_net_monthly_sek: '',
            work_end_month: prof.base_work_end_month ?? prof.work_end_month ?? '',
            custom_rules: '',
          },
        },
        result: null,
        planName: '',
      };
      render({ animateCharts: false });
    });

    c.querySelectorAll('[data-optimizer-chip]').forEach((chip) => {
      chip.addEventListener('click', () => {
        const txt = chip.getAttribute('data-optimizer-chip') || '';
        const ta = document.getElementById('optimizer-goal-input');
        if (ta) ta.value = txt;
        if (state.optimizerModal?.draft) state.optimizerModal.draft.goal_description = txt;
      });
    });

    document.getElementById('optimizer-clear-work-end-btn')?.addEventListener('click', () => {
      const inp = document.getElementById('optimizer-work-end-input');
      if (inp) inp.value = '';
      if (state.optimizerModal?.draft?.optimization_rules) {
        state.optimizerModal.draft.optimization_rules.work_end_month = '';
      }
    });

    document.getElementById('optimizer-back-btn')?.addEventListener('click', () => {
      if (!state.optimizerModal) return;
      state.optimizerModal.step = 1;
      state.optimizerModal.error = null;
      render({ animateCharts: false });
    });

    document.getElementById('pension-optimizer-generate-form')?.addEventListener('submit', async (e) => {
      e.preventDefault();
      const m = state.optimizerModal;
      if (!m || m.loading) return;
      const fd = new FormData(e.target);
      const goal = String(fd.get('goal_description') || '').trim();
      const rawWorkEnd = String(fd.get('work_end_month') || '').trim();
      const rules = {
        withdraw_no_repayment_protection_first: Boolean(fd.get('withdraw_no_repayment_protection_first')),
        avoid_state_tax: Boolean(fd.get('avoid_state_tax')),
        preserve_tax_free_as_buffer: Boolean(fd.get('preserve_tax_free_as_buffer')),
        defer_high_return_funds: Boolean(fd.get('defer_high_return_funds')),
        smooth_net_income: Boolean(fd.get('smooth_net_income')),
        target_net_monthly_sek: String(fd.get('target_net_monthly_sek') || '').trim(),
        work_end_month: rawWorkEnd !== '' ? rawWorkEnd : null,
        custom_rules: String(fd.get('custom_rules') || '').trim(),
      };
      m.draft = {
        goal_description: goal,
        optimization_rules: { ...rules, work_end_month: rawWorkEnd },
      };
      m.loading = true;
      m.error = null;
      render({ animateCharts: false });
      try {
        const res = await window.MinEkonomiApp.apiFetch('/api/pension/optimize.php', {
          method: 'POST',
          body: {
            action: 'generate',
            goal_description: goal,
            optimization_rules: rules,
            from_year: state.projFromYear || undefined,
            to_year: state.projToYear || undefined,
            display_mode: state.projDisplayMode || state.projection?.display_mode || undefined,
          },
        });
        if (!state.optimizerModal) return;
        state.optimizerModal.result = res?.data || null;
        state.optimizerModal.planName = String(res?.data?.proposal?.name || 'AI-optimerad uttagsplan');
        state.optimizerModal.step = 2;
        state.optimizerModal.loading = false;
        render({ animateCharts: false });
      } catch (err) {
        if (!state.optimizerModal) return;
        state.optimizerModal.loading = false;
        state.optimizerModal.error = err.message || 'Kunde inte generera förslag med AI-pensionsoptimeraren.';
        render({ animateCharts: false });
      }
    });

    document.getElementById('pension-optimizer-save-form')?.addEventListener('submit', async (e) => {
      e.preventDefault();
      const m = state.optimizerModal;
      if (!m || !m.result || m.saving) return;
      const fd = new FormData(e.target);
      const planName = String(fd.get('plan_name') || '').trim() || 'AI-optimerad uttagsplan';
      const prop = m.result.proposal || {};
      m.planName = planName;
      m.saving = true;
      render({ animateCharts: false });
      try {
        const ovrList = Array.isArray(prop.account_overrides) && prop.account_overrides.length > 0
          ? prop.account_overrides
          : (Array.isArray(prop.overrides) ? prop.overrides : []);
        const res = await window.MinEkonomiApp.apiFetch('/api/pension/optimize.php', {
          method: 'POST',
          body: {
            action: 'save_proposal',
            name: planName,
            description: prop.description || prop.strategy_summary || null,
            work_end_month_override: prop.work_end_month_override || null,
            account_overrides: ovrList,
            overrides: ovrList,
            ai_rationale: {
              strategy_summary: prop.strategy_summary || '',
              applied_rules: prop.applied_rules || [],
              warnings: prop.warnings || [],
              goal_description: prop.goal_description || '',
              rules: prop.rules || {},
            },
          },
        });
        const savedId = Number(res?.data?.scenario?.id || 0);
        const savedCnt = Number(res?.data?.saved_overrides_count ?? res?.data?.scenario?.saved_overrides_count ?? ovrList.length);
        state.optimizerModal = null;
        if (savedId > 0) {
          state.activeScenarioId = savedId;
          state.compareScenarioId = 'BASE';
        }
        window.MinEkonomiApp.toast(`AI-planen "${planName}" sparades (${savedCnt} kontoändringar) och öppnades i jämförelse med Basplan.`, 'success');
        await reloadProjection();
      } catch (err) {
        if (state.optimizerModal) state.optimizerModal.saving = false;
        window.MinEkonomiApp.toast(err.message || 'Kunde inte spara AI-planen.', 'error');
        render({ animateCharts: false });
      }
    });

    document.getElementById('proj-apply-range-btn')?.addEventListener('click', () => {
      const f = Number.parseInt(document.getElementById('proj-from-year')?.value || '', 10);
      const t = Number.parseInt(document.getElementById('proj-to-year')?.value || '', 10);
      if (Number.isFinite(f) && f >= 1990) state.projFromYear = f;
      if (Number.isFinite(t) && t >= (state.projFromYear || f)) state.projToYear = t;
      state.activeWindowPreset = 'custom';
      reloadProjection();
    });

    c.querySelectorAll('[data-proj-preset]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const span = Number.parseInt(btn.getAttribute('data-proj-preset') || '25', 10);
        const f = Number.parseInt(document.getElementById('proj-from-year')?.value || String(state.projFromYear || new Date().getFullYear()), 10);
        state.projFromYear = Number.isFinite(f) ? f : new Date().getFullYear();
        state.projToYear = state.projFromYear + span;
        state.activeWindowPreset = String(span);
        reloadProjection();
      });
    });

    // Makro-panel toggle
    document.getElementById('pension-macro-toggle-btn')?.addEventListener('click', (e) => {
      state.macroExpanded = !state.macroExpanded;
      const panel = document.getElementById('pension-macro-panel');
      if (panel) panel.classList.toggle('hidden', !state.macroExpanded);
      e.currentTarget.setAttribute('aria-expanded', state.macroExpanded ? 'true' : 'false');
      e.currentTarget.textContent = state.macroExpanded ? 'Dölj makro- & skattedetaljer ▲' : 'Makro- & skattedetaljer ▼';
    });

    // Realt / Nominellt-växel
    c.querySelectorAll('[data-proj-display]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const nextDm = btn.getAttribute('data-proj-display') === 'NOMINAL' ? 'NOMINAL' : 'REAL';
        const curDm = String(state.projDisplayMode || state.projection?.display_mode || 'REAL').toUpperCase();
        if (nextDm === curDm) return;
        state.projDisplayMode = nextDm;
        reloadProjection();
      });
    });

    // Brutto / Netto-växel (uppdaterar diagram direkt utan nytt API-anrop)
    c.querySelectorAll('[data-proj-value-mode]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const nextVm = btn.getAttribute('data-proj-value-mode') === 'net' ? 'net' : 'gross';
        if (state.projValueMode === nextVm) return;
        state.projValueMode = nextVm;
        render({ animateCharts: false });
      });
    });

    c.querySelectorAll('[data-proj-mode]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const nextMode = btn.getAttribute('data-proj-mode') || 'monthly';
        if (state.projViewMode === nextMode) return;
        state.projViewMode = nextMode;
        c.querySelectorAll('[data-proj-mode]').forEach((b) => {
          const active = (b.getAttribute('data-proj-mode') || 'monthly') === nextMode;
          b.className = `rounded-md px-2.5 py-1 font-semibold transition-colors ${active ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-600 hover:text-slate-900'}`;
        });
        const chartEl = document.getElementById('pension-payout-chart');
        if (chartEl && state.projection && window.MinEkonomiCharts?.renderPensionPayoutChart) {
          window.MinEkonomiCharts.renderPensionPayoutChart(chartEl, state.projection, nextMode, {
            animate: false,
            valueMode: state.projValueMode,
          });
        }
      });
    });

    // Pensionsprofil-formulär i Uttagsprognos
    document.getElementById('pension-profile-form')?.addEventListener('submit', async (e) => {
      e.preventDefault();
      if (state.profileSaving) return;
      const fd = new FormData(e.target);
      const dmVal = String(fd.get('display_mode') || 'REAL').toUpperCase() === 'NOMINAL' ? 'NOMINAL' : 'REAL';
      const body = {
        birth_month: String(fd.get('birth_month') || '').trim() || null,
        monthly_gross_salary_sek: String(fd.get('monthly_gross_salary_sek') || '').trim() || null,
        work_end_month: String(fd.get('work_end_month') || '').trim() || null,
        ibb_sek: String(fd.get('ibb_sek') || '').trim() || '86600',
        estimated_tax_rate_pct: String(fd.get('estimated_tax_rate_pct') || '').trim() || null,
        display_mode: dmVal,
        inflation_rate_pct: String(fd.get('inflation_rate_pct') || '').trim() || '2.00',
        slr_rate_pct: String(fd.get('slr_rate_pct') || '').trim() || '2.50',
        target_retirement_age: String(fd.get('target_retirement_age') || '').trim() || null,
        municipal_tax_rate_pct: String(fd.get('municipal_tax_rate_pct') || '').trim() || '32.40',
        state_tax_threshold_sek: String(fd.get('state_tax_threshold_sek') || '').trim() || '643100',
        pbb_sek: String(fd.get('pbb_sek') || '').trim() || '59600',
      };
      state.projDisplayMode = dmVal;
      state.profileSaving = true;
      const saveBtn = document.getElementById('pension-profile-save-btn');
      if (saveBtn) {
        saveBtn.disabled = true;
        saveBtn.textContent = 'Sparar…';
      }
      try {
        await window.MinEkonomiApp.apiFetch('/api/pension/profile.php', {
          method: 'POST',
          body,
        });
        window.MinEkonomiApp.toast('Inkomst-, makro- och skatteantaganden sparades.', 'success');
        state.profileSaving = false;
        await reloadProjection();
      } catch (err) {
        state.profileSaving = false;
        if (saveBtn) {
          saveBtn.disabled = false;
          saveBtn.textContent = 'Spara antaganden';
        }
        window.MinEkonomiApp.toast(err.message || 'Kunde inte spara prognosantaganden.', 'error');
      }
    });

    // Dynamiskt fält för uttagslängd i plan-modal
    document.getElementById('plan-duration-type')?.addEventListener('change', (e) => {
      const dyInp = document.getElementById('plan-duration-years');
      if (dyInp) {
        const isFixed = e.target.value === 'FIXED_YEARS';
        dyInp.disabled = !isFixed;
        if (isFixed && !dyInp.value) dyInp.value = '10';
        if (state.planModal) state.planModal.draft.payout_duration_type = e.target.value;
      }
    });

    // Dynamiska följdfält för framtida inbetalningar i plan-modal (ingen omritning av modal/graf)
    document.getElementById('plan-contrib-mode')?.addEventListener('change', (e) => {
      const sel = String(e.target.value || 'NONE');
      const pctWrap = document.getElementById('plan-contrib-pct-wrap');
      const pctInp = document.getElementById('plan-contrib-pct');
      const monWrap = document.getElementById('plan-contrib-monthly-wrap');
      const tgtWrap = document.getElementById('plan-contrib-target-wrap');
      const endWrap = document.getElementById('plan-contrib-end-wrap');

      const showPct = sel === 'SALARY_PCT' || sel === 'ITPK_PRESET';
      if (pctWrap) pctWrap.classList.toggle('hidden', !showPct);
      if (sel === 'ITPK_PRESET' && pctInp) pctInp.value = '2,0';
      if (monWrap) monWrap.classList.toggle('hidden', sel !== 'FIXED_MONTHLY');
      if (tgtWrap) tgtWrap.classList.toggle('hidden', sel !== 'DEFINED_BENEFIT_TARGET');
      if (endWrap) endWrap.classList.toggle('hidden', sel === 'NONE');
      if (state.planModal) state.planModal.draft.contribution_select = sel;
    });

    // Dynamisk visning av flerstegsschema / 2025-händelser när kategori ändras
    document.getElementById('plan-category-select')?.addEventListener('change', (e) => {
      const cat = String(e.target.value || 'OCCUPATIONAL');
      const sec = document.getElementById('plan-schedule-section');
      const evSec = document.getElementById('plan-events-section');
      if (sec) sec.classList.toggle('hidden', cat !== 'PUBLIC');
      if (evSec) evSec.classList.toggle('hidden', cat === 'PUBLIC');
      if (state.planModal) state.planModal.draft.pension_category = cat;
    });

    // Dynamisk visning av prognosränta & garantigolv när subtyp ändras (endast TRADITIONAL)
    document.getElementById('plan-subtype-select')?.addEventListener('change', (e) => {
      const sub = String(e.target.value || 'FUND');
      const tradSec = document.getElementById('plan-trad-section');
      if (tradSec) tradSec.classList.toggle('hidden', sub !== 'TRADITIONAL');
      if (state.planModal) state.planModal.draft.pension_subtype = sub;
    });

    // 2025 års flexibla uttagshändelser (PAUSE & EXTEND) i plan-modal
    const syncEventsDraftFromDom = () => {
      const rowsEl = document.getElementById('plan-events-rows');
      if (!rowsEl || !state.planModal) return [];
      const list = [];
      rowsEl.querySelectorAll('[data-event-row]').forEach((rowEl) => {
        const type = String(rowEl.getAttribute('data-event-type') || 'PAUSE').toUpperCase();
        const mInp = rowEl.querySelector('[data-event-month]');
        const monthVal = String(mInp?.value || '').trim();
        if (type === 'EXTEND') {
          const yInp = rowEl.querySelector('[data-event-years]');
          list.push({
            type: 'EXTEND',
            effective_month: monthVal,
            new_remaining_years: Number.parseInt(String(yInp?.value || '0'), 10) || 0,
          });
        } else {
          const dInp = rowEl.querySelector('[data-event-months]');
          list.push({
            type: 'PAUSE',
            start_month: monthVal,
            duration_months: Number.parseInt(String(dInp?.value || '0'), 10) || 0,
          });
        }
      });
      state.planModal.draft.payout_events = list;
      return list;
    };

    const rebindEventRemoveButtons = () => {
      const rowsEl = document.getElementById('plan-events-rows');
      if (!rowsEl) return;
      rowsEl.querySelectorAll('[data-event-remove]').forEach((btn) => {
        btn.onclick = () => {
          const rowEl = btn.closest('[data-event-row]');
          if (rowEl) rowEl.remove();
          const left = syncEventsDraftFromDom();
          if (left.length === 0) {
            rowsEl.innerHTML = '<p id="plan-events-empty" class="text-[11px] text-amber-900/75">Inga pauser eller förlängningar tillagda ännu.</p>';
          }
        };
      });
    };
    rebindEventRemoveButtons();

    document.getElementById('plan-event-add-pause-btn')?.addEventListener('click', () => {
      const rowsEl = document.getElementById('plan-events-rows');
      if (!rowsEl || !state.planModal) return;
      const cur = syncEventsDraftFromDom();
      const baseYm = String(document.getElementById('plan-start-month')?.value || '').trim();
      let defaultMonth = baseYm;
      if (baseYm && /^\d{4}-\d{2}$/.test(baseYm)) {
        const [yStr, mStr] = baseYm.split('-');
        defaultMonth = `${Number(yStr) + 1}-${mStr}`;
      }
      const nextEv = { type: 'PAUSE', start_month: defaultMonth, duration_months: 12 };
      document.getElementById('plan-events-empty')?.remove();
      rowsEl.insertAdjacentHTML('beforeend', renderPayoutEventsRowHtml(nextEv, cur.length));
      cur.push(nextEv);
      state.planModal.draft.payout_events = cur;
      rebindEventRemoveButtons();
    });

    document.getElementById('plan-event-add-extend-btn')?.addEventListener('click', () => {
      const rowsEl = document.getElementById('plan-events-rows');
      if (!rowsEl || !state.planModal) return;
      const durType = String(document.getElementById('plan-duration-type')?.value || 'LIFETIME');
      if (durType !== 'FIXED_YEARS') {
        window.MinEkonomiApp.toast('Förlängning kan endast läggas till på tidsbegränsade uttag (antal år).', 'warning');
        return;
      }
      const cur = syncEventsDraftFromDom();
      const baseYm = String(document.getElementById('plan-start-month')?.value || '').trim();
      const durYrs = Number.parseInt(String(document.getElementById('plan-duration-years')?.value || '5'), 10) || 5;
      let defaultMonth = baseYm;
      if (baseYm && /^\d{4}-\d{2}$/.test(baseYm)) {
        const [yStr, mStr] = baseYm.split('-');
        defaultMonth = `${Number(yStr) + 1}-${mStr}`;
      }
      const nextEv = { type: 'EXTEND', effective_month: defaultMonth, new_remaining_years: Math.max(durYrs, 10) };
      document.getElementById('plan-events-empty')?.remove();
      rowsEl.insertAdjacentHTML('beforeend', renderPayoutEventsRowHtml(nextEv, cur.length));
      cur.push(nextEv);
      state.planModal.draft.payout_events = cur;
      rebindEventRemoveButtons();
    });

    const syncScheduleDraftFromDom = () => {
      const rowsEl = document.getElementById('plan-schedule-rows');
      if (!rowsEl || !state.planModal) return [];
      const list = [];
      rowsEl.querySelectorAll('[data-sched-row]').forEach((rowEl) => {
        const mInp = rowEl.querySelector('[data-sched-month]');
        const pSel = rowEl.querySelector('[data-sched-pct]');
        list.push({
          start_month: String(mInp?.value || '').trim(),
          payout_pct: Number(pSel?.value ?? 100),
        });
      });
      state.planModal.draft.payout_schedule = list;
      return list;
    };

    const rebindScheduleRemoveButtons = () => {
      const rowsEl = document.getElementById('plan-schedule-rows');
      if (!rowsEl) return;
      rowsEl.querySelectorAll('[data-sched-remove]').forEach((btn) => {
        btn.onclick = () => {
          const rowEl = btn.closest('[data-sched-row]');
          if (rowEl) rowEl.remove();
          const left = syncScheduleDraftFromDom();
          if (left.length === 0) {
            rowsEl.innerHTML = '<p id="plan-schedule-empty" class="text-[11px] text-blue-900/70">Inget flerstegsschema angivet — vanliga <em>Uttagsstart (YYYY-MM)</em> med 100 % används.</p>';
          }
        };
      });
    };
    rebindScheduleRemoveButtons();

    document.getElementById('plan-schedule-add-btn')?.addEventListener('click', () => {
      const rowsEl = document.getElementById('plan-schedule-rows');
      if (!rowsEl || !state.planModal) return;
      const cur = syncScheduleDraftFromDom();
      let defaultMonth = String(document.querySelector('#pension-plan-form [name="payout_start_month"]')?.value || '');
      if (cur.length > 0 && cur[cur.length - 1].start_month && /^\d{4}-\d{2}$/.test(cur[cur.length - 1].start_month)) {
        const [yStr, mStr] = cur[cur.length - 1].start_month.split('-');
        const nextYr = Number(yStr) + 1;
        defaultMonth = `${nextYr}-${mStr}`;
      }
      const nextStep = { start_month: defaultMonth, payout_pct: cur.length === 0 ? 25 : 100 };
      const emptyNote = document.getElementById('plan-schedule-empty');
      if (emptyNote) emptyNote.remove();
      rowsEl.insertAdjacentHTML('beforeend', renderScheduleRowHtml(nextStep, cur.length));
      cur.push(nextStep);
      state.planModal.draft.payout_schedule = cur;
      rebindScheduleRemoveButtons();
    });

    document.getElementById('pension-plan-form')?.addEventListener('submit', async (e) => {
      e.preventDefault();
      if (!state.planModal) return;
      const fd = new FormData(e.target);
      const durType = String(fd.get('payout_duration_type') || 'LIFETIME');
      const retRaw = fd.get('expected_annual_return_pct');
      const selContrib = String(fd.get('contribution_select') || 'NONE');
      const contribMode = selContrib === 'ITPK_PRESET' ? 'SALARY_PCT' : selContrib;
      const pctValRaw = String(fd.get('contribution_salary_pct') || '').trim();
      const cat = String(fd.get('pension_category') || 'OCCUPATIONAL');
      const sub = String(fd.get('pension_subtype') || 'FUND');
      const payoutSchedule = cat === 'PUBLIC'
        ? syncScheduleDraftFromDom().filter((s) => s.start_month !== '')
        : [];
      const payoutEvents = cat !== 'PUBLIC'
        ? syncEventsDraftFromDom().filter((ev) => (ev.type === 'PAUSE' ? ev.start_month !== '' : ev.effective_month !== ''))
        : [];
      const startYmVal = String(fd.get('payout_start_month') || '').trim();
      const durYearsVal = durType === 'FIXED_YEARS' ? (Number(fd.get('payout_duration_years') || 0) || null) : null;

      // Klientspärr mot förkortning (2025 års regler — serverspärren validerar också med 422)
      if (cat !== 'PUBLIC' && durType === 'FIXED_YEARS' && durYearsVal && startYmVal && /^\d{4}-\d{2}$/.test(startYmVal)) {
        const ymToI = (ym) => {
          const [yy, mm] = ym.split('-').map(Number);
          return yy * 12 + (mm - 1);
        };
        const stI = ymToI(startYmVal);
        const pausedSet = new Set();
        payoutEvents.forEach((ev) => {
          if (ev.type === 'PAUSE' && /^\d{4}-\d{2}$/.test(ev.start_month) && ev.duration_months > 0) {
            const ps = ymToI(ev.start_month);
            for (let pi = ps; pi < ps + ev.duration_months; pi++) pausedSet.add(pi);
          }
        });
        const extList = payoutEvents
          .filter((ev) => ev.type === 'EXTEND' && /^\d{4}-\d{2}$/.test(ev.effective_month))
          .sort((a, b) => a.effective_month.localeCompare(b.effective_month));
        if (extList.length > 0) {
          let remM = durYearsVal * 12;
          let cursor = stI;
          for (const ex of extList) {
            const exI = ymToI(ex.effective_month);
            while (cursor < exI) {
              if (!pausedSet.has(cursor) && remM > 0) remM--;
              cursor++;
            }
            if (ex.new_remaining_years * 12 < remM) {
              window.MinEkonomiApp.toast(
                `Uttagstiden får inte förkortas (2025 års regler). Vid ${ex.effective_month} återstår ${remM} månader (${(remM / 12).toFixed(1).replace('.', ',')} år).`,
                'error'
              );
              return;
            }
            remM = ex.new_remaining_years * 12;
          }
        }
      }

      const body = {
        account_id: state.planModal.account.id,
        scenario_id: state.planModal.scenarioId || null,
        pension_category: cat,
        pension_subtype: sub,
        expected_annual_return_pct: (retRaw !== null && String(retRaw).trim() !== '') ? String(retRaw).trim() : '2.10',
        payout_start_month: startYmVal || null,
        payout_duration_type: durType,
        payout_duration_years: durYearsVal,
        divisor_override: String(fd.get('divisor_override') || '').trim() || null,
        fixed_monthly_payout_sek: String(fd.get('fixed_monthly_payout_sek') || '').trim() || null,
        is_tax_free_payout: fd.get('is_tax_free_payout') ? 1 : 0,
        capital_fee_pct: String(fd.get('capital_fee_pct') || '').trim() || '0.000',
        fixed_annual_fee_sek: String(fd.get('fixed_annual_fee_sek') || '').trim() || '0.00',
        has_repayment_protection: fd.get('has_repayment_protection') ? 1 : 0,
        forecast_rate_pct: sub === 'TRADITIONAL' ? (String(fd.get('forecast_rate_pct') || '').trim() || null) : null,
        guaranteed_monthly_sek: sub === 'TRADITIONAL' ? (String(fd.get('guaranteed_monthly_sek') || '').trim() || null) : null,
        contribution_mode: contribMode,
        contribution_monthly_sek: contribMode === 'FIXED_MONTHLY' ? (String(fd.get('contribution_monthly_sek') || '').trim() || null) : null,
        contribution_salary_pct: contribMode === 'SALARY_PCT' ? (pctValRaw || (selContrib === 'ITPK_PRESET' ? '2.000' : null)) : null,
        contribution_end_month: contribMode !== 'NONE' ? (String(fd.get('contribution_end_month') || '').trim() || null) : null,
        target_monthly_pension_sek: contribMode === 'DEFINED_BENEFIT_TARGET' ? (String(fd.get('target_monthly_pension_sek') || '').trim() || null) : null,
        payout_schedule: payoutSchedule,
        payout_events: payoutEvents,
      };
      state.planModal.saving = true;
      render({ animateCharts: false });
      try {
        await window.MinEkonomiApp.apiFetch('/api/pension/plan.php', {
          method: 'POST',
          body,
        });
        state.planModal = null;
        window.MinEkonomiApp.toast('Uttagsplanen sparades — prognosen uppdateras.', 'success');
        if (state.activeTab === 'projection') {
          await reloadProjection();
          window.MinEkonomiApp.apiFetch(buildOverviewUrl()).then((res) => {
            if (res?.data) state.overview = res.data;
          }).catch(() => {});
        } else {
          await loadAll();
        }
      } catch (err) {
        if (state.planModal) state.planModal.saving = false;
        window.MinEkonomiApp.toast(err.message || 'Kunde inte spara uttagsplanen.', 'error');
        render({ animateCharts: false });
      }
    });

    document.getElementById('pension-isin-form')?.addEventListener('submit', async (e) => {
      e.preventDefault();
      if (!state.isinModal) return;
      const fd = new FormData(e.target);
      state.isinModal.saving = true;
      render();
      try {
        await window.MinEkonomiApp.apiFetch('/api/pension/fund-isin.php', {
          method: 'POST',
          body: {
            family_asset_id: Number(state.isinModal.holding.id),
            isin: String(fd.get('isin') || '').trim().toUpperCase(),
            yahoo_symbol: String(fd.get('yahoo_symbol') || '').trim(),
          },
        });
        state.isinModal = null;
        window.MinEkonomiApp.toast('ISIN sparat — fonden ingår nu i den dagliga kurssynken.', 'success');
        await loadAll();
      } catch (err) {
        if (state.isinModal) state.isinModal.saving = false;
        window.MinEkonomiApp.toast(err.message || 'Kunde inte spara ISIN.', 'error');
        render();
      }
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
    if (state.allAbort) {
      try { state.allAbort.abort(); } catch { /* Ignorera */ }
      state.allAbort = null;
    }
    if (state.ovAbort) {
      try { state.ovAbort.abort(); } catch { /* Ignorera */ }
      state.ovAbort = null;
    }
    if (state.projAbort) {
      try { state.projAbort.abort(); } catch { /* Ignorera */ }
      state.projAbort = null;
    }
    destroyCharts();
    state.container = container;
    state.snapshotModal = null;
    state.createAccountModal = null;
    state.planModal = null;
    state.isinModal = null;
    state.scenarioModal = null;
    state.optimizerModal = null;
    state.overview = null;
    state.grantsData = null;
    state.projection = null;
    state.overviewError = null;
    state.grantsError = null;
    state.projectionError = null;
    state.hasRenderedOverviewCharts = false;
    state.hasRenderedProjectionChart = false;
    loadAll();
  }

  return { mount };
})();
