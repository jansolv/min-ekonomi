'use strict';

/**
 * Min Ekonomi — Centraliserad ApexCharts-wrapper (Nordisk Fintech, svensk formatering).
 * Ingen rå JS eller HTML från AI exekveras någonsin.
 */
window.MinEkonomiCharts = (() => {
  const PALETTE = ['#0F766E', '#2563EB', '#D97706', '#7C3AED', '#059669', '#475569', '#E11D48'];
  const ALLOWED_AI_TYPES = ['bar', 'horizontal_bar', 'line', 'area', 'donut'];
  const ALLOWED_UNITS = ['SEK', '%', 'antal'];
  const MONTH_SHORT_SV = ['', 'Jan', 'Feb', 'Mar', 'Apr', 'Maj', 'Jun', 'Jul', 'Aug', 'Sep', 'Okt', 'Nov', 'Dec'];

  function formatYmLabelSv(ym, fallback) {
    const match = String(ym || '').match(/^(\d{4})-(\d{2})$/);
    if (match) {
      const m = Number.parseInt(match[2], 10);
      if (m >= 1 && m <= 12) {
        return `${MONTH_SHORT_SV[m]} ${match[1]}`;
      }
    }
    return String(fallback || '');
  }

  const instances = new Map();
  const cashflowHiddenGroups = new Map();
  const cashflowMeta = new Map();

  function buildCashflowMonthAnnotations(source, labels, selectedYm) {
    if (!selectedYm || !Array.isArray(source) || !Array.isArray(labels)) {
      return { xaxis: [] };
    }
    const target = String(selectedYm);
    const idx = source.findIndex((m) => String(m && m.ym ? m.ym : '') === target);
    if (idx < 0 || !labels[idx]) {
      return { xaxis: [] };
    }
    return {
      xaxis: [
        {
          x: labels[idx],
          borderColor: '#0F766E',
          strokeDashArray: 0,
          borderWidth: 1.5,
          opacity: 0.65,
          label: {
            text: 'Vald',
            borderColor: '#0F766E',
            orientation: 'horizontal',
            offsetY: -4,
            style: {
              color: '#FFFFFF',
              background: '#0F766E',
              fontSize: '9.5px',
              fontWeight: 600,
              padding: { left: 5, right: 5, top: 1, bottom: 2 },
            },
          },
        },
      ],
    };
  }

  function setCashflowSelectedMonth(chartKey, selectedYm) {
    const key = chartKey || 'dash_cashflow';
    const entry = instances.get(key);
    const meta = cashflowMeta.get(key);
    if (!entry || !entry.chart || !meta || !document.body.contains(entry.el)) {
      return false;
    }
    meta.selectedYm = selectedYm ? String(selectedYm) : null;
    try {
      entry.chart.updateOptions(
        { annotations: buildCashflowMonthAnnotations(meta.source, meta.labels, meta.selectedYm) },
        false,
        false
      );
      return true;
    } catch {
      return false;
    }
  }

  function formatSignedUnit(val, unit = 'SEK', decimals = null) {
    const num = Number(val);
    if (!Number.isFinite(num) || num === 0) return formatUnit(0, unit, decimals);
    return num > 0 ? `+${formatUnit(num, unit, decimals)}` : formatUnit(num, unit, decimals);
  }

  function formatNumber(val, decimals = 0) {
    const num = Number(val);
    if (!Number.isFinite(num)) return '0';
    const isNeg = num < 0;
    const abs = Math.abs(num);
    const fixed = abs.toFixed(decimals);
    const [intPart, decPart] = fixed.split('.');
    const grouped = intPart.replace(/\B(?=(\d{3})+(?!\d))/g, '\u00A0');
    const sign = isNeg ? '\u2212' : '';
    return decimals > 0 ? `${sign}${grouped},${decPart}` : `${sign}${grouped}`;
  }

  function formatUnit(val, unit = 'SEK', decimals = null) {
    if (unit === '%') {
      return `${formatNumber(val, decimals ?? 1)} %`;
    }
    if (unit === 'antal') {
      return formatNumber(val, decimals ?? 0);
    }
    return `${formatNumber(val, decimals ?? 0)} kr`;
  }

  function destroyKey(key) {
    const prev = instances.get(key);
    const chart = prev && prev.chart ? prev.chart : prev;
    if (chart && typeof chart.destroy === 'function') {
      try {
        chart.destroy();
      } catch {
        // Ignorera redan borttagen DOM-nod
      }
    }
    instances.delete(key);
    cashflowMeta.delete(key);
  }

  function destroyPrefix(prefix) {
    for (const key of Array.from(instances.keys())) {
      if (key.startsWith(prefix)) {
        destroyKey(key);
      }
    }
  }

  function destroyAll() {
    for (const key of Array.from(instances.keys())) {
      destroyKey(key);
    }
  }

  function normalizeChartOptions(options, animate = true) {
    const baseChart = (options && options.chart && typeof options.chart === 'object') ? options.chart : {};
    const existingAnim = (baseChart.animations && typeof baseChart.animations === 'object') ? baseChart.animations : null;
    const explicitDisabled = existingAnim && existingAnim.enabled === false;
    const shouldAnimate = Boolean(animate) && !explicitDisabled;
    const normalizedAnimations = shouldAnimate
      ? {
          ...(existingAnim || {}),
          enabled: true,
          speed: Number.isFinite(Number(existingAnim?.speed)) ? Number(existingAnim.speed) : 240,
          animateGradually: { enabled: false },
          dynamicAnimation: { enabled: false },
        }
      : {
          enabled: false,
          animateGradually: { enabled: false },
          dynamicAnimation: { enabled: false },
        };

    return {
      ...options,
      chart: {
        ...baseChart,
        animations: normalizedAnimations,
      },
    };
  }

  function mount(key, el, options, opts = {}) {
    if (!el || typeof window.ApexCharts === 'undefined') {
      return null;
    }
    destroyKey(key);
    el.innerHTML = '';
    const animate = opts.animate !== false;
    const finalOptions = normalizeChartOptions(options, animate);
    const type = String(finalOptions.chart?.type || '');
    const stacked = Boolean(finalOptions.chart?.stacked);
    const seriesCount = Array.isArray(finalOptions.series) ? finalOptions.series.length : 0;
    const chart = new window.ApexCharts(el, finalOptions);
    instances.set(key, { chart, el, type, stacked, seriesCount });
    chart.render();
    return chart;
  }

  function updateOrMount(key, el, options, opts = {}) {
    if (!el || typeof window.ApexCharts === 'undefined') {
      return null;
    }
    const prev = instances.get(key);
    const type = String(options?.chart?.type || '');
    const stacked = Boolean(options?.chart?.stacked);
    const seriesCount = Array.isArray(options?.series) ? options.series.length : 0;
    const canReuse = prev
      && prev.chart
      && prev.el === el
      && document.body.contains(el)
      && prev.type === type
      && prev.stacked === stacked
      && prev.seriesCount === seriesCount
      && typeof prev.chart.updateOptions === 'function';

    if (canReuse) {
      const noAnimOptions = normalizeChartOptions(options, false);
      try {
        prev.chart.updateOptions(noAnimOptions, false, false);
        return prev.chart;
      } catch {
        return mount(key, el, options, { animate: false });
      }
    }

    return mount(key, el, options, opts);
  }

  function renderPortfolioPerformanceChart(el, chartOptions, opts = {}) {
    if (!el || !chartOptions || typeof window.ApexCharts === 'undefined') {
      return null;
    }
    const chartKey = (opts && opts.chartKey) ? String(opts.chartKey) : 'inv_performance';
    return updateOrMount(chartKey, el, chartOptions, { animate: opts.animate !== false });
  }

  function renderCashflowChart(el, monthlyCashflow, opts = {}) {
    if (!el || !Array.isArray(monthlyCashflow) || monthlyCashflow.length === 0) return null;
    const mode = opts && opts.mode === 'r12' ? 'r12' : 'monthly';
    const chartKey = (opts && opts.chartKey) ? String(opts.chartKey) : 'dash_cashflow';
    const r12Data = (opts && Array.isArray(opts.r12Data)) ? opts.r12Data : [];
    const useR12 = mode === 'r12' && r12Data.length === monthlyCashflow.length;

    const source = useR12 ? r12Data : monthlyCashflow;
    const labels = source.map((m) => String(m.label || ''));
    const isForecastArr = source.map((m) => Boolean(m && (m.is_forecast === true || m.is_actual === false)));
    const forecastCount = isForecastArr.filter(Boolean).length;
    const allForecast = source.length > 0 && forecastCount >= source.length;
    const onMonthSelect = typeof opts.onMonthSelect === 'function' ? opts.onMonthSelect : null;
    const selectedYm = opts.selectedYm ? String(opts.selectedYm) : null;
    const monthAnnotations = buildCashflowMonthAnnotations(source, labels, selectedYm);

    el.classList.toggle('cashflow-clickable', Boolean(onMonthSelect));

    let lastClickKey = '';
    let lastClickAt = 0;
    const triggerMonthSelect = (idx) => {
      if (!onMonthSelect || typeof idx !== 'number' || idx < 0 || idx >= source.length) return;
      const ym = source[idx] && source[idx].ym ? String(source[idx].ym) : '';
      if (!/^\d{4}-(0[1-9]|1[0-2])$/.test(ym)) return;
      const now = Date.now();
      if (ym === lastClickKey && now - lastClickAt < 120) return;
      lastClickKey = ym;
      lastClickAt = now;
      onMonthSelect(ym);
    };

    const chartEvents = onMonthSelect
      ? {
          dataPointSelection: (_event, _chartContext, config) => {
            if (config && typeof config.dataPointIndex === 'number' && config.dataPointIndex >= 0) {
              triggerMonthSelect(config.dataPointIndex);
            }
          },
          xAxisLabelClick: (_event, _chartContext, config) => {
            if (config && typeof config.labelIndex === 'number' && config.labelIndex >= 0) {
              triggerMonthSelect(config.labelIndex);
            }
          },
          click: (_event, _chartContext, config) => {
            if (config && typeof config.dataPointIndex === 'number' && config.dataPointIndex >= 0) {
              triggerMonthSelect(config.dataPointIndex);
            }
          },
        }
      : {};

    if (useR12) {
      if (el.querySelector('.cashflow-custom-legend')) {
        destroyKey(chartKey);
        el.innerHTML = '';
      }
      const r12Options = {
        chart: {
          height: 270,
          type: 'line',
          stacked: false,
          toolbar: { show: false },
          fontFamily: 'Inter, ui-sans-serif, system-ui, sans-serif',
          events: chartEvents,
        },
        states: {
          active: {
            allowMultipleDataPointsSelection: false,
            filter: { type: 'none' },
          },
        },
        annotations: monthAnnotations,
        colors: ['#059669', '#E11D48', '#0F766E', '#94A3B8'],
        stroke: allForecast
          ? { width: [0, 0, 2.5, 2], dashArray: [0, 0, 4, 5], curve: 'smooth' }
          : { width: [0, 0, 2.5, 2], dashArray: [0, 0, 0, 5], curve: 'smooth' },
        plotOptions: {
          bar: { columnWidth: '48%', borderRadius: 3 },
        },
        series: [
          { name: 'Inkomster', type: 'column', data: r12Data.map((m) => Number(m.income || 0)) },
          { name: 'Utgifter', type: 'column', data: r12Data.map((m) => Number(m.expense || 0)) },
          { name: 'Snittresultat (R12)', type: 'line', data: r12Data.map((m) => Number(m.net_result || 0)) },
          { name: 'Snittbudget (R12)', type: 'line', data: r12Data.map((m) => Number(m.net_budget || 0)) },
        ],
        xaxis: {
          categories: labels,
          axisBorder: { show: false },
          axisTicks: { show: false },
          labels: { style: { colors: '#64748B', fontSize: '11px' } },
        },
        yaxis: {
          labels: {
            style: { colors: '#64748B', fontSize: '11px' },
            formatter: (v) => `${formatNumber(v / 1000, 0)} tkr`,
          },
        },
        grid: { borderColor: '#E2E8F0', strokeDashArray: 4 },
        legend: { position: 'top', horizontalAlign: 'left', fontSize: '11px' },
        tooltip: {
          shared: true,
          intersect: false,
          x: {
            formatter: (_, ctx) => {
              const idx = ctx && typeof ctx.dataPointIndex === 'number' ? ctx.dataPointIndex : -1;
              const item = idx >= 0 ? source[idx] : null;
              const base = item ? formatYmLabelSv(item.ym, item.label) : '';
              const fcSuffix = (idx >= 0 && isForecastArr[idx]) ? ' (Prognos)' : '';
              const cnt = item && Number.isFinite(Number(item.r12_months_count)) ? Number(item.r12_months_count) : 12;
              const hint = onMonthSelect ? ' · Klicka för att visa månaden' : '';
              return `${base}${fcSuffix} · Snitt ${cnt} mån${hint}`;
            },
          },
          y: {
            formatter: (v) => `${formatUnit(v, 'SEK', 0)}/mån`,
          },
        },
      };
      if (allForecast) {
        r12Options.fill = { opacity: [0.55, 0.55, 1, 1] };
      } else if (forecastCount > 0) {
        r12Options.forecastDataPoints = { count: forecastCount, fillOpacity: 0.5, dashArray: 4 };
      }
      const r12Chart = updateOrMount(chartKey, el, r12Options, { animate: opts.animate !== false });
      cashflowMeta.set(chartKey, { source, labels, selectedYm, onMonthSelect });
      return r12Chart;
    }

    // Månadsvis: stackade staplar (utfall inom budget + kvarvarande budget + överskjutande utfall) + ostackade linjer
    const incWithin = [];
    const incRemaining = [];
    const incExcess = [];
    const expWithin = [];
    const expRemaining = [];
    const expExcess = [];

    for (let i = 0; i < monthlyCashflow.length; i++) {
      const m = monthlyCashflow[i] || {};
      const isFc = isForecastArr[i];
      const incBud = Math.max(0, Number(m.income_budget || 0));
      const incAct = isFc ? 0 : Math.max(0, Number(m.income_actual || 0));
      const expBud = Math.max(0, Number(m.expense_budget || 0));
      const expAct = isFc ? 0 : Math.max(0, Number(m.expense_actual || 0));

      incWithin.push(Math.min(incAct, incBud));
      incRemaining.push(Math.max(0, incBud - incAct));
      incExcess.push(Math.max(0, incAct - incBud));

      expWithin.push(Math.min(expAct, expBud));
      expRemaining.push(Math.max(0, expBud - expAct));
      expExcess.push(Math.max(0, expAct - expBud));
    }

    const seriesColors = ['#059669', '#059669', '#065F46', '#E11D48', '#E11D48', '#9F1239', '#0F766E', '#94A3B8'];
    const series = [
      { name: 'Inkomster', group: 'income', type: 'column', data: incWithin },
      { name: 'Inkomster (kvarvarande budget)', group: 'income', type: 'column', data: incRemaining },
      { name: 'Inkomster (över budget)', group: 'income', type: 'column', data: incExcess },
      { name: 'Utgifter', group: 'expense', type: 'column', data: expWithin },
      { name: 'Utgifter (kvarvarande budget)', group: 'expense', type: 'column', data: expRemaining },
      { name: 'Utgifter (över budget)', group: 'expense', type: 'column', data: expExcess },
      { name: 'Ack. resultat / prognos', type: 'line', data: monthlyCashflow.map((m) => Number(m.cum_actual_forecast || 0)) },
      { name: 'Ack. budget', type: 'line', data: monthlyCashflow.map((m) => Number(m.cum_budget || 0)) },
    ];

    const legendGroups = [
      {
        key: 'income',
        label: 'Inkomster',
        seriesNames: ['Inkomster', 'Inkomster (kvarvarande budget)', 'Inkomster (över budget)'],
        markerHtml: '<span style="display:inline-block;width:9px;height:9px;border-radius:9999px;background:#059669;"></span>',
      },
      {
        key: 'expense',
        label: 'Utgifter',
        seriesNames: ['Utgifter', 'Utgifter (kvarvarande budget)', 'Utgifter (över budget)'],
        markerHtml: '<span style="display:inline-block;width:9px;height:9px;border-radius:9999px;background:#E11D48;"></span>',
      },
      {
        key: 'cum_actual',
        label: 'Ack. resultat / prognos',
        seriesNames: ['Ack. resultat / prognos'],
        markerHtml: '<span style="display:inline-block;width:12px;height:2.5px;border-radius:2px;background:#0F766E;"></span>',
      },
      {
        key: 'cum_budget',
        label: 'Ack. budget',
        seriesNames: ['Ack. budget'],
        markerHtml: '<span style="display:inline-block;width:12px;height:0;border-top:2px dashed #94A3B8;"></span>',
      },
    ];

    let hiddenSet = cashflowHiddenGroups.get(chartKey);
    if (!hiddenSet) {
      hiddenSet = new Set();
      cashflowHiddenGroups.set(chartKey, hiddenSet);
    }

    let legendEl = el.querySelector('.cashflow-custom-legend');
    let canvasEl = el.querySelector('.cashflow-chart-canvas');
    if (!legendEl || !canvasEl) {
      destroyKey(chartKey);
      el.innerHTML = '';
      legendEl = document.createElement('div');
      legendEl.className = 'cashflow-custom-legend flex flex-wrap items-center gap-x-3 gap-y-1.5 px-1 pb-1 text-[11px] text-slate-600';
      canvasEl = document.createElement('div');
      canvasEl.className = 'cashflow-chart-canvas';
      el.appendChild(legendEl);
      el.appendChild(canvasEl);
    }

    const syncLegendButtons = () => {
      legendEl.querySelectorAll('[data-cf-legend-key]').forEach((btn) => {
        const gKey = btn.getAttribute('data-cf-legend-key') || '';
        const isHidden = hiddenSet.has(gKey);
        btn.setAttribute('aria-pressed', isHidden ? 'false' : 'true');
        btn.classList.toggle('opacity-40', isHidden);
        btn.classList.toggle('line-through', isHidden);
      });
    };

    const chartOptions = {
      chart: {
        height: 248,
        type: 'line',
        stacked: true,
        stackOnlyBar: true,
        toolbar: { show: false },
        fontFamily: 'Inter, ui-sans-serif, system-ui, sans-serif',
        events: chartEvents,
      },
      states: {
        active: {
          allowMultipleDataPointsSelection: false,
          filter: { type: 'none' },
        },
      },
      annotations: monthAnnotations,
      colors: seriesColors,
      stroke: {
        width: [0, 1.5, 0, 0, 1.5, 0, 2.5, 2],
        dashArray: [0, 4, 0, 0, 4, 0, allForecast ? 4 : 0, 5],
        colors: seriesColors,
        curve: 'smooth',
      },
      fill: {
        opacity: [1, 0.42, 1, 1, 0.42, 1, 1, 1],
      },
      plotOptions: {
        bar: {
          columnWidth: '54%',
          borderRadius: 3,
          borderRadiusApplication: 'end',
          borderRadiusWhenStacked: 'last',
        },
      },
      series,
      xaxis: {
        categories: labels,
        axisBorder: { show: false },
        axisTicks: { show: false },
        labels: { style: { colors: '#64748B', fontSize: '11px' } },
      },
      yaxis: {
        labels: {
          style: { colors: '#64748B', fontSize: '11px' },
          formatter: (v) => `${formatNumber(v / 1000, 0)} tkr`,
        },
      },
      grid: { borderColor: '#E2E8F0', strokeDashArray: 4 },
      legend: { show: false },
      tooltip: {
        shared: true,
        intersect: false,
        custom: ({ dataPointIndex }) => {
          const idx = typeof dataPointIndex === 'number' ? dataPointIndex : -1;
          const item = idx >= 0 ? monthlyCashflow[idx] : null;
          if (!item) return '';
          const isFc = Boolean(isForecastArr[idx]);
          const title = `${formatYmLabelSv(item.ym, item.label)}${isFc ? ' (Prognos)' : ''}`;
          const incActVal = Number(item.income_actual || 0);
          const incBudVal = Number(item.income_budget || 0);
          const expActVal = Number(item.expense_actual || 0);
          const expBudVal = Number(item.expense_budget || 0);
          const cumActVal = Number(item.cum_actual_forecast || 0);
          const cumBudVal = Number(item.cum_budget || 0);

          const rows = [];
          if (!hiddenSet.has('income')) {
            if (isFc) {
              rows.push(
                '<div style="display:flex;justify-content:space-between;align-items:baseline;gap:14px;margin:3px 0;">'
                + '<span style="color:#475569;"><span style="display:inline-block;width:8px;height:8px;border-radius:9999px;background:#059669;opacity:0.55;margin-right:6px;"></span>Inkomster (budget)</span>'
                + `<span style="font-variant-numeric:tabular-nums;font-weight:600;color:#0F172A;">${formatUnit(incBudVal, 'SEK', 0)}</span>`
                + '</div>'
              );
            } else {
              const incDiff = incActVal - incBudVal;
              const incDiffColor = incDiff >= 0 ? '#059669' : '#E11D48';
              rows.push(
                '<div style="display:flex;justify-content:space-between;align-items:baseline;gap:14px;margin:3px 0;">'
                + '<span style="color:#475569;"><span style="display:inline-block;width:8px;height:8px;border-radius:9999px;background:#059669;margin-right:6px;"></span>Inkomster</span>'
                + `<span style="font-variant-numeric:tabular-nums;font-weight:600;color:#0F172A;">${formatUnit(incActVal, 'SEK', 0)}</span>`
                + '</div>'
                + `<div style="font-size:10.5px;color:#64748B;text-align:right;margin:-1px 0 4px 14px;font-variant-numeric:tabular-nums;">Budget ${formatUnit(incBudVal, 'SEK', 0)} · <span style="color:${incDiffColor};font-weight:600;">${formatSignedUnit(incDiff, 'SEK', 0)}</span></div>`
              );
            }
          }
          if (!hiddenSet.has('expense')) {
            if (isFc) {
              rows.push(
                '<div style="display:flex;justify-content:space-between;align-items:baseline;gap:14px;margin:3px 0;">'
                + '<span style="color:#475569;"><span style="display:inline-block;width:8px;height:8px;border-radius:9999px;background:#E11D48;opacity:0.55;margin-right:6px;"></span>Utgifter (budget)</span>'
                + `<span style="font-variant-numeric:tabular-nums;font-weight:600;color:#0F172A;">${formatUnit(expBudVal, 'SEK', 0)}</span>`
                + '</div>'
              );
            } else {
              const expDiff = expActVal - expBudVal;
              const expDiffColor = expDiff > 0 ? '#E11D48' : '#059669';
              rows.push(
                '<div style="display:flex;justify-content:space-between;align-items:baseline;gap:14px;margin:3px 0;">'
                + '<span style="color:#475569;"><span style="display:inline-block;width:8px;height:8px;border-radius:9999px;background:#E11D48;margin-right:6px;"></span>Utgifter</span>'
                + `<span style="font-variant-numeric:tabular-nums;font-weight:600;color:#0F172A;">${formatUnit(expActVal, 'SEK', 0)}</span>`
                + '</div>'
                + `<div style="font-size:10.5px;color:#64748B;text-align:right;margin:-1px 0 4px 14px;font-variant-numeric:tabular-nums;">Budget ${formatUnit(expBudVal, 'SEK', 0)} · <span style="color:${expDiffColor};font-weight:600;">${formatSignedUnit(expDiff, 'SEK', 0)}</span></div>`
              );
            }
          }

          const lineRows = [];
          if (!hiddenSet.has('cum_actual')) {
            lineRows.push(
              '<div style="display:flex;justify-content:space-between;align-items:baseline;gap:14px;margin:3px 0;">'
              + '<span style="color:#475569;"><span style="display:inline-block;width:10px;height:2px;background:#0F766E;vertical-align:middle;margin-right:6px;"></span>Ack. resultat / prognos</span>'
              + `<span style="font-variant-numeric:tabular-nums;font-weight:600;color:#0F766E;">${formatUnit(cumActVal, 'SEK', 0)}</span>`
              + '</div>'
            );
          }
          if (!hiddenSet.has('cum_budget')) {
            lineRows.push(
              '<div style="display:flex;justify-content:space-between;align-items:baseline;gap:14px;margin:3px 0;">'
              + '<span style="color:#475569;"><span style="display:inline-block;width:10px;height:0;border-top:2px dashed #94A3B8;vertical-align:middle;margin-right:6px;"></span>Ack. budget</span>'
              + `<span style="font-variant-numeric:tabular-nums;font-weight:600;color:#475569;">${formatUnit(cumBudVal, 'SEK', 0)}</span>`
              + '</div>'
            );
          }

          const divider = (rows.length > 0 && lineRows.length > 0)
            ? '<div style="margin:5px 0;border-top:1px solid #E2E8F0;"></div>'
            : '';

          const clickHint = onMonthSelect
            ? '<div style="margin-top:6px;padding-top:5px;border-top:1px solid #F1F5F9;font-size:10.5px;color:#0F766E;font-weight:500;">Klicka för att visa månaden i tabellerna nedan</div>'
            : '';

          return (
            '<div style="padding:10px 12px;font-family:Inter,ui-sans-serif,system-ui,sans-serif;font-size:12px;min-width:230px;">'
            + `<div style="font-weight:600;color:#0F172A;margin-bottom:6px;border-bottom:1px solid #E2E8F0;padding-bottom:4px;">${title}</div>`
            + rows.join('')
            + divider
            + lineRows.join('')
            + clickHint
            + '</div>'
          );
        },
      },
    };
    if (!allForecast && forecastCount > 0) {
      chartOptions.forecastDataPoints = { count: forecastCount, fillOpacity: 0.42, dashArray: 4 };
    }

    const chart = updateOrMount(chartKey, canvasEl, chartOptions, { animate: opts.animate !== false });
    cashflowMeta.set(chartKey, { source, labels, selectedYm, onMonthSelect });

    // Rendera/återbind ren 4-punkts klickbar custom-legend
    legendEl.innerHTML = legendGroups.map((g) => (
      `<button type="button" data-cf-legend-key="${g.key}" aria-pressed="${hiddenSet.has(g.key) ? 'false' : 'true'}"`
      + ' class="inline-flex items-center gap-1.5 rounded px-1 py-0.5 font-medium hover:bg-slate-100 transition-opacity cursor-pointer">'
      + g.markerHtml
      + `<span>${g.label}</span>`
      + '</button>'
    )).join('');
    syncLegendButtons();

    if (chart) {
      legendGroups.forEach((g) => {
        if (hiddenSet.has(g.key)) {
          g.seriesNames.forEach((sn) => {
            try { chart.hideSeries(sn); } catch { /* Ignorera */ }
          });
        }
      });
    }

    legendEl.querySelectorAll('[data-cf-legend-key]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const gKey = btn.getAttribute('data-cf-legend-key') || '';
        const grp = legendGroups.find((g) => g.key === gKey);
        const entry = instances.get(chartKey);
        const activeChart = entry && entry.chart ? entry.chart : chart;
        if (!grp || !activeChart) return;
        const willHide = !hiddenSet.has(gKey);
        if (willHide) {
          hiddenSet.add(gKey);
          grp.seriesNames.forEach((sn) => {
            try { activeChart.hideSeries(sn); } catch { /* Ignorera */ }
          });
        } else {
          hiddenSet.delete(gKey);
          grp.seriesNames.forEach((sn) => {
            try { activeChart.showSeries(sn); } catch { /* Ignorera */ }
          });
        }
        syncLegendButtons();
      });
    });

    return chart;
  }

  function renderNetWorthChart(el, netWorthSeries, includeRealEstate = true, includePension = false, opts = {}) {
    if (!el || !netWorthSeries || !Array.isArray(netWorthSeries.labels) || netWorthSeries.labels.length === 0) return null;
    const mode = opts && opts.mode === 'r12' ? 'r12' : 'monthly';
    const chartKey = (opts && opts.chartKey) ? String(opts.chartKey) : 'dash_networth';
    const r12 = netWorthSeries.rolling_12m_avg && typeof netWorthSeries.rolling_12m_avg === 'object'
      ? netWorthSeries.rolling_12m_avg
      : null;
    const useR12 = mode === 'r12' && r12 !== null && Array.isArray(r12.net_worth);
    const src = useR12 ? r12 : netWorthSeries;
    const r12Counts = useR12 && Array.isArray(r12.r12_months_count) ? r12.r12_months_count : [];
    const monthKeys = Array.isArray(netWorthSeries.months) ? netWorthSeries.months : [];
    const isForecastArr = Array.isArray(netWorthSeries.is_forecast)
      ? netWorthSeries.is_forecast.map(Boolean)
      : [];
    const rawForecastCount = Number(netWorthSeries.forecast_count);
    const forecastCount = Number.isFinite(rawForecastCount)
      ? Math.max(0, Math.floor(rawForecastCount))
      : isForecastArr.filter(Boolean).length;
    const allForecast = netWorthSeries.labels.length > 0 && forecastCount >= netWorthSeries.labels.length;

    const series = [
      { name: 'Nettoförmögenhet', data: (src.net_worth || []).map(Number) },
      { name: 'Investeringar', data: (src.investments || []).map(Number) },
      { name: 'Likviditet', data: (src.liquidity || []).map(Number) },
    ];
    if (includeRealEstate && Array.isArray(src.real_estate_debt)) {
      const hasAnyRe = src.real_estate_debt.some((v) => Number(v) !== 0);
      if (hasAnyRe) {
        series.push({ name: 'Fastigheter & skulder', data: src.real_estate_debt.map(Number) });
      }
    }
    if (includePension && Array.isArray(src.pension)) {
      const hasAnyPension = src.pension.some((v) => Number(v) !== 0);
      if (hasAnyPension) {
        series.push({ name: 'Pension', data: src.pension.map(Number) });
      }
    }

    const nwOptions = {
      chart: {
        height: 250,
        type: 'area',
        toolbar: { show: false },
        fontFamily: 'Inter, ui-sans-serif, system-ui, sans-serif',
      },
      colors: ['#0F766E', '#2563EB', '#059669', '#475569', '#7C3AED'],
      stroke: {
        curve: 'smooth',
        width: [2.5, 2, 1.75, 1.5, 2],
        dashArray: allForecast ? 4 : 0,
      },
      fill: {
        type: 'gradient',
        gradient: { opacityFrom: 0.16, opacityTo: 0.02, stops: [0, 95, 100] },
      },
      dataLabels: { enabled: false },
      series,
      xaxis: {
        categories: netWorthSeries.labels,
        axisBorder: { show: false },
        axisTicks: { show: false },
        labels: { style: { colors: '#64748B', fontSize: '11px' } },
      },
      yaxis: {
        labels: {
          style: { colors: '#64748B', fontSize: '11px' },
          formatter: (v) => `${formatNumber(v / 1000, 0)} tkr`,
        },
      },
      grid: { borderColor: '#E2E8F0', strokeDashArray: 4 },
      legend: { position: 'top', horizontalAlign: 'left', fontSize: '11px' },
      tooltip: {
        shared: true,
        x: {
          formatter: (_, ctx) => {
            const idx = ctx && typeof ctx.dataPointIndex === 'number' ? ctx.dataPointIndex : -1;
            const ym = idx >= 0 && monthKeys[idx] !== undefined ? monthKeys[idx] : '';
            const lbl = idx >= 0 ? String(netWorthSeries.labels[idx] || '') : '';
            const base = formatYmLabelSv(ym, lbl);
            const fcSuffix = (idx >= 0 && isForecastArr[idx]) ? ' (Prognos)' : '';
            if (useR12) {
              const cnt = idx >= 0 && r12Counts[idx] !== undefined ? Number(r12Counts[idx]) : 12;
              return `${base}${fcSuffix} · Snitt ${cnt} mån`;
            }
            return `${base}${fcSuffix}`;
          },
        },
        y: { formatter: (v) => formatUnit(v, 'SEK', 0) },
      },
    };
    if (forecastCount > 0) {
      nwOptions.forecastDataPoints = { count: forecastCount, fillOpacity: 0.45, dashArray: 4 };
    }

    return updateOrMount(chartKey, el, nwOptions, { animate: opts.animate !== false });
  }

  function renderAiUsageChart(el, monthly) {
    if (!el || !monthly || !Array.isArray(monthly.labels) || !Array.isArray(monthly.series)) return null;
    if (monthly.series.length === 0) {
      el.innerHTML = '<div class="flex h-48 items-center justify-center text-xs text-slate-400">Ingen AI-användning registrerad för vald period.</div>';
      return null;
    }
    return mount('admin_ai_usage', el, {
      chart: {
        height: 240,
        type: 'bar',
        stacked: true,
        toolbar: { show: false },
        fontFamily: 'Inter, ui-sans-serif, system-ui, sans-serif',
      },
      colors: monthly.series.map((s, idx) => s.color || PALETTE[idx % PALETTE.length]),
      plotOptions: { bar: { columnWidth: '48%', borderRadius: 3 } },
      dataLabels: { enabled: false },
      series: monthly.series.map((s) => ({
        name: String(s.name || s.workflow_type || 'AI'),
        data: (s.data || []).map(Number),
      })),
      xaxis: {
        categories: monthly.labels,
        axisBorder: { show: false },
        axisTicks: { show: false },
        labels: { style: { colors: '#64748B', fontSize: '11px' } },
      },
      yaxis: {
        labels: {
          style: { colors: '#64748B', fontSize: '11px' },
          formatter: (v) => `$${Number(v).toFixed(3)}`,
        },
      },
      grid: { borderColor: '#E2E8F0', strokeDashArray: 4 },
      legend: { position: 'top', horizontalAlign: 'left', fontSize: '11px' },
      tooltip: {
        y: { formatter: (v) => `$${Number(v).toFixed(5)} USD` },
      },
    });
  }

  /**
   * Renderar ett defensivt validerat AI-diagram från `chat_result.charts`.
   */
  function renderAiChart(key, el, spec) {
    if (!el || !spec || typeof spec !== 'object') return null;
    const type = String(spec.type || '').toLowerCase();
    const unit = ALLOWED_UNITS.includes(spec.unit) ? spec.unit : 'SEK';
    if (!ALLOWED_AI_TYPES.includes(type)) return null;
    const categories = Array.isArray(spec.categories) ? spec.categories.map(String) : [];
    const rawSeries = Array.isArray(spec.series) ? spec.series : [];
    if (categories.length === 0 || rawSeries.length === 0) return null;

    // Deterministisk sortering (asc | desc) synkroniserad på första seriens numeriska värde
    const sortMode = ['asc', 'desc'].includes(String(spec.sort || '').toLowerCase())
      ? String(spec.sort).toLowerCase()
      : 'none';
    const orderIdx = categories.map((_, i) => i);
    if (sortMode !== 'none' && Array.isArray(rawSeries[0]?.data) && rawSeries[0].data.length === categories.length) {
      const refVals = rawSeries[0].data.map((v) => (Number.isFinite(Number(v)) ? Number(v) : 0));
      orderIdx.sort((a, b) => (sortMode === 'asc' ? refVals[a] - refVals[b] : refVals[b] - refVals[a]));
    }
    const sortedCategories = orderIdx.map((i) => categories[i]);

    if (type === 'donut') {
      const first = rawSeries[0];
      if (!first || !Array.isArray(first.data) || first.data.length !== categories.length) return null;
      const values = orderIdx.map((i) => Number(first.data[i]));
      if (values.some((v) => !Number.isFinite(v) || v < 0)) return null;

      return mount(key, el, {
        chart: {
          height: 230,
          type: 'donut',
          toolbar: { show: false },
          fontFamily: 'Inter, ui-sans-serif, system-ui, sans-serif',
        },
        colors: PALETTE,
        labels: sortedCategories,
        series: values,
        legend: { position: 'bottom', fontSize: '11px' },
        dataLabels: { enabled: false },
        tooltip: { y: { formatter: (v) => formatUnit(v, unit) } },
      });
    }

    const isHorizontal = type === 'horizontal_bar' || Boolean(spec.horizontal);
    const isStacked = Boolean(spec.stacked) && type !== 'donut';
    const apexType = isHorizontal ? 'bar' : type;
    const validSeries = rawSeries
      .filter((s) => s && Array.isArray(s.data) && s.data.length === categories.length)
      .map((s) => ({
        name: String(s.name || 'Värde'),
        data: orderIdx.map((i) => {
          const n = Number(s.data[i]);
          return Number.isFinite(n) ? n : 0;
        }),
      }));
    if (validSeries.length === 0) return null;

    return mount(key, el, {
      chart: {
        height: 230,
        type: apexType,
        stacked: isStacked,
        toolbar: { show: false },
        fontFamily: 'Inter, ui-sans-serif, system-ui, sans-serif',
      },
      colors: PALETTE,
      plotOptions: {
        bar: {
          horizontal: isHorizontal,
          borderRadius: isStacked ? 1 : 3,
          columnWidth: '52%',
          barHeight: '62%',
        },
      },
      stroke: apexType === 'bar' ? { width: 0 } : { curve: 'smooth', width: 2.25 },
      dataLabels: { enabled: false },
      series: validSeries,
      xaxis: {
        categories: sortedCategories,
        axisBorder: { show: false },
        axisTicks: { show: false },
        labels: {
          style: { colors: '#64748B', fontSize: '11px' },
          formatter: isHorizontal ? (v) => formatUnit(v, unit, 0) : undefined,
        },
      },
      yaxis: {
        labels: {
          style: { colors: '#64748B', fontSize: '11px' },
          formatter: isHorizontal ? undefined : (v) => formatUnit(v, unit, 0),
        },
      },
      grid: { borderColor: '#E2E8F0', strokeDashArray: 4 },
      legend: { position: 'top', horizontalAlign: 'left', fontSize: '11px' },
      tooltip: {
        y: { formatter: (v) => formatUnit(v, unit) },
      },
    });
  }

  function renderAssetDetailChart(el, opts = {}) {
    const points = Array.isArray(opts.points) ? opts.points : [];
    if (!el || points.length === 0 || typeof window.ApexCharts === 'undefined') {
      return null;
    }

    const currency = String(opts.currency || 'SEK');
    const showGav = Boolean(opts.showGav);
    const gavValue = Number.parseFloat(String(opts.gavValue ?? '0'));
    const showMa50 = Boolean(opts.showMa50);
    const showMa200 = Boolean(opts.showMa200);
    const showTrades = Boolean(opts.showTrades);
    const tradeMarkers = Array.isArray(opts.tradeMarkers) ? opts.tradeMarkers : [];
    const valuationBandMode = ['off', 'latest', 'step'].includes(opts.valuationBandMode) ? opts.valuationBandMode : 'off';
    const valuationBands = Array.isArray(opts.valuationBands) ? opts.valuationBands : [];

    const labels = points.map((p) => String(p.date || ''));
    const closeData = points.map((p) => {
      const v = Number.parseFloat(String(p.close_price ?? '0'));
      return Number.isFinite(v) ? v : null;
    });

    const ma50Map = new Map((opts.ma50Series || []).map((m) => [String(m.date), Number(m.value)]));
    const ma200Map = new Map((opts.ma200Series || []).map((m) => [String(m.date), Number(m.value)]));

    const series = [{ name: `Kurs (${currency})`, data: closeData }];
    const colors = ['#0F766E'];
    const strokeWidths = [2.25];
    const dashArrays = [0];

    if (showMa50) {
      series.push({
        name: 'MA50',
        data: labels.map((dt) => (ma50Map.has(dt) ? ma50Map.get(dt) : null)),
      });
      colors.push('#2563EB');
      strokeWidths.push(1.75);
      dashArrays.push(0);
    }

    if (showMa200) {
      series.push({
        name: 'MA200',
        data: labels.map((dt) => (ma200Map.has(dt) ? ma200Map.get(dt) : null)),
      });
      colors.push('#D97706');
      strokeWidths.push(1.75);
      dashArrays.push(4);
    }

    const yaxisAnnotations = [];
    if (valuationBandMode === 'latest' && valuationBands.length > 0) {
      const latestBand = valuationBands[valuationBands.length - 1];
      const nMin = Number(latestBand.neg_min);
      const nMax = Number(latestBand.neg_max);
      const neuMax = Number(latestBand.neutral_max);
      const pMax = Number(latestBand.pos_max);
      if (Number.isFinite(nMin) && Number.isFinite(nMax) && nMax > nMin) {
        yaxisAnnotations.push({ y: nMin, y2: nMax, fillColor: '#FDA4AF', opacity: 0.14, borderColor: '#FDA4AF' });
      }
      if (Number.isFinite(nMax) && Number.isFinite(neuMax) && neuMax > nMax) {
        yaxisAnnotations.push({ y: nMax, y2: neuMax, fillColor: '#93C5FD', opacity: 0.14, borderColor: '#93C5FD' });
      }
      if (Number.isFinite(neuMax) && Number.isFinite(pMax) && pMax > neuMax) {
        yaxisAnnotations.push({ y: neuMax, y2: pMax, fillColor: '#6EE7B7', opacity: 0.14, borderColor: '#6EE7B7' });
      }
    } else if (valuationBandMode === 'step' && valuationBands.length > 0) {
      const resolveBandAt = (dt) => {
        let active = valuationBands[0];
        for (const b of valuationBands) {
          const eff = String(b.effective_date || b.quarter_end_date || '');
          if (eff && eff <= dt) {
            active = b;
          }
        }
        return active;
      };
      const negCapData = labels.map((dt) => {
        const b = resolveBandAt(dt);
        const v = Number(b?.neg_max);
        return Number.isFinite(v) && v > 0 ? v : null;
      });
      const neuCapData = labels.map((dt) => {
        const b = resolveBandAt(dt);
        const v = Number(b?.neutral_max);
        return Number.isFinite(v) && v > 0 ? v : null;
      });
      const posCapData = labels.map((dt) => {
        const b = resolveBandAt(dt);
        const v = Number(b?.pos_max);
        return Number.isFinite(v) && v > 0 ? v : null;
      });
      series.push({ name: 'Negativ gräns', data: negCapData });
      colors.push('#BE123C');
      strokeWidths.push(1.25);
      dashArrays.push(3);

      series.push({ name: 'Neutral gräns', data: neuCapData });
      colors.push('#1D4ED8');
      strokeWidths.push(1.25);
      dashArrays.push(3);

      series.push({ name: 'Positiv övre', data: posCapData });
      colors.push('#047857');
      strokeWidths.push(1.25);
      dashArrays.push(3);
    }

    if (showGav && Number.isFinite(gavValue) && gavValue > 0) {
      yaxisAnnotations.push({
        y: gavValue,
        borderColor: '#475569',
        strokeDashArray: 5,
        label: {
          borderColor: '#475569',
          style: { color: '#FFFFFF', background: '#475569', fontSize: '10px', fontWeight: 600 },
          text: `GAV ${formatNumber(gavValue, 2)}`,
          position: 'left',
          offsetX: 6,
        },
      });
    }

    const pointAnnotations = [];
    if (showTrades && tradeMarkers.length > 0 && labels.length > 0) {
      const priceByDate = new Map();
      points.forEach((p, idx) => {
        if (closeData[idx] !== null) {
          priceByDate.set(String(p.date), closeData[idx]);
        }
      });

      tradeMarkers.forEach((tm) => {
        const dt = String(tm.date || '');
        if (!dt) return;
        let matchDate = null;
        if (priceByDate.has(dt)) {
          matchDate = dt;
        } else {
          for (const lbl of labels) {
            if (lbl >= dt) {
              matchDate = lbl;
              break;
            }
          }
        }
        if (!matchDate) return;
        const yVal = priceByDate.get(matchDate);
        if (!Number.isFinite(yVal)) return;
        const isBuy = String(tm.type || '').toUpperCase() === 'BUY';
        pointAnnotations.push({
          x: matchDate,
          y: yVal,
          marker: {
            size: 5,
            fillColor: isBuy ? '#059669' : '#E11D48',
            strokeColor: '#FFFFFF',
            strokeWidth: 1.5,
          },
          label: {
            borderColor: isBuy ? '#059669' : '#E11D48',
            style: { color: '#FFFFFF', background: isBuy ? '#059669' : '#E11D48', fontSize: '9px', fontWeight: 700 },
            text: isBuy ? 'K' : 'S',
            offsetY: isBuy ? 14 : -10,
          },
        });
      });
    }

    return updateOrMount('asset_detail_price', el, {
      chart: {
        height: 280,
        type: 'line',
        toolbar: { show: false },
        animations: { enabled: false },
        fontFamily: 'Inter, ui-sans-serif, system-ui, sans-serif',
      },
      series,
      colors,
      stroke: { width: strokeWidths, dashArray: dashArrays, curve: 'smooth' },
      markers: { size: 0, hover: { size: 4 } },
      xaxis: {
        categories: labels,
        tickAmount: Math.min(8, labels.length),
        axisBorder: { show: false },
        axisTicks: { show: false },
        labels: { style: { fontSize: '11px', colors: '#64748B' } },
      },
      yaxis: {
        labels: {
          formatter: (v) => (Number.isFinite(v) ? formatNumber(v, 2) : ''),
          style: { fontSize: '11px', colors: '#64748B' },
        },
      },
      grid: { borderColor: '#E2E8F0', strokeDashArray: 4 },
      legend: { position: 'top', horizontalAlign: 'left', fontSize: '11px' },
      annotations: {
        yaxis: yaxisAnnotations,
        points: pointAnnotations,
      },
      tooltip: {
        shared: true,
        intersect: false,
        y: {
          formatter: (v) => (Number.isFinite(v) ? `${formatNumber(v, 2)} ${currency}` : '—'),
        },
      },
    }, { animate: false });
  }

  const DONUT_PALETTE = [
    '#0F766E',
    '#0EA5E9',
    '#1D4ED8',
    '#6366F1',
    '#8B5CF6',
    '#14B8A6',
    '#F59E0B',
    '#0D9488',
    '#64748B',
    '#94A3B8',
  ];

  function formatCompactKr(value, showSign = false) {
    const num = Number(value);
    if (!Number.isFinite(num)) return '0 kr';
    const abs = Math.abs(num);
    const sign = num < 0 ? '\u2212' : (showSign && num > 0 ? '+' : '');
    if (abs >= 1_000_000) {
      return `${sign}${formatNumber(abs / 1_000_000, 2)} Mkr`;
    }
    if (abs >= 10_000) {
      return `${sign}${formatNumber(abs / 1000, 0)} tkr`;
    }
    if (abs >= 1000) {
      return `${sign}${formatNumber(abs / 1000, 1)} tkr`;
    }
    return `${sign}${formatNumber(abs, 0)} kr`;
  }

  function formatSekChart(value, decimals = 0, showSign = false) {
    const num = Number(value);
    if (!Number.isFinite(num)) return '0 kr';
    const sign = num < 0 ? '\u2212' : (showSign && num > 0 ? '+' : '');
    return `${sign}${formatNumber(Math.abs(num), decimals)} kr`;
  }

  /**
   * Portföljallokering — ApexCharts donut med vit etikettext i skivor >= 4,5 %
   * och centrerat totalvärde (Totalt värde / Innehavsvärde).
   */
  function renderPortfolioAllocationChart(el, slices, options = {}) {
    if (!el || typeof window.ApexCharts === 'undefined') return null;
    const chartKey = options.chartKey || 'inv_allocation';
    const includeCash = options.includeCash !== false;

    const clean = (Array.isArray(slices) ? slices : []).filter((s) => Number(s?.value_sek ?? 0) > 0);
    if (clean.length === 0) {
      destroyKey(chartKey);
      el.innerHTML = '<div class="flex h-full min-h-[240px] items-center justify-center rounded-xl border border-dashed border-slate-200 bg-slate-50/70 px-4 text-center text-xs text-slate-500">Inga positiva innehav att visa i allokeringsgrafen.</div>';
      return null;
    }

    const labels = clean.map((s) => String(s.label || s.ticker || ''));
    const tickers = clean.map((s) => String(s.ticker || s.label || ''));
    const series = clean.map((s) => Number(Number(s.value_sek).toFixed(2)));
    const colors = clean.map((s, idx) => (s.is_cash ? '#CBD5E1' : DONUT_PALETTE[idx % DONUT_PALETTE.length]));
    const totalSum = series.reduce((acc, v) => acc + v, 0);

    return updateOrMount(chartKey, el, {
      chart: {
        type: 'donut',
        height: 330,
        width: '100%',
        fontFamily: 'Inter, ui-sans-serif, system-ui, sans-serif',
        toolbar: { show: false },
        animations: { enabled: options.animate !== false, speed: 240 },
      },
      labels,
      series,
      colors,
      stroke: { width: 2, colors: ['#FFFFFF'] },
      plotOptions: {
        pie: {
          donut: {
            size: '56%',
            labels: {
              show: true,
              name: {
                show: true,
                fontSize: '11px',
                fontWeight: 500,
                color: '#64748B',
                offsetY: -6,
              },
              value: {
                show: true,
                fontSize: '16px',
                fontWeight: 700,
                color: '#0F172A',
                offsetY: 4,
                formatter: (val) => formatCompactKr(val, false),
              },
              total: {
                show: true,
                showAlways: true,
                label: includeCash ? 'Totalt värde' : 'Innehavsvärde',
                fontSize: '11px',
                fontWeight: 500,
                color: '#64748B',
                formatter: () => formatCompactKr(totalSum, false),
              },
            },
          },
        },
      },
      dataLabels: {
        enabled: true,
        style: { fontSize: '10.5px', fontWeight: 700, colors: ['#FFFFFF'] },
        dropShadow: { enabled: true, top: 1, left: 0, blur: 2, color: '#0F172A', opacity: 0.35 },
        formatter: (val, opts) => {
          if (val < 4.5) return '';
          const t = tickers[opts.seriesIndex] || '';
          const pct = `${formatNumber(val, 1)} %`;
          return t && t.length <= 10 ? [t, pct] : pct;
        },
      },
      legend: {
        position: 'bottom',
        horizontalAlign: 'center',
        fontSize: '11.5px',
        labels: { colors: '#334155' },
        markers: { width: 9, height: 9, radius: 9 },
        itemMargin: { horizontal: 8, vertical: 3 },
      },
      tooltip: {
        theme: 'light',
        y: {
          formatter: (val) => {
            const pct = totalSum > 0 ? (Number(val) / totalSum) * 100 : 0;
            return `${formatSekChart(val, 0, false)} (${formatNumber(pct, 1)} %)`;
          },
        },
      },
      responsive: [
        {
          breakpoint: 640,
          options: {
            chart: { height: 300 },
            legend: { fontSize: '10.5px', itemMargin: { horizontal: 6, vertical: 2 } },
          },
        },
      ],
    }, { animate: options.animate !== false });
  }

  /**
   * Totalt värdeskapande — 'total' (5 distribuerade staplar) eller 'yearly' (staplad per kalenderår).
   */
  function renderValueCreationChart(el, payload, mode = 'total', options = {}) {
    if (!el || typeof window.ApexCharts === 'undefined') return null;
    const chartKey = options.chartKey || 'inv_value_creation';

    if (!payload) {
      destroyKey(chartKey);
      el.innerHTML = '<div class="flex h-full min-h-[240px] items-center justify-center rounded-xl border border-dashed border-slate-200 bg-slate-50/70 px-4 text-center text-xs text-slate-500">Ingen data för värdeskapande ännu.</div>';
      return null;
    }

    if (mode === 'total') {
      const items = Array.isArray(payload.items) ? payload.items : [];
      if (items.length === 0) {
        destroyKey(chartKey);
        el.innerHTML = '<div class="flex h-full min-h-[240px] items-center justify-center rounded-xl border border-dashed border-slate-200 bg-slate-50/70 px-4 text-center text-xs text-slate-500">Ingen data för värdeskapande ännu.</div>';
        return null;
      }

      const shortLabels = items.map((it) => String(it.short_label || it.label || ''));
      const fullLabels = items.map((it) => String(it.label || it.short_label || ''));
      const values = items.map((it) => Number(Number(it.value_sek || 0).toFixed(2)));
      const colors = values.map((v) => (v >= 0 ? '#059669' : '#E11D48'));

      return updateOrMount(chartKey, el, {
        chart: {
          type: 'bar',
          height: 330,
          width: '100%',
          fontFamily: 'Inter, ui-sans-serif, system-ui, sans-serif',
          toolbar: { show: false },
          animations: { enabled: options.animate !== false, speed: 240 },
        },
        series: [{ name: 'Bidrag (SEK)', data: values }],
        colors,
        plotOptions: {
          bar: {
            distributed: true,
            horizontal: false,
            columnWidth: '58%',
            borderRadius: 4,
            dataLabels: { position: 'top' },
          },
        },
        dataLabels: {
          enabled: true,
          offsetY: -18,
          style: { fontSize: '10.5px', fontWeight: 600, colors: ['#334155'] },
          formatter: (val) => formatCompactKr(val, true),
        },
        grid: {
          borderColor: '#F1F5F9',
          xaxis: { lines: { show: false } },
          yaxis: { lines: { show: true } },
        },
        xaxis: {
          categories: shortLabels,
          axisBorder: { show: false },
          axisTicks: { show: false },
          labels: {
            style: { colors: '#475569', fontSize: '11px', fontWeight: 500 },
            trim: false,
          },
        },
        yaxis: {
          labels: {
            style: { colors: '#64748B', fontSize: '11px' },
            formatter: (val) => `${formatNumber(val / 1000, 0)} tkr`,
          },
        },
        legend: { show: false },
        tooltip: {
          theme: 'light',
          x: {
            formatter: (_, opts) => fullLabels[opts?.dataPointIndex] || '',
          },
          y: {
            formatter: (val) => formatSekChart(val, 0, true),
          },
        },
        responsive: [
          {
            breakpoint: 640,
            options: {
              chart: { height: 295 },
              plotOptions: { bar: { columnWidth: '62%' } },
              dataLabels: { style: { fontSize: '9.5px' } },
              xaxis: { labels: { style: { fontSize: '10px' }, rotate: -20 } },
            },
          },
        ],
      }, { animate: options.animate !== false });
    }

    const years = Array.isArray(payload.years) ? payload.years : [];
    if (years.length === 0) {
      destroyKey(chartKey);
      el.innerHTML = '<div class="flex h-full min-h-[240px] items-center justify-center rounded-xl border border-dashed border-slate-200 bg-slate-50/70 px-4 text-center text-xs text-slate-500">Ingen årsvis historik att visa ännu.</div>';
      return null;
    }

    return updateOrMount(chartKey, el, {
      chart: {
        type: 'bar',
        stacked: true,
        height: 330,
        width: '100%',
        fontFamily: 'Inter, ui-sans-serif, system-ui, sans-serif',
        toolbar: { show: false },
        animations: { enabled: options.animate !== false, speed: 240 },
      },
      series: [
        { name: 'Realiserat resultat', data: payload.realized || [] },
        { name: 'Orealiserat resultat', data: payload.unrealized || [] },
        { name: 'Utdelning', data: payload.dividends || [] },
        { name: 'Ränta & Övrigt', data: payload.interest_other || [] },
        { name: 'Skatt & Kostnader', data: payload.tax_costs || [] },
      ],
      colors: ['#0F766E', '#1D4ED8', '#10B981', '#64748B', '#E11D48'],
      plotOptions: {
        bar: {
          horizontal: false,
          columnWidth: '52%',
          borderRadius: 3,
        },
      },
      dataLabels: { enabled: false },
      grid: {
        borderColor: '#F1F5F9',
        xaxis: { lines: { show: false } },
        yaxis: { lines: { show: true } },
      },
      xaxis: {
        categories: years,
        axisBorder: { show: false },
        axisTicks: { show: false },
        labels: { style: { colors: '#64748B', fontSize: '11px' } },
      },
      yaxis: {
        labels: {
          style: { colors: '#64748B', fontSize: '11px' },
          formatter: (val) => `${formatNumber(val / 1000, 0)} tkr`,
        },
      },
      legend: {
        position: 'top',
        horizontalAlign: 'left',
        fontSize: '11.5px',
        labels: { colors: '#334155' },
        markers: { width: 9, height: 9, radius: 9 },
        itemMargin: { horizontal: 8, vertical: 4 },
      },
      tooltip: {
        theme: 'light',
        shared: true,
        intersect: false,
        y: {
          formatter: (val) => formatSekChart(val, 0, true),
        },
      },
      responsive: [
        {
          breakpoint: 640,
          options: {
            chart: { height: 295 },
            legend: { position: 'bottom', horizontalAlign: 'left', fontSize: '10.5px' },
          },
        },
      ],
    }, { animate: options.animate !== false });
  }

  /**
   * Stackat stapeldiagram för pensionsuttagsprognos (minPensions modell + svensk skattemodul).
   * Färger: Allmän pension (#2563EB), Tjänstepension (#0F766E),
   * Privat pension (skattepliktig) (#D97706), Skattefritt uttag (#10B981).
   * Stöder opts.valueMode = 'gross' | 'net' samt brytpunktslinje för statlig inkomstskatt (+20 %).
   */
  function renderPensionPayoutChart(el, projection, mode = 'monthly', opts = {}) {
    if (!el || typeof window.ApexCharts === 'undefined') return null;
    const chartKey = (opts && opts.chartKey) ? String(opts.chartKey) : 'pension_payout_projection';
    const valueMode = (opts && opts.valueMode === 'net') ? 'net' : 'gross';

    const isYearly = mode === 'yearly_avg';
    const monthly = Array.isArray(projection?.monthly_series) ? projection.monthly_series : [];
    const yearly = Array.isArray(projection?.yearly_summary) ? projection.yearly_summary : [];
    const src = isYearly ? yearly : monthly;

    if (src.length === 0) {
      destroyKey(chartKey);
      el.innerHTML = '<div class="flex h-64 items-center justify-center rounded-xl border border-dashed border-slate-200 bg-slate-50/70 px-4 text-center text-xs text-slate-500">Inga planerade pensionsuttag i valt tidsfönster. Ange uttagsstart på ett eller flera konton nedan.</div>';
      return null;
    }

    const categories = isYearly
      ? yearly.map((y) => String(y.year))
      : monthly.map((m) => String(m.ym));
    const pubData = isYearly
      ? yearly.map((y) => Math.round(Number(y.avg_monthly_public_sek || 0)))
      : monthly.map((m) => Math.round(Number(m.public_sek || 0)));
    const occData = isYearly
      ? yearly.map((y) => Math.round(Number(y.avg_monthly_occupational_sek || 0)))
      : monthly.map((m) => Math.round(Number(m.occupational_sek || 0)));
    const prvData = isYearly
      ? yearly.map((y) => Math.round(Number(y.avg_monthly_private_taxable_sek ?? y.avg_monthly_private_sek ?? 0)))
      : monthly.map((m) => Math.round(Number(m.private_taxable_sek ?? m.private_sek ?? 0)));
    const taxFreeData = isYearly
      ? yearly.map((y) => Math.round(Number(y.avg_monthly_tax_free_payout_sek || 0)))
      : monthly.map((m) => Math.round(Number(m.tax_free_payout_sek || 0)));
    const taxData = isYearly
      ? yearly.map((y) => (y.estimated_tax_monthly_sek !== null && y.estimated_tax_monthly_sek !== undefined ? Math.round(Number(y.estimated_tax_monthly_sek)) : (y.avg_monthly_estimated_tax_sek !== null && y.avg_monthly_estimated_tax_sek !== undefined ? Math.round(Number(y.avg_monthly_estimated_tax_sek)) : null)))
      : monthly.map((m) => (m.estimated_tax_sek !== null && m.estimated_tax_sek !== undefined ? Math.round(Number(m.estimated_tax_sek)) : null));
    const stateTaxData = isYearly
      ? yearly.map((y) => Math.round(Number(y.state_tax_monthly_sek ?? y.avg_monthly_state_tax_sek ?? 0)))
      : monthly.map((m) => Math.round(Number(m.state_tax_monthly_sek || 0)));
    const aboveStateTax = isYearly
      ? yearly.map((y) => Boolean(y.is_above_state_tax_threshold))
      : monthly.map((m) => Boolean(m.is_above_state_tax_threshold));
    const netData = isYearly
      ? yearly.map((y) => (y.avg_monthly_estimated_net_sek !== null && y.avg_monthly_estimated_net_sek !== undefined ? Math.round(Number(y.avg_monthly_estimated_net_sek)) : null))
      : monthly.map((m) => (m.estimated_net_payout_sek !== null && m.estimated_net_payout_sek !== undefined ? Math.round(Number(m.estimated_net_payout_sek)) : null));

    const showTaxFree = Boolean(projection?.has_tax_free_accounts) || taxFreeData.some((v) => v > 0);
    const hasTaxEstimate = netData.some((v) => v !== null);
    const totals = categories.map((_, i) => (pubData[i] || 0) + (occData[i] || 0) + (prvData[i] || 0) + (showTaxFree ? (taxFreeData[i] || 0) : 0));

    let series;
    let colors;
    if (valueMode === 'net' && hasTaxEstimate) {
      const netTaxableData = categories.map((_, i) => {
        const n = netData[i] !== null ? netData[i] : totals[i];
        const tf = showTaxFree ? (taxFreeData[i] || 0) : 0;
        return Math.max(0, Math.round(n - tf));
      });
      series = [{ name: 'Netto skattepliktig pension', data: netTaxableData }];
      colors = ['#0F766E'];
      if (showTaxFree) {
        series.push({ name: 'Skattefritt uttag', data: taxFreeData });
        colors.push('#10B981');
      }
    } else {
      series = [
        { name: 'Allmän pension', data: pubData },
        { name: 'Tjänstepension', data: occData },
        { name: showTaxFree ? 'Privat pension (skattepliktig)' : 'Privat pension', data: prvData },
      ];
      colors = ['#2563EB', '#0F766E', '#D97706'];
      if (showTaxFree) {
        series.push({ name: 'Skattefritt uttag', data: taxFreeData });
        colors.push('#10B981');
      }
    }

    // Brytpunktslinje för statlig inkomstskatt (+20 %) i brutto-läge
    const breakEvenMonthly = Number.parseFloat(String(projection?.break_even_gross_monthly_sek ?? '0'));
    const showBreakEvenLine = valueMode === 'gross' && Number.isFinite(breakEvenMonthly) && breakEvenMonthly > 0;
    const yMaxGross = totals.length > 0 ? Math.max(...totals) : 0;
    const yAnnotations = showBreakEvenLine && (yMaxGross >= breakEvenMonthly * 0.55)
      ? [
          {
            y: Math.round(breakEvenMonthly),
            borderColor: '#DC2626',
            strokeDashArray: 5,
            borderWidth: 1.5,
            label: {
              text: `Brytpunkt statlig skatt (+20 %): ${formatSekChart(breakEvenMonthly, 0)}/mån`,
              borderColor: '#DC2626',
              style: {
                color: '#FFFFFF',
                background: '#DC2626',
                fontSize: '10px',
                fontWeight: 600,
                padding: { left: 6, right: 6, top: 2, bottom: 2 },
              },
              position: 'left',
              textAnchor: 'start',
              offsetX: 6,
            },
          },
        ]
      : [];

    // Lägg till streckad jämförelselinje (Netto/mån) när compare_scenario_id är aktiv
    const comp = projection?.comparison || null;
    let compNetData = null;
    if (comp) {
      if (isYearly && Array.isArray(comp.yearly_net_series)) {
        const cmpMap = new Map(comp.yearly_net_series.map((r) => [String(r.year), Math.round(Number(r.avg_monthly_net_sek || 0))]));
        compNetData = categories.map((cat) => (cmpMap.has(cat) ? cmpMap.get(cat) : null));
      } else if (!isYearly && Array.isArray(comp.monthly_net_series)) {
        const cmpMap = new Map(comp.monthly_net_series.map((r) => [String(r.ym), Math.round(Number(r.net_sek || 0))]));
        compNetData = categories.map((cat) => (cmpMap.has(cat) ? cmpMap.get(cat) : null));
      }
    }
    const hasComparisonLine = Array.isArray(compNetData) && compNetData.some((v) => v !== null);
    let strokeWidths = series.map(() => 0);
    let strokeDashArrays = series.map(() => 0);
    if (hasComparisonLine) {
      series = series.map((s) => ({ ...s, type: 'bar' }));
      series.push({
        name: `Jämförelse: ${String(comp.label || 'Basplan')} (Netto)`,
        type: 'line',
        data: compNetData,
      });
      colors = [...colors, '#7C3AED'];
      strokeWidths = [...strokeWidths, 2.5];
      strokeDashArrays = [...strokeDashArrays, 6];
    }

    // Återskapa instans om antalet serier, visningsläge eller jämförelselinje ändrats (ingen dubbelritning)
    const prevEntry = instances.get(chartKey);
    const prevSeries = prevEntry?.chart?.w?.config?.series;
    const prevSeriesCount = Array.isArray(prevSeries) ? prevSeries.length : null;
    const prevFirstName = Array.isArray(prevSeries) && prevSeries[0] ? prevSeries[0].name : null;
    const prevLastName = Array.isArray(prevSeries) && prevSeries.length > 0 ? prevSeries[prevSeries.length - 1].name : null;
    const curLastName = series.length > 0 ? series[series.length - 1].name : null;
    if (prevSeriesCount !== null && (prevSeriesCount !== series.length || prevFirstName !== series[0].name || prevLastName !== curLastName)) {
      destroyKey(chartKey);
    }

    const maxTicks = isYearly ? Math.min(30, categories.length) : Math.min(18, categories.length);
    const barWidth = isYearly ? '60%' : (categories.length > 120 ? '92%' : '76%');

    return updateOrMount(chartKey, el, {
      chart: {
        type: hasComparisonLine ? 'line' : 'bar',
        stacked: true,
        height: 340,
        width: '100%',
        fontFamily: 'Inter, ui-sans-serif, system-ui, sans-serif',
        toolbar: { show: false },
        animations: { enabled: opts.animate !== false, speed: 220 },
      },
      series,
      colors,
      stroke: hasComparisonLine ? { width: strokeWidths, dashArray: strokeDashArrays, curve: 'smooth' } : { width: 0 },
      annotations: { yaxis: yAnnotations },
      plotOptions: {
        bar: {
          horizontal: false,
          columnWidth: barWidth,
          borderRadius: isYearly ? 2 : 0,
        },
      },
      dataLabels: { enabled: false },
      grid: {
        borderColor: '#E2E8F0',
        strokeDashArray: 4,
        xaxis: { lines: { show: false } },
      },
      xaxis: {
        categories,
        tickAmount: maxTicks,
        axisBorder: { show: false },
        axisTicks: { show: false },
        labels: {
          rotate: -35,
          style: { colors: '#64748B', fontSize: '10.5px' },
          formatter: (val) => (isYearly ? String(val) : formatYmLabelSv(val, val)),
        },
      },
      yaxis: {
        labels: {
          style: { colors: '#64748B', fontSize: '11px' },
          formatter: (v) => `${formatNumber(v / 1000, 0)} tkr`,
        },
      },
      legend: {
        position: 'top',
        horizontalAlign: 'left',
        fontSize: '11.5px',
        labels: { colors: '#334155' },
        markers: { width: 10, height: 10, radius: 2 },
        itemMargin: { horizontal: 10, vertical: 4 },
      },
      tooltip: {
        theme: 'light',
        shared: true,
        intersect: false,
        custom: ({ dataPointIndex }) => {
          const idx = dataPointIndex ?? 0;
          const lbl = isYearly
            ? `${categories[idx]} (snitt/mån)`
            : formatYmLabelSv(categories[idx], categories[idx]);
          const pub = pubData[idx] || 0;
          const occ = occData[idx] || 0;
          const prv = prvData[idx] || 0;
          const tf = taxFreeData[idx] || 0;
          const tot = totals[idx] || 0;
          const taxVal = hasTaxEstimate ? taxData[idx] : null;
          const sTax = stateTaxData[idx] || 0;
          const isSt = aboveStateTax[idx];
          const netVal = hasTaxEstimate ? netData[idx] : null;
          return `
            <div style="padding:10px 12px;font-family:Inter,sans-serif;font-size:12px;min-width:245px;">
              <div style="font-weight:600;color:#0F172A;margin-bottom:6px;border-bottom:1px solid #E2E8F0;padding-bottom:4px;">${lbl}</div>
              <div style="display:flex;justify-content:space-between;gap:14px;margin:3px 0;">
                <span style="color:#475569;"><span style="display:inline-block;width:8px;height:8px;border-radius:2px;background:#2563EB;margin-right:6px;"></span>Allmän pension</span>
                <span style="font-variant-numeric:tabular-nums;font-weight:600;color:#0F172A;">${formatSekChart(pub, 0)}</span>
              </div>
              <div style="display:flex;justify-content:space-between;gap:14px;margin:3px 0;">
                <span style="color:#475569;"><span style="display:inline-block;width:8px;height:8px;border-radius:2px;background:#0F766E;margin-right:6px;"></span>Tjänstepension</span>
                <span style="font-variant-numeric:tabular-nums;font-weight:600;color:#0F172A;">${formatSekChart(occ, 0)}</span>
              </div>
              <div style="display:flex;justify-content:space-between;gap:14px;margin:3px 0;">
                <span style="color:#475569;"><span style="display:inline-block;width:8px;height:8px;border-radius:2px;background:#D97706;margin-right:6px;"></span>${showTaxFree ? 'Privat (skattepl.)' : 'Privat pension'}</span>
                <span style="font-variant-numeric:tabular-nums;font-weight:600;color:#0F172A;">${formatSekChart(prv, 0)}</span>
              </div>
              ${showTaxFree ? `
                <div style="display:flex;justify-content:space-between;gap:14px;margin:3px 0;">
                  <span style="color:#475569;"><span style="display:inline-block;width:8px;height:8px;border-radius:2px;background:#10B981;margin-right:6px;"></span>Skattefritt uttag</span>
                  <span style="font-variant-numeric:tabular-nums;font-weight:600;color:#047857;">${formatSekChart(tf, 0)}</span>
                </div>
              ` : ''}
              <div style="display:flex;justify-content:space-between;gap:14px;margin-top:6px;padding-top:5px;border-top:1px solid #E2E8F0;">
                <span style="font-weight:700;color:#0F172A;">Totalt brutto / mån</span>
                <span style="font-variant-numeric:tabular-nums;font-weight:700;color:#0F172A;">${formatSekChart(tot, 0)}</span>
              </div>
              ${taxVal !== null && taxVal !== undefined ? `
                <div style="display:flex;justify-content:space-between;gap:14px;margin-top:3px;">
                  <span style="color:#475569;">Skatt / mån${isSt ? ' <span style="color:#DC2626;font-weight:600;">(+20 % statlig)</span>' : ''}</span>
                  <span style="font-variant-numeric:tabular-nums;font-weight:600;color:#BE123C;">\u2212${formatSekChart(taxVal, 0)}</span>
                </div>
              ` : ''}
              ${isSt && sTax > 0 ? `
                <div style="display:flex;justify-content:space-between;gap:14px;margin-top:1px;font-size:11px;color:#B91C1C;">
                  <span>varav statlig skatt</span>
                  <span style="font-variant-numeric:tabular-nums;font-weight:600;">\u2212${formatSekChart(sTax, 0)}</span>
                </div>
              ` : ''}
              ${netVal !== null && netVal !== undefined ? `
                <div style="display:flex;justify-content:space-between;gap:14px;margin-top:4px;padding-top:4px;border-top:1px dashed #CBD5E1;">
                  <span style="font-weight:700;color:#065F46;">Netto / mån</span>
                  <span style="font-variant-numeric:tabular-nums;font-weight:700;color:#047857;">${formatSekChart(netVal, 0)}</span>
                </div>
              ` : ''}
              ${hasComparisonLine && compNetData[idx] !== null && compNetData[idx] !== undefined ? (() => {
                const cmpV = compNetData[idx];
                const curV = (netVal !== null && netVal !== undefined) ? netVal : tot;
                const d = curV - cmpV;
                const dCol = d >= 0 ? '#047857' : '#BE123C';
                const dSign = d > 0 ? '+' : '';
                return `
                  <div style="display:flex;justify-content:space-between;gap:14px;margin-top:3px;font-size:11px;color:#5B21B6;">
                    <span>Jämf.: ${String(comp.label || 'Basplan')} (Netto)</span>
                    <span style="font-variant-numeric:tabular-nums;font-weight:600;">${formatSekChart(cmpV, 0)} <span style="color:${dCol};">(${dSign}${formatSekChart(d, 0)})</span></span>
                  </div>
                `;
              })() : ''}
            </div>
          `;
        },
      },
    }, { animate: opts.animate !== false });
  }

  /**
   * Kapitalutveckling för Pensionsöversikt (/pension) — bred, hög area-graf
   * med datetime X-axel (luftiga etiketter), dynamisk Y-skala och svensk tooltip.
   */
  function renderPensionHistoryChart(el, historySeries, opts = {}) {
    if (!el || typeof window.ApexCharts === 'undefined') return null;
    const chartKey = (opts && opts.chartKey) ? String(opts.chartKey) : 'pension_history';

    const labels = Array.isArray(historySeries?.labels) ? historySeries.labels : [];
    const values = Array.isArray(historySeries?.total_sek) ? historySeries.total_sek : [];
    if (labels.length === 0 || values.length === 0) {
      destroyKey(chartKey);
      el.innerHTML = '<div class="flex h-full min-h-[300px] items-center justify-center rounded-xl border border-dashed border-slate-200 bg-slate-50/70 px-4 text-center text-xs text-slate-500">Ingen historik i valt tidsspann — välj ett annat intervall eller importera pensionsunderlag.</div>';
      return null;
    }

    const svMonths = ['jan', 'feb', 'mar', 'apr', 'maj', 'jun', 'jul', 'aug', 'sep', 'okt', 'nov', 'dec'];
    const points = [];
    let minVal = Number.POSITIVE_INFINITY;
    let maxVal = Number.NEGATIVE_INFINITY;
    for (let i = 0; i < labels.length; i++) {
      const dtStr = String(labels[i] || '');
      const ts = Date.parse(`${dtStr}T12:00:00Z`);
      const v = Number(values[i]);
      if (!Number.isFinite(ts) || !Number.isFinite(v)) continue;
      points.push({ x: ts, y: v, dateStr: dtStr });
      if (v < minVal) minVal = v;
      if (v > maxVal) maxVal = v;
    }

    if (points.length === 0) {
      destroyKey(chartKey);
      el.innerHTML = '<div class="flex h-full min-h-[300px] items-center justify-center rounded-xl border border-dashed border-slate-200 bg-slate-50/70 px-4 text-center text-xs text-slate-500">Ingen historik att visa.</div>';
      return null;
    }

    const spanDays = points.length > 1
      ? Math.max(1, Math.round((points[points.length - 1].x - points[0].x) / 86400000))
      : 0;
    let yMin;
    let yMax;
    if (maxVal > minVal) {
      const pad = (maxVal - minVal) * 0.08;
      yMin = minVal >= 0 ? Math.max(0, Math.floor(minVal - pad)) : Math.floor(minVal - pad);
      yMax = Math.ceil(maxVal + pad);
    } else {
      yMin = minVal >= 0 ? Math.max(0, Math.floor(minVal * 0.9)) : Math.floor(minVal * 1.1);
      yMax = Math.ceil(maxVal > 0 ? maxVal * 1.1 : 1000);
    }

    const formatTickDate = (val) => {
      const d = new Date(Number(val));
      if (!Number.isFinite(d.getTime())) return '';
      const day = d.getUTCDate();
      const mon = svMonths[d.getUTCMonth()] || '';
      const yr = String(d.getUTCFullYear()).slice(-2);
      return spanDays > 240 ? `${mon} '${yr}` : `${day} ${mon}`;
    };

    const height = Number(opts?.height || 350);
    const animate = opts?.animate !== false;

    return updateOrMount(chartKey, el, {
      chart: {
        type: 'area',
        height,
        width: '100%',
        toolbar: { show: false },
        zoom: { enabled: false },
        fontFamily: 'Inter, ui-sans-serif, system-ui, sans-serif',
        animations: { enabled: animate, speed: animate ? 240 : 0 },
      },
      series: [{ name: 'Pensionskapital', data: points }],
      colors: ['#0F766E'],
      fill: {
        type: 'gradient',
        gradient: { shadeIntensity: 1, opacityFrom: 0.28, opacityTo: 0.03, stops: [0, 95, 100] },
      },
      stroke: { width: 2.5, curve: 'smooth' },
      markers: {
        size: points.length <= 2 ? 5 : 0,
        hover: { size: 5 },
        colors: ['#0F766E'],
        strokeColors: '#FFFFFF',
        strokeWidth: 2,
      },
      dataLabels: { enabled: false },
      xaxis: {
        type: 'datetime',
        tickAmount: Math.min(6, Math.max(2, points.length)),
        axisBorder: { show: false },
        axisTicks: { show: false },
        labels: {
          hideOverlappingLabels: true,
          rotate: 0,
          datetimeUTC: true,
          style: { fontSize: '11px', colors: '#64748B' },
          formatter: (value, timestamp) => formatTickDate(timestamp || value),
        },
        tooltip: { enabled: false },
      },
      yaxis: {
        min: yMin,
        max: yMax,
        tickAmount: 5,
        labels: {
          style: { fontSize: '11px', colors: '#64748B' },
          formatter: (v) => formatSekChart(v, 0, false),
        },
      },
      grid: {
        borderColor: '#E2E8F0',
        strokeDashArray: 4,
        padding: { left: 8, right: 12, top: 4, bottom: 0 },
      },
      tooltip: {
        theme: 'light',
        x: {
          formatter: (val, ctx) => {
            const pt = ctx?.w?.config?.series?.[0]?.data?.[ctx?.dataPointIndex];
            if (pt && pt.dateStr) return pt.dateStr;
            const d = new Date(Number(val));
            return Number.isFinite(d.getTime()) ? d.toISOString().slice(0, 10) : '';
          },
        },
        y: {
          formatter: (v) => formatSekChart(v, 0, false),
        },
      },
      responsive: [
        {
          breakpoint: 640,
          options: {
            chart: { height: 270 },
            xaxis: { tickAmount: 4, labels: { style: { fontSize: '10px' } } },
            yaxis: { labels: { style: { fontSize: '10px' }, formatter: (v) => formatCompactKr(v, false) } },
          },
        },
      ],
    }, { animate });
  }

  /**
   * Uppdaterar befintlig Kapitalutveckling-graf utan animationer för omedelbart 0 ms tidsspannsbyte.
   * Delegerar till renderPensionHistoryChart() (via updateOrMount) så ingen konfiguration dupliceras.
   */
  function updatePensionHistoryChart(chartKey, historySeries, el = null) {
    const key = chartKey || 'pension_history';
    const target = el || document.getElementById('pension-history-chart');
    if (!target) return null;
    return renderPensionHistoryChart(target, historySeries, { chartKey: key, animate: false });
  }

  /**
   * Fördelnings-donut för Pensionsöversikt (/pension).
   * Stöder läge 'asset_class' (tillgångsslag) och 'category' (Allmän/Tjänstepension/Privat/Ej kat.).
   * Använder exakt samma färger för pensionskategorier som Uttagsprognos.
   */
  function renderPensionAllocationDonut(el, slices, opts = {}) {
    if (!el || typeof window.ApexCharts === 'undefined') return null;
    const chartKey = (opts && opts.chartKey) ? String(opts.chartKey) : 'pension_alloc';
    const mode = opts?.mode === 'category' ? 'category' : 'asset_class';

    const clean = (Array.isArray(slices) ? slices : []).filter((s) => Number(s?.value_sek ?? s?.amount_sek ?? 0) > 0);
    if (clean.length === 0) {
      destroyKey(chartKey);
      el.innerHTML = '<div class="flex h-full min-h-[240px] items-center justify-center rounded-xl border border-dashed border-slate-200 bg-slate-50/70 px-4 text-center text-xs text-slate-500">Ingen fördelning att visa ännu.</div>';
      return null;
    }

    const catColors = {
      PUBLIC: '#2563EB',
      OCCUPATIONAL: '#0F766E',
      PRIVATE: '#D97706',
      UNCLASSIFIED: '#64748B',
    };
    const assetColors = ['#0F766E', '#2563EB', '#7C3AED', '#64748B', '#D97706'];

    const labels = clean.map((s) => String(s.label || ''));
    const series = clean.map((s) => Number(Number(s.value_sek ?? s.amount_sek ?? 0).toFixed(2)));
    const colors = clean.map((s, idx) => (
      mode === 'category'
        ? (catColors[String(s.key || '').toUpperCase()] || '#64748B')
        : assetColors[idx % assetColors.length]
    ));
    const totalSum = series.reduce((acc, v) => acc + v, 0);

    return updateOrMount(chartKey, el, {
      chart: {
        type: 'donut',
        height: Number(opts?.height || 235),
        width: '100%',
        fontFamily: 'Inter, ui-sans-serif, system-ui, sans-serif',
        toolbar: { show: false },
        animations: { enabled: opts.animate !== false, speed: 240 },
      },
      labels,
      series,
      colors,
      stroke: { width: 2, colors: ['#FFFFFF'] },
      plotOptions: {
        pie: {
          donut: {
            size: '60%',
            labels: {
              show: true,
              name: {
                show: true,
                fontSize: '11px',
                fontWeight: 500,
                color: '#64748B',
                offsetY: -5,
              },
              value: {
                show: true,
                fontSize: '15px',
                fontWeight: 700,
                color: '#0F172A',
                offsetY: 3,
                formatter: (val) => formatCompactKr(val, false),
              },
              total: {
                show: true,
                showAlways: true,
                label: 'Totalt',
                fontSize: '11px',
                fontWeight: 500,
                color: '#64748B',
                formatter: () => formatCompactKr(totalSum, false),
              },
            },
          },
        },
      },
      dataLabels: {
        enabled: true,
        style: { fontSize: '10.5px', fontWeight: 700, colors: ['#FFFFFF'] },
        dropShadow: { enabled: true, top: 1, left: 0, blur: 2, color: '#0F172A', opacity: 0.35 },
        formatter: (val) => (val >= 6 ? `${formatNumber(val, 0)} %` : ''),
      },
      legend: { show: false },
      tooltip: {
        theme: 'light',
        y: {
          formatter: (val) => {
            const pct = totalSum > 0 ? (Number(val) / totalSum) * 100 : 0;
            return `${formatSekChart(val, 0, false)} (${formatNumber(pct, 1)} %)`;
          },
        },
      },
      responsive: [
        {
          breakpoint: 640,
          options: { chart: { height: 220 } },
        },
      ],
    }, { animate: opts.animate !== false });
  }

  return {
    PALETTE,
    formatNumber,
    formatUnit,
    destroyKey,
    destroyPrefix,
    destroyAll,
    renderCashflowChart,
    setCashflowSelectedMonth,
    renderNetWorthChart,
    renderAiUsageChart,
    renderAiChart,
    renderAssetDetailChart,
    renderPortfolioPerformanceChart,
    renderPortfolioAllocationChart,
    renderValueCreationChart,
    renderPensionPayoutChart,
    renderPensionHistoryChart,
    updatePensionHistoryChart,
    renderPensionAllocationDonut,
  };
})();
