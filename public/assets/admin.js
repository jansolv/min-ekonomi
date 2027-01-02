'use strict';

/**
 * Min Ekonomi — Inställningar (/admin)
 * Flikindelad vy för FAMILY_ADMIN (och läs-/profilvy för FAMILY_MEMBER):
 *   1. Konton & Saldon (6 kontoklasser, AES-256-GCM-krypterade kontonr, snapshots & kontrollpunkter)
 *   2. Kategorier (tvånivå-träd + svensk standardmall 13/43)
 *   3. Excel Seed-import (Ekonomiuppföljning v4.xlsm & Budgetuträkning 2026 ny.xlsx)
 *   4. Familjemedlemmar (medlemslista + inbjudningar)
 *   5. Session & Säkerhet (inaktivitetstimeout 15–480 min)
 */
window.MinEkonomiAdmin = (() => {
  const ACCOUNT_CLASS_META = [
    { code: 'LIQUID_BANK', label: 'Bankkonton & Likviditet', hint: 'Lönekonton, Allkonto, banksparkonton' },
    { code: 'CREDIT_CARD', label: 'Kreditkort', hint: 'Utestående skuld dras från disponibel likviditet' },
    { code: 'INVESTMENT', label: 'Investeringar', hint: 'Avanza ISK, KF, AF, sparkonto' },
    { code: 'RECEIVABLE', label: 'Fordringar & Utlägg', hint: 'Tjänstekort mot arbetsgivare, privata utlägg' },
    { code: 'LIABILITY', label: 'Bolån & Skulder', hint: 'Huslån, fritidshuslån, CSN och övriga lån' },
    { code: 'MANUAL_ASSET', label: 'Manuella tillgångar', hint: 'Uppskattade fastigheter / realtillgångar' },
    { code: 'PENSION', label: 'Pensionssparande', hint: 'Privata pensionskonton (synliga endast för ägare och beviljad fullmakt)' },
  ];

  const FLOW_META = {
    INCOME: { label: 'Inkomst', cls: 'bg-emerald-50 text-emerald-800 border-emerald-200' },
    EXPENSE: { label: 'Utgift', cls: 'bg-slate-100 text-slate-700 border-slate-200' },
    SAVING: { label: 'Sparande', cls: 'bg-teal-50 text-teal-800 border-teal-200' },
    DEBT_AMORTIZATION: { label: 'Amortering', cls: 'bg-amber-50 text-amber-800 border-amber-200' },
    REIMBURSABLE: { label: 'Utlägg/Fordran', cls: 'bg-violet-50 text-violet-800 border-violet-200' },
    INTERNAL_TRANSFER: { label: 'Intern överföring', cls: 'bg-slate-100 text-slate-500 border-slate-200' },
  };

  const state = {
    activeTab: 'accounts',
    loading: false,
    accounts: [],
    syncingBankBalances: false,
    canCreatePension: false,
    accountFamilyMembers: [],
    categoriesTree: [],
    categoriesReordering: false,
    categoryDrag: null, // null | { type: 'groups'|'categories', id: int, groupId: int|null }
    membersData: null,
    seedBatches: [],
    lastSeedReceipt: null,
    lastCleanupResult: null,
    lastResetResult: null,
    accountModal: null, // null | { mode: 'create' | 'edit', account: obj|null }
    snapshotModal: null, // null | { accountId: int, loading: bool, data: obj|null }
    categoryModal: null, // null | { type: 'group' | 'category', mode: 'create' | 'edit', item: obj|null, groupId: int|null }
    categoryConfirmModal: null, // null | { kind: 'seed_template' | 'rollback_standard_template' | 'delete_category' | 'delete_group', id?: int, name?: string }
    rules: [],
    ruleSearch: '',
    ruleAccountFilter: '',
    ruleModal: null, // null | { mode: 'create' | 'edit', rule: obj|null }
    lastRecategorizeResult: null,
    aiUsageData: null,
    aiUsageMonths: 6,
    aiUsageError: null,
    aiContextData: null,
    aiContextDraft: null,
    aiContextError: null,
    aiContextSaving: false,
    invSubTab: 'assets', // assets | hierarchy | sectors | market | reports
    invAssets: [],
    invHierarchy: { unlinked_candidates: [], linked_children: [], parent_options: [] },
    invSectorsData: { sectors: [], universal_kpis: [] },
    invMarketStatus: null,
    invReportsData: { available_years: [], reports: [], count: 0 },
    invEasyReadFilter: { year: '', quarter: 'ALL' },
    invPdfBatchResult: null,
    invEasyReadRunning: false,
    invEasyReadCancelRequested: false,
    invEasyReadProgress: { current: 0, total: 0, logs: [] },
    invErrors: { assets: null, hierarchy: null, sectors: null, market: null, reports: null },
    invAssetModal: null,
    invSectorModal: null,
    invKpiModal: null,
    invBusy: false,
    invSnapshotBackfillRange: '1Y',
    newsSources: [],
    newsSettings: null,
    newsFamilyMembers: [],
    newsLatestNewsletter: null,
    newsErrors: { sources: null, settings: null, members: null, newsletters: null },
    newsBusy: null,
    newsLastResult: null,
    newsPreviewHtml: null,
    newsSweepLookback: 48,
    newsSweepAssetId: '',
    newsSweepAssets: [],
    globalImportData: null,
    globalImportError: null,
    globalImportBusy: false,
    globalImportExpanded: {},
    globalPromoteModal: null, // { profile: obj }
    highlightReconcile: false,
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

  function currentUser() {
    return window.MinEkonomiApp.getUser();
  }

  function isFamilyAdmin() {
    return currentUser()?.family_role === 'FAMILY_ADMIN';
  }

  function hasActiveFamily() {
    return Boolean(currentUser()?.active_family_id);
  }

  async function loadTabData(container) {
    const isSysAdmin = Boolean(currentUser()?.is_system_admin);
    if (!hasActiveFamily() && !(isSysAdmin && state.activeTab === 'global-import-profiles')) {
      state.activeTab = isSysAdmin ? 'global-import-profiles' : 'session';
      if (!isSysAdmin) {
        render(container);
        return;
      }
    }

    state.loading = true;
    render(container);

    try {
      if (state.activeTab === 'accounts') {
        const res = await window.MinEkonomiApp.apiFetch('/api/accounts/index.php?include_archived=1');
        state.accounts = res.data.accounts || [];
        state.canCreatePension = Boolean(res.data.can_create_pension);
        state.accountFamilyMembers = res.data.family_members || [];
        if (state.highlightReconcile) {
          setTimeout(() => {
            const firstEl = container.querySelector('[data-needs-reconcile="1"]');
            if (firstEl && typeof firstEl.scrollIntoView === 'function') {
              firstEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
            }
          }, 80);
        }
      } else if (state.activeTab === 'categories') {
        const res = await window.MinEkonomiApp.apiFetch('/api/categories/index.php?include_inactive=1');
        state.categoriesTree = res.data.groups || [];
      } else if (state.activeTab === 'rules') {
        const [rulesRes, accRes, catRes] = await Promise.all([
          window.MinEkonomiApp.apiFetch('/api/rules/index.php?q=' + encodeURIComponent(state.ruleSearch || '') + '&account_id=' + encodeURIComponent(state.ruleAccountFilter || '')),
          state.accounts.length ? Promise.resolve(null) : window.MinEkonomiApp.apiFetch('/api/accounts/index.php?include_archived=1'),
          state.categoriesTree.length ? Promise.resolve(null) : window.MinEkonomiApp.apiFetch('/api/categories/index.php?include_inactive=0'),
        ]);
        state.rules = rulesRes.data.rules || [];
        if (accRes) state.accounts = accRes.data.accounts || [];
        if (catRes) state.categoriesTree = catRes.data.groups || [];
      } else if (state.activeTab === 'excel-seed') {
        const res = await window.MinEkonomiApp.apiFetch('/api/import/excel-seed.php');
        state.seedBatches = res.data.batches || [];
      } else if (state.activeTab === 'members') {
        const res = await window.MinEkonomiApp.apiFetch('/api/family/members.php');
        state.membersData = res.data;
      } else if (state.activeTab === 'ai-usage') {
        const requests = [
          window.MinEkonomiApp.apiFetch(`/api/admin/ai-usage.php?months=${encodeURIComponent(String(state.aiUsageMonths || 6))}`),
        ];
        if (isFamilyAdmin()) {
          requests.push(window.MinEkonomiApp.apiFetch('/api/admin/ai-context.php'));
        }
        const results = await Promise.allSettled(requests);
        const usageRes = results[0];
        if (usageRes.status === 'fulfilled') {
          state.aiUsageData = usageRes.value?.data || null;
          state.aiUsageError = null;
        } else {
          state.aiUsageError = {
            message: usageRes.reason?.message || 'Kunde inte ladda AI-användningsdata.',
            errorId: usageRes.reason?.errorId || null,
          };
        }
        if (isFamilyAdmin() && results[1]) {
          const ctxRes = results[1];
          if (ctxRes.status === 'fulfilled') {
            state.aiContextData = ctxRes.value?.data || null;
            if (state.aiContextDraft === null) {
              state.aiContextDraft = state.aiContextData?.ai_base_context || '';
            }
            state.aiContextError = null;
          } else {
            state.aiContextError = {
              message: ctxRes.reason?.message || 'Kunde inte ladda familjens AI-baskontext.',
              errorId: ctxRes.reason?.errorId || null,
            };
          }
        }
      } else if (state.activeTab === 'investments-registry') {
        const erParams = new URLSearchParams();
        if (state.invEasyReadFilter?.year) erParams.set('year', String(state.invEasyReadFilter.year));
        if (state.invEasyReadFilter?.quarter) erParams.set('quarter', String(state.invEasyReadFilter.quarter));
        const [astRes, hieRes, secRes, mktRes, repRes] = await Promise.allSettled([
          window.MinEkonomiApp.apiFetch('/api/investments/assets.php?status=ALL'),
          window.MinEkonomiApp.apiFetch('/api/investments/hierarchy.php'),
          window.MinEkonomiApp.apiFetch('/api/admin/sectors.php'),
          window.MinEkonomiApp.apiFetch('/api/investments/market-status.php'),
          window.MinEkonomiApp.apiFetch(`/api/reports/rewrite-easyread.php?${erParams.toString()}`),
        ]);
        const extractErr = (reason, fallback) => ({
          message: reason?.message || fallback,
          errorId: reason?.errorId || null,
        });
        if (astRes.status === 'fulfilled') {
          state.invAssets = astRes.value?.data?.assets || [];
          state.invErrors.assets = null;
        } else {
          state.invErrors.assets = extractErr(astRes.reason, 'Kunde inte ladda tillgångsregistret.');
        }
        if (hieRes.status === 'fulfilled') {
          state.invHierarchy = hieRes.value?.data || { unlinked_candidates: [], linked_children: [], parent_options: [] };
          state.invErrors.hierarchy = null;
        } else {
          state.invErrors.hierarchy = extractErr(hieRes.reason, 'Kunde inte ladda Parent_Asset_ID-länkaren.');
        }
        if (secRes.status === 'fulfilled') {
          state.invSectorsData = secRes.value?.data || { sectors: [], universal_kpis: [] };
          state.invErrors.sectors = null;
        } else {
          state.invErrors.sectors = extractErr(secRes.reason, 'Kunde inte ladda sektorer och KPI-definitioner.');
        }
        if (mktRes.status === 'fulfilled') {
          state.invMarketStatus = mktRes.value?.data || null;
          state.invErrors.market = null;
        } else {
          state.invErrors.market = extractErr(mktRes.reason, 'Kunde inte ladda marknadsdatastatus.');
        }
        if (repRes.status === 'fulfilled') {
          state.invReportsData = repRes.value?.data || { available_years: [], reports: [], count: 0 };
          state.invErrors.reports = null;
        } else {
          state.invErrors.reports = extractErr(repRes.reason, 'Kunde inte ladda rapportverktygen.');
        }
      } else if (state.activeTab === 'news-newsletter') {
        const [srcRes, setRes, memRes, nlRes, astRes] = await Promise.allSettled([
          window.MinEkonomiApp.apiFetch('/api/admin/news-sources.php'),
          window.MinEkonomiApp.apiFetch('/api/news/newsletter-settings.php'),
          window.MinEkonomiApp.apiFetch('/api/family/members.php'),
          window.MinEkonomiApp.apiFetch('/api/news/newsletters.php'),
          window.MinEkonomiApp.apiFetch('/api/investments/assets.php?status=ALL'),
        ]);
        const extractErr = (reason, fallback) => ({
          message: reason?.message || fallback,
          errorId: reason?.errorId || null,
        });
        if (srcRes.status === 'fulfilled') {
          state.newsSources = srcRes.value?.data?.sources || [];
          state.newsErrors.sources = null;
        } else {
          state.newsErrors.sources = extractErr(srcRes.reason, 'Kunde inte ladda nyhetskällor.');
        }
        if (setRes.status === 'fulfilled') {
          state.newsSettings = setRes.value?.data || null;
          state.newsErrors.settings = null;
        } else {
          state.newsErrors.settings = extractErr(setRes.reason, 'Kunde inte ladda nyhets- och veckobrevsinställningar.');
        }
        if (memRes.status === 'fulfilled') {
          state.newsFamilyMembers = (memRes.value?.data?.members || []).filter((m) => Number(m.is_active) === 1 || m.is_active === true);
          state.newsErrors.members = null;
        } else {
          state.newsErrors.members = extractErr(memRes.reason, 'Kunde inte ladda familjemedlemmar.');
        }
        if (nlRes.status === 'fulfilled') {
          state.newsLatestNewsletter = nlRes.value?.data?.selected || null;
          state.newsErrors.newsletters = null;
        } else {
          state.newsErrors.newsletters = extractErr(nlRes.reason, 'Kunde inte ladda senaste veckobrev.');
        }
        if (astRes.status === 'fulfilled') {
          const allAst = astRes.value?.data?.assets || [];
          state.newsSweepAssets = allAst
            .filter((a) =>
              (a.parent_asset_id === null || a.parent_asset_id === undefined)
              && String(a.asset_type || '').toUpperCase() === 'STOCK'
              && ['ACTIVE', 'INDIRECT_HOLDING', 'WATCHLIST'].includes(String(a.status || '').toUpperCase())
            )
            .sort((a, b) => String(a.name || '').localeCompare(String(b.name || ''), 'sv'));
        } else {
          state.newsSweepAssets = [];
        }
      } else if (state.activeTab === 'global-import-profiles' && isSysAdmin) {
        try {
          const res = await window.MinEkonomiApp.apiFetch('/api/admin/import-profiles.php');
          state.globalImportData = res?.data || { global_profiles: [], promotable_family_profiles: [] };
          state.globalImportError = null;
        } catch (err) {
          state.globalImportError = {
            message: err?.message || 'Kunde inte ladda globala importmallar.',
            errorId: err?.errorId || null,
          };
        }
      }
    } catch (err) {
      window.MinEkonomiApp.toast(err.message || 'Kunde inte ladda inställningsdata.', 'error');
    } finally {
      state.loading = false;
      render(container);
    }
  }

  function render(container) {
    const user = currentUser();
    const admin = isFamilyAdmin();
    const hasFam = hasActiveFamily();

    const tabs = [
      { id: 'accounts', label: 'Konton & Saldon', show: hasFam },
      { id: 'categories', label: 'Kategorier', show: hasFam },
      { id: 'rules', label: 'Kategoriseringsregler', show: hasFam && admin },
      { id: 'investments-registry', label: 'Investeringsregister & Sektorer', show: hasFam && admin },
      { id: 'news-newsletter', label: 'Nyheter & Veckobrev', show: hasFam && admin },
      { id: 'excel-seed', label: 'Excel Seed-import', show: hasFam && admin },
      { id: 'members', label: 'Familjemedlemmar', show: hasFam },
      { id: 'ai-usage', label: admin ? 'AI-användning & Kostnad' : 'Min AI-användning', show: hasFam },
      { id: 'global-import-profiles', label: 'Globala importmallar & delning', show: Boolean(user?.is_system_admin) },
      { id: 'session', label: 'Session & Säkerhet', show: true },
    ].filter((t) => t.show);

    if (!tabs.some((t) => t.id === state.activeTab)) {
      state.activeTab = tabs[0].id;
    }

    const tabsHtml = tabs
      .map(
        (t) => `
        <button
          type="button"
          data-admin-tab="${t.id}"
          class="border-b-2 px-4 py-2.5 text-sm font-medium transition-colors ${
            state.activeTab === t.id
              ? 'border-teal-700 text-teal-800'
              : 'border-transparent text-slate-600 hover:border-slate-300 hover:text-slate-900'
          }"
        >${esc(t.label)}</button>`
      )
      .join('');

    let bodyHtml = '';
    if (state.loading && state.activeTab !== 'session') {
      bodyHtml = `<div class="rounded-xl border border-slate-200 bg-white p-8"><div class="animate-pulse space-y-3"><div class="h-4 w-1/3 rounded bg-slate-200"></div><div class="h-4 w-2/3 rounded bg-slate-100"></div></div></div>`;
    } else if (state.activeTab === 'accounts') {
      bodyHtml = renderAccountsTab(admin);
    } else if (state.activeTab === 'categories') {
      bodyHtml = renderCategoriesTab(admin);
    } else if (state.activeTab === 'rules') {
      bodyHtml = renderRulesTab();
    } else if (state.activeTab === 'investments-registry') {
      bodyHtml = renderInvestmentsRegistryTab();
    } else if (state.activeTab === 'news-newsletter') {
      bodyHtml = renderNewsNewsletterTab();
    } else if (state.activeTab === 'excel-seed') {
      bodyHtml = renderExcelSeedTab();
    } else if (state.activeTab === 'members') {
      bodyHtml = renderMembersTab(admin);
    } else if (state.activeTab === 'ai-usage') {
      bodyHtml = renderAiUsageTab(admin);
    } else if (state.activeTab === 'global-import-profiles') {
      bodyHtml = renderGlobalImportProfilesTab();
    } else {
      bodyHtml = renderSessionTab(user);
    }

    container.innerHTML = `
      <div class="space-y-5">
        <div class="border-b border-slate-200 bg-white rounded-t-xl px-2 flex flex-wrap gap-1">
          ${tabsHtml}
        </div>
        <div>${bodyHtml}</div>
      </div>
      ${renderAccountModal()}
      ${renderSnapshotModal(admin)}
      ${renderCategoryModal()}
      ${renderCategoryConfirmModal()}
      ${renderRuleModal()}
      ${renderInvRegistryModals()}
      ${renderGlobalPromoteModal()}
    `;

    bindEvents(container);

    if (state.activeTab === 'ai-usage' && state.aiUsageData?.monthly && window.MinEkonomiCharts) {
      window.MinEkonomiCharts.renderAiUsageChart(
        document.getElementById('admin-ai-usage-chart'),
        state.aiUsageData.monthly
      );
    }
    document.getElementById('admin-ai-months-select')?.addEventListener('change', (e) => {
      state.aiUsageMonths = Number(e.target.value) || 6;
      loadTabData(container);
    });
    const aiCtxInput = document.getElementById('admin-ai-context-input');
    if (aiCtxInput) {
      const updateCtxCounter = () => {
        const val = aiCtxInput.value || '';
        state.aiContextDraft = val;
        const maxLen = Number(state.aiContextData?.max_length || 4000);
        const len = Array.from(val).length;
        const counter = document.getElementById('admin-ai-context-counter');
        const warn = document.getElementById('admin-ai-context-warning');
        const saveBtn = document.getElementById('admin-ai-context-save-btn');
        if (counter) {
          counter.textContent = `${len.toLocaleString('sv-SE').replace(/ /g, '\u00A0')} / ${maxLen.toLocaleString('sv-SE').replace(/ /g, '\u00A0')} tecken`;
          counter.className = `text-[11px] tabular-nums font-medium ${len > maxLen ? 'text-rose-600' : (len > maxLen * 0.9 ? 'text-amber-600' : 'text-slate-500')}`;
        }
        if (warn) {
          warn.classList.toggle('hidden', len <= maxLen);
        }
        if (saveBtn) {
          saveBtn.disabled = state.aiContextSaving || len > maxLen;
        }
      };
      aiCtxInput.addEventListener('input', updateCtxCounter);
    }
    document.getElementById('admin-ai-context-form')?.addEventListener('submit', async (e) => {
      e.preventDefault();
      if (state.aiContextSaving) return;
      const maxLen = Number(state.aiContextData?.max_length || 4000);
      const val = String(state.aiContextDraft ?? document.getElementById('admin-ai-context-input')?.value ?? '');
      if (Array.from(val).length > maxLen) {
        window.MinEkonomiApp.toast(`AI-baskontexten får vara högst ${maxLen} tecken.`, 'error');
        return;
      }
      state.aiContextSaving = true;
      render(container);
      try {
        const res = await window.MinEkonomiApp.apiFetch('/api/admin/ai-context.php', {
          method: 'POST',
          body: { ai_base_context: val },
        });
        state.aiContextData = res?.data || state.aiContextData;
        state.aiContextDraft = state.aiContextData?.ai_base_context || '';
        state.aiContextError = null;
        window.MinEkonomiApp.toast(res?.data?.message || 'Familjens AI-baskontext sparades.', 'success');
      } catch (err) {
        window.MinEkonomiApp.toast(err.message || 'Kunde inte spara AI-baskontext.', 'error');
      } finally {
        state.aiContextSaving = false;
        render(container);
      }
    });
  }

  function renderAiUsageTab(admin) {
    const d = state.aiUsageData || {};
    const k = d.kpis || {};
    const fx = Number(d.fx_usd_sek_rate || 10.5).toFixed(2).replace('.', ',');
    const byWf = d.by_workflow || [];
    const byUser = d.by_user || [];
    const fmtUsd = (v) => `$${Number(v || 0).toFixed(5)}`;
    const maxLen = Number(state.aiContextData?.max_length || 4000);
    const ctxText = state.aiContextDraft !== null ? state.aiContextDraft : (state.aiContextData?.ai_base_context || '');
    const ctxLen = Array.from(ctxText).length;
    const ctxOver = ctxLen > maxLen;
    const ctxUpdated = state.aiContextData?.updated_at ? String(state.aiContextData.updated_at).slice(0, 16) : null;

    const usageErrBanner = state.aiUsageError ? `
      <div class="rounded-lg border border-amber-200 bg-amber-50 px-3.5 py-2.5 text-xs text-amber-900">
        <strong>AI-kostnadsdata kunde inte laddas:</strong> ${esc(state.aiUsageError.message)}
        ${state.aiUsageError.errorId ? `<span class="ml-1 font-mono text-[11px] text-amber-700">(${esc(state.aiUsageError.errorId)})</span>` : ''}
      </div>
    ` : '';

    const ctxErrBanner = state.aiContextError ? `
      <div class="rounded-lg border border-amber-200 bg-amber-50 px-3.5 py-2.5 text-xs text-amber-900">
        <strong>AI-baskontext kunde inte laddas:</strong> ${esc(state.aiContextError.message)}
        ${state.aiContextError.errorId ? `<span class="ml-1 font-mono text-[11px] text-amber-700">(${esc(state.aiContextError.errorId)})</span>` : ''}
      </div>
    ` : '';

    const aiContextPanel = admin ? `
      <div class="rounded-xl border border-slate-200 bg-white p-5 space-y-3">
        ${ctxErrBanner}
        <div class="flex flex-wrap items-start justify-between gap-2">
          <div>
            <h3 class="text-sm font-semibold text-slate-900">AI-baskontext (Familjepolicy &amp; Investeringsprofil)</h3>
            <p class="mt-0.5 text-xs text-slate-500">
              Inkluderas automatiskt i varje AI-chattanrop (tvättad via <code>PiiScrubber</code>). Beskriv t.ex. investeringshorisont, risknivå, skuldmål, sparregler och hur familjen vill tolka 3-zonsmodellen (Negativ/Neutral/Positiv).
            </p>
          </div>
          <span id="admin-ai-context-counter" class="text-[11px] tabular-nums font-medium ${ctxOver ? 'text-rose-600' : (ctxLen > maxLen * 0.9 ? 'text-amber-600' : 'text-slate-500')}">
            ${ctxLen.toLocaleString('sv-SE').replace(/ /g, '\u00A0')} / ${maxLen.toLocaleString('sv-SE').replace(/ /g, '\u00A0')} tecken
          </span>
        </div>
        <form id="admin-ai-context-form" class="space-y-2.5">
          <textarea id="admin-ai-context-input" rows="5"
            placeholder="Exempel: Vi har en 10-årig investeringshorisont, medelhög risknivå och prioriterar starkt kassaflöde och låg skuldsättning. Vi vill spara minst 15 % av nettoinkomsten varje månad och undvika förhoppningsbolag utan vinst."
            class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs leading-relaxed text-slate-900 placeholder:text-slate-400 focus:border-teal-600 focus:outline-none focus:ring-2 focus:ring-teal-600/20">${esc(ctxText)}</textarea>
          <div id="admin-ai-context-warning" class="${ctxOver ? '' : 'hidden'} rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs font-medium text-rose-800">
            Texten överskrider maxgränsen på ${maxLen.toLocaleString('sv-SE').replace(/ /g, '\u00A0')} tecken. Korta ned texten innan du sparar.
          </div>
          <div class="flex flex-wrap items-center justify-between gap-2">
            <span class="text-[11px] text-slate-400">
              ${ctxUpdated ? `Senast uppdaterad: <span class="tabular-nums">${esc(ctxUpdated)}</span>` : 'Ingen anpassad baskontext sparad ännu.'} · Skriv aldrig in kontonummer eller personnummer.
            </span>
            <button type="submit" id="admin-ai-context-save-btn" ${state.aiContextSaving || ctxOver ? 'disabled' : ''}
              class="rounded-lg bg-teal-700 px-4 py-1.5 text-xs font-semibold text-white hover:bg-teal-800 disabled:opacity-50">
              ${state.aiContextSaving ? 'Sparar…' : 'Spara baskontext'}
            </button>
          </div>
        </form>
      </div>
    ` : '';

    return `
      <div class="space-y-5">
        ${usageErrBanner}
        <div class="flex flex-wrap items-center justify-between gap-3">
          <div>
            <h2 class="text-base font-semibold text-slate-900">${admin ? 'Familjens AI-användning & kostnad' : 'Min AI-användning & kostnad'}</h2>
            <p class="text-xs text-slate-500">
              Uppmätt direkt från MindStudio <code>billingCost</code> (USD). Estimerat SEK-värde beräknat med växelkurs <strong>${fx} SEK/USD</strong>.
            </p>
          </div>
          <select id="admin-ai-months-select" class="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-medium text-slate-900">
            <option value="3" ${state.aiUsageMonths === 3 ? 'selected' : ''}>Senaste 3 mån</option>
            <option value="6" ${state.aiUsageMonths === 6 ? 'selected' : ''}>Senaste 6 mån</option>
            <option value="12" ${state.aiUsageMonths === 12 ? 'selected' : ''}>Senaste 12 mån</option>
          </select>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
          <div class="rounded-xl border border-slate-200 bg-white p-4">
            <div class="text-xs font-medium text-slate-500">Denna månad</div>
            <div class="mt-1.5 text-2xl font-bold tabular-nums text-slate-900">${formatKr(k.this_month_sek || 0, 2)}</div>
            <div class="mt-0.5 text-[11px] tabular-nums text-slate-500">${fmtUsd(k.this_month_usd)} · ${k.this_month_calls || 0} anrop</div>
          </div>
          <div class="rounded-xl border border-slate-200 bg-white p-4">
            <div class="text-xs font-medium text-slate-500">Hittills i år (YTD)</div>
            <div class="mt-1.5 text-2xl font-bold tabular-nums text-slate-900">${formatKr(k.ytd_sek || 0, 2)}</div>
            <div class="mt-0.5 text-[11px] tabular-nums text-slate-500">${fmtUsd(k.ytd_usd)} · ${k.ytd_calls || 0} anrop</div>
          </div>
          <div class="rounded-xl border border-slate-200 bg-white p-4">
            <div class="text-xs font-medium text-slate-500">Vald period (${state.aiUsageMonths} mån)</div>
            <div class="mt-1.5 text-2xl font-bold tabular-nums text-teal-800">${formatKr(k.period_sek || 0, 2)}</div>
            <div class="mt-0.5 text-[11px] tabular-nums text-slate-500">${fmtUsd(k.period_usd)} · ${k.period_calls || 0} anrop</div>
          </div>
        </div>

        <div class="rounded-xl border border-slate-200 bg-white p-5">
          <h3 class="text-sm font-semibold text-slate-900 mb-2">Månadskostnad per AI-workflow (USD)</h3>
          <div id="admin-ai-usage-chart" class="min-h-[240px]"></div>
        </div>

        <div class="grid grid-cols-12 gap-5">
          <div class="${admin ? 'col-span-12 xl:col-span-7' : 'col-span-12'} overflow-hidden rounded-xl border border-slate-200 bg-white">
            <div class="border-b border-slate-200 px-5 py-3">
              <h3 class="text-sm font-semibold text-slate-900">Fördelning per workflow</h3>
            </div>
            <table class="min-w-full divide-y divide-slate-200 text-xs">
              <thead class="bg-slate-50 text-slate-500">
                <tr>
                  <th class="px-4 py-2 text-left">Workflow</th>
                  <th class="px-3 py-2 text-right">Anrop</th>
                  <th class="px-3 py-2 text-right">Kostnad (USD)</th>
                  <th class="px-4 py-2 text-right">Est. SEK</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-slate-100">
                ${byWf.length === 0 ? '<tr><td colspan="4" class="px-4 py-6 text-center text-slate-400">Ingen AI-användning i vald period.</td></tr>' : byWf.map((w) => `
                  <tr>
                    <td class="px-4 py-2 font-medium text-slate-800">
                      <span class="inline-flex items-center gap-2">
                        <span class="inline-block h-2.5 w-2.5 rounded-full shrink-0" style="background-color: ${esc(w.color || '#64748B')}"></span>
                        <span>${esc(w.label)}</span>
                      </span>
                    </td>
                    <td class="px-3 py-2 text-right tabular-nums text-slate-600">${w.calls}</td>
                    <td class="px-3 py-2 text-right tabular-nums text-slate-700">${fmtUsd(w.cost_usd)}</td>
                    <td class="px-4 py-2 text-right font-semibold tabular-nums text-slate-900">${formatKr(w.cost_sek, 2)}</td>
                  </tr>
                `).join('')}
              </tbody>
            </table>
          </div>

          ${admin ? `
            <div class="col-span-12 xl:col-span-5 overflow-hidden rounded-xl border border-slate-200 bg-white">
              <div class="border-b border-slate-200 px-5 py-3">
                <h3 class="text-sm font-semibold text-slate-900">Per användare &amp; automatik</h3>
              </div>
              <table class="min-w-full divide-y divide-slate-200 text-xs">
                <thead class="bg-slate-50 text-slate-500">
                  <tr>
                    <th class="px-4 py-2 text-left">Användare</th>
                    <th class="px-3 py-2 text-right">Anrop</th>
                    <th class="px-4 py-2 text-right">Est. SEK</th>
                  </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                  ${byUser.length === 0 ? '<tr><td colspan="3" class="px-4 py-6 text-center text-slate-400">Ingen data ännu.</td></tr>' : byUser.map((u) => `
                    <tr>
                      <td class="px-4 py-2 font-medium text-slate-800">
                        <span class="inline-flex items-center gap-1.5">
                          <span>${esc(u.display_name)}</span>
                          ${u.is_cron ? '<span class="rounded border border-amber-200 bg-amber-50 px-1.5 py-0.5 text-[10px] font-semibold text-amber-800">Cron</span>' : ''}
                        </span>
                      </td>
                      <td class="px-3 py-2 text-right tabular-nums text-slate-600">${u.calls}</td>
                      <td class="px-4 py-2 text-right font-semibold tabular-nums text-slate-900">${formatKr(u.cost_sek, 2)}</td>
                    </tr>
                  `).join('')}
                </tbody>
              </table>
            </div>
          ` : ''}
        </div>

        ${aiContextPanel}
      </div>
    `;
  }

  function renderAccountsTab(admin) {
    const unreconciledAccounts = state.accounts.filter((a) => Boolean(a.needs_reconciliation));
    const reconcileBannerHtml = unreconciledAccounts.length > 0
      ? `
        <div class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs text-amber-900">
          <div class="flex items-center gap-2 min-w-0">
            <span class="inline-flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-amber-500 text-[11px] font-bold text-white tabular-nums">${unreconciledAccounts.length}</span>
            <span><strong>${unreconciledAccounts.length} ${unreconciledAccounts.length === 1 ? 'konto behöver' : 'konton behöver'} stämmas av</strong> — se gulmarkerade rader nedan.</span>
          </div>
          <button type="button" id="scroll-to-reconcile-btn" class="rounded-lg border border-amber-300 bg-white px-3 py-1.5 text-xs font-semibold text-amber-900 hover:bg-amber-100">
            Gå till markerat konto
          </button>
        </div>
      `
      : '';

    const groupedHtml = ACCOUNT_CLASS_META.map((cls) => {
      const items = state.accounts.filter((a) => a.account_category === cls.code);
      const rows =
        items.length === 0
          ? `<tr><td colspan="6" class="px-4 py-4 text-xs text-slate-400">Inga konton registrerade i denna klass.</td></tr>`
          : items
              .map((acc) => {
                const needsRec = Boolean(acc.needs_reconciliation);
                const isDisc = acc.reconciliation_status === 'DISCREPANCY';
                const checkDot =
                  isDisc
                    ? '<span class="inline-block h-2 w-2 shrink-0 rounded-full bg-rose-500" title="Avstämningsdifferens finns"></span>'
                    : needsRec
                      ? '<span class="inline-block h-2 w-2 shrink-0 rounded-full bg-amber-500" title="Behöver stämmas av"></span>'
                      : acc.latest_checkpoint_status === 'MATCHED'
                        ? '<span class="inline-block h-2 w-2 shrink-0 rounded-full bg-emerald-500" title="Avstämt utan differens"></span>'
                        : '<span class="inline-block h-2 w-2 shrink-0 rounded-full bg-emerald-500" title="Uppdaterat saldo"></span>';

                const recBadge = needsRec
                  ? (isDisc
                      ? '<span class="inline-flex shrink-0 items-center rounded-full border border-rose-200 bg-rose-50 px-2 py-0.5 text-[10px] font-semibold text-rose-800">Avvikelse — stäm av</span>'
                      : '<span class="inline-flex shrink-0 items-center rounded-full border border-amber-200 bg-amber-100 px-2 py-0.5 text-[10px] font-semibold text-amber-900">Behöver stämma av</span>')
                  : '';

                const rowHighlight = needsRec
                  ? (state.highlightReconcile ? 'bg-amber-50/70 ring-1 ring-inset ring-amber-300' : 'bg-amber-50/40')
                  : 'hover:bg-slate-50/80';

                return `
                  <tr id="account-row-${acc.id}" data-needs-reconcile="${needsRec ? '1' : '0'}" class="border-t border-slate-100 ${rowHighlight} ${!acc.is_active ? 'opacity-60' : ''}">
                    <td class="px-4 py-3">
                      <div class="flex flex-wrap items-center gap-2">
                        ${checkDot}
                        <span class="text-sm font-medium text-slate-900">${esc(acc.display_name)}</span>
                        ${
                          acc.account_number_masked
                            ? `<span class="text-xs text-slate-400 tabular-nums">(${esc(acc.account_number_masked)})</span>`
                            : ''
                        }
                        ${
                          acc.account_category === 'PENSION'
                            ? (acc.is_owner
                              ? '<span class="rounded-full border border-teal-200 bg-teal-50 px-1.5 py-0.5 text-[10px] font-semibold text-teal-800">Mitt · Privat</span>'
                              : `<span class="rounded-full border border-indigo-200 bg-indigo-50 px-1.5 py-0.5 text-[10px] font-semibold text-indigo-800">Delat av ${esc(acc.owner_name || 'medlem')}</span>`)
                            : ''
                        }
                        ${recBadge}
                      </div>
                      <div class="text-xs text-slate-500 pl-4">${esc(acc.institution)}${!acc.include_in_net_worth ? ' · Exkl. nettoförmögenhet' : ''}</div>
                      ${needsRec && acc.reconciliation_reason ? `<div class="mt-0.5 pl-4 text-[11px] font-medium ${isDisc ? 'text-rose-700' : 'text-amber-800'}">${esc(acc.reconciliation_reason)}</div>` : ''}
                    </td>
                    <td class="px-4 py-3 text-right text-sm font-semibold tabular-nums text-slate-900">
                      ${formatKr(acc.current_balance_sek, 2)}
                    </td>
                    <td class="px-4 py-3 text-right text-xs tabular-nums text-slate-500">
                      ${esc(acc.balance_as_of_date || '—')}
                    </td>
                    <td class="px-4 py-3 text-right text-xs tabular-nums text-slate-500">
                      ${acc.interest_rate_pct !== null ? `${esc(String(acc.interest_rate_pct).replace('.', ','))} %` : '—'}
                    </td>
                    <td class="px-4 py-3">
                      ${
                        acc.is_active
                          ? '<span class="inline-flex rounded-full bg-emerald-50 border border-emerald-200 px-2 py-0.5 text-[11px] font-medium text-emerald-700">Aktiv</span>'
                          : '<span class="inline-flex rounded-full bg-slate-100 border border-slate-200 px-2 py-0.5 text-[11px] font-medium text-slate-600">Arkiverad</span>'
                      }
                    </td>
                    <td class="px-4 py-3 text-right whitespace-nowrap space-x-1.5">
                      ${
                        needsRec
                          ? `<button type="button" data-open-snapshots="${acc.id}" data-snapshot-type="CHECKPOINT" class="rounded-md border border-amber-300 bg-amber-100 px-2.5 py-1 text-xs font-semibold text-amber-900 hover:bg-amber-200">
                              Stäm av
                            </button>`
                          : `<button type="button" data-open-snapshots="${acc.id}" data-snapshot-type="SNAPSHOT" class="rounded-md border border-slate-200 bg-white px-2.5 py-1 text-xs font-medium text-slate-700 hover:bg-slate-50">
                              Saldo / Avstämning
                            </button>`
                      }
                      ${
                        (acc.account_category === 'PENSION' ? Boolean(acc.is_owner) : admin)
                          ? `
                        <button type="button" data-edit-account="${acc.id}" class="rounded-md border border-teal-200 bg-teal-50 px-2.5 py-1 text-xs font-medium text-teal-800 hover:bg-teal-100">
                          Redigera
                        </button>
                        ${acc.can_delete
                          ? `<button type="button" data-delete-account="${acc.id}" data-delete-account-name="${esc(acc.display_name)}" class="rounded-md border border-rose-200 bg-rose-50 px-2.5 py-1 text-xs font-medium text-rose-700 hover:bg-rose-100" title="Radera tomt konto permanent">
                              Radera
                            </button>`
                          : ''}`
                          : ''
                      }
                    </td>
                  </tr>
                `;
              })
              .join('');

      return `
        <section class="rounded-xl border border-slate-200 bg-white overflow-hidden">
          <div class="flex items-center justify-between border-b border-slate-200 bg-slate-50/70 px-4 py-2.5">
            <div>
              <h3 class="text-sm font-semibold text-slate-800">${esc(cls.label)}</h3>
              <p class="text-xs text-slate-500">${esc(cls.hint)}</p>
            </div>
            <span class="text-xs text-slate-500 tabular-nums">${items.length} st</span>
          </div>
          <div class="overflow-x-auto">
            <table class="w-full border-collapse text-left">
              <thead>
                <tr class="text-[11px] font-medium uppercase tracking-wider text-slate-500 border-b border-slate-100">
                  <th class="px-4 py-2">Konto</th>
                  <th class="px-4 py-2 text-right">Aktuellt saldo</th>
                  <th class="px-4 py-2 text-right">Per datum</th>
                  <th class="px-4 py-2 text-right">Ränta</th>
                  <th class="px-4 py-2">Status</th>
                  <th class="px-4 py-2 text-right">Åtgärder</th>
                </tr>
              </thead>
              <tbody>${rows}</tbody>
            </table>
          </div>
        </section>
      `;
    }).join('');

    return `
      <div class="space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-3">
          <div>
            <h2 class="text-base font-semibold text-slate-900">Kontoregister (7 kontoklasser)</h2>
            <p class="text-xs text-slate-500">Kontonummer, clearingnummer, kortnummer och lånenummer krypteras med AES-256-GCM och visas enbart som maskat suffix. Pensionskonton är privata tills fullmakt ges.</p>
          </div>
          <div class="flex flex-wrap items-center gap-2">
            ${
              admin
                ? `<button type="button" id="sync-bank-balances-btn" ${state.syncingBankBalances ? 'disabled' : ''} class="rounded-lg border border-slate-300 bg-white px-3.5 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50 disabled:opacity-50">${state.syncingBankBalances ? 'Synkar saldon…' : 'Synka saldon från transaktioner'}</button>`
                : ''
            }
            <a href="/pension" data-spa-link class="rounded-lg border border-slate-300 bg-white px-3.5 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50">Pensionsvy &amp; Fullmakter →</a>
            ${
              admin || state.canCreatePension
                ? `<button type="button" id="new-account-btn" class="rounded-lg bg-teal-700 px-4 py-2 text-xs font-semibold text-white hover:bg-teal-800">+ Lägg till konto</button>`
                : ''
            }
          </div>
        </div>
        ${reconcileBannerHtml}
        <div class="space-y-4">${groupedHtml}</div>
      </div>
    `;
  }

  function formatCategoryUsageTooltip(c) {
    const u = c.usage || {};
    const parts = [];
    if ((u.transactions || 0) > 0) parts.push(`${u.transactions} transaktion${u.transactions === 1 ? '' : 'er'}`);
    if ((u.splits || 0) > 0) parts.push(`${u.splits} splitt${u.splits === 1 ? '' : 'ar'}`);
    if ((u.rules || 0) > 0) parts.push(`${u.rules} regel${u.rules === 1 ? '' : 'r'}`);
    if ((u.budget_lines || 0) > 0) parts.push(`${u.budget_lines} budgetrader`);
    if (parts.length === 0) return 'Radera underkategori permanent';
    return `Har ${parts.join(', ')} – kan endast inaktiveras`;
  }

  function renderTrashIcon() {
    return `<svg class="h-3.5 w-3.5" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M8.75 2.5a1.75 1.75 0 0 0-1.74 1.56L6.9 5H4a.75.75 0 0 0 0 1.5h.58l.73 9.09A2.25 2.25 0 0 0 7.55 17.5h4.9a2.25 2.25 0 0 0 2.24-1.91l.73-9.09H16A.75.75 0 0 0 16 5h-2.9l-.11-.94A1.75 1.75 0 0 0 11.25 2.5h-2.5Zm3.08 2.5-.09-.77a.25.25 0 0 0-.25-.23h-2.5a.25.25 0 0 0-.25.23l-.09.77h3.18ZM6.08 6.5l.71 8.92a.75.75 0 0 0 .76.58h4.9a.75.75 0 0 0 .76-.58l.71-8.92H6.08Z" clip-rule="evenodd"/></svg>`;
  }

  function renderCategoriesTab(admin) {
    const totalCats = state.categoriesTree.reduce((sum, g) => sum + (g.categories?.length || 0), 0);

    const groupsHtml =
      state.categoriesTree.length === 0
        ? `
          <div class="rounded-xl border border-slate-200 bg-white p-10 text-center">
            <p class="text-sm font-semibold text-slate-800">Inga kategorier upplagda ännu</p>
            <p class="mt-1 text-xs text-slate-500">Ladda den svenska standardmallen (13 huvudkategorier &amp; 43 underkategorier) eller importera ditt befintliga kategoriträd under fliken Excel Seed-import.</p>
          </div>`
        : state.categoriesTree
            .map((g, gIdx) => {
              const meta = FLOW_META[g.flow_type] || FLOW_META.EXPENSE;
              const groupCanDelete = g.can_delete !== false && (g.total_categories_count ?? (g.categories?.length || 0)) === 0;
              const groupIsFirst = gIdx === 0;
              const groupIsLast = gIdx === state.categoriesTree.length - 1;
              const groupList = g.categories || [];
              const cats = groupList
                .map(
                  (c, cIdx) => {
                    const catCanDelete = c.can_delete !== false;
                    const usageTitle = formatCategoryUsageTooltip(c);
                    const catIsFirst = cIdx === 0;
                    const catIsLast = cIdx === groupList.length - 1;
                    return `
                  <div
                    data-cat-row="${c.id}"
                    data-cat-group-id="${g.id}"
                    ${admin ? 'draggable="true"' : ''}
                    class="flex items-center justify-between gap-2 border-t border-slate-100 px-4 py-2 transition-colors ${!c.is_active ? 'opacity-60' : ''}">
                    <div class="flex items-center gap-2 min-w-0">
                      ${
                        admin
                          ? `<span class="cursor-grab active:cursor-grabbing select-none px-1 text-xs leading-none text-slate-400 hover:text-slate-600" title="Dra för att sortera underkategori" aria-hidden="true">⋮⋮</span>`
                          : ''
                      }
                      <span class="text-sm text-slate-800 truncate">${esc(c.name)}</span>
                      ${!c.is_active ? '<span class="rounded bg-slate-100 px-1.5 py-0.5 text-[10px] text-slate-500">Inaktiv</span>' : ''}
                      ${(c.usage?.rules || 0) > 0 ? `<span class="rounded border border-amber-200 bg-amber-50 px-1.5 py-0.5 text-[10px] font-medium text-amber-800 tabular-nums shrink-0" title="${c.usage.rules} mappningsregel/regler pekar på denna kategori">${c.usage.rules} ${c.usage.rules === 1 ? 'regel' : 'regler'}</span>` : ''}
                    </div>
                    ${
                      admin
                        ? `
                      <div class="flex items-center gap-1.5 shrink-0">
                        <div class="inline-flex items-center rounded border border-slate-200 bg-white overflow-hidden">
                          <button type="button" data-move-cat="${c.id}" data-group-id="${g.id}" data-move-dir="up"
                            ${catIsFirst || state.categoriesReordering ? 'disabled' : ''}
                            title="Flytta upp underkategori" aria-label="Flytta upp ${esc(c.name)}"
                            class="px-1.5 py-0.5 text-[11px] font-medium ${catIsFirst || state.categoriesReordering ? 'text-slate-300 cursor-not-allowed' : 'text-slate-600 hover:bg-slate-50 hover:text-teal-700'}">↑</button>
                          <button type="button" data-move-cat="${c.id}" data-group-id="${g.id}" data-move-dir="down"
                            ${catIsLast || state.categoriesReordering ? 'disabled' : ''}
                            title="Flytta ned underkategori" aria-label="Flytta ned ${esc(c.name)}"
                            class="border-l border-slate-200 px-1.5 py-0.5 text-[11px] font-medium ${catIsLast || state.categoriesReordering ? 'text-slate-300 cursor-not-allowed' : 'text-slate-600 hover:bg-slate-50 hover:text-teal-700'}">↓</button>
                        </div>
                        <button type="button" data-toggle-cat-active="${c.id}" data-group-id="${g.id}"
                          title="${c.is_active && (c.usage?.rules || 0) > 0 ? esc(`Blockerad: ${c.usage.rules} mappningsregel/regler pekar fortfarande på denna kategori`) : ''}"
                          class="rounded border border-slate-200 bg-white px-2 py-0.5 text-[11px] font-medium text-slate-600 hover:bg-slate-50">
                          ${c.is_active ? 'Inaktivera' : 'Aktivera'}
                        </button>
                        <button type="button" data-edit-cat="${c.id}" data-group-id="${g.id}"
                          class="rounded border border-slate-200 bg-white px-2 py-0.5 text-[11px] font-medium text-teal-700 hover:bg-teal-50">
                          Redigera
                        </button>
                        <button type="button" data-delete-cat="${c.id}" data-group-id="${g.id}"
                          ${!catCanDelete ? 'disabled' : ''}
                          title="${esc(usageTitle)}"
                          class="inline-flex items-center gap-1 rounded border px-2 py-0.5 text-[11px] font-medium transition-colors ${
                            catCanDelete
                              ? 'border-slate-200 bg-white text-slate-600 hover:border-rose-300 hover:bg-rose-50 hover:text-rose-700'
                              : 'border-slate-100 bg-slate-50 text-slate-300 cursor-not-allowed'
                          }">
                          ${renderTrashIcon()}
                          <span>Radera</span>
                        </button>
                      </div>`
                        : ''
                    }
                  </div>`;
                  }
                )
                .join('');

              return `
                <div
                  data-group-card="${g.id}"
                  ${admin ? 'draggable="true"' : ''}
                  class="rounded-xl border border-slate-200 bg-white overflow-hidden transition-shadow ${!g.is_active ? 'opacity-65' : ''}">
                  <div class="flex items-center justify-between gap-2 bg-slate-50 px-4 py-2.5 border-b border-slate-200">
                    <div class="flex items-center gap-2 min-w-0">
                      ${
                        admin
                          ? `<span class="cursor-grab active:cursor-grabbing select-none px-1 text-xs leading-none text-slate-400 hover:text-slate-600" title="Dra för att sortera huvudkategori" aria-hidden="true">⋮⋮</span>`
                          : ''
                      }
                      <span class="h-3 w-3 rounded-full shrink-0" style="background-color:${esc(g.color_hex)}"></span>
                      <span class="text-sm font-semibold text-slate-900 truncate">${esc(g.name)}</span>
                      <span class="inline-flex rounded-full border px-2 py-0.5 text-[11px] font-medium shrink-0 ${meta.cls}">${esc(meta.label)}</span>
                      ${!g.is_active ? '<span class="rounded bg-slate-200 px-1.5 py-0.5 text-[10px] text-slate-600 shrink-0">Inaktiv</span>' : ''}
                    </div>
                    ${
                      admin
                        ? `
                      <div class="flex items-center gap-1.5 shrink-0">
                        <div class="inline-flex items-center rounded border border-slate-200 bg-white overflow-hidden">
                          <button type="button" data-move-group="${g.id}" data-move-dir="up"
                            ${groupIsFirst || state.categoriesReordering ? 'disabled' : ''}
                            title="Flytta upp huvudkategori" aria-label="Flytta upp ${esc(g.name)}"
                            class="px-1.5 py-0.5 text-xs font-medium ${groupIsFirst || state.categoriesReordering ? 'text-slate-300 cursor-not-allowed' : 'text-slate-600 hover:bg-slate-50 hover:text-teal-700'}">↑</button>
                          <button type="button" data-move-group="${g.id}" data-move-dir="down"
                            ${groupIsLast || state.categoriesReordering ? 'disabled' : ''}
                            title="Flytta ned huvudkategori" aria-label="Flytta ned ${esc(g.name)}"
                            class="border-l border-slate-200 px-1.5 py-0.5 text-xs font-medium ${groupIsLast || state.categoriesReordering ? 'text-slate-300 cursor-not-allowed' : 'text-slate-600 hover:bg-slate-50 hover:text-teal-700'}">↓</button>
                        </div>
                        <button type="button" data-add-cat-to-group="${g.id}" class="rounded border border-teal-200 bg-teal-50 px-2 py-0.5 text-xs font-medium text-teal-800 hover:bg-teal-100">+ Underkategori</button>
                        <button type="button" data-toggle-group-active="${g.id}" class="rounded border border-slate-200 bg-white px-2 py-0.5 text-xs font-medium text-slate-600 hover:bg-slate-50">${g.is_active ? 'Inaktivera' : 'Aktivera'}</button>
                        <button type="button" data-edit-group="${g.id}" class="rounded border border-slate-200 bg-white px-2 py-0.5 text-xs font-medium text-slate-700 hover:bg-slate-50">Redigera</button>
                        <button type="button" data-delete-group="${g.id}"
                          ${!groupCanDelete ? 'disabled' : ''}
                          title="${groupCanDelete ? 'Radera tom huvudkategori permanent' : 'Ta bort eller flytta alla underkategorier först'}"
                          class="inline-flex items-center gap-1 rounded border px-2 py-0.5 text-xs font-medium transition-colors ${
                            groupCanDelete
                              ? 'border-slate-200 bg-white text-slate-600 hover:border-rose-300 hover:bg-rose-50 hover:text-rose-700'
                              : 'border-slate-100 bg-slate-50 text-slate-300 cursor-not-allowed'
                          }">
                          ${renderTrashIcon()}
                        </button>
                      </div>`
                        : ''
                    }
                  </div>
                  <div>${cats || '<div class="px-4 py-3 text-xs text-slate-400">Inga underkategorier ännu.</div>'}</div>
                </div>
              `;
            })
            .join('');

    return `
      <div class="space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-3">
          <div>
            <h2 class="text-base font-semibold text-slate-900">Kategoriträd (<span class="tabular-nums">${state.categoriesTree.length}</span> huvudkategorier · <span class="tabular-nums">${totalCats}</span> underkategorier)</h2>
            <p class="text-xs text-slate-500">Tvånivå-hierarki med ekonomisk flödestyp.${admin ? ' Dra <span class="font-mono text-slate-600">⋮⋮</span> eller använd <strong>↑ / ↓</strong> för att sortera huvudkategorier och underkategorier — ordningen slår igenom i Budget, Översikt och Transaktioner.' : ' Oanvända kategorier kan raderas permanent av familjeadministratör.'}</p>
          </div>
          ${
            admin
              ? `
            <div class="flex flex-wrap gap-2">
              <button type="button" id="rollback-template-btn" class="rounded-lg border border-rose-200 bg-rose-50 px-3.5 py-2 text-xs font-semibold text-rose-800 hover:bg-rose-100">
                Rulla tillbaka standardmall
              </button>
              <button type="button" id="seed-template-btn" class="rounded-lg border border-teal-200 bg-teal-50 px-3.5 py-2 text-xs font-semibold text-teal-800 hover:bg-teal-100">
                Ladda svensk standardmall (13 / 43)
              </button>
              <button type="button" id="new-group-btn" class="rounded-lg bg-teal-700 px-4 py-2 text-xs font-semibold text-white hover:bg-teal-800">
                + Ny huvudkategori
              </button>
            </div>`
              : ''
          }
        </div>
        <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">${groupsHtml}</div>
      </div>
    `;
  }

  function renderExcelSeedTab() {
    const receipt = state.lastSeedReceipt;
    const cleanupOnly = state.lastCleanupResult;
    const resetResult = state.lastResetResult;

    let receiptHtml = '';
    if (receipt) {
      const s = receipt.stats || {};
      const rowsPerYear = s.budget_rows_per_year || {};
      const linesPerYear = s.budget_lines_per_year || {};
      const yearKeys = Object.keys(rowsPerYear).sort();
      const budgetPerYearHtml =
        yearKeys.length > 0
          ? `<div class="mt-3 flex flex-wrap gap-2 text-xs">
              ${yearKeys
                .map(
                  (yr) =>
                    `<span class="inline-flex items-center rounded-md border border-emerald-200 bg-white px-2.5 py-1 font-medium text-slate-800 tabular-nums">${esc(yr)}: ${rowsPerYear[yr]} kategorier (${linesPerYear[yr] || 0} månadsceller)</span>`
                )
                .join('')}
              ${
                (s.income_categories_count || 0) > 0
                  ? `<span class="inline-flex items-center rounded-md border border-emerald-200 bg-white px-2.5 py-1 font-medium text-emerald-800 tabular-nums">Intäkter: ${s.income_categories_count} kat · ${formatKr(s.income_annual_total_sek, 0)}</span>`
                  : ''
              }
              ${
                (s.expense_categories_count || 0) > 0
                  ? `<span class="inline-flex items-center rounded-md border border-emerald-200 bg-white px-2.5 py-1 font-medium text-slate-800 tabular-nums">Utgifter &amp; sparande: ${s.expense_categories_count} kat · ${formatKr(s.expense_annual_total_sek, 0)}</span>`
                  : ''
              }
            </div>`
          : '';

      const cleanupInfo = s.cleanup;
      const cleanupNote =
        cleanupInfo && (cleanupInfo.deleted_categories > 0 || cleanupInfo.deleted_groups > 0)
          ? `<div class="mt-2.5 text-xs text-emerald-900">
              <strong>Automatisk städning:</strong> Tog bort ${cleanupInfo.deleted_groups} felimporterade huvudkategorier och ${cleanupInfo.deleted_categories} underkategorier (kontonamn).
            </div>`
          : '';

      const mergedLonNote = s.merged_lon_removed
        ? `<div class="mt-2 text-xs text-emerald-900">
            <strong>Intäktsavstämning:</strong> Tog bort samlingsraden <code>Intäkter / Lön</code> (saknade transaktioner) för att undvika dubbelräkning mot <em>Budget inkomster</em>.
          </div>`
        : '';

      const skipped = s.skipped_rows || s.unmatched_rows || [];
      const skippedHtml =
        skipped.length > 0
          ? `<div class="mt-3 rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs text-amber-950">
              <div class="font-semibold">Överhoppade rader (${s.skipped_count ?? s.unmatched_count ?? skipped.length} st):</div>
              <ul class="mt-1.5 list-disc pl-5 space-y-0.5 max-h-40 overflow-y-auto">
                ${skipped
                  .map(
                    (u) =>
                      `<li><span class="tabular-nums">Rad ${esc(u.row)}</span> (${esc(u.sheet || '')}): <strong>${esc(u.value)}</strong> — ${esc(u.reason)}</li>`
                  )
                  .join('')}
              </ul>
            </div>`
          : '';

      const sheetDiag = receipt.sheet_name || s.sheet_name || '—';
      const rowsScanned = receipt.rows_scanned ?? s.rows_scanned ?? 0;

      receiptHtml = `
        <div class="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-950">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <div>
              <span class="font-semibold">Import slutförd — ${esc(receipt.filename)} (Batch #${receipt.batch_id})</span>
              <div class="mt-0.5 text-xs text-emerald-800 tabular-nums">
                Läst flik: <strong>${esc(sheetDiag)}</strong> · Skannade datarader: <strong>${rowsScanned}</strong>
              </div>
            </div>
            <span class="rounded-full bg-emerald-100 border border-emerald-300 px-2 py-0.5 text-xs font-medium text-emerald-800">
              ${receipt.source_deleted ? '✓ Källfil raderad omedelbart' : 'Källfil rensad'}
            </span>
          </div>
          <div class="mt-3 grid grid-cols-2 gap-3 sm:grid-cols-4 text-xs">
            <div class="rounded-lg bg-white/80 p-2.5 border border-emerald-200">
              <div class="text-slate-500">Huvudkategorier</div>
              <div class="mt-0.5 text-base font-bold tabular-nums text-slate-900">${s.groups_total ?? 0}</div>
              <div class="text-[11px] text-slate-600 tabular-nums">+${s.groups_created ?? 0} nya · ${s.groups_existing ?? 0} befintliga</div>
            </div>
            <div class="rounded-lg bg-white/80 p-2.5 border border-emerald-200">
              <div class="text-slate-500">Underkategorier</div>
              <div class="mt-0.5 text-base font-bold tabular-nums text-slate-900">${s.categories_total ?? 0}</div>
              <div class="text-[11px] text-slate-600 tabular-nums">+${s.categories_created ?? 0} nya · ${s.categories_existing ?? 0} befintliga</div>
            </div>
            <div class="rounded-lg bg-white/80 p-2.5 border border-emerald-200">
              <div class="text-slate-500">Kategoriregler</div>
              <div class="mt-0.5 text-base font-bold tabular-nums text-slate-900">${s.rules_upserted ?? 0}</div>
              <div class="text-[11px] text-slate-600 tabular-nums">+${s.rules_created ?? 0} nya · ${s.rules_updated ?? 0} uppdaterade${(s.rules_aliased || 0) > 0 ? ` · ${s.rules_aliased} sammanslagna` : ''}</div>
            </div>
            <div class="rounded-lg bg-white/80 p-2.5 border border-emerald-200">
              <div class="text-slate-500">Budgetceller</div>
              <div class="mt-0.5 text-base font-bold tabular-nums text-slate-900">${s.budget_lines_upserted ?? 0}</div>
              <div class="text-[11px] text-slate-600 tabular-nums">${yearKeys.length > 0 ? yearKeys.join(', ') : '—'}</div>
            </div>
          </div>
          ${budgetPerYearHtml}
          ${cleanupNote}
          ${mergedLonNote}
          ${skippedHtml}
        </div>
      `;
    }

    const resetBanner = resetResult
      ? `
        <div class="rounded-xl border border-rose-200 bg-rose-50 p-4 text-xs text-rose-950">
          <div class="font-semibold text-rose-900">Kategorier, regler &amp; budgetar har rensats</div>
          <p class="mt-1 tabular-nums">
            Borttagna budgetceller: <strong>${resetResult.deleted_budget_lines ?? 0}</strong> ·
            Budgetversioner: <strong>${resetResult.deleted_budget_versions ?? 0}</strong> ·
            Kategoriregler: <strong>${resetResult.deleted_rules ?? 0}</strong> ·
            Underkategorier: <strong>${resetResult.deleted_categories ?? 0}</strong> ·
            Huvudkategorier: <strong>${resetResult.deleted_groups ?? 0}</strong>
          </p>
          <p class="mt-1 text-rose-800">Familjen är nu nollställd inför en ren Excel Seed-import (rekommenderad ordning: 1. <code>Budgetuträkning 2026 ny.xlsx</code>, 2. <code>Ekonomiuppföljning v4.xlsm</code>).</p>
        </div>
      `
      : '';

    const cleanupBanner = cleanupOnly
      ? `
        <div class="rounded-xl border border-slate-200 bg-white p-4 text-xs text-slate-700">
          <div class="font-semibold text-slate-900">Rensning av felimporterade kontokategorier slutförd</div>
          <p class="mt-1 tabular-nums">
            Borttagna huvudkategorier: <strong>${cleanupOnly.deleted_groups}</strong> · Borttagna underkategorier: <strong>${cleanupOnly.deleted_categories}</strong>
            ${cleanupOnly.skipped_in_use?.length ? ` · Hoppade över (används av transaktion/budget): ${esc(cleanupOnly.skipped_in_use.join(', '))}` : ''}
          </p>
          ${
            cleanupOnly.deleted_group_names?.length || cleanupOnly.deleted_category_names?.length
              ? `<p class="mt-1 text-slate-500">Rensat: ${esc([...(cleanupOnly.deleted_group_names || []), ...(cleanupOnly.deleted_category_names || [])].join(', '))}</p>`
              : '<p class="mt-1 text-slate-500">Inga oanvända kontonamn hittades i kategoriregistret.</p>'
          }
        </div>
      `
      : '';

    const batchRows =
      state.seedBatches.length === 0
        ? `<tr><td colspan="5" class="px-4 py-6 text-center text-xs text-slate-400">Ingen Excel Seed-import har körts ännu.</td></tr>`
        : state.seedBatches
            .map(
              (b) => `
              <tr class="border-t border-slate-100">
                <td class="px-4 py-2.5 text-xs tabular-nums text-slate-500">#${b.id}</td>
                <td class="px-4 py-2.5 text-sm font-medium text-slate-900">${esc(b.original_filename)}</td>
                <td class="px-4 py-2.5">
                  <span class="rounded-full px-2 py-0.5 text-[11px] font-medium border ${
                    b.status === 'COMMITTED'
                      ? 'bg-emerald-50 text-emerald-700 border-emerald-200'
                      : 'bg-rose-50 text-rose-700 border-rose-200'
                  }">${esc(b.status)}</span>
                </td>
                <td class="px-4 py-2.5 text-right text-xs tabular-nums text-slate-700">${b.total_rows}</td>
                <td class="px-4 py-2.5 text-right text-xs tabular-nums text-slate-500">${esc(String(b.created_at).slice(0, 16))}</td>
              </tr>`
            )
            .join('');

    return `
      <div class="space-y-5">
        <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-teal-200 bg-teal-50/60 px-4 py-3 text-xs text-teal-950">
          <div class="min-w-0 flex-1">
            <strong>Dataminimering &amp; exakt kolumnläsning:</strong> Uppladdade Excel-filer parsas via exakt kolumnbokstav (<code>ZipArchive</code> + <code>SimpleXML</code>) och <strong>raderas omedelbart</strong> efter slutförd/avbruten import. Inga konton (kolumn A–C) eller transaktioner importeras.
          </div>
          <div class="flex flex-wrap items-center gap-2 shrink-0">
            <button type="button" id="cleanup-misimported-btn" class="rounded-lg border border-amber-300 bg-amber-50 px-3 py-1.5 text-xs font-semibold text-amber-900 hover:bg-amber-100">
              Rensa oanvända felimporterade kategorier
            </button>
            <button type="button" id="reset-seed-data-btn" class="rounded-lg border border-rose-700 bg-rose-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-rose-700">
              Rensa kategorier, regler &amp; budgetar
            </button>
          </div>
        </div>

        ${resetBanner}
        ${cleanupBanner}
        ${receiptHtml}

        <div class="grid grid-cols-1 gap-5 lg:grid-cols-2">
          <!-- Kort 1: Regler & Kategorier -->
          <form id="excel-seed-rules-form" class="rounded-xl border border-slate-200 bg-white p-5 space-y-4">
            <div>
              <span class="inline-flex rounded bg-slate-100 px-2 py-0.5 text-[11px] font-semibold text-slate-700">Steg 1 · Fliken "Hjälp data" (kolumn E/F &amp; H/I)</span>
              <h3 class="mt-2 text-base font-semibold text-slate-900">13 huvudkategorier, 43 underkategorier &amp; 232 regler</h3>
              <p class="mt-1 text-xs text-slate-500">Ladda upp <code>Ekonomiuppföljning v4.xlsm</code>. Kolumn A–C (konton) ignoreras helt; E=Underkategori, F=Huvudkategori, H=Innehåller, I=Kategori. <em>Ellevio</em> och <em>Fortum</em> flaggas automatiskt med <code>always_review = 1</code>.</p>
            </div>
            <input type="hidden" name="mode" value="RULES">
            <label class="inline-flex items-center gap-2 text-xs text-slate-600">
              <input type="checkbox" name="cleanup_misimported" value="1" checked class="rounded border-slate-300 text-teal-700">
              Rensa oanvända felimporterade kontokategorier automatiskt före import
            </label>
            <input type="file" name="file" accept=".xlsx,.xlsm" required class="block w-full rounded-lg border border-dashed border-slate-300 bg-slate-50 p-3 text-xs text-slate-700 file:mr-3 file:rounded-md file:border-0 file:bg-teal-700 file:px-3 file:py-1.5 file:text-xs file:font-semibold file:text-white hover:file:bg-teal-800">
            <button type="submit" class="w-full rounded-lg bg-teal-700 px-4 py-2 text-xs font-semibold text-white hover:bg-teal-800">
              Importera kategorier &amp; regler
            </button>
          </form>

          <!-- Kort 2: Budgetar 2026 -->
          <form id="excel-seed-budget-form" class="rounded-xl border border-slate-200 bg-white p-5 space-y-4">
            <div>
              <span class="inline-flex rounded bg-slate-100 px-2 py-0.5 text-[11px] font-semibold text-slate-700">Steg 2 · "Budget utgifter", "Budget inkomster" &amp; "Budget Diagram"</span>
              <h3 class="mt-2 text-base font-semibold text-slate-900">Månadsbudget (årsbudget Jan–Dec)</h3>
              <p class="mt-1 text-xs text-slate-500">Ladda upp <code>Budgetuträkning 2026 ny.xlsx</code>. Hämtar samtliga utgifts- och sparkategorier från <em>Budget utgifter</em> (inkl. 0-kr-rader), detaljerade löner/intäkter från <em>Budget inkomster</em> samt huvudkategorier från <em>Budget Diagram</em> (fliken <em>Inmatning budget</em> ignoreras).</p>
            </div>
            <input type="hidden" name="mode" value="BUDGET">
            <input type="file" name="file" accept=".xlsx,.xlsm" required class="block w-full rounded-lg border border-dashed border-slate-300 bg-slate-50 p-3 text-xs text-slate-700 file:mr-3 file:rounded-md file:border-0 file:bg-teal-700 file:px-3 file:py-1.5 file:text-xs file:font-semibold file:text-white hover:file:bg-teal-800">
            <button type="submit" class="w-full rounded-lg bg-teal-700 px-4 py-2 text-xs font-semibold text-white hover:bg-teal-800">
              Importera månadsbudget
            </button>
          </form>
        </div>

        <section class="rounded-xl border border-slate-200 bg-white overflow-hidden">
          <div class="border-b border-slate-200 px-5 py-3">
            <h3 class="text-sm font-semibold text-slate-800">Historik: Excel Seed-importer</h3>
          </div>
          <div class="overflow-x-auto">
            <table class="w-full border-collapse text-left">
              <thead>
                <tr class="bg-slate-50 text-[11px] font-medium uppercase tracking-wider text-slate-500">
                  <th class="px-4 py-2">Batch</th>
                  <th class="px-4 py-2">Filnamn</th>
                  <th class="px-4 py-2">Status</th>
                  <th class="px-4 py-2 text-right">Poster</th>
                  <th class="px-4 py-2 text-right">Tidpunkt</th>
                </tr>
              </thead>
              <tbody>${batchRows}</tbody>
            </table>
          </div>
        </section>
      </div>
    `;
  }

  function renderMembersTab(admin) {
    const members = state.membersData?.members || [];
    const invitations = state.membersData?.invitations || [];

    const memberRows = members
      .map(
        (m) => `
        <tr class="border-t border-slate-100">
          <td class="px-4 py-3 text-sm font-medium text-slate-900">${esc(m.display_name || '—')}</td>
          <td class="px-4 py-3 text-sm text-slate-600">${esc(m.email)}</td>
          <td class="px-4 py-3">
            <span class="inline-flex rounded-md border px-2 py-0.5 text-xs font-medium ${
              m.role === 'FAMILY_ADMIN'
                ? 'bg-teal-50 text-teal-800 border-teal-200'
                : 'bg-slate-100 text-slate-700 border-slate-200'
            }">${m.role === 'FAMILY_ADMIN' ? 'Familjeadmin' : 'Familjemedlem'}</span>
          </td>
          <td class="px-4 py-3 text-right text-xs tabular-nums text-slate-500">${esc(String(m.last_login_at || 'Aldrig').slice(0, 16))}</td>
        </tr>`
      )
      .join('');

    const inviteSection = admin
      ? `
        <section class="rounded-xl border border-slate-200 bg-white p-5">
          <h3 class="text-base font-semibold text-slate-900">Bjud in familjemedlem</h3>
          <p class="mt-1 text-xs text-slate-500">Skickar en engångsinbjudan via e-post (giltig i 72 timmar) till din familj.</p>
          <form id="family-invite-form" class="mt-4 flex flex-wrap gap-2.5">
            <input type="email" name="email" required placeholder="namn@exempel.se" class="flex-1 min-w-[220px] rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm focus:border-teal-600 focus:outline-none">
            <select name="role" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm focus:border-teal-600 focus:outline-none">
              <option value="FAMILY_MEMBER" selected>Familjemedlem</option>
              <option value="FAMILY_ADMIN">Familjeadministratör</option>
            </select>
            <button type="submit" class="rounded-lg bg-teal-700 px-4 py-2 text-sm font-semibold text-white hover:bg-teal-800">Skicka inbjudan</button>
          </form>
        </section>

        <section class="rounded-xl border border-slate-200 bg-white overflow-hidden">
          <div class="border-b border-slate-200 px-5 py-3">
            <h3 class="text-sm font-semibold text-slate-800">Skickade inbjudningar</h3>
          </div>
          <div class="overflow-x-auto">
            <table class="w-full border-collapse text-left">
              <thead>
                <tr class="bg-slate-50 text-[11px] font-medium uppercase tracking-wider text-slate-500">
                  <th class="px-4 py-2">E-post</th>
                  <th class="px-4 py-2">Roll</th>
                  <th class="px-4 py-2">Status</th>
                  <th class="px-4 py-2 text-right">Giltig t.o.m.</th>
                  <th class="px-4 py-2 text-right">Åtgärd</th>
                </tr>
              </thead>
              <tbody>
                ${
                  invitations.length === 0
                    ? '<tr><td colspan="5" class="px-4 py-6 text-center text-xs text-slate-400">Inga inbjudningar skickade.</td></tr>'
                    : invitations
                        .map(
                          (inv) => `
                      <tr class="border-t border-slate-100">
                        <td class="px-4 py-2.5 text-sm text-slate-800">${esc(inv.email)}</td>
                        <td class="px-4 py-2.5 text-xs text-slate-600">${inv.role === 'FAMILY_ADMIN' ? 'Familjeadmin' : 'Familjemedlem'}</td>
                        <td class="px-4 py-2.5 text-xs font-medium text-slate-700">${esc(inv.status)}</td>
                        <td class="px-4 py-2.5 text-right text-xs tabular-nums text-slate-500">${esc(String(inv.expires_at).slice(0, 16))}</td>
                        <td class="px-4 py-2.5 text-right">
                          ${
                            inv.status === 'PENDING'
                              ? `<button type="button" data-revoke-family-invite="${inv.id}" class="rounded border border-rose-200 bg-rose-50 px-2 py-0.5 text-xs font-medium text-rose-700 hover:bg-rose-100">Återkalla</button>`
                              : '<span class="text-xs text-slate-400">—</span>'
                          }
                        </td>
                      </tr>`
                        )
                        .join('')
                }
              </tbody>
            </table>
          </div>
        </section>
      `
      : '';

    return `
      <div class="space-y-5">
        <section class="rounded-xl border border-slate-200 bg-white overflow-hidden">
          <div class="border-b border-slate-200 px-5 py-3">
            <h3 class="text-sm font-semibold text-slate-800">Familjemedlemmar (${members.length} st)</h3>
          </div>
          <div class="overflow-x-auto">
            <table class="w-full border-collapse text-left">
              <thead>
                <tr class="bg-slate-50 text-[11px] font-medium uppercase tracking-wider text-slate-500">
                  <th class="px-4 py-2">Namn</th>
                  <th class="px-4 py-2">E-post</th>
                  <th class="px-4 py-2">Roll</th>
                  <th class="px-4 py-2 text-right">Senaste inloggning</th>
                </tr>
              </thead>
              <tbody>${memberRows}</tbody>
            </table>
          </div>
        </section>
        ${inviteSection}
      </div>
    `;
  }

  function renderSessionTab(user) {
    return `
      <section class="rounded-xl border border-slate-200 bg-white p-6 max-w-2xl">
        <h2 class="text-base font-semibold text-slate-900">Säkerhet &amp; inaktivitetstimeout</h2>
        <p class="mt-1 text-sm text-slate-500">Välj hur länge din inloggning hålls aktiv utan aktivitet (15–480 minuter).</p>
        <form id="admin-timeout-form" class="mt-4 flex flex-wrap items-end gap-3">
          <div>
            <label for="admin-timeout-select" class="block text-xs font-medium uppercase tracking-wider text-slate-500">Sessionstimeout</label>
            <select id="admin-timeout-select" name="idle_timeout_minutes" class="mt-1.5 rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm tabular-nums text-slate-900 focus:border-teal-600 focus:outline-none">
              ${[15, 30, 60, 120, 240, 480]
                .map(
                  (m) =>
                    `<option value="${m}" ${user.idle_timeout_minutes === m ? 'selected' : ''}>${m} minuter${m === 120 ? ' (standard)' : ''}</option>`
                )
                .join('')}
            </select>
          </div>
          <button type="submit" class="rounded-lg bg-teal-700 px-4 py-2 text-sm font-medium text-white hover:bg-teal-800">
            Spara timeout
          </button>
        </form>
      </section>
    `;
  }

  function renderAccountModal() {
    if (!state.accountModal) return '';
    const isEdit = state.accountModal.mode === 'edit';
    const acc = state.accountModal.account || {};
    const admin = isFamilyAdmin();
    const selfId = Number(currentUser()?.id || 0);
    const catMeta = admin ? ACCOUNT_CLASS_META : ACCOUNT_CLASS_META.filter((c) => c.code === 'PENSION');
    const selectedCat = acc.account_category || (admin ? 'LIQUID_BANK' : 'PENSION');
    const familyMembers = state.accountFamilyMembers.length > 0
      ? state.accountFamilyMembers
      : [{ user_id: selfId, display_name: currentUser()?.display_name || currentUser()?.email || 'Jag' }];
    const selectedOwner = Number(acc.owner_user_id || selfId);

    return `
      <div id="account-modal-overlay" class="fixed inset-0 z-40 flex items-center justify-center drawer-backdrop p-4">
        <div class="w-full max-w-lg rounded-xl border border-slate-200 bg-white p-6 shadow-xl">
          <div class="flex items-center justify-between">
            <h3 class="text-base font-semibold text-slate-900">${isEdit ? 'Redigera konto' : 'Lägg till konto'}</h3>
            <button type="button" data-close-modals class="rounded p-1 text-slate-400 hover:bg-slate-100 hover:text-slate-700">✕</button>
          </div>
          <form id="account-form" class="mt-4 space-y-3.5">
            <input type="hidden" name="id" value="${acc.id || ''}">
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
              <div>
                <label class="block text-xs font-medium text-slate-600">Kontoklass</label>
                <select name="account_category" id="account-form-category" required class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm">
                  ${catMeta.map(
                    (c) => `<option value="${c.code}" ${selectedCat === c.code ? 'selected' : ''}>${esc(c.label)}</option>`
                  ).join('')}
                </select>
              </div>
              <div>
                <label class="block text-xs font-medium text-slate-600">Bank / Institut</label>
                <input type="text" name="institution" required value="${esc(acc.institution || '')}" placeholder="t.ex. Skandiabanken, Avanza" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
              </div>
            </div>

            <div id="account-form-owner-wrap" class="${selectedCat === 'PENSION' ? '' : 'hidden'} rounded-lg border border-amber-200 bg-amber-50/70 p-3 space-y-1.5">
              <label class="block text-xs font-semibold text-amber-950">Ägare av pensionskonto (obligatoriskt) *</label>
              ${admin && !isEdit ? `
                <select name="owner_user_id" class="w-full rounded-lg border border-amber-300 bg-white px-3 py-1.5 text-sm">
                  ${familyMembers.map((m) => {
                    const uid = Number(m.user_id || m.id);
                    return `<option value="${uid}" ${selectedOwner === uid ? 'selected' : ''}>${esc(m.display_name || m.email)}${uid === selfId ? ' (jag)' : ''}</option>`;
                  }).join('')}
                </select>
                <p class="text-[11px] text-amber-900">Varning: Pensionskonton är strikt privata för vald ägare tills ägaren själv ger läsfullmakt under <em>/pension</em>.</p>
              ` : `
                <input type="hidden" name="owner_user_id" value="${selectedOwner}">
                <p class="text-xs text-amber-900">Ägare: <strong>${esc(acc.owner_name || currentUser()?.display_name || 'Jag')}</strong> (strikt privat tills fullmakt ges).</p>
              `}
            </div>

            <div>
              <label class="block text-xs font-medium text-slate-600">Visningsnamn</label>
              <input type="text" name="display_name" required value="${esc(acc.display_name || '')}" placeholder="t.ex. Allkonto, Bolån Hus" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
            </div>

            <div>
              <label class="block text-xs font-medium text-slate-600">Kontonummer / Kortnr / Lånenummer (krypteras med AES-256-GCM)</label>
              <input type="text" name="account_number" autocomplete="off" placeholder="${
                isEdit && acc.has_account_number
                  ? `Krypterat (${acc.account_number_masked || '****'}) — lämna tomt för att behålla`
                  : 't.ex. 9159-123.456-4 (valfritt)'
              }" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm tabular-nums">
            </div>

            <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
              <div>
                <label class="block text-xs font-medium text-slate-600">Ingående saldo (kr)</label>
                <input type="text" inputmode="decimal" name="opening_balance_sek" value="${esc(acc.opening_balance_sek ?? '0.00')}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-right text-sm tabular-nums">
              </div>
              <div>
                <label class="block text-xs font-medium text-slate-600">Ingående datum</label>
                <input type="date" name="opening_balance_date" value="${esc(acc.opening_balance_date || '')}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm tabular-nums">
              </div>
              <div>
                <label class="block text-xs font-medium text-slate-600">Ränta (%)</label>
                <input type="text" inputmode="decimal" name="interest_rate_pct" value="${esc(acc.interest_rate_pct ?? '')}" placeholder="t.ex. 3,45" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-right text-sm tabular-nums">
              </div>
            </div>

            <div class="flex flex-wrap items-center gap-5 pt-1">
              <label class="inline-flex items-center gap-2 text-xs text-slate-700">
                <input type="checkbox" name="include_in_net_worth" ${acc.include_in_net_worth !== false ? 'checked' : ''} class="rounded border-slate-300 text-teal-700 focus:ring-teal-600">
                Inkludera i nettoförmögenhet
              </label>
              ${
                isEdit
                  ? `
                <label class="inline-flex items-center gap-2 text-xs text-slate-700">
                  <input type="checkbox" name="is_active" ${acc.is_active !== false ? 'checked' : ''} class="rounded border-slate-300 text-teal-700 focus:ring-teal-600">
                  Aktivt konto (avmarkera för arkivering)
                </label>`
                  : ''
              }
            </div>

            <div class="flex justify-end gap-2 pt-3 border-t border-slate-100">
              <button type="button" data-close-modals class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50">Avbryt</button>
              <button type="submit" class="rounded-lg bg-teal-700 px-4 py-2 text-xs font-semibold text-white hover:bg-teal-800">
                ${isEdit ? 'Spara ändringar' : 'Skapa konto'}
              </button>
            </div>
          </form>
        </div>
      </div>
    `;
  }

  function renderSnapshotModal(admin) {
    if (!state.snapshotModal) return '';
    const sm = state.snapshotModal;
    const acc = sm.data?.account;
    const snapshots = sm.data?.snapshots || [];
    const checkpoints = sm.data?.checkpoints || [];
    const canManageAcc = Boolean(acc) && (acc.account_category === 'PENSION' ? Boolean(acc.is_owner) : Boolean(admin));
    const trashSvg = '<svg class="h-3.5 w-3.5" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M8.75 1A2.75 2.75 0 006 3.75v.443c-.795.077-1.584.176-2.365.298a.75.75 0 10.23 1.482l.149-.022.841 10.518A2.75 2.75 0 007.596 19h4.807a2.75 2.75 0 002.742-2.53l.841-10.52.149.023a.75.75 0 00.23-1.482A41.03 41.03 0 0014 4.193V3.75A2.75 2.75 0 0011.25 1h-2.5zM10 4c.84 0 1.673.025 2.5.075V3.75c0-.69-.56-1.25-1.25-1.25h-2.5c-.69 0-1.25.56-1.25 1.25v.325C8.327 4.025 9.16 4 10 4zM8.58 7.72a.75.75 0 00-1.5.06l.3 7.5a.75.75 0 101.5-.06l-.3-7.5zm4.34.06a.75.75 0 10-1.5-.06l-.3 7.5a.75.75 0 101.5.06l.3-7.5z" clip-rule="evenodd"/></svg>';

    return `
      <div id="snapshot-modal-overlay" class="fixed inset-0 z-40 flex items-center justify-center drawer-backdrop p-4">
        <div class="w-full max-w-2xl max-h-[85vh] overflow-y-auto rounded-xl border border-slate-200 bg-white p-4 sm:p-6 shadow-xl">
          <div class="flex items-center justify-between gap-3">
            <div class="min-w-0">
              <h3 class="text-base font-semibold text-slate-900">Saldosnapshots &amp; Avstämning</h3>
              <p class="text-xs text-slate-500 break-words">${acc ? `${esc(acc.display_name)} (${esc(acc.institution)}) · Aktuellt: <span class="tabular-nums font-medium text-slate-700">${formatKr(acc.current_balance_sek, 2)}</span>` : 'Laddar…'}</p>
            </div>
            <button type="button" data-close-modals class="shrink-0 rounded p-1 text-slate-400 hover:bg-slate-100 hover:text-slate-700" aria-label="Stäng">✕</button>
          </div>

          ${
            canManageAcc
              ? `
            <form id="snapshot-form" class="mt-4 rounded-lg border border-slate-200 bg-slate-50 p-4 space-y-3">
              <input type="hidden" name="account_id" value="${acc.id}">
              <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                <div>
                  <label class="block text-xs font-medium text-slate-600">Typ</label>
                  <select name="type" class="mt-1 w-full rounded-md border border-slate-300 bg-white px-2.5 py-1.5 text-xs">
                    <option value="SNAPSHOT" ${sm.defaultType !== 'CHECKPOINT' ? 'selected' : ''}>Saldosnapshot</option>
                    <option value="CHECKPOINT" ${sm.defaultType === 'CHECKPOINT' ? 'selected' : ''}>Avstämningskontrollpunkt</option>
                  </select>
                </div>
                <div>
                  <label class="block text-xs font-medium text-slate-600">Datum</label>
                  <input type="date" name="date" required value="${new Date().toISOString().slice(0, 10)}" class="mt-1 w-full rounded-md border border-slate-300 bg-white px-2.5 py-1.5 text-xs tabular-nums">
                </div>
                <div>
                  <label class="block text-xs font-medium text-slate-600">Faktiskt saldo (kr)</label>
                  <input type="text" inputmode="decimal" name="balance_sek" required placeholder="t.ex. 45 200,00" class="mt-1 w-full rounded-md border border-slate-300 bg-white px-2.5 py-1.5 text-right text-xs tabular-nums">
                </div>
              </div>
              <div class="flex flex-col sm:flex-row gap-2">
                <input type="text" name="note" placeholder="Anteckning (t.ex. Månadsslut december)" class="flex-1 min-w-0 rounded-md border border-slate-300 bg-white px-2.5 py-1.5 text-xs">
                <button type="submit" class="shrink-0 rounded-md bg-teal-700 px-3.5 py-1.5 text-xs font-semibold text-white hover:bg-teal-800">Registrera</button>
              </div>
            </form>`
              : ''
          }

          <div class="mt-5 grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div class="min-w-0">
              <div class="flex items-center justify-between mb-2">
                <h4 class="text-xs font-semibold uppercase tracking-wider text-slate-500">Senaste saldosnapshots</h4>
                <span class="text-[11px] text-slate-400 tabular-nums">${Math.min(snapshots.length, 50)}${snapshots.length > 50 ? '+' : ''} st</span>
              </div>
              <div class="rounded-lg border border-slate-200 divide-y divide-slate-100 max-h-72 overflow-y-auto">
                ${
                  snapshots.length === 0
                    ? '<div class="p-3 text-xs text-slate-400">Inga snapshots registrerade.</div>'
                    : snapshots
                        .slice(0, 50)
                        .map(
                          (s) => `
                        <div class="flex items-center justify-between gap-2 px-3 py-2 text-xs">
                          <div class="min-w-0 flex-1">
                            <div class="font-medium tabular-nums text-slate-800">${esc(s.snapshot_date)}</div>
                            ${s.note ? `<div class="text-[11px] text-slate-400 break-words">${esc(s.note)}</div>` : ''}
                          </div>
                          <div class="flex items-center gap-1.5 shrink-0">
                            <div class="font-semibold tabular-nums text-slate-900 whitespace-nowrap">${formatKr(s.balance_sek, 2)}</div>
                            ${
                              canManageAcc
                                ? `<button
                                    type="button"
                                    data-delete-snapshot-type="snapshot"
                                    data-delete-snapshot-id="${s.id}"
                                    data-delete-snapshot-account="${acc.id}"
                                    data-delete-snapshot-date="${esc(s.snapshot_date)}"
                                    data-delete-snapshot-amount="${esc(formatKr(s.balance_sek, 2))}"
                                    title="Ta bort"
                                    aria-label="Ta bort saldosnapshot ${esc(s.snapshot_date)}"
                                    class="inline-flex h-7 w-7 items-center justify-center rounded-md text-slate-400 hover:bg-rose-50 hover:text-rose-600 transition-colors"
                                  >${trashSvg}</button>`
                                : ''
                            }
                          </div>
                        </div>`
                        )
                        .join('')
                }
              </div>
            </div>

            <div class="min-w-0">
              <div class="flex items-center justify-between mb-2">
                <h4 class="text-xs font-semibold uppercase tracking-wider text-slate-500">Avstämningspunkter</h4>
                <span class="text-[11px] text-slate-400 tabular-nums">${Math.min(checkpoints.length, 50)}${checkpoints.length > 50 ? '+' : ''} st</span>
              </div>
              <div class="rounded-lg border border-slate-200 divide-y divide-slate-100 max-h-72 overflow-y-auto">
                ${
                  checkpoints.length === 0
                    ? '<div class="p-3 text-xs text-slate-400">Inga kontrollpunkter ännu.</div>'
                    : checkpoints
                        .slice(0, 50)
                        .map(
                          (cp) => `
                        <div class="flex items-center justify-between gap-2 px-3 py-2 text-xs">
                          <div class="min-w-0 flex-1">
                            <div class="font-medium tabular-nums text-slate-800">${esc(cp.checkpoint_date)}</div>
                            <div class="text-[11px] ${cp.status === 'MATCHED' ? 'text-emerald-700' : 'text-amber-700'} break-words">
                              ${cp.status === 'MATCHED' ? '✓ Stämmer' : `Diff: ${formatKr(cp.difference_sek, 2)}`}
                            </div>
                          </div>
                          <div class="flex items-center gap-1.5 shrink-0">
                            <div class="font-semibold tabular-nums text-slate-900 whitespace-nowrap">${formatKr(cp.actual_balance_sek, 2)}</div>
                            ${
                              canManageAcc
                                ? `<button
                                    type="button"
                                    data-delete-snapshot-type="checkpoint"
                                    data-delete-snapshot-id="${cp.id}"
                                    data-delete-snapshot-account="${acc.id}"
                                    data-delete-snapshot-date="${esc(cp.checkpoint_date)}"
                                    data-delete-snapshot-amount="${esc(formatKr(cp.actual_balance_sek, 2))}"
                                    title="Ta bort"
                                    aria-label="Ta bort avstämningspunkt ${esc(cp.checkpoint_date)}"
                                    class="inline-flex h-7 w-7 items-center justify-center rounded-md text-slate-400 hover:bg-rose-50 hover:text-rose-600 transition-colors"
                                  >${trashSvg}</button>`
                                : ''
                            }
                          </div>
                        </div>`
                        )
                        .join('')
                }
              </div>
            </div>
          </div>
        </div>
      </div>
    `;
  }

  function renderCategoryModal() {
    if (!state.categoryModal) return '';
    const cm = state.categoryModal;
    const isGroup = cm.type === 'group';
    const isEdit = cm.mode === 'edit';
    const item = cm.item || {};

    return `
      <div id="category-modal-overlay" class="fixed inset-0 z-40 flex items-center justify-center drawer-backdrop p-4">
        <div class="w-full max-w-md rounded-xl border border-slate-200 bg-white p-6 shadow-xl">
          <div class="flex items-center justify-between">
            <h3 class="text-base font-semibold text-slate-900">
              ${isEdit ? 'Redigera' : 'Ny'} ${isGroup ? 'huvudkategori' : 'underkategori'}
            </h3>
            <button type="button" data-close-modals class="rounded p-1 text-slate-400 hover:bg-slate-100 hover:text-slate-700">✕</button>
          </div>
          <form id="category-form" class="mt-4 space-y-3.5">
            <input type="hidden" name="entity" value="${cm.type}">
            <input type="hidden" name="mode" value="${cm.mode}">
            <input type="hidden" name="id" value="${item.id || ''}">

            ${
              !isGroup
                ? `
              <div>
                <label class="block text-xs font-medium text-slate-600">Huvudkategori</label>
                <select name="category_group_id" required class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm">
                  ${state.categoriesTree
                    .map(
                      (g) =>
                        `<option value="${g.id}" ${(item.category_group_id || cm.groupId) === g.id ? 'selected' : ''}>${esc(g.name)}</option>`
                    )
                    .join('')}
                </select>
              </div>`
                : ''
            }

            <div>
              <label class="block text-xs font-medium text-slate-600">Namn</label>
              <input type="text" name="name" required value="${esc(item.name || '')}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
            </div>

            ${
              isGroup
                ? `
              <div class="grid grid-cols-2 gap-3">
                <div>
                  <label class="block text-xs font-medium text-slate-600">Flödestyp</label>
                  <select name="flow_type" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm">
                    ${Object.entries(FLOW_META)
                      .map(([code, m]) => `<option value="${code}" ${(item.flow_type || 'EXPENSE') === code ? 'selected' : ''}>${esc(m.label)}</option>`)
                      .join('')}
                  </select>
                </div>
                <div>
                  <label class="block text-xs font-medium text-slate-600">Färg</label>
                  <select name="color_hex" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm">
                    ${['#0F766E', '#2563EB', '#D97706', '#7C3AED', '#059669', '#475569', '#E11D48']
                      .map((hex) => `<option value="${hex}" ${(item.color_hex || '#0F766E') === hex ? 'selected' : ''}>${hex}</option>`)
                      .join('')}
                  </select>
                </div>
              </div>`
                : ''
            }

            ${
              isEdit
                ? `
              <label class="inline-flex items-center gap-2 text-xs text-slate-700">
                <input type="checkbox" name="is_active" ${item.is_active !== false ? 'checked' : ''} class="rounded border-slate-300 text-teal-700">
                Aktiv (avmarkera för inaktivering)
              </label>`
                : ''
            }

            <div class="flex justify-end gap-2 pt-3 border-t border-slate-100">
              <button type="button" data-close-modals class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50">Avbryt</button>
              <button type="submit" class="rounded-lg bg-teal-700 px-4 py-2 text-xs font-semibold text-white hover:bg-teal-800">Spara</button>
            </div>
          </form>
        </div>
      </div>
    `;
  }

  function renderCategoryConfirmModal() {
    const m = state.categoryConfirmModal;
    if (!m) return '';

    const hasExistingCats = state.categoriesTree.length > 0;
    let title = 'Bekräfta åtgärd';
    let bodyHtml = '';
    let confirmLabel = 'Bekräfta';
    let confirmCls = 'bg-teal-700 hover:bg-teal-800 text-white';

    if (m.kind === 'seed_template') {
      title = 'Ladda svensk standardmall (13 / 43)';
      confirmLabel = 'Ja, ladda standardmallen';
      bodyHtml = `
        <p class="text-xs leading-relaxed text-slate-600">
          Detta lägger till upp till <strong>13 huvudkategorier och 43 underkategorier</strong> enligt Min Ekonomis svenska standardmall. Befintliga kategorier med samma namn lämnas orörda.
        </p>
        ${
          hasExistingCats
            ? `<div class="mt-3 rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900">
                <strong>Obs!</strong> Familjen har redan ${state.categoriesTree.length} huvudkategorier. Standardmallen lägger till eventuella saknade standardkategorier ovanpå ditt befintliga kategoriträd.
              </div>`
            : ''
        }
      `;
    } else if (m.kind === 'rollback_standard_template') {
      title = 'Rulla tillbaka svensk standardmall';
      confirmLabel = 'Ja, rulla tillbaka oanvända';
      confirmCls = 'bg-rose-600 hover:bg-rose-700 text-white';
      bodyHtml = `
        <p class="text-xs leading-relaxed text-slate-600">
          Detta raderar oanvända underkategorier och tomma huvudkategorier som tillhör den svenska standardmallen (13 / 43).
        </p>
        <div class="mt-3 rounded-lg border border-teal-200 bg-teal-50/70 p-3 text-xs text-teal-900">
          Kategorier som har bokförda transaktioner, splittar, regler eller aktiva budgetbelopp <strong>behålls helt orörda</strong>.
        </div>
      `;
    } else if (m.kind === 'delete_category') {
      title = 'Radera underkategori permanent';
      confirmLabel = 'Radera permanent';
      confirmCls = 'bg-rose-600 hover:bg-rose-700 text-white';
      bodyHtml = `
        <p class="text-xs leading-relaxed text-slate-600">
          Vill du permanent radera underkategorin <strong>${esc(m.name || '')}</strong>? Eventuella <code>0,00 kr</code>-budgetrader och AI-förslag för kategorin tas också bort. Åtgärden kan inte ångras.
        </p>
      `;
    } else if (m.kind === 'delete_group') {
      title = 'Radera huvudkategori permanent';
      confirmLabel = 'Radera permanent';
      confirmCls = 'bg-rose-600 hover:bg-rose-700 text-white';
      bodyHtml = `
        <p class="text-xs leading-relaxed text-slate-600">
          Vill du permanent radera den tomma huvudkategorin <strong>${esc(m.name || '')}</strong>? Åtgärden kan inte ångras.
        </p>
      `;
    }

    return `
      <div id="category-confirm-modal-overlay" class="fixed inset-0 z-40 flex items-center justify-center drawer-backdrop p-4">
        <div class="w-full max-w-md rounded-xl border border-slate-200 bg-white p-6 shadow-xl">
          <div class="flex items-center justify-between">
            <h3 class="text-base font-semibold text-slate-900">${esc(title)}</h3>
            <button type="button" data-close-modals class="rounded p-1 text-slate-400 hover:bg-slate-100 hover:text-slate-700">✕</button>
          </div>
          <div class="mt-3">${bodyHtml}</div>
          <div class="mt-5 flex justify-end gap-2 border-t border-slate-100 pt-3">
            <button type="button" data-close-modals class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50">Avbryt</button>
            <button type="button" id="confirm-category-action-btn" class="rounded-lg px-4 py-2 text-xs font-semibold ${confirmCls}">${esc(confirmLabel)}</button>
          </div>
        </div>
      </div>
    `;
  }

  function bindEvents(container) {
    container.querySelectorAll('[data-admin-tab]').forEach((btn) => {
      btn.addEventListener('click', () => {
        state.activeTab = btn.getAttribute('data-admin-tab');
        loadTabData(container);
      });
    });

    container.querySelectorAll('[data-close-modals]').forEach((btn) => {
      btn.addEventListener('click', () => {
        state.accountModal = null;
        state.snapshotModal = null;
        state.categoryModal = null;
        state.categoryConfirmModal = null;
        render(container);
      });
    });

    // Konton
    container.querySelector('#sync-bank-balances-btn')?.addEventListener('click', async () => {
      if (state.syncingBankBalances) return;
      state.syncingBankBalances = true;
      render(container);
      try {
        const res = await window.MinEkonomiApp.apiFetch('/api/accounts/sync-balances-from-transactions.php', {
          method: 'POST',
          body: {},
        });
        const d = res?.data || {};
        const upserted = Number(d.balance_snapshots_upserted || 0);
        const acctCount = Array.isArray(d.updated_account_balances) ? d.updated_account_balances.length : 0;
        const msg = upserted > 0
          ? `Saldon synkade: ${upserted} snapshot${upserted === 1 ? '' : 's'} på ${acctCount} konto${acctCount === 1 ? '' : 'n'}.`
          : 'Alla kontosaldon från importerade transaktioner var redan uppdaterade.';
        window.MinEkonomiApp.toast(msg, 'success');
        await loadTabData(container);
      } catch (err) {
        window.MinEkonomiApp.toast(err.message || 'Kunde inte synka saldon från transaktioner.', 'error');
      } finally {
        state.syncingBankBalances = false;
        render(container);
      }
    });

    container.querySelector('#new-account-btn')?.addEventListener('click', () => {
      state.accountModal = { mode: 'create', account: null };
      render(container);
    });

    container.querySelectorAll('[data-edit-account]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const id = Number.parseInt(btn.getAttribute('data-edit-account') || '0', 10);
        const acc = state.accounts.find((a) => a.id === id);
        if (acc) {
          state.accountModal = { mode: 'edit', account: acc };
          render(container);
        }
      });
    });

    container.querySelectorAll('[data-delete-account]').forEach((btn) => {
      btn.addEventListener('click', async () => {
        const id = Number.parseInt(btn.getAttribute('data-delete-account') || '0', 10);
        const name = btn.getAttribute('data-delete-account-name') || 'kontot';
        if (!id || !window.confirm(`Vill du radera det tomma kontot "${name}" permanent?`)) return;
        try {
          await window.MinEkonomiApp.apiFetch('/api/accounts/index.php', {
            method: 'DELETE',
            body: { id },
          });
          window.MinEkonomiApp.toast(`Kontot "${name}" raderades.`, 'success');
          await loadTabData(container);
        } catch (err) {
          window.MinEkonomiApp.toast(err.message || 'Kunde inte radera kontot.', 'error');
        }
      });
    });

    container.querySelector('#account-form-category')?.addEventListener('change', (e) => {
      const wrap = container.querySelector('#account-form-owner-wrap');
      if (wrap) wrap.classList.toggle('hidden', e.target.value !== 'PENSION');
    });

    container.querySelector('#account-form')?.addEventListener('submit', async (e) => {
      e.preventDefault();
      const fd = new FormData(e.target);
      const isEdit = state.accountModal?.mode === 'edit';
      const cat = String(fd.get('account_category') || '');
      const payload = {
        account_category: cat,
        institution: String(fd.get('institution') || '').trim(),
        display_name: String(fd.get('display_name') || '').trim(),
        account_number: String(fd.get('account_number') || '').trim(),
        opening_balance_sek: String(fd.get('opening_balance_sek') || '0').trim(),
        opening_balance_date: String(fd.get('opening_balance_date') || '').trim() || null,
        interest_rate_pct: String(fd.get('interest_rate_pct') || '').trim() || null,
        include_in_net_worth: e.target.querySelector('input[name="include_in_net_worth"]').checked,
      };
      if (cat === 'PENSION' && fd.get('owner_user_id')) {
        payload.owner_user_id = Number.parseInt(String(fd.get('owner_user_id')), 10);
      }
      if (isEdit) {
        payload.id = Number.parseInt(String(fd.get('id') || '0'), 10);
        payload.is_active = e.target.querySelector('input[name="is_active"]').checked;
      }

      try {
        const res = await window.MinEkonomiApp.apiFetch('/api/accounts/index.php', {
          method: isEdit ? 'PATCH' : 'POST',
          body: payload,
        });
        state.accountModal = null;
        const privNote = res?.data?.private_to_owner ? ' Kontot är privat för vald ägare tills fullmakt ges.' : '';
        window.MinEkonomiApp.toast((isEdit ? 'Kontot uppdaterades.' : 'Kontot skapades.') + privNote, 'success');
        await loadTabData(container);
      } catch (err) {
        window.MinEkonomiApp.toast(err.message || 'Kunde inte spara konto.', 'error');
      }
    });

    container.querySelector('#scroll-to-reconcile-btn')?.addEventListener('click', () => {
      state.highlightReconcile = true;
      render(container);
      const firstEl = container.querySelector('[data-needs-reconcile="1"]');
      if (firstEl && typeof firstEl.scrollIntoView === 'function') {
        firstEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
      }
    });

    container.querySelectorAll('[data-open-snapshots]').forEach((btn) => {
      btn.addEventListener('click', async () => {
        const accountId = Number.parseInt(btn.getAttribute('data-open-snapshots') || '0', 10);
        const defaultType = btn.getAttribute('data-snapshot-type') === 'CHECKPOINT' ? 'CHECKPOINT' : 'SNAPSHOT';
        state.snapshotModal = { accountId, loading: true, data: null, defaultType };
        render(container);
        try {
          const res = await window.MinEkonomiApp.apiFetch(`/api/accounts/snapshots.php?account_id=${accountId}`);
          state.snapshotModal = { accountId, loading: false, data: res.data, defaultType };
          render(container);
        } catch (err) {
          state.snapshotModal = null;
          window.MinEkonomiApp.toast(err.message || 'Kunde inte hämta kontohistorik.', 'error');
          render(container);
        }
      });
    });

    container.querySelector('#snapshot-form')?.addEventListener('submit', async (e) => {
      e.preventDefault();
      const fd = new FormData(e.target);
      const accountId = Number.parseInt(String(fd.get('account_id') || '0'), 10);
      const currentDefaultType = state.snapshotModal?.defaultType || 'SNAPSHOT';
      try {
        const postRes = await window.MinEkonomiApp.apiFetch('/api/accounts/snapshots.php', {
          method: 'POST',
          body: {
            account_id: accountId,
            type: String(fd.get('type') || 'SNAPSHOT'),
            date: String(fd.get('date') || ''),
            balance_sek: String(fd.get('balance_sek') || '').trim(),
            note: String(fd.get('note') || '').trim(),
          },
        });
        window.MinEkonomiApp.toast(
          postRes?.data?.snapshot?.updated_existing
            ? 'Befintlig saldosnapshot uppdaterad.'
            : 'Saldo/kontrollpunkt registrerad.',
          'success'
        );
        const res = await window.MinEkonomiApp.apiFetch(`/api/accounts/snapshots.php?account_id=${accountId}`);
        state.snapshotModal = { accountId, loading: false, data: res.data, defaultType: currentDefaultType };
        const accRes = await window.MinEkonomiApp.apiFetch('/api/accounts/index.php?include_archived=1');
        state.accounts = accRes.data.accounts || [];
        render(container);
      } catch (err) {
        window.MinEkonomiApp.toast(err.message || 'Kunde inte registrera snapshot.', 'error');
      }
    });

    container.querySelectorAll('[data-delete-snapshot-id]').forEach((btn) => {
      btn.addEventListener('click', async () => {
        const type = btn.getAttribute('data-delete-snapshot-type') === 'checkpoint' ? 'checkpoint' : 'snapshot';
        const recordId = Number.parseInt(btn.getAttribute('data-delete-snapshot-id') || '0', 10);
        const accountId = Number.parseInt(btn.getAttribute('data-delete-snapshot-account') || '0', 10);
        const dateLabel = btn.getAttribute('data-delete-snapshot-date') || '';
        const amountLabel = btn.getAttribute('data-delete-snapshot-amount') || '';
        if (recordId <= 0 || accountId <= 0) return;

        const confirmMsg = type === 'checkpoint'
          ? `Ta bort avstämningspunkt för ${dateLabel} (${amountLabel})?`
          : `Ta bort saldosnapshot för ${dateLabel} (${amountLabel})?`;
        if (!window.confirm(confirmMsg)) return;

        const currentDefaultType = state.snapshotModal?.defaultType || 'SNAPSHOT';
        btn.disabled = true;
        btn.classList.add('opacity-50');
        try {
          const res = await window.MinEkonomiApp.apiFetch('/api/accounts/snapshots.php', {
            method: 'DELETE',
            body: { account_id: accountId, type, id: recordId },
          });
          const updatedAccount = res?.data?.account || null;
          state.snapshotModal = {
            accountId,
            loading: false,
            data: {
              account: updatedAccount,
              snapshots: res?.data?.snapshots || [],
              checkpoints: res?.data?.checkpoints || [],
            },
            defaultType: currentDefaultType,
          };
          if (updatedAccount && Array.isArray(state.accounts)) {
            state.accounts = state.accounts.map((a) => (Number(a.id) === accountId ? updatedAccount : a));
          }
          render(container);
          window.MinEkonomiApp.toast(
            type === 'checkpoint' ? 'Avstämningspunkt borttagen.' : 'Saldosnapshot borttagen.',
            'success'
          );
          try {
            const accRes = await window.MinEkonomiApp.apiFetch('/api/accounts/index.php?include_archived=1');
            state.accounts = accRes.data.accounts || [];
            render(container);
          } catch (_refreshErr) {
            // Ignorera bakgrundsfel; modalen och lokalt uppdaterat konto är redan synkade
          }
        } catch (err) {
          btn.disabled = false;
          btn.classList.remove('opacity-50');
          window.MinEkonomiApp.toast(err.message || 'Kunde inte ta bort posten.', 'error');
        }
      });
    });

    // Kategorier — sortering (endast FAMILY_ADMIN: drag-and-drop & ↑/↓)
    const cloneCategoriesTree = () => state.categoriesTree.map((g) => ({
      ...g,
      categories: (g.categories || []).map((c) => ({ ...c })),
    }));

    const clearCategoryDropHighlights = () => {
      container.querySelectorAll('[data-group-card], [data-cat-row]').forEach((el) => {
        el.classList.remove('ring-2', 'ring-teal-500', 'bg-teal-50/70', 'opacity-50');
      });
    };

    const persistCategoryReorder = async (type, orderedIds, groupId, previousTree) => {
      if (state.categoriesReordering) return;
      state.categoriesReordering = true;
      render(container);

      try {
        const body = { type, ordered_ids: orderedIds };
        if (type === 'categories') body.group_id = groupId;
        const res = await window.MinEkonomiApp.apiFetch('/api/categories/reorder.php', {
          method: 'POST',
          body,
        });
        state.categoriesTree = res?.data?.groups || state.categoriesTree;
        window.MinEkonomiApp.toast('Ordningen sparades.', 'success');
      } catch (err) {
        state.categoriesTree = previousTree;
        window.MinEkonomiApp.toast(err.message || 'Kunde inte spara den nya ordningen.', 'error');
      } finally {
        state.categoriesReordering = false;
        state.categoryDrag = null;
        render(container);
      }
    };

    container.querySelectorAll('[data-move-group]').forEach((btn) => {
      btn.addEventListener('click', async (e) => {
        e.stopPropagation();
        if (btn.disabled || state.categoriesReordering) return;
        const gid = Number.parseInt(btn.getAttribute('data-move-group') || '0', 10);
        const dir = btn.getAttribute('data-move-dir');
        const idx = state.categoriesTree.findIndex((x) => x.id === gid);
        const swapIdx = dir === 'up' ? idx - 1 : idx + 1;
        if (idx < 0 || swapIdx < 0 || swapIdx >= state.categoriesTree.length) return;

        const previousTree = cloneCategoriesTree();
        const nextTree = cloneCategoriesTree();
        const moved = nextTree[idx];
        nextTree[idx] = nextTree[swapIdx];
        nextTree[swapIdx] = moved;
        state.categoriesTree = nextTree;
        await persistCategoryReorder('groups', nextTree.map((x) => x.id), null, previousTree);
      });
    });

    container.querySelectorAll('[data-move-cat]').forEach((btn) => {
      btn.addEventListener('click', async (e) => {
        e.stopPropagation();
        if (btn.disabled || state.categoriesReordering) return;
        const cid = Number.parseInt(btn.getAttribute('data-move-cat') || '0', 10);
        const gid = Number.parseInt(btn.getAttribute('data-group-id') || '0', 10);
        const dir = btn.getAttribute('data-move-dir');
        const gIdx = state.categoriesTree.findIndex((x) => x.id === gid);
        if (gIdx < 0) return;
        const list = state.categoriesTree[gIdx].categories || [];
        const cIdx = list.findIndex((x) => x.id === cid);
        const swapIdx = dir === 'up' ? cIdx - 1 : cIdx + 1;
        if (cIdx < 0 || swapIdx < 0 || swapIdx >= list.length) return;

        const previousTree = cloneCategoriesTree();
        const nextTree = cloneCategoriesTree();
        const nextList = nextTree[gIdx].categories;
        const moved = nextList[cIdx];
        nextList[cIdx] = nextList[swapIdx];
        nextList[swapIdx] = moved;
        state.categoriesTree = nextTree;
        await persistCategoryReorder('categories', nextList.map((x) => x.id), gid, previousTree);
      });
    });

    container.querySelectorAll('[data-group-card][draggable="true"]').forEach((card) => {
      card.addEventListener('dragstart', (e) => {
        if (state.categoriesReordering) {
          e.preventDefault();
          return;
        }
        const gid = Number.parseInt(card.getAttribute('data-group-card') || '0', 10);
        state.categoryDrag = { type: 'groups', id: gid, groupId: null };
        if (e.dataTransfer) {
          e.dataTransfer.effectAllowed = 'move';
          e.dataTransfer.setData('text/plain', `group:${gid}`);
        }
        card.classList.add('opacity-50');
      });

      card.addEventListener('dragover', (e) => {
        const drag = state.categoryDrag;
        if (!drag || drag.type !== 'groups') return;
        const targetGid = Number.parseInt(card.getAttribute('data-group-card') || '0', 10);
        if (targetGid === drag.id) return;
        e.preventDefault();
        if (e.dataTransfer) e.dataTransfer.dropEffect = 'move';
        clearCategoryDropHighlights();
        card.classList.add('ring-2', 'ring-teal-500');
      });

      card.addEventListener('dragleave', (e) => {
        if (!card.contains(e.relatedTarget)) {
          card.classList.remove('ring-2', 'ring-teal-500');
        }
      });

      card.addEventListener('drop', async (e) => {
        const drag = state.categoryDrag;
        if (!drag || drag.type !== 'groups') return;
        e.preventDefault();
        clearCategoryDropHighlights();
        const targetGid = Number.parseInt(card.getAttribute('data-group-card') || '0', 10);
        const fromIdx = state.categoriesTree.findIndex((x) => x.id === drag.id);
        const toIdx = state.categoriesTree.findIndex((x) => x.id === targetGid);
        if (fromIdx < 0 || toIdx < 0 || fromIdx === toIdx) return;

        const previousTree = cloneCategoriesTree();
        const nextTree = cloneCategoriesTree();
        const [moved] = nextTree.splice(fromIdx, 1);
        nextTree.splice(toIdx, 0, moved);
        state.categoriesTree = nextTree;
        await persistCategoryReorder('groups', nextTree.map((x) => x.id), null, previousTree);
      });

      card.addEventListener('dragend', () => {
        state.categoryDrag = null;
        clearCategoryDropHighlights();
      });
    });

    container.querySelectorAll('[data-cat-row][draggable="true"]').forEach((row) => {
      row.addEventListener('dragstart', (e) => {
        e.stopPropagation();
        if (state.categoriesReordering) {
          e.preventDefault();
          return;
        }
        const cid = Number.parseInt(row.getAttribute('data-cat-row') || '0', 10);
        const gid = Number.parseInt(row.getAttribute('data-cat-group-id') || '0', 10);
        state.categoryDrag = { type: 'categories', id: cid, groupId: gid };
        if (e.dataTransfer) {
          e.dataTransfer.effectAllowed = 'move';
          e.dataTransfer.setData('text/plain', `cat:${gid}:${cid}`);
        }
        row.classList.add('opacity-50');
      });

      row.addEventListener('dragover', (e) => {
        const drag = state.categoryDrag;
        if (!drag || drag.type !== 'categories') return;
        const targetCid = Number.parseInt(row.getAttribute('data-cat-row') || '0', 10);
        const targetGid = Number.parseInt(row.getAttribute('data-cat-group-id') || '0', 10);
        if (targetGid !== drag.groupId || targetCid === drag.id) return;
        e.preventDefault();
        e.stopPropagation();
        if (e.dataTransfer) e.dataTransfer.dropEffect = 'move';
        clearCategoryDropHighlights();
        row.classList.add('ring-2', 'ring-teal-500', 'bg-teal-50/70');
      });

      row.addEventListener('dragleave', (e) => {
        if (!row.contains(e.relatedTarget)) {
          row.classList.remove('ring-2', 'ring-teal-500', 'bg-teal-50/70');
        }
      });

      row.addEventListener('drop', async (e) => {
        const drag = state.categoryDrag;
        if (!drag || drag.type !== 'categories') return;
        const targetCid = Number.parseInt(row.getAttribute('data-cat-row') || '0', 10);
        const targetGid = Number.parseInt(row.getAttribute('data-cat-group-id') || '0', 10);
        if (targetGid !== drag.groupId) return;
        e.preventDefault();
        e.stopPropagation();
        clearCategoryDropHighlights();

        const gIdx = state.categoriesTree.findIndex((x) => x.id === drag.groupId);
        if (gIdx < 0) return;
        const list = state.categoriesTree[gIdx].categories || [];
        const fromIdx = list.findIndex((x) => x.id === drag.id);
        const toIdx = list.findIndex((x) => x.id === targetCid);
        if (fromIdx < 0 || toIdx < 0 || fromIdx === toIdx) return;

        const previousTree = cloneCategoriesTree();
        const nextTree = cloneCategoriesTree();
        const nextList = nextTree[gIdx].categories;
        const [moved] = nextList.splice(fromIdx, 1);
        nextList.splice(toIdx, 0, moved);
        state.categoriesTree = nextTree;
        await persistCategoryReorder('categories', nextList.map((x) => x.id), drag.groupId, previousTree);
      });

      row.addEventListener('dragend', (e) => {
        e.stopPropagation();
        state.categoryDrag = null;
        clearCategoryDropHighlights();
      });
    });

    // Kategorier
    container.querySelector('#seed-template-btn')?.addEventListener('click', () => {
      state.categoryConfirmModal = { kind: 'seed_template' };
      render(container);
    });

    container.querySelector('#rollback-template-btn')?.addEventListener('click', () => {
      state.categoryConfirmModal = { kind: 'rollback_standard_template' };
      render(container);
    });

    container.querySelector('#confirm-category-action-btn')?.addEventListener('click', async (e) => {
      const m = state.categoryConfirmModal;
      if (!m) return;
      const btn = e.currentTarget;
      btn.disabled = true;

      try {
        if (m.kind === 'seed_template') {
          const res = await window.MinEkonomiApp.apiFetch('/api/categories/index.php', {
            method: 'POST',
            body: { action: 'seed_template' },
          });
          const s = res.data.stats;
          window.MinEkonomiApp.toast(
            `Standardmall laddad (+${s.groups_created} huvudkategorier, +${s.categories_created} underkategorier).`,
            'success'
          );
          state.categoriesTree = res.data.groups || [];
        } else if (m.kind === 'rollback_standard_template') {
          const res = await window.MinEkonomiApp.apiFetch('/api/categories/index.php', {
            method: 'POST',
            body: { action: 'rollback_standard_template' },
          });
          const s = res.data.stats;
          const keptTxt = (s.kept_in_use_count || 0) > 0 ? ` (${s.kept_in_use_count} i bruk behölls)` : '';
          window.MinEkonomiApp.toast(
            `Rollback klar: raderade ${s.deleted_categories_count || 0} underkategorier och ${s.deleted_groups_count || 0} grupper${keptTxt}.`,
            'success'
          );
          state.categoriesTree = res.data.groups || [];
        } else if (m.kind === 'delete_category' || m.kind === 'delete_group') {
          const entity = m.kind === 'delete_group' ? 'group' : 'category';
          const res = await window.MinEkonomiApp.apiFetch('/api/categories/index.php', {
            method: 'DELETE',
            body: { entity, id: m.id },
          });
          window.MinEkonomiApp.toast(
            `${entity === 'group' ? 'Huvudkategori' : 'Underkategori'} "${m.name || ''}" raderades permanent.`,
            'success'
          );
          state.categoriesTree = res.data.groups || [];
        }
        state.categoryConfirmModal = null;
        render(container);
      } catch (err) {
        btn.disabled = false;
        window.MinEkonomiApp.toast(err.message || 'Åtgärden misslyckades.', 'error');
      }
    });

    container.querySelectorAll('[data-toggle-cat-active]').forEach((btn) => {
      btn.addEventListener('click', async () => {
        const cid = Number.parseInt(btn.getAttribute('data-toggle-cat-active') || '0', 10);
        const gid = Number.parseInt(btn.getAttribute('data-group-id') || '0', 10);
        const g = state.categoriesTree.find((x) => x.id === gid);
        const c = g?.categories?.find((x) => x.id === cid);
        if (!c) return;
        try {
          await window.MinEkonomiApp.apiFetch('/api/categories/index.php', {
            method: 'PATCH',
            body: { entity: 'category', id: cid, is_active: !c.is_active },
          });
          window.MinEkonomiApp.toast(c.is_active ? 'Underkategorin inaktiverades.' : 'Underkategorin aktiverades.', 'success');
          await loadTabData(container);
        } catch (err) {
          window.MinEkonomiApp.toast(err.message || 'Kunde inte uppdatera status.', 'error');
        }
      });
    });

    container.querySelectorAll('[data-toggle-group-active]').forEach((btn) => {
      btn.addEventListener('click', async () => {
        const gid = Number.parseInt(btn.getAttribute('data-toggle-group-active') || '0', 10);
        const g = state.categoriesTree.find((x) => x.id === gid);
        if (!g) return;
        try {
          await window.MinEkonomiApp.apiFetch('/api/categories/index.php', {
            method: 'PATCH',
            body: { entity: 'group', id: gid, is_active: !g.is_active },
          });
          window.MinEkonomiApp.toast(g.is_active ? 'Huvudkategorin inaktiverades.' : 'Huvudkategorin aktiverades.', 'success');
          await loadTabData(container);
        } catch (err) {
          window.MinEkonomiApp.toast(err.message || 'Kunde inte uppdatera status.', 'error');
        }
      });
    });

    container.querySelectorAll('[data-delete-cat]').forEach((btn) => {
      btn.addEventListener('click', () => {
        if (btn.disabled) return;
        const cid = Number.parseInt(btn.getAttribute('data-delete-cat') || '0', 10);
        const gid = Number.parseInt(btn.getAttribute('data-group-id') || '0', 10);
        const g = state.categoriesTree.find((x) => x.id === gid);
        const c = g?.categories?.find((x) => x.id === cid);
        if (c) {
          state.categoryConfirmModal = { kind: 'delete_category', id: cid, name: c.name };
          render(container);
        }
      });
    });

    container.querySelectorAll('[data-delete-group]').forEach((btn) => {
      btn.addEventListener('click', () => {
        if (btn.disabled) return;
        const gid = Number.parseInt(btn.getAttribute('data-delete-group') || '0', 10);
        const g = state.categoriesTree.find((x) => x.id === gid);
        if (g) {
          state.categoryConfirmModal = { kind: 'delete_group', id: gid, name: g.name };
          render(container);
        }
      });
    });

    container.querySelector('#new-group-btn')?.addEventListener('click', () => {
      state.categoryModal = { type: 'group', mode: 'create', item: null, groupId: null };
      render(container);
    });

    container.querySelectorAll('[data-edit-group]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const gid = Number.parseInt(btn.getAttribute('data-edit-group') || '0', 10);
        const g = state.categoriesTree.find((x) => x.id === gid);
        if (g) {
          state.categoryModal = { type: 'group', mode: 'edit', item: g, groupId: gid };
          render(container);
        }
      });
    });

    container.querySelectorAll('[data-add-cat-to-group]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const gid = Number.parseInt(btn.getAttribute('data-add-cat-to-group') || '0', 10);
        state.categoryModal = { type: 'category', mode: 'create', item: null, groupId: gid };
        render(container);
      });
    });

    container.querySelectorAll('[data-edit-cat]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const cid = Number.parseInt(btn.getAttribute('data-edit-cat') || '0', 10);
        const gid = Number.parseInt(btn.getAttribute('data-group-id') || '0', 10);
        const g = state.categoriesTree.find((x) => x.id === gid);
        const c = g?.categories?.find((x) => x.id === cid);
        if (c) {
          state.categoryModal = { type: 'category', mode: 'edit', item: c, groupId: gid };
          render(container);
        }
      });
    });

    container.querySelector('#category-form')?.addEventListener('submit', async (e) => {
      e.preventDefault();
      const fd = new FormData(e.target);
      const entity = String(fd.get('entity'));
      const mode = String(fd.get('mode'));
      const isEdit = mode === 'edit';

      const body = {
        name: String(fd.get('name') || '').trim(),
      };
      if (entity === 'group') {
        body.flow_type = String(fd.get('flow_type') || 'EXPENSE');
        body.color_hex = String(fd.get('color_hex') || '#0F766E');
      } else {
        body.category_group_id = Number.parseInt(String(fd.get('category_group_id') || '0'), 10);
      }

      if (isEdit) {
        body.entity = entity;
        body.id = Number.parseInt(String(fd.get('id') || '0'), 10);
        body.is_active = e.target.querySelector('input[name="is_active"]').checked;
      } else {
        body.action = entity === 'group' ? 'create_group' : 'create_category';
      }

      try {
        await window.MinEkonomiApp.apiFetch('/api/categories/index.php', {
          method: isEdit ? 'PATCH' : 'POST',
          body,
        });
        state.categoryModal = null;
        window.MinEkonomiApp.toast('Kategorin sparades.', 'success');
        await loadTabData(container);
      } catch (err) {
        window.MinEkonomiApp.toast(err.message || 'Kunde inte spara kategori.', 'error');
      }
    });

    // Excel Seed-import, Rensning av felimporterade kontokategorier & Totalrensning av seed-data
    container.querySelector('#reset-seed-data-btn')?.addEventListener('click', async (e) => {
      if (
        !window.confirm(
          'VARNING: Detta raderar ALLA huvudkategorier, underkategorier, kategoriregler, budgetversioner och budgetrader för familjen.\n\nÅtgärden kan inte ångras (men blockeras automatiskt om familjen redan har bokförda transaktioner).\n\nVill du fortsätta och nollställa inför en ren ny-seedning?'
        )
      ) {
        return;
      }
      const btn = e.currentTarget;
      const origText = btn.textContent;
      btn.disabled = true;
      btn.textContent = 'Rensar…';
      try {
        const res = await window.MinEkonomiApp.apiFetch('/api/import/reset-seed.php', {
          method: 'POST',
          body: {},
        });
        state.lastResetResult = res.data.reset;
        state.lastSeedReceipt = null;
        state.lastCleanupResult = null;
        window.MinEkonomiApp.toast(
          res.data.message || 'Kategorier, regler och budgetar har rensats.',
          'success'
        );
        render(container);
      } catch (err) {
        window.MinEkonomiApp.toast(err.message || 'Kunde inte rensa kategoriregistret.', 'error');
        btn.disabled = false;
        btn.textContent = origText;
      }
    });

    container.querySelector('#cleanup-misimported-btn')?.addEventListener('click', async (e) => {
      if (
        !window.confirm(
          'Rensa oanvända kategorier som matchar kontonamn (Allkonto, Åsas konto, Bilkonto m.fl.)? Kategorier med transaktioner eller aktiva budgetbelopp rörs aldrig.'
        )
      ) {
        return;
      }
      const btn = e.currentTarget;
      btn.disabled = true;
      try {
        const res = await window.MinEkonomiApp.apiFetch('/api/import/excel-seed.php', {
          method: 'POST',
          body: { action: 'cleanup_misimported' },
        });
        state.lastCleanupResult = res.data.cleanup;
        const total = (res.data.cleanup.deleted_groups || 0) + (res.data.cleanup.deleted_categories || 0);
        window.MinEkonomiApp.toast(
          total > 0 ? `Rensade ${total} felimporterade kategoriposter.` : 'Inga felimporterade kontokategorier hittades.',
          'success'
        );
        render(container);
      } catch (err) {
        window.MinEkonomiApp.toast(err.message || 'Rensning misslyckades.', 'error');
        btn.disabled = false;
      }
    });

    ['#excel-seed-rules-form', '#excel-seed-budget-form'].forEach((selector) => {
      const form = container.querySelector(selector);
      form?.addEventListener('submit', async (e) => {
        e.preventDefault();
        const btn = form.querySelector('button[type="submit"]');
        const origText = btn.textContent;
        btn.disabled = true;
        btn.textContent = 'Importerar & rensar källfil…';

        try {
          const fd = new FormData(form);
          if (form.id === 'excel-seed-rules-form' && !form.querySelector('input[name="cleanup_misimported"]')?.checked) {
            fd.set('cleanup_misimported', '0');
          }
          const res = await window.MinEkonomiApp.apiUpload('/api/import/excel-seed.php', fd);
          state.lastSeedReceipt = res.data;
          state.lastResetResult = null;
          window.MinEkonomiApp.toast('Excel Seed-import klar och källfilen har raderats.', 'success');
          form.reset();
          await loadTabData(container);
        } catch (err) {
          window.MinEkonomiApp.toast(err.message || 'Excel Seed-import misslyckades.', 'error');
        } finally {
          btn.disabled = false;
          btn.textContent = origText;
        }
      });
    });

    // Familjemedlemmar
    container.querySelector('#family-invite-form')?.addEventListener('submit', async (e) => {
      e.preventDefault();
      const fd = new FormData(e.target);
      const email = String(fd.get('email') || '').trim();
      const role = String(fd.get('role') || 'FAMILY_MEMBER');
      const btn = e.target.querySelector('button[type="submit"]');
      btn.disabled = true;
      try {
        await window.MinEkonomiApp.apiFetch('/api/family/members.php', {
          method: 'POST',
          body: { email, role },
        });
        window.MinEkonomiApp.toast(`Inbjudan skickad till ${email}.`, 'success');
        await loadTabData(container);
      } catch (err) {
        window.MinEkonomiApp.toast(err.message || 'Kunde inte skicka inbjudan.', 'error');
      } finally {
        btn.disabled = false;
      }
    });

    container.querySelectorAll('[data-revoke-family-invite]').forEach((btn) => {
      btn.addEventListener('click', async () => {
        const id = Number.parseInt(btn.getAttribute('data-revoke-family-invite') || '0', 10);
        try {
          await window.MinEkonomiApp.apiFetch('/api/family/members.php', {
            method: 'DELETE',
            body: { id },
          });
          window.MinEkonomiApp.toast('Inbjudan återkallades.', 'success');
          await loadTabData(container);
        } catch (err) {
          window.MinEkonomiApp.toast(err.message || 'Kunde inte återkalla inbjudan.', 'error');
        }
      });
    });

    // Sessionstimeout
    container.querySelector('#admin-timeout-form')?.addEventListener('submit', async (e) => {
      e.preventDefault();
      const val = Number.parseInt(container.querySelector('#admin-timeout-select').value, 10);
      try {
        const res = await window.MinEkonomiApp.apiFetch('/api/auth/session-settings.php', {
          method: 'PATCH',
          body: { idle_timeout_minutes: val },
        });
        const u = currentUser();
        if (u) u.idle_timeout_minutes = res.data.idle_timeout_minutes;
        window.MinEkonomiApp.toast(res.data.message, 'success');
      } catch (err) {
        window.MinEkonomiApp.toast(err.message || 'Kunde inte spara timeout.', 'error');
      }
    });

    // Kategoriseringsregler
    container.querySelector('#rules-search-form')?.addEventListener('submit', (e) => {
      e.preventDefault();
      state.ruleSearch = container.querySelector('#rules-search-input')?.value || '';
      loadTabData(container);
    });

    container.querySelector('#rules-account-filter')?.addEventListener('change', (e) => {
      state.ruleAccountFilter = e.target.value || '';
      loadTabData(container);
    });

    container.querySelector('#add-rule-btn')?.addEventListener('click', () => {
      state.ruleModal = { mode: 'create', rule: null };
      render(container);
    });

    container.querySelector('#admin-recategorize-btn')?.addEventListener('click', () => {
      window.MinEkonomiRecategorizeModal?.open({
        accounts: state.accounts,
        onComplete: (result) => {
          state.lastRecategorizeResult = result;
          loadTabData(container);
        },
      });
    });

    container.querySelector('#dismiss-admin-recat-banner')?.addEventListener('click', () => {
      state.lastRecategorizeResult = null;
      render(container);
    });

    container.querySelectorAll('[data-edit-rule]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const rid = Number(btn.getAttribute('data-edit-rule'));
        const r = state.rules.find((x) => Number(x.id) === rid) || null;
        if (r) {
          state.ruleModal = { mode: 'edit', rule: r };
          render(container);
        }
      });
    });

    container.querySelectorAll('[data-delete-rule]').forEach((btn) => {
      btn.addEventListener('click', async () => {
        const rid = Number(btn.getAttribute('data-delete-rule'));
        if (!window.confirm('Vill du ta bort denna kategoriseringsregel?')) return;
        try {
          await window.MinEkonomiApp.apiFetch('/api/rules/index.php', {
            method: 'DELETE',
            body: { id: rid },
          });
          window.MinEkonomiApp.toast('Regeln togs bort.', 'success');
          await loadTabData(container);
        } catch (err) {
          window.MinEkonomiApp.toast(err.message || 'Kunde inte ta bort regeln.', 'error');
        }
      });
    });

    container.querySelector('#close-rule-modal')?.addEventListener('click', () => {
      state.ruleModal = null;
      render(container);
    });

    container.querySelector('#admin-rule-mode-select')?.addEventListener('change', (e) => {
      const isPair = e.target.value === 'PAIR_BY_AMOUNT';
      const pairFields = container.querySelector('#admin-rule-pair-fields');
      const primaryLabel = container.querySelector('#admin-rule-primary-cat-label');
      const secSelect = container.querySelector('#admin-rule-secondary-cat-select');
      if (pairFields) pairFields.classList.toggle('hidden', !isPair);
      if (primaryLabel) primaryLabel.textContent = isPair ? 'Kategori för största beloppet' : 'Målkategori';
      if (secSelect) secSelect.required = isPair;
    });

    container.querySelector('#admin-rule-form')?.addEventListener('submit', async (e) => {
      e.preventDefault();
      const form = e.target;
      let monthMask = 0;
      form.querySelectorAll('[data-rule-month]:checked').forEach((cb) => {
        monthMask |= (1 << Number(cb.getAttribute('data-rule-month')));
      });

      const ruleMode = form.querySelector('[name="rule_mode"]')?.value || 'SINGLE';
      const isPair = ruleMode === 'PAIR_BY_AMOUNT';
      const targetCatId = Number(form.querySelector('[name="target_category_id"]')?.value || 0);
      const secondaryCatId = isPair ? Number(form.querySelector('[name="secondary_category_id"]')?.value || 0) : null;
      const pairWindowDays = isPair ? Number(form.querySelector('[name="pair_window_days"]')?.value || 0) : 0;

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
        priority: Number(form.querySelector('[name="priority"]')?.value || 100),
        match_type: form.querySelector('[name="match_type"]')?.value || 'CONTAINS',
        pattern: form.querySelector('[name="pattern"]')?.value || '',
        rule_mode: ruleMode,
        target_category_id: targetCatId,
        secondary_category_id: isPair ? secondaryCatId : null,
        pair_window_days: isPair ? pairWindowDays : 0,
        account_id: form.querySelector('[name="account_id"]')?.value || null,
        min_amount: form.querySelector('[name="min_amount"]')?.value || null,
        max_amount: form.querySelector('[name="max_amount"]')?.value || null,
        month_mask: monthMask > 0 ? monthMask : null,
        always_review: Boolean(form.querySelector('[name="always_review"]')?.checked),
        is_active: Boolean(form.querySelector('[name="is_active"]')?.checked),
      };

      const isEdit = state.ruleModal?.mode === 'edit' && state.ruleModal?.rule?.id;
      if (isEdit) {
        payload.id = state.ruleModal.rule.id;
      }

      try {
        await window.MinEkonomiApp.apiFetch('/api/rules/index.php', {
          method: isEdit ? 'PATCH' : 'POST',
          body: payload,
        });
        state.ruleModal = null;
        window.MinEkonomiApp.toast(isEdit ? 'Regel uppdaterad.' : 'Regel skapad.', 'success');
        await loadTabData(container);
      } catch (err) {
        window.MinEkonomiApp.toast(err.message || 'Kunde inte spara regeln.', 'error');
      }
    });

    bindInvRegistryEvents(container);
  }

  function renderInvPanelError(key) {
    const err = state.invErrors?.[key];
    if (!err) return '';
    const msg = String(err.message || 'Ett fel uppstod vid hämtning.');
    const showId = err.errorId && !msg.includes(err.errorId);
    return `
      <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-xs text-rose-900">
        <div>
          <span class="font-semibold">Kunde inte ladda denna panel:</span> ${esc(msg)}${showId ? ` <span class="font-mono text-[11px] text-rose-700">(Fel-ID: ${esc(err.errorId)})</span>` : ''}
        </div>
        <button type="button" data-inv-retry class="rounded-lg border border-rose-300 bg-white px-3 py-1 text-xs font-semibold text-rose-800 hover:bg-rose-100">
          Försök igen
        </button>
      </div>
    `;
  }

  function renderInvestmentsRegistryTab() {
    const errs = state.invErrors || {};
    const subTabs = [
      { id: 'assets', label: errs.assets ? 'Tillgångsregister ⚠' : `Tillgångsregister (${state.invAssets.length})` },
      { id: 'hierarchy', label: errs.hierarchy ? 'Parent_Asset_ID-länkare ⚠' : `Parent_Asset_ID-länkare (${(state.invHierarchy.unlinked_candidates || []).length})` },
      { id: 'sectors', label: errs.sectors ? 'Sektorer & KPI-definitioner ⚠' : `Sektorer & KPI-definitioner (${(state.invSectorsData.sectors || []).length})` },
      { id: 'market', label: errs.market ? 'Marknadsdatastatus ⚠' : 'Marknadsdatastatus' },
      { id: 'reports', label: errs.reports ? 'Rapportverktyg & PDF ⚠' : `Rapportverktyg & PDF (${(state.invReportsData.reports || []).length})` },
    ];

    let panel = '';
    if (state.invSubTab === 'assets') {
      panel = renderInvAssetsPanel();
    } else if (state.invSubTab === 'hierarchy') {
      panel = renderInvHierarchyPanel();
    } else if (state.invSubTab === 'sectors') {
      panel = renderInvSectorsPanel();
    } else if (state.invSubTab === 'reports') {
      panel = renderInvReportsPanel();
    } else {
      panel = renderInvMarketPanel();
    }

    return `
      <div class="space-y-4">
        <div class="flex flex-wrap items-center gap-2">
          ${subTabs.map((st) => `
            <button type="button" data-inv-subtab="${st.id}"
              class="rounded-full border px-3.5 py-1.5 text-xs font-semibold transition-colors ${
                state.invSubTab === st.id
                  ? 'border-teal-700 bg-teal-700 text-white'
                  : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-50'
              }">${esc(st.label)}</button>
          `).join('')}
        </div>
        ${panel}
      </div>
    `;
  }

  function renderInvAssetsPanel() {
    const rows = state.invAssets || [];
    const errBanner = renderInvPanelError('assets');
    if (errBanner && rows.length === 0) {
      return errBanner;
    }
    return `
      <div class="space-y-4">
      ${errBanner}
      <div class="rounded-xl border border-slate-200 bg-white overflow-hidden">
        <div class="flex items-center justify-between border-b border-slate-200 bg-slate-50/70 px-4 py-3">
          <div>
            <h3 class="text-sm font-semibold text-slate-900">Familjens tillgångsregister</h3>
            <p class="text-xs text-slate-500">Hantera status, sektor, land, kurssymbol (<code>STO:BOL</code>, <code>AVANZA:&lt;id&gt;</code>) och certifikatlänkar.</p>
          </div>
          <button type="button" id="inv-reg-new-asset-btn" class="rounded-lg bg-teal-700 px-3.5 py-1.5 text-xs font-semibold text-white hover:bg-teal-800">+ Ny tillgång</button>
        </div>
        <div class="overflow-x-auto">
          <table class="min-w-full divide-y divide-slate-200 text-xs">
            <thead class="bg-slate-50 text-[11px] font-medium uppercase tracking-wider text-slate-500">
              <tr>
                <th class="px-4 py-2.5 text-left">Namn / ISIN</th>
                <th class="px-3 py-2.5 text-left">Status</th>
                <th class="px-3 py-2.5 text-left">Typ</th>
                <th class="px-3 py-2.5 text-left">Sektor</th>
                <th class="px-3 py-2.5 text-left">Kurssymbol</th>
                <th class="px-3 py-2.5 text-left">Underliggande</th>
                <th class="px-3 py-2.5 text-right">Tx</th>
                <th class="px-4 py-2.5 text-right">Åtgärd</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
              ${rows.length === 0 ? '<tr><td colspan="8" class="px-4 py-8 text-center text-slate-400">Inga tillgångar registrerade ännu.</td></tr>' : rows.map((a) => `
                <tr class="hover:bg-slate-50/70">
                  <td class="px-4 py-2.5">
                    <div class="font-semibold text-slate-900">${esc(a.name)}</div>
                    <div class="text-[11px] text-slate-400 tabular-nums">${esc(a.isin || a.ticker || '—')} · ${esc(a.currency)}${a.country ? ' · ' + esc(a.country) : ''}</div>
                  </td>
                  <td class="px-3 py-2.5"><span class="rounded-full bg-slate-100 px-2 py-0.5 text-[10px] font-semibold text-slate-700">${esc(a.status)}</span></td>
                  <td class="px-3 py-2.5 text-slate-600">${esc(a.asset_type)}${a.exposure_direction ? ` <span class="text-[10px] text-slate-400">(${esc(a.exposure_direction)})</span>` : ''}</td>
                  <td class="px-3 py-2.5 text-slate-700">${esc(a.sector_name || 'Övrigt')}</td>
                  <td class="px-3 py-2.5 font-mono text-[11px] text-slate-600">${esc(a.price_symbol || '—')}</td>
                  <td class="px-3 py-2.5 text-slate-600">${a.underlying_name ? esc(a.underlying_name) : (a.parent_name ? `<span class="text-teal-700">↳ ${esc(a.parent_name)}</span>` : '—')}</td>
                  <td class="px-3 py-2.5 text-right tabular-nums text-slate-500">${a.tx_count}</td>
                  <td class="px-4 py-2.5 text-right whitespace-nowrap">
                    <button type="button" data-inv-edit-asset="${a.id}" class="font-semibold text-teal-700 hover:underline mr-2">Redigera</button>
                    ${Number(a.tx_count) === 0 ? `<button type="button" data-inv-del-asset="${a.id}" class="font-semibold text-rose-600 hover:underline">Ta bort</button>` : ''}
                  </td>
                </tr>
              `).join('')}
            </tbody>
          </table>
        </div>
      </div>
      </div>
    `;
  }

  function renderInvHierarchyPanel() {
    const candidates = state.invHierarchy.unlinked_candidates || [];
    const linked = state.invHierarchy.linked_children || [];
    const parents = state.invHierarchy.parent_options || [];
    const errBanner = renderInvPanelError('hierarchy');
    if (errBanner && candidates.length === 0 && linked.length === 0) {
      return errBanner;
    }

    return `
      <div class="space-y-4">
        ${errBanner}
        <div class="rounded-xl border border-slate-200 bg-white overflow-hidden">
          <div class="border-b border-slate-200 bg-slate-50/70 px-4 py-3">
            <h3 class="text-sm font-semibold text-slate-900">Okopplade dotterinstrument &amp; gamla split-ISIN (${candidates.length})</h3>
            <p class="text-xs text-slate-500">Koppla UR/TR/BTU/BTA/TO eller äldre ISIN till rätt modertillgång. Cykler blockeras automatiskt.</p>
          </div>
          <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-slate-200 text-xs">
              <thead class="bg-slate-50 text-[11px] font-medium uppercase tracking-wider text-slate-500">
                <tr>
                  <th class="px-4 py-2.5 text-left">Kandidat</th>
                  <th class="px-3 py-2.5 text-left">Anledning</th>
                  <th class="px-3 py-2.5 text-left">Modertillgång</th>
                  <th class="px-4 py-2.5 text-right">Åtgärd</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-slate-100">
                ${candidates.length === 0 ? '<tr><td colspan="4" class="px-4 py-8 text-center text-slate-400">Inga okopplade dotterinstrument hittades.</td></tr>' : candidates.map((c) => `
                  <tr>
                    <td class="px-4 py-2.5">
                      <div class="font-semibold text-slate-900">${esc(c.name)}</div>
                      <div class="text-[11px] text-slate-400 tabular-nums">${esc(c.isin || '—')} · ${esc(c.asset_type)} · ${c.tx_count} tx</div>
                    </td>
                    <td class="px-3 py-2.5 text-slate-600">${esc(c.reason || '')}</td>
                    <td class="px-3 py-2.5">
                      <select id="hier-parent-${c.id}" class="rounded-lg border border-slate-300 bg-white px-2.5 py-1 text-xs">
                        <option value="">Välj modertillgång…</option>
                        ${parents.filter((p) => Number(p.id) !== Number(c.id)).map((p) =>
                          `<option value="${p.id}" ${Number(c.suggestedParentId) === Number(p.id) ? 'selected' : ''}>${esc(p.name)} (${esc(p.isin || p.status)})</option>`
                        ).join('')}
                      </select>
                    </td>
                    <td class="px-4 py-2.5 text-right">
                      <button type="button" data-hier-link="${c.id}" class="rounded-lg bg-teal-700 px-3 py-1 text-xs font-semibold text-white hover:bg-teal-800">Länka</button>
                    </td>
                  </tr>
                `).join('')}
              </tbody>
            </table>
          </div>
        </div>

        <div class="rounded-xl border border-slate-200 bg-white overflow-hidden">
          <div class="border-b border-slate-200 bg-slate-50/70 px-4 py-3">
            <h3 class="text-sm font-semibold text-slate-900">Aktiva länkar (${linked.length})</h3>
          </div>
          <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-slate-200 text-xs">
              <thead class="bg-slate-50 text-[11px] font-medium uppercase tracking-wider text-slate-500">
                <tr>
                  <th class="px-4 py-2.5 text-left">Dotter / Gammalt ISIN</th>
                  <th class="px-3 py-2.5 text-left">Länkad till moder</th>
                  <th class="px-4 py-2.5 text-right">Åtgärd</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-slate-100">
                ${linked.length === 0 ? '<tr><td colspan="3" class="px-4 py-6 text-center text-slate-400">Inga parent_asset_id-länkar konfigurerade.</td></tr>' : linked.map((l) => `
                  <tr>
                    <td class="px-4 py-2.5 font-medium text-slate-900">${esc(l.name)} <span class="text-slate-400 tabular-nums">(${esc(l.isin || '—')})</span></td>
                    <td class="px-3 py-2.5 text-teal-800 font-medium">${esc(l.parent_name || '')} <span class="text-slate-400 tabular-nums">(${esc(l.parent_isin || '—')})</span></td>
                    <td class="px-4 py-2.5 text-right">
                      <button type="button" data-hier-unlink="${l.id}" class="font-semibold text-rose-600 hover:underline">Lossa</button>
                    </td>
                  </tr>
                `).join('')}
              </tbody>
            </table>
          </div>
        </div>
      </div>
    `;
  }

  function renderInvSectorsPanel() {
    const sectors = state.invSectorsData.sectors || [];
    const canEditGlobal = Boolean(currentUser()?.is_system_admin);
    const errBanner = renderInvPanelError('sectors');
    if (errBanner && sectors.length === 0) {
      return errBanner;
    }
    return `
      <div class="space-y-4">
        ${errBanner}
        <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white px-4 py-3">
          <div>
            <h3 class="text-sm font-semibold text-slate-900">Sektorer &amp; KPI-definitioner</h3>
            <p class="text-xs text-slate-500">Globala mallar används i rapportanalys. Som familjeadministratör kan du lägga till egna sektorer och KPI:er.</p>
          </div>
          <div class="flex items-center gap-2">
            <button type="button" id="inv-new-kpi-btn" class="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50">+ Ny KPI</button>
            <button type="button" id="inv-new-sector-btn" class="rounded-lg bg-teal-700 px-3.5 py-1.5 text-xs font-semibold text-white hover:bg-teal-800">+ Ny sektor</button>
          </div>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
          ${sectors.map((s) => {
            const editable = s.is_global ? canEditGlobal : true;
            return `
              <div class="rounded-xl border border-slate-200 bg-white p-4 space-y-2.5">
                <div class="flex items-start justify-between gap-2">
                  <div>
                    <div class="flex items-center gap-2">
                      <span class="text-sm font-semibold text-slate-900">${esc(s.name)}</span>
                      <span class="rounded-full border px-2 py-0.5 text-[10px] font-medium ${s.is_global ? 'border-slate-200 bg-slate-50 text-slate-500' : 'border-teal-200 bg-teal-50 text-teal-800'}">${s.is_global ? 'Global mall' : 'Familjens'}</span>
                    </div>
                    ${s.description ? `<p class="text-xs text-slate-500 mt-0.5">${esc(s.description)}</p>` : ''}
                  </div>
                  ${editable ? `
                    <div class="flex items-center gap-2 text-xs">
                      <button type="button" data-inv-edit-sector="${s.id}" class="font-semibold text-teal-700 hover:underline">Ändra</button>
                      <button type="button" data-inv-del-sector="${s.id}" class="font-semibold text-rose-600 hover:underline">Ta bort</button>
                    </div>
                  ` : ''}
                </div>
                <div class="space-y-1 border-t border-slate-100 pt-2">
                  ${(s.kpis || []).length === 0 ? '<div class="text-[11px] text-slate-400">Inga KPI-definitioner kopplade.</div>' : (s.kpis || []).map((k) => `
                    <div class="flex items-center justify-between text-xs rounded bg-slate-50 px-2.5 py-1.5">
                      <div>
                        <span class="font-medium text-slate-800">${esc(k.name)}</span>
                        <span class="ml-1 text-[10px] text-slate-500">(${esc(k.unit)})</span>
                        ${k.extraction_hint ? `<div class="text-[10px] text-slate-400">${esc(k.extraction_hint)}</div>` : ''}
                      </div>
                      ${(k.is_global ? canEditGlobal : true) ? `
                        <button type="button" data-inv-del-kpi="${k.id}" class="text-[11px] font-semibold text-rose-600 hover:underline ml-2">Ta bort</button>
                      ` : ''}
                    </div>
                  `).join('')}
                </div>
              </div>
            `;
          }).join('')}
        </div>
      </div>
    `;
  }

  function renderInvMarketPanel() {
    const ms = state.invMarketStatus || {};
    const sum = ms.summary || {};
    const omx = ms.omxspi || null;
    const assets = ms.assets || [];
    const fx = ms.fx_rates || [];
    const errBanner = renderInvPanelError('market');
    if (errBanner && !state.invMarketStatus) {
      return errBanner;
    }

    return `
      <div class="space-y-4">
        ${errBanner}
        <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white p-4">
          <div class="text-xs text-slate-600 space-y-0.5">
            <div><strong class="text-slate-900">${sum.total_assets || 0}</strong> aktiva/bevakade tillgångar · <strong class="${(sum.missing_price || 0) > 0 ? 'text-rose-600' : 'text-emerald-700'}">${sum.missing_price || 0}</strong> saknar kurs · <strong class="${(sum.stale_price || 0) > 0 ? 'text-amber-700' : 'text-emerald-700'}">${sum.stale_price || 0}</strong> äldre än 5 d</div>
            <div>OMXSPI: ${omx ? `<strong>${esc(String(omx.latest_price).replace('.', ','))}</strong> (${esc(omx.latest_date)}, ${esc(omx.source)})` : '<span class="text-slate-400">Ingen kurs synkad ännu</span>'}</div>
          </div>
          <div class="flex flex-wrap items-center gap-2">
            <button type="button" id="inv-mkt-backfill-btn" ${state.invBusy ? 'disabled' : ''} class="rounded-lg border border-slate-300 bg-white px-3.5 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50 disabled:opacity-50">
              ${state.invBusy ? 'Arbetar…' : 'Kör 1 års kursbackfill'}
            </button>
            <div class="flex items-center gap-1.5 rounded-lg border border-slate-200 bg-slate-50 px-1.5 py-1">
              <select id="inv-mkt-snap-range" aria-label="Historikperiod för portföljgraf" ${state.invBusy ? 'disabled' : ''} class="rounded border border-slate-300 bg-white px-2 py-1 text-xs font-medium text-slate-700 disabled:opacity-50">
                <option value="1Y" ${state.invSnapshotBackfillRange === '1Y' ? 'selected' : ''}>1 år</option>
                <option value="3Y" ${state.invSnapshotBackfillRange === '3Y' ? 'selected' : ''}>3 år</option>
              </select>
              <button type="button" id="inv-mkt-snap-backfill-btn" ${state.invBusy ? 'disabled' : ''} class="rounded-md bg-slate-800 px-3 py-1.5 text-xs font-semibold text-white hover:bg-slate-900 disabled:opacity-50">
                ${state.invBusy ? 'Arbetar…' : 'Återskapa historisk portföljgraf'}
              </button>
            </div>
            <button type="button" id="inv-mkt-sync-btn" ${state.invBusy ? 'disabled' : ''} class="rounded-lg bg-teal-700 px-3.5 py-2 text-xs font-semibold text-white hover:bg-teal-800 disabled:opacity-50">
              ${state.invBusy ? 'Arbetar…' : 'Synka kurser nu'}
            </button>
          </div>
        </div>

        <div class="grid grid-cols-12 gap-4">
          <div class="col-span-8 rounded-xl border border-slate-200 bg-white overflow-hidden">
            <div class="border-b border-slate-200 bg-slate-50/70 px-4 py-2.5 text-xs font-semibold text-slate-800">Senaste kurser &amp; indikatorstatus</div>
            <div class="overflow-x-auto">
              <table class="min-w-full divide-y divide-slate-200 text-xs">
                <thead class="bg-slate-50 text-[11px] font-medium uppercase tracking-wider text-slate-500">
                  <tr>
                    <th class="px-4 py-2 text-left">Tillgång</th>
                    <th class="px-3 py-2 text-left">Symbol / Källa</th>
                    <th class="px-3 py-2 text-right">Kurs</th>
                    <th class="px-3 py-2 text-right">Datum</th>
                    <th class="px-3 py-2 text-right">Dagar</th>
                    <th class="px-3 py-2 text-right">RSI(14)</th>
                  </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                  ${assets.length === 0 ? '<tr><td colspan="6" class="px-4 py-6 text-center text-slate-400">Inga aktiva/bevakade tillgångar.</td></tr>' : assets.map((a) => `
                    <tr>
                      <td class="px-4 py-2 font-medium text-slate-900">${esc(a.name)} <span class="text-[10px] text-slate-400">${esc(a.status)}</span></td>
                      <td class="px-3 py-2 font-mono text-[11px] text-slate-500">${esc(a.price_symbol || '—')} ${a.source ? `· ${esc(a.source)}` : ''}</td>
                      <td class="px-3 py-2 text-right tabular-nums">${a.latest_price ? esc(String(a.latest_price).replace('.', ',')) + ' ' + esc(a.currency) : '<span class="text-rose-600">Saknas</span>'}</td>
                      <td class="px-3 py-2 text-right tabular-nums ${a.is_stale ? 'text-amber-700 font-semibold' : 'text-slate-600'}">${esc(a.latest_date || '—')}</td>
                      <td class="px-3 py-2 text-right tabular-nums text-slate-600">${a.history_days}</td>
                      <td class="px-3 py-2 text-right tabular-nums">${a.rsi_14 ? esc(String(a.rsi_14).replace('.', ',')) : '<span class="text-slate-400">—</span>'}</td>
                    </tr>
                  `).join('')}
                </tbody>
              </table>
            </div>
          </div>

          <div class="col-span-4 rounded-xl border border-slate-200 bg-white overflow-hidden">
            <div class="border-b border-slate-200 bg-slate-50/70 px-4 py-2.5 text-xs font-semibold text-slate-800">Dynamiska FX-kurser (mot SEK)</div>
            <table class="min-w-full divide-y divide-slate-200 text-xs">
              <thead class="bg-slate-50 text-[11px] font-medium uppercase tracking-wider text-slate-500">
                <tr>
                  <th class="px-4 py-2 text-left">Valuta</th>
                  <th class="px-3 py-2 text-right">Kurs</th>
                  <th class="px-3 py-2 text-right">Datum</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-slate-100">
                ${fx.map((f) => `
                  <tr>
                    <td class="px-4 py-2 font-semibold text-slate-800">${esc(f.currency)}</td>
                    <td class="px-3 py-2 text-right tabular-nums">${f.rate_to_sek ? esc(String(f.rate_to_sek).replace('.', ',')) : '<span class="text-rose-600">Saknas</span>'}</td>
                    <td class="px-3 py-2 text-right tabular-nums text-slate-500">${esc(f.rate_date || '—')}</td>
                  </tr>
                `).join('')}
              </tbody>
            </table>
          </div>
        </div>
      </div>
    `;
  }

  function renderInvReportsPanel() {
    const errBanner = renderInvPanelError('reports');
    const data = state.invReportsData || { available_years: [], reports: [], count: 0 };
    const reports = Array.isArray(data.reports) ? data.reports : [];
    const years = Array.isArray(data.available_years) ? data.available_years : [];
    const pdfRes = state.invPdfBatchResult;
    const prog = state.invEasyReadProgress || { current: 0, total: 0, logs: [] };
    const pct = prog.total > 0 ? Math.min(100, Math.round((prog.current / prog.total) * 100)) : 0;

    return `
      <div class="space-y-4">
        ${errBanner}

        <!-- Kort 1: Regenerera alla analys-PDF:er -->
        <div class="rounded-xl border border-slate-200 bg-white p-5">
          <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
              <h3 class="text-sm font-semibold text-slate-900">Regenerera alla analys-PDF:er (0 AI-tokens)</h3>
              <p class="mt-0.5 text-xs text-slate-500">Bygger om samtliga svenska PDF-analyser i familjens lagring med aktuell mall, ordlista och familjenamn.</p>
            </div>
            <button type="button" id="inv-regen-all-pdfs-btn" ${state.invBusy ? 'disabled' : ''} class="rounded-lg bg-teal-700 px-4 py-2 text-xs font-semibold text-white hover:bg-teal-800 disabled:opacity-60">
              ${state.invBusy ? 'Arbetar…' : 'Regenerera alla analys-PDF:er'}
            </button>
          </div>
          ${pdfRes ? `
            <div class="mt-3 rounded-lg border ${pdfRes.failed_count > 0 ? 'border-amber-200 bg-amber-50 text-amber-900' : 'border-emerald-200 bg-emerald-50 text-emerald-900'} px-3.5 py-2.5 text-xs">
              <strong>Resultat:</strong> ${esc(pdfRes.message || '')}
              ${Array.isArray(pdfRes.errors) && pdfRes.errors.length > 0 ? `<div class="mt-1 text-[11px]">${pdfRes.errors.map((e) => `#${e.report_id}: ${esc(e.message)}`).join(' · ')}</div>` : ''}
            </div>
          ` : ''}
        </div>

        <!-- Kort 2: Skriv om rapporter till lättläst svenska -->
        <div class="rounded-xl border border-slate-200 bg-white p-5 space-y-4">
          <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
              <h3 class="text-sm font-semibold text-slate-900">Skriv om rapporter till lättläst svenska (MindStudio batch)</h3>
              <p class="mt-0.5 text-xs text-slate-500">Skapar automatiskt en JSON-backup före varje rapport och avvisar automatiskt svaret om något värderingsband (<code>neg_min..pos_max</code>) skulle ändras.</p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
              <select id="inv-er-year" class="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs">
                <option value="">Alla år</option>
                ${years.map((y) => `<option value="${y}" ${String(state.invEasyReadFilter.year) === String(y) ? 'selected' : ''}>${y}</option>`).join('')}
              </select>
              <select id="inv-er-quarter" class="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs">
                ${['ALL', 'Q1', 'Q2', 'Q3', 'Q4'].map((q) => `<option value="${q}" ${state.invEasyReadFilter.quarter === q ? 'selected' : ''}>${q === 'ALL' ? 'Alla kvartal' : q}</option>`).join('')}
              </select>
              ${state.invEasyReadRunning ? `
                <button type="button" id="inv-er-cancel-btn" class="rounded-lg border border-rose-300 bg-rose-50 px-3.5 py-1.5 text-xs font-semibold text-rose-700 hover:bg-rose-100">
                  Avbryt
                </button>
              ` : `
                <button type="button" id="inv-er-start-btn" ${reports.length === 0 ? 'disabled' : ''} class="rounded-lg bg-slate-900 px-3.5 py-1.5 text-xs font-semibold text-white hover:bg-slate-800 disabled:opacity-50">
                  Starta batch-omskrivning (${reports.length} st)
                </button>
              `}
            </div>
          </div>

          ${prog.total > 0 ? `
            <div class="space-y-2 rounded-lg border border-slate-200 bg-slate-50 p-3">
              <div class="flex items-center justify-between text-xs font-medium text-slate-700 tabular-nums">
                <span>Förlopp: ${prog.current} av ${prog.total} rapporter</span>
                <span>${pct} %</span>
              </div>
              <div class="h-2 w-full overflow-hidden rounded-full bg-slate-200">
                <div class="h-full bg-teal-700 transition-all" style="width: ${pct}%"></div>
              </div>
              ${prog.logs.length > 0 ? `
                <div class="max-h-40 overflow-y-auto rounded border border-slate-200 bg-white p-2 font-mono text-[11px] space-y-1">
                  ${prog.logs.map((l) => `<div class="${l.ok ? 'text-emerald-700' : 'text-rose-700'}">${esc(l.text)}</div>`).join('')}
                </div>
              ` : ''}
            </div>
          ` : ''}

          <div class="overflow-x-auto rounded-lg border border-slate-200">
            <table class="min-w-full divide-y divide-slate-200 text-xs">
              <thead class="bg-slate-50 text-[11px] font-medium uppercase tracking-wider text-slate-500">
                <tr>
                  <th class="px-4 py-2 text-left">Bolag</th>
                  <th class="px-3 py-2 text-left">Period</th>
                  <th class="px-3 py-2 text-left">Status</th>
                  <th class="px-4 py-2 text-right">Uppdaterad</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-slate-100 bg-white">
                ${reports.length === 0 ? '<tr><td colspan="4" class="px-4 py-6 text-center text-slate-400">Inga analyserade kvartalsrapporter matchar filtret.</td></tr>' : reports.map((r) => `
                  <tr>
                    <td class="px-4 py-2 font-medium text-slate-900">${esc(r.asset_name)} <span class="text-slate-400">${esc(r.asset_ticker || '')}</span></td>
                    <td class="px-3 py-2 tabular-nums text-slate-700">${esc(r.quarter)} ${r.year}</td>
                    <td class="px-3 py-2">
                      ${r.already_easyread
                        ? `<span class="rounded-full border border-blue-200 bg-blue-50 px-2 py-0.5 text-[10px] font-semibold text-blue-700">Redan lättläst</span>`
                        : `<span class="rounded-full border border-slate-200 bg-slate-100 px-2 py-0.5 text-[10px] font-semibold text-slate-600">Standardtext</span>`}
                    </td>
                    <td class="px-4 py-2 text-right tabular-nums text-slate-500">${esc(String(r.updated_at || '').slice(0, 16))}</td>
                  </tr>
                `).join('')}
              </tbody>
            </table>
          </div>
        </div>
      </div>
    `;
  }

  function renderInvRegistryModals() {
    let html = '';
    if (state.invAssetModal) {
      const a = state.invAssetModal.asset || {};
      const isEdit = state.invAssetModal.mode === 'edit';
      const sectors = state.invSectorsData.sectors || [];
      html += `
        <div class="fixed inset-0 z-40 flex items-center justify-center drawer-backdrop p-4">
          <div class="w-full max-w-xl rounded-xl border border-slate-200 bg-white p-6 shadow-xl">
            <div class="flex items-center justify-between">
              <h3 class="text-base font-semibold text-slate-900">${isEdit ? 'Redigera tillgång' : 'Ny tillgång i registret'}</h3>
              <button type="button" data-close-inv-reg-modals class="rounded p-1 text-slate-400 hover:bg-slate-100">✕</button>
            </div>
            <form id="admin-inv-asset-form" class="mt-4 space-y-3">
              <input type="hidden" name="id" value="${a.id || ''}">
              <div class="grid grid-cols-2 gap-3">
                <div class="col-span-2">
                  <label class="block text-xs font-medium text-slate-600">Namn *</label>
                  <input type="text" name="name" required value="${esc(a.name || '')}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm">
                </div>
                <div>
                  <label class="block text-xs font-medium text-slate-600">ISIN (12 tecken, valfri)</label>
                  <input type="text" name="isin" maxlength="12" value="${esc(a.isin || '')}" placeholder="SE0012673267" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm uppercase tabular-nums">
                </div>
                <div>
                  <label class="block text-xs font-medium text-slate-600">Ticker</label>
                  <input type="text" name="ticker" value="${esc(a.ticker || '')}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm uppercase">
                </div>
                <div>
                  <label class="block text-xs font-medium text-slate-600">Status</label>
                  <select name="status" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm">
                    ${['ACTIVE', 'WATCHLIST', 'INDIRECT_HOLDING', 'EXITED', 'DELISTED_FROZEN'].map((st) =>
                      `<option value="${st}" ${(a.status || 'WATCHLIST') === st ? 'selected' : ''}>${st}</option>`
                    ).join('')}
                  </select>
                </div>
                <div>
                  <label class="block text-xs font-medium text-slate-600">Typ</label>
                  <select name="asset_type" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm">
                    ${['STOCK', 'FUND', 'ETF', 'CERTIFICATE', 'BOND', 'CORPORATE_ACTION_SUB', 'OTHER'].map((t) =>
                      `<option value="${t}" ${(a.asset_type || 'STOCK') === t ? 'selected' : ''}>${t}</option>`
                    ).join('')}
                  </select>
                </div>
                <div>
                  <label class="block text-xs font-medium text-slate-600">Valuta</label>
                  <input type="text" name="currency" maxlength="3" required value="${esc(a.currency || 'SEK')}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm uppercase">
                </div>
                <div>
                  <label class="block text-xs font-medium text-slate-600">Land</label>
                  <input type="text" name="country" value="${esc(a.country || '')}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm">
                </div>
                <div>
                  <label class="block text-xs font-medium text-slate-600">Sektor</label>
                  <select name="sector_id" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm">
                    <option value="">Ingen</option>
                    ${sectors.map((sec) => `<option value="${sec.id}" ${Number(a.sector_id) === Number(sec.id) ? 'selected' : ''}>${esc(sec.name)}</option>`).join('')}
                  </select>
                </div>
                <div>
                  <label class="block text-xs font-medium text-slate-600">Kurssymbol</label>
                  <input type="text" name="price_symbol" value="${esc(a.price_symbol || '')}" placeholder="STO:BOL" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm">
                  <p class="mt-0.5 text-[10px] text-slate-400"><code>STO:BOL</code>, <code>NASDAQ:FLEX</code>, <code>005930.KS</code>, <code>AVANZA:&lt;id&gt;</code></p>
                </div>
                <div class="col-span-2">
                  <label class="block text-xs font-medium text-slate-600">Underliggande bolag (för certifikat)</label>
                  <select name="underlying_asset_id" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm">
                    <option value="">Ingen koppling</option>
                    ${state.invAssets.filter((x) => Number(x.id) !== Number(a.id)).map((x) =>
                      `<option value="${x.id}" ${Number(a.underlying_asset_id) === Number(x.id) ? 'selected' : ''}>${esc(x.name)} (${esc(x.status)})</option>`
                    ).join('')}
                  </select>
                </div>
              </div>
              <div class="flex justify-end gap-2 pt-3 border-t border-slate-100">
                <button type="button" data-close-inv-reg-modals class="rounded-lg border border-slate-300 bg-white px-3.5 py-2 text-xs font-semibold text-slate-700">Avbryt</button>
                <button type="submit" class="rounded-lg bg-teal-700 px-4 py-2 text-xs font-semibold text-white">Spara</button>
              </div>
            </form>
          </div>
        </div>
      `;
    }

    if (state.invSectorModal) {
      const s = state.invSectorModal.sector || {};
      const isEdit = state.invSectorModal.mode === 'edit';
      html += `
        <div class="fixed inset-0 z-40 flex items-center justify-center drawer-backdrop p-4">
          <div class="w-full max-w-md rounded-xl border border-slate-200 bg-white p-6 shadow-xl">
            <div class="flex items-center justify-between">
              <h3 class="text-base font-semibold text-slate-900">${isEdit ? 'Redigera sektor' : 'Ny familjesektor'}</h3>
              <button type="button" data-close-inv-reg-modals class="rounded p-1 text-slate-400 hover:bg-slate-100">✕</button>
            </div>
            <form id="admin-inv-sector-form" class="mt-4 space-y-3">
              <input type="hidden" name="id" value="${s.id || ''}">
              <div>
                <label class="block text-xs font-medium text-slate-600">Namn *</label>
                <input type="text" name="name" required value="${esc(s.name || '')}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm">
              </div>
              <div>
                <label class="block text-xs font-medium text-slate-600">Beskrivning</label>
                <input type="text" name="description" value="${esc(s.description || '')}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm">
              </div>
              <div class="flex justify-end gap-2 pt-3 border-t border-slate-100">
                <button type="button" data-close-inv-reg-modals class="rounded-lg border border-slate-300 bg-white px-3.5 py-2 text-xs font-semibold text-slate-700">Avbryt</button>
                <button type="submit" class="rounded-lg bg-teal-700 px-4 py-2 text-xs font-semibold text-white">Spara</button>
              </div>
            </form>
          </div>
        </div>
      `;
    }

    if (state.invKpiModal) {
      const sectors = state.invSectorsData.sectors || [];
      html += `
        <div class="fixed inset-0 z-40 flex items-center justify-center drawer-backdrop p-4">
          <div class="w-full max-w-md rounded-xl border border-slate-200 bg-white p-6 shadow-xl">
            <div class="flex items-center justify-between">
              <h3 class="text-base font-semibold text-slate-900">Ny KPI-definition</h3>
              <button type="button" data-close-inv-reg-modals class="rounded p-1 text-slate-400 hover:bg-slate-100">✕</button>
            </div>
            <form id="admin-inv-kpi-form" class="mt-4 space-y-3">
              <div>
                <label class="block text-xs font-medium text-slate-600">Sektor *</label>
                <select name="sector_id" required class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm">
                  ${sectors.map((sec) => `<option value="${sec.id}">${esc(sec.name)}</option>`).join('')}
                </select>
              </div>
              <div>
                <label class="block text-xs font-medium text-slate-600">KPI-namn *</label>
                <input type="text" name="name" required placeholder="t.ex. ARR-tillväxt" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm">
              </div>
              <div>
                <label class="block text-xs font-medium text-slate-600">Enhet</label>
                <input type="text" name="unit" value="%" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm">
              </div>
              <div>
                <label class="block text-xs font-medium text-slate-600">Extraktionshint för AI</label>
                <input type="text" name="extraction_hint" placeholder="Vad ska rapportanalysen leta efter?" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm">
              </div>
              <div class="flex justify-end gap-2 pt-3 border-t border-slate-100">
                <button type="button" data-close-inv-reg-modals class="rounded-lg border border-slate-300 bg-white px-3.5 py-2 text-xs font-semibold text-slate-700">Avbryt</button>
                <button type="submit" class="rounded-lg bg-teal-700 px-4 py-2 text-xs font-semibold text-white">Skapa KPI</button>
              </div>
            </form>
          </div>
        </div>
      `;
    }

    return html;
  }

  function bindInvRegistryEvents(container) {
    container.querySelectorAll('[data-inv-retry]').forEach((btn) => {
      btn.addEventListener('click', () => loadTabData(container));
    });

    container.querySelectorAll('[data-inv-subtab]').forEach((btn) => {
      btn.addEventListener('click', () => {
        state.invSubTab = btn.getAttribute('data-inv-subtab') || 'assets';
        render(container);
      });
    });

    container.querySelectorAll('[data-close-inv-reg-modals]').forEach((btn) => {
      btn.addEventListener('click', () => {
        state.invAssetModal = null;
        state.invSectorModal = null;
        state.invKpiModal = null;
        render(container);
      });
    });

    container.querySelector('#inv-reg-new-asset-btn')?.addEventListener('click', () => {
      state.invAssetModal = { mode: 'create', asset: { status: 'WATCHLIST', asset_type: 'STOCK', currency: 'SEK' } };
      render(container);
    });

    container.querySelectorAll('[data-inv-edit-asset]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const id = Number(btn.getAttribute('data-inv-edit-asset'));
        const found = state.invAssets.find((x) => Number(x.id) === id);
        if (found) {
          state.invAssetModal = { mode: 'edit', asset: found };
          render(container);
        }
      });
    });

    container.querySelectorAll('[data-inv-del-asset]').forEach((btn) => {
      btn.addEventListener('click', async () => {
        const id = Number(btn.getAttribute('data-inv-del-asset'));
        if (!window.confirm('Ta bort tillgången permanent?')) return;
        try {
          await window.MinEkonomiApp.apiFetch(`/api/investments/assets.php?id=${id}`, { method: 'DELETE' });
          window.MinEkonomiApp.toast('Tillgång borttagen.', 'success');
          await loadTabData(container);
        } catch (err) {
          window.MinEkonomiApp.toast(err.message || 'Kunde inte ta bort.', 'error');
        }
      });
    });

    container.querySelector('#admin-inv-asset-form')?.addEventListener('submit', async (e) => {
      e.preventDefault();
      const fd = new FormData(e.target);
      const isEdit = state.invAssetModal?.mode === 'edit';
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
        status: String(fd.get('status') || 'WATCHLIST'),
        asset_type: String(fd.get('asset_type') || 'STOCK'),
        currency: String(fd.get('currency') || 'SEK').trim().toUpperCase(),
        country: String(fd.get('country') || '').trim() || null,
        sector_id: fd.get('sector_id') ? Number(fd.get('sector_id')) : null,
        price_symbol: String(fd.get('price_symbol') || '').trim() || null,
        underlying_asset_id: fd.get('underlying_asset_id') ? Number(fd.get('underlying_asset_id')) : null,
      };
      if (isEdit) payload.id = Number(fd.get('id'));

      try {
        await window.MinEkonomiApp.apiFetch('/api/investments/assets.php', { method: isEdit ? 'PATCH' : 'POST', body: payload });
        state.invAssetModal = null;
        window.MinEkonomiApp.toast(isEdit ? 'Tillgång uppdaterad.' : 'Tillgång skapad.', 'success');
        await loadTabData(container);
      } catch (err) {
        window.MinEkonomiApp.toast(err.message || 'Kunde inte spara tillgång.', 'error');
      }
    });

    container.querySelectorAll('[data-hier-link]').forEach((btn) => {
      btn.addEventListener('click', async () => {
        const assetId = Number(btn.getAttribute('data-hier-link'));
        const sel = container.querySelector(`#hier-parent-${assetId}`);
        const parentId = sel && sel.value ? Number(sel.value) : null;
        if (!parentId) {
          window.MinEkonomiApp.toast('Välj en modertillgång först.', 'error');
          return;
        }
        try {
          await window.MinEkonomiApp.apiFetch('/api/investments/hierarchy.php', {
            method: 'POST',
            body: { asset_id: assetId, parent_asset_id: parentId },
          });
          window.MinEkonomiApp.toast('Tillgångar sammanlänkade och portföljen omräknad.', 'success');
          await loadTabData(container);
        } catch (err) {
          window.MinEkonomiApp.toast(err.message || 'Kunde inte länka tillgångar.', 'error');
        }
      });
    });

    container.querySelectorAll('[data-hier-unlink]').forEach((btn) => {
      btn.addEventListener('click', async () => {
        const assetId = Number(btn.getAttribute('data-hier-unlink'));
        try {
          await window.MinEkonomiApp.apiFetch('/api/investments/hierarchy.php', {
            method: 'POST',
            body: { asset_id: assetId, parent_asset_id: null },
          });
          window.MinEkonomiApp.toast('Länk borttagen och portföljen omräknad.', 'success');
          await loadTabData(container);
        } catch (err) {
          window.MinEkonomiApp.toast(err.message || 'Kunde inte lossa länk.', 'error');
        }
      });
    });

    container.querySelector('#inv-new-sector-btn')?.addEventListener('click', () => {
      state.invSectorModal = { mode: 'create', sector: {} };
      render(container);
    });

    container.querySelectorAll('[data-inv-edit-sector]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const id = Number(btn.getAttribute('data-inv-edit-sector'));
        const found = (state.invSectorsData.sectors || []).find((x) => Number(x.id) === id);
        if (found) {
          state.invSectorModal = { mode: 'edit', sector: found };
          render(container);
        }
      });
    });

    container.querySelectorAll('[data-inv-del-sector]').forEach((btn) => {
      btn.addEventListener('click', async () => {
        const id = Number(btn.getAttribute('data-inv-del-sector'));
        if (!window.confirm('Ta bort denna sektor?')) return;
        try {
          await window.MinEkonomiApp.apiFetch(`/api/admin/sectors.php?entity=sector&id=${id}`, { method: 'DELETE' });
          window.MinEkonomiApp.toast('Sektor borttagen.', 'success');
          await loadTabData(container);
        } catch (err) {
          window.MinEkonomiApp.toast(err.message || 'Kunde inte ta bort sektor.', 'error');
        }
      });
    });

    container.querySelector('#admin-inv-sector-form')?.addEventListener('submit', async (e) => {
      e.preventDefault();
      const fd = new FormData(e.target);
      const isEdit = state.invSectorModal?.mode === 'edit';
      const payload = {
        entity: 'sector',
        name: String(fd.get('name') || '').trim(),
        description: String(fd.get('description') || '').trim() || null,
      };
      if (isEdit) payload.id = Number(fd.get('id'));
      try {
        await window.MinEkonomiApp.apiFetch('/api/admin/sectors.php', { method: isEdit ? 'PATCH' : 'POST', body: payload });
        state.invSectorModal = null;
        window.MinEkonomiApp.toast(isEdit ? 'Sektor uppdaterad.' : 'Sektor skapad.', 'success');
        await loadTabData(container);
      } catch (err) {
        window.MinEkonomiApp.toast(err.message || 'Kunde inte spara sektor.', 'error');
      }
    });

    container.querySelector('#inv-new-kpi-btn')?.addEventListener('click', () => {
      state.invKpiModal = { mode: 'create' };
      render(container);
    });

    container.querySelector('#admin-inv-kpi-form')?.addEventListener('submit', async (e) => {
      e.preventDefault();
      const fd = new FormData(e.target);
      try {
        await window.MinEkonomiApp.apiFetch('/api/admin/sectors.php', {
          method: 'POST',
          body: {
            entity: 'kpi',
            sector_id: Number(fd.get('sector_id')),
            name: String(fd.get('name') || '').trim(),
            unit: String(fd.get('unit') || '%').trim(),
            extraction_hint: String(fd.get('extraction_hint') || '').trim(),
          },
        });
        state.invKpiModal = null;
        window.MinEkonomiApp.toast('KPI-definition skapad.', 'success');
        await loadTabData(container);
      } catch (err) {
        window.MinEkonomiApp.toast(err.message || 'Kunde inte spara KPI.', 'error');
      }
    });

    container.querySelectorAll('[data-inv-del-kpi]').forEach((btn) => {
      btn.addEventListener('click', async () => {
        const id = Number(btn.getAttribute('data-inv-del-kpi'));
        if (!window.confirm('Ta bort KPI-definitionen?')) return;
        try {
          await window.MinEkonomiApp.apiFetch(`/api/admin/sectors.php?entity=kpi&id=${id}`, { method: 'DELETE' });
          window.MinEkonomiApp.toast('KPI borttagen.', 'success');
          await loadTabData(container);
        } catch (err) {
          window.MinEkonomiApp.toast(err.message || 'Kunde inte ta bort KPI.', 'error');
        }
      });
    });

    container.querySelector('#inv-mkt-sync-btn')?.addEventListener('click', async () => {
      state.invBusy = true;
      render(container);
      try {
        const res = await window.MinEkonomiApp.apiFetch('/api/investments/market-status.php', { method: 'POST', body: { action: 'sync' } });
        const d = res.data || {};
        window.MinEkonomiApp.toast(`Kurssynk klar: ${d.assets_synced || 0} uppdaterade, ${d.fx_updated || 0} FX.`, 'success');
        await loadTabData(container);
      } catch (err) {
        window.MinEkonomiApp.toast(err.message || 'Kurssynk misslyckades.', 'error');
      } finally {
        state.invBusy = false;
        render(container);
      }
    });

    container.querySelector('#inv-mkt-backfill-btn')?.addEventListener('click', async () => {
      state.invBusy = true;
      render(container);
      try {
        const res = await window.MinEkonomiApp.apiFetch('/api/investments/market-status.php', { method: 'POST', body: { action: 'backfill_1y', range: '1y' } });
        const d = res.data || {};
        const fxDays = d.market_history?.fx_days_inserted || 0;
        window.MinEkonomiApp.toast(`1 års kursbackfill klar: ${d.inserted_days || 0} kursdagar för ${d.assets_count || 0} tillgångar${fxDays ? ` + ${fxDays} FX-kurser` : ''}.`, 'success');
        await loadTabData(container);
      } catch (err) {
        window.MinEkonomiApp.toast(err.message || 'Historikbackfill misslyckades.', 'error');
      } finally {
        state.invBusy = false;
        render(container);
      }
    });

    container.querySelector('#inv-mkt-snap-range')?.addEventListener('change', (ev) => {
      state.invSnapshotBackfillRange = ev.target.value === '3Y' ? '3Y' : '1Y';
    });

    container.querySelector('#inv-mkt-snap-backfill-btn')?.addEventListener('click', async () => {
      const range = state.invSnapshotBackfillRange === '3Y' ? '3Y' : '1Y';
      const label = range === '3Y' ? '3 år' : '1 år';
      state.invBusy = true;
      render(container);
      try {
        const res = await window.MinEkonomiApp.apiFetch('/api/investments/backfill-snapshots.php', {
          method: 'POST',
          body: { range, sync_history: true },
        });
        const d = res.data || {};
        const snap = d.snapshots || {};
        const days = snap.days_processed || 0;
        const written = (snap.snapshots_inserted || 0) + (snap.snapshots_updated || 0);
        const mkt = d.market_history || {};
        const omxDays = mkt.omxspi_days_inserted || 0;
        const fxDays = mkt.fx_days_inserted || 0;
        window.MinEkonomiApp.toast(
          `Portföljgraf (${label}) återskapad: ${days} dagar (${written} snapshots), ${omxDays} OMXSPI-kurser och ${fxDays} FX-kurser.`,
          'success'
        );
        await loadTabData(container);
      } catch (err) {
        window.MinEkonomiApp.toast(err.message || 'Kunde inte återskapa historisk portföljgraf.', 'error');
      } finally {
        state.invBusy = false;
        render(container);
      }
    });

    // Rapportverktyg & PDF (Fas 2.1b)
    container.querySelector('#inv-regen-all-pdfs-btn')?.addEventListener('click', async () => {
      state.invBusy = true;
      render(container);
      try {
        const res = await window.MinEkonomiApp.apiFetch('/api/reports/regenerate-all-pdfs.php', { method: 'POST', body: {} });
        state.invPdfBatchResult = res.data || null;
        window.MinEkonomiApp.toast(state.invPdfBatchResult?.message || 'PDF-regenerering klar.', 'success');
      } catch (err) {
        window.MinEkonomiApp.toast(err.message || 'Kunde inte regenerera PDF:er.', 'error');
      } finally {
        state.invBusy = false;
        render(container);
      }
    });

    container.querySelector('#inv-er-year')?.addEventListener('change', (e) => {
      state.invEasyReadFilter.year = e.target.value || '';
      loadTabData(container);
    });
    container.querySelector('#inv-er-quarter')?.addEventListener('change', (e) => {
      state.invEasyReadFilter.quarter = e.target.value || 'ALL';
      loadTabData(container);
    });
    container.querySelector('#inv-er-cancel-btn')?.addEventListener('click', () => {
      state.invEasyReadCancelRequested = true;
      window.MinEkonomiApp.toast('Avbryter efter pågående rapport…', 'info');
    });
    container.querySelector('#inv-er-start-btn')?.addEventListener('click', async () => {
      const queue = [...(state.invReportsData?.reports || [])];
      if (queue.length === 0) return;
      if (!window.confirm(`Skriva om ${queue.length} rapport(er) till lättläst svenska via MindStudio? Backup skapas före varje anrop.`)) return;
      state.invEasyReadRunning = true;
      state.invEasyReadCancelRequested = false;
      state.invEasyReadProgress = { current: 0, total: queue.length, logs: [] };
      render(container);

      for (const item of queue) {
        if (state.invEasyReadCancelRequested) {
          state.invEasyReadProgress.logs.unshift({ ok: false, text: 'Avbrutet av administratör.' });
          break;
        }
        try {
          const res = await window.MinEkonomiApp.apiFetch('/api/reports/rewrite-easyread.php', {
            method: 'POST',
            body: { report_id: Number(item.report_id || item.id) },
          });
          const msg = res?.data?.message || `${item.asset_name} (${item.quarter} ${item.year}): OK`;
          state.invEasyReadProgress.logs.unshift({ ok: true, text: `✓ ${msg}` });
        } catch (err) {
          state.invEasyReadProgress.logs.unshift({
            ok: false,
            text: `✕ ${item.asset_name} (${item.quarter} ${item.year}): ${err.message || 'Fel'}`,
          });
        }
        state.invEasyReadProgress.current += 1;
        render(container);
      }

      state.invEasyReadRunning = false;
      state.invEasyReadCancelRequested = false;
      await loadTabData(container);
    });

    // Nyheter & Veckobrev (Fas 2.1c)
    container.querySelector('#news-seed-defaults-btn')?.addEventListener('click', async () => {
      state.newsBusy = 'seed';
      render(container);
      try {
        const res = await window.MinEkonomiApp.apiFetch('/api/admin/news-sources.php', {
          method: 'POST',
          body: { action: 'seed_defaults' },
        });
        const d = res?.data || {};
        window.MinEkonomiApp.toast(d.inserted !== undefined ? `Standard-makroämnen laddade (${d.inserted} nya, ${d.skipped ?? 0} fanns redan).` : (d.message || 'Standard-makroämnen laddades.'), 'success');
        await loadTabData(container);
      } catch (err) {
        window.MinEkonomiApp.toast(err.message || 'Kunde inte ladda standard-makroämnen.', 'error');
      } finally {
        state.newsBusy = null;
        render(container);
      }
    });

    container.querySelector('#news-source-add-form')?.addEventListener('submit', async (e) => {
      e.preventDefault();
      const fd = new FormData(e.target);
      const sourceType = String(fd.get('source_type') || 'MACRO_TOPIC');
      const label = String(fd.get('label') || '').trim();
      const value = String(fd.get('value_url_or_topic') || '').trim();
      if (!label || !value) {
        window.MinEkonomiApp.toast('Ange både etikett och URL/ämne.', 'warning');
        return;
      }
      state.newsBusy = 'add-source';
      render(container);
      try {
        await window.MinEkonomiApp.apiFetch('/api/admin/news-sources.php', {
          method: 'POST',
          body: { source_type: sourceType, label, value_url_or_topic: value, is_active: true },
        });
        window.MinEkonomiApp.toast('Nyhetskälla sparad.', 'success');
        await loadTabData(container);
      } catch (err) {
        window.MinEkonomiApp.toast(err.message || 'Kunde inte spara källa.', 'error');
      } finally {
        state.newsBusy = null;
        render(container);
      }
    });

    container.querySelectorAll('[data-toggle-news-source]').forEach((btn) => {
      btn.addEventListener('click', async () => {
        const id = Number(btn.getAttribute('data-toggle-news-source'));
        const nextActive = btn.getAttribute('data-next-active') === '1';
        try {
          await window.MinEkonomiApp.apiFetch('/api/admin/news-sources.php', {
            method: 'PATCH',
            body: { id, is_active: nextActive },
          });
          await loadTabData(container);
        } catch (err) {
          window.MinEkonomiApp.toast(err.message || 'Kunde inte uppdatera källa.', 'error');
        }
      });
    });

    container.querySelectorAll('[data-delete-news-source]').forEach((btn) => {
      btn.addEventListener('click', async () => {
        const id = Number(btn.getAttribute('data-delete-news-source'));
        if (!window.confirm('Ta bort denna nyhetskälla?')) return;
        try {
          await window.MinEkonomiApp.apiFetch(`/api/admin/news-sources.php?id=${id}`, { method: 'DELETE' });
          window.MinEkonomiApp.toast('Nyhetskälla borttagen.', 'success');
          await loadTabData(container);
        } catch (err) {
          window.MinEkonomiApp.toast(err.message || 'Kunde inte ta bort källa.', 'error');
        }
      });
    });

    container.querySelector('#news-sweep-asset')?.addEventListener('change', (e) => {
      state.newsSweepAssetId = e.target.value || '';
    });
    container.querySelector('#news-sweep-lookback')?.addEventListener('change', (e) => {
      state.newsSweepLookback = Number(e.target.value) === 168 ? 168 : 48;
    });

    container.querySelector('#news-refresh-entities-btn')?.addEventListener('click', async () => {
      state.newsBusy = 'entities';
      render(container);
      try {
        const res = await window.MinEkonomiApp.apiFetch('/api/news/refresh-entities.php', {
          method: 'POST',
          body: { force: true },
        });
        const d = res?.data || {};
        state.newsLastResult = {
          ok: (d.failed ?? 0) === 0,
          text: d.message || `Bolagsprofiler kontrollerade: ${d.checked ?? 0} (${d.updated ?? 0} uppdaterade, ${d.skipped ?? 0} överhoppade, ${d.failed ?? 0} fel).`,
        };
        window.MinEkonomiApp.toast(state.newsLastResult.text, state.newsLastResult.ok ? 'success' : 'warning');
      } catch (err) {
        state.newsLastResult = { ok: false, text: err.message || 'Entitetsupptäckt misslyckades.' };
        window.MinEkonomiApp.toast(state.newsLastResult.text, 'error');
      } finally {
        state.newsBusy = null;
        render(container);
      }
    });

    container.querySelector('#news-run-sweep-btn')?.addEventListener('click', async () => {
      if (state.newsBusy) return;
      state.newsBusy = 'sweep';
      state.newsLastResult = null;
      render(container);
      try {
        const body = {
          lookback_hours: Number(state.newsSweepLookback) === 168 ? 168 : 48,
          refresh_missing_entities: true,
        };
        if (state.newsSweepAssetId && Number(state.newsSweepAssetId) > 0) {
          body.family_asset_id = Number(state.newsSweepAssetId);
        }
        const res = await window.MinEkonomiApp.apiFetch('/api/news/run-sweep.php', {
          method: 'POST',
          body,
        });
        const d = res?.data || {};
        state.newsLastResult = {
          ok: true,
          text: d.message || `Nyhetssvep klart: ${d.inserted_count ?? d.articles_inserted ?? 0} nya artiklar (${d.skipped_count ?? d.articles_skipped_duplicates ?? 0} överhoppade).`,
        };
        window.MinEkonomiApp.toast(state.newsLastResult.text, 'success');
      } catch (err) {
        state.newsLastResult = { ok: false, text: err.message || 'Nyhetssvepet misslyckades.' };
        window.MinEkonomiApp.toast(state.newsLastResult.text, 'error');
      } finally {
        state.newsBusy = null;
        render(container);
      }
    });

    container.querySelectorAll('input[name="news_recipient_mode"]').forEach((r) => {
      r.addEventListener('change', () => {
        const box = container.querySelector('#news-selected-members-box');
        if (box) box.classList.toggle('hidden', r.value !== 'SELECTED' || !r.checked);
      });
    });

    container.querySelector('#news-settings-form')?.addEventListener('submit', async (e) => {
      e.preventDefault();
      const fd = new FormData(e.target);
      const selectedIds = Array.from(e.target.querySelectorAll('input[name="recipient_user_ids"]:checked')).map((el) => Number(el.value));
      const payload = {
        news_sweep_enabled: fd.get('news_sweep_enabled') === 'on',
        newsletter_enabled: fd.get('newsletter_enabled') === 'on',
        recipient_mode: String(fd.get('news_recipient_mode') || 'ALL_ACTIVE'),
        recipient_user_ids: selectedIds,
      };
      state.newsBusy = 'settings';
      render(container);
      try {
        const res = await window.MinEkonomiApp.apiFetch('/api/news/newsletter-settings.php', {
          method: 'POST',
          body: payload,
        });
        state.newsSettings = res?.data || payload;
        window.MinEkonomiApp.toast('Nyhets- och veckobrevsinställningar sparade.', 'success');
      } catch (err) {
        window.MinEkonomiApp.toast(err.message || 'Kunde inte spara inställningar.', 'error');
      } finally {
        state.newsBusy = null;
        render(container);
      }
    });

    const runNewsletterAction = async (busyKey, body) => {
      state.newsBusy = busyKey;
      render(container);
      try {
        const res = await window.MinEkonomiApp.apiFetch('/api/news/run-newsletter.php', {
          method: 'POST',
          body,
        });
        const d = res?.data || {};
        const gen = d.generated || null;
        const sent = d.sent || null;
        let msg = d.message || 'Veckobrev klart.';
        if (gen && sent) {
          msg = `Veckobrev ${gen.year_week || ''} genererat och skickat till ${sent.sent_count ?? 0} mottagare (${sent.failed_count ?? 0} fel).`;
        } else if (gen) {
          msg = `Veckobrev ${gen.year_week || ''} genererat som förhandsvisning.`;
        } else if (sent) {
          msg = `Skickat till ${sent.sent_count ?? 0} mottagare (${sent.failed_count ?? 0} fel).`;
        }
        state.newsLastResult = { ok: true, text: msg };
        if ((gen?.html_preview || gen?.html_body) && busyKey === 'nl-preview') {
          state.newsPreviewHtml = gen.html_preview || gen.html_body;
        }
        if (gen) {
          state.newsLatestNewsletter = {
            ...(state.newsLatestNewsletter || {}),
            id: d.newsletter_id || gen.newsletter_id,
            year_week: gen.year_week || state.newsLatestNewsletter?.year_week || '',
            sent_at: sent?.sent_count > 0 && busyKey === 'nl-send' ? new Date().toISOString() : (state.newsLatestNewsletter?.sent_at || null),
          };
        } else if (sent?.sent_count > 0 && busyKey === 'nl-send' && state.newsLatestNewsletter) {
          state.newsLatestNewsletter.sent_at = new Date().toISOString();
        }
        window.MinEkonomiApp.toast(state.newsLastResult.text, 'success');
      } catch (err) {
        state.newsLastResult = { ok: false, text: err.message || 'Veckobrev misslyckades.' };
        window.MinEkonomiApp.toast(state.newsLastResult.text, 'error');
      } finally {
        state.newsBusy = null;
        render(container);
      }
    };

    container.querySelector('#news-nl-preview-btn')?.addEventListener('click', () => {
      runNewsletterAction('nl-preview', { preview_only: true, send_email: false, force_extra: true });
    });
    container.querySelector('#news-nl-test-btn')?.addEventListener('click', () => {
      runNewsletterAction('nl-test', { send_test_to_self: true, newsletter_id: state.newsLatestNewsletter?.id || undefined });
    });
    container.querySelector('#news-nl-send-btn')?.addEventListener('click', () => {
      if (!window.confirm('Skicka veckobrevet via e-post till familjens valda mottagare?')) return;
      runNewsletterAction('nl-send', { send_email: true, force_extra: true });
    });

    // Globala importmallar & delning (SYSTEM_ADMIN)
    container.querySelectorAll('[data-gip-toggle]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const key = btn.getAttribute('data-gip-toggle') || '';
        if (!key) return;
        state.globalImportExpanded[key] = !state.globalImportExpanded[key];
        render(container);
      });
    });
    container.querySelectorAll('[data-gip-promote]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const id = Number(btn.getAttribute('data-gip-promote') || 0);
        const list = state.globalImportData?.promotable_family_profiles || [];
        const profile = list.find((p) => Number(p.id) === id);
        if (profile) {
          state.globalPromoteModal = { profile };
          render(container);
        }
      });
    });
    container.querySelector('#gip-modal-cancel')?.addEventListener('click', () => {
      state.globalPromoteModal = null;
      render(container);
    });
    container.querySelector('#gip-modal-confirm')?.addEventListener('click', async () => {
      const m = state.globalPromoteModal;
      if (!m || state.globalImportBusy) return;
      state.globalImportBusy = true;
      render(container);
      try {
        const res = await window.MinEkonomiApp.apiFetch('/api/admin/import-profiles.php', {
          method: 'POST',
          body: {
            action: 'promote_to_global',
            source_profile_id: Number(m.profile.id),
          },
        });
        const rd = res?.data || {};
        const nMaps = Number(rd.promoted_type_mappings_count || 0);
        const msg = rd.merged_into_existing
          ? `Typmappningar slogs ihop med befintlig global mall (${nMaps} uppdaterade).`
          : `Mallen befordrades till global systemmall (${nMaps} typmappningar delade).`;
        window.MinEkonomiApp.toast(msg, 'success');
        state.globalPromoteModal = null;
        await loadTabData(container);
      } catch (err) {
        window.MinEkonomiApp.toast(err.message || 'Kunde inte befordra importmallen.', 'error');
      } finally {
        state.globalImportBusy = false;
        render(container);
      }
    });
    container.querySelector('#news-preview-close-btn')?.addEventListener('click', () => {
      state.newsPreviewHtml = null;
      render(container);
    });
  }

  function renderNewsPanelError(key) {
    const err = state.newsErrors?.[key];
    if (!err) return '';
    return `
      <div class="rounded-lg border border-amber-200 bg-amber-50 px-3.5 py-2.5 text-xs text-amber-900">
        <strong>Delpanel kunde inte laddas:</strong> ${esc(err.message)}
        ${err.errorId ? `<span class="ml-1 font-mono text-[11px] text-amber-700">(${esc(err.errorId)})</span>` : ''}
      </div>
    `;
  }

  function renderNewsNewsletterTab() {
    const sources = Array.isArray(state.newsSources) ? state.newsSources : [];
    const settings = state.newsSettings || {
      news_sweep_enabled: false,
      newsletter_enabled: false,
      recipient_mode: 'ALL_ACTIVE',
      recipient_user_ids: [],
    };
    const members = Array.isArray(state.newsFamilyMembers) ? state.newsFamilyMembers : [];
    const selIds = Array.isArray(settings.recipient_user_ids) ? settings.recipient_user_ids.map(Number) : [];
    const latest = state.newsLatestNewsletter;
    const busy = state.newsBusy;

    return `
      <div class="space-y-5">
        ${state.newsLastResult ? `
          <div class="rounded-lg border ${state.newsLastResult.ok ? 'border-emerald-200 bg-emerald-50 text-emerald-900' : 'border-rose-200 bg-rose-50 text-rose-900'} px-4 py-2.5 text-xs font-medium">
            ${esc(state.newsLastResult.text)}
          </div>
        ` : ''}

        <!-- Panel 1: Nyhetskällor & Makroämnen -->
        <div class="rounded-xl border border-slate-200 bg-white p-5 space-y-4">
          ${renderNewsPanelError('sources')}
          <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
              <h3 class="text-sm font-semibold text-slate-900">1. Nyhetskällor &amp; Makroämnen</h3>
              <p class="mt-0.5 text-xs text-slate-500">Obligatoriska käll-URL:er och makroteman som ingår i familjens dagliga nyhetssvep.</p>
            </div>
            <button type="button" id="news-seed-defaults-btn" ${busy ? 'disabled' : ''} class="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50 disabled:opacity-50">
              ${busy === 'seed' ? 'Laddar…' : 'Ladda standard-makroämnen'}
            </button>
          </div>

          <form id="news-source-add-form" class="grid grid-cols-12 gap-2.5 items-end rounded-lg border border-slate-200 bg-slate-50/70 p-3">
            <div class="col-span-3">
              <label class="block text-[11px] font-medium text-slate-600">Typ</label>
              <select name="source_type" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs">
                <option value="MACRO_TOPIC">Makroämne</option>
                <option value="MANDATORY_URL">Obligatorisk URL</option>
              </select>
            </div>
            <div class="col-span-3">
              <label class="block text-[11px] font-medium text-slate-600">Etikett</label>
              <input type="text" name="label" required placeholder="T.ex. Riksbanken & räntor" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs">
            </div>
            <div class="col-span-4">
              <label class="block text-[11px] font-medium text-slate-600">URL eller makroämne</label>
              <input type="text" name="value_url_or_topic" required placeholder="https://... eller sökämne" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs">
            </div>
            <div class="col-span-2">
              <button type="submit" ${busy ? 'disabled' : ''} class="w-full rounded-lg bg-teal-700 px-3 py-1.5 text-xs font-semibold text-white hover:bg-teal-800 disabled:opacity-50">Lägg till</button>
            </div>
          </form>

          <div class="overflow-x-auto rounded-lg border border-slate-200">
            <table class="min-w-full divide-y divide-slate-200 text-xs">
              <thead class="bg-slate-50 text-[11px] font-medium uppercase tracking-wider text-slate-500">
                <tr>
                  <th class="px-3.5 py-2 text-left">Typ</th>
                  <th class="px-3.5 py-2 text-left">Etikett</th>
                  <th class="px-3.5 py-2 text-left">Värde</th>
                  <th class="px-3.5 py-2 text-center">Status</th>
                  <th class="px-3.5 py-2 text-right">Åtgärd</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-slate-100 bg-white">
                ${sources.length === 0 ? '<tr><td colspan="5" class="px-4 py-5 text-center text-slate-400">Inga källor tillagda ännu. Klicka på "Ladda standard-makroämnen" för en snabbstart.</td></tr>' : sources.map((src) => {
                  const active = Number(src.is_active) === 1 || src.is_active === true;
                  return `
                    <tr>
                      <td class="px-3.5 py-2"><span class="rounded border px-1.5 py-0.5 text-[10px] font-semibold ${src.source_type === 'MANDATORY_URL' ? 'border-blue-200 bg-blue-50 text-blue-700' : 'border-violet-200 bg-violet-50 text-violet-700'}">${src.source_type === 'MANDATORY_URL' ? 'URL' : 'Makro'}</span></td>
                      <td class="px-3.5 py-2 font-medium text-slate-900">${esc(src.label)}</td>
                      <td class="px-3.5 py-2 text-slate-600 max-w-xs truncate">${esc(src.value_url_or_topic)}</td>
                      <td class="px-3.5 py-2 text-center">
                        <button type="button" data-toggle-news-source="${src.id}" data-next-active="${active ? '0' : '1'}" class="rounded-full px-2 py-0.5 text-[10px] font-semibold ${active ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-slate-100 text-slate-500 border border-slate-200'}">
                          ${active ? 'Aktiv' : 'Pausad'}
                        </button>
                      </td>
                      <td class="px-3.5 py-2 text-right">
                        <button type="button" data-delete-news-source="${src.id}" class="text-rose-600 hover:underline font-medium">Ta bort</button>
                      </td>
                    </tr>
                  `;
                }).join('')}
              </tbody>
            </table>
          </div>
        </div>

        <!-- Panel 2: Entitetsupptäckt & Nyhetssvep -->
        <div class="rounded-xl border border-slate-200 bg-white p-5 space-y-4">
          ${renderNewsPanelError('settings')}
          <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
              <h3 class="text-sm font-semibold text-slate-900">2. Entitetsupptäckt &amp; Dagligt Nyhetssvep</h3>
              <p class="mt-0.5 text-xs text-slate-500">Bygger sökprofiler (VD, styrelse, dotterbolag, makro) för aktiva/bevakade aktier och kör manuellt nyhetssvep.</p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
              <select id="news-sweep-asset" ${busy ? 'disabled' : ''} title="Välj omfattning för manuellt nyhetssvep"
                class="max-w-[260px] rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs disabled:opacity-60">
                <option value="" ${!state.newsSweepAssetId ? 'selected' : ''}>Alla innehav (batchar om upp till 4 bolag)</option>
                ${(state.newsSweepAssets || []).map((a) => {
                  const st = String(a.status || '').toUpperCase();
                  const stLbl = st === 'WATCHLIST' ? 'Bevakning' : (st === 'INDIRECT_HOLDING' ? 'Indirekt' : 'Aktiv');
                  return `<option value="${a.id}" ${String(state.newsSweepAssetId) === String(a.id) ? 'selected' : ''}>${esc(a.name)}${a.ticker ? ' (' + esc(a.ticker) + ')' : ''} · ${stLbl}</option>`;
                }).join('')}
              </select>
              <select id="news-sweep-lookback" ${busy ? 'disabled' : ''} title="Välj tidsperiod för nyhetssvepet"
                class="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs disabled:opacity-60">
                <option value="48" ${Number(state.newsSweepLookback) === 48 ? 'selected' : ''}>48 timmar (standard)</option>
                <option value="168" ${Number(state.newsSweepLookback) === 168 ? 'selected' : ''}>7 dagar</option>
              </select>
              <button type="button" id="news-refresh-entities-btn" ${busy ? 'disabled' : ''} class="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50 disabled:opacity-50">
                ${busy === 'entities' ? 'Uppdaterar…' : 'Uppdatera bolagsprofiler'}
              </button>
              <button type="button" id="news-run-sweep-btn" ${busy ? 'disabled' : ''} class="rounded-lg bg-teal-700 px-3.5 py-1.5 text-xs font-semibold text-white hover:bg-teal-800 disabled:opacity-50 whitespace-nowrap">
                ${busy === 'sweep' ? esc((() => {
                  const p = Number(state.newsSweepLookback) === 168 ? '7 dagar' : '48 timmar';
                  const sel = (state.newsSweepAssets || []).find((a) => String(a.id) === String(state.newsSweepAssetId));
                  return sel
                    ? `Kör nyhetssvep för ${sel.name}${sel.ticker ? ' (' + sel.ticker + ')' : ''} (${p})…`
                    : `Kör nyhetssvep för alla innehav (${p})…`;
                })()) : 'Kör nyhetssvep nu'}
              </button>
            </div>
          </div>
        </div>

        <!-- Panel 3: Fredags-veckobrev & Mottagare -->
        <div class="rounded-xl border border-slate-200 bg-white p-5 space-y-4">
          ${renderNewsPanelError('members')}
          ${renderNewsPanelError('newsletters')}
          <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
              <h3 class="text-sm font-semibold text-slate-900">3. Fredags-veckobrev &amp; Automatik</h3>
              <p class="mt-0.5 text-xs text-slate-500">Styr opt-in för cron-skript (dagligt nyhetssvep och fredags-veckobrev kl. 08:00 CET/CEST) samt mottagare.</p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
              <button type="button" id="news-nl-preview-btn" ${busy ? 'disabled' : ''} class="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50 disabled:opacity-50">
                ${busy === 'nl-preview' ? 'Genererar…' : 'Generera / Förhandsgranska'}
              </button>
              <button type="button" id="news-nl-test-btn" ${busy ? 'disabled' : ''} class="rounded-lg border border-teal-200 bg-teal-50 px-3 py-1.5 text-xs font-semibold text-teal-800 hover:bg-teal-100 disabled:opacity-50">
                ${busy === 'nl-test' ? 'Skickar…' : 'Skicka test till mig'}
              </button>
              <button type="button" id="news-nl-send-btn" ${busy ? 'disabled' : ''} class="rounded-lg bg-slate-900 px-3.5 py-1.5 text-xs font-semibold text-white hover:bg-slate-800 disabled:opacity-50">
                ${busy === 'nl-send' ? 'Skickar…' : 'Skicka veckobrev'}
              </button>
            </div>
          </div>

          <form id="news-settings-form" class="space-y-4 rounded-lg border border-slate-200 bg-slate-50/70 p-4 text-xs">
            <div class="grid grid-cols-2 gap-4">
              <label class="flex items-start gap-2.5 cursor-pointer">
                <input type="checkbox" name="news_sweep_enabled" ${settings.news_sweep_enabled ? 'checked' : ''} class="mt-0.5 rounded border-slate-300 text-teal-700">
                <span>
                  <strong class="block text-slate-900">Aktivera dagligt automatiskt nyhetssvep</strong>
                  <span class="text-slate-500">Körs av <code>cron/daily_news.php</code> för denna familj.</span>
                </span>
              </label>
              <label class="flex items-start gap-2.5 cursor-pointer">
                <input type="checkbox" name="newsletter_enabled" ${settings.newsletter_enabled ? 'checked' : ''} class="mt-0.5 rounded border-slate-300 text-teal-700">
                <span>
                  <strong class="block text-slate-900">Aktivera automatiskt fredags-veckobrev</strong>
                  <span class="text-slate-500">Körs av <code>cron/weekly_newsletter.php</code> fredagar kl. 08:00.</span>
                </span>
              </label>
            </div>

            <div class="border-t border-slate-200 pt-3 space-y-2">
              <div class="font-semibold text-slate-800">Mottagare av veckobrev</div>
              <div class="flex flex-wrap gap-5">
                <label class="inline-flex items-center gap-2 cursor-pointer">
                  <input type="radio" name="news_recipient_mode" value="ALL_ACTIVE" ${settings.recipient_mode !== 'SELECTED' ? 'checked' : ''} class="border-slate-300 text-teal-700">
                  Alla aktiva familjemedlemmar
                </label>
                <label class="inline-flex items-center gap-2 cursor-pointer">
                  <input type="radio" name="news_recipient_mode" value="SELECTED" ${settings.recipient_mode === 'SELECTED' ? 'checked' : ''} class="border-slate-300 text-teal-700">
                  Utvalda familjemedlemmar
                </label>
              </div>
              <div id="news-selected-members-box" class="mt-2 flex flex-wrap gap-3 ${settings.recipient_mode === 'SELECTED' ? '' : 'hidden'}">
                ${members.length === 0 ? '<span class="text-slate-400">Inga aktiva medlemmar hittades.</span>' : members.map((m) => `
                  <label class="inline-flex items-center gap-1.5 rounded border border-slate-200 bg-white px-2.5 py-1">
                    <input type="checkbox" name="recipient_user_ids" value="${m.user_id || m.id}" ${selIds.includes(Number(m.user_id || m.id)) ? 'checked' : ''} class="rounded border-slate-300 text-teal-700">
                    <span>${esc(m.display_name || m.full_name || m.email)} <span class="text-slate-400">(${esc(m.email)})</span></span>
                  </label>
                `).join('')}
              </div>
            </div>

            <div class="flex items-center justify-between pt-2">
              <span class="text-[11px] text-slate-500">
                ${latest ? `Senaste sparade veckobrev: <strong>${esc(latest.year_week)}</strong> (${latest.sent_at ? 'Skickat ' + esc(String(latest.sent_at).slice(0, 16)) : 'Ej utskickat'})` : 'Inget veckobrev genererat ännu.'}
              </span>
              <button type="submit" ${busy ? 'disabled' : ''} class="rounded-lg bg-teal-700 px-4 py-1.5 text-xs font-semibold text-white hover:bg-teal-800 disabled:opacity-50">
                ${busy === 'settings' ? 'Sparar…' : 'Spara inställningar'}
              </button>
            </div>
          </form>

          ${state.newsPreviewHtml ? `
            <div class="rounded-lg border border-slate-200 overflow-hidden">
              <div class="flex items-center justify-between bg-slate-100 px-3.5 py-2 text-xs font-semibold text-slate-800">
                <span>Förhandsvisning av e-postHTML</span>
                <button type="button" id="news-preview-close-btn" class="text-slate-500 hover:text-slate-900">Stäng ✕</button>
              </div>
              <iframe title="Förhandsvisning veckobrev" sandbox="" class="h-96 w-full bg-white" srcdoc="${esc(state.newsPreviewHtml)}"></iframe>
            </div>
          ` : ''}
        </div>
      </div>
    `;
  }

  function renderRulesTab() {
    const recatBanner = window.MinEkonomiRecategorizeModal
      ? window.MinEkonomiRecategorizeModal.renderResultBanner(state.lastRecategorizeResult, 'dismiss-admin-recat-banner')
      : '';

    return `
      <div class="space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white p-4">
          <form id="rules-search-form" class="flex flex-wrap items-center gap-2">
            <input type="text" id="rules-search-input" value="${esc(state.ruleSearch)}" placeholder="Sök mönster, kategori eller konto…"
              class="w-72 rounded-lg border border-slate-300 px-3 py-1.5 text-sm focus:border-teal-600 focus:outline-none">
            <select id="rules-account-filter" class="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm text-slate-900 focus:border-teal-600 focus:outline-none">
              <option value="" ${state.ruleAccountFilter === '' ? 'selected' : ''}>Alla regler</option>
              <option value="global" ${state.ruleAccountFilter === 'global' ? 'selected' : ''}>Endast alla konton (generella)</option>
              ${state.accounts.map((a) => `
                <option value="${a.id}" ${String(state.ruleAccountFilter) === String(a.id) ? 'selected' : ''}>${esc(a.display_name)}${a.account_number_masked ? ' (' + esc(a.account_number_masked) + ')' : ''}</option>
              `).join('')}
            </select>
            <button type="submit" class="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50">Sök</button>
          </form>
          <div class="flex flex-wrap items-center gap-2">
            <button type="button" id="admin-recategorize-btn" class="rounded-lg border border-teal-300 bg-teal-50 px-3.5 py-2 text-xs font-semibold text-teal-800 hover:bg-teal-100">
              Kör om regler på transaktioner
            </button>
            <button type="button" id="add-rule-btn" class="rounded-lg bg-teal-700 px-4 py-2 text-xs font-semibold text-white hover:bg-teal-800">
              + Ny kategoriseringsregel
            </button>
          </div>
        </div>

        ${recatBanner}

        <div class="overflow-hidden rounded-xl border border-slate-200 bg-white">
          ${state.rules.length === 0 ? `
            <div class="p-10 text-center text-sm text-slate-500">Inga kategoriseringsregler hittades.</div>
          ` : `
            <table class="min-w-full divide-y divide-slate-200 text-sm">
              <thead class="bg-slate-50 text-xs font-medium uppercase tracking-wider text-slate-500">
                <tr>
                  <th class="px-4 py-3 text-right">Prio</th>
                  <th class="px-4 py-3 text-left">Mönster</th>
                  <th class="px-4 py-3 text-left">Kontext (Konto / Belopp / Mån)</th>
                  <th class="px-4 py-3 text-left">Målkategori</th>
                  <th class="px-4 py-3 text-left">Flaggor</th>
                  <th class="px-4 py-3 text-right">Träffar</th>
                  <th class="px-4 py-3 text-right">Åtgärder</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-slate-100">
                ${state.rules.map((r) => {
                  const isPair = r.rule_mode === 'PAIR_BY_AMOUNT';
                  const winDays = Number(r.pair_window_days || 0);
                  const accountLabel = r.account_display_name
                    ? `${r.account_display_name}${r.account_number_masked ? ' (' + r.account_number_masked + ')' : ''}`
                    : '';
                  const ctxParts = [];
                  if (isPair) {
                    ctxParts.push(winDays === 0 ? 'Samma dag' : `±${winDays} dagar`);
                  }
                  if (r.min_amount !== null || r.max_amount !== null) {
                    ctxParts.push(`${r.min_amount ?? '0'}–${r.max_amount ?? '∞'} kr`);
                  }
                  if (r.month_mask) ctxParts.push('Säsongsmask');
                  const accountBadgeHtml = accountLabel
                    ? `<span class="inline-flex items-center rounded-full border border-sky-200 bg-sky-50 px-2 py-0.5 text-[10px] font-semibold text-sky-800">Konto: ${esc(accountLabel)}</span>`
                    : `<span class="text-slate-400">Alla konton</span>`;
                  const ctxCellHtml = `<div class="flex flex-wrap items-center gap-1.5">${accountBadgeHtml}${ctxParts.length ? `<span class="text-slate-600">${esc(ctxParts.join(' · '))}</span>` : ''}</div>`;
                  const catCellHtml = isPair
                    ? `<div class="space-y-0.5">
                        <div><span class="font-semibold text-teal-800">Störst:</span> <span class="font-medium text-slate-900">${esc(r.category_name)}</span> <span class="text-slate-400">(${esc(r.group_name)})</span></div>
                        <div><span class="font-semibold text-slate-700">Lägst:</span> <span class="font-medium text-slate-900">${esc(r.secondary_category_name || '—')}</span>${r.secondary_group_name ? ` <span class="text-slate-400">(${esc(r.secondary_group_name)})</span>` : ''}</div>
                      </div>`
                    : `<span class="font-medium text-slate-900">${esc(r.category_name)}</span>
                       <span class="text-slate-400">(${esc(r.group_name)})</span>`;
                  return `
                    <tr class="hover:bg-slate-50/70 ${!r.is_active ? 'opacity-50' : ''}">
                      <td class="px-4 py-2.5 text-right text-xs font-semibold tabular-nums text-slate-600">${r.priority}</td>
                      <td class="px-4 py-2.5">
                        <span class="font-medium text-slate-900">${esc(r.pattern)}</span>
                        <span class="ml-1.5 rounded bg-slate-100 px-1.5 py-0.5 text-[10px] font-medium text-slate-600">${esc(r.match_type)}</span>
                      </td>
                      <td class="px-4 py-2.5 text-xs text-slate-600 tabular-nums">${ctxCellHtml}</td>
                      <td class="px-4 py-2.5 text-xs">${catCellHtml}</td>
                      <td class="px-4 py-2.5">
                        <div class="flex flex-wrap gap-1">
                          ${isPair ? '<span class="rounded-full bg-teal-50 border border-teal-200 px-2 py-0.5 text-[10px] font-semibold text-teal-800">Parregel</span>' : ''}
                          ${r.always_review ? '<span class="rounded-full bg-amber-50 border border-amber-200 px-2 py-0.5 text-[10px] font-semibold text-amber-800">always_review</span>' : ''}
                        </div>
                      </td>
                      <td class="px-4 py-2.5 text-right text-xs tabular-nums text-slate-500">${r.hit_count}</td>
                      <td class="px-4 py-2.5 text-right whitespace-nowrap">
                        <button type="button" data-edit-rule="${r.id}" class="text-xs font-semibold text-teal-700 hover:text-teal-900 mr-2">Redigera</button>
                        <button type="button" data-delete-rule="${r.id}" class="text-xs font-semibold text-rose-600 hover:text-rose-800">Radera</button>
                      </td>
                    </tr>
                  `;
                }).join('')}
              </tbody>
            </table>
          `}
        </div>
      </div>
    `;
  }

  function renderRuleModal() {
    const m = state.ruleModal;
    if (!m) return '';
    const r = m.rule || {};
    const months = ['Jan', 'Feb', 'Mar', 'Apr', 'Maj', 'Jun', 'Jul', 'Aug', 'Sep', 'Okt', 'Nov', 'Dec'];
    const mask = Number(r.month_mask || 0);
    const isPair = r.rule_mode === 'PAIR_BY_AMOUNT';
    const catOptions = (selectedId, fallbackName = null) => {
      let foundSelected = false;
      const groupsHtml = state.categoriesTree.map((g) => {
        const activeCats = (g.categories || []).filter((c) => c.is_active !== false);
        if (activeCats.length === 0) return '';
        return `
          <optgroup label="${esc(g.name)}">
            ${activeCats.map((c) => {
              const sel = Number(selectedId) === Number(c.id);
              if (sel) foundSelected = true;
              return `<option value="${c.id}" ${sel ? 'selected' : ''}>${esc(c.name)}</option>`;
            }).join('')}
          </optgroup>
        `;
      }).join('');
      const fallbackHtml = selectedId && !foundSelected && fallbackName
        ? `<option value="${esc(selectedId)}" selected disabled>${esc(fallbackName)} (Inaktiv — välj aktiv)</option>`
        : '';
      return fallbackHtml + groupsHtml;
    };

    return `
      <div class="fixed inset-0 z-40 flex items-center justify-center bg-slate-900/40 p-4">
        <div class="w-full max-w-xl max-h-[90vh] overflow-y-auto rounded-xl border border-slate-200 bg-white p-6 shadow-xl">
          <h3 class="text-base font-semibold text-slate-900">${m.mode === 'edit' ? 'Redigera kategoriseringsregel' : 'Ny kategoriseringsregel'}</h3>
          <form id="admin-rule-form" class="mt-4 space-y-3.5">
            <div>
              <label class="block text-xs font-medium text-slate-600">Regeltyp</label>
              <select name="rule_mode" id="admin-rule-mode-select" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm">
                <option value="SINGLE" ${!isPair ? 'selected' : ''}>Enkel regel</option>
                <option value="PAIR_BY_AMOUNT" ${isPair ? 'selected' : ''}>Parregel (största / lägre belopp)</option>
              </select>
            </div>

            <div class="grid grid-cols-4 gap-3">
              <div>
                <label class="block text-xs font-medium text-slate-600">Prioritet (lägst först)</label>
                <input type="number" name="priority" value="${esc(r.priority ?? 100)}" min="1" max="65000" required
                  class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm tabular-nums">
              </div>
              <div>
                <label class="block text-xs font-medium text-slate-600">Matchning</label>
                <select name="match_type" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm">
                  ${['CONTAINS', 'STARTS_WITH', 'EXACT', 'REGEX'].map((mt) => `
                    <option value="${mt}" ${r.match_type === mt ? 'selected' : ''}>${mt}</option>
                  `).join('')}
                </select>
              </div>
              <div class="col-span-2">
                <label class="block text-xs font-medium text-slate-600">Mönster / Nyckelord</label>
                <input type="text" name="pattern" value="${esc(r.pattern || '')}" required placeholder="T.ex. Fortum Markets AB"
                  class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm">
              </div>
            </div>

            <div class="grid grid-cols-2 gap-3">
              <div>
                <label id="admin-rule-primary-cat-label" class="block text-xs font-medium text-slate-600">${isPair ? 'Kategori för största beloppet' : 'Målkategori'}</label>
                <select name="target_category_id" required class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm">
                  <option value="">Välj kategori…</option>
                  ${catOptions(r.target_category_id, r.category_name)}
                </select>
              </div>
              <div>
                <label class="block text-xs font-medium text-slate-600">Konto (valfritt)</label>
                <select name="account_id" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm">
                  <option value="">Alla konton</option>
                  ${state.accounts.map((a) => `
                    <option value="${a.id}" ${Number(r.account_id) === Number(a.id) ? 'selected' : ''}>${esc(a.display_name)}${a.account_number_masked ? ' (' + esc(a.account_number_masked) + ')' : ''}</option>
                  `).join('')}
                </select>
              </div>
            </div>

            <div id="admin-rule-pair-fields" class="grid grid-cols-3 gap-3 rounded-lg border border-teal-200 bg-teal-50/50 p-3 ${isPair ? '' : 'hidden'}">
              <div class="col-span-2">
                <label class="block text-xs font-medium text-teal-900">Kategori för lägre beloppet</label>
                <select name="secondary_category_id" id="admin-rule-secondary-cat-select" ${isPair ? 'required' : ''} class="mt-1 w-full rounded-lg border border-teal-300 bg-white px-2.5 py-1.5 text-sm">
                  <option value="">Välj kategori…</option>
                  ${catOptions(r.secondary_category_id, r.secondary_category_name)}
                </select>
              </div>
              <div>
                <label class="block text-xs font-medium text-teal-900">Tidsfönster (dagar)</label>
                <input type="number" name="pair_window_days" id="admin-rule-pair-window-input" value="${esc(r.pair_window_days ?? 0)}" min="0" max="14"
                  class="mt-1 w-full rounded-lg border border-teal-300 bg-white px-3 py-1.5 text-sm tabular-nums">
              </div>
              <p class="col-span-3 text-[11px] text-teal-800">0 = samma datum, 3 = inom ±3 dagar. Om endast 1 eller fler än 2 rader matchar, eller om beloppen är lika stora, faller transaktionerna vidare.</p>
            </div>

            <div class="grid grid-cols-2 gap-3">
              <div>
                <label class="block text-xs font-medium text-slate-600">Min belopp (valfri, kr)</label>
                <input type="text" name="min_amount" value="${esc(r.min_amount ?? '')}" placeholder="T.ex. 1500"
                  class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm tabular-nums">
              </div>
              <div>
                <label class="block text-xs font-medium text-slate-600">Max belopp (valfri, kr)</label>
                <input type="text" name="max_amount" value="${esc(r.max_amount ?? '')}" placeholder="T.ex. 8000"
                  class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm tabular-nums">
              </div>
            </div>

            <div>
              <label class="block text-xs font-medium text-slate-600 mb-1">Månadsmask (valfri — lämna tom för alla månader)</label>
              <div class="flex flex-wrap gap-2">
                ${months.map((lbl, idx) => `
                  <label class="inline-flex items-center gap-1 text-xs text-slate-700">
                    <input type="checkbox" data-rule-month="${idx}" ${(mask & (1 << idx)) !== 0 ? 'checked' : ''} class="rounded border-slate-300 text-teal-700">
                    ${lbl}
                  </label>
                `).join('')}
              </div>
            </div>

            <div class="flex flex-wrap gap-4 pt-1">
              <label class="flex items-center gap-2 text-xs font-medium text-slate-700">
                <input type="checkbox" name="always_review" ${r.always_review ? 'checked' : ''} class="rounded border-slate-300 text-amber-600">
                Kräv manuell granskning (always_review)
              </label>
              <label class="flex items-center gap-2 text-xs font-medium text-slate-700">
                <input type="checkbox" name="is_active" ${r.is_active !== false ? 'checked' : ''} class="rounded border-slate-300 text-teal-700">
                Aktiv regel
              </label>
            </div>

            <div class="flex justify-end gap-2 pt-3">
              <button type="button" id="close-rule-modal" class="rounded-lg border border-slate-300 bg-white px-3.5 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50">Avbryt</button>
              <button type="submit" class="rounded-lg bg-teal-700 px-4 py-2 text-xs font-semibold text-white hover:bg-teal-800">Spara regel</button>
            </div>
          </form>
        </div>
      </div>
    `;
  }

  function renderGlobalImportProfilesTab() {
    if (state.globalImportError) {
      return `<div class="rounded-xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-800">
        <strong>Kunde inte ladda globala importmallar:</strong> ${esc(state.globalImportError.message)}
        ${state.globalImportError.errorId ? `<div class="mt-1 text-xs font-mono text-rose-600">Fel-ID: ${esc(state.globalImportError.errorId)}</div>` : ''}
      </div>`;
    }
    const data = state.globalImportData || { global_profiles: [], promotable_family_profiles: [] };
    const globals = data.global_profiles || [];
    const candidates = data.promotable_family_profiles || [];

    const renderProfileDetails = (p, isGlobal) => {
      const pJson = isGlobal ? (p.profile_json || {}) : (p.sanitized_profile_json || {});
      const colMap = pJson.column_map || {};
      const colEntries = Object.entries(colMap);
      const tMaps = p.type_mappings || [];
      return `
        <div class="mt-3 border-t border-slate-200 pt-3 grid grid-cols-2 gap-4 text-xs">
          <div>
            <div class="font-semibold text-slate-700 mb-1.5">Kolumnmappning (${colEntries.length})</div>
            ${colEntries.length === 0 ? '<div class="text-slate-400">Ingen kolumnmappning.</div>' : `
              <div class="space-y-1">
                ${colEntries.map(([k, v]) => `
                  <div class="flex justify-between gap-2 rounded bg-slate-50 px-2 py-1">
                    <span class="font-mono text-[11px] text-slate-600">${esc(k)}</span>
                    <span class="font-medium text-slate-900">${esc(String(v))}</span>
                  </div>
                `).join('')}
              </div>
            `}
          </div>
          <div>
            <div class="font-semibold text-slate-700 mb-1.5">Kopplade typmappningar (${tMaps.length})</div>
            ${tMaps.length === 0 ? '<div class="text-slate-400">Använder enbart global grundordlista.</div>' : `
              <div class="space-y-1 max-h-48 overflow-y-auto">
                ${tMaps.map((tm) => `
                  <div class="flex items-center justify-between gap-2 rounded bg-slate-50 px-2 py-1">
                    <span class="font-medium text-slate-900">${esc(tm.raw_type_sample)}</span>
                    <span class="text-[11px] text-teal-800 font-semibold">${esc(tm.primitive_code)}</span>
                  </div>
                `).join('')}
              </div>
            `}
          </div>
        </div>
      `;
    };

    return `
      <div class="space-y-6">
        <div class="rounded-xl border border-teal-200 bg-teal-50/50 p-4 text-xs text-teal-900">
          <strong>Globala importmallar &amp; delning (SYSTEM_ADMIN)</strong> — Delar enbart anonymiserad filstruktur (rubriker, delimiter, decimaltecken, kolumnmappning och transaktionstypsmappningar) mellan familjer. Kontonummer, kontoalias, familjenamn och transaktioner kopieras aldrig.
        </div>

        <section class="space-y-3">
          <div class="flex items-center justify-between">
            <h3 class="text-sm font-semibold text-slate-900">Globala systemmallar (${globals.length})</h3>
          </div>
          <div class="space-y-2.5">
            ${globals.length === 0 ? '<div class="rounded-xl border border-slate-200 bg-white p-6 text-center text-sm text-slate-500">Inga globala mallar ännu.</div>' : globals.map((p) => {
              const expKey = 'g_' + p.id;
              const isOpen = Boolean(state.globalImportExpanded[expKey]);
              const rules = p.profile_json?.parsing_rules || {};
              return `
                <div class="rounded-xl border border-slate-200 bg-white p-4">
                  <div class="flex flex-wrap items-center justify-between gap-3">
                    <div class="space-y-0.5">
                      <div class="flex items-center gap-2">
                        <span class="text-sm font-semibold text-slate-900">${esc(p.source_name)}</span>
                        <span class="rounded-full border border-emerald-200 bg-emerald-50 px-2 py-0.5 text-[10px] font-semibold text-emerald-800">Global · Verifierad</span>
                        <span class="rounded bg-slate-100 px-1.5 py-0.5 text-[10px] font-medium text-slate-700">${esc(p.file_kind)} · ${esc(p.target_domain)}</span>
                      </div>
                      <div class="text-[11px] text-slate-500 tabular-nums">
                        Fingerprint: <span class="font-mono">${esc(String(p.format_fingerprint || '').slice(0, 12))}…</span> · Decimal: ${esc(rules.decimal_separator || ',')} · ${Number(p.type_mappings_count || 0)} typmappningar · ${Number(p.matching_families_count || 0)} matchande familjer
                      </div>
                    </div>
                    <button type="button" data-gip-toggle="${expKey}" class="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50">
                      ${isOpen ? 'Dölj detaljer' : 'Visa kolumner & typer'}
                    </button>
                  </div>
                  ${isOpen ? renderProfileDetails(p, true) : ''}
                </div>
              `;
            }).join('')}
          </div>
        </section>

        <section class="space-y-3">
          <h3 class="text-sm font-semibold text-slate-900">Kandidater från verifierade familjeprofiler — anonymiserade (${candidates.length})</h3>
          <div class="space-y-2.5">
            ${candidates.length === 0 ? '<div class="rounded-xl border border-slate-200 bg-white p-6 text-center text-sm text-slate-500">Inga verifierade familjeprofiler tillgängliga för delning.</div>' : candidates.map((p) => {
              const expKey = 'c_' + p.id;
              const isOpen = Boolean(state.globalImportExpanded[expKey]);
              const rules = p.sanitized_profile_json?.parsing_rules || {};
              return `
                <div class="rounded-xl border border-slate-200 bg-white p-4">
                  <div class="flex flex-wrap items-center justify-between gap-3">
                    <div class="space-y-0.5">
                      <div class="flex items-center gap-2">
                        <span class="text-sm font-semibold text-slate-900">${esc(p.source_name)}</span>
                        <span class="rounded bg-slate-100 px-1.5 py-0.5 text-[10px] font-medium text-slate-700">${esc(p.file_kind)} · ${esc(p.target_domain)}</span>
                        ${p.has_global_match ? '<span class="rounded-full border border-amber-200 bg-amber-50 px-2 py-0.5 text-[10px] font-semibold text-amber-800">Finns globalt (slår ihop nya typer)</span>' : '<span class="rounded-full border border-indigo-200 bg-indigo-50 px-2 py-0.5 text-[10px] font-semibold text-indigo-800">Ny global kandidat</span>'}
                      </div>
                      <div class="text-[11px] text-slate-500 tabular-nums">
                        Fingerprint: <span class="font-mono">${esc(String(p.format_fingerprint || '').slice(0, 12))}…</span> · Decimal: ${esc(rules.decimal_separator || ',')} · ${Number(p.type_mappings_count || 0)} typmappningar
                      </div>
                    </div>
                    <div class="flex items-center gap-2">
                      <button type="button" data-gip-toggle="${expKey}" class="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50">
                        ${isOpen ? 'Dölj' : 'Förhandsgranska'}
                      </button>
                      <button type="button" data-gip-promote="${p.id}" class="rounded-lg bg-teal-700 px-3.5 py-1.5 text-xs font-semibold text-white hover:bg-teal-800">
                        Befordra till global mall
                      </button>
                    </div>
                  </div>
                  ${isOpen ? renderProfileDetails(p, false) : ''}
                </div>
              `;
            }).join('')}
          </div>
        </section>
      </div>
    `;
  }

  function renderGlobalPromoteModal() {
    const m = state.globalPromoteModal;
    if (!m) return '';
    const p = m.profile;
    return `
      <div class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/40 p-4">
        <div class="w-full max-w-lg rounded-xl border border-slate-200 bg-white p-6 shadow-xl space-y-4">
          <h3 class="text-base font-semibold text-slate-900">Befordra till global importmall</h3>
          <p class="text-xs text-slate-600 leading-relaxed">
            Vill du publicera den anonymiserade formatmallen för <strong>${esc(p.source_name)}</strong> (${esc(p.file_kind)} · ${esc(p.target_domain)}) tillsammans med <strong>${Number(p.type_mappings_count || 0)}</strong> verifierade typmappningar så att alla familjer får omedelbar matchning med 0 AI-tokens?
          </p>
          <div class="rounded-lg border border-emerald-200 bg-emerald-50 p-3 text-xs text-emerald-900">
            Inga kontonummer, kontoalias, familje-ID:n eller transaktioner delas. Manuellt verifierade globala regler skrivs aldrig över.
          </div>
          <div class="flex justify-end gap-2 pt-2">
            <button type="button" id="gip-modal-cancel" class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50">Avbryt</button>
            <button type="button" id="gip-modal-confirm" ${state.globalImportBusy ? 'disabled' : ''} class="rounded-lg bg-teal-700 px-4 py-2 text-xs font-semibold text-white hover:bg-teal-800 disabled:opacity-50">
              ${state.globalImportBusy ? 'Publicerar…' : 'Bekräfta & dela globalt'}
            </button>
          </div>
        </div>
      </div>
    `;
  }

  return {
    mount(container) {
      const qs = new URLSearchParams(window.location.search);
      const tabParam = qs.get('tab');
      const allowedTabs = ['accounts', 'categories', 'rules', 'investments-registry', 'news-newsletter', 'excel-seed', 'members', 'ai-usage', 'global-import-profiles', 'session'];
      if (tabParam && allowedTabs.includes(tabParam)) {
        state.activeTab = tabParam;
      }
      if (qs.get('reconcile') === '1') {
        state.activeTab = 'accounts';
        state.highlightReconcile = true;
      } else {
        state.highlightReconcile = false;
      }
      state.accountModal = null;
      state.snapshotModal = null;
      state.categoryModal = null;
      loadTabData(container);
    },
  };
})();
