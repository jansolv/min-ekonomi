'use strict';

/**
 * Min Ekonomi — Centraliserad ApexCharts-wrapper (Nordisk Fintech, svensk formatering).
 * Ingen rå JS eller HTML från AI exekveras någonsin.
 */
window.MinEkonomiCharts = (() => {
  const PALETTE = ['#0F766E', '#2563EB', '#D97706', '#7C3AED', '#059669', '#475569', '#E11D48'];
  const ALLOWED_AI_TYPES = ['bar', 'horizontal_bar', 'line', 'area', 'donut'];
  const ALLOWED_UNITS = ['SEK', '%', 'antal'];

  const instances = new Map();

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
    if (prev && typeof prev.destroy === 'function') {
      try {
        prev.destroy();
      } catch {
        // Ignorera redan borttagen DOM-nod
      }
    }
    instances.delete(key);
  }

  function destroyPrefix(prefix) {
    for (const key of Array.from(instances.keys())) {
      if (key.startsWith(prefix)) {
        destroyKey(key);
      }
    }
  }

  function mount(key, el, options) {
    if (!el || typeof window.ApexCharts === 'undefined') {
      return null;
    }
    destroyKey(key);
    el.innerHTML = '';
    const chart = new window.ApexCharts(el, options);
    instances.set(key, chart);
    chart.render();
    return chart;
  }

  function renderCashflowChart(el, monthlyCashflow) {
    if (!el || !Array.isArray(monthlyCashflow) || monthlyCashflow.length === 0) return null;
    const labels = monthlyCashflow.map((m) => String(m.label || ''));
    const incomeSeries = monthlyCashflow.map((m) => Number(m.is_actual ? m.income_actual : m.income_budget));
    const expenseSeries = monthlyCashflow.map((m) => Number(m.is_actual ? m.expense_actual : m.expense_budget));
    const cumActFc = monthlyCashflow.map((m) => Number(m.cum_actual_forecast));
    const cumBud = monthlyCashflow.map((m) => Number(m.cum_budget));

    return mount('dash_cashflow', el, {
      chart: {
        height: 270,
        type: 'line',
        toolbar: { show: false },
        fontFamily: 'Inter, ui-sans-serif, system-ui, sans-serif',
      },
      colors: ['#059669', '#E11D48', '#0F766E', '#94A3B8'],
      stroke: { width: [0, 0, 2.5, 2], dashArray: [0, 0, 0, 5], curve: 'smooth' },
      plotOptions: {
        bar: { columnWidth: '48%', borderRadius: 3 },
      },
      series: [
        { name: 'Inkomster', type: 'column', data: incomeSeries },
        { name: 'Utgifter', type: 'column', data: expenseSeries },
        { name: 'Ack. resultat / prognos', type: 'line', data: cumActFc },
        { name: 'Ack. budget', type: 'line', data: cumBud },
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
        y: { formatter: (v) => formatUnit(v, 'SEK', 0) },
      },
    });
  }

  function renderNetWorthChart(el, netWorthSeries, includeRealEstate = true) {
    if (!el || !netWorthSeries || !Array.isArray(netWorthSeries.labels) || netWorthSeries.labels.length === 0) return null;
    const series = [
      { name: 'Nettoförmögenhet', data: (netWorthSeries.net_worth || []).map(Number) },
      { name: 'Investeringar', data: (netWorthSeries.investments || []).map(Number) },
      { name: 'Likviditet', data: (netWorthSeries.liquidity || []).map(Number) },
    ];
    if (includeRealEstate && Array.isArray(netWorthSeries.real_estate_debt)) {
      const hasAnyRe = netWorthSeries.real_estate_debt.some((v) => Number(v) !== 0);
      if (hasAnyRe) {
        series.push({ name: 'Fastigheter & skulder', data: netWorthSeries.real_estate_debt.map(Number) });
      }
    }

    return mount('dash_networth', el, {
      chart: {
        height: 250,
        type: 'area',
        toolbar: { show: false },
        fontFamily: 'Inter, ui-sans-serif, system-ui, sans-serif',
      },
      colors: ['#0F766E', '#2563EB', '#059669', '#475569'],
      stroke: { curve: 'smooth', width: [2.5, 2, 1.75, 1.5] },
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
        y: { formatter: (v) => formatUnit(v, 'SEK', 0) },
      },
    });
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
      colors: PALETTE,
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

    if (type === 'donut') {
      const first = rawSeries[0];
      if (!first || !Array.isArray(first.data) || first.data.length !== categories.length) return null;
      const values = first.data.map(Number);
      if (values.some((v) => !Number.isFinite(v) || v < 0)) return null;

      return mount(key, el, {
        chart: {
          height: 230,
          type: 'donut',
          toolbar: { show: false },
          fontFamily: 'Inter, ui-sans-serif, system-ui, sans-serif',
        },
        colors: PALETTE,
        labels: categories,
        series: values,
        legend: { position: 'bottom', fontSize: '11px' },
        dataLabels: { enabled: false },
        tooltip: { y: { formatter: (v) => formatUnit(v, unit) } },
      });
    }

    const isHorizontal = type === 'horizontal_bar';
    const apexType = isHorizontal ? 'bar' : type;
    const validSeries = rawSeries
      .filter((s) => s && Array.isArray(s.data) && s.data.length === categories.length)
      .map((s) => ({
        name: String(s.name || 'Värde'),
        data: s.data.map((v) => (Number.isFinite(Number(v)) ? Number(v) : 0)),
      }));
    if (validSeries.length === 0) return null;

    return mount(key, el, {
      chart: {
        height: 230,
        type: apexType,
        toolbar: { show: false },
        fontFamily: 'Inter, ui-sans-serif, system-ui, sans-serif',
      },
      colors: PALETTE,
      plotOptions: {
        bar: {
          horizontal: isHorizontal,
          borderRadius: 3,
          columnWidth: '52%',
          barHeight: '62%',
        },
      },
      stroke: apexType === 'bar' ? { width: 0 } : { curve: 'smooth', width: 2.25 },
      dataLabels: { enabled: false },
      series: validSeries,
      xaxis: {
        categories,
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

  return {
    PALETTE,
    formatNumber,
    formatUnit,
    destroyKey,
    destroyPrefix,
    renderCashflowChart,
    renderNetWorthChart,
    renderAiUsageChart,
    renderAiChart,
  };
})();
