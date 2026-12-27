'use strict';

/**
 * Min Ekonomi — Nyheter & Veckobrev (/news)
 * Nordisk Fintech (PC-först >= 1280px, Vanilla JS IIFE, 0 ESM).
 *   Flik 1: Alla nyheter & makro (filter, sök, sentiment-pills, expanderbara kort, bolags-pills)
 *   Flik 2: Veckobrevsarkiv (veckoväljare, makroöversikt, bolagskort med värderingsmätare & utskick)
 */
window.MinEkonomiNews = (() => {
  const state = {
    activeTab: 'feed', // 'feed' | 'newsletters'
    loading: false,
    error: null,
    busyAction: null,
    container: null,
    filters: {
      scope: 'ALL',
      asset_id: '',
      sector_id: '',
      sentiment: 'ALL',
      days: '30',
      q: '',
    },
    feedData: { items: [], counts: { ALL: 0, POSITIVE: 0, NEUTRAL: 0, NEGATIVE: 0 }, assets_options: [], sweep_assets: [], sectors: [] },
    expandedIds: new Set(),
    newslettersData: { items: [], selected: null },
    selectedYearWeek: '',
    previewHtmlModal: null,
    sweepAssetId: '',
    sweepLookback: 48,
    lastSweepReceipt: null,
  };

  function sweepStatusLabel(status) {
    const s = String(status || '').toUpperCase();
    if (s === 'WATCHLIST') return 'Bevakning';
    if (s === 'INDIRECT_HOLDING') return 'Indirekt';
    return 'Aktiv';
  }

  function resolveSweepAssets() {
    const fd = state.feedData || {};
    if (Array.isArray(fd.sweep_assets) && fd.sweep_assets.length > 0) {
      return fd.sweep_assets;
    }
    return (Array.isArray(fd.assets_options) ? fd.assets_options : []).filter((a) =>
      ['ACTIVE', 'INDIRECT_HOLDING', 'WATCHLIST'].includes(String(a.status || '').toUpperCase())
    );
  }

  function buildSweepBusyLabel() {
    const assets = resolveSweepAssets();
    const selId = String(state.sweepAssetId || '');
    const period = Number(state.sweepLookback) === 168 ? '7 dagar' : '48 timmar';
    if (selId) {
      const found = assets.find((a) => String(a.id) === selId);
      const name = found ? (found.name + (found.ticker ? ` (${found.ticker})` : '')) : `bolag #${selId}`;
      return `Kör nyhetssvep för ${name} (${period})…`;
    }
    return `Kör nyhetssvep för alla innehav (${period})…`;
  }

  function esc(val) {
    return window.MinEkonomiApp?.escapeHtml ? window.MinEkonomiApp.escapeHtml(val) : String(val ?? '');
  }

  function isAdmin() {
    const u = window.MinEkonomiApp?.getUser?.();
    return u?.family_role === 'FAMILY_ADMIN' || Boolean(u?.is_system_admin);
  }

  function sentimentBadge(sentiment) {
    const s = String(sentiment || 'NEUTRAL').toUpperCase();
    if (s === 'POSITIVE') return '<span class="inline-flex items-center rounded-md px-2 py-0.5 text-[11px] font-semibold badge-positive">Positiv</span>';
    if (s === 'NEGATIVE') return '<span class="inline-flex items-center rounded-md px-2 py-0.5 text-[11px] font-semibold badge-negative">Negativ</span>';
    return '<span class="inline-flex items-center rounded-md px-2 py-0.5 text-[11px] font-semibold badge-neutral">Neutral</span>';
  }

  function formatPct(val) {
    if (val === null || val === undefined || val === '' || !Number.isFinite(Number(val))) return '—';
    const n = Number(val);
    const sign = n > 0 ? '+' : (n < 0 ? '\u2212' : '');
    return `${sign}${Math.abs(n).toFixed(1).replace('.', ',')} %`;
  }

  function formatKr(val) {
    if (val === null || val === undefined || val === '' || !Number.isFinite(Number(val))) return '—';
    return `${Math.round(Number(val)).toLocaleString('sv-SE').replace(/ /g, '\u00A0')} kr`;
  }

  async function loadData() {
    if (!state.container) return;
    state.loading = true;
    state.error = null;
    render();
    try {
      if (state.activeTab === 'feed') {
        const qs = new URLSearchParams();
        if (state.filters.scope) qs.set('scope', state.filters.scope);
        if (state.filters.asset_id) qs.set('asset_id', state.filters.asset_id);
        if (state.filters.sector_id) qs.set('sector_id', state.filters.sector_id);
        if (state.filters.sentiment) qs.set('sentiment', state.filters.sentiment);
        if (state.filters.days) qs.set('days', state.filters.days);
        if (state.filters.q.trim()) qs.set('q', state.filters.q.trim());
        const res = await window.MinEkonomiApp.apiFetch(`/api/news/feed.php?${qs.toString()}`);
        state.feedData = res?.data || { items: [], counts: { ALL: 0, POSITIVE: 0, NEUTRAL: 0, NEGATIVE: 0 }, assets_options: [], sectors: [] };
      } else {
        const qs = state.selectedYearWeek ? `?year_week=${encodeURIComponent(state.selectedYearWeek)}` : '';
        const res = await window.MinEkonomiApp.apiFetch(`/api/news/newsletters.php${qs}`);
        state.newslettersData = res?.data || { items: [], selected: null };
        if (state.newslettersData.selected?.year_week) {
          state.selectedYearWeek = state.newslettersData.selected.year_week;
        }
      }
    } catch (err) {
      console.error('[MinEkonomiNews] loadData error:', err);
      state.error = err?.message || 'Kunde inte ladda nyheter och veckobrev.';
    } finally {
      state.loading = false;
      render();
    }
  }

  function renderError(msg) {
    return `
      <div class="rounded-xl border border-rose-200 bg-rose-50 p-6">
        <h3 class="text-sm font-semibold text-rose-900">Kunde inte visa Nyheter &amp; Veckobrev</h3>
        <p class="mt-1 text-xs text-rose-800">${esc(msg)}</p>
        <button type="button" id="news-retry-btn" class="mt-4 rounded-lg border border-rose-300 bg-white px-3.5 py-1.5 text-xs font-semibold text-rose-800 hover:bg-rose-100">
          Försök igen
        </button>
      </div>
    `;
  }

  function renderFeedTab() {
    const fd = state.feedData || { items: [], counts: {}, assets_options: [], sweep_assets: [], sectors: [] };
    const items = Array.isArray(fd.items) ? fd.items : [];
    const counts = fd.counts || { ALL: 0, POSITIVE: 0, NEUTRAL: 0, NEGATIVE: 0 };
    const admin = isAdmin();
    const sweepAssets = resolveSweepAssets();
    const isSweeping = state.busyAction === 'sweep';

    return `
      <div class="space-y-4">
        ${state.lastSweepReceipt ? `
          <div class="flex items-start justify-between gap-3 rounded-xl border ${state.lastSweepReceipt.ok ? 'border-emerald-200 bg-emerald-50 text-emerald-900' : 'border-rose-200 bg-rose-50 text-rose-900'} px-4 py-2.5 text-xs font-medium">
            <span>${esc(state.lastSweepReceipt.text)}</span>
            <button type="button" id="news-sweep-receipt-close" class="shrink-0 opacity-70 hover:opacity-100">✕</button>
          </div>
        ` : ''}
        <div class="rounded-xl border border-slate-200 bg-white p-4 space-y-3">
          <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex flex-wrap items-center gap-2">
              ${['ALL', 'ASSETS', 'MACRO'].map((sc) => `
                <button type="button" data-news-scope="${sc}" class="rounded-full border px-3 py-1 text-xs font-semibold ${
                  state.filters.scope === sc ? 'border-teal-700 bg-teal-700 text-white' : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-50'
                }">${sc === 'ALL' ? 'Alla' : (sc === 'ASSETS' ? 'Bolag' : 'Makro')}</button>
              `).join('')}
              <span class="text-slate-200">|</span>
              ${['ALL', 'POSITIVE', 'NEUTRAL', 'NEGATIVE'].map((st) => {
                const lbl = st === 'ALL' ? `Alla (${counts.ALL || 0})` : (st === 'POSITIVE' ? `Positiv (${counts.POSITIVE || 0})` : (st === 'NEGATIVE' ? `Negativ (${counts.NEGATIVE || 0})` : `Neutral (${counts.NEUTRAL || 0})`));
                return `<button type="button" data-news-sent="${st}" class="rounded-full border px-2.5 py-1 text-xs font-semibold ${
                  state.filters.sentiment === st ? 'border-slate-900 bg-slate-900 text-white' : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-50'
                }">${esc(lbl)}</button>`;
              }).join('')}
            </div>
            ${admin ? `
              <div class="flex flex-wrap items-center gap-2">
                <select id="news-sweep-asset" ${isSweeping ? 'disabled' : ''} title="Välj omfattning för manuellt nyhetssvep"
                  class="max-w-[260px] rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs text-slate-800 disabled:opacity-60">
                  <option value="" ${!state.sweepAssetId ? 'selected' : ''}>Alla innehav (batchar om upp till 4 bolag)</option>
                  ${sweepAssets.map((a) => `
                    <option value="${a.id}" ${String(state.sweepAssetId) === String(a.id) ? 'selected' : ''}>
                      ${esc(a.name)}${a.ticker ? ' (' + esc(a.ticker) + ')' : ''} · ${sweepStatusLabel(a.status)}
                    </option>
                  `).join('')}
                </select>
                <select id="news-sweep-lookback" ${isSweeping ? 'disabled' : ''} title="Välj tidsperiod för nyhetssvepet"
                  class="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs text-slate-800 disabled:opacity-60">
                  <option value="48" ${Number(state.sweepLookback) === 48 ? 'selected' : ''}>48 timmar (standard)</option>
                  <option value="168" ${Number(state.sweepLookback) === 168 ? 'selected' : ''}>7 dagar</option>
                </select>
                <button type="button" id="news-run-sweep-btn" ${isSweeping ? 'disabled' : ''} class="rounded-lg bg-teal-700 px-3.5 py-1.5 text-xs font-semibold text-white hover:bg-teal-800 disabled:opacity-60 whitespace-nowrap">
                  ${isSweeping ? esc(buildSweepBusyLabel()) : '↻ Kör nyhetssvep nu'}
                </button>
              </div>
            ` : ''}
          </div>
          <div class="grid grid-cols-1 gap-2.5 md:grid-cols-4">
            <select id="news-filter-asset" class="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs">
              <option value="">Alla bolag</option>
              ${(fd.assets_options || []).map((a) => `<option value="${a.id}" ${String(state.filters.asset_id) === String(a.id) ? 'selected' : ''}>${esc(a.name)}${a.ticker ? ' (' + esc(a.ticker) + ')' : ''}</option>`).join('')}
            </select>
            <select id="news-filter-sector" class="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs">
              <option value="">Alla sektorer</option>
              ${(fd.sectors || []).map((s) => `<option value="${s.id}" ${String(state.filters.sector_id) === String(s.id) ? 'selected' : ''}>${esc(s.name)}</option>`).join('')}
            </select>
            <select id="news-filter-days" class="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs">
              ${[['2', 'Senaste 48 tim'], ['7', 'Senaste 7 dagarna'], ['30', 'Senaste 30 dagarna'], ['90', 'Senaste 90 dagarna']].map(([v, l]) =>
                `<option value="${v}" ${String(state.filters.days) === v ? 'selected' : ''}>${esc(l)}</option>`
              ).join('')}
            </select>
            <form id="news-search-form" class="flex gap-1.5">
              <input type="text" id="news-filter-q" value="${esc(state.filters.q)}" placeholder="Sök rubrik eller bolag…" class="min-w-0 flex-1 rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs">
              <button type="submit" class="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50">Sök</button>
            </form>
          </div>
        </div>

        ${items.length === 0 ? `
          <div class="rounded-xl border border-dashed border-slate-300 bg-white p-10 text-center">
            <div class="text-sm font-semibold text-slate-800">Inga nyheter matchade filtret</div>
            <p class="mt-1 text-xs text-slate-500">Kör ett nyhetssvep${admin ? ' via knappen ovan' : ' (kräver Familjeadmin)'} eller justera tidsintervallet.</p>
          </div>
        ` : `
          <div class="space-y-3">
            ${items.map((item) => {
              const expanded = state.expandedIds.has(Number(item.id));
              const links = Array.isArray(item.links) ? item.links : [];
              return `
                <article class="rounded-xl border border-slate-200 bg-white p-4 hover:border-slate-300 transition-colors">
                  <div class="flex flex-wrap items-start justify-between gap-2">
                    <div class="min-w-0 flex-1">
                      <div class="flex flex-wrap items-center gap-2 mb-1">
                        ${sentimentBadge(item.overall_sentiment)}
                        <span class="text-[11px] tabular-nums text-slate-500">${esc(String(item.published_at || '').slice(0, 16))}</span>
                        ${links.map((lnk) => lnk.family_asset_id
                          ? `<button type="button" data-news-jump-asset="${lnk.family_asset_id}" class="rounded-full border border-teal-200 bg-teal-50 px-2 py-0.5 text-[10.5px] font-semibold text-teal-800 hover:bg-teal-100">${esc(lnk.asset_ticker || lnk.asset_name || 'Bolag')}</button>`
                          : `<span class="rounded-full border border-slate-200 bg-slate-100 px-2 py-0.5 text-[10.5px] font-medium text-slate-600">${esc(lnk.matched_entity_or_term || 'Makro')}</span>`
                        ).join('')}
                      </div>
                      <h3 class="text-sm font-semibold text-slate-900 leading-snug">${esc(item.headline)}</h3>
                    </div>
                    <div class="flex items-center gap-2 shrink-0">
                      <button type="button" data-news-toggle="${item.id}" class="rounded-lg border border-slate-200 bg-slate-50 px-2.5 py-1 text-[11px] font-semibold text-slate-600 hover:bg-slate-100">
                        ${expanded ? 'Dölj' : 'Mer'}
                      </button>
                      <a href="${esc(item.source_url)}" target="_blank" rel="noopener noreferrer" class="rounded-lg border border-slate-200 bg-white px-2.5 py-1 text-[11px] font-semibold text-teal-700 hover:bg-teal-50">
                        Källa ↗
                      </a>
                    </div>
                  </div>
                  <p class="mt-2 text-xs text-slate-600 leading-relaxed">${esc(item.news_summary)}</p>
                  ${expanded && item.impact_analysis ? `
                    <div class="mt-3 rounded-lg border border-slate-200 bg-slate-50 p-3 text-xs text-slate-700 leading-relaxed">
                      <strong class="block text-[11px] uppercase tracking-wider text-slate-500 mb-1">Konsekvensanalys för familjeportföljen</strong>
                      ${esc(item.impact_analysis)}
                    </div>
                  ` : ''}
                </article>
              `;
            }).join('')}
          </div>
        `}
      </div>
    `;
  }

  function renderNewslettersTab() {
    const nl = state.newslettersData || { items: [], selected: null };
    const items = Array.isArray(nl.items) ? nl.items : [];
    const sel = nl.selected;
    const admin = isAdmin();
    const ps = sel?.portfolio_summary || {};
    const cards = Array.isArray(sel?.cards) ? sel.cards : [];

    return `
      <div class="space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white p-4">
          <div class="flex flex-wrap items-center gap-2.5">
            <label for="nl-week-select" class="text-xs font-medium text-slate-600">Utgåva:</label>
            <select id="nl-week-select" class="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs font-semibold text-slate-900">
              ${items.length === 0 ? '<option value="">Inga veckobrev ännu</option>' : items.map((it) =>
                `<option value="${esc(it.year_week)}" ${it.year_week === sel?.year_week ? 'selected' : ''}>${esc(it.year_week)} (${esc(it.newsletter_date)})${it.sent_at ? ' · Skickat' : ' · Utkast'}</option>`
              ).join('')}
            </select>
          </div>
          ${admin ? `
            <div class="flex flex-wrap items-center gap-2">
              <button type="button" id="nl-generate-btn" ${state.busyAction ? 'disabled' : ''} class="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50 disabled:opacity-60">
                ${state.busyAction === 'generate' ? 'Genererar…' : 'Generera / Förhandsgranska'}
              </button>
              ${sel ? `
                <button type="button" id="nl-send-test-btn" ${state.busyAction ? 'disabled' : ''} class="rounded-lg border border-teal-300 bg-teal-50 px-3 py-1.5 text-xs font-semibold text-teal-800 hover:bg-teal-100 disabled:opacity-60">
                  Skicka test till mig
                </button>
                <button type="button" id="nl-send-all-btn" ${state.busyAction ? 'disabled' : ''} class="rounded-lg bg-teal-700 px-3.5 py-1.5 text-xs font-semibold text-white hover:bg-teal-800 disabled:opacity-60">
                  ${state.busyAction === 'send' ? 'Skickar…' : 'Skicka veckobrev'}
                </button>
              ` : ''}
            </div>
          ` : ''}
        </div>

        ${!sel ? `
          <div class="rounded-xl border border-dashed border-slate-300 bg-white p-10 text-center">
            <div class="text-sm font-semibold text-slate-800">Inget veckobrev genererat ännu</div>
            <p class="mt-1 text-xs text-slate-500">Automatiska fredags-veckobrev kan aktiveras i Inställningar → Nyheter &amp; Veckobrev.</p>
          </div>
        ` : `
          <div class="rounded-xl border border-slate-200 bg-white p-5 space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
              <div class="flex flex-wrap items-center gap-2">
                <h3 class="text-base font-bold text-slate-900">Veckobrev ${esc(sel.year_week)}</h3>
                ${sentimentBadge(sel.macro_sentiment)}
                <span class="text-xs text-slate-500 tabular-nums">${esc(sel.newsletter_date)}</span>
              </div>
              <span class="text-xs font-medium ${sel.sent_at ? 'text-emerald-700' : 'text-amber-700'}">
                ${sel.sent_at ? `✓ Skickat ${esc(String(sel.sent_at).slice(0, 16))}` : 'Utkast (ej utskickat)'}
              </span>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-3 gap-2.5">
              <div class="rounded-lg border border-slate-200 bg-slate-50 p-3">
                <div class="text-[11px] font-medium uppercase tracking-wider text-slate-500">Portföljvärde</div>
                <div class="mt-1 text-lg font-bold tabular-nums text-slate-900">${formatKr(ps.total_value_sek)}</div>
              </div>
              <div class="rounded-lg border border-slate-200 bg-slate-50 p-3">
                <div class="text-[11px] font-medium uppercase tracking-wider text-slate-500">Portfölj (1V / 1M)</div>
                <div class="mt-1 text-sm font-bold tabular-nums text-slate-900">${formatPct(ps.portfolio_return_1w)} / ${formatPct(ps.portfolio_return_1m)}</div>
              </div>
              <div class="rounded-lg border border-slate-200 bg-slate-50 p-3">
                <div class="text-[11px] font-medium uppercase tracking-wider text-slate-500">OMXSPI (1V / 1M)</div>
                <div class="mt-1 text-sm font-bold tabular-nums text-slate-900">${formatPct(ps.omxspi_return_1w)} / ${formatPct(ps.omxspi_return_1m)}</div>
              </div>
            </div>

            <p class="text-sm text-slate-700 leading-relaxed whitespace-pre-line">${esc(sel.macro_summary || '')}</p>
          </div>

          <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
            ${cards.map((c) => {
              const gaugeHtml = window.MinEkonomiValuationGauge?.renderValuationGauge
                ? window.MinEkonomiValuationGauge.renderValuationGauge(
                    {
                      assetType: c.asset_type,
                      currentPrice: c.current_price,
                      currency: c.currency || 'SEK',
                      valuation: c.valuation || null,
                      range52W: c.range_52w || null,
                      valuationBasis: c.valuation_basis || sel.year_week,
                    },
                    { compact: false }
                  )
                : '';
              return `
                <div class="rounded-xl border border-slate-200 bg-white p-4 space-y-3">
                  <div class="flex items-start justify-between gap-2">
                    <div>
                      <button type="button" data-news-jump-asset="${c.asset_id}" class="text-sm font-bold text-slate-900 hover:text-teal-700 hover:underline">
                        ${esc(c.name)} ${c.ticker ? '(' + esc(c.ticker) + ')' : ''} →
                      </button>
                      <div class="mt-0.5 text-xs text-slate-500 tabular-nums">
                        1V: ${formatPct(c.change_1w_pct)} · 1M: ${formatPct(c.change_1m_pct)} · RSI: ${c.rsi_14 !== null && c.rsi_14 !== undefined ? String(c.rsi_14).replace('.', ',') : '—'}
                      </div>
                    </div>
                    <div class="flex flex-col items-end gap-1">
                      ${sentimentBadge(c.sentiment)}
                      <span class="text-[11px] font-semibold text-slate-700">${esc(c.signal_label || 'Neutral')} ${esc(c.signal_arrow || '→')}</span>
                    </div>
                  </div>
                  ${c.quiet_week_carry_forward ? '<span class="inline-block rounded-full border border-slate-200 bg-slate-100 px-2 py-0.5 text-[10px] font-semibold text-slate-600">Lugn nyhetsvecka · Oförändrad tes</span>' : ''}
                  ${gaugeHtml}
                  <p class="text-xs text-slate-700 leading-relaxed whitespace-pre-line">${esc(c.conclusion || '')}</p>
                </div>
              `;
            }).join('')}
          </div>
        `}
      </div>
    `;
  }

  function render() {
    const c = state.container;
    if (!c) return;

    const tabsHtml = `
      <div class="flex flex-wrap items-center gap-2 mb-4">
        <button type="button" data-news-tab="feed" class="rounded-full border px-4 py-1.5 text-xs font-semibold ${
          state.activeTab === 'feed' ? 'border-teal-700 bg-teal-700 text-white' : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-50'
        }">Alla nyheter &amp; makro</button>
        <button type="button" data-news-tab="newsletters" class="rounded-full border px-4 py-1.5 text-xs font-semibold ${
          state.activeTab === 'newsletters' ? 'border-teal-700 bg-teal-700 text-white' : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-50'
        }">Veckobrevsarkiv</button>
      </div>
    `;

    if (state.loading) {
      c.innerHTML = tabsHtml + '<div class="space-y-3 animate-pulse"><div class="h-24 rounded-xl bg-white border border-slate-200"></div><div class="h-48 rounded-xl bg-white border border-slate-200"></div></div>';
      bindTabs();
      return;
    }
    if (state.error) {
      c.innerHTML = tabsHtml + renderError(state.error);
      bindTabs();
      c.querySelector('#news-retry-btn')?.addEventListener('click', () => loadData());
      return;
    }

    try {
      c.innerHTML = tabsHtml + (state.activeTab === 'feed' ? renderFeedTab() : renderNewslettersTab());
      bindTabs();
      bindEvents();
    } catch (err) {
      console.error('[MinEkonomiNews] render error:', err);
      c.innerHTML = tabsHtml + renderError(err?.message || 'Ett oväntat renderingsfel inträffade.');
      bindTabs();
      c.querySelector('#news-retry-btn')?.addEventListener('click', () => loadData());
    }
  }

  function bindTabs() {
    state.container?.querySelectorAll('[data-news-tab]').forEach((btn) => {
      btn.addEventListener('click', () => {
        state.activeTab = btn.getAttribute('data-news-tab') || 'feed';
        loadData();
      });
    });
  }

  function bindEvents() {
    const c = state.container;
    if (!c) return;

    c.querySelectorAll('[data-news-jump-asset]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const aid = btn.getAttribute('data-news-jump-asset');
        if (aid) window.MinEkonomiApp.navigate(`/investments/asset/${aid}`);
      });
    });

    c.querySelectorAll('[data-news-scope]').forEach((btn) => {
      btn.addEventListener('click', () => {
        state.filters.scope = btn.getAttribute('data-news-scope') || 'ALL';
        loadData();
      });
    });
    c.querySelectorAll('[data-news-sent]').forEach((btn) => {
      btn.addEventListener('click', () => {
        state.filters.sentiment = btn.getAttribute('data-news-sent') || 'ALL';
        loadData();
      });
    });
    c.querySelector('#news-filter-asset')?.addEventListener('change', (e) => {
      state.filters.asset_id = e.target.value || '';
      loadData();
    });
    c.querySelector('#news-filter-sector')?.addEventListener('change', (e) => {
      state.filters.sector_id = e.target.value || '';
      loadData();
    });
    c.querySelector('#news-filter-days')?.addEventListener('change', (e) => {
      state.filters.days = e.target.value || '30';
      loadData();
    });
    c.querySelector('#news-search-form')?.addEventListener('submit', (e) => {
      e.preventDefault();
      state.filters.q = c.querySelector('#news-filter-q')?.value || '';
      loadData();
    });
    c.querySelectorAll('[data-news-toggle]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const id = Number(btn.getAttribute('data-news-toggle'));
        if (state.expandedIds.has(id)) state.expandedIds.delete(id);
        else state.expandedIds.add(id);
        render();
      });
    });

    c.querySelector('#news-sweep-receipt-close')?.addEventListener('click', () => {
      state.lastSweepReceipt = null;
      render();
    });
    c.querySelector('#news-sweep-asset')?.addEventListener('change', (e) => {
      state.sweepAssetId = e.target.value || '';
    });
    c.querySelector('#news-sweep-lookback')?.addEventListener('change', (e) => {
      state.sweepLookback = Number(e.target.value) === 168 ? 168 : 48;
    });

    c.querySelector('#news-run-sweep-btn')?.addEventListener('click', async () => {
      if (state.busyAction === 'sweep') return;
      state.busyAction = 'sweep';
      state.lastSweepReceipt = null;
      render();
      try {
        const body = {
          lookback_hours: Number(state.sweepLookback) === 168 ? 168 : 48,
          refresh_missing_entities: true,
        };
        if (state.sweepAssetId && Number(state.sweepAssetId) > 0) {
          body.family_asset_id = Number(state.sweepAssetId);
        }
        const res = await window.MinEkonomiApp.apiFetch('/api/news/run-sweep.php', {
          method: 'POST',
          body,
        });
        const d = res?.data || {};
        const msg = d.message || `Nyhetssvep klart: ${d.inserted_count ?? d.articles_inserted ?? 0} nya artiklar (${d.skipped_count ?? d.articles_skipped_duplicates ?? 0} överhoppade).`;
        state.lastSweepReceipt = { ok: true, text: msg };
        window.MinEkonomiApp.toast(msg, 'success');
      } catch (err) {
        const errMsg = err.message || 'Nyhetssvepet misslyckades.';
        state.lastSweepReceipt = { ok: false, text: errMsg };
        window.MinEkonomiApp.toast(errMsg, 'error');
      } finally {
        state.busyAction = null;
        await loadData();
      }
    });

    c.querySelector('#nl-week-select')?.addEventListener('change', (e) => {
      state.selectedYearWeek = e.target.value || '';
      loadData();
    });

    c.querySelector('#nl-generate-btn')?.addEventListener('click', async () => {
      state.busyAction = 'generate';
      render();
      try {
        const res = await window.MinEkonomiApp.apiFetch('/api/news/run-newsletter.php', {
          method: 'POST',
          body: { preview_only: true },
        });
        const yw = res?.data?.generated?.year_week || '';
        if (yw) state.selectedYearWeek = yw;
        window.MinEkonomiApp.toast(`Veckobrev ${yw} genererat som utkast.`, 'success');
      } catch (err) {
        window.MinEkonomiApp.toast(err.message || 'Kunde inte generera veckobrev.', 'error');
      } finally {
        state.busyAction = null;
        await loadData();
      }
    });

    c.querySelector('#nl-send-test-btn')?.addEventListener('click', async () => {
      const sel = state.newslettersData?.selected;
      if (!sel) return;
      state.busyAction = 'send';
      render();
      try {
        const res = await window.MinEkonomiApp.apiFetch('/api/news/run-newsletter.php', {
          method: 'POST',
          body: { newsletter_id: Number(sel.id), send_test_to_self: true },
        });
        const sc = res?.data?.sent?.sent_count || 0;
        window.MinEkonomiApp.toast(sc > 0 ? 'Testmail skickat till din e-postadress.' : 'Kunde inte skicka testmail.', sc > 0 ? 'success' : 'error');
      } catch (err) {
        window.MinEkonomiApp.toast(err.message || 'Kunde inte skicka testmail.', 'error');
      } finally {
        state.busyAction = null;
        render();
      }
    });

    c.querySelector('#nl-send-all-btn')?.addEventListener('click', async () => {
      const sel = state.newslettersData?.selected;
      if (!sel) return;
      if (!window.confirm(`Skicka veckobrev ${sel.year_week} till familjens valda mottagare?`)) return;
      state.busyAction = 'send';
      render();
      try {
        const res = await window.MinEkonomiApp.apiFetch('/api/news/run-newsletter.php', {
          method: 'POST',
          body: { newsletter_id: Number(sel.id), send_email: true },
        });
        const d = res?.data?.sent || {};
        window.MinEkonomiApp.toast(`Skickat till ${d.sent_count || 0} mottagare (${d.failed_count || 0} misslyckades).`, 'success');
      } catch (err) {
        window.MinEkonomiApp.toast(err.message || 'Utskick misslyckades.', 'error');
      } finally {
        state.busyAction = null;
        await loadData();
      }
    });
  }

  function mount(container) {
    state.container = container;
    const params = new URLSearchParams(window.location.search);
    if (params.get('tab') === 'newsletters') {
      state.activeTab = 'newsletters';
    }
    loadData();
  }

  return { mount };
})();
