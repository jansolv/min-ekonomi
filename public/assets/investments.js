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
    periodFilter: 'ALL', // 1D | 1V | 1M | YTD | 1Y | ALL | CUSTOM
    compareDate: '',
    valueDate: '',
    perfCurveMode: 'rebased', // 'rebased' | 'cumulative'
    chartPreset: 'ALL',
    chartStartDate: '',
    chartEndDate: '',
    chartDetached: false,
    accountsViewMode: (typeof window !== 'undefined' && window.innerWidth < 768) ? 'cards' : 'table',
    holdingsViewMode: (typeof window !== 'undefined' && window.innerWidth < 768) ? 'cards' : 'table',
    allocationIncludeCash: true,
    valueCreationMode: 'total', // 'total' | 'yearly'
    mobileFilterExpanded: false,
    mobileChartFilterExpanded: false,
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
    loadAbort: null,
    loadSeq: 0,
    hasRenderedCharts: false,
    chartToggles: {
      gav: true,
      ma50: true,
      ma200: false,
      trades: true,
    },
    valuationBandMode: 'off', // 'off' | 'latest' | 'step'
    assetModal: null, // null | { mode: 'create' | 'edit', asset: obj | null }
    costBasisModal: null, // null | { tx, lastEdited: 'total' | 'unit', saving: false }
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
    ['1D', '1D'],
    ['1V', '1V'],
    ['1M', '1M'],
    ['YTD', 'YTD'],
    ['1Y', '1Å'],
    ['ALL', 'Allt'],
  ];

  let sliderFetchTimer = null;

  function todayIso() {
    const d = new Date();
    const y = d.getFullYear();
    const m = String(d.getMonth() + 1).padStart(2, '0');
    const day = String(d.getDate()).padStart(2, '0');
    return `${y}-${m}-${day}`;
  }

  function shiftDateIso(isoDate, deltaDays, minBound, maxBound) {
    const baseMs = Date.parse(`${isoDate}T12:00:00Z`);
    if (Number.isNaN(baseMs)) return isoDate;
    let ms = baseMs + deltaDays * 86400000;
    if (minBound) {
      const minMs = Date.parse(`${minBound}T12:00:00Z`);
      if (Number.isFinite(minMs) && ms < minMs) ms = minMs;
    }
    if (maxBound) {
      const maxMs = Date.parse(`${maxBound}T12:00:00Z`);
      if (Number.isFinite(maxMs) && ms > maxMs) ms = maxMs;
    }
    return new Date(ms).toISOString().slice(0, 10);
  }

  function getHistoryBounds(data) {
    const tm = data?.timeline_meta || {};
    const perfLabels = data?.performance_series?.full_series?.labels || data?.performance_series?.labels || [];
    const fallbackMax = perfLabels.length > 0 ? perfLabels[perfLabels.length - 1] : todayIso();
    const fallbackMin = perfLabels.length > 0 ? perfLabels[0] : fallbackMax;
    const min = tm.min_history_date || fallbackMin || todayIso();
    const maxRaw = tm.max_history_date || tm.latest_available_date || fallbackMax || min;
    const max = maxRaw >= min ? maxRaw : min;
    return { min, max };
  }

  function getTimelinePresets(data, valDateOverride) {
    const bounds = getHistoryBounds(data);
    const valDate = valDateOverride || state.valueDate || data?.timeline_meta?.value_date || bounds.max;
    const serverPresets = data?.timeline_meta?.presets;
    if (Array.isArray(serverPresets) && serverPresets.length > 0 && !valDateOverride) {
      return serverPresets;
    }
    const yr = String(valDate).slice(0, 4);
    const clamp = (dt) => (dt < bounds.min ? bounds.min : (dt > valDate ? valDate : dt));
    return [
      { id: '1D', label: '1D', compare_date: clamp(shiftDateIso(valDate, -1, bounds.min, valDate)) },
      { id: '1V', label: '1V', compare_date: clamp(shiftDateIso(valDate, -7, bounds.min, valDate)) },
      { id: '1M', label: '1M', compare_date: clamp(shiftDateIso(valDate, -30, bounds.min, valDate)) },
      { id: 'YTD', label: 'YTD', compare_date: clamp(`${yr}-01-01`) },
      { id: '1Y', label: '1Å', compare_date: clamp(shiftDateIso(valDate, -365, bounds.min, valDate)) },
      { id: 'ALL', label: 'Allt', compare_date: bounds.min },
    ];
  }

  function getTimelineScale(data) {
    const bounds = getHistoryBounds(data);
    const minIso = bounds.min;
    const maxIso = bounds.max;
    const minMs = Date.parse(`${minIso}T12:00:00Z`);
    const maxMs = Date.parse(`${maxIso}T12:00:00Z`);
    const totalDays = Number.isFinite(minMs) && Number.isFinite(maxMs) && maxMs > minMs
      ? Math.round((maxMs - minMs) / 86400000)
      : 0;

    const dateToDay = (isoDate) => {
      if (totalDays <= 0 || !isoDate) return 0;
      const ms = Date.parse(`${isoDate}T12:00:00Z`);
      if (!Number.isFinite(ms)) return 0;
      return Math.max(0, Math.min(totalDays, Math.round((ms - minMs) / 86400000)));
    };

    const dayToDate = (dayOffset) => {
      if (totalDays <= 0) return minIso;
      const clamped = Math.max(0, Math.min(totalDays, Math.round(Number(dayOffset) || 0)));
      return new Date(minMs + clamped * 86400000).toISOString().slice(0, 10);
    };

    const cmpDate = state.compareDate || data?.timeline_meta?.compare_date || minIso;
    const valDate = state.valueDate || data?.timeline_meta?.value_date || maxIso;
    const startDay = dateToDay(cmpDate);
    const endDay = Math.max(startDay, dateToDay(valDate));
    const startPct = totalDays > 0 ? (startDay / totalDays) * 100 : 0;
    const endPct = totalDays > 0 ? (endDay / totalDays) * 100 : 100;

    return { minIso, maxIso, cmpDate, valDate, totalDays, startDay, endDay, startPct, endPct, dateToDay, dayToDate };
  }

  function applyDualSliderVisuals(container, startDay, endDay, totalDays, activeThumb) {
    if (!container) return;
    const startPct = totalDays > 0 ? (startDay / totalDays) * 100 : 0;
    const endPct = totalDays > 0 ? (endDay / totalDays) * 100 : 100;
    const widthPct = Math.max(0, endPct - startPct);

    const fill = container.querySelector('#inv-timeline-active-range');
    if (fill) {
      fill.style.left = `${startPct.toFixed(4)}%`;
      fill.style.width = `${widthPct.toFixed(4)}%`;
      fill.style.minWidth = widthPct > 0 ? '4px' : '0px';
    }

    const startInp = container.querySelector('#inv-timeline-slider-start');
    const endInp = container.querySelector('#inv-timeline-slider-end');
    if (startInp && endInp) {
      let startZ = 20;
      let endZ = 25;
      if (startPct >= 90) {
        startZ = 35;
        endZ = 25;
      } else if (endPct <= 10) {
        startZ = 20;
        endZ = 35;
      }
      if (activeThumb === 'start') {
        startZ = 40;
        endZ = 25;
      } else if (activeThumb === 'end') {
        endZ = 40;
        startZ = 25;
      }
      startInp.style.zIndex = String(startZ);
      endInp.style.zIndex = String(endZ);
    }
  }

  function slicePerformanceSeries(series, startDate, endDate, curveMode) {
    const empty = {
      labels: [],
      portfolio_pct: [],
      omxspi_pct: [],
      portfolio_return_pct: null,
      omxspi_return_pct: null,
      start_date: null,
      end_date: null,
    };
    if (!series) return empty;

    const full = series.full_series && Array.isArray(series.full_series.labels) && series.full_series.labels.length > 0
      ? series.full_series
      : series;

    const toPctArr = (pctArr, idxArr) => {
      if (Array.isArray(pctArr) && pctArr.length > 0) {
        return pctArr.map((v) => (v !== null && Number.isFinite(Number(v)) ? Number(v) : 0));
      }
      return (Array.isArray(idxArr) ? idxArr : []).map((v) =>
        (v !== null && Number.isFinite(Number(v)) ? Number((Number(v) - 100).toFixed(2)) : 0)
      );
    };

    if (curveMode === 'cumulative') {
      const labels = Array.isArray(full.labels) ? full.labels : [];
      const pArr = toPctArr(full.portfolio_pct, full.portfolio_index);
      const oArr = toPctArr(full.omxspi_pct, full.omxspi_index);
      return {
        labels,
        portfolio_pct: pArr,
        omxspi_pct: oArr,
        portfolio_return_pct: labels.length >= 2 ? String(pArr[pArr.length - 1].toFixed(2)) : null,
        omxspi_return_pct: labels.length >= 2 ? String(oArr[oArr.length - 1].toFixed(2)) : null,
        start_date: labels[0] || null,
        end_date: labels.length > 0 ? labels[labels.length - 1] : null,
      };
    }

    if (!state.chartDetached && Array.isArray(series.labels) && series.labels.length > 0) {
      return {
        labels: series.labels,
        portfolio_pct: toPctArr(series.portfolio_pct, series.portfolio_index),
        omxspi_pct: toPctArr(series.omxspi_pct, series.omxspi_index),
        portfolio_return_pct: series.portfolio_return_pct ?? null,
        omxspi_return_pct: series.omxspi_return_pct ?? null,
        start_date: series.start_date || series.labels[0] || null,
        end_date: series.end_date || series.labels[series.labels.length - 1] || null,
      };
    }

    const fullLabels = Array.isArray(full.labels) ? full.labels : [];
    const fullPort = toPctArr(full.portfolio_pct, full.portfolio_index);
    const fullOmx = toPctArr(full.omxspi_pct, full.omxspi_index);
    if (fullLabels.length === 0) return empty;

    let startIdx = 0;
    for (let i = 0; i < fullLabels.length; i++) {
      if (!startDate || fullLabels[i] <= startDate) {
        startIdx = i;
      } else {
        break;
      }
    }
    let endIdx = fullLabels.length - 1;
    if (endDate) {
      for (let i = fullLabels.length - 1; i >= 0; i--) {
        if (fullLabels[i] <= endDate) {
          endIdx = i;
          break;
        }
      }
    }
    if (endIdx < startIdx) endIdx = startIdx;

    const labels = fullLabels.slice(startIdx, endIdx + 1);
    const basePortFactor = 1 + (fullPort[startIdx] / 100);
    const baseOmxFactor = 1 + (fullOmx[startIdx] / 100);

    const rebase = (arr, baseFactor) => arr.slice(startIdx, endIdx + 1).map((val) => {
      if (!(baseFactor > 0)) return 0;
      const pct = (((1 + (val / 100)) / baseFactor) - 1) * 100;
      return Number(pct.toFixed(2));
    });

    const pArr = rebase(fullPort, basePortFactor);
    const oArr = rebase(fullOmx, baseOmxFactor);
    return {
      labels,
      portfolio_pct: pArr,
      omxspi_pct: oArr,
      portfolio_return_pct: labels.length >= 2 ? String(pArr[pArr.length - 1].toFixed(2)) : null,
      omxspi_return_pct: labels.length >= 2 ? String(oArr[oArr.length - 1].toFixed(2)) : null,
      start_date: labels[0] || null,
      end_date: labels.length > 0 ? labels[labels.length - 1] : null,
    };
  }

  function findSelectedAccount(accounts) {
    if (!state.accountId) return null;
    return (accounts || []).find((a) => String(a.id) === String(state.accountId)) || null;
  }

  function formatAccountLabel(acc) {
    if (!acc) return '';
    return acc.account_number_masked
      ? `${acc.display_name} (${acc.account_number_masked})`
      : String(acc.display_name || '');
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

  function renderReconciledBadgeHtml(status, note) {
    const title = note ? ` title="${esc(note)}"` : '';
    if (status === 'OK') {
      return `<span${title} class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[10.5px] font-semibold badge-positive whitespace-nowrap">✓ Avstämd</span>`;
    }
    if (status === 'DISCREPANCY') {
      return `<span${title} class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[10.5px] font-semibold badge-negative whitespace-nowrap">Avvikelse</span>`;
    }
    return `<span${title} class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[10.5px] font-semibold badge-neutral whitespace-nowrap">Kontroll</span>`;
  }

  function formatSignedPts(value, decimals = 1) {
    if (value === null || value === undefined || value === '') return '—';
    const num = Number.parseFloat(String(value));
    if (!Number.isFinite(num)) return '—';
    const rounded = Number(num.toFixed(decimals));
    const norm = Math.abs(rounded) === 0 ? 0 : rounded;
    const sign = norm > 0 ? '+' : (norm < 0 ? '\u2212' : '');
    return `${sign}${Math.abs(norm).toFixed(decimals).replace('.', ',')} %-enh`;
  }

  function renderTimelinePanel(data, compact) {
    const scale = getTimelineScale(data);
    const presets = getTimelinePresets(data);
    const widthPct = Math.max(0, scale.endPct - scale.startPct);
    const summaryText = `Jmf: ${scale.cmpDate} · Värde: ${scale.valDate}`;

    const presetBtns = presets.map((p) => {
      const active = state.periodFilter === p.id;
      const cls = active
        ? 'bg-teal-700 text-white border-teal-700 shadow-sm'
        : 'bg-white text-slate-600 border-slate-200 hover:bg-slate-50 hover:text-slate-900';
      return `<button type="button" data-inv-period="${esc(p.id)}" data-compare-date="${esc(p.compare_date)}"
        class="${compact ? 'min-h-[38px] px-2.5' : 'min-h-[36px] px-3'} py-1 text-xs font-semibold rounded-lg border transition-colors whitespace-nowrap ${cls}">
        ${esc(p.label)}
      </button>`;
    }).join('');

    return `
      <div class="rounded-xl border border-slate-200 bg-white ${compact ? 'p-3' : 'p-4 sm:p-5'} min-w-0 max-w-full">
        ${compact ? `
          <button type="button" id="inv-toggle-mobile-period" aria-expanded="${state.mobileFilterExpanded ? 'true' : 'false'}"
            class="w-full min-h-[42px] flex items-center justify-between gap-2 text-left rounded-lg px-1 py-0.5 hover:bg-slate-50">
            <span class="text-xs text-slate-600 tabular-nums truncate">${esc(summaryText)}</span>
            <span class="shrink-0 rounded-md border border-slate-200 bg-slate-50 px-2.5 py-1 text-xs font-semibold text-teal-700 whitespace-nowrap">
              ${state.mobileFilterExpanded ? 'Dölj ▴' : 'Ändra period ▾'}
            </span>
          </button>
        ` : ''}

        <div id="inv-period-controls" class="${compact && !state.mobileFilterExpanded ? 'hidden' : 'flex'} ${compact ? 'pt-3 mt-2 border-t border-slate-100' : ''} flex-col xl:flex-row xl:items-end justify-between gap-4 min-w-0">
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 flex-1 max-w-md min-w-0">
            <div class="min-w-0">
              <label for="inv-compare-date" class="block text-[11px] font-medium uppercase tracking-wider text-slate-500 mb-1">Jmf datum</label>
              <input id="inv-compare-date" type="date" value="${esc(scale.cmpDate)}" min="${esc(scale.minIso)}" max="${esc(scale.valDate)}"
                class="w-full min-h-[40px] rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-sm tabular-nums text-slate-900 focus:border-teal-600 focus:outline-none focus:ring-2 focus:ring-teal-600/15">
            </div>
            <div class="min-w-0">
              <label for="inv-value-date" class="block text-[11px] font-medium uppercase tracking-wider text-slate-500 mb-1">Värde datum</label>
              <input id="inv-value-date" type="date" value="${esc(scale.valDate)}" min="${esc(scale.cmpDate)}" max="${esc(scale.maxIso)}"
                class="w-full min-h-[40px] rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-sm tabular-nums text-slate-900 focus:border-teal-600 focus:outline-none focus:ring-2 focus:ring-teal-600/15">
            </div>
          </div>

          <div class="min-w-0">
            <span class="block text-[11px] font-medium uppercase tracking-wider text-slate-500 mb-1">Snabbval period</span>
            <div class="flex flex-wrap items-center gap-1.5" role="group" aria-label="Snabbval period">
              ${presetBtns}
            </div>
          </div>
        </div>

        ${compact ? '' : `
          <div class="hidden md:block md:mt-4 rounded-xl bg-slate-50/90 border border-slate-200/70 px-3.5 py-2.5 space-y-1.5 min-w-0 max-w-full">
            <div class="flex flex-wrap items-center justify-between gap-2 text-xs min-w-0">
              <div class="flex flex-wrap items-center gap-2 min-w-0">
                <span class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Tidslinje (Jmf → Värde)</span>
                <span id="inv-timeline-range-readout" class="font-semibold tabular-nums text-slate-800">
                  ${esc(scale.cmpDate)} – ${esc(scale.valDate)}
                </span>
              </div>
              <span class="text-[11px] text-slate-400">Dra i handtagen för att ändra jämförelseperiod</span>
            </div>
            <div class="flex items-center gap-3 min-w-0">
              <span class="text-[10.5px] text-slate-400 tabular-nums shrink-0">${esc(scale.minIso)}</span>
              <div class="dual-range-wrap flex-1 min-w-0">
                <div class="dual-range-track">
                  <div id="inv-timeline-active-range" class="dual-range-fill"
                    style="left: ${scale.startPct.toFixed(4)}%; width: ${widthPct.toFixed(4)}%; min-width: ${widthPct > 0 ? '4px' : '0px'};"></div>
                </div>
                <input id="inv-timeline-slider-start" type="range" min="0" max="${scale.totalDays}" step="1" value="${scale.startDay}"
                  ${scale.totalDays === 0 ? 'disabled' : ''} aria-label="Jmf datum (vänster handtag)" title="Jmf datum: ${esc(scale.cmpDate)}" class="dual-range-input">
                <input id="inv-timeline-slider-end" type="range" min="0" max="${scale.totalDays}" step="1" value="${scale.endDay}"
                  ${scale.totalDays === 0 ? 'disabled' : ''} aria-label="Värde datum (höger handtag)" title="Värde datum: ${esc(scale.valDate)}" class="dual-range-input">
              </div>
              <span class="text-[10.5px] text-slate-400 tabular-nums shrink-0">${esc(scale.maxIso)}</span>
            </div>
          </div>
        `}
      </div>
    `;
  }

  function renderFiveKpiCards(data, compact) {
    const kpis = data.kpis || {};
    const accounts = data.accounts_matrix || [];
    const scale = getTimelineScale(data);
    const cmpShort = scale.cmpDate;
    const valShort = scale.valDate;

    const totalDeltaSek = kpis.portfolio_value_delta_sek;
    const totalDeltaPct = kpis.portfolio_value_delta_pct;
    const holdDeltaSek = kpis.holdings_value_delta_sek;
    const holdDeltaPct = kpis.holdings_value_delta_pct;
    const cashDeltaSek = kpis.cash_delta_sek;
    const accumSek = kpis.total_return_accum_sek ?? kpis.unrealized_pnl_sek ?? '0.00';
    const accumPct = kpis.total_return_accum_pct ?? kpis.unrealized_pnl_pct ?? '0.00';
    const periodRetSek = kpis.period_return_sek ?? '0.00';
    const periodRetPct = kpis.period_return_pct ?? data.performance_series?.portfolio_return_pct ?? null;
    const omxRetPct = kpis.period_omxspi_return_pct ?? data.performance_series?.omxspi_return_pct ?? null;
    const alphaPts = kpis.alpha_vs_omxspi_pct_pts ?? null;

    const alphaNum = alphaPts !== null && alphaPts !== undefined ? Number.parseFloat(String(alphaPts)) : null;
    const alphaBadgeCls = alphaNum === null ? 'badge-neutral' : (alphaNum > 0.2 ? 'badge-positive' : (alphaNum < -0.2 ? 'badge-negative' : 'badge-neutral'));
    const alphaBadgeLbl = alphaNum === null ? 'Neutral' : (alphaNum > 0.2 ? 'Positiv' : (alphaNum < -0.2 ? 'Negativ' : 'Neutral'));

    const holdPctNum = holdDeltaPct !== null && holdDeltaPct !== undefined ? Number.parseFloat(String(holdDeltaPct)) : null;
    const holdBadgeCls = holdPctNum === null ? 'badge-neutral' : (holdPctNum > 0 ? 'badge-positive' : (holdPctNum < 0 ? 'badge-negative' : 'badge-neutral'));

    const accumNum = Number.parseFloat(String(accumSek || '0'));
    const accumBadgeCls = accumNum > 0 ? 'badge-positive' : (accumNum < 0 ? 'badge-negative' : 'badge-neutral');

    const deltaLine = (sekVal, pctVal) => {
      if (sekVal === null || sekVal === undefined) {
        return `<span class="text-slate-400">Saknar jmf-punkt</span>`;
      }
      const cls = pctClass(sekVal);
      const pctSuffix = pctVal !== null && pctVal !== undefined ? ` (${formatPct(pctVal, 1)})` : '';
      return `<span class="${cls}">Sedan ${esc(cmpShort)}: ${formatSignedKr(sekVal, 0)}${pctSuffix}</span>`;
    };

    const gridCls = compact ? 'grid grid-cols-2 gap-2.5' : 'grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3.5';
    const cardPad = compact ? 'rounded-2xl p-3.5' : 'rounded-xl p-4 sm:p-5';
    const valSize = compact ? 'text-lg' : 'text-[22px]';

    return `
      <div class="${gridCls}">
        <!-- 1. TOTALT PORTFÖLJVÄRDE -->
        <article class="${cardPad} border border-slate-200 bg-white flex flex-col justify-between gap-2 min-w-0">
          <div class="flex items-start justify-between gap-2 min-w-0">
            <span class="text-[11px] font-medium uppercase tracking-wider text-slate-500 leading-snug">Totalt portföljvärde</span>
            ${kpis.all_reconciled
              ? '<span class="shrink-0 rounded-full px-2 py-0.5 text-[10px] font-semibold badge-positive whitespace-nowrap">Avstämd</span>'
              : '<span class="shrink-0 rounded-full px-2 py-0.5 text-[10px] font-semibold badge-neutral whitespace-nowrap">Kontroll</span>'}
          </div>
          <div class="${valSize} font-bold tracking-tight tabular-nums text-slate-900 truncate">${formatKr(kpis.total_portfolio_value_sek || 0, 0)}</div>
          <div class="space-y-0.5 min-w-0">
            <p class="text-[11px] font-medium tabular-nums truncate">${deltaLine(totalDeltaSek, totalDeltaPct)}</p>
            <p class="text-[11px] text-slate-500 truncate tabular-nums">Innehav + kassa · ${esc(valShort)}</p>
          </div>
        </article>

        <!-- 2. INNEHAVSVÄRDE -->
        <article class="${cardPad} border border-slate-200 bg-white flex flex-col justify-between gap-2 min-w-0">
          <div class="flex items-start justify-between gap-2 min-w-0">
            <span class="text-[11px] font-medium uppercase tracking-wider text-slate-500 leading-snug">Innehavsvärde</span>
            ${holdPctNum !== null
              ? `<span class="shrink-0 rounded-full px-2 py-0.5 text-[10px] font-semibold tabular-nums whitespace-nowrap ${holdBadgeCls}">${formatPct(holdDeltaPct, 1)}</span>`
              : ''}
          </div>
          <div class="${valSize} font-bold tracking-tight tabular-nums text-slate-900 truncate">${formatKr(kpis.total_market_value_sek || 0, 0)}</div>
          <div class="space-y-0.5 min-w-0">
            <p class="text-[11px] font-medium tabular-nums truncate">${deltaLine(holdDeltaSek, null)}</p>
            <p class="text-[11px] text-slate-500 truncate tabular-nums">${esc(String(kpis.invested_share_pct ?? '0.0').replace('.', ','))} % av totalt · ${kpis.active_holdings_count || 0} aktiva innehav</p>
          </div>
        </article>

        <!-- 3. KASSA / KONTOSALDO -->
        <article class="${cardPad} border border-slate-200 bg-white flex flex-col justify-between gap-2 min-w-0">
          <div class="flex items-start justify-between gap-2 min-w-0">
            <span class="text-[11px] font-medium uppercase tracking-wider text-slate-500 leading-snug">Kassa / Kontosaldo</span>
          </div>
          <div class="${valSize} font-bold tracking-tight tabular-nums text-slate-900 truncate">${formatKr(kpis.cash_balance_sek || 0, 0)}</div>
          <div class="space-y-0.5 min-w-0">
            <p class="text-[11px] font-medium tabular-nums truncate">${deltaLine(cashDeltaSek, null)}</p>
            <p class="text-[11px] text-slate-500 truncate tabular-nums">${esc(String(kpis.cash_share_pct ?? '0.0').replace('.', ','))} % likviditet · ${accounts.length} konton</p>
          </div>
        </article>

        <!-- 4. TOTAL AVKASTNING SEK -->
        <article class="${cardPad} border border-slate-200 bg-white flex flex-col justify-between gap-2 min-w-0">
          <div class="flex items-start justify-between gap-2 min-w-0">
            <span class="text-[11px] font-medium uppercase tracking-wider text-slate-500 leading-snug">Total avkastning SEK</span>
            <span class="shrink-0 rounded-full px-2 py-0.5 text-[10px] font-semibold tabular-nums whitespace-nowrap ${accumBadgeCls}">${formatPct(accumPct, 1)}</span>
          </div>
          <div class="${valSize} font-bold tracking-tight tabular-nums truncate ${pctClass(accumSek)}">${formatSignedKr(accumSek, 0)}</div>
          <div class="space-y-0.5 min-w-0">
            <p class="text-[11px] font-medium tabular-nums truncate ${pctClass(periodRetSek)}">
              Period: ${formatSignedKr(periodRetSek, 0)}${periodRetPct !== null ? ` (${formatPct(periodRetPct, 1)})` : ''}
            </p>
            <p class="text-[11px] text-slate-500 truncate tabular-nums">Realiserat + orealiserat + utdelning</p>
          </div>
        </article>

        <!-- 5. BENCHMARK ALPHA VS. OMXSPI -->
        <article class="${cardPad} ${compact ? 'col-span-2' : ''} border border-slate-200 bg-white flex flex-col justify-between gap-2 min-w-0">
          <div class="flex items-start justify-between gap-2 min-w-0">
            <span class="text-[11px] font-medium uppercase tracking-wider text-slate-500 leading-snug">Benchmark Alpha vs. OMXSPI</span>
            <span class="shrink-0 rounded-full px-2 py-0.5 text-[10px] font-semibold whitespace-nowrap ${alphaBadgeCls}">${esc(alphaBadgeLbl)}</span>
          </div>
          <div class="${valSize} font-bold tracking-tight tabular-nums truncate ${alphaNum !== null ? pctClass(alphaNum) : 'text-slate-600'}">
            ${alphaNum !== null ? formatSignedPts(alphaNum, 1) : '—'}
          </div>
          <div class="space-y-0.5 min-w-0">
            <p class="text-[11px] font-medium tabular-nums truncate ${periodRetPct !== null ? pctClass(periodRetPct) : 'text-slate-500'}">
              Portfölj: ${periodRetPct !== null ? formatPct(periodRetPct, 1) : '—'}
            </p>
            <p class="text-[11px] text-slate-500 truncate tabular-nums">
              OMXSPI (${esc(cmpShort)}–nu): ${omxRetPct !== null ? formatPct(omxRetPct, 1) : 'Saknar data'}
            </p>
          </div>
        </article>
      </div>
    `;
  }

  function renderPerformanceSection(data, compact) {
    return `
      <section class="${compact ? 'rounded-2xl p-3.5' : 'rounded-xl p-5'} border border-slate-200 bg-white overflow-hidden min-w-0">
        <div id="inv-perf-head-slot" class="min-w-0">
          ${renderPerformanceHeaderInner(data, compact)}
        </div>
        <div id="portfolio-omxspi-chart" class="${compact ? 'h-56' : 'h-72'} w-full min-w-0"></div>
      </section>
    `;
  }

  function renderPerformanceHeaderInner(data, compact) {
    const accounts = data.accounts_matrix || [];
    const selectedAcc = findSelectedAccount(accounts);
    const bounds = getHistoryBounds(data);
    const scale = getTimelineScale(data);
    const isCumulative = state.perfCurveMode === 'cumulative';
    const chartStart = state.chartDetached && state.chartStartDate ? state.chartStartDate : scale.cmpDate;
    const chartEnd = state.chartDetached && state.chartEndDate ? state.chartEndDate : scale.valDate;
    const sliced = slicePerformanceSeries(data.performance_series, chartStart, chartEnd, state.perfCurveMode);
    const perfMeta = formatPerformanceMeta(sliced);
    const chartPresets = getTimelinePresets(data);

    const statusBadgeHtml = isCumulative
      ? '<span class="rounded-full border border-teal-200 bg-teal-50 px-2.5 py-0.5 text-[11px] font-medium text-teal-800 whitespace-nowrap">Ackumulerad sedan start</span>'
      : state.chartDetached
        ? `<div class="inline-flex items-center gap-1.5">
             <span class="rounded-full px-2.5 py-0.5 text-[11px] font-medium badge-neutral whitespace-nowrap">Egen period</span>
             <button type="button" id="inv-chart-sync-btn" class="rounded-md px-2 py-0.5 text-[11px] font-semibold text-teal-700 hover:bg-teal-50 whitespace-nowrap">Synka</button>
           </div>`
        : '<span class="rounded-full bg-slate-100 px-2.5 py-0.5 text-[11px] font-medium text-slate-500 whitespace-nowrap">Synkad med sidfilter (0 % vid Jmf)</span>';

    const accountPillHtml = selectedAcc
      ? `<button type="button" id="chart-clear-account-pill"
           class="inline-flex items-center gap-1.5 rounded-full border border-teal-300 bg-teal-50 px-2.5 py-0.5 text-[11px] font-semibold text-teal-900 hover:bg-teal-100 whitespace-nowrap"
           title="Klicka för att visa alla familjekonton i graf och tabell">
           <span>Konto: ${esc(formatAccountLabel(selectedAcc))}</span>
           <span aria-hidden="true" class="text-teal-700">✕</span>
         </button>`
      : '';

    const presetButtonsHtml = chartPresets.map((p) => {
      const active = !isCumulative && state.chartPreset === p.id;
      const cls = active
        ? 'bg-teal-700 text-white border-teal-700'
        : 'bg-white text-slate-600 border-slate-200 hover:bg-slate-100 hover:text-slate-900';
      return `<button type="button" data-chart-preset="${esc(p.id)}" data-chart-compare="${esc(p.compare_date)}"
        class="min-h-[34px] px-2.5 py-1 text-[11px] font-semibold rounded-md border transition-colors whitespace-nowrap ${cls}">
        ${esc(p.label)}
      </button>`;
    }).join('');

    const subtitle = perfMeta.startDate && perfMeta.endDate
      ? `${perfMeta.startDate} – ${perfMeta.endDate}${isCumulative ? ' · Ackumulerad utveckling' : ' · Omindexerad till 0,0 % vid startdatum'}`
      : 'Omindexerad till 0,0 % vid startdatum.';

    return `
        <div class="flex flex-col sm:flex-row sm:items-start justify-between gap-2.5 mb-3 min-w-0">
          <div class="min-w-0">
            <div class="flex flex-wrap items-center gap-2">
              <h2 class="${compact ? 'text-sm' : 'text-base'} font-semibold text-slate-900 tracking-tight">Historisk utveckling vs. OMXSPI</h2>
              ${statusBadgeHtml}
              ${accountPillHtml}
            </div>
            <p class="mt-0.5 text-xs text-slate-500 tabular-nums">${esc(subtitle)}</p>
          </div>

          <div class="flex flex-wrap items-center gap-3 shrink-0">
            ${perfMeta.portReturnPct !== null ? `
              <div class="hidden sm:flex items-center gap-3 text-xs tabular-nums">
                <span class="font-semibold ${pctClass(perfMeta.portReturnPct)}">${esc(selectedAcc ? selectedAcc.display_name : 'Portfölj')}: ${formatPct(perfMeta.portReturnPct)}</span>
                <span class="font-medium text-slate-500">OMXSPI: <span class="${pctClass(perfMeta.omxReturnPct)}">${formatPct(perfMeta.omxReturnPct)}</span></span>
              </div>
            ` : ''}
            <div class="inline-flex items-center rounded-lg border border-slate-200 bg-slate-50 p-0.5" role="group" aria-label="Kurvläge">
              <button type="button" data-perf-mode="rebased"
                class="min-h-[34px] px-3 py-1 text-xs font-semibold rounded-md transition-colors whitespace-nowrap ${!isCumulative ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-600 hover:text-slate-900'}">
                Vald period
              </button>
              <button type="button" data-perf-mode="cumulative"
                class="min-h-[34px] px-3 py-1 text-xs font-semibold rounded-md transition-colors whitespace-nowrap ${isCumulative ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-600 hover:text-slate-900'}">
                Sedan start
              </button>
            </div>
          </div>
        </div>

        ${!isCumulative ? `
          ${compact ? `
            <div class="mb-2.5">
              <button type="button" id="inv-toggle-mobile-chart-period" aria-expanded="${state.mobileChartFilterExpanded ? 'true' : 'false'}"
                class="inline-flex items-center gap-1.5 min-h-[38px] px-3 py-1 rounded-lg border border-slate-200 bg-slate-50 text-xs font-semibold text-slate-700">
                ${state.mobileChartFilterExpanded ? 'Dölj filter ▴' : 'Ändra grafperiod ▾'}
              </button>
            </div>
          ` : ''}
          <div id="inv-chart-period-panel" class="${compact && !state.mobileChartFilterExpanded ? 'hidden' : 'flex'} rounded-xl bg-slate-50/90 border border-slate-200/70 p-2.5 mb-3 flex-col lg:flex-row lg:items-center justify-between gap-2.5 min-w-0">
            <div class="flex flex-wrap items-center gap-1 min-w-0">${presetButtonsHtml}</div>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-2 lg:w-[340px] shrink-0">
              <label class="flex items-center gap-2 min-w-0">
                <span class="text-[11px] font-medium text-slate-500 uppercase tracking-wider shrink-0 w-9">Från</span>
                <input type="date" id="inv-chart-from" value="${esc(chartStart)}" min="${esc(bounds.min)}" max="${esc(chartEnd)}"
                  class="w-full min-h-[36px] rounded-md border border-slate-200 bg-white px-2 py-1 text-xs tabular-nums text-slate-800 focus:border-teal-600 focus:outline-none">
              </label>
              <label class="flex items-center gap-2 min-w-0">
                <span class="text-[11px] font-medium text-slate-500 uppercase tracking-wider shrink-0 w-9">Till</span>
                <input type="date" id="inv-chart-to" value="${esc(chartEnd)}" min="${esc(chartStart)}" max="${esc(bounds.max)}"
                  class="w-full min-h-[36px] rounded-md border border-slate-200 bg-white px-2 py-1 text-xs tabular-nums text-slate-800 focus:border-teal-600 focus:outline-none">
              </label>
            </div>
          </div>
        ` : ''}

        ${compact && perfMeta.portReturnPct !== null ? `
          <div class="mb-2 flex flex-wrap items-center gap-x-3 gap-y-0.5 text-[11px] tabular-nums">
            <span class="font-semibold ${pctClass(perfMeta.portReturnPct)}">${esc(selectedAcc ? selectedAcc.display_name : 'Portfölj')}: ${formatPct(perfMeta.portReturnPct)}</span>
            <span class="font-medium text-slate-500">OMXSPI: <span class="${pctClass(perfMeta.omxReturnPct)}">${formatPct(perfMeta.omxReturnPct)}</span></span>
          </div>
        ` : ''}
    `;
  }


  function renderAccountsMatrixSection(data, compact) {
    const accounts = data.accounts_matrix || [];
    const totals = data.accounts_matrix_totals || {};
    const viewMode = state.accountsViewMode === 'cards' ? 'cards' : 'table';
    const hasFilter = Boolean(state.accountId);
    const valColor = (v) => {
      const n = Number.parseFloat(String(v ?? '0'));
      if (!Number.isFinite(n) || n === 0) return 'text-slate-600';
      return n > 0 ? 'text-emerald-700' : 'text-rose-700';
    };

    const tableRowsHtml = accounts.map((a) => {
      const selected = String(state.accountId) === String(a.id);
      return `
        <tr data-select-account="${a.id}" tabindex="0" role="button" aria-pressed="${selected ? 'true' : 'false'}"
          class="cursor-pointer border-b border-slate-100 transition-colors ${selected ? 'row-selected bg-teal-50/70' : 'hover:bg-slate-50/80'}">
          <td class="sticky-col py-3 pl-3 pr-2.5 text-left whitespace-nowrap">
            <div class="flex items-center gap-1.5">
              ${selected ? '<span class="h-2 w-2 rounded-full bg-teal-600 shrink-0" aria-hidden="true"></span>' : ''}
              <div class="min-w-0">
                <div class="text-[12.5px] font-semibold ${selected ? 'text-teal-900' : 'text-slate-900'}">
                  ${esc(a.display_name)}
                  ${a.account_category === 'PENSION' ? `<span class="ml-1 inline-flex rounded-full border px-1.5 py-0.5 text-[9px] font-semibold ${a.is_owner ? 'border-teal-200 bg-teal-50 text-teal-800' : 'border-indigo-200 bg-indigo-50 text-indigo-800'}">${a.is_owner ? 'Pension · Mitt' : `Pension · ${esc(a.owner_name || 'Delat')}`}</span>` : ''}
                </div>
                <div class="text-[10.5px] text-slate-500 tabular-nums">
                  ${esc(a.institution || 'Avanza')}${a.account_number_masked ? ` · ${esc(a.account_number_masked)}` : ''} · ${a.holdings_count || 0} innehav
                </div>
              </div>
            </div>
          </td>
          <td class="py-3 px-2 text-right text-[12px] tabular-nums whitespace-nowrap text-slate-800">${formatKr(a.deposited_sek || 0, 0)}</td>
          <td class="py-3 px-2 text-right text-[12px] tabular-nums whitespace-nowrap text-slate-800">${formatKr(a.withdrawn_sek || 0, 0)}</td>
          <td class="py-3 px-2 text-right text-[12px] tabular-nums whitespace-nowrap text-slate-700">${formatSignedKr(a.transferred_sek || 0, 0)}</td>
          <td class="py-3 px-2 text-right text-[12px] tabular-nums whitespace-nowrap ${valColor(a.realized_sek ?? a.realized_pnl_sek)}">${formatSignedKr(a.realized_sek ?? a.realized_pnl_sek ?? 0, 0)}</td>
          <td class="py-3 px-2 text-right text-[12px] tabular-nums whitespace-nowrap ${valColor(a.dividends_sek)}">${formatSignedKr(a.dividends_sek || 0, 0)}</td>
          <td class="py-3 px-2 text-right text-[12px] tabular-nums whitespace-nowrap ${valColor(a.tax_fees_sek)}">${formatSignedKr(a.tax_fees_sek || 0, 0)}</td>
          <td class="py-3 px-2 text-right text-[12px] tabular-nums whitespace-nowrap ${valColor(a.interest_sek)}">${formatSignedKr(a.interest_sek || 0, 0)}</td>
          <td class="py-3 px-2 text-right text-[12px] tabular-nums whitespace-nowrap ${valColor(a.other_sek)}">${formatSignedKr(a.other_sek || 0, 0)}</td>
          <td class="py-3 px-2 text-right text-[12px] tabular-nums whitespace-nowrap text-slate-700">${formatKr(a.invested_sek ?? a.cost_basis_sek ?? 0, 0)}</td>
          <td class="py-3 px-2 text-right text-[12px] tabular-nums whitespace-nowrap">
            <div class="inline-flex flex-col items-end gap-0.5">
              <span class="font-medium text-slate-900">${formatKr(a.cash_balance_sek || 0, 0)}</span>
              ${renderReconciledBadgeHtml(a.reconciled_status || (a.is_reconciled ? 'OK' : 'WARNING'), a.reconciled_note || '')}
            </div>
          </td>
          <td class="py-3 px-2 text-right text-[12px] tabular-nums whitespace-nowrap font-medium text-slate-900">${formatKr(a.market_value_sek || 0, 0)}</td>
          <td class="py-3 pl-2 pr-3 text-right text-[12px] tabular-nums whitespace-nowrap font-bold text-slate-900">${formatKr(a.total_value_sek || 0, 0)}</td>
        </tr>
      `;
    }).join('');

    const totalRowHtml = `
      <tr data-clear-account-filter class="row-total bg-slate-100/90 font-semibold text-slate-900 border-t border-slate-200 ${hasFilter ? 'cursor-pointer hover:bg-slate-200/70' : ''}"
        ${hasFilter ? 'title="Klicka för att återställa till alla familjekonton"' : ''}>
        <td class="sticky-col py-3 pl-3 pr-2.5 text-left whitespace-nowrap">
          <div class="text-[12.5px] font-semibold text-slate-900">Totalt</div>
          <div class="text-[10px] font-normal text-slate-500">Alla ${totals.account_count ?? accounts.length} konton${hasFilter ? ' · Klicka för alla' : ''}</div>
        </td>
        <td class="py-3 px-2 text-right text-[12px] tabular-nums whitespace-nowrap">${formatKr(totals.deposited_sek || 0, 0)}</td>
        <td class="py-3 px-2 text-right text-[12px] tabular-nums whitespace-nowrap">${formatKr(totals.withdrawn_sek || 0, 0)}</td>
        <td class="py-3 px-2 text-right text-[12px] tabular-nums whitespace-nowrap">${formatSignedKr(totals.transferred_sek || 0, 0)}</td>
        <td class="py-3 px-2 text-right text-[12px] tabular-nums whitespace-nowrap ${valColor(totals.realized_sek)}">${formatSignedKr(totals.realized_sek || 0, 0)}</td>
        <td class="py-3 px-2 text-right text-[12px] tabular-nums whitespace-nowrap ${valColor(totals.dividends_sek)}">${formatSignedKr(totals.dividends_sek || 0, 0)}</td>
        <td class="py-3 px-2 text-right text-[12px] tabular-nums whitespace-nowrap ${valColor(totals.tax_fees_sek)}">${formatSignedKr(totals.tax_fees_sek || 0, 0)}</td>
        <td class="py-3 px-2 text-right text-[12px] tabular-nums whitespace-nowrap ${valColor(totals.interest_sek)}">${formatSignedKr(totals.interest_sek || 0, 0)}</td>
        <td class="py-3 px-2 text-right text-[12px] tabular-nums whitespace-nowrap ${valColor(totals.other_sek)}">${formatSignedKr(totals.other_sek || 0, 0)}</td>
        <td class="py-3 px-2 text-right text-[12px] tabular-nums whitespace-nowrap">${formatKr(totals.invested_sek || 0, 0)}</td>
        <td class="py-3 px-2 text-right text-[12px] tabular-nums whitespace-nowrap">
          <div class="inline-flex flex-col items-end gap-0.5">
            <span>${formatKr(totals.cash_balance_sek || 0, 0)}</span>
            ${renderReconciledBadgeHtml(totals.all_reconciled ? 'OK' : 'WARNING', totals.all_reconciled ? 'Samtliga konton avstämda' : 'Minst ett konto saknar avstämningspunkt eller har avvikelse')}
          </div>
        </td>
        <td class="py-3 px-2 text-right text-[12px] tabular-nums whitespace-nowrap">${formatKr(totals.market_value_sek || 0, 0)}</td>
        <td class="py-3 pl-2 pr-3 text-right text-[12px] tabular-nums whitespace-nowrap font-bold text-teal-800">${formatKr(totals.total_value_sek || 0, 0)}</td>
      </tr>
    `;

    const cardsHtml = `
      <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3 p-4 min-w-0">
        ${accounts.map((a) => {
          const selected = String(state.accountId) === String(a.id);
          return `
            <button type="button" data-select-account="${a.id}"
              class="rounded-xl border p-3.5 text-left transition-colors min-w-0 ${selected ? 'border-teal-600 bg-teal-50/60 ring-1 ring-teal-500/30' : 'border-slate-200 bg-white hover:bg-slate-50'}">
              <div class="flex items-start justify-between gap-2 mb-2.5">
                <div class="min-w-0">
                  <div class="text-sm font-semibold text-slate-900 truncate">${esc(a.display_name)}</div>
                  <div class="text-[11px] text-slate-500 tabular-nums truncate">
                    ${esc(a.institution || 'Avanza')}${a.account_number_masked ? ` · ${esc(a.account_number_masked)}` : ''}
                    ${a.account_category === 'PENSION' ? ` · ${a.is_owner ? 'Pension' : esc(a.owner_name || 'Delat')}` : ''}
                  </div>
                </div>
                <div class="text-right shrink-0">
                  <div class="text-[10px] uppercase tracking-wider text-slate-400">Totalt</div>
                  <div class="text-sm font-bold tabular-nums text-slate-900">${formatKr(a.total_value_sek || 0, 0)}</div>
                </div>
              </div>
              <div class="grid grid-cols-2 gap-x-3 gap-y-1.5 text-xs border-t border-slate-100 pt-2.5">
                <div class="flex justify-between gap-1"><span class="text-slate-500">Kontosaldo</span><span class="font-medium tabular-nums text-slate-900">${formatKr(a.cash_balance_sek || 0, 0)}</span></div>
                <div class="flex justify-between gap-1"><span class="text-slate-500">Värde</span><span class="font-medium tabular-nums text-slate-900">${formatKr(a.market_value_sek || 0, 0)}</span></div>
                <div class="flex justify-between gap-1"><span class="text-slate-500">Insatt</span><span class="tabular-nums text-slate-700">${formatKr(a.deposited_sek || 0, 0)}</span></div>
                <div class="flex justify-between gap-1"><span class="text-slate-500">Realiserat</span><span class="tabular-nums ${valColor(a.realized_sek ?? a.realized_pnl_sek)}">${formatSignedKr(a.realized_sek ?? a.realized_pnl_sek ?? 0, 0)}</span></div>
                <div class="flex justify-between gap-1"><span class="text-slate-500">Utdelning</span><span class="tabular-nums ${valColor(a.dividends_sek)}">${formatSignedKr(a.dividends_sek || 0, 0)}</span></div>
                <div class="flex justify-between gap-1"><span class="text-slate-500">Skatt/kostn.</span><span class="tabular-nums ${valColor(a.tax_fees_sek)}">${formatSignedKr(a.tax_fees_sek || 0, 0)}</span></div>
              </div>
              <div class="flex items-center justify-between gap-2 mt-2.5 pt-2 border-t border-slate-100 text-[11px]">
                <span class="text-slate-500 tabular-nums">${a.holdings_count || 0} innehav</span>
                ${renderReconciledBadgeHtml(a.reconciled_status || (a.is_reconciled ? 'OK' : 'WARNING'), a.reconciled_note || '')}
              </div>
            </button>
          `;
        }).join('')}
        <button type="button" data-clear-account-filter
          class="rounded-xl border border-slate-200 bg-slate-100/90 p-3.5 text-left min-w-0 ${hasFilter ? 'cursor-pointer hover:bg-slate-200/70' : ''}">
          <div class="flex items-center justify-between gap-2 mb-2">
            <div>
              <div class="text-sm font-semibold text-slate-900">Totalt (${totals.account_count ?? accounts.length} konton)</div>
              <div class="text-[11px] text-slate-500">${hasFilter ? 'Tryck för att visa alla konton' : 'Summerat kapital'}</div>
            </div>
            <div class="text-right shrink-0">
              <div class="text-[10px] uppercase tracking-wider text-slate-500">Totalt</div>
              <div class="text-base font-bold tabular-nums text-teal-800">${formatKr(totals.total_value_sek || 0, 0)}</div>
            </div>
          </div>
          <div class="grid grid-cols-2 gap-x-3 gap-y-1.5 text-xs pt-2 border-t border-slate-200/80">
            <div class="flex justify-between gap-1"><span class="text-slate-600">Kontosaldo</span><strong class="tabular-nums">${formatKr(totals.cash_balance_sek || 0, 0)}</strong></div>
            <div class="flex justify-between gap-1"><span class="text-slate-600">Värde</span><strong class="tabular-nums">${formatKr(totals.market_value_sek || 0, 0)}</strong></div>
            <div class="flex justify-between gap-1"><span class="text-slate-600">Insatt</span><strong class="tabular-nums">${formatKr(totals.deposited_sek || 0, 0)}</strong></div>
            <div class="flex justify-between gap-1"><span class="text-slate-600">Utdelning</span><strong class="tabular-nums ${valColor(totals.dividends_sek)}">${formatSignedKr(totals.dividends_sek || 0, 0)}</strong></div>
          </div>
        </button>
      </div>
    `;

    const tableHtml = `
      <div class="table-scroll-wrap thin-scrollbar">
        <table class="sticky-col-table w-full border-collapse text-left min-w-[1040px]">
          <thead>
            <tr class="bg-slate-50 border-y border-slate-200 text-[10px] font-medium uppercase tracking-wide text-slate-500">
              <th class="sticky-col py-2.5 pl-3 pr-2.5 text-left">Konto</th>
              <th class="py-2.5 px-2 text-right">Insatt</th>
              <th class="py-2.5 px-2 text-right">Uttaget</th>
              <th class="py-2.5 px-2 text-right">Överfört</th>
              <th class="py-2.5 px-2 text-right">Realiserat</th>
              <th class="py-2.5 px-2 text-right">Utdelning</th>
              <th class="py-2.5 px-2 text-right">Skatt/kostn.</th>
              <th class="py-2.5 px-2 text-right">Ränta</th>
              <th class="py-2.5 px-2 text-right">Övrigt</th>
              <th class="py-2.5 px-2 text-right">Investerat</th>
              <th class="py-2.5 px-2 text-right">Kontosaldo</th>
              <th class="py-2.5 px-2 text-right">Värde</th>
              <th class="py-2.5 pl-2 pr-3 text-right">Totalt</th>
            </tr>
          </thead>
          <tbody>
            ${tableRowsHtml}
            ${totalRowHtml}
          </tbody>
        </table>
      </div>
    `;

    return `
      <section class="${compact ? 'rounded-2xl' : 'rounded-xl'} border border-slate-200 bg-white overflow-hidden min-w-0">
        <div class="${compact ? 'p-3.5' : 'p-4 sm:p-5'} flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-b border-slate-100">
          <div class="min-w-0">
            <div class="flex flex-wrap items-center gap-2">
              <h2 class="${compact ? 'text-sm' : 'text-base'} font-semibold text-slate-900 tracking-tight">Konton – Kassa &amp; Kapitalmatris</h2>
              ${hasFilter ? '<button type="button" id="clear-acc-filter-btn" class="rounded-full border border-teal-200 bg-teal-50 px-2.5 py-0.5 text-[11px] font-semibold text-teal-800 hover:bg-teal-100">Visa alla konton</button>' : ''}
            </div>
            <p class="text-xs text-slate-500 mt-0.5">Klicka på en kontorad för att filtrera grafen och innehavstabellen.</p>
          </div>
          <div class="inline-flex items-center rounded-lg border border-slate-200 bg-slate-50 p-0.5 self-start sm:self-auto shrink-0" role="group" aria-label="Visningsläge kontomatris">
            <button type="button" data-acc-view="cards"
              class="min-h-[34px] px-3 py-1 text-xs font-semibold rounded-md transition-colors ${viewMode === 'cards' ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-600 hover:text-slate-900'}">
              Mobilkort
            </button>
            <button type="button" data-acc-view="table"
              class="min-h-[34px] px-3 py-1 text-xs font-semibold rounded-md transition-colors ${viewMode === 'table' ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-600 hover:text-slate-900'}">
              Tabell
            </button>
          </div>
        </div>
        ${accounts.length === 0 ? `
          <div class="py-8 px-4 text-center text-xs text-slate-500">
            Inga investeringskonton tillagda ännu. Ladda upp en fil under <a href="/import" data-spa-link class="text-teal-700 underline">Import &amp; Avstämning</a>.
          </div>
        ` : (viewMode === 'cards' ? cardsHtml : tableHtml)}
      </section>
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

  function formatNativePrice(value, currency = 'SEK', decimals = 2) {
    if (value === null || value === undefined || value === '') return '—';
    const num = Number.parseFloat(String(value));
    if (!Number.isFinite(num)) return '—';
    const ccy = String(currency || 'SEK').toUpperCase();
    if (ccy === 'SEK') return formatKr(num, decimals);
    const isNeg = num < 0;
    const fixed = Math.abs(num).toFixed(decimals);
    const [intPart, decPart] = fixed.split('.');
    const grouped = intPart.replace(/\B(?=(\d{3})+(?!\d))/g, '\u00A0');
    const sign = isNeg ? '\u2212' : '';
    return decimals > 0 ? `${sign}${grouped},${decPart} ${ccy}` : `${sign}${grouped} ${ccy}`;
  }

  function formatFxLabel(fxRate, currency) {
    const ccy = String(currency || 'SEK').toUpperCase();
    if (ccy === 'SEK') return 'SEK';
    const num = Number.parseFloat(String(fxRate ?? ''));
    if (!Number.isFinite(num) || num <= 0) return ccy;
    return `FX ${num.toFixed(2).replace('.', ',')}`;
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
      window.MinEkonomiCharts.destroyPrefix?.('inv_');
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

  function applyInvPendingVisuals() {
    const c = state.container;
    if (!c) return;
    const body = document.getElementById('inv-overview-body') || document.getElementById('inv-detail-body');
    if (body) body.classList.add('opacity-60');
    c.querySelectorAll('[data-inv-period]').forEach((btn) => {
      const code = btn.getAttribute('data-inv-period') || 'ALL';
      const active = state.periodFilter === code;
      btn.classList.toggle('bg-teal-700', active);
      btn.classList.toggle('text-white', active);
      btn.classList.toggle('border-teal-700', active);
      btn.classList.toggle('bg-white', !active);
      btn.classList.toggle('text-slate-600', !active);
      btn.classList.toggle('border-slate-200', !active);
    });
    c.querySelectorAll('[data-status-pill]').forEach((btn) => {
      const active = (btn.getAttribute('data-status-pill') || 'ACTIVE') === state.statusFilter;
      btn.classList.toggle('border-teal-700', active);
      btn.classList.toggle('bg-teal-700', active);
      btn.classList.toggle('text-white', active);
      btn.classList.toggle('border-slate-200', !active);
      btn.classList.toggle('bg-white', !active);
      btn.classList.toggle('text-slate-600', !active);
    });
    c.querySelectorAll('[data-inv-pension-mode]').forEach((btn) => {
      const active = (btn.getAttribute('data-inv-pension-mode') || 'exclude') === state.pensionMode;
      btn.classList.toggle('bg-teal-700', active);
      btn.classList.toggle('text-white', active);
      btn.classList.toggle('text-slate-600', !active);
    });
  }

  function clearInvPendingVisuals() {
    ['inv-overview-body', 'inv-detail-body'].forEach((id) => {
      const el = document.getElementById(id);
      if (el) el.classList.remove('opacity-60');
    });
  }

  function filterAndSortHoldings(data) {
    const rawHoldings = data?.holdings || [];
    const q = state.search.trim().toLowerCase();
    const filtered = rawHoldings.filter((h) => {
      if (!q) return true;
      return (h.name || '').toLowerCase().includes(q)
        || (h.isin || '').toLowerCase().includes(q)
        || (h.ticker || '').toLowerCase().includes(q)
        || (h.sector_name || '').toLowerCase().includes(q);
    });
    return sortHoldings(filtered);
  }

  async function loadView() {
    if (!state.container) return;
    if (state.loadAbort) {
      try { state.loadAbort.abort(); } catch { /* Ignorera */ }
    }
    const controller = typeof AbortController === 'function' ? new AbortController() : null;
    state.loadAbort = controller;
    const seq = ++state.loadSeq;
    const targetContainer = state.container;
    const needsSkeleton = state.assetId ? !state.detail : !state.overview;

    state.loading = needsSkeleton;
    state.loadError = null;
    if (needsSkeleton) {
      destroyChart();
      render({ animateCharts: false });
    } else {
      applyInvPendingVisuals();
    }

    try {
      const fetchOpts = controller ? { signal: controller.signal } : {};
      if (state.assetId) {
        const res = await window.MinEkonomiApp.apiFetch(`/api/investments/asset.php?id=${state.assetId}`, fetchOpts);
        if (seq !== state.loadSeq || state.container !== targetContainer || !document.body.contains(targetContainer)) return;
        state.detail = res.data;
        state.overview = null;
      } else {
        const qs = new URLSearchParams();
        if (state.accountId) qs.set('account_id', state.accountId);
        qs.set('status', state.statusFilter);
        qs.set('pension_mode', state.pensionMode || 'exclude');
        qs.set('period', state.periodFilter || 'ALL');
        if (state.compareDate) qs.set('compare_date', state.compareDate);
        if (state.valueDate) qs.set('value_date', state.valueDate);
        if (state.periodFilter === 'CUSTOM' && state.customFromDate && state.customToDate) {
          qs.set('from_date', state.customFromDate);
          qs.set('to_date', state.customToDate);
        }
        if (state.statusFilter === 'ALL' || state.statusFilter === 'EXITED') {
          qs.set('include_exited', '1');
        }
        const res = await window.MinEkonomiApp.apiFetch(`/api/investments/overview.php?${qs.toString()}`, fetchOpts);
        if (seq !== state.loadSeq || state.container !== targetContainer || !document.body.contains(targetContainer)) return;
        state.overview = res.data;
        state.detail = null;
        const tm = res.data?.timeline_meta || {};
        if (tm.compare_date && !state.compareDate) state.compareDate = tm.compare_date;
        if (tm.value_date && !state.valueDate) state.valueDate = tm.value_date;
        if (!state.chartDetached) {
          state.chartPreset = state.periodFilter;
          state.chartStartDate = state.compareDate || tm.compare_date || '';
          state.chartEndDate = state.valueDate || tm.value_date || '';
        }
      }
      state.loading = false;
      state.loadAbort = null;
      const animateCharts = !state.hasRenderedCharts;
      try {
        render({ animateCharts });
        state.hasRenderedCharts = true;
      } catch (renderErr) {
        console.error('[MinEkonomiInvestments] render error after loadView:', renderErr);
        renderErrorFallback(renderErr?.message || 'Ett oväntat renderingsfel inträffade.');
      }
    } catch (err) {
      if (err && (err.name === 'AbortError' || err.code === 20)) return;
      if (seq !== state.loadSeq || state.container !== targetContainer || !document.body.contains(targetContainer)) return;
      console.error('[MinEkonomiInvestments] loadView error:', err);
      state.loading = false;
      state.loadAbort = null;
      state.loadError = err?.message || 'Kunde inte hämta investeringsdata.';
      clearInvPendingVisuals();
      window.MinEkonomiApp.toast(state.loadError, 'error');
      if (needsSkeleton) {
        render({ animateCharts: false });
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
      'unrealized_pnl_sek', 'realized_pnl_sek', 'dividends_sek', 'weight_pct',
      'change_1v_pct', 'change_1m_pct', 'rsi_14', 'jmf_change_pct',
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

  function render(opts = {}) {
    const c = state.container;
    if (!c) return;
    const animateCharts = opts.animateCharts === undefined ? !state.hasRenderedCharts : Boolean(opts.animateCharts);

    if (state.loading) {
      const skelCols = isMobile() ? 'grid-cols-2 gap-2.5' : 'grid-cols-5 gap-3.5';
      c.innerHTML = `
        <div class="space-y-4 animate-pulse">
          <div class="grid ${skelCols}">
            <div class="h-24 rounded-xl bg-white border border-slate-200"></div>
            <div class="h-24 rounded-xl bg-white border border-slate-200"></div>
            <div class="h-24 rounded-xl bg-white border border-slate-200"></div>
            <div class="h-24 rounded-xl bg-white border border-slate-200"></div>
            ${isMobile() ? '' : '<div class="h-24 rounded-xl bg-white border border-slate-200"></div>'}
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
        c.innerHTML = (mobile ? renderMobileAssetDetail(state.detail) : renderAssetDetail(state.detail)) + renderAssetModal() + renderCostBasisModal();
        bindDetailEvents();
        bindModalEvents();
        renderDetailChart(state.detail);
        return;
      }

      c.innerHTML = (mobile ? renderMobileOverview(state.overview || {}) : renderOverview(state.overview || {})) + renderAssetModal();
      bindOverviewEvents();
      bindModalEvents();
      renderOverviewChart(state.overview || {}, { animate: animateCharts });
      renderBottomCharts(state.overview || {}, { animate: animateCharts });
    } catch (err) {
      console.error('[MinEkonomiInvestments] render error:', err);
      renderErrorFallback(err?.message || 'Ett oväntat renderingsfel inträffade.');
    }
  }

  function renderHoldingsSection(data, holdings, compact) {
    const statusCounts = data.status_counts || {};
    const accounts = data.accounts_matrix || [];
    const rawHoldings = data.holdings || [];
    const viewMode = state.holdingsViewMode === 'cards' ? 'cards' : 'table';

    const pills = [
      { key: 'ACTIVE', label: 'Aktiva', count: statusCounts.ACTIVE ?? 0 },
      { key: 'WATCHLIST', label: 'Bevakning', count: statusCounts.WATCHLIST ?? 0 },
      { key: 'INDIRECT_HOLDING', label: 'Indirekta', count: statusCounts.INDIRECT_HOLDING ?? 0 },
      { key: 'EXITED', label: 'Avslutade', count: statusCounts.EXITED ?? 0 },
      { key: 'DELISTED_FROZEN', label: 'Avnoterade', count: statusCounts.DELISTED_FROZEN ?? 0 },
      { key: 'ALL', label: 'Alla', count: statusCounts.ALL ?? rawHoldings.length },
    ];

    const sortOptions = [
      ['market_value_sek:desc', 'Värde (högst)'],
      ['unrealized_pnl_sek:desc', 'Orealiserat (högst)'],
      ['realized_pnl_sek:desc', 'Realiserat (högst)'],
      ['dividends_sek:desc', 'Utdelning (högst)'],
      ['jmf_change_pct:desc', 'JMF % (bäst)'],
      ['change_1v_pct:desc', '1V utveckling (bäst)'],
      ['change_1m_pct:desc', '1M utveckling (bäst)'],
      ['rsi_14:asc', 'RSI(14) (lägst först)'],
      ['name:asc', 'Namn (A–Ö)'],
    ];
    const currentSortVal = `${state.sortKey}:${state.sortDir}`;

    const valTone = (v) => {
      const n = Number.parseFloat(String(v ?? '0'));
      if (!Number.isFinite(n) || n === 0) return 'text-slate-500';
      return n > 0 ? 'text-emerald-700' : 'text-rose-700';
    };

    const rsiCompact = (val) => {
      if (val === null || val === undefined || val === '') return '<span class="text-slate-400">RSI —</span>';
      const n = Number.parseFloat(String(val));
      if (!Number.isFinite(n)) return '<span class="text-slate-400">RSI —</span>';
      const txt = `RSI ${Math.round(n)}`;
      if (n >= 70) return `<span class="font-semibold text-rose-700" title="Överköpt (≥ 70)">${txt}</span>`;
      if (n <= 30) return `<span class="font-semibold text-emerald-700" title="Översåld (≤ 30)">${txt}</span>`;
      return `<span class="text-slate-500">${txt}</span>`;
    };

    const cardsHtml = `
      <div class="grid grid-cols-1 md:grid-cols-2 gap-3 ${compact ? 'p-3' : 'p-4'} min-w-0">
        ${holdings.map((h) => {
          const isActive = h.status === 'ACTIVE';
          const isFrozen = h.status === 'DELISTED_FROZEN';
          const ccy = String(h.currency || 'SEK').toUpperCase();
          const priceNative = h.price_native ?? h.current_price_native;
          const gavNative = h.gav_native ?? (ccy === 'SEK' ? h.avg_cost_sek : null);
          const realVal = h.realized_sek ?? h.realized_pnl_sek ?? '0.00';
          const divVal = h.dividends_sek ?? '0.00';
          const jmfPct = h.jmf_change_pct;
          const jmfSek = h.jmf_change_sek;
          const gaugeHtml = renderValuationGaugeHtml(h.asset_type, priceNative, ccy, h.latest_valuation || null, h.range_52w || null, true);
          const subMeta = [
            esc(h.ticker || h.isin || '—'),
            esc(ccy),
            (isActive || isFrozen) ? `${formatQty(h.quantity)} st` : null,
          ].filter(Boolean).join(' · ');
          return `
            <div data-open-asset="${h.id}" role="button" tabindex="0"
              class="rounded-xl border border-slate-200 bg-white p-3.5 space-y-2.5 cursor-pointer hover:bg-teal-50/30 active:bg-teal-50/40 min-w-0 ${h.status === 'EXITED' ? 'opacity-70' : ''}">
              <div class="flex items-start justify-between gap-2.5">
                <div class="min-w-0">
                  <div class="flex flex-wrap items-center gap-1.5">
                    <span class="text-sm font-bold text-slate-900 break-words">${esc(h.name)}</span>
                    ${h.status !== 'ACTIVE' ? statusBadge(h.status) : ''}
                    ${h.exposure_direction ? `<span class="rounded border px-1.5 py-0.5 text-[10px] font-semibold ${h.exposure_direction === 'INVERSE' ? 'border-rose-200 bg-rose-50 text-rose-700' : 'border-emerald-200 bg-emerald-50 text-emerald-700'}">${h.exposure_direction === 'INVERSE' ? 'Bear' : 'Bull'}</span>` : ''}
                  </div>
                  <div class="mt-0.5 text-[11px] text-slate-500 tabular-nums truncate">${subMeta}${h.sector_name ? ` · ${esc(h.sector_name)}` : ''}</div>
                </div>
                <div class="shrink-0 text-right tabular-nums">
                  <div class="text-sm font-bold text-slate-900">${isFrozen ? '0 kr' : (isActive ? formatKr(h.market_value_sek, 0) : (priceNative !== null && priceNative !== undefined ? formatNativePrice(priceNative, ccy, 2) : '—'))}</div>
                  <div class="text-[11px] text-slate-500">${isActive ? `${esc(String(h.portfolio_weight_pct ?? h.weight_pct ?? '0').replace('.', ','))} %` : 'Ej innehav'}</div>
                </div>
              </div>

              <div class="grid grid-cols-2 gap-x-3 gap-y-1 text-[11.5px] border-t border-slate-100 pt-2 tabular-nums">
                <div class="flex justify-between gap-1"><span class="text-slate-500">Kurs</span><span class="font-medium text-slate-800">${isFrozen ? '0,00 kr' : formatNativePrice(priceNative, ccy, 2)}</span></div>
                <div class="flex justify-between gap-1"><span class="text-slate-500">GAV</span><span class="text-slate-700">${isActive ? formatNativePrice(gavNative, ccy, 2) : '—'}</span></div>
                <div class="flex justify-between gap-1"><span class="text-slate-500">Oreal.</span><span class="font-semibold ${isActive ? valTone(h.unrealized_pnl_sek) : 'text-slate-400'}">${isActive ? formatSignedKr(h.unrealized_pnl_sek, 0) : '—'}</span></div>
                <div class="flex justify-between gap-1"><span class="text-slate-500">Real.</span><span class="${valTone(realVal)}">${Number.parseFloat(realVal) !== 0 ? formatSignedKr(realVal, 0) : '—'}</span></div>
                <div class="flex justify-between gap-1"><span class="text-slate-500">Utdeln.</span><span class="${Number.parseFloat(divVal) > 0 ? 'text-emerald-700' : 'text-slate-500'}">${Number.parseFloat(divVal) > 0 ? formatKr(divVal, 0) : '—'}</span></div>
                <div class="flex justify-between gap-1"><span class="text-slate-500">JMF</span><span class="font-medium ${jmfPct !== null && jmfPct !== undefined ? pctClass(jmfPct) : 'text-slate-400'}">${jmfPct !== null && jmfPct !== undefined ? `${formatPct(jmfPct, 1)}${jmfSek !== null && jmfSek !== undefined ? ` (${formatSignedKr(jmfSek, 0)})` : ''}` : '—'}</span></div>
              </div>

              <div class="flex flex-wrap items-center gap-1.5 text-[10.5px] tabular-nums">
                <span class="rounded-md bg-slate-100 px-1.5 py-0.5 font-semibold ${pctClass(h.change_1v_pct)}">1V ${formatPct(h.change_1v_pct, 1)}</span>
                <span class="rounded-md bg-slate-100 px-1.5 py-0.5 font-semibold ${pctClass(h.change_1m_pct)}">1M ${formatPct(h.change_1m_pct, 1)}</span>
                <span class="rounded-md bg-slate-100 px-1.5 py-0.5 font-medium">${rsiCompact(h.rsi_14)}</span>
              </div>

              ${gaugeHtml ? `<div class="pt-1 border-t border-slate-100 w-full min-w-0">${gaugeHtml}</div>` : ''}
            </div>
          `;
        }).join('')}
      </div>
    `;

    const tableHtml = `
      <div class="table-scroll-wrap thin-scrollbar overflow-x-auto">
        <table class="min-w-[1040px] w-full divide-y divide-slate-200 text-sm">
          <thead class="bg-slate-50 text-[10.5px] font-medium uppercase tracking-wider text-slate-500">
            <tr>
              ${sortTh('Tillgång', 'name', 'left')}
              ${sortTh('Kurs', 'current_price_sek')}
              ${sortTh('1V / 1M / RSI', 'change_1v_pct')}
              ${sortTh('GAV', 'avg_cost_sek')}
              ${sortTh('Värde', 'market_value_sek')}
              ${sortTh('Oreal.', 'unrealized_pnl_sek')}
              ${sortTh('Real.', 'realized_pnl_sek')}
              ${sortTh('Utdeln.', 'dividends_sek')}
              ${sortTh('JMF', 'jmf_change_pct')}
              <th class="px-3 py-3 text-left font-medium">Värdering</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100 bg-white">
            ${holdings.map((h) => {
              const isActive = h.status === 'ACTIVE';
              const isFrozen = h.status === 'DELISTED_FROZEN';
              const ccy = String(h.currency || 'SEK').toUpperCase();
              const priceNative = h.price_native ?? h.current_price_native;
              const gavNative = h.gav_native ?? (ccy === 'SEK' ? h.avg_cost_sek : null);
              const gavSek = h.gav_sek ?? h.avg_cost_sek;
              const realVal = h.realized_sek ?? h.realized_pnl_sek ?? '0.00';
              const divVal = h.dividends_sek ?? '0.00';
              const weightVal = h.portfolio_weight_pct ?? h.weight_pct ?? '0.0';
              const jmfPct = h.jmf_change_pct;
              const jmfSek = h.jmf_change_sek;
              const linkedCerts = h.linked_certificates || [];
              const uAsset = h.underlying_asset || null;
              const subLine = [
                esc(h.ticker || h.isin || '—'),
                esc(ccy),
                (isActive || isFrozen) ? `${formatQty(h.quantity)} st` : null,
              ].filter(Boolean).join(' · ');

              return `
                <tr data-open-asset="${h.id}" class="cursor-pointer hover:bg-teal-50/40 ${h.status === 'EXITED' ? 'opacity-65' : ''}">
                  <td class="px-3.5 py-2.5 text-left">
                    <div class="flex flex-wrap items-center gap-1.5">
                      <span class="font-semibold text-slate-900 text-[13px]">${esc(h.name)}</span>
                      ${h.status !== 'ACTIVE' ? statusBadge(h.status) : ''}
                      ${h.exposure_direction ? `<span class="rounded border px-1.5 py-0.5 text-[10px] font-semibold ${h.exposure_direction === 'INVERSE' ? 'border-rose-200 bg-rose-50 text-rose-700' : 'border-emerald-200 bg-emerald-50 text-emerald-700'}">${h.exposure_direction === 'INVERSE' ? 'Bear / INVERSE' : 'Bull / LONG'}</span>` : ''}
                      ${h.merged_child_count > 0 ? `<span title="Sammanlänkad historik via Parent_Asset_ID" class="rounded-full bg-teal-50 border border-teal-200 px-1.5 py-0.5 text-[10px] font-medium text-teal-800">+${h.merged_child_count} ISIN</span>` : ''}
                    </div>
                    <div class="mt-0.5 flex flex-wrap items-center gap-x-1.5 text-[11px] text-slate-500 tabular-nums">
                      <span>${subLine}</span>
                      ${h.sector_name ? `<span class="text-slate-400">· ${esc(h.sector_name)}</span>` : ''}
                      ${uAsset ? `<button type="button" data-jump-asset="${uAsset.id}" class="text-teal-700 hover:underline">↗ ${esc(uAsset.name)}</button>` : ''}
                      ${linkedCerts.length > 0 ? `<span class="text-violet-700">${linkedCerts.length} certifikat</span>` : ''}
                    </div>
                  </td>
                  <td class="px-2.5 py-2.5 text-right whitespace-nowrap tabular-nums">
                    ${isFrozen
                      ? '<div class="text-xs font-semibold text-rose-600">0,00 kr</div>'
                      : `<div class="text-xs font-medium text-slate-900">${formatNativePrice(priceNative, ccy, 2)}</div><div class="text-[10.5px] text-slate-400">${esc(formatFxLabel(h.fx_rate_to_sek, ccy))}</div>`}
                  </td>
                  <td class="px-2.5 py-2.5 text-right whitespace-nowrap tabular-nums text-[11px]">
                    <div class="font-medium ${pctClass(h.change_1v_pct)}">1V ${formatPct(h.change_1v_pct, 1)}</div>
                    <div class="text-slate-500"><span class="${pctClass(h.change_1m_pct)}">1M ${formatPct(h.change_1m_pct, 1)}</span> · ${rsiCompact(h.rsi_14)}</div>
                  </td>
                  <td class="px-2.5 py-2.5 text-right whitespace-nowrap tabular-nums">
                    ${isActive
                      ? `<div class="text-xs font-medium text-slate-800">${formatNativePrice(gavNative, ccy, 2)}</div>${ccy !== 'SEK' ? `<div class="text-[10.5px] text-slate-400">${formatKr(gavSek, 0)}</div>` : ''}`
                      : '<span class="text-xs text-slate-400">—</span>'}
                  </td>
                  <td class="px-2.5 py-2.5 text-right whitespace-nowrap tabular-nums">
                    ${isFrozen
                      ? '<div class="text-xs font-bold text-slate-900">0 kr</div><div class="text-[10.5px] text-slate-400">0,0 %</div>'
                      : (isActive
                        ? `<div class="text-xs font-bold text-slate-900">${formatKr(h.market_value_sek, 0)}</div><div class="text-[10.5px] text-slate-500">${esc(String(weightVal).replace('.', ','))} %</div>`
                        : '<span class="text-xs text-slate-400">—</span>')}
                  </td>
                  <td class="px-2.5 py-2.5 text-right whitespace-nowrap tabular-nums">
                    ${isActive
                      ? `<div class="text-xs font-semibold ${valTone(h.unrealized_pnl_sek)}">${formatSignedKr(h.unrealized_pnl_sek, 0)}</div><div class="text-[10.5px] ${valTone(h.unrealized_pnl_pct)}">${formatPct(h.unrealized_pnl_pct, 1)}</div>`
                      : '<span class="text-xs text-slate-400">—</span>'}
                  </td>
                  <td class="px-2.5 py-2.5 text-right whitespace-nowrap tabular-nums text-xs ${Number.parseFloat(realVal) !== 0 ? valTone(realVal) : 'text-slate-400'}">
                    ${Number.parseFloat(realVal) !== 0 ? formatSignedKr(realVal, 0) : '—'}
                  </td>
                  <td class="px-2.5 py-2.5 text-right whitespace-nowrap tabular-nums text-xs ${Number.parseFloat(divVal) > 0 ? 'text-emerald-700' : 'text-slate-400'}">
                    ${Number.parseFloat(divVal) > 0 ? formatKr(divVal, 0) : '—'}
                  </td>
                  <td class="px-2.5 py-2.5 text-right whitespace-nowrap tabular-nums">
                    ${jmfPct !== null && jmfPct !== undefined
                      ? `<div class="text-xs font-semibold ${pctClass(jmfPct)}">${formatPct(jmfPct, 1)}</div>${jmfSek !== null && jmfSek !== undefined ? `<div class="text-[10.5px] ${valTone(jmfSek)}">${formatSignedKr(jmfSek, 0)}</div>` : ''}`
                      : '<span class="text-xs text-slate-400">—</span>'}
                  </td>
                  <td class="px-3 py-2 min-w-[145px]">
                    ${renderValuationGaugeHtml(h.asset_type, priceNative, ccy, h.latest_valuation || null, h.range_52w || null, true) || '<span class="text-xs text-slate-400">—</span>'}
                  </td>
                </tr>
              `;
            }).join('')}
          </tbody>
        </table>
      </div>
    `;

    return `
      <section class="${compact ? 'rounded-2xl' : 'rounded-xl'} border border-slate-200 bg-white overflow-hidden min-w-0">
        <div class="border-b border-slate-200 bg-slate-50/70 ${compact ? 'px-3.5 py-3 space-y-2.5' : 'px-4 py-3 space-y-2.5'}">
          <div class="flex flex-wrap items-center justify-between gap-2.5">
            <div class="flex items-center gap-1.5 ${compact ? 'overflow-x-auto no-scrollbar pb-0.5 max-w-full' : 'flex-wrap'}">
              ${pills.map((p) => {
                const active = state.statusFilter === p.key;
                return `
                  <button type="button" data-status-pill="${p.key}"
                    class="shrink-0 ${compact ? 'min-h-[38px]' : ''} rounded-full border px-3 py-1 text-xs font-semibold transition-colors ${
                      active
                        ? 'border-teal-700 bg-teal-700 text-white'
                        : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-100'
                    }">
                    ${esc(p.label)} <span class="ml-1 tabular-nums opacity-80">${p.count}</span>
                  </button>
                `;
              }).join('')}
            </div>

            <div class="flex flex-wrap items-center gap-2 ${compact ? 'w-full' : ''}">
              <input type="text" id="inv-search-input" value="${esc(state.search)}" placeholder="Sök bolag, sektor, ISIN…"
                class="${compact ? 'w-full min-h-[42px]' : 'w-52'} rounded-lg border border-slate-300 bg-white px-3 py-1 text-xs text-slate-900 focus:border-teal-600 focus:outline-none">
              <select id="inv-account-filter" aria-label="Filtrera konto" class="${compact ? 'flex-1 min-h-[42px]' : ''} rounded-lg border border-slate-300 bg-white px-2.5 py-1 text-xs text-slate-900 focus:border-teal-600 focus:outline-none">
                <option value="">Alla familjekonton</option>
                ${accounts.map((a) => `
                  <option value="${a.id}" ${String(state.accountId) === String(a.id) ? 'selected' : ''}>
                    ${esc(a.display_name)}${a.account_number_masked ? ' (' + esc(a.account_number_masked) + ')' : ''}
                  </option>
                `).join('')}
              </select>
              ${compact ? `
                <select id="inv-mobile-sort" aria-label="Sortera innehav" class="w-full min-h-[42px] rounded-lg border border-slate-300 bg-white px-2.5 text-xs text-slate-900">
                  ${sortOptions.map(([val, lbl]) => `<option value="${val}" ${currentSortVal === val ? 'selected' : ''}>Sortera: ${esc(lbl)}</option>`).join('')}
                </select>
              ` : ''}
              <div class="inline-flex items-center rounded-lg border border-slate-200 bg-slate-100 p-0.5 shrink-0" role="group" aria-label="Visningsläge innehav">
                <button type="button" data-holdings-view="cards"
                  class="min-h-[32px] px-2.5 py-0.5 text-xs font-semibold rounded-md transition-colors ${viewMode === 'cards' ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-600 hover:text-slate-900'}">
                  Mobilkort
                </button>
                <button type="button" data-holdings-view="table"
                  class="min-h-[32px] px-2.5 py-0.5 text-xs font-semibold rounded-md transition-colors ${viewMode === 'table' ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-600 hover:text-slate-900'}">
                  Tabell
                </button>
              </div>
            </div>
          </div>
        </div>

        ${holdings.length === 0 ? `
          <div class="p-10 text-center">
            <p class="text-sm font-medium text-slate-700">Inga värdepapper i vald kategori.</p>
            <p class="mt-1 text-xs text-slate-500">Byt filter ovan, lägg till en <button type="button" id="empty-new-watchlist-btn" class="text-teal-700 underline">ny köpkandidat</button> eller importera Avanza CSV.</p>
          </div>
        ` : (viewMode === 'cards' ? cardsHtml : tableHtml)}
      </section>
    `;
  }

  function renderBottomChartsSection(data, compact) {
    const includeCash = Boolean(state.allocationIncludeCash);
    const vcMode = state.valueCreationMode === 'yearly' ? 'yearly' : 'total';
    const vc = data.value_creation || {};
    const netTotal = vc.total_sek ?? data.kpis?.total_return_accum_sek ?? '0.00';
    const allocSub = includeCash
      ? 'Aktiva innehav och kassa som andel av totalt portföljvärde'
      : 'Aktiva innehavs inbördes portföljvikt (exkl. kassa)';

    return `
      <div class="grid grid-cols-1 lg:grid-cols-2 gap-6 min-w-0">
        <!-- Vänster: Portföljallokering -->
        <section class="${compact ? 'rounded-2xl p-4' : 'rounded-xl p-5'} border border-slate-200 bg-white min-w-0 overflow-hidden">
          <div class="flex flex-wrap items-start justify-between gap-2.5 mb-3">
            <div class="min-w-0">
              <h2 class="${compact ? 'text-sm' : 'text-base'} font-semibold text-slate-900 tracking-tight">Portföljallokering</h2>
              <p id="inv-allocation-subtitle" class="text-xs text-slate-500 mt-0.5">${esc(allocSub)}</p>
            </div>
            <div class="inline-flex items-center rounded-lg border border-slate-200 bg-slate-50 p-0.5 shrink-0" role="group" aria-label="Allokeringsläge">
              <button type="button" data-alloc-cash="1"
                class="min-h-[32px] px-2.5 py-1 text-xs font-semibold rounded-md transition-colors whitespace-nowrap ${includeCash ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-600 hover:text-slate-900'}">
                Inkl. kassa
              </button>
              <button type="button" data-alloc-cash="0"
                class="min-h-[32px] px-2.5 py-1 text-xs font-semibold rounded-md transition-colors whitespace-nowrap ${!includeCash ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-600 hover:text-slate-900'}">
                Endast innehav
              </button>
            </div>
          </div>
          <div id="inv-allocation-chart" class="min-h-[300px] w-full min-w-0"></div>
        </section>

        <!-- Höger: Totalt värdeskapande -->
        <section class="${compact ? 'rounded-2xl p-4' : 'rounded-xl p-5'} border border-slate-200 bg-white min-w-0 overflow-hidden">
          <div class="flex flex-wrap items-start justify-between gap-2.5 mb-3">
            <div class="min-w-0">
              <h2 class="${compact ? 'text-sm' : 'text-base'} font-semibold text-slate-900 tracking-tight">Totalt värdeskapande</h2>
              <p class="text-xs text-slate-500 mt-0.5 tabular-nums">Netto: <span class="font-semibold ${Number.parseFloat(netTotal) >= 0 ? 'text-emerald-700' : 'text-rose-700'}">${formatSignedKr(netTotal, 0)}</span> · Realiserat, orealiserat, utdelning, ränta &amp; skatt/kostnader</p>
            </div>
            <div class="inline-flex items-center rounded-lg border border-slate-200 bg-slate-50 p-0.5 shrink-0" role="group" aria-label="Värdeskapandeläge">
              <button type="button" data-vc-mode="total"
                class="min-h-[32px] px-2.5 py-1 text-xs font-semibold rounded-md transition-colors whitespace-nowrap ${vcMode === 'total' ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-600 hover:text-slate-900'}">
                Totalt
              </button>
              <button type="button" data-vc-mode="yearly"
                class="min-h-[32px] px-2.5 py-1 text-xs font-semibold rounded-md transition-colors whitespace-nowrap ${vcMode === 'yearly' ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-600 hover:text-slate-900'}">
                Per år
              </button>
            </div>
          </div>
          <div id="inv-value-creation-chart" class="min-h-[300px] w-full min-w-0"></div>
        </section>
      </div>
    `;
  }

  function renderAllocationChartOnly(data, opts = {}) {
    const el = document.getElementById('inv-allocation-chart');
    if (!el || !window.MinEkonomiCharts?.renderPortfolioAllocationChart) return;
    const alloc = data?.allocation || {};
    const slices = state.allocationIncludeCash ? (alloc.with_cash || []) : (alloc.holdings_only || []);
    window.MinEkonomiCharts.renderPortfolioAllocationChart(el, slices, {
      includeCash: Boolean(state.allocationIncludeCash),
      chartKey: 'inv_allocation',
      animate: opts.animate !== false,
    });
  }

  function renderValueCreationChartOnly(data, opts = {}) {
    const el = document.getElementById('inv-value-creation-chart');
    if (!el || !window.MinEkonomiCharts?.renderValueCreationChart) return;
    const mode = state.valueCreationMode === 'yearly' ? 'yearly' : 'total';
    const payload = mode === 'yearly' ? (data?.value_creation_by_year || null) : (data?.value_creation || null);
    window.MinEkonomiCharts.renderValueCreationChart(el, payload, mode, {
      chartKey: 'inv_value_creation',
      animate: opts.animate !== false,
    });
  }

  function renderBottomCharts(data, opts = {}) {
    renderAllocationChartOnly(data, opts);
    renderValueCreationChartOnly(data, opts);
  }

  function renderOverview(data) {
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
    const canSync = isAdmin();

    return `
      <div id="inv-overview-body" class="space-y-5 transition-opacity">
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

        <!-- B. Datum- & Tidslinjepanel (Okalen-layout) -->
        ${renderTimelinePanel(data, false)}

        <!-- C. 5 KPI-kort -->
        ${renderFiveKpiCards(data, false)}

        <!-- D. Fullbreddsgraf: Historisk utveckling vs. OMXSPI -->
        ${renderPerformanceSection(data, false)}

        <!-- E. Fullbreddstabell: Konton – Kassa & Kapitalmatris -->
        ${renderAccountsMatrixSection(data, false)}

        <!-- F. Innehavstabell (Okalens 10 kolumner + Min Ekonomis filterhuvud) -->
        <div id="inv-holdings-container">${renderHoldingsSection(data, holdings, false)}</div>

        <!-- G. Bottendiagram: Portföljallokering & Totalt värdeskapande -->
        ${renderBottomChartsSection(data, false)}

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
    const me = window.MinEkonomiApp.getUser ? window.MinEkonomiApp.getUser() : null;
    const isOwnPensionHolding = perAcc.some(
      (p) => p.account_category === 'PENSION' && p.owner_user_id != null && Number(p.owner_user_id) === Number(me?.id)
    );
    const canEdit = isAdmin() || (a.status === 'WATCHLIST' && Number(a.tx_count || 0) === 0) || isOwnPensionHolding;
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
      <div id="inv-detail-body" class="space-y-5 transition-opacity">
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
                          ${renderInKindCostPill(t, false)}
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
      <div id="inv-overview-body" class="space-y-3.5 w-full max-w-full min-w-0 transition-opacity">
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

        <!-- Datum- & Periodpanel -->
        ${renderTimelinePanel(data, true)}

        <!-- 5 KPI-kort (2x2 + fullbredd) -->
        ${renderFiveKpiCards(data, true)}

        <!-- Responsiv OMXSPI-graf -->
        ${renderPerformanceSection(data, true)}

        <!-- Konton – Kassa & Kapitalmatris -->
        ${renderAccountsMatrixSection(data, true)}

        <!-- Innehav (Okalens 10 kolumner / Mobilkort + Min Ekonomis filterhuvud) -->
        <div id="inv-holdings-container">${renderHoldingsSection(data, holdings, true)}</div>

        <!-- Bottendiagram: Portföljallokering & Totalt värdeskapande -->
        ${renderBottomChartsSection(data, true)}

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
    const me = window.MinEkonomiApp.getUser ? window.MinEkonomiApp.getUser() : null;
    const isOwnPensionHolding = perAcc.some(
      (p) => p.account_category === 'PENSION' && p.owner_user_id != null && Number(p.owner_user_id) === Number(me?.id)
    );
    const canEdit = isAdmin() || (a.status === 'WATCHLIST' && Number(a.tx_count || 0) === 0) || isOwnPensionHolding;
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
      <div id="inv-detail-body" class="space-y-3.5 w-full max-w-full min-w-0 transition-opacity">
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
                    ${renderInKindCostPill(t, true)}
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

  function parseSvDecimalInput(raw) {
    const clean = String(raw ?? '').trim().replace(/[\u00A0\u202F\s]|kr|SEK/gi, '').replace(',', '.');
    if (clean === '') return null;
    if (!/^\d+(?:\.\d+)?$/.test(clean)) return NaN;
    return Number.parseFloat(clean);
  }

  function renderInKindCostPill(t, compactMobile) {
    if (!t || !t.is_external_in_kind_deposit) return '';
    const isManual = String(t.cost_basis_source || '').toUpperCase() === 'MANUAL';
    const effVal = t.effective_cost_basis_sek !== null && t.effective_cost_basis_sek !== undefined
      ? t.effective_cost_basis_sek
      : '0';
    const label = `Anskaffning: ${formatKr(effVal, 0)} · ${isManual ? 'Manuellt' : 'Auto'}`;
    const pillCls = isManual
      ? 'border-teal-200 bg-teal-50 text-teal-800'
      : 'border-slate-200 bg-slate-50 text-slate-700';
    const btnCls = compactMobile
      ? 'inline-flex h-8 w-8 items-center justify-center rounded-md border border-slate-200 bg-white text-xs text-slate-600 hover:border-teal-300 hover:text-teal-800'
      : 'inline-flex h-5 w-5 items-center justify-center rounded border border-slate-200 bg-white text-[11px] leading-none text-slate-600 hover:border-teal-300 hover:text-teal-800';
    return `
      <div class="mt-1 flex flex-wrap items-center gap-1">
        <span class="inline-flex items-center rounded-full border px-2 py-0.5 text-[10px] font-medium tabular-nums ${pillCls}">${esc(label)}</span>
        ${t.can_edit_cost_basis ? `<button type="button" data-edit-cost-basis="${t.id}" title="Justera anskaffningsvärde" class="${btnCls}" aria-label="Justera anskaffningsvärde">✎</button>` : ''}
      </div>
    `;
  }

  function renderCostBasisModal() {
    const m = state.costBasisModal;
    if (!m || !m.tx) return '';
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

    return `
      <div class="fixed inset-0 z-50 flex items-center justify-center drawer-backdrop p-4" id="inv-cb-modal-backdrop">
        <div class="w-full max-w-md rounded-xl border border-slate-200 bg-white p-5 shadow-xl">
          <div class="flex items-start justify-between gap-2">
            <div>
              <h3 class="text-sm font-semibold text-slate-900">Anskaffningsvärde för inbokning</h3>
              <p class="mt-0.5 text-xs text-slate-500">
                ${esc(state.detail?.asset?.name || t.asset_name || 'Värdepapper')} · <span class="tabular-nums">${esc(t.transaction_date)}</span>
              </p>
            </div>
            <button type="button" data-close-cb-modal="1" class="rounded-md p-1 text-slate-400 hover:bg-slate-100 hover:text-slate-700" aria-label="Stäng">✕</button>
          </div>
          <div class="mt-3 flex flex-wrap items-center gap-2 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-[11px] text-slate-600 tabular-nums">
            <span>Typ: <strong class="text-slate-800">${esc(t.broker_type_raw)}</strong></span>
            <span>·</span>
            <span>Antal: <strong class="text-slate-800">${formatQty(t.quantity)} st</strong></span>
            <span>·</span>
            <span>Källa: <strong class="${isManual ? 'text-teal-700' : 'text-slate-800'}">${isManual ? 'Manuellt' : 'Auto'}</strong></span>
          </div>
          <form id="inv-cb-form" class="mt-4 space-y-3">
            <div>
              <label for="inv-cb-total-input" class="block text-xs font-medium text-slate-700">Totalt anskaffningsvärde (SEK)</label>
              <input id="inv-cb-total-input" type="text" inputmode="decimal" value="${esc(totalValStr)}" placeholder="t.ex. 25 000,00"
                class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm tabular-nums focus:border-teal-600 focus:outline-none">
            </div>
            <div>
              <label for="inv-cb-unit-input" class="block text-xs font-medium text-slate-700">GAV per aktie (SEK)</label>
              <input id="inv-cb-unit-input" type="text" inputmode="decimal" value="${esc(unitValStr)}" placeholder="t.ex. 47,17"
                class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm tabular-nums focus:border-teal-600 focus:outline-none">
            </div>
            <p class="text-[11px] leading-relaxed text-slate-500">
              Påverkar endast GAV, Realiserat och kapitalmatrisens <strong>Insatt</strong> — importerat <code>amount_sek</code> och kontosaldo förblir helt oförändrade.
            </p>
            <div class="flex flex-wrap items-center justify-between gap-2 pt-2">
              <div>
                ${isManual ? `<button type="button" id="inv-cb-reset-btn" ${m.saving ? 'disabled' : ''} class="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50 disabled:opacity-50">Återställ till Auto</button>` : ''}
              </div>
              <div class="flex gap-2">
                <button type="button" data-close-cb-modal="1" class="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50">Avbryt</button>
                <button type="submit" id="inv-cb-save-btn" ${m.saving ? 'disabled' : ''} class="rounded-lg bg-teal-700 px-3.5 py-1.5 text-xs font-semibold text-white hover:bg-teal-800 disabled:opacity-50">${m.saving ? 'Sparar…' : 'Spara'}</button>
              </div>
            </div>
          </form>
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
                <input type="text" name="isin" maxlength="12" value="${esc(a.isin || '')}" placeholder="SE0012673267" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm uppercase tabular-nums">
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

  function renderOverviewChart(data, opts = {}) {
    const el = document.getElementById('portfolio-omxspi-chart');
    if (!el) return;
    const accounts = data.accounts_matrix || [];
    const selectedAcc = findSelectedAccount(accounts);
    const scale = getTimelineScale(data);
    const chartStart = state.chartDetached && state.chartStartDate ? state.chartStartDate : scale.cmpDate;
    const chartEnd = state.chartDetached && state.chartEndDate ? state.chartEndDate : scale.valDate;
    const series = slicePerformanceSeries(data.performance_series, chartStart, chartEnd, state.perfCurveMode);
    const mobile = isMobile();
    const labels = series.labels || [];
    if (labels.length === 0 || typeof window.ApexCharts === 'undefined') {
      window.MinEkonomiCharts?.destroyKey?.('inv_performance');
      el.innerHTML = '<div class="flex h-full items-center justify-center text-center text-xs text-slate-400 px-2">Ingen avkastningshistorik ännu — importera transaktioner eller synka kurser för att skapa första datapunkten.</div>';
      return;
    }

    const portData = series.portfolio_pct || [];
    const omxData = series.omxspi_pct || [];
    const primaryLabel = selectedAcc ? formatAccountLabel(selectedAcc) : 'Familjens portfölj';

    const allVals = [0, ...portData, ...omxData].filter((v) => Number.isFinite(v));
    const minVal = Math.min(...allVals);
    const maxVal = Math.max(...allVals);
    const yDecimals = (maxVal - minVal) < 5 ? 1 : 0;

    const chartOptions = {
      chart: {
        type: 'line',
        height: mobile ? 220 : 280,
        toolbar: { show: false },
        fontFamily: 'Inter, sans-serif',
      },
      series: [
        { name: primaryLabel, data: portData },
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
        tickAmount: mobile ? 4 : 8,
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
    };

    if (window.MinEkonomiCharts?.renderPortfolioPerformanceChart) {
      state.chartInstance = window.MinEkonomiCharts.renderPortfolioPerformanceChart(el, chartOptions, {
        chartKey: 'inv_performance',
        animate: opts.animate !== false,
      });
    }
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

    const clearAccountFilter = () => {
      if (!state.accountId) return;
      state.accountId = '';
      loadView();
    };
    document.getElementById('clear-acc-filter-btn')?.addEventListener('click', clearAccountFilter);
    c.querySelectorAll('[data-clear-account-filter]').forEach((el) => {
      el.addEventListener('click', clearAccountFilter);
    });

    c.querySelectorAll('[data-select-account]').forEach((el) => {
      const toggleAcc = () => {
        const aid = el.getAttribute('data-select-account') || '';
        state.accountId = state.accountId === aid ? '' : aid;
        loadView();
      };
      el.addEventListener('click', toggleAcc);
      el.addEventListener('keydown', (e) => {
        if (e.key === 'Enter' || e.key === ' ') {
          e.preventDefault();
          toggleAcc();
        }
      });
    });

    c.querySelectorAll('[data-acc-view]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const nextMode = btn.getAttribute('data-acc-view') === 'cards' ? 'cards' : 'table';
        if (state.accountsViewMode === nextMode) return;
        state.accountsViewMode = nextMode;
        render({ animateCharts: false });
      });
    });

    c.querySelectorAll('[data-alloc-cash]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const nextCash = btn.getAttribute('data-alloc-cash') === '1';
        if (state.allocationIncludeCash === nextCash) return;
        state.allocationIncludeCash = nextCash;
        c.querySelectorAll('[data-alloc-cash]').forEach((b) => {
          const isAct = (b.getAttribute('data-alloc-cash') === '1') === nextCash;
          b.classList.toggle('bg-white', isAct);
          b.classList.toggle('text-slate-900', isAct);
          b.classList.toggle('shadow-sm', isAct);
          b.classList.toggle('text-slate-600', !isAct);
        });
        const subEl = document.getElementById('inv-allocation-subtitle');
        if (subEl) {
          subEl.textContent = nextCash
            ? 'Aktiva innehav och kassa som andel av totalt portföljvärde'
            : 'Aktiva innehavs inbördes portföljvikt (exkl. kassa)';
        }
        renderAllocationChartOnly(state.overview || {}, { animate: false });
      });
    });

    c.querySelectorAll('[data-vc-mode]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const nextMode = btn.getAttribute('data-vc-mode') === 'yearly' ? 'yearly' : 'total';
        if (state.valueCreationMode === nextMode) return;
        state.valueCreationMode = nextMode;
        c.querySelectorAll('[data-vc-mode]').forEach((b) => {
          const isAct = b.getAttribute('data-vc-mode') === nextMode;
          b.classList.toggle('bg-white', isAct);
          b.classList.toggle('text-slate-900', isAct);
          b.classList.toggle('shadow-sm', isAct);
          b.classList.toggle('text-slate-600', !isAct);
        });
        renderValueCreationChartOnly(state.overview || {}, { animate: false });
      });
    });

    c.querySelectorAll('[data-inv-pension-mode]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const nextMode = btn.getAttribute('data-inv-pension-mode') || 'exclude';
        if (state.pensionMode === nextMode) return;
        state.pensionMode = nextMode;
        state.accountId = '';
        state.compareDate = '';
        state.valueDate = '';
        state.chartDetached = false;
        loadView();
      });
    });

    document.getElementById('inv-toggle-mobile-period')?.addEventListener('click', () => {
      state.mobileFilterExpanded = !state.mobileFilterExpanded;
      render({ animateCharts: false });
    });

    c.querySelectorAll('[data-inv-period]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const nextPeriod = btn.getAttribute('data-inv-period') || 'ALL';
        const cmpDt = btn.getAttribute('data-compare-date') || '';
        const bounds = getHistoryBounds(state.overview);
        state.periodFilter = nextPeriod;
        state.compareDate = cmpDt || bounds.min;
        state.valueDate = bounds.max;
        state.chartDetached = false;
        state.chartPreset = nextPeriod;
        state.chartStartDate = state.compareDate;
        state.chartEndDate = state.valueDate;
        loadView();
      });
    });

    const applyGlobalDateChange = (nextCmp, nextVal, debounced, activeThumb) => {
      const bounds = getHistoryBounds(state.overview);
      let cmpDt = nextCmp < bounds.min ? bounds.min : (nextCmp > bounds.max ? bounds.max : nextCmp);
      let valDt = nextVal < bounds.min ? bounds.min : (nextVal > bounds.max ? bounds.max : nextVal);
      if (cmpDt > valDt) {
        if (activeThumb === 'end') valDt = cmpDt;
        else cmpDt = valDt;
      }
      state.compareDate = cmpDt;
      state.valueDate = valDt;
      state.periodFilter = 'CUSTOM';
      state.chartDetached = false;
      state.chartPreset = 'CUSTOM';
      state.chartStartDate = cmpDt;
      state.chartEndDate = valDt;

      if (sliderFetchTimer) {
        window.clearTimeout(sliderFetchTimer);
        sliderFetchTimer = null;
      }

      if (debounced) {
        const scale = getTimelineScale(state.overview);
        const readout = document.getElementById('inv-timeline-range-readout');
        if (readout) readout.textContent = `${cmpDt} – ${valDt}`;
        const cmpInp = document.getElementById('inv-compare-date');
        if (cmpInp) { cmpInp.value = cmpDt; cmpInp.max = valDt; }
        const valInp = document.getElementById('inv-value-date');
        if (valInp) { valInp.value = valDt; valInp.min = cmpDt; }
        applyDualSliderVisuals(c, scale.startDay, scale.endDay, scale.totalDays, activeThumb);
        renderOverviewChart(state.overview || {}, { animate: false });
        sliderFetchTimer = window.setTimeout(() => loadView(), 220);
        return;
      }

      loadView();
    };

    document.getElementById('inv-compare-date')?.addEventListener('change', (e) => {
      const val = e.target.value;
      if (!val) return;
      applyGlobalDateChange(val, state.valueDate || getHistoryBounds(state.overview).max, false, 'start');
    });

    document.getElementById('inv-value-date')?.addEventListener('change', (e) => {
      const val = e.target.value;
      if (!val) return;
      applyGlobalDateChange(state.compareDate || getHistoryBounds(state.overview).min, val, false, 'end');
    });

    const startSlider = document.getElementById('inv-timeline-slider-start');
    const endSlider = document.getElementById('inv-timeline-slider-end');
    if (startSlider && endSlider) {
      const scale = getTimelineScale(state.overview);
      applyDualSliderVisuals(c, scale.startDay, scale.endDay, scale.totalDays, null);
      startSlider.addEventListener('pointerdown', () => {
        applyDualSliderVisuals(c, Number(startSlider.value), Number(endSlider.value), scale.totalDays, 'start');
      });
      endSlider.addEventListener('pointerdown', () => {
        applyDualSliderVisuals(c, Number(startSlider.value), Number(endSlider.value), scale.totalDays, 'end');
      });
      startSlider.addEventListener('input', () => {
        let sVal = Number(startSlider.value);
        const eVal = Number(endSlider.value);
        if (sVal > eVal) { sVal = eVal; startSlider.value = String(sVal); }
        const chosen = scale.dayToDate(sVal);
        startSlider.title = `Jmf datum: ${chosen}`;
        applyGlobalDateChange(chosen, state.valueDate || scale.maxIso, true, 'start');
      });
      endSlider.addEventListener('input', () => {
        const sVal = Number(startSlider.value);
        let eVal = Number(endSlider.value);
        if (eVal < sVal) { eVal = sVal; endSlider.value = String(eVal); }
        const chosen = scale.dayToDate(eVal);
        endSlider.title = `Värde datum: ${chosen}`;
        applyGlobalDateChange(state.compareDate || scale.minIso, chosen, true, 'end');
      });
    }

    const refreshPerformanceLocally = () => {
      const slot = document.getElementById('inv-perf-head-slot');
      if (slot && state.overview) {
        slot.innerHTML = renderPerformanceHeaderInner(state.overview, isMobile());
        bindPerfHeadEvents(slot);
      }
      renderOverviewChart(state.overview || {}, { animate: false });
    };

    const refreshHoldingsLocally = (restoreSearchFocus = false) => {
      const container = document.getElementById('inv-holdings-container');
      if (!container || !state.overview) return;
      let selStart = null;
      let selEnd = null;
      if (restoreSearchFocus) {
        const curInp = document.getElementById('inv-search-input');
        if (curInp) {
          selStart = curInp.selectionStart;
          selEnd = curInp.selectionEnd;
        }
      }
      const holdings = filterAndSortHoldings(state.overview);
      container.innerHTML = renderHoldingsSection(state.overview, holdings, isMobile());
      bindHoldingsEvents(container);
      if (restoreSearchFocus) {
        const inp = document.getElementById('inv-search-input');
        if (inp) {
          inp.focus();
          const pos = selStart !== null ? selStart : inp.value.length;
          const endPos = selEnd !== null ? selEnd : pos;
          inp.setSelectionRange(pos, endPos);
        }
      }
    };

    const bindPerfHeadEvents = (scopeEl) => {
      if (!scopeEl) return;
      scopeEl.querySelector('#chart-clear-account-pill')?.addEventListener('click', clearAccountFilter);
      scopeEl.querySelector('#inv-toggle-mobile-chart-period')?.addEventListener('click', () => {
        state.mobileChartFilterExpanded = !state.mobileChartFilterExpanded;
        refreshPerformanceLocally();
      });
      scopeEl.querySelectorAll('[data-perf-mode]').forEach((btn) => {
        btn.addEventListener('click', () => {
          const nextMode = btn.getAttribute('data-perf-mode') === 'cumulative' ? 'cumulative' : 'rebased';
          if (state.perfCurveMode === nextMode) return;
          state.perfCurveMode = nextMode;
          refreshPerformanceLocally();
        });
      });
      scopeEl.querySelectorAll('[data-chart-preset]').forEach((btn) => {
        btn.addEventListener('click', () => {
          const pid = btn.getAttribute('data-chart-preset') || 'ALL';
          const cmpDt = btn.getAttribute('data-chart-compare') || '';
          const bounds = getHistoryBounds(state.overview);
          state.perfCurveMode = 'rebased';
          state.chartPreset = pid;
          state.chartStartDate = cmpDt || bounds.min;
          state.chartEndDate = bounds.max;
          state.chartDetached = state.chartStartDate !== state.compareDate || state.chartEndDate !== state.valueDate;
          refreshPerformanceLocally();
        });
      });
      scopeEl.querySelector('#inv-chart-from')?.addEventListener('change', (e) => {
        const val = e.target.value;
        if (!val) return;
        const bounds = getHistoryBounds(state.overview);
        state.chartStartDate = val < bounds.min ? bounds.min : val;
        if (state.chartEndDate && state.chartStartDate > state.chartEndDate) state.chartEndDate = state.chartStartDate;
        state.chartPreset = 'CUSTOM';
        state.chartDetached = state.chartStartDate !== state.compareDate || state.chartEndDate !== state.valueDate;
        refreshPerformanceLocally();
      });
      scopeEl.querySelector('#inv-chart-to')?.addEventListener('change', (e) => {
        const val = e.target.value;
        if (!val) return;
        const bounds = getHistoryBounds(state.overview);
        state.chartEndDate = val > bounds.max ? bounds.max : val;
        if (state.chartStartDate && state.chartEndDate < state.chartStartDate) state.chartStartDate = state.chartEndDate;
        state.chartPreset = 'CUSTOM';
        state.chartDetached = state.chartStartDate !== state.compareDate || state.chartEndDate !== state.valueDate;
        refreshPerformanceLocally();
      });
      scopeEl.querySelector('#inv-chart-sync-btn')?.addEventListener('click', () => {
        state.chartDetached = false;
        state.chartPreset = state.periodFilter;
        state.chartStartDate = state.compareDate;
        state.chartEndDate = state.valueDate;
        refreshPerformanceLocally();
      });
    };

    const bindHoldingsEvents = (scopeEl) => {
      if (!scopeEl) return;
      scopeEl.querySelector('#empty-new-watchlist-btn')?.addEventListener('click', openCreateModal);
      scopeEl.querySelectorAll('[data-holdings-view]').forEach((btn) => {
        btn.addEventListener('click', () => {
          const nextMode = btn.getAttribute('data-holdings-view') === 'cards' ? 'cards' : 'table';
          if (state.holdingsViewMode === nextMode) return;
          state.holdingsViewMode = nextMode;
          refreshHoldingsLocally(false);
        });
      });
      scopeEl.querySelector('#inv-mobile-sort')?.addEventListener('change', (e) => {
        const [key, dir] = String(e.target.value || 'market_value_sek:desc').split(':');
        if (key) {
          state.sortKey = key;
          state.sortDir = dir === 'asc' ? 'asc' : 'desc';
          refreshHoldingsLocally(false);
        }
      });
      scopeEl.querySelectorAll('[data-status-pill]').forEach((btn) => {
        btn.addEventListener('click', () => {
          state.statusFilter = btn.getAttribute('data-status-pill') || 'ACTIVE';
          loadView();
        });
      });
      scopeEl.querySelectorAll('[data-sort-key]').forEach((th) => {
        th.addEventListener('click', () => {
          const key = th.getAttribute('data-sort-key');
          if (!key) return;
          if (state.sortKey === key) {
            state.sortDir = state.sortDir === 'asc' ? 'desc' : 'asc';
          } else {
            state.sortKey = key;
            state.sortDir = key === 'name' ? 'asc' : 'desc';
          }
          refreshHoldingsLocally(false);
        });
      });
      scopeEl.querySelector('#inv-account-filter')?.addEventListener('change', (e) => {
        state.accountId = e.target.value;
        loadView();
      });
      scopeEl.querySelector('#inv-search-input')?.addEventListener('input', (e) => {
        state.search = e.target.value;
        refreshHoldingsLocally(true);
      });
      scopeEl.querySelectorAll('[data-jump-asset]').forEach((btn) => {
        btn.addEventListener('click', (e) => {
          e.stopPropagation();
          const aid = btn.getAttribute('data-jump-asset');
          if (aid) window.MinEkonomiApp.navigate(`/investments/asset/${aid}`);
        });
      });
      scopeEl.querySelectorAll('[data-open-asset]').forEach((row) => {
        row.addEventListener('click', () => {
          const aid = row.getAttribute('data-open-asset');
          if (aid) window.MinEkonomiApp.navigate(`/investments/asset/${aid}`);
        });
      });
    };

    bindPerfHeadEvents(document.getElementById('inv-perf-head-slot'));
    bindHoldingsEvents(document.getElementById('inv-holdings-container'));

    c.querySelectorAll('[data-jump-asset]').forEach((btn) => {
      if (btn.closest('#inv-holdings-container')) return;
      btn.addEventListener('click', (e) => {
        e.stopPropagation();
        const aid = btn.getAttribute('data-jump-asset');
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

    c.querySelectorAll('[data-edit-cost-basis]').forEach((btn) => {
      btn.addEventListener('click', (e) => {
        e.stopPropagation();
        const txId = Number(btn.getAttribute('data-edit-cost-basis'));
        const tx = (state.detail?.transactions || []).find((item) => Number(item.id) === txId);
        if (!tx) return;
        state.costBasisModal = { tx, lastEdited: 'total', saving: false };
        render();
        document.getElementById('inv-cb-total-input')?.focus();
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

    c.querySelectorAll('[data-close-cb-modal]').forEach((btn) => {
      btn.addEventListener('click', () => {
        state.costBasisModal = null;
        render();
      });
    });

    const cbTotalInp = document.getElementById('inv-cb-total-input');
    const cbUnitInp = document.getElementById('inv-cb-unit-input');
    if (cbTotalInp && cbUnitInp && state.costBasisModal?.tx) {
      const cbQty = Number.parseFloat(String(state.costBasisModal.tx.quantity || '0')) || 0;
      cbTotalInp.addEventListener('input', () => {
        if (!state.costBasisModal) return;
        state.costBasisModal.lastEdited = 'total';
        const v = parseSvDecimalInput(cbTotalInp.value);
        if (v !== null && Number.isFinite(v) && cbQty > 0) {
          cbUnitInp.value = (v / cbQty).toFixed(4).replace(/\.?0+$/, '').replace('.', ',');
        }
      });
      cbUnitInp.addEventListener('input', () => {
        if (!state.costBasisModal) return;
        state.costBasisModal.lastEdited = 'unit';
        const v = parseSvDecimalInput(cbUnitInp.value);
        if (v !== null && Number.isFinite(v) && cbQty > 0) {
          cbTotalInp.value = (v * cbQty).toFixed(2).replace('.', ',');
        }
      });
    }

    document.getElementById('inv-cb-reset-btn')?.addEventListener('click', async () => {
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
        await loadView();
      } catch (err) {
        if (state.costBasisModal) state.costBasisModal.saving = false;
        window.MinEkonomiApp.toast(err.message || 'Kunde inte återställa anskaffningsvärdet.', 'error');
        render();
      }
    });

    document.getElementById('inv-cb-form')?.addEventListener('submit', async (e) => {
      e.preventDefault();
      const m = state.costBasisModal;
      if (!m?.tx || m.saving) return;
      const totalRaw = String(document.getElementById('inv-cb-total-input')?.value || '').trim();
      const unitRaw = String(document.getElementById('inv-cb-unit-input')?.value || '').trim();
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
        await loadView();
      } catch (err) {
        if (state.costBasisModal) state.costBasisModal.saving = false;
        window.MinEkonomiApp.toast(err.message || 'Kunde inte spara anskaffningsvärdet.', 'error');
        render();
      }
    });

    document.getElementById('inv-asset-form')?.addEventListener('submit', async (e) => {
      e.preventDefault();
      const fd = new FormData(e.target);
      const isEdit = state.assetModal?.mode === 'edit';
      const rawIsin = String(fd.get('isin') || '').replace(/\s+/g, '').toUpperCase();
      const normalizedIsin = rawIsin === '' ? null : rawIsin;
      if (normalizedIsin !== null && !/^[A-Z]{2}[A-Z0-9]{9}[0-9]$/.test(normalizedIsin)) {
        window.MinEkonomiApp.toast('Ogiltigt ISIN-format. Ange exakt 12 tecken (t.ex. SE0012673267) eller lämna tomt.', 'error');
        return;
      }
      const payload = {
        name: String(fd.get('name') || '').trim(),
        isin: normalizedIsin,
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
      } else if (!isEdit) {
        payload.status = 'WATCHLIST';
      }
      if (isEdit) {
        payload.id = Number(fd.get('id'));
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
    if (sliderFetchTimer) {
      window.clearTimeout(sliderFetchTimer);
      sliderFetchTimer = null;
    }
    if (state.loadAbort) {
      try { state.loadAbort.abort(); } catch { /* Ignorera */ }
      state.loadAbort = null;
    }
    destroyChart();
    state.container = container;
    state.assetId = assetId;
    state.overview = null;
    state.detail = null;
    state.loadError = null;
    state.hasRenderedCharts = false;
    loadView();
  }

  return { mount };
})();
