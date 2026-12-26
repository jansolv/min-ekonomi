'use strict';

/**
 * Min Ekonomi — Delad 3-zons (Negativ/Neutral/Positiv) & 52V-värderingsmätare (IIFE, 0 ESM).
 * Garanterad 2–98 % clamping, svensk talformatering och enhetlig markör.
 */
window.MinEkonomiValuationGauge = (() => {
  function esc(val) {
    if (window.MinEkonomiApp?.escapeHtml) {
      return window.MinEkonomiApp.escapeHtml(val);
    }
    return String(val ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#039;');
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

  function formatCurrency(val, currency = 'SEK', decimals = 2) {
    const suffix = currency === 'SEK' ? 'kr' : currency;
    return `${formatNumber(val, decimals)} ${suffix}`;
  }

  function renderTaxonomyBadge(zone, customLabel = null) {
    const z = String(zone || 'NEUTRAL').toUpperCase();
    if (z === 'POSITIVE') {
      return `<span class="inline-flex items-center rounded-md px-2 py-0.5 text-[11px] font-semibold badge-positive">${esc(customLabel || 'Positiv')}</span>`;
    }
    if (z === 'NEGATIVE') {
      return `<span class="inline-flex items-center rounded-md px-2 py-0.5 text-[11px] font-semibold badge-negative">${esc(customLabel || 'Negativ')}</span>`;
    }
    return `<span class="inline-flex items-center rounded-md px-2 py-0.5 text-[11px] font-semibold badge-neutral">${esc(customLabel || 'Neutral')}</span>`;
  }

  function clampMarkerPct(rawPct) {
    return Math.max(2, Math.min(98, rawPct));
  }

  function evaluateGaugeMetrics(price, options = {}) {
    const valuation = options.valuation || null;
    const range52W = options.range52W || null;
    const isEtf = Boolean(options.isEtf);

    const numPrice = Number(price);
    const validPrice = price !== null && price !== undefined && price !== '' && Number.isFinite(numPrice);

    if (isEtf || (!valuation && range52W)) {
      const low = Number(range52W?.low ?? valuation?.negMin ?? 0);
      const high = Number(range52W?.high ?? valuation?.posMax ?? 100);
      const span = Math.max(high - low, 0.0001);
      const rawPct = validPrice ? ((numPrice - low) / span) * 100 : 50;
      const clampedPct = clampMarkerPct(rawPct);
      const isBelow = validPrice && numPrice < low;
      const isAbove = validPrice && numPrice > high;

      return {
        mode: '52w',
        low,
        high,
        rawPct,
        clampedPct,
        isBelow,
        isAbove,
        boundLabel: isBelow ? 'Under spann' : isAbove ? 'Över spann' : null,
        zone: isBelow ? 'NEGATIVE' : isAbove ? 'POSITIVE' : 'NEUTRAL',
      };
    }

    if (!valuation) {
      return null;
    }

    const negMin = Number(valuation.negMin);
    const negMax = Number(valuation.negMax);
    const neuMax = Number(valuation.neuMax);
    const posMax = Number(valuation.posMax);

    if (!Number.isFinite(negMin) || !Number.isFinite(posMax) || posMax <= negMin) {
      return null;
    }

    const totalSpan = Math.max(posMax - negMin, 0.0001);
    const segNeg = Math.max(0, ((negMax - negMin) / totalSpan) * 100);
    const segNeu = Math.max(0, ((neuMax - negMax) / totalSpan) * 100);
    const segPos = Math.max(0, 100 - segNeg - segNeu);

    const rawPct = validPrice ? ((numPrice - negMin) / totalSpan) * 100 : 50;
    const clampedPct = clampMarkerPct(rawPct);
    const isBelow = validPrice && numPrice < negMin;
    const isAbove = validPrice && numPrice > posMax;

    let zone = 'NEUTRAL';
    if (isBelow || (validPrice && numPrice < negMax)) {
      zone = 'NEGATIVE';
    } else if (isAbove || (validPrice && numPrice >= neuMax)) {
      zone = 'POSITIVE';
    }

    return {
      mode: '3zone',
      negMin,
      negMax,
      neuMax,
      posMax,
      segNeg,
      segNeu,
      segPos,
      rawPct,
      clampedPct,
      isBelow,
      isAbove,
      boundLabel: isBelow ? 'Under spann' : isAbove ? 'Över spann' : null,
      zone,
    };
  }

  function renderValuationGauge(asset, options = {}) {
    if (!asset) {
      return '<span class="text-xs text-slate-400">Ej värderad</span>';
    }

    const compact = Boolean(options.compact);
    const fullWidth = Boolean(options.fullWidth);
    const useTriangleMarker = options.markerStyle === 'triangle';
    const compactWrapClass = fullWidth ? 'w-full min-w-0' : 'w-full min-w-[120px] max-w-[152px]';
    const price = asset.currentPrice !== undefined ? asset.currentPrice : asset.priceLocal;
    const isEtf =
      asset.assetType === 'EXCHANGE_TRADED_FUND' ||
      asset.assetType === 'ETF' ||
      asset.assetType === 'FUND' ||
      asset.assetType === 'CERTIFICATE';
    const valuation = options.valuation !== undefined ? options.valuation : (asset.valuation || null);
    const range52W =
      options.range52W ||
      asset.range52W ||
      (isEtf && valuation ? { low: valuation.negMin, high: valuation.posMax } : null);
    const currency = options.currency || valuation?.currency || asset.currency || 'SEK';
    const curSuffix = currency === 'SEK' ? 'kr' : currency;
    const basis = options.basis || asset.valuationBasis || valuation?.basis || 'Senaste rapport';

    const metrics = evaluateGaugeMetrics(price, { valuation, range52W, isEtf });
    if (!metrics) {
      return '<span class="text-xs text-slate-400">Ej värderad</span>';
    }

    const outOfRangePill = metrics.boundLabel
      ? `<span class="inline-flex items-center rounded-md px-1.5 py-0.5 text-[10.5px] font-semibold tabular-nums whitespace-nowrap ${
          metrics.isBelow ? 'badge-negative' : 'badge-positive'
        }">${esc(metrics.boundLabel)}</span>`
      : '';

    if (metrics.mode === '52w') {
      const tooltip = `52V-spann: ${formatNumber(metrics.low, 0)}–${formatNumber(metrics.high, 0)} ${curSuffix} · Kurs: ${formatCurrency(price, currency, 2)}${
        metrics.boundLabel ? ` (${metrics.boundLabel})` : ''
      }`;

      if (compact) {
        return `
          <div class="${compactWrapClass}">
            <div class="flex items-center justify-between gap-1 mb-1">
              ${renderTaxonomyBadge(metrics.zone, metrics.boundLabel || '52V-spann')}
              <span class="text-[10px] text-slate-400 tabular-nums shrink-0">${esc(asset.assetType || 'ETF')}</span>
            </div>
            <div class="val-gauge-wrap" title="${esc(tooltip)}">
              <div class="val-gauge-track h-2 bg-gradient-to-r from-slate-200 via-blue-200 to-teal-300"></div>
              <span class="val-gauge-dot" style="left: ${metrics.clampedPct.toFixed(1)}%" aria-label="${esc(tooltip)}"></span>
            </div>
            <div class="flex justify-between text-[9.5px] text-slate-400 tabular-nums mt-1">
              <span>${formatNumber(metrics.low, 0)}</span>
              <span>52V</span>
              <span>${formatNumber(metrics.high, 0)} ${esc(currency)}</span>
            </div>
          </div>
        `;
      }

      return `
        <div class="rounded-xl bg-[#F8FAFC] border border-slate-200/80 p-3.5 min-w-0 max-w-full">
          <div class="flex flex-wrap items-center justify-between gap-2 mb-2.5">
            <div class="flex flex-wrap items-center gap-2">
              <span class="text-xs font-semibold text-slate-700">52-veckorsintervall (${esc(currency)})</span>
              ${outOfRangePill}
            </div>
            <span class="text-xs text-slate-600 tabular-nums">
              Nuvarande kurs: <strong class="font-semibold text-slate-900">${price !== null && price !== undefined ? formatCurrency(price, currency, 2) : '—'}</strong>
            </span>
          </div>
          <div class="val-gauge-wrap my-1" title="${esc(tooltip)}">
            <div class="val-gauge-track h-2.5 bg-gradient-to-r from-slate-200 via-blue-200 to-teal-300"></div>
            <span class="val-gauge-dot val-gauge-dot-lg" style="left: ${metrics.clampedPct.toFixed(1)}%" aria-label="${esc(tooltip)}"></span>
          </div>
          <div class="flex items-center justify-between gap-2 text-[11px] font-medium text-slate-600 tabular-nums mt-2">
            <span>52V Lägsta: ${formatCurrency(metrics.low, currency, 2)}</span>
            <span>52V Högsta: ${formatCurrency(metrics.high, currency, 2)}</span>
          </div>
          <p class="text-[11px] text-slate-400 mt-2">
            * Saknar kvartalsrapport – följs via 52-veckorsintervall och RSI(14).
          </p>
        </div>
      `;
    }

    const tooltip = `Negativ: ${formatNumber(metrics.negMin, 0)}–${formatNumber(metrics.negMax, 0)} | Neutral: ${formatNumber(
      metrics.negMax,
      0
    )}–${formatNumber(metrics.neuMax, 0)} | Positiv: ${formatNumber(metrics.neuMax, 0)}–${formatNumber(metrics.posMax, 0)} ${currency} · Kurs: ${
      price !== null && price !== undefined ? formatCurrency(price, currency, 2) : '—'
    }${metrics.boundLabel ? ` (${metrics.boundLabel})` : ''}`;

    if (compact) {
      return `
        <div class="${compactWrapClass}">
          <div class="flex items-center justify-between gap-1 mb-1">
            ${renderTaxonomyBadge(metrics.zone)}
            <span class="text-[10px] tabular-nums truncate ${
              metrics.boundLabel
                ? metrics.isBelow
                  ? 'font-semibold text-[#BE123C]'
                  : 'font-semibold text-[#047857]'
                : 'text-slate-400'
            }">${esc(metrics.boundLabel || basis)}</span>
          </div>
          <div class="val-gauge-wrap" title="${esc(tooltip)}">
            <div class="val-gauge-track h-2">
              <div class="val-thermo-seg-neg" style="width: ${metrics.segNeg.toFixed(1)}%"></div>
              <div class="val-thermo-seg-neu" style="width: ${metrics.segNeu.toFixed(1)}%"></div>
              <div class="val-thermo-seg-pos" style="width: ${metrics.segPos.toFixed(1)}%"></div>
            </div>
            <span class="val-gauge-dot" style="left: ${metrics.clampedPct.toFixed(1)}%" aria-label="${esc(tooltip)}"></span>
          </div>
          <div class="flex justify-between text-[9.5px] text-slate-400 tabular-nums mt-1">
            <span>${formatNumber(metrics.negMin, 0)}</span>
            <span>${formatNumber(metrics.negMax, 0)}–${formatNumber(metrics.neuMax, 0)}</span>
            <span>${formatNumber(metrics.posMax, 0)} ${esc(currency)}</span>
          </div>
        </div>
      `;
    }

    return `
      <div class="rounded-xl bg-[#F8FAFC] border border-slate-200/80 p-4 min-w-0 max-w-full">
        <div class="flex flex-wrap items-center justify-between gap-2 mb-2.5">
          <div class="flex flex-wrap items-center gap-2">
            ${renderTaxonomyBadge(metrics.zone)}
            ${outOfRangePill}
            <span class="text-xs text-slate-600 tabular-nums">
              Aktuell kurs: <strong class="font-semibold text-slate-900">${price !== null && price !== undefined ? formatCurrency(price, currency, 2) : '—'}</strong>
            </span>
          </div>
          <span class="text-[11px] text-slate-500 tabular-nums">
            Värderingsvaluta: <strong>${esc(currency)}</strong>
          </span>
        </div>

        ${
          useTriangleMarker
            ? `<div class="relative w-full h-3.5 mt-1 mb-0.5" aria-hidden="true">
                 <span class="val-gauge-triangle" style="left: ${metrics.clampedPct.toFixed(1)}%">&#9660;</span>
               </div>
               <div class="val-gauge-wrap mb-1" title="${esc(tooltip)}" aria-label="${esc(tooltip)}">
                 <div class="val-gauge-track h-2.5">
                   <div class="val-thermo-seg-neg" style="width: ${metrics.segNeg.toFixed(1)}%"></div>
                   <div class="val-thermo-seg-neu" style="width: ${metrics.segNeu.toFixed(1)}%"></div>
                   <div class="val-thermo-seg-pos" style="width: ${metrics.segPos.toFixed(1)}%"></div>
                 </div>
               </div>`
            : `<div class="val-gauge-wrap my-1" title="${esc(tooltip)}">
                 <div class="val-gauge-track h-2.5">
                   <div class="val-thermo-seg-neg" style="width: ${metrics.segNeg.toFixed(1)}%"></div>
                   <div class="val-thermo-seg-neu" style="width: ${metrics.segNeu.toFixed(1)}%"></div>
                   <div class="val-thermo-seg-pos" style="width: ${metrics.segPos.toFixed(1)}%"></div>
                 </div>
                 <span class="val-gauge-dot val-gauge-dot-lg" style="left: ${metrics.clampedPct.toFixed(1)}%" aria-label="${esc(tooltip)}"></span>
               </div>`
        }

        <div class="grid grid-cols-3 gap-1 text-[11px] tabular-nums mt-2">
          <div class="text-left">
            <span class="block font-semibold text-[#BE123C]">Negativ</span>
            <span class="text-slate-600">${formatNumber(metrics.negMin, 0)}–${formatNumber(metrics.negMax, 0)} ${esc(curSuffix)}</span>
          </div>
          <div class="text-center">
            <span class="block font-semibold text-[#1D4ED8]">Neutral</span>
            <span class="text-slate-600">${formatNumber(metrics.negMax, 0)}–${formatNumber(metrics.neuMax, 0)} ${esc(curSuffix)}</span>
          </div>
          <div class="text-right">
            <span class="block font-semibold text-[#047857]">Positiv</span>
            <span class="text-slate-600">${formatNumber(metrics.neuMax, 0)}–${formatNumber(metrics.posMax, 0)} ${esc(curSuffix)}</span>
          </div>
        </div>

        <p class="text-[11px] text-slate-400 mt-2">
          * Värderingen baseras på: ${esc(basis)} · Teoretiska scenarier, ej finansiell rådgivning.
        </p>
      </div>
    `;
  }

  return {
    evaluateGaugeMetrics,
    renderValuationGauge,
    renderTaxonomyBadge,
    formatNumber,
    formatCurrency,
  };
})();
