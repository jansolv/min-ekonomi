'use strict';

/**
 * Min Ekonomi — Investeringsportfölj (/investments & /investments/asset/{id})
 * Nordisk Fintech (PC-först >= 1280px, tabular-nums, högerjusterade belopp, ApexCharts mot OMXSPI).
 */
window.MinEkonomiInvestments = (() => {
  const state = {
    assetId: null,
    loading: false,
    syncing: false,
    accountId: '',
    includeExited: false,
    search: '',
    overview: null,
    detail: null,
    container: null,
    chartInstance: null,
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

  function formatSignedKr(value, decimals = 0) {
    const num = Number.parseFloat(String(value ?? '0'));
    if (!Number.isFinite(num) || num === 0) return formatKr(0, decimals);
    return (num > 0 ? '+' : '') + formatKr(num, decimals);
  }

  function formatPct(value, decimals = 2) {
    const num = Number.parseFloat(String(value ?? '0'));
    if (!Number.isFinite(num)) return '0,00 %';
    const sign = num > 0 ? '+' : (num < 0 ? '\u2212' : '');
    return `${sign}${Math.abs(num).toFixed(decimals).replace('.', ',')} %`;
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
  }

  async function loadView() {
    if (!state.container) return;
    state.loading = true;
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
        if (state.includeExited) qs.set('include_exited', '1');
        const res = await window.MinEkonomiApp.apiFetch(`/api/investments/overview.php?${qs.toString()}`);
        state.overview = res.data;
        state.detail = null;
      }
    } catch (err) {
      window.MinEkonomiApp.toast(err.message || 'Kunde inte hämta investeringsdata.', 'error');
    } finally {
      state.loading = false;
      render();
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

  function render() {
    const c = state.container;
    if (!c) return;

    if (state.loading) {
      c.innerHTML = `
        <div class="space-y-4 animate-pulse">
          <div class="grid grid-cols-4 gap-4">
            <div class="h-24 rounded-xl bg-white border border-slate-200"></div>
            <div class="h-24 rounded-xl bg-white border border-slate-200"></div>
            <div class="h-24 rounded-xl bg-white border border-slate-200"></div>
            <div class="h-24 rounded-xl bg-white border border-slate-200"></div>
          </div>
          <div class="h-72 rounded-xl bg-white border border-slate-200"></div>
        </div>
      `;
      return;
    }

    if (state.assetId && state.detail) {
      c.innerHTML = renderAssetDetail(state.detail);
      bindDetailEvents();
      renderDetailChart(state.detail);
      return;
    }

    c.innerHTML = renderOverview(state.overview || {});
    bindOverviewEvents();
    renderOverviewChart(state.overview || {});
  }

  function renderOverview(data) {
    const kpis = data.kpis || {};
    const accounts = data.accounts_matrix || [];
    const rawHoldings = data.holdings || [];
    const q = state.search.trim().toLowerCase();
    const holdings = rawHoldings.filter((h) => {
      if (!q) return true;
      return (h.name || '').toLowerCase().includes(q)
        || (h.isin || '').toLowerCase().includes(q)
        || (h.ticker || '').toLowerCase().includes(q);
    });

    const unrealNum = Number.parseFloat(kpis.unrealized_pnl_sek || '0');
    const unrealCls = unrealNum >= 0 ? 'text-emerald-600' : 'text-rose-600';
    const realNum = Number.parseFloat(kpis.realized_plus_dividends_sek || '0');
    const realCls = realNum >= 0 ? 'text-emerald-600' : 'text-rose-600';

    const user = window.MinEkonomiApp.getUser();
    const canSync = user?.family_role === 'FAMILY_ADMIN' || user?.is_system_admin;

    return `
      <div class="space-y-5">
        <!-- Toppverktyg -->
        <div class="flex flex-wrap items-center justify-between gap-3">
          <div>
            <p class="text-xs text-slate-500">Endast familjens inkluderade investeringskonton — privata pensionskonton filtreras bort via Avanza Account Gate.</p>
          </div>
          <div class="flex items-center gap-2">
            <a href="/import" data-spa-link class="rounded-lg border border-slate-300 bg-white px-3.5 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50">
              Importera Avanza CSV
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

        <!-- Kontomatris & Avkastningsgraf mot OMXSPI -->
        <div class="grid grid-cols-12 gap-5">
          <div class="col-span-5 rounded-xl border border-slate-200 bg-white p-5 space-y-3">
            <div class="flex items-center justify-between">
              <h2 class="text-sm font-semibold text-slate-900">Kontomatris (Familjens Avanza)</h2>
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
                  const uNum = Number.parseFloat(a.unrealized_pnl_sek || '0');
                  const uCls = uNum >= 0 ? 'text-emerald-600' : 'text-rose-600';
                  return `
                    <button type="button" data-select-account="${a.id}"
                      class="w-full rounded-xl border p-3.5 text-left transition-colors ${
                        selected ? 'border-teal-600 bg-teal-50/50' : 'border-slate-200 bg-white hover:bg-slate-50'
                      }">
                      <div class="flex items-center justify-between">
                        <div>
                          <span class="text-sm font-semibold text-slate-900">${esc(a.display_name)}</span>
                          ${a.account_number_masked ? `<span class="ml-1.5 text-xs text-slate-400 tabular-nums">(${esc(a.account_number_masked)})</span>` : ''}
                        </div>
                        <span class="text-sm font-bold tabular-nums text-slate-900">${formatKr(a.total_value_sek, 0)}</span>
                      </div>
                      <div class="mt-1.5 flex items-center justify-between text-xs text-slate-500 tabular-nums">
                        ${a.has_imported_data === false ? `
                          <span>Manuellt saldo (ej importerat)${a.last_activity_date ? ` · ${esc(a.last_activity_date)}` : ''}</span>
                          <span class="text-slate-400">Väntar på Avanza-import</span>
                        ` : `
                          <span>${a.holdings_count} innehav · Likvid ${formatKr(a.cash_balance_sek, 0)}${a.last_activity_date ? ` · ${esc(a.last_activity_date)}` : ''}</span>
                          <span class="font-semibold ${uCls}">${formatSignedKr(a.unrealized_pnl_sek, 0)} (${formatPct(a.unrealized_pnl_pct)})</span>
                        `}
                      </div>
                    </button>
                  `;
                }).join('')}
              </div>
            `}
          </div>

          <div class="col-span-7 rounded-xl border border-slate-200 bg-white p-5">
            <div class="flex items-center justify-between mb-2">
              <div>
                <h2 class="text-sm font-semibold text-slate-900">Portföljutveckling vs. OMXSPI (Index = 100)</h2>
                <p class="text-xs text-slate-500">Tidsserie baserad på deterministiska portföljsnapshots och dagliga indexkurser.</p>
              </div>
            </div>
            <div id="portfolio-omxspi-chart" class="h-64"></div>
          </div>
        </div>

        <!-- Innehavstabell -->
        <div class="rounded-xl border border-slate-200 bg-white overflow-hidden">
          <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 bg-slate-50/70 px-4 py-3">
            <div class="flex items-center gap-3">
              <h2 class="text-sm font-semibold text-slate-900">Innehav (<span class="tabular-nums">${holdings.length}</span>)</h2>
              <input type="text" id="inv-search-input" value="${esc(state.search)}" placeholder="Sök aktie, fond, ISIN…"
                class="w-64 rounded-lg border border-slate-300 bg-white px-3 py-1 text-xs text-slate-900 focus:border-teal-600 focus:outline-none">
            </div>
            <div class="flex items-center gap-4">
              <select id="inv-account-filter" class="rounded-lg border border-slate-300 bg-white px-2.5 py-1 text-xs text-slate-900 focus:border-teal-600 focus:outline-none">
                <option value="">Alla familjekonton</option>
                ${accounts.map((a) => `
                  <option value="${a.id}" ${String(state.accountId) === String(a.id) ? 'selected' : ''}>
                    ${esc(a.display_name)}${a.account_number_masked ? ' (' + esc(a.account_number_masked) + ')' : ''}
                  </option>
                `).join('')}
              </select>
              <label class="inline-flex items-center gap-2 text-xs font-medium text-slate-700 cursor-pointer">
                <input type="checkbox" id="inv-exited-toggle" ${state.includeExited ? 'checked' : ''} class="rounded border-slate-300 text-teal-700">
                Visa avslutade innehav (EXITED)
              </label>
            </div>
          </div>

          ${holdings.length === 0 ? `
            <div class="p-12 text-center">
              <p class="text-sm font-medium text-slate-700">Inga innehav att visa.</p>
              <p class="mt-1 text-xs text-slate-500">Importera Avanza <code>transaktioner.csv</code> eller <code>positioner.csv</code> under <a href="/import" data-spa-link class="text-teal-700 underline">Import &amp; Avstämning</a>.</p>
            </div>
          ` : `
            <div class="overflow-x-auto">
              <table class="min-w-full divide-y divide-slate-200 text-sm">
                <thead class="bg-slate-50 text-[11px] font-medium uppercase tracking-wider text-slate-500">
                  <tr>
                    <th class="px-4 py-3 text-left">Värdepapper</th>
                    <th class="px-3 py-3 text-right">Antal</th>
                    <th class="px-3 py-3 text-right">GAV (SEK)</th>
                    <th class="px-3 py-3 text-right">Senaste kurs</th>
                    <th class="px-3 py-3 text-right">Marknadsvärde</th>
                    <th class="px-3 py-3 text-right">Orealiserat</th>
                    <th class="px-3 py-3 text-right">Utdelning</th>
                    <th class="px-3 py-3 text-right">Andel</th>
                  </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 bg-white">
                  ${holdings.map((h) => {
                    const isExited = h.status === 'EXITED';
                    const uNum = Number.parseFloat(h.unrealized_pnl_sek || '0');
                    const uCls = uNum >= 0 ? 'text-emerald-600' : 'text-rose-600';
                    return `
                      <tr data-open-asset="${h.id}" class="cursor-pointer hover:bg-teal-50/40 ${isExited ? 'opacity-65' : ''}">
                        <td class="px-4 py-3">
                          <div class="flex items-center gap-2">
                            <span class="font-semibold text-slate-900">${esc(h.name)}</span>
                            ${h.merged_child_count > 0 ? `<span title="Sammanlänkad historik via Parent_Asset_ID" class="rounded-full bg-teal-50 border border-teal-200 px-1.5 py-0.5 text-[10px] font-medium text-teal-800">+${h.merged_child_count} historisk ISIN</span>` : ''}
                            ${isExited ? '<span class="rounded-full bg-slate-100 px-2 py-0.5 text-[10px] font-medium text-slate-600">EXITED</span>' : ''}
                          </div>
                          <div class="text-xs text-slate-400 tabular-nums">${esc(h.isin || h.ticker || '—')} · ${esc(h.currency)}</div>
                        </td>
                        <td class="px-3 py-3 text-right text-xs font-medium tabular-nums text-slate-800">${formatQty(h.quantity)}</td>
                        <td class="px-3 py-3 text-right text-xs tabular-nums text-slate-700">${formatKr(h.avg_cost_sek, 2)}</td>
                        <td class="px-3 py-3 text-right text-xs tabular-nums text-slate-700">
                          ${h.current_price_sek ? formatKr(h.current_price_sek, 2) : '<span class="text-slate-400">—</span>'}
                        </td>
                        <td class="px-3 py-3 text-right font-semibold tabular-nums text-slate-900">${formatKr(h.market_value_sek, 0)}</td>
                        <td class="px-3 py-3 text-right text-xs font-semibold tabular-nums ${isExited ? 'text-slate-400' : uCls}">
                          ${isExited ? '—' : `${formatSignedKr(h.unrealized_pnl_sek, 0)}<div class="text-[11px]">${formatPct(h.unrealized_pnl_pct)}</div>`}
                        </td>
                        <td class="px-3 py-3 text-right text-xs tabular-nums text-slate-700">${formatKr(h.dividends_sek, 0)}</td>
                        <td class="px-3 py-3 text-right text-xs tabular-nums text-slate-500">${esc(String(h.weight_pct).replace('.', ','))} %</td>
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

  function renderAssetDetail(detail) {
    const a = detail.asset || {};
    const s = detail.summary || {};
    const txs = detail.transactions || [];
    const perAcc = detail.per_account || [];
    const merged = a.merged_children || [];

    const uNum = Number.parseFloat(s.unrealized_pnl_sek || '0');
    const uCls = uNum >= 0 ? 'text-emerald-600' : 'text-rose-600';
    const rNum = Number.parseFloat(s.realized_pnl_sek || '0');
    const rCls = rNum >= 0 ? 'text-emerald-600' : 'text-rose-600';

    return `
      <div class="space-y-5">
        <div class="flex flex-wrap items-center justify-between gap-3">
          <div>
            <a href="/investments" data-spa-link class="inline-flex items-center gap-1.5 text-xs font-semibold text-teal-700 hover:text-teal-900">
              ← Tillbaka till Investeringsportfölj
            </a>
            <div class="mt-1.5 flex items-center gap-2.5">
              <h2 class="text-xl font-bold text-slate-900">${esc(a.name)}</h2>
              <span class="rounded-full px-2.5 py-0.5 text-xs font-semibold ${a.status === 'ACTIVE' ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-slate-100 text-slate-600 border border-slate-200'}">${esc(a.status)}</span>
            </div>
            <p class="mt-0.5 text-xs text-slate-500 tabular-nums">
              ISIN: ${esc(a.isin || '—')} · Valuta: ${esc(a.currency || 'SEK')}
              ${merged.length > 0 ? ` · Sammanlänkad med: ${merged.map((m) => esc(m.isin || m.name)).join(', ')}` : ''}
            </p>
          </div>
        </div>

        <!-- Nyckeltal -->
        <div class="grid grid-cols-5 gap-3.5">
          <div class="rounded-xl border border-slate-200 bg-white p-4">
            <div class="text-[11px] font-medium uppercase tracking-wider text-slate-500">Antal</div>
            <div class="mt-1.5 text-xl font-bold tabular-nums text-slate-900">${formatQty(s.quantity)}</div>
            <div class="mt-0.5 text-xs tabular-nums text-slate-500">GAV: ${formatKr(s.avg_cost_sek, 2)}</div>
          </div>
          <div class="rounded-xl border border-slate-200 bg-white p-4">
            <div class="text-[11px] font-medium uppercase tracking-wider text-slate-500">Marknadsvärde</div>
            <div class="mt-1.5 text-xl font-bold tabular-nums text-slate-900">${formatKr(s.market_value_sek, 0)}</div>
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

        <!-- Kurshistorik + Per konto -->
        <div class="grid grid-cols-12 gap-5">
          <div class="col-span-7 rounded-xl border border-slate-200 bg-white p-5">
            <h3 class="text-sm font-semibold text-slate-900 mb-2">Kurshistorik (${esc(a.currency || 'SEK')})</h3>
            <div id="asset-price-chart" class="h-56"></div>
          </div>
          <div class="col-span-5 rounded-xl border border-slate-200 bg-white p-5">
            <h3 class="text-sm font-semibold text-slate-900 mb-3">Fördelning per familjekonto</h3>
            <div class="space-y-2">
              ${perAcc.map((pa) => `
                <div class="rounded-lg border border-slate-200 bg-slate-50/70 p-3 text-xs">
                  <div class="flex items-center justify-between font-semibold text-slate-900">
                    <span>${esc(pa.display_name)} (${esc(pa.account_number_masked)})</span>
                    <span class="tabular-nums">${formatKr(pa.market_value_sek, 0)}</span>
                  </div>
                  <div class="mt-1 flex justify-between text-slate-500 tabular-nums">
                    <span>Antal: ${formatQty(pa.quantity)} · GAV ${formatKr(pa.avg_cost_sek, 2)}</span>
                    <span>Utdelning: ${formatKr(pa.dividends_sek, 0)}</span>
                  </div>
                </div>
              `).join('') || '<div class="text-xs text-slate-400">Ingen kontodata.</div>'}
            </div>
          </div>
        </div>

        <!-- Transaktions- & Corporate Action-historik -->
        <div class="rounded-xl border border-slate-200 bg-white overflow-hidden">
          <div class="border-b border-slate-200 bg-slate-50/70 px-4 py-3">
            <h3 class="text-sm font-semibold text-slate-900">Transaktioner &amp; Corporate Actions (${txs.length} st)</h3>
          </div>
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
        </div>
      </div>
    `;
  }

  function renderOverviewChart(data) {
    const el = document.getElementById('portfolio-omxspi-chart');
    if (!el) return;
    const series = data.performance_series || {};
    const labels = series.labels || [];
    if (labels.length === 0 || typeof window.ApexCharts === 'undefined') {
      el.innerHTML = '<div class="flex h-full items-center justify-center text-xs text-slate-400">Ingen avkastningshistorik ännu — importera transaktioner eller synka kurser för att skapa första datapunkten.</div>';
      return;
    }

    state.chartInstance = new window.ApexCharts(el, {
      chart: { type: 'line', height: 245, toolbar: { show: false }, fontFamily: 'Inter, sans-serif' },
      series: [
        { name: 'Familjens portfölj', data: series.portfolio_index || [] },
        { name: 'OMXSPI', data: series.omxspi_index || [] },
      ],
      colors: ['#0F766E', '#64748B'],
      stroke: { width: [2.5, 2], dashArray: [0, 4], curve: 'smooth' },
      xaxis: { categories: labels, labels: { style: { fontSize: '11px', colors: '#64748B' } } },
      yaxis: { labels: { formatter: (v) => `${Number(v).toFixed(0)}`, style: { fontSize: '11px', colors: '#64748B' } } },
      grid: { borderColor: '#E2E8F0', strokeDashArray: 4 },
      legend: { position: 'top', horizontalAlign: 'right', fontSize: '12px' },
    });
    state.chartInstance.render();
  }

  function renderDetailChart(detail) {
    const el = document.getElementById('asset-price-chart');
    if (!el) return;
    const hist = detail.price_history || [];
    if (hist.length === 0 || typeof window.ApexCharts === 'undefined') {
      el.innerHTML = '<div class="flex h-full items-center justify-center text-xs text-slate-400">Ingen kurshistorik lagrad ännu.</div>';
      return;
    }

    state.chartInstance = new window.ApexCharts(el, {
      chart: { type: 'area', height: 220, toolbar: { show: false }, fontFamily: 'Inter, sans-serif' },
      series: [{ name: detail.asset?.name || 'Kurs', data: hist.map((p) => Number.parseFloat(p.close_price)) }],
      colors: ['#0F766E'],
      fill: { type: 'gradient', gradient: { opacityFrom: 0.28, opacityTo: 0.02 } },
      stroke: { width: 2, curve: 'smooth' },
      xaxis: { categories: hist.map((p) => p.date), labels: { style: { fontSize: '11px', colors: '#64748B' } } },
      yaxis: { labels: { formatter: (v) => `${Number(v).toFixed(2)}`, style: { fontSize: '11px', colors: '#64748B' } } },
      grid: { borderColor: '#E2E8F0', strokeDashArray: 4 },
    });
    state.chartInstance.render();
  }

  function bindOverviewEvents() {
    const c = state.container;
    if (!c) return;

    document.getElementById('sync-prices-btn')?.addEventListener('click', syncPrices);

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

    document.getElementById('inv-account-filter')?.addEventListener('change', (e) => {
      state.accountId = e.target.value;
      loadView();
    });

    document.getElementById('inv-exited-toggle')?.addEventListener('change', (e) => {
      state.includeExited = e.target.checked;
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

    c.querySelectorAll('[data-open-asset]').forEach((row) => {
      row.addEventListener('click', () => {
        const aid = row.getAttribute('data-open-asset');
        if (aid) {
          window.MinEkonomiApp.navigate(`/investments/asset/${aid}`);
        }
      });
    });
  }

  function bindDetailEvents() {
    // Navigationslänkar hanteras av data-spa-link i app.js
  }

  function mount(container, assetId = null) {
    state.container = container;
    state.assetId = assetId;
    loadView();
  }

  return { mount };
})();
