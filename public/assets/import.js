'use strict';

/**
 * Min Ekonomi — Import & Avstämning (/import)
 * Stöder Skandiabanken (.xlsx, .csv, text-PDF), Generisk bank-CSV/Excel med konfigurerbar
 * kolumnmappning, Karantän och Batchhistorik med One-Click Rollback.
 */
window.MinEkonomiImport = (() => {
  const state = {
    activeTab: 'upload', // upload | profiles | quarantine | history
    loading: false,
    uploading: false,
    universalUploading: false,
    universalFile: null,
    selectedDocumentProfileId: '',
    lastUniversalReceipt: null,
    universalGateModal: null, // { step: 'A'|'B', data, profileDraft, defaultAccountId, saveProfile, saveDefaultAccount, snapshotDate, accountDecisions, txTypeMappings, previewLoading }
    templateRulesModal: null, // null | profile object
    profiles: [],
    importAliases: [],
    pendingSessions: [],
    canManageProfiles: false,
    isSystemAdmin: false,
    promoteProfileModal: null, // { profile, sourceName, overwrite, conflictMsg, busy }
    batches: [],
    avanzaBatches: [],
    ignoredAccounts: [],
    investmentAccounts: [],
    canResolveGate: false,
    quarantineRows: [],
    accounts: [],
    aliases: [],
    canRollback: false,
    importerMode: 'AUTO', // AUTO | GENERIC_CSV
    selectedAccountId: '',
    sourceProfile: 'GENERIC_BANK',
    invertAmounts: false,
    selectedFile: null,
    avanzaFile: null,
    avanzaType: 'AUTO', // AUTO | AVANZA_TRANSACTIONS | AVANZA_POSITIONS
    avanzaSnapshotDate: new Date().toISOString().slice(0, 10),
    avanzaUploading: false,
    lastAvanzaReceipt: null,
    gateModal: null, // null | { batch_id, source_type, filename, unknown_accounts, known_accounts_count, ignored_rows_count, decisions: {} }
    inspection: null, // { headers, sample_rows, suggested_mapping }
    columnMapping: {
      booking_date: '',
      description: '',
      amount_sek: '',
      running_balance_sek: '',
    },
    lastReceipt: null,
    rollbackModalBatch: null,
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

  async function loadAll() {
    if (!state.container) return;
    state.loading = true;
    render();

    try {
      const [bankRes, quarRes, ignRes, profRes] = await Promise.allSettled([
        window.MinEkonomiApp.apiFetch('/api/import/bank.php'),
        window.MinEkonomiApp.apiFetch('/api/import/quarantine.php'),
        window.MinEkonomiApp.apiFetch('/api/import/ignored-accounts.php'),
        window.MinEkonomiApp.apiFetch('/api/import/profiles.php'),
      ]);
      if (bankRes.status === 'fulfilled') {
        state.batches = bankRes.value.data?.batches || [];
        state.accounts = bankRes.value.data?.accounts || [];
        state.aliases = bankRes.value.data?.aliases || [];
        state.canRollback = Boolean(bankRes.value.data?.can_rollback);
      }
      if (quarRes.status === 'fulfilled') {
        state.quarantineRows = quarRes.value.data?.rows || [];
      }
      if (ignRes.status === 'fulfilled') {
        state.ignoredAccounts = ignRes.value.data?.ignored_accounts || [];
        state.canResolveGate = true;
      } else {
        state.ignoredAccounts = [];
        state.canResolveGate = false;
      }
      state.avanzaBatches = [];
      state.investmentAccounts = (state.accounts || []).filter((a) => a.account_category === 'INVESTMENT' || a.account_category === 'PENSION');
      if (profRes.status === 'fulfilled') {
        state.profiles = profRes.value.data?.profiles || [];
        state.importAliases = profRes.value.data?.aliases || [];
        state.pendingSessions = profRes.value.data?.pending_sessions || [];
        state.canManageProfiles = Boolean(profRes.value.data?.can_manage);
        state.isSystemAdmin = Boolean(profRes.value.data?.is_system_admin);
      }
    } catch (err) {
      window.MinEkonomiApp.toast(err.message || 'Kunde inte ladda importdata.', 'error');
    } finally {
      state.loading = false;
      render();
    }
  }

  function render() {
    const c = state.container;
    if (!c) return;

    const qCount = state.quarantineRows.length;
    const allBatchesCount = state.batches.length;
    if (state.activeTab === 'avanza') state.activeTab = 'upload';
    const tabs = [
      { id: 'upload', label: 'Ladda upp fil' },
      ...(state.canManageProfiles ? [{ id: 'profiles', label: 'Formatprofiler & Alias', count: state.profiles.length }] : []),
      { id: 'quarantine', label: 'Karantän', count: qCount, warn: qCount > 0 },
      { id: 'history', label: 'Batchhistorik', count: allBatchesCount },
    ];

    c.innerHTML = `
      <div class="space-y-5">
        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 pb-3">
          <div class="flex items-center gap-1.5">
            ${tabs.map((t) => {
              const active = state.activeTab === t.id;
              return `
                <button type="button" data-import-tab="${t.id}"
                  class="inline-flex items-center gap-2 rounded-lg px-3.5 py-2 text-xs font-semibold transition-colors ${
                    active
                      ? 'bg-teal-700 text-white'
                      : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-50'
                  }">
                  <span>${esc(t.label)}</span>
                  ${t.count !== undefined ? `
                    <span class="rounded-full px-1.5 py-0.5 text-[11px] tabular-nums ${
                      active
                        ? 'bg-teal-800 text-teal-50'
                        : (t.warn ? 'bg-amber-100 text-amber-800' : 'bg-slate-100 text-slate-600')
                    }">${t.count}</span>
                  ` : ''}
                </button>
              `;
            }).join('')}
          </div>

          <div class="text-xs text-slate-500">
            Uppladdade källfiler raderas automatiskt och omedelbart efter slutförd eller avbruten import.
          </div>
        </div>

        ${state.activeTab === 'upload' ? renderUploadTab() : ''}
        ${state.activeTab === 'profiles' ? renderProfilesTab() : ''}
        ${state.activeTab === 'quarantine' ? renderQuarantineTab() : ''}
        ${state.activeTab === 'history' ? renderHistoryTab() : ''}
      </div>

      ${renderRollbackModal()}
      ${renderAvanzaGateModal()}
      ${renderUniversalGateModal()}
      ${renderPromoteProfileModal()}
      ${renderTemplateRulesModal()}
    `;

    bindEvents();
  }

  function renderUploadTab() {
    const isGeneric = state.importerMode === 'GENERIC_CSV';
    const univ = state.lastUniversalReceipt;

    return `
      <div class="space-y-5">
        <!-- Enhetlig självlärande import (Tvåspårsmodell + Dokumentmallar v2.20.0) -->
        <div class="grid grid-cols-12 gap-5">
          <div class="col-span-7 space-y-4 rounded-xl border border-teal-200 bg-white p-6">
            <div class="flex items-start justify-between gap-3">
              <div>
                <h2 class="text-base font-semibold text-slate-900">Enhetlig tvåspårsimport (Bank, Avanza, Pension, PDF &amp; Skärmdump)</h2>
                <p class="mt-1 text-xs text-slate-500">
                  <strong>Spår 1 (CSV / Excel):</strong> Självlärande formatprofil inkl. Skandiabanken och Avanza transaktioner/positioner (<strong>0 AI-tokens</strong>).<br>
                  <strong>Spår 2 (PDF / PNG / JPG / WebP):</strong> Självlärande dokumentmallar för alla PDF-typer (inkl. <em>Microsoft: Print To PDF</em> &amp; <em>Skia/PDF</em>) och skärmdumpar — med deterministisk <code>bcmath</code>-kontroll, interaktiv mallförfining och manuell granskning.<br>
                  <strong>Pensionskonton:</strong> Välj kontoklass <em>Pensionssparande</em> i Steg B (eller ignorera externt konto) — privata pensionskonton synliggörs enbart för vald ägare tills läsfullmakt ges under <a href="/pension" data-spa-link class="font-semibold text-teal-700 underline">/pension</a>.
                </p>
              </div>
              <span class="shrink-0 rounded-full border border-teal-200 bg-teal-50 px-2.5 py-0.5 text-[11px] font-semibold text-teal-800">Självlärande</span>
            </div>

            ${(() => {
              const docBlueprints = (state.profiles || []).filter((p) => (p.is_document_blueprint || p.file_kind === 'PDF_AI' || p.file_kind === 'OCR_VISION') && p.is_verified);
              if (docBlueprints.length === 0) return '';
              return `
                <div class="flex items-center justify-between gap-3 rounded-lg border border-slate-200 bg-slate-50 px-3.5 py-2">
                  <label for="universal-doc-profile-select" class="text-xs font-medium text-slate-700 whitespace-nowrap">Dokumentmall (PDF/bild):</label>
                  <select id="universal-doc-profile-select" class="w-full max-w-sm rounded-md border border-slate-300 bg-white px-2.5 py-1 text-xs text-slate-800 focus:border-teal-600 focus:outline-none">
                    <option value="">Automatisk igenkänning</option>
                    ${docBlueprints.map((bp) => {
                      const lbl = `${bp.template_name || bp.source_name}${bp.is_global ? ' (Global)' : ''}`;
                      return `<option value="${bp.id}" ${String(state.selectedDocumentProfileId || '') === String(bp.id) ? 'selected' : ''}>${esc(lbl)}</option>`;
                    }).join('')}
                  </select>
                </div>
              `;
            })()}

            <div id="universal-dropzone"
              class="flex flex-col items-center justify-center rounded-xl border-2 border-dashed border-teal-300 bg-teal-50/30 px-6 py-9 text-center transition-colors hover:border-teal-600 hover:bg-teal-50/60 cursor-pointer">
              <svg class="h-9 w-9 text-teal-600" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12" />
              </svg>
              <p class="mt-2.5 text-sm font-semibold text-slate-900">
                ${state.universalFile ? `Vald fil: ${esc(state.universalFile.name)}` : 'Släpp CSV, Excel, PDF eller skärmdump här'}
              </p>
              <p class="mt-1 text-xs text-slate-500">Accepterar .csv, .xlsx, .xlsm, .pdf, .png, .jpg, .jpeg, .webp (max 10 MB för PDF/bild) · Raderas alltid direkt</p>
              <input type="file" id="universal-file-input" accept=".csv,.xlsx,.xlsm,.pdf,.png,.jpg,.jpeg,.webp,.txt" class="hidden">
            </div>

            <div class="flex items-center justify-between gap-2 pt-1">
              <div class="text-xs text-slate-500">
                ${state.pendingSessions.length > 0 ? `<span class="rounded-full bg-amber-50 border border-amber-200 px-2.5 py-0.5 font-medium text-amber-800">${state.pendingSessions.length} fil(er) väntar på bekräftelse</span>` : ''}
              </div>
              <button type="button" id="start-universal-import-btn" ${!state.universalFile || state.universalUploading ? 'disabled' : ''}
                class="rounded-lg bg-teal-700 px-5 py-2.5 text-sm font-semibold text-white hover:bg-teal-800 disabled:opacity-40 disabled:cursor-not-allowed">
                ${state.universalUploading ? 'Analyserar fil…' : 'Analysera & importera'}
              </button>
            </div>
          </div>

          <div class="col-span-5 space-y-4">
            ${univ ? `
              <div class="rounded-xl border border-emerald-200 bg-white p-6 space-y-3">
                <div class="flex flex-wrap items-center justify-between gap-2">
                  <h3 class="text-sm font-semibold text-slate-900">Importkvitto (Batch #${univ.batch_id})</h3>
                  ${univ.auto_matched_profile ? `
                    <span class="rounded-full border border-emerald-200 bg-emerald-50 px-2.5 py-0.5 text-[11px] font-semibold text-emerald-800">
                      Känd profil: ${esc(univ.source_name || '')} · ${esc(univ.target_domain || '')} · 0 AI-tokens
                    </span>
                  ` : `
                    <span class="rounded-full border border-teal-200 bg-teal-50 px-2.5 py-0.5 text-[11px] font-semibold text-teal-800">
                      ${esc(univ.target_domain || univ.source_type)}
                    </span>
                  `}
                  ${univ.extraction_mode === 'AI_DOCUMENT' ? renderBalanceCheckBadge(univ.balance_check) : ''}
                </div>
                <dl class="grid grid-cols-2 gap-2.5 text-xs">
                  <div class="rounded-lg bg-slate-50 p-2.5"><dt class="text-slate-500">Nya rader</dt><dd class="mt-0.5 text-base font-bold tabular-nums text-emerald-700">${univ.inserted_new ?? 0}</dd></div>
                  <div class="rounded-lg bg-slate-50 p-2.5"><dt class="text-slate-500">Överhoppade dubbletter</dt><dd class="mt-0.5 text-base font-bold tabular-nums text-slate-700">${univ.skipped_duplicates ?? 0}</dd></div>
                  <div class="rounded-lg bg-slate-50 p-2.5"><dt class="text-slate-500">Ignorerade konton</dt><dd class="mt-0.5 text-base font-bold tabular-nums text-slate-700">${univ.skipped_ignored_accounts ?? 0}</dd></div>
                  <div class="rounded-lg bg-slate-50 p-2.5"><dt class="text-slate-500">Karantän</dt><dd class="mt-0.5 text-base font-bold tabular-nums ${(univ.quarantined_rows || 0) > 0 ? 'text-amber-700' : 'text-slate-700'}">${univ.quarantined_rows ?? 0}</dd></div>
                </dl>
                ${univ.investment_override_warning ? '<p class="rounded-lg border border-amber-200 bg-amber-50 p-2.5 text-[11px] text-amber-900">Obs: Importerat investeringskonto har redan portföljtransaktioner, så manuella/importerade saldosnapshots överskuggas i översikten för att undvika dubbelräkning.</p>' : ''}
              </div>
            ` : `
              <div class="rounded-xl border border-slate-200 bg-white p-6 space-y-2.5">
                <h3 class="text-sm font-semibold text-slate-900">5 kanoniska måldomäner</h3>
                <ul class="space-y-1.5 text-xs text-slate-600 list-disc pl-4">
                  <li><strong>Banktransaktioner:</strong> löne-, spar- och kreditkortskonton (inkl. överföringsmatchning &amp; kategorisering).</li>
                  <li><strong>Investeringstransaktioner:</strong> köp, sälj, utdelningar och corporate actions (GAV i <code>bcmath</code>).</li>
                  <li><strong>Investeringspositioner:</strong> innehavssnapshots inkl. implicerad NAV för fonder.</li>
                  <li><strong>Kontosaldon:</strong> balanssnapshots för sparkonton, bolån, CSN och fordringar (med full rollback).</li>
                  <li><strong>Pensionsöversikt:</strong> allmän-, tjänste- och privatpension inkl. fonder, andelar, kurs &amp; uttagsstart (via återanvändbara dokumentmallar).</li>
                </ul>
                <p class="pt-1 text-[11px] text-slate-500">
                  Känsliga nummer tvättas alltid bort innan formatanalys eller mallar sparas (0 PII i mallar).
                </p>
              </div>
            `}
          </div>
        </div>

        <!-- Klassisk / manuell bankimport (bakåtkompatibel) -->
        <details class="rounded-xl border border-slate-200 bg-white">
          <summary class="cursor-pointer select-none px-6 py-4 text-sm font-semibold text-slate-700 hover:text-slate-900">
            Avancerad / klassisk bankimport (Skandiabanken &amp; manuell CSV-mappning)
          </summary>
          <div class="border-t border-slate-100 p-6">
            <div class="grid grid-cols-12 gap-5">
              <div class="col-span-7 space-y-4">
                <div class="grid grid-cols-2 gap-3">
                  <div>
                    <label class="block text-xs font-medium text-slate-600">Importformat / Bank</label>
                    <select id="import-mode-select" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 focus:border-teal-600 focus:outline-none">
                      <option value="AUTO" ${state.importerMode === 'AUTO' ? 'selected' : ''}>Skandiabanken (.xlsx / .csv / text-PDF)</option>
                      <option value="GENERIC_CSV" ${state.importerMode === 'GENERIC_CSV' ? 'selected' : ''}>Generisk bank-CSV / Excel (SHB, SEB, Swedbank, Nordea)</option>
                    </select>
                  </div>
                  <div>
                    <label class="block text-xs font-medium text-slate-600">Målkonto</label>
                    <select id="import-account-select" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 focus:border-teal-600 focus:outline-none">
                      <option value="">Automatisk kontoidentifiering (Blind Index)</option>
                      ${state.accounts.map((a) => `
                        <option value="${a.id}" ${String(state.selectedAccountId) === String(a.id) ? 'selected' : ''}>
                          ${esc(a.display_name)}${a.account_number_masked ? ' (' + esc(a.account_number_masked) + ')' : ''} — ${esc(a.institution)}
                        </option>
                      `).join('')}
                    </select>
                  </div>
                </div>

                ${isGeneric ? `
                  <div class="grid grid-cols-2 gap-3 rounded-lg border border-slate-200 bg-slate-50 p-3.5">
                    <div>
                      <label class="block text-xs font-medium text-slate-600">Bankprofil (för sparad kolumnmappning)</label>
                      <select id="import-profile-select" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm">
                        <option value="GENERIC_BANK" ${state.sourceProfile === 'GENERIC_BANK' ? 'selected' : ''}>Generisk bank</option>
                        <option value="SHB" ${state.sourceProfile === 'SHB' ? 'selected' : ''}>Handelsbanken (SHB)</option>
                        <option value="SEB" ${state.sourceProfile === 'SEB' ? 'selected' : ''}>SEB</option>
                        <option value="SWEDBANK" ${state.sourceProfile === 'SWEDBANK' ? 'selected' : ''}>Swedbank</option>
                        <option value="NORDEA" ${state.sourceProfile === 'NORDEA' ? 'selected' : ''}>Nordea</option>
                      </select>
                    </div>
                    <div class="flex items-end">
                      <label class="flex items-center gap-2 text-xs font-medium text-slate-700 pb-2">
                        <input type="checkbox" id="import-invert-cb" ${state.invertAmounts ? 'checked' : ''} class="rounded border-slate-300 text-teal-700">
                        Invertera tecken (om köp har +tecken)
                      </label>
                    </div>
                  </div>
                ` : ''}

                <div id="bank-dropzone"
                  class="flex flex-col items-center justify-center rounded-xl border-2 border-dashed border-slate-300 bg-slate-50/70 px-6 py-6 text-center transition-colors hover:border-teal-500 hover:bg-teal-50/30 cursor-pointer">
                  <p class="text-sm font-medium text-slate-800">
                    ${state.selectedFile ? `Vald fil: ${esc(state.selectedFile.name)}` : 'Släpp fil här eller klicka för att välja'}
                  </p>
                  <p class="mt-1 text-xs text-slate-500">Accepterar .xlsx, .csv eller text-.pdf (max 15 MB)</p>
                  <input type="file" id="bank-file-input" accept=".csv,.xlsx,.xlsm,.pdf,.txt" class="hidden">
                </div>

                ${isGeneric && state.selectedFile && !state.inspection ? `
                  <div class="flex justify-end">
                    <button type="button" id="inspect-columns-btn"
                      class="rounded-lg border border-teal-700 bg-white px-4 py-2 text-xs font-semibold text-teal-800 hover:bg-teal-50">
                      Förhandsgranska &amp; mappa kolumner
                    </button>
                  </div>
                ` : ''}

                ${isGeneric && state.inspection ? renderColumnMappingPanel() : ''}

                <div class="flex items-center justify-end gap-2 pt-2">
                  <button type="button" id="start-bank-import-btn" ${!state.selectedFile || state.uploading ? 'disabled' : ''}
                    class="rounded-lg bg-slate-800 px-5 py-2 text-xs font-semibold text-white hover:bg-slate-900 disabled:opacity-40 disabled:cursor-not-allowed">
                    ${state.uploading ? 'Importerar…' : 'Importera transaktioner'}
                  </button>
                </div>
              </div>

              <div class="col-span-5">
                ${state.lastReceipt ? renderReceiptCard(state.lastReceipt) : `
                  <div class="rounded-lg border border-slate-200 bg-slate-50 p-4 text-xs text-slate-600">
                    Använd detta alternativ endast om du vill tvinga klassisk Skandiabanken- eller manuell CSV-mappning förbi den enhetliga importen.
                  </div>
                `}
              </div>
            </div>
          </div>
        </details>
      </div>
    `;
  }

  function renderProfilesTab() {
    const domains = {
      BANK_TRANSACTIONS: 'Banktransaktioner',
      INVESTMENT_TRANSACTIONS: 'Investeringstransaktioner',
      INVESTMENT_POSITIONS: 'Investeringspositioner',
      ACCOUNT_BALANCES: 'Kontosaldon',
      PENSION_SNAPSHOT: 'Pensionsöversikt',
    };

    return `
      <div class="space-y-5">
        ${state.pendingSessions.length > 0 ? `
          <div class="rounded-xl border border-amber-200 bg-amber-50/70 p-4 space-y-2">
            <h3 class="text-sm font-semibold text-amber-900">Väntande importsessioner (${state.pendingSessions.length})</h3>
            <p class="text-xs text-amber-800">Dessa uppladdningar har pausats i Universal Pre-Import Gate och raderas automatiskt efter 24 timmar om de inte bekräftas.</p>
            <div class="divide-y divide-amber-200/70 rounded-lg border border-amber-200 bg-white">
              ${state.pendingSessions.map((s) => `
                <div class="flex items-center justify-between gap-3 px-4 py-2.5 text-xs">
                  <div>
                    <span class="font-semibold text-slate-900">${esc(s.filename)}</span>
                    <span class="ml-2 text-slate-500">${esc(s.source_name)} · ${esc(domains[s.target_domain] || s.target_domain)}</span>
                  </div>
                  <span class="text-[11px] text-amber-800">Löper ut ${esc(s.expires_at)}</span>
                </div>
              `).join('')}
            </div>
          </div>
        ` : ''}

        <div class="overflow-hidden rounded-xl border border-slate-200 bg-white">
          <div class="border-b border-slate-200 px-5 py-3.5">
            <h2 class="text-sm font-semibold text-slate-900">Sparade formatprofiler &amp; dokumentmallar</h2>
            <p class="text-xs text-slate-500">Tabellmallar (CSV/XLSX) körs helt deterministiskt (0 AI-tokens). Dokumentmallar (PDF/Skärmdump) styr AI-extraktion och sparas alltid utan personuppgifter eller kontonummer.</p>
          </div>
          <table class="min-w-full divide-y divide-slate-200 text-xs">
            <thead class="bg-slate-50 font-medium uppercase tracking-wider text-slate-500">
              <tr>
                <th class="px-4 py-2.5 text-left">Mall / Källa</th>
                <th class="px-4 py-2.5 text-left">Typ</th>
                <th class="px-4 py-2.5 text-left">Måldomän</th>
                <th class="px-4 py-2.5 text-left">Status</th>
                <th class="px-4 py-2.5 text-right">Kontoalias</th>
                <th class="px-4 py-2.5 text-left">Senast använd</th>
                <th class="px-4 py-2.5 text-right">Åtgärd</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
              ${state.profiles.map((p) => {
                const isDoc = Boolean(p.is_document_blueprint || p.file_kind === 'PDF_AI' || p.file_kind === 'OCR_VISION');
                const titleText = isDoc && p.template_name && p.template_name !== p.source_name
                  ? p.template_name
                  : p.source_name;
                return `
                <tr class="hover:bg-slate-50/60">
                  <td class="px-4 py-2.5">
                    <div class="font-semibold text-slate-900">
                      ${esc(titleText)}
                      ${p.is_global ? '<span class="ml-1.5 rounded bg-slate-100 px-1.5 py-0.5 text-[10px] font-medium text-slate-600">Systemmall</span>' : (p.has_global_match ? '<span class="ml-1.5 rounded border border-emerald-200 bg-emerald-50 px-1.5 py-0.5 text-[10px] font-medium text-emerald-700">Global mall</span>' : '')}
                    </div>
                    ${isDoc && p.template_name && p.template_name !== p.source_name ? `<div class="text-[11px] text-slate-500">${esc(p.source_name)}</div>` : ''}
                  </td>
                  <td class="px-4 py-2.5 whitespace-nowrap">
                    ${isDoc
                      ? `<span class="rounded-full border border-indigo-200 bg-indigo-50 px-2 py-0.5 text-[10px] font-semibold text-indigo-700">Dokumentmall · AI</span>`
                      : `<span class="rounded-full border border-slate-200 bg-slate-100 px-2 py-0.5 text-[10px] font-semibold text-slate-700">Tabell · 0 AI</span>`}
                    <span class="ml-1 text-[10px] text-slate-400">${esc(p.file_kind)}</span>
                  </td>
                  <td class="px-4 py-2.5 text-slate-700">${esc(domains[p.target_domain] || p.target_domain)}</td>
                  <td class="px-4 py-2.5">
                    ${p.is_verified
                      ? '<span class="rounded-full bg-emerald-50 px-2 py-0.5 text-[11px] font-semibold text-emerald-700">Verifierad</span>'
                      : '<span class="rounded-full bg-amber-50 px-2 py-0.5 text-[11px] font-semibold text-amber-800">Ej verifierad</span>'}
                  </td>
                  <td class="px-4 py-2.5 text-right tabular-nums text-slate-600">${p.alias_count || 0}</td>
                  <td class="px-4 py-2.5 tabular-nums text-slate-500">${esc(p.last_used_at || '—')}</td>
                  <td class="px-4 py-2.5 text-right whitespace-nowrap space-x-1.5">
                    ${isDoc ? `
                      <button type="button" data-view-template="${p.id}" class="rounded border border-slate-200 bg-white px-2.5 py-1 text-[11px] font-semibold text-slate-700 hover:bg-slate-50">
                        Visa regler
                      </button>
                    ` : ''}
                    ${!p.is_global && p.is_verified && state.isSystemAdmin ? `
                      <button type="button" data-promote-profile="${p.id}" class="rounded border border-amber-200 bg-amber-50 px-2.5 py-1 text-[11px] font-semibold text-amber-800 hover:bg-amber-100">
                        Publicera globalt
                      </button>
                    ` : ''}
                    ${!p.is_global ? `
                      <button type="button" data-delete-profile="${p.id}" class="rounded border border-rose-200 bg-rose-50 px-2.5 py-1 text-[11px] font-semibold text-rose-700 hover:bg-rose-100">
                        Radera
                      </button>
                    ` : (!isDoc ? '<span class="text-slate-400">—</span>' : '')}
                  </td>
                </tr>
              `;
              }).join('')}
            </tbody>
          </table>
        </div>

        <div class="overflow-hidden rounded-xl border border-slate-200 bg-white">
          <div class="border-b border-slate-200 px-5 py-3.5">
            <h2 class="text-sm font-semibold text-slate-900">Kopplade kontoalias</h2>
            <p class="text-xs text-slate-500">Maskade Blind Index-alias som auto-matchar exporterade kontonummer och textnamn till rätt konto.</p>
          </div>
          ${state.importAliases.length === 0 ? `
            <div class="p-8 text-center text-xs text-slate-500">Inga familjespecifika kontoalias sparade ännu.</div>
          ` : `
            <table class="min-w-full divide-y divide-slate-200 text-xs">
              <thead class="bg-slate-50 font-medium uppercase tracking-wider text-slate-500">
                <tr>
                  <th class="px-4 py-2.5 text-left">Källa</th>
                  <th class="px-4 py-2.5 text-left">Maskat alias</th>
                  <th class="px-4 py-2.5 text-left">Kopplat konto</th>
                  <th class="px-4 py-2.5 text-right">Åtgärd</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-slate-100">
                ${state.importAliases.map((a) => `
                  <tr>
                    <td class="px-4 py-2.5 font-medium text-slate-800">${esc(a.source_name)}</td>
                    <td class="px-4 py-2.5 tabular-nums text-slate-600">${esc(a.alias_label_masked)}</td>
                    <td class="px-4 py-2.5 text-slate-700">${esc(a.account_display_name)} ${a.account_number_masked ? `(${esc(a.account_number_masked)})` : ''}</td>
                    <td class="px-4 py-2.5 text-right">
                      <button type="button" data-delete-alias="${a.id}" class="rounded border border-rose-200 bg-rose-50 px-2.5 py-1 text-[11px] font-semibold text-rose-700 hover:bg-rose-100">Ta bort</button>
                    </td>
                  </tr>
                `).join('')}
              </tbody>
            </table>
          `}
        </div>

        <div class="overflow-hidden rounded-xl border border-slate-200 bg-white">
          <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 px-5 py-3.5">
            <div>
              <h2 class="text-sm font-semibold text-slate-900">Ignorerade externa konton (${state.ignoredAccounts.length})</h2>
              <p class="text-xs text-slate-500">Konton som hoppas över helt vid import (0 rader sparas). Tips: vill du följa ett privat pensionskonto utan att dela det med familjen, ta bort det här och importera som kontoklass <strong>Pensionssparande</strong> i stället.</p>
            </div>
            <span class="text-[11px] text-slate-400">Endast maskat suffix lagras</span>
          </div>
          ${state.ignoredAccounts.length === 0 ? `
            <div class="p-6 text-center text-xs text-slate-400">Inga ignorerade konton registrerade.</div>
          ` : `
            <div class="divide-y divide-slate-100">
              ${state.ignoredAccounts.map((ign) => `
                <div class="flex items-center justify-between px-5 py-2.5 text-xs">
                  <div>
                    <span class="font-semibold text-slate-800 tabular-nums">${esc(ign.label_masked)}</span>
                    <span class="ml-2 text-slate-500">${esc(ign.reason || 'Ignorerat konto')}</span>
                  </div>
                  ${state.canResolveGate ? `
                    <button type="button" data-delete-ignored="${ign.id}" class="font-semibold text-rose-600 hover:underline">Ta bort</button>
                  ` : ''}
                </div>
              `).join('')}
            </div>
          `}
        </div>
      </div>
    `;
  }

  function renderPromoteProfileModal() {
    const m = state.promoteProfileModal;
    if (!m) return '';
    return `
      <div class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4">
        <div class="w-full max-w-lg rounded-xl border border-slate-200 bg-white p-6 shadow-2xl space-y-4">
          <div class="flex items-start justify-between border-b border-slate-100 pb-3">
            <div>
              <h3 class="text-base font-semibold text-slate-900">Publicera som global importmall</h3>
              <p class="text-xs text-slate-500">Endast sanitiserad formatstruktur sparas globalt (default_account_id och privata nycklar tas alltid bort).</p>
            </div>
            <button type="button" id="imp-promote-close" class="rounded p-1 text-slate-400 hover:bg-slate-100">✕</button>
          </div>
          ${m.conflictMsg ? `<div class="rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900">${esc(m.conflictMsg)}</div>` : ''}
          <div>
            <label class="block text-xs font-medium text-slate-700">Globalt visningsnamn</label>
            <input type="text" id="imp-promote-name" value="${esc(m.sourceName)}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
          </div>
          <label class="flex items-center gap-2 text-xs text-slate-700">
            <input type="checkbox" id="imp-promote-overwrite" ${m.overwrite ? 'checked' : ''} class="rounded border-slate-300 text-teal-700">
            Skriv över befintlig global mall om samma format_fingerprint redan finns
          </label>
          <div class="flex justify-end gap-2 border-t border-slate-100 pt-3">
            <button type="button" id="imp-promote-cancel" class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50">Avbryt</button>
            <button type="button" id="imp-promote-submit" ${m.busy ? 'disabled' : ''} class="rounded-lg bg-teal-700 px-4 py-2 text-xs font-semibold text-white hover:bg-teal-800 disabled:opacity-50">
              ${m.busy ? 'Publicerar…' : 'Publicera globalt'}
            </button>
          </div>
        </div>
      </div>
    `;
  }

  function renderTemplateRulesModal() {
    const p = state.templateRulesModal;
    if (!p) return '';
    const bp = p.profile_json || {};
    const sig = bp.document_signature || {};
    const extRules = Array.isArray(bp.extraction_rules) ? bp.extraction_rules : [];
    const ignRules = Array.isArray(bp.ignore_rules) ? bp.ignore_rules : [];
    const titles = Array.isArray(sig.title_contains) ? sig.title_contains : [];
    const fnames = Array.isArray(sig.filename_contains) ? sig.filename_contains : [];
    const markers = Array.isArray(sig.visual_markers) ? sig.visual_markers : [];
    return `
      <div class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4 overflow-y-auto">
        <div class="w-full max-w-2xl rounded-xl border border-slate-200 bg-white p-6 shadow-2xl space-y-4">
          <div class="flex items-start justify-between gap-3 border-b border-slate-100 pb-3">
            <div>
              <div class="flex flex-wrap items-center gap-2">
                <h3 class="text-base font-semibold text-slate-900">${esc(bp.template_name || p.template_name || p.source_name)}</h3>
                <span class="rounded-full border border-indigo-200 bg-indigo-50 px-2 py-0.5 text-[10px] font-semibold text-indigo-700">Dokumentmall · AI</span>
                ${p.is_global ? '<span class="rounded bg-slate-100 px-2 py-0.5 text-[10px] font-medium text-slate-600">Systemmall</span>' : ''}
              </div>
              <p class="mt-0.5 text-xs text-slate-500">Källa: <strong>${esc(p.source_name)}</strong> · Domän: <strong>${esc(p.target_domain)}</strong> · 0 PII sparad</p>
            </div>
            <button type="button" id="tpl-rules-close" class="rounded p-1 text-slate-400 hover:bg-slate-100">✕</button>
          </div>
          <div class="space-y-3 text-xs">
            <div class="rounded-lg border border-slate-200 bg-slate-50 p-3 space-y-1.5">
              <div class="font-semibold text-slate-800">Dokumentsignatur (lokal igenkänning)</div>
              <div><span class="text-slate-500">PDF-titel innehåller:</span> ${titles.length ? titles.map((t) => `<span class="mr-1 rounded bg-white border border-slate-200 px-1.5 py-0.5">${esc(t)}</span>`).join('') : '<span class="text-slate-400">—</span>'}</div>
              <div><span class="text-slate-500">Filnamn innehåller:</span> ${fnames.length ? fnames.map((t) => `<span class="mr-1 rounded bg-white border border-slate-200 px-1.5 py-0.5">${esc(t)}</span>`).join('') : '<span class="text-slate-400">—</span>'}</div>
              <div><span class="text-slate-500">Visuella markörer:</span> ${markers.length ? markers.map((t) => `<span class="mr-1 rounded bg-white border border-slate-200 px-1.5 py-0.5">${esc(t)}</span>`).join('') : '<span class="text-slate-400">—</span>'}</div>
            </div>
            <div>
              <div class="font-semibold text-slate-800 mb-1">Extraktionsregler (${extRules.length})</div>
              ${extRules.length ? `<ul class="list-disc pl-5 space-y-1 text-slate-700">${extRules.map((r) => `<li>${esc(r)}</li>`).join('')}</ul>` : '<p class="text-slate-400">Inga specifika regler angivna.</p>'}
            </div>
            <div>
              <div class="font-semibold text-slate-800 mb-1">Ignorera-regler (${ignRules.length})</div>
              ${ignRules.length ? `<ul class="list-disc pl-5 space-y-1 text-slate-700">${ignRules.map((r) => `<li>${esc(r)}</li>`).join('')}</ul>` : '<p class="text-slate-400">Inga ignorera-regler angivna.</p>'}
            </div>
          </div>
          <div class="flex justify-end border-t border-slate-100 pt-3">
            <button type="button" id="tpl-rules-close-btn" class="rounded-lg bg-slate-800 px-4 py-2 text-xs font-semibold text-white hover:bg-slate-900">Stäng</button>
          </div>
        </div>
      </div>
    `;
  }

  function renderBalanceCheckBadge(bc) {
    if (!bc || bc.status === 'NOT_APPLICABLE') {
      return '<span class="rounded-full border border-slate-200 bg-slate-100 px-2.5 py-0.5 text-[11px] font-medium text-slate-600">Kontrollsumma ej tillämplig</span>';
    }
    if (bc.check_type === 'PENSION_SNAPSHOT') {
      if (bc.status === 'VERIFIED') {
        return `<span class="rounded-full border border-emerald-200 bg-emerald-50 px-2.5 py-0.5 text-[11px] font-semibold text-emerald-800" title="${esc(bc.message || '')}">✓ Kontrollsumma verifierad (bcmath)</span>`;
      }
      return `<span class="rounded-full border border-amber-300 bg-amber-50 px-2.5 py-0.5 text-[11px] font-semibold text-amber-900" title="${esc(bc.message || '')}">⚠ Kontrollsummeavvikelse (${(bc.mismatches || []).length})</span>`;
    }
    if (bc.status === 'VERIFIED') {
      return `<span class="rounded-full border border-emerald-200 bg-emerald-50 px-2.5 py-0.5 text-[11px] font-semibold text-emerald-800" title="${esc(bc.message || '')}">✓ Saldokontroll verifierad (bcmath)</span>`;
    }
    const rowNos = (bc.mismatches || []).map((m) => m.row_no).join(', ');
    return `<span class="rounded-full border border-amber-300 bg-amber-50 px-2.5 py-0.5 text-[11px] font-semibold text-amber-900" title="${esc(bc.message || '')}">⚠ Saldoavvikelse på rad ${esc(rowNos || '?')}</span>`;
  }

  function renderAiDocumentGateModal() {
    const gm = state.universalGateModal;
    const d = gm.data || {};
    const domain = gm.aiDomain || d.target_domain || 'BANK_TRANSACTIONS';
    const isPension = domain === 'PENSION_SNAPSHOT';
    const isStepA = gm.step === 'A';
    const readOnly = !d.can_confirm;
    const rows = gm.aiRows || [];
    const pensionAccounts = gm.aiPensionAccounts || [];
    const bc = gm.balanceCheck || d.balance_check || { status: 'NOT_APPLICABLE', mismatches: [] };
    const mismatchByRow = {};
    for (const mm of bc.mismatches || []) {
      const rn = Number(mm.row_no || 0);
      if (rn > 0) {
        mismatchByRow[rn] = mismatchByRow[rn] || [];
        mismatchByRow[rn].push(mm);
      }
    }
    const knownAccounts = gm.knownAccounts || d.known_accounts || [];
    const unknownAccounts = gm.unknownAccounts || [];
    const ignoredAccounts = gm.ignoredAccounts || d.ignored_accounts || [];
    const familyAccounts = d.family_accounts || state.accounts || [];
    const familyMembers = d.family_members || [];
    const memberPensionOnly = Boolean(d.member_pension_only_mode);
    const selfId = Number(d.current_user_id || window.MinEkonomiApp.getUser()?.id || 0);

    const bpDraft = gm.blueprintDraft || {
      template_name: gm.aiSourceName || '',
      source_name: gm.aiSourceName || '',
      target_domain: domain,
      extraction_rules_text: '',
      ignore_rules_text: '',
    };
    const bpSource = d.blueprint_source || 'NEW_PROPOSED';
    const isMatchedTpl = bpSource === 'MATCHED_PROFILE' || bpSource === 'AI_MATCHED_PROFILE';
    const isRefinedTpl = bpSource === 'REFINED';
    const tplName = d.matched_profile_name || bpDraft.template_name || gm.aiSourceName || 'Dokumentmall';
    const canRefine = Boolean(d.can_refine !== false && (!readOnly));
    const canSaveBp = Boolean(d.can_save_blueprint);
    const panelOpen = gm.templatePanelOpen !== undefined
      ? Boolean(gm.templatePanelOpen)
      : (!isMatchedTpl || bc.status === 'MISMATCH' || (gm.parseStats?.invalid_count || 0) > 0);

    const catLabels = { PUBLIC: 'Allmän', OCCUPATIONAL: 'Tjänstepension', PRIVATE: 'Privat' };
    const catClasses = {
      PUBLIC: 'border-blue-200 bg-blue-50 text-blue-800',
      OCCUPATIONAL: 'border-teal-200 bg-teal-50 text-teal-800',
      PRIVATE: 'border-amber-200 bg-amber-50 text-amber-800',
    };
    const subLabels = {
      INCOME_PENSION: 'Inkomstpension',
      PREMIUM_PENSION: 'Premiepension',
      DEFINED_BENEFIT: 'Förmånsbestämd',
      TRADITIONAL: 'Traditionell',
      FUND: 'Fond',
      DEPOT: 'Depå',
    };

    const bannerCls = isMatchedTpl
      ? 'border-emerald-200 bg-emerald-50 text-emerald-900'
      : isRefinedTpl
        ? 'border-teal-200 bg-teal-50 text-teal-900'
        : 'border-indigo-200 bg-indigo-50 text-indigo-950';
    const bannerBadge = isMatchedTpl
      ? `✓ Verifierad mall: ${esc(tplName)}${d.matched_profile_is_global ? ' (Global)' : ''}`
      : isRefinedTpl
        ? `✦ Förfinad mall: ${esc(tplName)}`
        : '✦ Nytt dokumentformat — mall föreslagen';
    const bannerSub = isMatchedTpl
      ? `Använde snabb extraktion (${esc(d.ai_workflow_used || 'extract_document_rows')}) · Kontrollera resultatet innan import.`
      : isRefinedTpl
        ? 'Mallen uppdaterades enligt din återkoppling och testades på nytt med deterministisk bcmath-kontroll.'
        : 'Granska eller justera mallens regler nedan. När resultatet stämmer sparas mallen helt utan personuppgifter eller kontonummer.';

    return `
      <div class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4 overflow-y-auto">
        <div class="w-full max-w-5xl rounded-xl border border-slate-200 bg-white p-6 shadow-2xl space-y-4 my-6">
          <div class="flex items-start justify-between gap-3 border-b border-slate-100 pb-3">
            <div>
              <div class="flex flex-wrap items-center gap-2">
                <h3 class="text-base font-semibold text-slate-900">Granska AI-extraherat dokument</h3>
                ${d.confidence_pct ? `<span class="rounded-full border border-indigo-200 bg-indigo-50 px-2 py-0.5 text-[11px] font-semibold text-indigo-700 tabular-nums">AI-konfidens ${d.confidence_pct} %</span>` : ''}
                ${renderBalanceCheckBadge(bc)}
              </div>
              <p class="mt-1 text-xs text-slate-500">
                Fil: <strong>${esc(d.filename)}</strong> (${esc(d.file_kind)} · Spår 2) · Originalfilen har redan raderats från servern; krypterad staging rensas automatiskt vid import/avbryt (max 24 h).
              </p>
            </div>
            <button type="button" id="ugate-close-x" class="rounded p-1 text-slate-400 hover:bg-slate-100">✕</button>
          </div>

          <!-- Mallbanner -->
          <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg border px-3.5 py-2.5 text-xs ${bannerCls}">
            <div>
              <div class="font-semibold">${bannerBadge}</div>
              <div class="mt-0.5 text-[11px] opacity-90">${bannerSub}</div>
            </div>
            <button type="button" id="ai-tpl-toggle-btn" class="shrink-0 rounded-md border border-current/20 bg-white/80 px-2.5 py-1 text-[11px] font-semibold hover:bg-white">
              ${panelOpen ? 'Dölj mallregler' : 'Visa / justera mall'}
            </button>
          </div>

          ${bc.status === 'MISMATCH' ? `
            <div class="rounded-lg border border-amber-300 bg-amber-50 p-3 text-xs text-amber-950 space-y-1">
              <div><strong>${isPension ? 'Kontrollsummeavvikelse (bcmath):' : 'Saldoavvikelse (bcmath):'}</strong> ${esc(bc.message || 'Kontrollera värdena nedan eller justera mallen.')}</div>
              ${(bc.mismatches || []).length > 1 ? `
                <ul class="list-disc pl-4 space-y-0.5 text-[11px]">
                  ${bc.mismatches.map((mm) => `<li>${esc(mm.message || `Rad ${mm.row_no}: diff ${mm.diff}`)}</li>`).join('')}
                </ul>
              ` : ''}
            </div>
          ` : ''}

          ${readOnly ? `
            <div class="rounded-lg border border-slate-200 bg-slate-50 p-3 text-xs text-slate-700">
              ${esc(d.rb_message || 'Endast Familjeadministratör kan bekräfta AI-extraherade dokument.')}
            </div>
          ` : ''}

          <!-- Stegindikator -->
          <div class="flex items-center gap-2">
            <button type="button" data-ugate-step="A" class="rounded-lg px-3 py-1.5 text-xs font-semibold ${isStepA ? 'bg-teal-700 text-white' : 'bg-slate-100 text-slate-700'}">
              ${isPension ? `Steg A: Granska pensionskonton (${pensionAccounts.length})` : `Steg A: Granska &amp; redigera rader (${rows.length})`}
            </button>
            <button type="button" data-ugate-step="B" class="rounded-lg px-3 py-1.5 text-xs font-semibold ${!isStepA ? 'bg-teal-700 text-white' : 'bg-slate-100 text-slate-700'}">
              Steg B: Konton &amp; källa ${unknownAccounts.length > 0 ? `(${unknownAccounts.length} nya)` : (knownAccounts.length > 0 ? '(matchat)' : '')}
            </button>
          </div>

          ${isStepA ? `
            <div class="space-y-4">
              <!-- Importmall & mappningsregler (kollapsbar) -->
              ${panelOpen ? `
                <div class="rounded-xl border border-slate-200 bg-slate-50/80 p-4 space-y-3">
                  <div class="flex flex-wrap items-center justify-between gap-2">
                    <h4 class="text-xs font-semibold uppercase tracking-wider text-slate-700">Importmall &amp; mappningsregler (0 PII)</h4>
                    <span class="text-[11px] text-slate-500">Kontonummer, personnummer och kundbelopp tvättas alltid bort automatiskt.</span>
                  </div>
                  <div class="grid grid-cols-12 gap-3">
                    <div class="col-span-5">
                      <label class="block text-[11px] font-medium text-slate-600">Mallnamn</label>
                      <input type="text" id="ai-tpl-name" value="${esc(bpDraft.template_name || '')}" ${readOnly ? 'disabled' : ''}
                        placeholder="T.ex. minPension — Tjänstepension"
                        class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs">
                    </div>
                    <div class="col-span-3">
                      <label class="block text-[11px] font-medium text-slate-600">Källa</label>
                      <input type="text" id="ai-doc-source-name" value="${esc(gm.aiSourceName || '')}" ${readOnly ? 'disabled' : ''}
                        placeholder="T.ex. minPension, SBAB"
                        class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs">
                    </div>
                    <div class="col-span-4">
                      <label class="block text-[11px] font-medium text-slate-600">Måldomän</label>
                      <select id="ai-doc-target-domain" ${readOnly ? 'disabled' : ''} class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs">
                        <option value="BANK_TRANSACTIONS" ${domain === 'BANK_TRANSACTIONS' ? 'selected' : ''}>Banktransaktioner</option>
                        <option value="INVESTMENT_TRANSACTIONS" ${domain === 'INVESTMENT_TRANSACTIONS' ? 'selected' : ''}>Investeringstransaktioner</option>
                        <option value="INVESTMENT_POSITIONS" ${domain === 'INVESTMENT_POSITIONS' ? 'selected' : ''}>Investeringspositioner</option>
                        <option value="ACCOUNT_BALANCES" ${domain === 'ACCOUNT_BALANCES' ? 'selected' : ''}>Kontosaldon</option>
                        <option value="PENSION_SNAPSHOT" ${domain === 'PENSION_SNAPSHOT' ? 'selected' : ''}>Pensionsöversikt (PENSION_SNAPSHOT)</option>
                      </select>
                    </div>
                  </div>
                  <div class="grid grid-cols-2 gap-3">
                    <div>
                      <label class="block text-[11px] font-medium text-slate-600">Extraktionsregler (1 regel per rad)</label>
                      <textarea id="ai-tpl-extraction-rules" rows="3" ${readOnly ? 'disabled' : ''}
                        placeholder="T.ex. Använd 'Intjänat kapital' som belopp..."
                        class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs leading-relaxed">${esc(bpDraft.extraction_rules_text || '')}</textarea>
                    </div>
                    <div>
                      <label class="block text-[11px] font-medium text-slate-600">Ignorera-regler (1 regel per rad)</label>
                      <textarea id="ai-tpl-ignore-rules" rows="3" ${readOnly ? 'disabled' : ''}
                        placeholder="T.ex. Ignorera sidfötter och 'Övriga innehav'..."
                        class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs leading-relaxed">${esc(bpDraft.ignore_rules_text || '')}</textarea>
                    </div>
                  </div>
                  ${canRefine ? `
                    <div class="rounded-lg border border-teal-200 bg-teal-50/50 p-3 space-y-2">
                      <label class="block text-[11px] font-semibold text-teal-900">Justera mallen (beskriv på svenska vad som blev fel)</label>
                      <div class="flex gap-2">
                        <input type="text" id="ai-tpl-feedback" value="${esc(gm.userFeedback || '')}" ${gm.refiningTemplate ? 'disabled' : ''}
                          placeholder="T.ex. Använd 'Intjänat kapital' som belopp, inte 'Summa inbetald pension'. Hämta bolagsnamnet från rubriken ovanför försäkringen."
                          class="flex-1 rounded-lg border border-teal-300 bg-white px-3 py-1.5 text-xs focus:border-teal-600 focus:outline-none">
                        <button type="button" id="ai-tpl-refine-btn" ${gm.refiningTemplate ? 'disabled' : ''}
                          class="shrink-0 inline-flex items-center gap-1.5 rounded-lg bg-teal-700 px-3.5 py-1.5 text-xs font-semibold text-white hover:bg-teal-800 disabled:opacity-50">
                          ${gm.refiningTemplate ? 'Förfinar mall…' : '↻ Uppdatera mall &amp; testa igen'}
                        </button>
                      </div>
                    </div>
                  ` : ''}
                  ${canSaveBp ? `
                    <label class="flex items-start gap-2 text-xs text-slate-800 cursor-pointer pt-0.5">
                      <input type="checkbox" id="ai-tpl-save-cb" ${gm.saveBlueprint ? 'checked' : ''} class="mt-0.5 rounded border-slate-300 text-teal-700">
                      <span>
                        <strong>Spara/uppdatera som verifierad dokumentmall för framtida importer</strong>
                        <span class="block text-[11px] text-slate-500">Inga kontonummer, personnummer eller faktiska kundbelopp lagras i mallen.</span>
                      </span>
                    </label>
                  ` : ''}
                </div>
              ` : `
                <div class="flex flex-wrap items-center justify-between gap-2 text-xs">
                  <div class="text-slate-600">
                    Källa: <strong>${esc(gm.aiSourceName || '')}</strong> · Domän: <strong>${esc(domain)}</strong>
                  </div>
                  ${canSaveBp ? `
                    <label class="flex items-center gap-1.5 text-[11px] text-slate-600 cursor-pointer">
                      <input type="checkbox" id="ai-tpl-save-cb" ${gm.saveBlueprint ? 'checked' : ''} class="rounded border-slate-300 text-teal-700">
                      Spara/uppdatera verifierad mall
                    </label>
                  ` : ''}
                </div>
              `}

              ${isPension ? `
                <!-- PENSION_SNAPSHOT: Redigerbar pensionsöversikt med expanderbara fondrader -->
                <div class="flex flex-wrap items-center justify-between gap-3 text-xs">
                  <div class="flex items-center gap-3">
                    <label class="flex items-center gap-1.5 text-slate-600">
                      <span>Dokumentsumma (SEK):</span>
                      <input type="text" id="ai-pension-doc-total" value="${esc(gm.documentTotalSek ?? '')}" placeholder="Valfri kontrollsumma" ${readOnly ? 'disabled' : ''}
                        class="w-32 rounded border border-slate-300 px-2 py-1 text-right text-xs tabular-nums">
                    </label>
                    <span class="text-slate-500 tabular-nums">
                      Summerat: <strong class="text-slate-900">${formatKr(bc.accounts_sum_sek || 0, 2)}</strong>
                    </span>
                  </div>
                  <div class="flex items-center gap-2">
                    <button type="button" id="ai-doc-recheck-btn" ${readOnly || gm.previewLoading ? 'disabled' : ''}
                      class="rounded-lg border border-teal-700 bg-white px-3 py-1.5 text-xs font-semibold text-teal-800 hover:bg-teal-50 disabled:opacity-40">
                      ${gm.previewLoading ? 'Kontrollerar…' : 'Räkna om kontrollsummor'}
                    </button>
                  </div>
                </div>

                <div class="space-y-2.5 max-h-[45vh] overflow-y-auto pr-1">
                  ${pensionAccounts.length === 0 ? `
                    <div class="rounded-lg border border-slate-200 bg-slate-50 p-6 text-center text-xs text-slate-500">
                      Inga pensionskonton hittades i dokumentet. Beskriv ovan vad AI ska leta efter och klicka <strong>Uppdatera mall &amp; testa igen</strong>.
                    </div>
                  ` : pensionAccounts.map((a, idx) => {
                    const rowNo = Number(a.row_no || (idx + 1));
                    const issues = mismatchByRow[rowNo] || [];
                    const errs = Array.isArray(a.validation_errors) ? a.validation_errors : [];
                    const hasIssue = issues.length > 0 || errs.length > 0;
                    const funds = Array.isArray(a.funds) ? a.funds : [];
                    const fundSum = funds.reduce((s, f) => s + (Number.parseFloat(String(f.value_sek || '0')) || 0), 0);
                    return `
                      <div class="rounded-lg border ${hasIssue ? 'border-amber-300 bg-amber-50/40' : 'border-slate-200 bg-white'} p-3.5 space-y-2 text-xs">
                        <div class="grid grid-cols-12 gap-2 items-end">
                          <div class="col-span-3">
                            <label class="block text-[10px] font-medium text-slate-500">Pensionsbolag</label>
                            <input type="text" data-ai-pacc="${idx}" data-ai-pfield="institution" value="${esc(a.institution || '')}" ${readOnly ? 'disabled' : ''}
                              class="mt-0.5 w-full rounded border border-slate-300 bg-white px-2 py-1 text-xs font-semibold">
                          </div>
                          <div class="col-span-3">
                            <label class="block text-[10px] font-medium text-slate-500">Produktnamn</label>
                            <input type="text" data-ai-pacc="${idx}" data-ai-pfield="product_name" value="${esc(a.product_name || '')}" ${readOnly ? 'disabled' : ''}
                              class="mt-0.5 w-full rounded border border-slate-300 bg-white px-2 py-1 text-xs">
                          </div>
                          <div class="col-span-2">
                            <label class="block text-[10px] font-medium text-slate-500">Kategori</label>
                            <select data-ai-pacc="${idx}" data-ai-pfield="pension_category" ${readOnly ? 'disabled' : ''} class="mt-0.5 w-full rounded border border-slate-300 bg-white px-1.5 py-1 text-xs">
                              <option value="PUBLIC" ${a.pension_category === 'PUBLIC' ? 'selected' : ''}>Allmän</option>
                              <option value="OCCUPATIONAL" ${a.pension_category === 'OCCUPATIONAL' ? 'selected' : ''}>Tjänstepension</option>
                              <option value="PRIVATE" ${a.pension_category === 'PRIVATE' ? 'selected' : ''}>Privat</option>
                            </select>
                          </div>
                          <div class="col-span-2">
                            <label class="block text-[10px] font-medium text-slate-500">Värdedatum</label>
                            <input type="text" data-ai-pacc="${idx}" data-ai-pfield="value_date" value="${esc(a.value_date || '')}" placeholder="YYYY-MM-DD" ${readOnly ? 'disabled' : ''}
                              class="mt-0.5 w-full rounded border border-slate-300 bg-white px-2 py-1 text-xs tabular-nums">
                          </div>
                          <div class="col-span-2 flex items-end gap-1">
                            <div class="flex-1">
                              <label class="block text-[10px] font-medium text-slate-500 text-right">Kapital (kr)</label>
                              <input type="text" data-ai-pacc="${idx}" data-ai-pfield="capital_sek" value="${esc(a.capital_sek ?? '')}" ${readOnly ? 'disabled' : ''}
                                class="mt-0.5 w-full rounded border border-slate-300 bg-white px-2 py-1 text-right text-xs font-semibold tabular-nums">
                            </div>
                            ${!readOnly ? `<button type="button" data-ai-del-pacc="${idx}" title="Ta bort konto" class="rounded px-1.5 py-1 text-rose-600 hover:bg-rose-100">✕</button>` : ''}
                          </div>
                        </div>

                        <div class="flex flex-wrap items-center justify-between gap-2 text-[11px] text-slate-600 pt-0.5">
                          <div class="flex flex-wrap items-center gap-2">
                            <span class="inline-flex rounded-full border px-2 py-0.5 text-[10px] font-semibold ${catClasses[a.pension_category] || catClasses.OCCUPATIONAL}">${esc(catLabels[a.pension_category] || a.pension_category)}</span>
                            <span class="text-slate-500">${esc(subLabels[a.pension_subtype] || a.pension_subtype)}</span>
                            <span class="tabular-nums text-slate-500">Nr: ${esc(a.policy_masked || a.account_identifier_masked || '—')}</span>
                          </div>
                          <div class="flex flex-wrap items-center gap-3 tabular-nums">
                            <span>Uttagsstart: <strong>${esc(a.agreed_payout_start_month || '—')}</strong></span>
                            <span>Längd: <strong>${a.agreed_payout_duration_type === 'FIXED_YEARS' && a.agreed_payout_duration_years ? `${a.agreed_payout_duration_years} år` : 'Livet ut'}</strong></span>
                            ${a.earned_monthly_pension_sek ? `<span class="font-semibold text-teal-700">${formatKr(a.earned_monthly_pension_sek, 0)}/mån</span>` : ''}
                          </div>
                        </div>

                        ${hasIssue ? `
                          <div class="rounded border border-amber-300 bg-amber-50 px-2.5 py-1.5 text-[11px] text-amber-950">
                            ${[...errs, ...issues.map((im) => im.message || '')].filter(Boolean).map((m) => `<div>⚠ ${esc(m)}</div>`).join('')}
                          </div>
                        ` : ''}

                        ${funds.length > 0 ? `
                          <details class="rounded border border-slate-200 bg-slate-50/70">
                            <summary class="cursor-pointer select-none px-2.5 py-1.5 text-[11px] font-medium text-slate-700 flex items-center justify-between">
                              <span>Fonder (${funds.length} st)</span>
                              <span class="tabular-nums text-slate-600">Summa: ${formatKr(fundSum, 2)}</span>
                            </summary>
                            <div class="border-t border-slate-200 overflow-x-auto">
                              <table class="min-w-full divide-y divide-slate-200 text-[11px]">
                                <thead class="bg-slate-100/70 text-slate-500">
                                  <tr>
                                    <th class="px-2.5 py-1 text-left">Fond</th>
                                    <th class="px-2 py-1 text-left">ISIN</th>
                                    <th class="px-2 py-1 text-right">Andelar</th>
                                    <th class="px-2 py-1 text-right">Kurs</th>
                                    <th class="px-2.5 py-1 text-right">Värde (kr)</th>
                                    <th class="px-2 py-1 text-left">Datum</th>
                                  </tr>
                                </thead>
                                <tbody class="divide-y divide-slate-100 bg-white">
                                  ${funds.map((f) => `
                                    <tr>
                                      <td class="px-2.5 py-1 text-slate-800">${esc(f.fund_name)}</td>
                                      <td class="px-2 py-1 tabular-nums text-slate-500">${esc(f.isin || '—')}</td>
                                      <td class="px-2 py-1 text-right tabular-nums text-slate-700">${esc(f.units ?? '—')}</td>
                                      <td class="px-2 py-1 text-right tabular-nums text-slate-700">${esc(f.nav_price ?? '—')}</td>
                                      <td class="px-2.5 py-1 text-right font-medium tabular-nums text-slate-900">${formatKr(f.value_sek || 0, 2)}</td>
                                      <td class="px-2 py-1 tabular-nums text-slate-500">${esc(f.value_date || '—')}</td>
                                    </tr>
                                  `).join('')}
                                </tbody>
                              </table>
                            </div>
                          </details>
                        ` : ''}
                      </div>
                    `;
                  }).join('')}
                </div>
              ` : `
                <!-- Övriga 4 domäner: Redigerbar radtabell + rullande bcmath-saldokontroll -->
                <div class="flex flex-wrap items-center justify-between gap-3 text-xs">
                  <div class="flex flex-wrap items-center gap-4">
                    <label class="flex items-center gap-2 font-medium text-slate-700">
                      <input type="checkbox" id="ai-doc-invert-sign" ${gm.aiInvertSign ? 'checked' : ''} ${readOnly ? 'disabled' : ''} class="rounded border-slate-300 text-teal-700">
                      Invertera belopp (+/−) vid saldokontroll &amp; import
                    </label>
                    ${domain === 'ACCOUNT_BALANCES' || domain === 'INVESTMENT_POSITIONS' ? `
                      <label class="flex items-center gap-1.5 text-slate-600">
                        <span>Snapshot-datum:</span>
                        <input type="date" id="ai-doc-snapshot-date" value="${esc(gm.snapshotDate || '')}" ${readOnly ? 'disabled' : ''}
                          class="rounded border border-slate-300 px-2 py-1 text-xs tabular-nums">
                      </label>
                    ` : ''}
                  </div>
                  <div class="flex items-center gap-2">
                    <span class="text-[11px] tabular-nums text-slate-500">
                      ${gm.previewLoading ? 'Kontrollerar…' : `${gm.parseStats?.valid_count ?? 0}/${gm.parseStats?.total_data_rows ?? rows.length} giltiga`}
                    </span>
                    <button type="button" id="ai-doc-recheck-btn" ${readOnly || gm.previewLoading ? 'disabled' : ''}
                      class="rounded-lg border border-teal-700 bg-white px-3 py-1.5 text-xs font-semibold text-teal-800 hover:bg-teal-50 disabled:opacity-40">
                      Räkna om &amp; kontrollera saldo
                    </button>
                  </div>
                </div>

                <div class="overflow-x-auto max-h-[42vh] overflow-y-auto rounded-lg border border-slate-200">
                  <table class="min-w-full divide-y divide-slate-200 text-xs">
                    <thead class="bg-slate-50 text-slate-500 sticky top-0 z-10">
                      <tr>
                        <th class="px-2 py-2 text-left w-10">#</th>
                        <th class="px-2 py-2 text-left w-32">Datum</th>
                        ${domain === 'INVESTMENT_TRANSACTIONS' ? '<th class="px-2 py-2 text-left w-28">Typ</th>' : ''}
                        <th class="px-2 py-2 text-left">${domain === 'ACCOUNT_BALANCES' ? 'Konto / Notering' : (domain === 'BANK_TRANSACTIONS' ? 'Beskrivning' : 'Värdepapper')}</th>
                        ${domain === 'INVESTMENT_TRANSACTIONS' || domain === 'INVESTMENT_POSITIONS' ? '<th class="px-2 py-2 text-right w-24">Antal</th>' : ''}
                        <th class="px-2 py-2 text-right w-28">${domain === 'ACCOUNT_BALANCES' ? 'Saldo (SEK)' : (domain === 'INVESTMENT_POSITIONS' ? 'Markn.värde' : 'Belopp')}</th>
                        ${domain === 'BANK_TRANSACTIONS' ? '<th class="px-2 py-2 text-right w-28">Saldo</th>' : ''}
                        ${domain === 'INVESTMENT_POSITIONS' ? '<th class="px-2 py-2 text-right w-24">GAV</th>' : ''}
                        ${!readOnly ? '<th class="px-2 py-2 w-10"></th>' : ''}
                      </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                      ${rows.length === 0 ? '<tr><td colspan="7" class="px-3 py-6 text-center text-slate-400">Inga rader extraherade. Klicka "+ Lägg till rad" eller förfina mallen ovan.</td></tr>' : rows.map((r, idx) => {
                        const rowNo = Number(r.row_no || (idx + 1));
                        const mm = (mismatchByRow[rowNo] || [])[0] || null;
                        const errs = Array.isArray(r.validation_errors) ? r.validation_errors : [];
                        const hasIssue = Boolean(mm) || errs.length > 0;
                        const rowCls = mm ? 'bg-amber-50/90' : (errs.length > 0 ? 'bg-rose-50/80' : 'bg-white');
                        const amtValue = domain === 'ACCOUNT_BALANCES' ? (r.balance ?? r.amount ?? '') : (r.amount ?? '');
                        return `
                          <tr class="${rowCls}">
                            <td class="px-2 py-1.5 tabular-nums text-slate-500">${rowNo}</td>
                            <td class="px-1.5 py-1">
                              <input type="text" data-ai-row="${idx}" data-ai-field="date" value="${esc(r.date || '')}" placeholder="YYYY-MM-DD" ${readOnly ? 'disabled' : ''}
                                class="w-full rounded border border-slate-200 bg-white px-2 py-1 text-xs tabular-nums focus:border-teal-600 focus:outline-none">
                            </td>
                            ${domain === 'INVESTMENT_TRANSACTIONS' ? `
                              <td class="px-1.5 py-1">
                                <input type="text" data-ai-row="${idx}" data-ai-field="broker_type_raw" value="${esc(r.broker_type_raw || r.canonical_behavior_code || '')}" ${readOnly ? 'disabled' : ''}
                                  class="w-full rounded border border-slate-200 bg-white px-2 py-1 text-xs focus:border-teal-600 focus:outline-none">
                              </td>
                            ` : ''}
                            <td class="px-1.5 py-1">
                              <input type="text" data-ai-row="${idx}" data-ai-field="${domain === 'INVESTMENT_TRANSACTIONS' || domain === 'INVESTMENT_POSITIONS' ? 'instrument_name' : 'description'}" value="${esc(domain === 'INVESTMENT_TRANSACTIONS' || domain === 'INVESTMENT_POSITIONS' ? (r.instrument_name || r.description || '') : (r.description || ''))}" ${readOnly ? 'disabled' : ''}
                                class="w-full rounded border border-slate-200 bg-white px-2 py-1 text-xs focus:border-teal-600 focus:outline-none">
                              ${hasIssue ? `
                                <div class="mt-0.5 text-[10px] font-medium ${mm ? 'text-amber-800' : 'text-rose-700'}">
                                  ${mm ? `Förväntat saldo: ${esc(formatKr(mm.expected_balance, 2))} (avläst: ${esc(formatKr(mm.actual_balance, 2))}, diff ${esc(formatKr(mm.diff, 2))})` : esc(errs.join(' '))}
                                </div>
                              ` : ''}
                            </td>
                            ${domain === 'INVESTMENT_TRANSACTIONS' || domain === 'INVESTMENT_POSITIONS' ? `
                              <td class="px-1.5 py-1">
                                <input type="text" data-ai-row="${idx}" data-ai-field="quantity" value="${esc(r.quantity ?? '')}" ${readOnly ? 'disabled' : ''}
                                  class="w-full rounded border border-slate-200 bg-white px-2 py-1 text-right text-xs tabular-nums focus:border-teal-600 focus:outline-none">
                              </td>
                            ` : ''}
                            <td class="px-1.5 py-1">
                              <input type="text" data-ai-row="${idx}" data-ai-field="${domain === 'ACCOUNT_BALANCES' ? 'balance' : 'amount'}" value="${esc(amtValue)}" ${readOnly ? 'disabled' : ''}
                                class="w-full rounded border border-slate-200 bg-white px-2 py-1 text-right text-xs tabular-nums focus:border-teal-600 focus:outline-none">
                            </td>
                            ${domain === 'BANK_TRANSACTIONS' ? `
                              <td class="px-1.5 py-1">
                                <input type="text" data-ai-row="${idx}" data-ai-field="balance" value="${esc(r.balance ?? '')}" ${readOnly ? 'disabled' : ''}
                                  class="w-full rounded border border-slate-200 bg-white px-2 py-1 text-right text-xs tabular-nums focus:border-teal-600 focus:outline-none">
                              </td>
                            ` : ''}
                            ${domain === 'INVESTMENT_POSITIONS' ? `
                              <td class="px-1.5 py-1">
                                <input type="text" data-ai-row="${idx}" data-ai-field="avg_cost_sek" value="${esc(r.avg_cost_sek ?? '')}" ${readOnly ? 'disabled' : ''}
                                  class="w-full rounded border border-slate-200 bg-white px-2 py-1 text-right text-xs tabular-nums focus:border-teal-600 focus:outline-none">
                              </td>
                            ` : ''}
                            ${!readOnly ? `
                              <td class="px-1.5 py-1 text-center">
                                <button type="button" data-ai-del-row="${idx}" title="Ta bort rad" class="rounded px-1.5 py-0.5 text-rose-600 hover:bg-rose-100">✕</button>
                              </td>
                            ` : ''}
                          </tr>
                        `;
                      }).join('')}
                    </tbody>
                  </table>
                </div>

                ${!readOnly ? `
                  <div class="flex items-center justify-between">
                    <button type="button" id="ai-doc-add-row-btn" class="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50">
                      + Lägg till rad
                    </button>
                  </div>
                ` : ''}
              `}
            </div>
          ` : `
            <div class="space-y-3 max-h-[55vh] overflow-y-auto pr-1">
              ${knownAccounts.length > 0 ? `
                <div class="rounded-lg border border-emerald-200 bg-emerald-50 p-3.5 space-y-1.5">
                  <div class="text-xs font-semibold text-emerald-900">✓ Matchade konton via Blind Index</div>
                  ${knownAccounts.map((ka) => `
                    <div class="flex items-center justify-between text-xs text-emerald-800">
                      <span><strong>${esc(ka.display_name)}</strong></span>
                      <span class="tabular-nums">${ka.row_count} post(er)</span>
                    </div>
                  `).join('')}
                </div>
              ` : ''}

              ${ignoredAccounts.length > 0 ? `
                <div class="rounded-lg border border-slate-200 bg-slate-50 p-3 text-xs text-slate-600">
                  <strong>Ignorerade konton (${ignoredAccounts.length}):</strong> ${ignoredAccounts.map((ig) => esc(`${ig.institution || ''} ${ig.product_name || ig.label_masked}`.trim())).join(', ')}
                </div>
              ` : ''}

              ${unknownAccounts.length === 0 && gm.needsDefaultAccount ? `
                <div class="rounded-lg border border-slate-200 bg-slate-50 p-4 space-y-2">
                  <label class="block text-xs font-semibold text-slate-800">Välj målkonto för dokumentet</label>
                  <select id="ugate-default-account" ${readOnly ? 'disabled' : ''} class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm">
                    <option value="">Välj konto…</option>
                    ${familyAccounts.map((a) => `<option value="${a.id}" ${String(gm.defaultAccountId || '') === String(a.id) ? 'selected' : ''}>${esc(a.display_name)}${a.account_number_masked ? ` (${esc(a.account_number_masked)})` : ''} — ${esc(a.institution)}</option>`).join('')}
                  </select>
                </div>
              ` : unknownAccounts.length === 0 ? `
                <div class="rounded-lg border border-slate-200 bg-white p-4 text-xs text-slate-600">
                  Alla konton i dokumentet är redan kopplade eller ignorerade. Klicka på <strong>Bekräfta &amp; importera</strong> för att slutföra importen.
                </div>
              ` : unknownAccounts.map((u) => {
                const acctKey = u.account_key || u.bidx;
                const dec = gm.accountDecisions[acctKey] || gm.accountDecisions[u.bidx] || { action: 'CREATE_NEW', target_account_id: '', account_key: u.account_key || '', bidx: u.bidx || '', label_masked: u.label_masked || '', display_name: u.suggested_display_name || u.label_masked, account_category: u.suggested_account_category || d.suggested_account_category || (isPension ? 'PENSION' : 'LIQUID_BANK'), institution: u.suggested_institution || gm.aiSourceName || '', owner_user_id: selfId };
                const pm = u.pension_meta || null;
                return `
                  <div class="rounded-lg border border-slate-200 bg-slate-50 p-4 space-y-2.5">
                    <div class="flex flex-wrap items-center justify-between gap-2 text-xs">
                      <span class="font-semibold text-slate-900">
                        ${isPension ? esc(u.suggested_display_name || u.label_masked) : `Nytt konto: <span class="tabular-nums">${esc(u.label_masked)}</span>`}
                        ${isPension ? `<span class="ml-1 font-normal tabular-nums text-slate-500">(${esc(u.label_masked)})</span>` : ''}
                      </span>
                      <div class="flex items-center gap-2">
                        ${u.suggested_action === 'LINK_EXISTING' && u.suggested_target_account_id ? `
                          <span class="rounded-full border border-emerald-200 bg-emerald-50 px-2 py-0.5 text-[10px] font-semibold text-emerald-800" title="${esc(u.suggested_match_reason || '')}">
                            ${esc(u.suggested_match_reason || `Förslag: ${u.suggested_match_label || ''}`)}
                          </span>
                        ` : ''}
                        <span class="text-slate-500 tabular-nums">${pm && pm.capital_sek ? `${formatKr(pm.capital_sek, 0)}${pm.funds_count > 0 ? ` · ${pm.funds_count} fonder` : ''}` : `${u.row_count} rad(er)`}</span>
                      </div>
                    </div>
                    <div class="grid grid-cols-3 gap-2 text-xs">
                      <label class="flex items-center gap-1.5 rounded border p-2 cursor-pointer ${dec.action === 'LINK_EXISTING' ? 'border-teal-600 bg-teal-50/50' : 'border-slate-200 bg-white'}">
                        <input type="radio" name="ug_act_${esc(acctKey)}" data-ug-act="${esc(acctKey)}" value="LINK_EXISTING" ${dec.action === 'LINK_EXISTING' ? 'checked' : ''} ${readOnly ? 'disabled' : ''}>
                        Koppla till befintligt
                      </label>
                      <label class="flex items-center gap-1.5 rounded border p-2 cursor-pointer ${dec.action === 'CREATE_NEW' ? 'border-teal-600 bg-teal-50/50' : 'border-slate-200 bg-white'}">
                        <input type="radio" name="ug_act_${esc(acctKey)}" data-ug-act="${esc(acctKey)}" value="CREATE_NEW" ${dec.action === 'CREATE_NEW' ? 'checked' : ''} ${readOnly ? 'disabled' : ''}>
                        Skapa nytt konto
                      </label>
                      <label class="flex items-center gap-1.5 rounded border p-2 cursor-pointer ${dec.action === 'IGNORE_PERMANENT' ? 'border-rose-500 bg-rose-50/50' : 'border-slate-200 bg-white'}">
                        <input type="radio" name="ug_act_${esc(acctKey)}" data-ug-act="${esc(acctKey)}" value="IGNORE_PERMANENT" ${dec.action === 'IGNORE_PERMANENT' ? 'checked' : ''} ${readOnly ? 'disabled' : ''}>
                        Ignorera permanent
                      </label>
                    </div>
                    ${dec.action === 'LINK_EXISTING' ? `
                      <select data-ug-target="${esc(acctKey)}" ${readOnly ? 'disabled' : ''} class="w-full rounded border border-slate-300 bg-white px-2.5 py-1.5 text-xs">
                        <option value="">Välj befintligt konto…</option>
                        ${familyAccounts.filter((a) => !isPension || a.account_category === 'PENSION').map((a) => `<option value="${a.id}" ${String(dec.target_account_id) === String(a.id) ? 'selected' : ''}>${esc(a.display_name)}${a.account_number_masked ? ` (${esc(a.account_number_masked)})` : ''}</option>`).join('')}
                      </select>
                    ` : dec.action === 'CREATE_NEW' ? `
                      <div class="space-y-2">
                        <div class="grid grid-cols-3 gap-2">
                          <input type="text" data-ug-name="${esc(acctKey)}" value="${esc(dec.display_name || '')}" placeholder="Visningsnamn" ${readOnly ? 'disabled' : ''} class="rounded border border-slate-300 bg-white px-2.5 py-1.5 text-xs">
                          <input type="text" data-ug-inst="${esc(acctKey)}" value="${esc(dec.institution || gm.aiSourceName || '')}" placeholder="Institut" ${readOnly ? 'disabled' : ''} class="rounded border border-slate-300 bg-white px-2.5 py-1.5 text-xs">
                          <select data-ug-cat="${esc(acctKey)}" ${readOnly || memberPensionOnly || isPension ? 'disabled' : ''} class="rounded border border-slate-300 bg-white px-2 py-1.5 text-xs">
                            ${memberPensionOnly || isPension ? '<option value="PENSION" selected>Pensionssparande</option>' : `
                              <option value="LIQUID_BANK" ${dec.account_category === 'LIQUID_BANK' ? 'selected' : ''}>Bankkonto</option>
                              <option value="CREDIT_CARD" ${dec.account_category === 'CREDIT_CARD' ? 'selected' : ''}>Kreditkort</option>
                              <option value="INVESTMENT" ${dec.account_category === 'INVESTMENT' ? 'selected' : ''}>Investering</option>
                              <option value="PENSION" ${dec.account_category === 'PENSION' ? 'selected' : ''}>Pensionssparande</option>
                              <option value="RECEIVABLE" ${dec.account_category === 'RECEIVABLE' ? 'selected' : ''}>Fordran</option>
                              <option value="LIABILITY" ${dec.account_category === 'LIABILITY' ? 'selected' : ''}>Skuld / Lån</option>
                              <option value="MANUAL_ASSET" ${dec.account_category === 'MANUAL_ASSET' ? 'selected' : ''}>Manuell tillgång</option>
                            `}
                          </select>
                        </div>
                        <div data-ug-dup-host="${esc(acctKey)}">${renderDuplicateAccountWarning(acctKey, dec.display_name || '', familyAccounts, readOnly)}</div>
                        ${dec.account_category === 'PENSION' ? `
                          <div class="rounded border border-amber-200 bg-amber-50/70 p-2.5 flex flex-wrap items-center justify-between gap-2 text-xs">
                            <span class="font-medium text-amber-950">Ägare (familjemedlem) * <span class="font-normal text-amber-800">— kontot blir privat tills fullmakt ges</span></span>
                            ${!memberPensionOnly && familyMembers.length > 0 ? `
                              <select data-ug-owner="${esc(acctKey)}" ${readOnly ? 'disabled' : ''} class="rounded border border-amber-300 bg-white px-2 py-1 text-xs">
                                ${familyMembers.map((m) => {
                                  const uid = Number(m.user_id || m.id);
                                  const sel = Number(dec.owner_user_id || selfId) === uid;
                                  return `<option value="${uid}" ${sel ? 'selected' : ''}>${esc(m.display_name || m.email)}${uid === selfId ? ' (jag)' : ''}</option>`;
                                }).join('')}
                              </select>
                            ` : `<span class="font-semibold text-amber-900">${esc(window.MinEkonomiApp.getUser()?.display_name || 'Jag')}</span>`}
                          </div>
                        ` : ''}
                      </div>
                    ` : `
                      <input type="text" data-ug-reason="${esc(acctKey)}" value="${esc(dec.reason || 'Importeras via annan källa')}" placeholder="Orsak (valfri)" ${readOnly ? 'disabled' : ''} class="w-full rounded border border-slate-300 bg-white px-2.5 py-1.5 text-xs">
                    `}
                  </div>
                `;
              }).join('')}
            </div>
          `}

          <div class="flex items-center justify-between border-t border-slate-100 pt-3">
            <button type="button" id="ugate-cancel-btn" class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50">
              Avbryt &amp; radera staging
            </button>
            <div class="flex gap-2">
              ${isStepA ? `
                <button type="button" id="ugate-next-to-b-btn" class="rounded-lg bg-teal-700 px-4 py-2 text-xs font-semibold text-white hover:bg-teal-800">
                  Nästa: Konton &amp; källa →
                </button>
              ` : (!readOnly ? `
                <button type="button" id="ugate-confirm-btn" class="rounded-lg bg-teal-700 px-5 py-2 text-xs font-semibold text-white hover:bg-teal-800">
                  Bekräfta &amp; importera
                </button>
              ` : '')}
            </div>
          </div>
        </div>
      </div>
    `;
  }

  function renderUniversalGateModal() {
    const gm = state.universalGateModal;
    if (!gm) return '';
    if ((gm.data?.extraction_mode || '') === 'AI_DOCUMENT') {
      return renderAiDocumentGateModal();
    }

    const d = gm.data || {};
    const draft = gm.profileDraft || {};
    const pJson = draft.profile_json || {};
    const colMap = pJson.column_map || {};
    const rules = pJson.parsing_rules || {};
    const headers = gm.availableHeaders || [];
    const domain = draft.target_domain || 'BANK_TRANSACTIONS';
    const isStepA = gm.step === 'A';
    const isStepT = gm.step === 'T';
    const unknownTypes = gm.unknownTypes || [];
    const hasTypeStep = unknownTypes.length > 0;
    const pairedInfo = gm.pairedIssueDuplicates || { count: 0, samples: [] };
    const primitiveOpts = gm.primitiveOptions || [];
    const typeDecisions = gm.typeDecisions || {};

    const renderTypeConfidenceBadge = (conf) => {
      const n = Number(conf || 0);
      if (n >= 90) return `<span class="rounded-full border border-emerald-200 bg-emerald-50 px-2 py-0.5 text-[10px] font-semibold text-emerald-800 tabular-nums">${n} % säkerhet</span>`;
      if (n >= 70) return `<span class="rounded-full border border-amber-200 bg-amber-50 px-2 py-0.5 text-[10px] font-semibold text-amber-800 tabular-nums">${n} % säkerhet</span>`;
      return `<span class="rounded-full border border-rose-200 bg-rose-50 px-2 py-0.5 text-[10px] font-semibold text-rose-800 tabular-nums">${n} % säkerhet</span>`;
    };
    const readOnly = !d.can_confirm;

    const fieldOptions = {
      BANK_TRANSACTIONS: [
        ['booking_date', 'Bokföringsdatum *'],
        ['description', 'Beskrivning *'],
        ['amount', 'Belopp (enstaka kolumn)'],
        ['amount_debit', 'Belopp uttag (debet)'],
        ['amount_credit', 'Belopp insättning (kredit)'],
        ['running_balance_sek', 'Saldo'],
      ],
      INVESTMENT_TRANSACTIONS: [
        ['transaction_date', 'Transaktionsdatum *'],
        ['account', 'Konto (kontokolumn)'],
        ['broker_type_raw', 'Transaktionstyp *'],
        ['instrument_name', 'Värdepapper / Namn'],
        ['isin', 'ISIN'],
        ['quantity', 'Antal'],
        ['price_native', 'Kurs'],
        ['amount_sek', 'Belopp (SEK) *'],
        ['fee_sek', 'Courtage / Avgift'],
        ['instrument_currency', 'Instrumentvaluta'],
        ['transaction_currency', 'Transaktionsvaluta'],
        ['currency', 'Valuta (10/11-kol)'],
        ['fx_rate', 'Växelkurs'],
        ['realized_result_sek', 'Resultat (SEK)'],
      ],
      INVESTMENT_POSITIONS: [
        ['account', 'Kontonummer / Konto'],
        ['instrument_name', 'Namn *'],
        ['ticker', 'Kortnamn / Ticker'],
        ['isin', 'ISIN'],
        ['quantity', 'Antal / Volym *'],
        ['avg_cost_sek', 'GAV'],
        ['market_price_native', 'Senaste kurs (valfri)'],
        ['market_value_sek', 'Marknadsvärde (SEK)'],
        ['currency', 'Valuta'],
        ['asset_type', 'Typ'],
      ],
      ACCOUNT_BALANCES: [
        ['balance_date', 'Balansdatum'],
        ['balance_sek', 'Saldo (SEK) *'],
        ['account_name', 'Kontonamn / Anteckning'],
      ],
    }[domain] || [];

    const previewRows = gm.previewRows || [];
    const unknownAccounts = gm.unknownAccounts || [];
    const familyAccounts = d.family_accounts || state.accounts || [];
    const familyMembers = d.family_members || [];
    const memberPensionOnly = Boolean(d.member_pension_only_mode);
    const selfId = Number(d.current_user_id || window.MinEkonomiApp.getUser()?.id || 0);

    return `
      <div class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4 overflow-y-auto">
        <div class="w-full max-w-4xl rounded-xl border border-slate-200 bg-white p-6 shadow-2xl space-y-4 my-6">
          <div class="flex items-start justify-between gap-3 border-b border-slate-100 pb-3">
            <div>
              <div class="flex items-center gap-2">
                <h3 class="text-base font-semibold text-slate-900">Universal Pre-Import Gate</h3>
                <span class="rounded-full bg-indigo-50 border border-indigo-200 px-2 py-0.5 text-[11px] font-semibold text-indigo-700 tabular-nums">
                  AI-konfidens ${d.confidence_pct ?? 0} %
                </span>
              </div>
              <p class="mt-0.5 text-xs text-slate-500">
                Fil: <strong>${esc(d.filename)}</strong> (${esc(d.file_kind)}) · Källfilen har redan raderats från servern och hålls krypterad i 24 h.
              </p>
            </div>
            <button type="button" id="ugate-close-x" class="rounded p-1 text-slate-400 hover:bg-slate-100">✕</button>
          </div>

          ${(d.gate_reasons || []).length > 0 ? `
            <div class="rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900 space-y-1">
              <div class="font-semibold">Orsaker till paus innan import:</div>
              <ul class="list-disc pl-4 space-y-0.5">
                ${(d.gate_reasons || []).map((r) => `<li>${esc(r)}</li>`).join('')}
              </ul>
            </div>
          ` : ''}

          ${readOnly ? `
            <div class="rounded-lg border border-slate-200 bg-slate-50 p-3 text-xs text-slate-700">
              ${esc(d.rb_message || 'Endast Familjeadministratör kan bekräfta nya formatprofiler eller kontobeslut.')}
            </div>
          ` : ''}

          <!-- Stegindikator -->
          <div class="flex flex-wrap items-center gap-2">
            <button type="button" data-ugate-step="A" class="rounded-lg px-3 py-1.5 text-xs font-semibold ${isStepA ? 'bg-teal-700 text-white' : 'bg-slate-100 text-slate-700'}">
              Steg A: Format &amp; förhandsvisning
            </button>
            ${hasTypeStep ? `
              <button type="button" data-ugate-step="T" class="rounded-lg px-3 py-1.5 text-xs font-semibold ${isStepT ? 'bg-teal-700 text-white' : 'bg-amber-50 text-amber-900 border border-amber-200'}">
                Transaktionstyper (${unknownTypes.length})
              </button>
            ` : ''}
            <button type="button" data-ugate-step="B" class="rounded-lg px-3 py-1.5 text-xs font-semibold ${!isStepA && !isStepT ? 'bg-teal-700 text-white' : 'bg-slate-100 text-slate-700'}">
              Steg B: Konton &amp; källa ${unknownAccounts.length > 0 ? `(${unknownAccounts.length})` : ''}
            </button>
          </div>

          ${pairedInfo.count > 0 ? `
            <label class="flex items-start gap-2.5 rounded-lg border border-teal-200 bg-teal-50/60 p-3 text-xs text-teal-950 cursor-pointer">
              <input type="checkbox" id="ugate-dedup-paired" ${gm.deduplicatePairedIssueQty !== false ? 'checked' : ''} ${readOnly ? 'disabled' : ''} class="mt-0.5 rounded border-teal-400 text-teal-700">
              <span>
                <strong>Dubbelbokade emissionsrader upptäckta:</strong> Hittade <span class="tabular-nums font-semibold">${pairedInfo.count}</span> tillfällen där samma aktieantal står på både betalningsraden och leveransraden samma dag — räkna antalet bara en gång (rekommenderas).
              </span>
            </label>
          ` : ''}

          ${isStepA ? `
            <div class="space-y-4">
              <div class="grid grid-cols-12 gap-3">
                <div class="col-span-4">
                  <label class="block text-[11px] font-medium text-slate-600">Källa / Institut</label>
                  <input type="text" id="ugate-source-name" value="${esc(draft.source_name || '')}" ${readOnly ? 'disabled' : ''}
                    class="mt-1 w-full rounded-lg border border-slate-300 px-2.5 py-1.5 text-sm">
                </div>
                <div class="col-span-4">
                  <label class="block text-[11px] font-medium text-slate-600">Måldomän</label>
                  <select id="ugate-target-domain" ${readOnly ? 'disabled' : ''} class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm">
                    <option value="BANK_TRANSACTIONS" ${domain === 'BANK_TRANSACTIONS' ? 'selected' : ''}>Banktransaktioner</option>
                    <option value="INVESTMENT_TRANSACTIONS" ${domain === 'INVESTMENT_TRANSACTIONS' ? 'selected' : ''}>Investeringstransaktioner</option>
                    <option value="INVESTMENT_POSITIONS" ${domain === 'INVESTMENT_POSITIONS' ? 'selected' : ''}>Investeringspositioner</option>
                    <option value="ACCOUNT_BALANCES" ${domain === 'ACCOUNT_BALANCES' ? 'selected' : ''}>Kontosaldon</option>
                  </select>
                </div>
                <div class="col-span-2">
                  <label class="block text-[11px] font-medium text-slate-600">Rubrikrad</label>
                  <select id="ugate-header-row" ${readOnly ? 'disabled' : ''} class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2 py-1.5 text-xs tabular-nums">
                    ${(d.raw_header_candidates || []).map((hc) => `
                      <option value="${hc.row_index}" ${Number(pJson.header_row_index || 0) === Number(hc.row_index) ? 'selected' : ''}>
                        Rad ${hc.row_index + 1}
                      </option>
                    `).join('')}
                  </select>
                </div>
                <div class="col-span-2">
                  <label class="block text-[11px] font-medium text-slate-600">Decimaltecken</label>
                  <select id="ugate-decimal-sep" ${readOnly ? 'disabled' : ''} class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2 py-1.5 text-sm">
                    <option value="," ${(rules.decimal_separator || ',') === ',' ? 'selected' : ''}>Komma (,)</option>
                    <option value="." ${rules.decimal_separator === '.' ? 'selected' : ''}>Punkt (.)</option>
                  </select>
                </div>
              </div>

              <div class="flex flex-wrap items-center gap-4 text-xs">
                <label class="flex items-center gap-2 font-medium text-slate-700">
                  <input type="checkbox" id="ugate-invert-sign" ${rules.invert_amount_sign ? 'checked' : ''} ${readOnly ? 'disabled' : ''} class="rounded border-slate-300 text-teal-700">
                  Invertera belopp (+/−)
                </label>
                ${domain === 'ACCOUNT_BALANCES' || domain === 'INVESTMENT_POSITIONS' ? `
                  <label class="flex items-center gap-2 text-slate-700">
                    <span>Snapshot-datum:</span>
                    <input type="date" id="ugate-snapshot-date" value="${esc(gm.snapshotDate || '')}" ${readOnly ? 'disabled' : ''}
                      class="rounded border border-slate-300 px-2 py-1 text-xs tabular-nums">
                  </label>
                ` : ''}
                ${!readOnly ? `
                  <button type="button" id="ugate-reanalyze-ai-btn" ${gm.aiReanalyzing ? 'disabled' : ''}
                    class="ml-auto rounded-lg border border-indigo-300 bg-indigo-50 px-3 py-1.5 text-xs font-semibold text-indigo-800 hover:bg-indigo-100 disabled:opacity-50 disabled:cursor-not-allowed">
                    ${gm.aiReanalyzing ? 'Analyserar med AI…' : 'Analysera format med AI'}
                  </button>
                  <label class="flex items-center gap-2 font-medium text-teal-800">
                    <input type="checkbox" id="ugate-save-profile" ${gm.saveProfile ? 'checked' : ''} class="rounded border-slate-300 text-teal-700">
                    Spara som verifierad formatprofil
                  </label>
                ` : ''}
              </div>

              <div class="grid grid-cols-3 gap-2.5 rounded-lg border border-slate-200 bg-slate-50 p-3">
                ${fieldOptions.map(([key, label]) => `
                  <div>
                    <label class="block text-[11px] font-medium text-slate-600">${esc(label)}</label>
                    <select data-ugate-col="${esc(key)}" ${readOnly ? 'disabled' : ''} class="mt-0.5 w-full rounded border border-slate-300 bg-white px-2 py-1 text-xs">
                      <option value="">— Ej mappad —</option>
                      ${headers.map((h) => `<option value="${esc(h)}" ${colMap[key] === h ? 'selected' : ''}>${esc(h)}</option>`).join('')}
                    </select>
                  </div>
                `).join('')}
              </div>

              <div class="space-y-1.5">
                <div class="flex items-center justify-between">
                  <span class="text-xs font-semibold text-slate-800">Live-förhandsvisning (5 tolkade rader)</span>
                  <span class="text-[11px] tabular-nums text-slate-500">
                    ${gm.previewLoading ? 'Uppdaterar…' : `${gm.parseStats?.valid_count ?? 0} giltiga · ${gm.parseStats?.validity_pct ?? 0} %`}
                  </span>
                </div>
                <div class="overflow-x-auto rounded-lg border border-slate-200">
                  <table class="min-w-full divide-y divide-slate-200 text-xs">
                    <thead class="bg-slate-50 text-slate-500">
                      <tr>
                        <th class="px-3 py-2 text-left">Datum</th>
                        <th class="px-3 py-2 text-left">Beskrivning / Värdepapper</th>
                        <th class="px-3 py-2 text-right">Belopp / Saldo</th>
                        <th class="px-3 py-2 text-left">Status</th>
                      </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                      ${previewRows.length === 0 ? '<tr><td colspan="4" class="px-3 py-4 text-center text-slate-400">Inga tolkade rader — kontrollera kolumnmappningen.</td></tr>' : previewRows.map((pr) => {
                        const dt = pr.booking_date || pr.transaction_date || pr.snapshot_date || '—';
                        const txt = pr.description_clean || pr.instrument_name || pr.note || '—';
                        const amtVal = pr.amount_sek ?? pr.balance_sek ?? pr.market_value_sek ?? null;
                        const isNeg = amtVal !== null && String(amtVal).startsWith('-');
                        return `
                          <tr>
                            <td class="px-3 py-1.5 tabular-nums text-slate-700">${esc(dt)}</td>
                            <td class="px-3 py-1.5 text-slate-900">${esc(txt)}</td>
                            <td class="px-3 py-1.5 text-right font-medium tabular-nums ${isNeg ? 'text-rose-700' : 'text-emerald-700'}">${amtVal !== null ? formatKr(amtVal, 2) : '—'}</td>
                            <td class="px-3 py-1.5">${pr.valid ? '<span class="text-emerald-700 font-medium">OK</span>' : `<span class="text-amber-700">${esc(pr.error_message || 'Ogiltig')}</span>`}</td>
                          </tr>
                        `;
                      }).join('')}
                    </tbody>
                  </table>
                </div>
              </div>
            </div>
          ` : isStepT ? `
            <div class="space-y-3 max-h-[55vh] overflow-y-auto pr-1">
              <div class="flex flex-wrap items-center justify-between gap-2 text-xs text-slate-600">
                <span>Bekräfta vad varje okänd transaktionstyp betyder. Ditt val sparas för framtida importer (0 AI-tokens nästa gång).</span>
                <span class="tabular-nums font-semibold text-slate-800">${gm.previewLoading ? 'Uppdaterar…' : `${gm.parseStats?.valid_count ?? 0} giltiga · ${gm.parseStats?.validity_pct ?? 0} %`}</span>
              </div>
              ${unknownTypes.map((ut) => {
                const norm = ut.raw_type_normalized;
                const selectedPrim = typeDecisions[norm] || ut.suggested_primitive || '';
                return `
                  <div class="rounded-lg border border-slate-200 bg-slate-50 p-3.5 space-y-2">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                      <div class="flex flex-wrap items-center gap-2">
                        <span class="text-sm font-semibold text-slate-900">${esc(ut.raw_type)}</span>
                        <span class="rounded bg-slate-200/70 px-1.5 py-0.5 text-[10px] font-semibold text-slate-700 tabular-nums">${ut.row_count} rader</span>
                        <span class="rounded-full border border-slate-200 bg-white px-2 py-0.5 text-[10px] font-medium text-slate-600">${esc(ut.pattern_badge || '')}</span>
                      </div>
                      ${renderTypeConfidenceBadge(ut.confidence)}
                    </div>
                    <select data-ugate-type-norm="${esc(norm)}" ${readOnly ? 'disabled' : ''} class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-medium text-slate-900">
                      ${primitiveOpts.map((opt) => `<option value="${esc(opt.code)}" ${selectedPrim === opt.code ? 'selected' : ''}>${esc(opt.label)}</option>`).join('')}
                    </select>
                    <div class="text-[11px] text-slate-500">${esc(ut.ai_reason || '')}</div>
                  </div>
                `;
              }).join('')}
            </div>
          ` : `
            <div class="space-y-3 max-h-[55vh] overflow-y-auto pr-1">
              ${unknownAccounts.length === 0 ? `
                <div class="rounded-lg border border-slate-200 bg-slate-50 p-4 space-y-2">
                  <label class="block text-xs font-semibold text-slate-800">Välj målkonto för denna fil</label>
                  <select id="ugate-default-account" ${readOnly ? 'disabled' : ''} class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm">
                    <option value="">Välj konto…</option>
                    ${familyAccounts.map((a) => `<option value="${a.id}" ${String(gm.defaultAccountId || '') === String(a.id) ? 'selected' : ''}>${esc(a.display_name)}${a.account_number_masked ? ` (${esc(a.account_number_masked)})` : ''} — ${esc(a.institution)}</option>`).join('')}
                  </select>
                  ${!readOnly ? `
                    <label class="flex items-center gap-2 text-xs text-slate-700">
                      <input type="checkbox" id="ugate-save-default-acct" ${gm.saveDefaultAccount ? 'checked' : ''} class="rounded border-slate-300 text-teal-700">
                      Spara som standardkonto för denna formatprofil
                    </label>
                  ` : ''}
                </div>
              ` : unknownAccounts.map((u) => {
                const acctKey = u.account_key || u.bidx;
                const dec = gm.accountDecisions[acctKey] || gm.accountDecisions[u.bidx] || { action: 'CREATE_NEW', target_account_id: '', account_key: u.account_key || '', bidx: u.bidx || '', label_masked: u.label_masked || '', display_name: u.suggested_display_name || u.label_masked, account_category: u.suggested_account_category || d.suggested_account_category || 'LIQUID_BANK', institution: u.suggested_institution || '' };
                return `
                  <div class="rounded-lg border border-slate-200 bg-slate-50 p-4 space-y-2.5">
                    <div class="flex flex-wrap items-center justify-between gap-2 text-xs">
                      <span class="font-semibold text-slate-900">Konto: <span class="tabular-nums">${esc(u.display_label || u.label_masked)}</span></span>
                      <div class="flex items-center gap-2">
                        ${u.suggested_action === 'LINK_EXISTING' && u.suggested_target_account_id ? `
                          <span class="rounded-full border border-emerald-200 bg-emerald-50 px-2 py-0.5 text-[10px] font-semibold text-emerald-800" title="${esc(u.suggested_match_reason || '')}">
                            ${esc(u.suggested_match_reason || `Förslag: Koppla till befintligt · ${u.suggested_match_label || ''}`)}
                          </span>
                        ` : ''}
                        <span class="text-slate-500 tabular-nums">${u.row_count} rader</span>
                      </div>
                    </div>
                    <div class="grid grid-cols-3 gap-2 text-xs">
                      <label class="flex items-center gap-1.5 rounded border p-2 cursor-pointer ${dec.action === 'LINK_EXISTING' ? 'border-teal-600 bg-teal-50/50' : 'border-slate-200 bg-white'}">
                        <input type="radio" name="ug_act_${esc(acctKey)}" data-ug-act="${esc(acctKey)}" value="LINK_EXISTING" ${dec.action === 'LINK_EXISTING' ? 'checked' : ''} ${readOnly ? 'disabled' : ''}>
                        Koppla till befintligt
                      </label>
                      <label class="flex items-center gap-1.5 rounded border p-2 cursor-pointer ${dec.action === 'CREATE_NEW' ? 'border-teal-600 bg-teal-50/50' : 'border-slate-200 bg-white'}">
                        <input type="radio" name="ug_act_${esc(acctKey)}" data-ug-act="${esc(acctKey)}" value="CREATE_NEW" ${dec.action === 'CREATE_NEW' ? 'checked' : ''} ${readOnly ? 'disabled' : ''}>
                        Skapa nytt konto
                      </label>
                      <label class="flex items-center gap-1.5 rounded border p-2 cursor-pointer ${dec.action === 'IGNORE_PERMANENT' ? 'border-rose-500 bg-rose-50/50' : 'border-slate-200 bg-white'}">
                        <input type="radio" name="ug_act_${esc(acctKey)}" data-ug-act="${esc(acctKey)}" value="IGNORE_PERMANENT" ${dec.action === 'IGNORE_PERMANENT' ? 'checked' : ''} ${readOnly ? 'disabled' : ''}>
                        Ignorera permanent
                      </label>
                    </div>
                    ${dec.action === 'LINK_EXISTING' ? `
                      <select data-ug-target="${esc(acctKey)}" ${readOnly ? 'disabled' : ''} class="w-full rounded border border-slate-300 bg-white px-2.5 py-1.5 text-xs">
                        <option value="">Välj befintligt konto…</option>
                        ${familyAccounts.map((a) => `<option value="${a.id}" ${String(dec.target_account_id) === String(a.id) ? 'selected' : ''}>${esc(a.display_name)}${a.account_number_masked ? ` (${esc(a.account_number_masked)})` : ''}</option>`).join('')}
                      </select>
                    ` : dec.action === 'CREATE_NEW' ? `
                      <div class="space-y-2">
                        <div class="grid grid-cols-3 gap-2">
                          <input type="text" data-ug-name="${esc(acctKey)}" value="${esc(dec.display_name || '')}" placeholder="Visningsnamn" ${readOnly ? 'disabled' : ''} class="rounded border border-slate-300 bg-white px-2.5 py-1.5 text-xs">
                          <input type="text" data-ug-inst="${esc(acctKey)}" value="${esc(dec.institution || '')}" placeholder="T.ex. Avanza" ${readOnly ? 'disabled' : ''} class="rounded border border-slate-300 bg-white px-2.5 py-1.5 text-xs">
                          <select data-ug-cat="${esc(acctKey)}" ${readOnly || memberPensionOnly ? 'disabled' : ''} class="rounded border border-slate-300 bg-white px-2 py-1.5 text-xs">
                            ${memberPensionOnly ? '<option value="PENSION" selected>Pensionssparande</option>' : `
                              <option value="LIQUID_BANK" ${dec.account_category === 'LIQUID_BANK' ? 'selected' : ''}>Bankkonto</option>
                              <option value="CREDIT_CARD" ${dec.account_category === 'CREDIT_CARD' ? 'selected' : ''}>Kreditkort</option>
                              <option value="INVESTMENT" ${dec.account_category === 'INVESTMENT' ? 'selected' : ''}>Investering</option>
                              <option value="PENSION" ${dec.account_category === 'PENSION' ? 'selected' : ''}>Pensionssparande</option>
                              <option value="RECEIVABLE" ${dec.account_category === 'RECEIVABLE' ? 'selected' : ''}>Fordran</option>
                              <option value="LIABILITY" ${dec.account_category === 'LIABILITY' ? 'selected' : ''}>Skuld / Lån</option>
                              <option value="MANUAL_ASSET" ${dec.account_category === 'MANUAL_ASSET' ? 'selected' : ''}>Manuell tillgång</option>
                            `}
                          </select>
                        </div>
                        <div data-ug-dup-host="${esc(acctKey)}">${renderDuplicateAccountWarning(acctKey, dec.display_name || '', familyAccounts, readOnly)}</div>
                        ${dec.account_category === 'PENSION' ? `
                          <div class="rounded border border-amber-200 bg-amber-50/70 p-2.5 flex flex-wrap items-center justify-between gap-2 text-xs">
                            <span class="font-medium text-amber-950">Ägare (familjemedlem) * <span class="font-normal text-amber-800">— kontot blir privat tills fullmakt ges</span></span>
                            ${!memberPensionOnly && familyMembers.length > 0 ? `
                              <select data-ug-owner="${esc(acctKey)}" ${readOnly ? 'disabled' : ''} class="rounded border border-amber-300 bg-white px-2 py-1 text-xs">
                                ${familyMembers.map((m) => {
                                  const uid = Number(m.user_id || m.id);
                                  const sel = Number(dec.owner_user_id || selfId) === uid;
                                  return `<option value="${uid}" ${sel ? 'selected' : ''}>${esc(m.display_name || m.email)}${uid === selfId ? ' (jag)' : ''}</option>`;
                                }).join('')}
                              </select>
                            ` : `<span class="font-semibold text-amber-900">${esc(window.MinEkonomiApp.getUser()?.display_name || 'Jag')}</span>`}
                          </div>
                        ` : ''}
                      </div>
                    ` : `
                      <input type="text" data-ug-reason="${esc(acctKey)}" value="${esc(dec.reason || 'Privat pension')}" placeholder="Orsak (valfri)" ${readOnly ? 'disabled' : ''} class="w-full rounded border border-slate-300 bg-white px-2.5 py-1.5 text-xs">
                    `}
                  </div>
                `;
              }).join('')}
            </div>
          `}

          <div class="flex items-center justify-between border-t border-slate-100 pt-3">
            <button type="button" id="ugate-cancel-btn" class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50">
              Avbryt &amp; radera staging
            </button>
            <div class="flex gap-2">
              ${isStepA ? `
                <button type="button" id="ugate-next-btn" class="rounded-lg bg-teal-700 px-4 py-2 text-xs font-semibold text-white hover:bg-teal-800">
                  ${hasTypeStep ? `Nästa: Transaktionstyper (${unknownTypes.length}) →` : 'Nästa: Konton &amp; källa →'}
                </button>
              ` : isStepT ? `
                <button type="button" id="ugate-next-to-b-btn" class="rounded-lg bg-teal-700 px-4 py-2 text-xs font-semibold text-white hover:bg-teal-800">
                  Nästa: Konton &amp; källa →
                </button>
              ` : (!readOnly ? `
                <button type="button" id="ugate-confirm-btn" class="rounded-lg bg-teal-700 px-5 py-2 text-xs font-semibold text-white hover:bg-teal-800">
                  Bekräfta &amp; importera
                </button>
              ` : '')}
            </div>
          </div>
        </div>
      </div>
    `;
  }

  function renderColumnMappingPanel() {
    const insp = state.inspection;
    const headers = insp.headers || [];
    const fields = [
      { key: 'booking_date', label: 'Bokföringsdag *' },
      { key: 'description', label: 'Beskrivning *' },
      { key: 'amount_sek', label: 'Belopp *' },
      { key: 'running_balance_sek', label: 'Saldo (valfri)' },
    ];

    return `
      <div class="rounded-xl border border-teal-200 bg-teal-50/40 p-4 space-y-3">
        <div class="text-xs font-semibold text-teal-900">Kolumnmappning (sparas för profilen ${esc(state.sourceProfile)})</div>
        <div class="grid grid-cols-2 gap-2.5">
          ${fields.map((f) => `
            <div>
              <label class="block text-[11px] font-medium text-slate-600">${esc(f.label)}</label>
              <select data-map-field="${f.key}" class="mt-1 w-full rounded-md border border-slate-300 bg-white px-2.5 py-1.5 text-xs">
                <option value="">— Välj kolumn —</option>
                ${headers.map((h) => `
                  <option value="${esc(h)}" ${state.columnMapping[f.key] === h ? 'selected' : ''}>${esc(h)}</option>
                `).join('')}
              </select>
            </div>
          `).join('')}
        </div>

        ${(insp.sample_rows || []).length > 0 ? `
          <div class="overflow-x-auto rounded-lg border border-slate-200 bg-white">
            <table class="min-w-full text-[11px] divide-y divide-slate-200">
              <thead class="bg-slate-50">
                <tr>${headers.map((h) => `<th class="px-2 py-1.5 text-left font-medium text-slate-600">${esc(h)}</th>`).join('')}</tr>
              </thead>
              <tbody class="divide-y divide-slate-100">
                ${insp.sample_rows.map((r) => `
                  <tr>${r.map((cell) => `<td class="px-2 py-1 text-slate-700 whitespace-nowrap">${esc(cell)}</td>`).join('')}</tr>
                `).join('')}
              </tbody>
            </table>
          </div>
        ` : ''}
      </div>
    `;
  }

  function renderReceiptCard(r) {
    const pip = r.pipeline || {};
    const cat = pip.categorized || {};
    return `
      <div class="rounded-xl border border-emerald-200 bg-white p-6 space-y-4">
        <div class="flex items-center justify-between">
          <h3 class="text-sm font-semibold text-emerald-900">✓ Importkvitto (Batch #${r.batch_id})</h3>
          <span class="rounded-full bg-emerald-50 px-2.5 py-0.5 text-[11px] font-semibold text-emerald-700">Källfil raderad</span>
        </div>

        <div class="text-xs text-slate-600">
          Konto: <strong class="text-slate-900">${esc(r.account_display_name)}</strong>
          ${r.account_number_masked ? `<span class="tabular-nums text-slate-400">(${esc(r.account_number_masked)})</span>` : ''}
        </div>

        <div class="grid grid-cols-2 gap-2.5 text-center">
          <div class="rounded-lg bg-emerald-50 p-3">
            <div class="text-lg font-bold tabular-nums text-emerald-800">${r.inserted_new}</div>
            <div class="text-[11px] text-emerald-700">Nya transaktioner</div>
          </div>
          <div class="rounded-lg bg-slate-50 p-3">
            <div class="text-lg font-bold tabular-nums text-slate-700">${r.skipped_duplicates}</div>
            <div class="text-[11px] text-slate-500">Överhoppade dubbletter</div>
          </div>
          <div class="rounded-lg bg-amber-50 p-3">
            <div class="text-lg font-bold tabular-nums text-amber-800">${r.quarantined_rows}</div>
            <div class="text-[11px] text-amber-700">Karantänrader</div>
          </div>
          <div class="rounded-lg bg-indigo-50 p-3">
            <div class="text-lg font-bold tabular-nums text-indigo-800">${(cat.static_matched || 0) + (cat.context_matched || 0) + (cat.ai_auto || 0)}</div>
            <div class="text-[11px] text-indigo-700">Auto-kategoriserade</div>
          </div>
        </div>

        <div class="flex gap-2 pt-1">
          <a href="/transactions" data-spa-link class="flex-1 rounded-lg bg-teal-700 px-3 py-2 text-center text-xs font-semibold text-white hover:bg-teal-800">
            Öppna Transaktioner →
          </a>
          ${r.quarantined_rows > 0 ? `
            <button type="button" data-import-tab="quarantine" class="rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-xs font-semibold text-amber-800 hover:bg-amber-100">
              Granska karantän
            </button>
          ` : ''}
        </div>
      </div>
    `;
  }

  function renderAvanzaTab() {
    const pendingGateBatches = state.avanzaBatches.filter((b) => b.status === 'AWAITING_ACCOUNT_GATE');

    return `
      <div class="space-y-5">
        ${pendingGateBatches.length > 0 ? `
          <div class="rounded-xl border border-amber-300 bg-amber-50 p-4 flex flex-wrap items-center justify-between gap-3">
            <div class="text-xs text-amber-950">
              <strong>Pausad Avanza-import väntar på Account Gate:</strong>
              ${pendingGateBatches.map((b) => `${esc(b.original_filename)} (${(b.unknown_accounts || []).length} okända konton)`).join(', ')}
            </div>
            ${state.canResolveGate ? `
              <button type="button" data-open-pending-gate="${pendingGateBatches[0].id}"
                class="rounded-lg bg-amber-700 px-3.5 py-1.5 text-xs font-semibold text-white hover:bg-amber-800">
                Öppna kontofilter
              </button>
            ` : '<span class="text-xs text-amber-800">Endast FAMILY_ADMIN kan godkänna nya konton.</span>'}
          </div>
        ` : ''}

        <div class="grid grid-cols-12 gap-5">
          <div class="col-span-7 space-y-4 rounded-xl border border-slate-200 bg-white p-6">
            <div>
              <h2 class="text-base font-semibold text-slate-900">Importera Avanza CSV (Med Pensionsfilter)</h2>
              <p class="mt-1 text-xs text-slate-500">
                Ladda upp <code>transaktioner.csv</code> eller <code>positioner.csv</code>. Samtliga kontonummer kontrolleras via <strong>Avanza Pre-Import Account Gate</strong> innan någon data lagras.
              </p>
            </div>

            <div class="grid grid-cols-2 gap-3">
              <div>
                <label class="block text-xs font-medium text-slate-600">Avanza-filtyp</label>
                <select id="avanza-type-select" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 focus:border-teal-600 focus:outline-none">
                  <option value="AUTO" ${state.avanzaType === 'AUTO' ? 'selected' : ''}>Automatisk detektering</option>
                  <option value="AVANZA_TRANSACTIONS" ${state.avanzaType === 'AVANZA_TRANSACTIONS' ? 'selected' : ''}>Transaktioner (transaktioner.csv)</option>
                  <option value="AVANZA_POSITIONS" ${state.avanzaType === 'AVANZA_POSITIONS' ? 'selected' : ''}>Positioner (positioner.csv)</option>
                </select>
              </div>
              <div>
                <label class="block text-xs font-medium text-slate-600">Snapshot-datum (för positioner.csv)</label>
                <input type="date" id="avanza-snapshot-date" value="${esc(state.avanzaSnapshotDate)}"
                  class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm tabular-nums text-slate-900 focus:border-teal-600 focus:outline-none">
              </div>
            </div>

            <div id="avanza-dropzone"
              class="flex flex-col items-center justify-center rounded-xl border-2 border-dashed border-slate-300 bg-slate-50/70 px-6 py-8 text-center transition-colors hover:border-teal-500 hover:bg-teal-50/30 cursor-pointer">
              <svg class="h-8 w-8 text-slate-400" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M13 7h8m0 0v8m0-8l-8 8-4-4-6 6" />
              </svg>
              <p class="mt-2 text-sm font-medium text-slate-800">
                ${state.avanzaFile ? `Vald Avanza-fil: ${esc(state.avanzaFile.name)}` : 'Släpp Avanza CSV här eller klicka för att välja'}
              </p>
              <p class="mt-1 text-xs text-slate-500">Accepterar .csv / .txt (UTF-8 eller ISO-8859-1)</p>
              <input type="file" id="avanza-file-input" accept=".csv,.txt" class="hidden">
            </div>

            <div class="flex items-center justify-end gap-2 pt-2">
              <button type="button" id="start-avanza-import-btn" ${!state.avanzaFile || state.avanzaUploading ? 'disabled' : ''}
                class="rounded-lg bg-teal-700 px-5 py-2.5 text-sm font-semibold text-white hover:bg-teal-800 disabled:opacity-40 disabled:cursor-not-allowed">
                ${state.avanzaUploading ? 'Skannar & importerar…' : 'Skanna & importera Avanza-fil'}
              </button>
            </div>
          </div>

          <div class="col-span-5 space-y-4">
            ${state.lastAvanzaReceipt ? renderAvanzaReceiptCard(state.lastAvanzaReceipt) : `
              <div class="rounded-xl border border-slate-200 bg-white p-6 space-y-2.5">
                <h3 class="text-sm font-semibold text-slate-900">Så skyddas privata pensionskonton</h3>
                <ul class="space-y-2 text-xs text-slate-600 list-disc pl-4">
                  <li><strong>Pre-Import Account Gate:</strong> Kontonummer hashas i minnet (Blind Index) före all databaslagring.</li>
                  <li><strong>0 rader från ignorerade konton:</strong> Privata pensionskonton hoppas över helt i minnet — inget sparas i <code>raw_row_json</code>.</li>
                  <li><strong>20-beteendens GAV-motor:</strong> Hanterar köp, sälj, utdelning, källskatt och splits med ISIN-byte (<code>Parent_Asset_ID</code>) deterministiskt i <code>bcmath</code>.</li>
                  <li><strong>FX = 1.0-karantän:</strong> Preliminära utlandsaffärer där växelkurs saknas eller är 1,0 läggs i karantän så GAV aldrig förvrängs.</li>
                </ul>
              </div>
            `}

            <div class="rounded-xl border border-slate-200 bg-white p-5">
              <div class="flex items-center justify-between mb-2">
                <h3 class="text-sm font-semibold text-slate-900">Ignorerade pensionskonton (${state.ignoredAccounts.length})</h3>
                <span class="text-[11px] text-slate-400">Enbart maskat suffix lagras</span>
              </div>
              ${state.ignoredAccounts.length === 0 ? `
                <p class="text-xs text-slate-400">Inga ignorerade konton registrerade ännu.</p>
              ` : `
                <div class="divide-y divide-slate-100">
                  ${state.ignoredAccounts.map((ign) => `
                    <div class="flex items-center justify-between py-2 text-xs">
                      <div>
                        <span class="font-semibold text-slate-800 tabular-nums">${esc(ign.label_masked)}</span>
                        <span class="ml-1.5 text-slate-500">${esc(ign.reason || 'Ignorerat konto')}</span>
                      </div>
                      ${state.canResolveGate ? `
                        <button type="button" data-delete-ignored="${ign.id}" class="text-rose-600 hover:text-rose-800 font-medium">Ta bort</button>
                      ` : ''}
                    </div>
                  `).join('')}
                </div>
              `}
            </div>
          </div>
        </div>
      </div>
    `;
  }

  function renderAvanzaReceiptCard(r) {
    return `
      <div class="rounded-xl border border-emerald-200 bg-white p-6 space-y-4">
        <div class="flex items-center justify-between">
          <h3 class="text-sm font-semibold text-emerald-900">✓ Avanza-import klar (Batch #${r.batch_id})</h3>
          <span class="rounded-full bg-emerald-50 px-2.5 py-0.5 text-[11px] font-semibold text-emerald-700">Källfil raderad</span>
        </div>
        <div class="grid grid-cols-2 gap-2.5 text-center">
          <div class="rounded-lg bg-emerald-50 p-3">
            <div class="text-lg font-bold tabular-nums text-emerald-800">${r.inserted_new || 0}</div>
            <div class="text-[11px] text-emerald-700">Nya rader</div>
          </div>
          <div class="rounded-lg bg-slate-50 p-3">
            <div class="text-lg font-bold tabular-nums text-slate-700">${r.skipped_duplicates || 0}</div>
            <div class="text-[11px] text-slate-500">Dubbletter</div>
          </div>
          <div class="rounded-lg bg-slate-100 p-3">
            <div class="text-lg font-bold tabular-nums text-slate-800">${r.skipped_ignored_accounts || 0}</div>
            <div class="text-[11px] text-slate-600">Ignorerade pensionsrader</div>
          </div>
          <div class="rounded-lg bg-amber-50 p-3">
            <div class="text-lg font-bold tabular-nums text-amber-800">${r.quarantined_rows || 0}</div>
            <div class="text-[11px] text-amber-700">Karantän (FX=1.0)</div>
          </div>
        </div>
        <a href="/investments" data-spa-link class="block w-full rounded-lg bg-teal-700 px-3 py-2 text-center text-xs font-semibold text-white hover:bg-teal-800">
          Öppna Investeringsportfölj →
        </a>
      </div>
    `;
  }

  function renderAvanzaGateModal() {
    const g = state.gateModal;
    if (!g) return '';
    const unknowns = g.unknown_accounts || [];
    const invAccounts = state.investmentAccounts || [];

    return `
      <div class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4">
        <div class="w-full max-w-3xl rounded-xl border border-slate-200 bg-white p-6 shadow-xl space-y-4">
          <div class="flex items-start justify-between gap-3">
            <div>
              <h3 class="text-base font-semibold text-slate-900">Avanza Pre-Import Account Gate</h3>
              <p class="mt-1 text-xs text-slate-500">
                Filen <strong>${esc(g.filename)}</strong> innehåller ${unknowns.length} okända konton eller kontonamn. Koppla till ett befintligt Avanza-konto, skapa ett nytt familjekonto eller ignorera permanent (t.ex. privat pension).
              </p>
            </div>
            <button type="button" id="gate-cancel-x" class="rounded p-1 text-slate-400 hover:bg-slate-100">✕</button>
          </div>

          <div class="space-y-3 max-h-96 overflow-y-auto pr-1">
            ${unknowns.map((u) => {
              const bidx = u.account_number_bidx;
              const dec = g.decisions[bidx] || { action: 'IGNORE_PERMANENT', display_name: '', reason: 'Privat pension', target_account_id: '' };
              const action = dec.action || 'IGNORE_PERMANENT';
              const isLink = action === 'LINK_EXISTING_ACCOUNT';
              const isAdd = action === 'ADD_FAMILY_ACCOUNT';
              const isIgn = action === 'IGNORE_PERMANENT';
              const hasInvAccounts = invAccounts.length > 0;
              return `
                <div class="rounded-xl border border-slate-200 bg-slate-50/70 p-4 space-y-3">
                  <div class="flex items-center justify-between flex-wrap gap-2">
                    <div>
                      <span class="text-sm font-bold text-slate-900 tabular-nums">Avanza-konto ${esc(u.label_masked)}</span>
                      ${u.is_numeric === false ? '<span class="ml-1.5 rounded bg-indigo-50 px-1.5 py-0.5 text-[10px] font-medium text-indigo-700 border border-indigo-200">Kontonamn i CSV</span>' : ''}
                      <span class="ml-2 rounded-full bg-slate-200 px-2 py-0.5 text-[11px] font-medium text-slate-700 tabular-nums">${u.row_count} rader i filen</span>
                    </div>
                  </div>

                  <div class="grid grid-cols-1 sm:grid-cols-3 gap-2.5">
                    <label class="flex items-start gap-2 rounded-lg border p-3 ${hasInvAccounts ? 'cursor-pointer' : 'opacity-50 cursor-not-allowed'} ${isLink ? 'border-indigo-600 bg-indigo-50/60' : 'border-slate-200 bg-white'}">
                      <input type="radio" name="gate_action_${esc(bidx)}" data-gate-action="${esc(bidx)}" value="LINK_EXISTING_ACCOUNT" ${isLink ? 'checked' : ''} ${!hasInvAccounts ? 'disabled' : ''} class="mt-0.5 text-indigo-700">
                      <span class="text-xs">
                        <strong class="block text-slate-900">Koppla till befintligt</strong>
                        <span class="text-slate-500">Matcha alias mot upplagt konto</span>
                      </span>
                    </label>
                    <label class="flex items-start gap-2 rounded-lg border p-3 cursor-pointer ${isAdd ? 'border-teal-600 bg-teal-50/60' : 'border-slate-200 bg-white'}">
                      <input type="radio" name="gate_action_${esc(bidx)}" data-gate-action="${esc(bidx)}" value="ADD_FAMILY_ACCOUNT" ${isAdd ? 'checked' : ''} class="mt-0.5 text-teal-700">
                      <span class="text-xs">
                        <strong class="block text-slate-900">Skapa nytt familjekonto</strong>
                        <span class="text-slate-500">Krypteras &amp; inkluderas i portföljen</span>
                      </span>
                    </label>
                    <label class="flex items-start gap-2 rounded-lg border p-3 cursor-pointer ${isIgn ? 'border-rose-400 bg-rose-50/60' : 'border-slate-200 bg-white'}">
                      <input type="radio" name="gate_action_${esc(bidx)}" data-gate-action="${esc(bidx)}" value="IGNORE_PERMANENT" ${isIgn ? 'checked' : ''} class="mt-0.5 text-rose-600">
                      <span class="text-xs">
                        <strong class="block text-slate-900">Ignorera permanent</strong>
                        <span class="text-slate-500">T.ex. privat pension (0 rader sparas)</span>
                      </span>
                    </label>
                  </div>

                  ${isLink ? `
                    <div>
                      <label class="block text-[11px] font-medium text-slate-600">Befintligt Avanza-/investeringskonto *</label>
                      <select data-gate-target="${esc(bidx)}" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-sm">
                        <option value="">Välj befintligt konto…</option>
                        ${invAccounts.map((a) => `
                          <option value="${a.id}" ${String(dec.target_account_id) === String(a.id) ? 'selected' : ''}>
                            ${esc(a.display_name)}${a.account_number_masked ? ` (${esc(a.account_number_masked)})` : ''}
                          </option>
                        `).join('')}
                      </select>
                    </div>
                  ` : isAdd ? `
                    <div>
                      <label class="block text-[11px] font-medium text-slate-600">Visningsnamn för kontot *</label>
                      <input type="text" data-gate-name="${esc(bidx)}" value="${esc(dec.display_name || '')}" placeholder="T.ex. Avanza ISK Gemensam"
                        class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-sm">
                    </div>
                  ` : `
                    <div>
                      <label class="block text-[11px] font-medium text-slate-600">Orsak (valfri)</label>
                      <input type="text" data-gate-reason="${esc(bidx)}" value="${esc(dec.reason || 'Privat pension')}" placeholder="T.ex. Privat tjänstepension"
                        class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-sm">
                    </div>
                  `}
                </div>
              `;
            }).join('')}
          </div>

          <div class="flex justify-end gap-2 border-t border-slate-100 pt-3">
            <button type="button" id="gate-cancel-btn" class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50">
              Avbryt &amp; radera fil
            </button>
            <button type="button" id="gate-confirm-btn" class="rounded-lg bg-teal-700 px-5 py-2 text-xs font-semibold text-white hover:bg-teal-800">
              Bekräfta &amp; slutför import
            </button>
          </div>
        </div>
      </div>
    `;
  }

  function renderQuarantineTab() {
    if (state.quarantineRows.length === 0) {
      return `
        <div class="rounded-xl border border-slate-200 bg-white p-12 text-center">
          <p class="text-sm font-medium text-slate-700">Karantänen är tom.</p>
          <p class="mt-1 text-xs text-slate-500">Alla importerade rader uppfyllde formatkraven.</p>
        </div>
      `;
    }

    return `
      <div class="space-y-3">
        ${state.quarantineRows.map((q) => {
          const p = q.parsed || {};
          return `
            <div class="rounded-xl border border-amber-200 bg-white p-4 space-y-3">
              <div class="flex items-center justify-between">
                <div class="text-xs font-semibold text-slate-800">
                  Batch #${q.import_batch_id} (${esc(q.original_filename)}) · Rad ${q.row_index}
                </div>
                <span class="rounded-full bg-amber-50 border border-amber-200 px-2.5 py-0.5 text-[11px] font-medium text-amber-800">
                  ${esc(q.error_message || 'Formatavvikelse')}
                </span>
              </div>

              <div class="grid grid-cols-12 gap-2.5 items-end">
                <div class="col-span-2">
                  <label class="block text-[11px] font-medium text-slate-500">Datum (ÅÅÅÅ-MM-DD)</label>
                  <input type="text" data-q-date="${q.id}" value="${esc(p.booking_date || '')}" placeholder="2026-12-04"
                    class="mt-1 w-full rounded-md border border-slate-300 px-2.5 py-1.5 text-xs tabular-nums">
                </div>
                <div class="col-span-4">
                  <label class="block text-[11px] font-medium text-slate-500">Beskrivning</label>
                  <input type="text" data-q-desc="${q.id}" value="${esc(p.description_clean || '')}"
                    class="mt-1 w-full rounded-md border border-slate-300 px-2.5 py-1.5 text-xs">
                </div>
                <div class="col-span-2">
                  <label class="block text-[11px] font-medium text-slate-500">Belopp (SEK)</label>
                  <input type="text" data-q-amt="${q.id}" value="${esc(p.amount_sek || '')}" placeholder="-100,00"
                    class="mt-1 w-full rounded-md border border-slate-300 px-2.5 py-1.5 text-right text-xs tabular-nums">
                </div>
                <div class="col-span-4 flex justify-end gap-2">
                  <button type="button" data-q-discard="${q.id}"
                    class="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50">
                    Avfärda
                  </button>
                  ${q.row_type !== 'INVESTMENT_TX' ? `
                    <button type="button" data-q-import="${q.id}"
                      class="rounded-lg bg-teal-700 px-3 py-1.5 text-xs font-semibold text-white hover:bg-teal-800">
                      Importera rad
                    </button>
                  ` : '<span class="self-center text-[11px] text-amber-800">Uppdatera CSV när FX fastställts</span>'}
                </div>
              </div>
            </div>
          `;
        }).join('')}
      </div>
    `;
  }

  function renderHistoryTab() {
    const combined = [...state.batches, ...state.avanzaBatches].sort((a, b) =>
      String(b.created_at || '').localeCompare(String(a.created_at || ''))
    );

    if (combined.length === 0) {
      return `
        <div class="rounded-xl border border-slate-200 bg-white p-12 text-center">
          <p class="text-sm font-medium text-slate-700">Ingen transaktionsimport har körts ännu.</p>
        </div>
      `;
    }

    return `
      <div class="overflow-hidden rounded-xl border border-slate-200 bg-white">
        <table class="min-w-full divide-y divide-slate-200 text-sm">
          <thead class="bg-slate-50 text-xs font-medium uppercase tracking-wider text-slate-500">
            <tr>
              <th class="px-4 py-3 text-left">Batch</th>
              <th class="px-4 py-3 text-left">Fil &amp; Format</th>
              <th class="px-4 py-3 text-left">Konto</th>
              <th class="px-4 py-3 text-right">Nya</th>
              <th class="px-4 py-3 text-right">Dubbletter</th>
              <th class="px-4 py-3 text-right">Ignorerade</th>
              <th class="px-4 py-3 text-right">Karantän</th>
              <th class="px-4 py-3 text-left">Status</th>
              <th class="px-4 py-3 text-right">Åtgärd</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            ${combined.map((b) => {
              const isAvanza = b.source_type === 'AVANZA_TRANSACTIONS' || b.source_type === 'AVANZA_POSITIONS';
              return `
              <tr class="hover:bg-slate-50/70">
                <td class="px-4 py-3 text-xs tabular-nums text-slate-600">
                  #${b.id}<div class="text-[11px] text-slate-400">${esc(b.created_at)}</div>
                </td>
                <td class="px-4 py-3">
                  <div class="text-xs font-semibold text-slate-900">${esc(b.original_filename)}</div>
                  <div class="text-[11px] text-slate-500">${esc(b.source_type)}</div>
                </td>
                <td class="px-4 py-3 text-xs text-slate-700">
                  ${isAvanza ? '<span class="text-teal-700 font-medium">Flera Avanza-konton</span>' : esc(b.account_display_name || '—')}
                  ${b.account_number_masked ? `<span class="text-slate-400 tabular-nums">(${esc(b.account_number_masked)})</span>` : ''}
                </td>
                <td class="px-4 py-3 text-right text-xs font-semibold tabular-nums text-emerald-700">${b.inserted_new}</td>
                <td class="px-4 py-3 text-right text-xs tabular-nums text-slate-500">${b.skipped_duplicates}</td>
                <td class="px-4 py-3 text-right text-xs tabular-nums text-slate-500">${b.skipped_ignored_accounts || 0}</td>
                <td class="px-4 py-3 text-right text-xs tabular-nums ${b.quarantined_rows > 0 ? 'font-semibold text-amber-700' : 'text-slate-400'}">${b.quarantined_rows}</td>
                <td class="px-4 py-3">
                  ${b.status === 'COMMITTED'
                    ? '<span class="rounded-full bg-emerald-50 px-2 py-0.5 text-[11px] font-semibold text-emerald-700">COMMITTED</span>'
                    : b.status === 'ROLLED_BACK'
                      ? '<span class="rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-semibold text-slate-600">ROLLED_BACK</span>'
                      : b.status === 'AWAITING_ACCOUNT_GATE'
                        ? '<span class="rounded-full bg-amber-50 px-2 py-0.5 text-[11px] font-semibold text-amber-800">AWAITING_ACCOUNT_GATE</span>'
                        : `<span class="rounded-full bg-rose-50 px-2 py-0.5 text-[11px] font-semibold text-rose-700">${esc(b.status)}</span>`
                  }
                </td>
                <td class="px-4 py-3 text-right">
                  ${state.canRollback && b.status === 'COMMITTED' ? `
                    <button type="button" data-rollback-batch="${b.id}"
                      class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-1.5 text-xs font-semibold text-rose-700 hover:bg-rose-100">
                      Rulla tillbaka batch
                    </button>
                  ` : (isAvanza && b.status === 'AWAITING_ACCOUNT_GATE' && state.canResolveGate ? `
                    <button type="button" data-open-pending-gate="${b.id}"
                      class="rounded-lg border border-amber-300 bg-amber-50 px-3 py-1.5 text-xs font-semibold text-amber-800 hover:bg-amber-100">
                      Välj konton
                    </button>
                  ` : '—')}
                </td>
              </tr>
            `;
            }).join('')}
          </tbody>
        </table>
      </div>
    `;
  }

  function renderRollbackModal() {
    const b = state.rollbackModalBatch;
    if (!b) return '';
    const isAvanza = b.source_type === 'AVANZA_TRANSACTIONS' || b.source_type === 'AVANZA_POSITIONS' || b.source_type === 'AVANZA_CSV';
    const isBal = b.source_type === 'ACCOUNT_BALANCES';
    const isPensionSnap = b.source_type === 'PENSION_SNAPSHOT';
    return `
      <div class="fixed inset-0 z-40 flex items-center justify-center bg-slate-900/40 p-4">
        <div class="w-full max-w-md rounded-xl border border-rose-200 bg-white p-6 shadow-xl">
          <h3 class="text-base font-semibold text-rose-900">Bekräfta rollback av Batch #${b.id}</h3>
          <p class="mt-2 text-xs leading-relaxed text-slate-600">
            ${isPensionSnap
              ? `Detta raderar samtliga pensionssnapshots (både <strong>account_balance_snapshots</strong> och <strong>position_snapshots</strong>) som skapades från filen <strong>${esc(b.original_filename)}</strong>. Dina manuella uttagsplaner påverkas inte.`
              : isBal
              ? `Detta raderar samtliga <strong>${b.inserted_new}</strong> importerade saldosnapshots från filen <strong>${esc(b.original_filename)}</strong>.`
              : isAvanza
                ? `Detta raderar samtliga <strong>${b.inserted_new}</strong> importerade Avanza-rader (investeringstransaktioner, positionssnapshots och ev. karantänposter) från filen <strong>${esc(b.original_filename)}</strong> samt räknar om portfölj- och kontovärden.`
                : `Detta raderar samtliga <strong>${b.inserted_new}</strong> transaktioner, eventuella splittar, AI-förslag och transfer-länkar från filen <strong>${esc(b.original_filename)}</strong>.`
            }${Number(b.quarantined_rows || 0) > 0 ? ` Samtliga <strong>${Number(b.quarantined_rows)}</strong> karantänrader i batchen raderas också.` : ''} Åtgärden sker i en databastransaktion och kan inte ångras.
          </p>
          <div class="mt-5 flex justify-end gap-2">
            <button type="button" id="cancel-rollback-btn" class="rounded-lg border border-slate-300 bg-white px-3.5 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50">Avbryt</button>
            <button type="button" id="confirm-rollback-btn" class="rounded-lg bg-rose-600 px-4 py-2 text-xs font-semibold text-white hover:bg-rose-700">Rulla tillbaka batch</button>
          </div>
        </div>
      </div>
    `;
  }

  function bindEvents() {
    const c = state.container;
    if (!c) return;

    c.querySelectorAll('[data-import-tab]').forEach((btn) => {
      btn.addEventListener('click', () => {
        state.activeTab = btn.getAttribute('data-import-tab') || 'upload';
        render();
      });
    });

    document.getElementById('import-mode-select')?.addEventListener('change', (e) => {
      state.importerMode = e.target.value;
      state.inspection = null;
      render();
    });

    document.getElementById('import-account-select')?.addEventListener('change', (e) => {
      state.selectedAccountId = e.target.value;
    });

    document.getElementById('import-profile-select')?.addEventListener('change', (e) => {
      state.sourceProfile = e.target.value;
    });

    document.getElementById('import-invert-cb')?.addEventListener('change', (e) => {
      state.invertAmounts = e.target.checked;
    });

    const dropzone = document.getElementById('bank-dropzone');
    const fileInput = document.getElementById('bank-file-input');

    dropzone?.addEventListener('click', () => fileInput?.click());
    dropzone?.addEventListener('dragover', (e) => {
      e.preventDefault();
      dropzone.classList.add('border-teal-600', 'bg-teal-50/50');
    });
    dropzone?.addEventListener('dragleave', () => {
      dropzone.classList.remove('border-teal-600', 'bg-teal-50/50');
    });
    dropzone?.addEventListener('drop', (e) => {
      e.preventDefault();
      dropzone.classList.remove('border-teal-600', 'bg-teal-50/50');
      const file = e.dataTransfer?.files?.[0];
      if (file) {
        state.selectedFile = file;
        state.inspection = null;
        render();
      }
    });

    fileInput?.addEventListener('change', (e) => {
      const file = e.target.files?.[0];
      if (file) {
        state.selectedFile = file;
        state.inspection = null;
        render();
      }
    });

    document.getElementById('inspect-columns-btn')?.addEventListener('click', async () => {
      if (!state.selectedFile) return;
      const fd = new FormData();
      fd.append('file', state.selectedFile);
      fd.append('action', 'inspect');
      fd.append('source_profile', state.sourceProfile);
      try {
        const res = await window.MinEkonomiApp.apiUpload('/api/import/bank.php', fd);
        state.inspection = res.data;
        const sugg = res.data?.suggested_mapping || {};
        state.columnMapping = {
          booking_date: sugg.booking_date || '',
          description: sugg.description || '',
          amount_sek: sugg.amount_sek || '',
          running_balance_sek: sugg.running_balance_sek || '',
        };
        render();
      } catch (err) {
        window.MinEkonomiApp.toast(err.message || 'Kunde inte läsa kolumner.', 'error');
      }
    });

    c.querySelectorAll('[data-map-field]').forEach((sel) => {
      sel.addEventListener('change', () => {
        const f = sel.getAttribute('data-map-field');
        if (f) state.columnMapping[f] = sel.value;
      });
    });

    document.getElementById('start-bank-import-btn')?.addEventListener('click', async () => {
      if (!state.selectedFile) return;
      state.uploading = true;
      render();

      const fd = new FormData();
      fd.append('file', state.selectedFile);
      fd.append('importer_mode', state.importerMode);
      if (state.selectedAccountId) {
        fd.append('account_id', state.selectedAccountId);
      }
      if (state.importerMode === 'GENERIC_CSV') {
        fd.append('source_profile', state.sourceProfile);
        fd.append('invert_amounts', state.invertAmounts ? '1' : '0');
        fd.append('column_mapping', JSON.stringify(state.columnMapping));
      }

      try {
        const res = await window.MinEkonomiApp.apiUpload('/api/import/bank.php', fd);
        state.lastReceipt = res.data;
        state.selectedFile = null;
        state.inspection = null;
        window.MinEkonomiApp.toast(`Import klar: ${res.data.inserted_new} nya transaktioner.`, 'success');
        await loadAll();
      } catch (err) {
        state.uploading = false;
        window.MinEkonomiApp.toast(err.message || 'Bankimporten misslyckades.', 'error');
        render();
      } finally {
        state.uploading = false;
      }
    });

    c.querySelectorAll('[data-q-import]').forEach((btn) => {
      btn.addEventListener('click', async () => {
        const id = Number(btn.getAttribute('data-q-import'));
        const bdate = c.querySelector(`[data-q-date="${id}"]`)?.value || '';
        const desc = c.querySelector(`[data-q-desc="${id}"]`)?.value || '';
        const amt = c.querySelector(`[data-q-amt="${id}"]`)?.value || '';
        try {
          await window.MinEkonomiApp.apiFetch('/api/import/quarantine.php', {
            method: 'POST',
            body: { staging_id: id, action: 'IMPORT', booking_date: bdate, description_clean: desc, amount_sek: amt },
          });
          window.MinEkonomiApp.toast('Karantänrad importerad.', 'success');
          loadAll();
        } catch (err) {
          window.MinEkonomiApp.toast(err.message || 'Kunde inte importera karantänrad.', 'error');
        }
      });
    });

    c.querySelectorAll('[data-q-discard]').forEach((btn) => {
      btn.addEventListener('click', async () => {
        const id = Number(btn.getAttribute('data-q-discard'));
        try {
          await window.MinEkonomiApp.apiFetch('/api/import/quarantine.php', {
            method: 'POST',
            body: { staging_id: id, action: 'DISCARD' },
          });
          window.MinEkonomiApp.toast('Karantänrad avfärdad.', 'info');
          loadAll();
        } catch (err) {
          window.MinEkonomiApp.toast(err.message || 'Kunde inte avfärda.', 'error');
        }
      });
    });

    c.querySelectorAll('[data-rollback-batch]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const bid = Number(btn.getAttribute('data-rollback-batch'));
        state.rollbackModalBatch = [...state.batches, ...state.avanzaBatches].find((b) => Number(b.id) === bid) || null;
        render();
      });
    });

    document.getElementById('cancel-rollback-btn')?.addEventListener('click', () => {
      state.rollbackModalBatch = null;
      render();
    });

    document.getElementById('confirm-rollback-btn')?.addEventListener('click', async () => {
      const b = state.rollbackModalBatch;
      if (!b) return;
      try {
        const res = await window.MinEkonomiApp.apiFetch('/api/import/rollback.php', {
          method: 'POST',
          body: { import_batch_id: b.id },
        });
        state.rollbackModalBatch = null;
        const delTx = Number(res.data.deleted_transactions || 0);
        const delQ = Number(res.data.deleted_staging_rows || 0);
        const rbMsg = delQ > 0
          ? `Batch #${b.id} tillbakarullad (${delTx} transaktioner, ${delQ} karantänrader borttagna).`
          : `Batch #${b.id} tillbakarullad (${delTx} transaktioner borttagna).`;
        window.MinEkonomiApp.toast(rbMsg, 'success');
        loadAll();
      } catch (err) {
        window.MinEkonomiApp.toast(err.message || 'Rollback misslyckades.', 'error');
      }
    });

    // Avanza CSV-uppladdning & Pre-Import Account Gate
    document.getElementById('avanza-type-select')?.addEventListener('change', (e) => {
      state.avanzaType = e.target.value;
    });
    document.getElementById('avanza-snapshot-date')?.addEventListener('change', (e) => {
      state.avanzaSnapshotDate = e.target.value;
    });

    const avDrop = document.getElementById('avanza-dropzone');
    const avInp = document.getElementById('avanza-file-input');
    avDrop?.addEventListener('click', () => avInp?.click());
    avDrop?.addEventListener('dragover', (e) => {
      e.preventDefault();
      avDrop.classList.add('border-teal-600', 'bg-teal-50/50');
    });
    avDrop?.addEventListener('dragleave', () => {
      avDrop.classList.remove('border-teal-600', 'bg-teal-50/50');
    });
    avDrop?.addEventListener('drop', (e) => {
      e.preventDefault();
      avDrop.classList.remove('border-teal-600', 'bg-teal-50/50');
      const file = e.dataTransfer?.files?.[0];
      if (file) {
        state.avanzaFile = file;
        render();
      }
    });
    avInp?.addEventListener('change', (e) => {
      const file = e.target.files?.[0];
      if (file) {
        state.avanzaFile = file;
        render();
      }
    });

    document.getElementById('start-avanza-import-btn')?.addEventListener('click', async () => {
      if (!state.avanzaFile) return;
      state.avanzaUploading = true;
      render();

      const fd = new FormData();
      fd.append('file', state.avanzaFile);
      fd.append('avanza_type', state.avanzaType);
      fd.append('snapshot_date', state.avanzaSnapshotDate);

      try {
        const res = await window.MinEkonomiApp.apiUpload('/api/import/avanza.php', fd);
        const d = res.data || {};
        state.avanzaFile = null;
        if (d.status === 'AWAITING_ACCOUNT_GATE') {
          openGateModalFromPayload(d);
          window.MinEkonomiApp.toast('Okända Avanza-konton hittades — välj vilka som tillhör familjen.', 'info');
          await loadAll();
          return;
        }
        state.lastAvanzaReceipt = d;
        window.MinEkonomiApp.toast(`Avanza-import klar: ${d.inserted_new || 0} nya rader.`, 'success');
        await loadAll();
      } catch (err) {
        state.avanzaUploading = false;
        window.MinEkonomiApp.toast(err.message || 'Avanza-importen misslyckades.', 'error');
        render();
      } finally {
        state.avanzaUploading = false;
      }
    });

    c.querySelectorAll('[data-open-pending-gate]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const bid = Number(btn.getAttribute('data-open-pending-gate'));
        const batch = state.avanzaBatches.find((b) => Number(b.id) === bid);
        if (batch) {
          openGateModalFromPayload({
            batch_id: batch.id,
            source_type: batch.source_type,
            filename: batch.original_filename,
            unknown_accounts: batch.unknown_accounts || [],
          });
          render();
        }
      });
    });

    c.querySelectorAll('[data-delete-ignored]').forEach((btn) => {
      btn.addEventListener('click', async () => {
        const id = Number(btn.getAttribute('data-delete-ignored'));
        try {
          await window.MinEkonomiApp.apiFetch('/api/import/ignored-accounts.php', {
            method: 'DELETE',
            body: { id },
          });
          window.MinEkonomiApp.toast('Ignorerat konto togs bort.', 'success');
          loadAll();
        } catch (err) {
          window.MinEkonomiApp.toast(err.message || 'Kunde inte ta bort ignorerat konto.', 'error');
        }
      });
    });

    // Enhetlig drag-and-drop-import (Fas 1.4.5)
    const uDrop = document.getElementById('universal-dropzone');
    const uInp = document.getElementById('universal-file-input');
    uDrop?.addEventListener('click', () => uInp?.click());
    uDrop?.addEventListener('dragover', (e) => {
      e.preventDefault();
      uDrop.classList.add('border-teal-600', 'bg-teal-50/70');
    });
    uDrop?.addEventListener('dragleave', () => {
      uDrop.classList.remove('border-teal-600', 'bg-teal-50/70');
    });
    uDrop?.addEventListener('drop', (e) => {
      e.preventDefault();
      uDrop.classList.remove('border-teal-600', 'bg-teal-50/70');
      const file = e.dataTransfer?.files?.[0];
      if (file) {
        state.universalFile = file;
        render();
      }
    });
    uInp?.addEventListener('change', (e) => {
      const file = e.target.files?.[0];
      if (file) {
        state.universalFile = file;
        render();
      }
    });

    document.getElementById('universal-doc-profile-select')?.addEventListener('change', (e) => {
      state.selectedDocumentProfileId = e.target.value || '';
    });

    document.getElementById('start-universal-import-btn')?.addEventListener('click', async () => {
      if (!state.universalFile) return;
      state.universalUploading = true;
      render();
      const fd = new FormData();
      fd.append('file', state.universalFile);
      if (state.selectedDocumentProfileId) {
        fd.append('profile_id', state.selectedDocumentProfileId);
      }
      try {
        const res = await window.MinEkonomiApp.apiUpload('/api/import/universal.php', fd);
        const d = res.data || {};
        state.universalFile = null;
        if (d.status === 'NEEDS_CONFIRMATION') {
          openUniversalGateModal(d);
          window.MinEkonomiApp.toast('Filen pausades i Universal Pre-Import Gate för bekräftelse.', 'info');
          render();
          return;
        }
        state.lastUniversalReceipt = d;
        window.MinEkonomiApp.toast(`Import klar: ${d.inserted_new || 0} nya rader (0 AI-tokens).`, 'success');
        await loadAll();
      } catch (err) {
        window.MinEkonomiApp.toast(err.message || 'Importen misslyckades.', 'error');
        render();
      } finally {
        state.universalUploading = false;
      }
    });

    // Formatprofiler & kontoalias
    c.querySelectorAll('[data-view-template]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const id = Number(btn.getAttribute('data-view-template'));
        const prof = state.profiles.find((x) => Number(x.id) === id);
        if (prof) {
          state.templateRulesModal = prof;
          render();
        }
      });
    });
    document.getElementById('tpl-rules-close')?.addEventListener('click', () => {
      state.templateRulesModal = null;
      render();
    });
    document.getElementById('tpl-rules-close-btn')?.addEventListener('click', () => {
      state.templateRulesModal = null;
      render();
    });

    c.querySelectorAll('[data-delete-profile]').forEach((btn) => {
      btn.addEventListener('click', async () => {
        const id = Number(btn.getAttribute('data-delete-profile'));
        try {
          await window.MinEkonomiApp.apiFetch(`/api/import/profiles.php?type=profile&id=${id}`, { method: 'DELETE' });
          window.MinEkonomiApp.toast('Formatprofil raderad.', 'success');
          loadAll();
        } catch (err) {
          window.MinEkonomiApp.toast(err.message || 'Kunde inte radera formatprofil.', 'error');
        }
      });
    });
    c.querySelectorAll('[data-promote-profile]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const id = Number(btn.getAttribute('data-promote-profile'));
        const prof = state.profiles.find((x) => Number(x.id) === id);
        if (!prof) return;
        state.promoteProfileModal = {
          profile: prof,
          sourceName: prof.source_name || '',
          overwrite: Boolean(prof.has_global_match),
          conflictMsg: prof.has_global_match ? 'En global mall med samma formatfingeravtryck finns redan. Markera överskrivning för att uppdatera den.' : '',
          busy: false,
        };
        render();
      });
    });
    document.getElementById('imp-promote-close')?.addEventListener('click', () => {
      state.promoteProfileModal = null;
      render();
    });
    document.getElementById('imp-promote-cancel')?.addEventListener('click', () => {
      state.promoteProfileModal = null;
      render();
    });
    document.getElementById('imp-promote-submit')?.addEventListener('click', async () => {
      const m = state.promoteProfileModal;
      if (!m) return;
      const sourceName = (document.getElementById('imp-promote-name')?.value || '').trim();
      const overwrite = Boolean(document.getElementById('imp-promote-overwrite')?.checked);
      m.sourceName = sourceName;
      m.overwrite = overwrite;
      m.busy = true;
      render();
      try {
        await window.MinEkonomiApp.apiFetch('/api/sysadmin/import-profiles.php', {
          method: 'POST',
          body: {
            action: 'promote',
            source_profile_id: m.profile.id,
            source_name: sourceName,
            overwrite,
          },
        });
        state.promoteProfileModal = null;
        window.MinEkonomiApp.toast(`"${sourceName}" publicerades som global importmall.`, 'success');
        loadAll();
      } catch (err) {
        m.busy = false;
        if (err.status === 409) {
          m.conflictMsg = err.message;
          m.overwrite = true;
        } else {
          window.MinEkonomiApp.toast(err.message || 'Kunde inte publicera globalt.', 'error');
        }
        render();
      }
    });
    c.querySelectorAll('[data-delete-alias]').forEach((btn) => {
      btn.addEventListener('click', async () => {
        const id = Number(btn.getAttribute('data-delete-alias'));
        try {
          await window.MinEkonomiApp.apiFetch(`/api/import/profiles.php?type=alias&id=${id}`, { method: 'DELETE' });
          window.MinEkonomiApp.toast('Kontoalias borttaget.', 'success');
          loadAll();
        } catch (err) {
          window.MinEkonomiApp.toast(err.message || 'Kunde inte ta bort kontoalias.', 'error');
        }
      });
    });

    // Universal Pre-Import Gate events
    const buildBlueprintDraftPayload = (gm) => {
      const b = gm.blueprintDraft || {};
      const splitLines = (txt) => String(txt || '').split(/\r?\n/).map((s) => s.trim()).filter(Boolean);
      return {
        template_name: (b.template_name || '').trim(),
        source_name: (gm.aiSourceName || b.source_name || '').trim(),
        target_domain: gm.aiDomain || b.target_domain || 'BANK_TRANSACTIONS',
        extraction_rules: splitLines(b.extraction_rules_text),
        ignore_rules: splitLines(b.ignore_rules_text),
      };
    };

    const applyAiGateResponseToModal = (gm, rd, keepStep) => {
      gm.data = Object.assign({}, gm.data, rd);
      gm.aiSourceName = rd.source_name ?? gm.aiSourceName;
      gm.aiDomain = rd.target_domain ?? gm.aiDomain;
      gm.snapshotDate = rd.snapshot_date ?? gm.snapshotDate;
      gm.documentTotalSek = rd.document_total_sek ?? gm.documentTotalSek ?? '';
      gm.aiRows = JSON.parse(JSON.stringify(rd.rows || []));
      gm.aiPensionAccounts = JSON.parse(JSON.stringify(rd.pension_accounts || []));
      gm.balanceCheck = rd.balance_check || { status: 'NOT_APPLICABLE', mismatches: [] };
      gm.parseStats = rd.parse_stats || gm.parseStats;
      gm.knownAccounts = rd.known_accounts || [];
      gm.unknownAccounts = rd.unknown_accounts || [];
      gm.ignoredAccounts = rd.ignored_accounts || [];
      gm.needsDefaultAccount = Boolean(rd.needs_default_account);
      const bp = rd.blueprint || {};
      gm.blueprintDraft = {
        template_name: bp.template_name || rd.matched_profile_name || rd.source_name || '',
        source_name: bp.source_name || rd.source_name || '',
        target_domain: bp.target_domain || rd.target_domain || 'BANK_TRANSACTIONS',
        extraction_rules_text: Array.isArray(bp.extraction_rules) ? bp.extraction_rules.join('\n') : '',
        ignore_rules_text: Array.isArray(bp.ignore_rules) ? bp.ignore_rules.join('\n') : '',
      };
      if (typeof rd.default_save_blueprint === 'boolean') {
        gm.saveBlueprint = rd.default_save_blueprint;
      }
      const isMatched = rd.blueprint_source === 'MATCHED_PROFILE' || rd.blueprint_source === 'AI_MATCHED_PROFILE';
      gm.templatePanelOpen = !isMatched || gm.balanceCheck.status === 'MISMATCH' || (gm.parseStats?.invalid_count || 0) > 0;
      syncAccountDecisionsForModal(gm, gm.unknownAccounts);
      if (!keepStep) {
        gm.step = 'A';
      }
    };

    const triggerAiDocumentPreview = async () => {
      const gm = state.universalGateModal;
      if (!gm) return;
      gm.previewLoading = true;
      render();
      try {
        const res = await window.MinEkonomiApp.apiFetch('/api/import/universal-confirm.php', {
          method: 'POST',
          body: {
            action: 'preview',
            staging_token: gm.data.staging_token,
            source_name: gm.aiSourceName,
            target_domain: gm.aiDomain,
            snapshot_date: gm.snapshotDate || null,
            invert_amount_sign: Boolean(gm.aiInvertSign),
            document_total_sek: gm.documentTotalSek || null,
            rows: gm.aiRows,
            pension_accounts: gm.aiPensionAccounts,
          },
        });
        const pd = res.data || {};
        if (Array.isArray(pd.rows)) gm.aiRows = pd.rows;
        if (Array.isArray(pd.pension_accounts)) gm.aiPensionAccounts = pd.pension_accounts;
        gm.balanceCheck = pd.balance_check || gm.balanceCheck;
        gm.parseStats = pd.parse_stats || gm.parseStats;
        gm.knownAccounts = pd.known_accounts || gm.knownAccounts;
        gm.unknownAccounts = pd.unknown_accounts || gm.unknownAccounts;
        gm.ignoredAccounts = pd.ignored_accounts || gm.ignoredAccounts;
        gm.needsDefaultAccount = Boolean(pd.needs_default_account);
        if (pd.document_total_sek !== undefined) gm.documentTotalSek = pd.document_total_sek || '';
        syncAccountDecisionsForModal(gm, gm.unknownAccounts);
        if (pd.gate_reasons) gm.data.gate_reasons = pd.gate_reasons;
      } catch (err) {
        window.MinEkonomiApp.toast(err.message || 'Kunde inte räkna om kontrollsummor.', 'error');
      } finally {
        gm.previewLoading = false;
        render();
      }
    };

    const triggerUniversalPreview = async () => {
      const gm = state.universalGateModal;
      if (!gm) return;
      gm.previewLoading = true;
      render();
      try {
        const res = await window.MinEkonomiApp.apiFetch('/api/import/universal-confirm.php', {
          method: 'POST',
          body: {
            action: 'preview',
            staging_token: gm.data.staging_token,
            snapshot_date: gm.snapshotDate || null,
            transaction_type_mappings: gm.typeDecisions || {},
            deduplicate_paired_issue_qty: gm.deduplicatePairedIssueQty !== false,
            profile: {
              source_name: gm.profileDraft.source_name,
              target_domain: gm.profileDraft.target_domain,
              default_account_id: gm.defaultAccountId ? Number(gm.defaultAccountId) : null,
              header_row_index: Number(gm.profileDraft.profile_json.header_row_index || 0),
              column_map: gm.profileDraft.profile_json.column_map || {},
              parsing_rules: gm.profileDraft.profile_json.parsing_rules || {},
              account_source: gm.profileDraft.profile_json.account_source || undefined,
            },
          },
        });
        const pd = res.data || {};
        gm.availableHeaders = pd.available_headers || gm.availableHeaders;
        gm.previewRows = pd.preview_rows || [];
        gm.parseStats = pd.parse_stats || gm.parseStats;
        gm.unknownAccounts = pd.unknown_accounts || gm.unknownAccounts;
        if (pd.paired_issue_duplicates) {
          gm.pairedIssueDuplicates = pd.paired_issue_duplicates;
        }
        if (Array.isArray(pd.primitive_options) && pd.primitive_options.length > 0) {
          gm.primitiveOptions = pd.primitive_options;
        }
        if (typeof pd.needs_default_account === 'boolean') {
          gm.needsDefaultAccount = pd.needs_default_account;
          gm.data.needs_default_account = pd.needs_default_account;
        }
        if (pd.profile?.profile_json) {
          gm.profileDraft.profile_json = pd.profile.profile_json;
          gm.profileDraft.profile_json.column_map = normalizeColumnMapForUi(
            gm.profileDraft.profile_json.column_map || {},
            gm.profileDraft.target_domain
          );
        }
        if (pd.snapshot_date_resolved) {
          gm.snapshotDate = pd.snapshot_date_resolved;
        }
        syncAccountDecisionsForModal(gm, gm.unknownAccounts);
      } catch (err) {
        window.MinEkonomiApp.toast(err.message || 'Kunde inte uppdatera förhandsvisning.', 'error');
      } finally {
        gm.previewLoading = false;
        render();
      }
    };

    c.querySelectorAll('[data-ugate-step]').forEach((btn) => {
      btn.addEventListener('click', () => {
        if (state.universalGateModal) {
          state.universalGateModal.step = btn.getAttribute('data-ugate-step') || 'A';
          render();
        }
      });
    });
    document.getElementById('ugate-next-btn')?.addEventListener('click', () => {
      if (state.universalGateModal) {
        state.universalGateModal.step = (state.universalGateModal.unknownTypes || []).length > 0 ? 'T' : 'B';
        render();
      }
    });
    document.getElementById('ugate-next-to-b-btn')?.addEventListener('click', () => {
      if (state.universalGateModal) {
        state.universalGateModal.step = 'B';
        render();
      }
    });
    document.getElementById('ugate-dedup-paired')?.addEventListener('change', (e) => {
      if (state.universalGateModal) {
        state.universalGateModal.deduplicatePairedIssueQty = e.target.checked;
        triggerUniversalPreview();
      }
    });
    c.querySelectorAll('[data-ugate-type-norm]').forEach((sel) => {
      sel.addEventListener('change', () => {
        const norm = sel.getAttribute('data-ugate-type-norm');
        if (state.universalGateModal && norm) {
          state.universalGateModal.typeDecisions = state.universalGateModal.typeDecisions || {};
          state.universalGateModal.typeDecisions[norm] = sel.value;
          triggerUniversalPreview();
        }
      });
    });
    document.getElementById('ugate-close-x')?.addEventListener('click', () => {
      state.universalGateModal = null;
      render();
    });
    document.getElementById('ugate-cancel-btn')?.addEventListener('click', async () => {
      const gm = state.universalGateModal;
      if (!gm) return;
      try {
        await window.MinEkonomiApp.apiFetch('/api/import/universal-confirm.php', {
          method: 'POST',
          body: { action: 'cancel', staging_token: gm.data.staging_token },
        });
        state.universalGateModal = null;
        window.MinEkonomiApp.toast('Importsessionen avbröts och rensades.', 'info');
        loadAll();
      } catch (err) {
        window.MinEkonomiApp.toast(err.message || 'Kunde inte avbryta.', 'error');
      }
    });

    document.getElementById('ugate-source-name')?.addEventListener('input', (e) => {
      if (state.universalGateModal) state.universalGateModal.profileDraft.source_name = e.target.value;
    });
    document.getElementById('ugate-source-name')?.addEventListener('change', () => {
      if (state.universalGateModal) triggerUniversalPreview();
    });
    document.getElementById('ugate-target-domain')?.addEventListener('change', (e) => {
      if (state.universalGateModal) {
        state.universalGateModal.profileDraft.target_domain = e.target.value;
        triggerUniversalPreview();
      }
    });
    document.getElementById('ugate-header-row')?.addEventListener('change', (e) => {
      if (state.universalGateModal) {
        state.universalGateModal.profileDraft.profile_json.header_row_index = Number(e.target.value || 0);
        triggerUniversalPreview();
      }
    });
    document.getElementById('ugate-decimal-sep')?.addEventListener('change', (e) => {
      if (state.universalGateModal) {
        state.universalGateModal.profileDraft.profile_json.parsing_rules.decimal_separator = e.target.value;
        triggerUniversalPreview();
      }
    });
    document.getElementById('ugate-invert-sign')?.addEventListener('change', (e) => {
      if (state.universalGateModal) {
        state.universalGateModal.profileDraft.profile_json.parsing_rules.invert_amount_sign = e.target.checked;
        triggerUniversalPreview();
      }
    });
    document.getElementById('ugate-snapshot-date')?.addEventListener('change', (e) => {
      if (state.universalGateModal) {
        state.universalGateModal.snapshotDate = e.target.value;
        triggerUniversalPreview();
      }
    });
    document.getElementById('ugate-save-profile')?.addEventListener('change', (e) => {
      if (state.universalGateModal) state.universalGateModal.saveProfile = e.target.checked;
    });
    document.getElementById('ugate-reanalyze-ai-btn')?.addEventListener('click', async () => {
      const gm = state.universalGateModal;
      if (!gm || gm.aiReanalyzing) return;
      gm.aiReanalyzing = true;
      render();
      try {
        const res = await window.MinEkonomiApp.apiFetch('/api/import/universal-confirm.php', {
          method: 'POST',
          body: {
            action: 'reanalyze_ai',
            staging_token: gm.data.staging_token,
          },
        });
        const rd = res.data || {};
        if (rd.profile) {
          gm.profileDraft = JSON.parse(JSON.stringify(rd.profile));
          gm.profileDraft.profile_json = gm.profileDraft.profile_json || {};
          gm.profileDraft.profile_json.column_map = normalizeColumnMapForUi(
            gm.profileDraft.profile_json.column_map || {},
            gm.profileDraft.target_domain
          );
          gm.profileDraft.profile_json.parsing_rules = gm.profileDraft.profile_json.parsing_rules || {
            date_format: 'YYYY-MM-DD',
            decimal_separator: ',',
            invert_amount_sign: false,
          };
        }
        if (rd.snapshot_date_resolved) {
          gm.snapshotDate = rd.snapshot_date_resolved;
        }
        gm.availableHeaders = rd.available_headers || gm.availableHeaders;
        gm.previewRows = rd.preview_rows || [];
        gm.parseStats = rd.parse_stats || gm.parseStats;
        gm.unknownAccounts = rd.unknown_accounts || gm.unknownAccounts;
        if (typeof rd.needs_default_account === 'boolean') {
          gm.needsDefaultAccount = rd.needs_default_account;
          gm.data.needs_default_account = rd.needs_default_account;
        }
        syncAccountDecisionsForModal(gm, gm.unknownAccounts);
        gm.data.confidence_pct = rd.confidence_pct ?? gm.data.confidence_pct;
        gm.data.gate_reasons = rd.gate_reasons || gm.data.gate_reasons;
        gm.data.ai_error = rd.ai_error || null;
        if (rd.ai_error) {
          window.MinEkonomiApp.toast(rd.ai_error, 'warning');
        } else {
          window.MinEkonomiApp.toast(`AI-formatanalys klar (${rd.parse_stats?.validity_pct ?? 0} % giltiga rader).`, 'success');
        }
      } catch (err) {
        window.MinEkonomiApp.toast(err.message || 'Kunde inte köra AI-formatanalys.', 'error');
      } finally {
        gm.aiReanalyzing = false;
        render();
      }
    });
    document.getElementById('ugate-default-account')?.addEventListener('change', (e) => {
      if (state.universalGateModal) state.universalGateModal.defaultAccountId = e.target.value;
    });
    document.getElementById('ugate-save-default-acct')?.addEventListener('change', (e) => {
      if (state.universalGateModal) state.universalGateModal.saveDefaultAccount = e.target.checked;
    });
    c.querySelectorAll('[data-ugate-col]').forEach((sel) => {
      sel.addEventListener('change', () => {
        const key = sel.getAttribute('data-ugate-col');
        if (state.universalGateModal && key) {
          const pJson = state.universalGateModal.profileDraft.profile_json;
          pJson.column_map[key] = sel.value;
          if (key === 'account') {
            pJson.account_source = sel.value
              ? { mode: 'COLUMN', column_name: sel.value }
              : { mode: 'NONE' };
          }
          triggerUniversalPreview();
        }
      });
    });

    c.querySelectorAll('[data-ug-act]').forEach((radio) => {
      radio.addEventListener('change', () => {
        const bidx = radio.getAttribute('data-ug-act');
        if (state.universalGateModal && bidx) {
          state.universalGateModal.accountDecisions[bidx].action = radio.value;
          render();
        }
      });
    });
    c.querySelectorAll('[data-ug-target]').forEach((sel) => {
      sel.addEventListener('change', () => {
        const bidx = sel.getAttribute('data-ug-target');
        if (state.universalGateModal && bidx) state.universalGateModal.accountDecisions[bidx].target_account_id = sel.value;
      });
    });
    const bindDupSwitchButtons = (scopeEl) => {
      (scopeEl || c).querySelectorAll('[data-ug-switch-existing]').forEach((btn) => {
        btn.addEventListener('click', () => {
          const acctKey = btn.getAttribute('data-ug-switch-existing');
          const targetId = btn.getAttribute('data-target-id') || '';
          if (state.universalGateModal && acctKey && targetId) {
            state.universalGateModal.accountDecisions[acctKey].action = 'LINK_EXISTING';
            state.universalGateModal.accountDecisions[acctKey].target_account_id = String(targetId);
            render();
          }
        });
      });
    };
    bindDupSwitchButtons(c);

    c.querySelectorAll('[data-ug-name]').forEach((inp) => {
      inp.addEventListener('input', () => {
        const bidx = inp.getAttribute('data-ug-name');
        const gm = state.universalGateModal;
        if (gm && bidx && gm.accountDecisions[bidx]) {
          gm.accountDecisions[bidx].display_name = inp.value;
          const dupHost = c.querySelector(`[data-ug-dup-host="${CSS.escape ? CSS.escape(bidx) : bidx}"]`);
          if (dupHost) {
            const famAccts = gm.data?.family_accounts || [];
            const readOnly = gm.data?.can_confirm === false;
            dupHost.innerHTML = renderDuplicateAccountWarning(bidx, inp.value, famAccts, readOnly);
            bindDupSwitchButtons(dupHost);
          }
        }
      });
    });
    c.querySelectorAll('[data-ug-inst]').forEach((inp) => {
      inp.addEventListener('input', () => {
        const bidx = inp.getAttribute('data-ug-inst');
        if (state.universalGateModal && bidx) state.universalGateModal.accountDecisions[bidx].institution = inp.value;
      });
    });
    c.querySelectorAll('[data-ug-cat]').forEach((sel) => {
      sel.addEventListener('change', () => {
        const bidx = sel.getAttribute('data-ug-cat');
        if (state.universalGateModal && bidx) {
          state.universalGateModal.accountDecisions[bidx].account_category = sel.value;
          if (sel.value === 'PENSION' && !state.universalGateModal.accountDecisions[bidx].owner_user_id) {
            state.universalGateModal.accountDecisions[bidx].owner_user_id = Number(state.universalGateModal.data?.current_user_id || window.MinEkonomiApp.getUser()?.id || 0) || '';
          }
          render();
        }
      });
    });
    c.querySelectorAll('[data-ug-owner]').forEach((sel) => {
      sel.addEventListener('change', () => {
        const bidx = sel.getAttribute('data-ug-owner');
        if (state.universalGateModal && bidx) {
          state.universalGateModal.accountDecisions[bidx].owner_user_id = sel.value ? Number(sel.value) : '';
        }
      });
    });
    c.querySelectorAll('[data-ug-reason]').forEach((inp) => {
      inp.addEventListener('input', () => {
        const bidx = inp.getAttribute('data-ug-reason');
        if (state.universalGateModal && bidx) state.universalGateModal.accountDecisions[bidx].reason = inp.value;
      });
    });

    document.getElementById('ugate-confirm-btn')?.addEventListener('click', async () => {
      const gm = state.universalGateModal;
      if (!gm) return;
      syncAccountDecisionsForModal(gm, gm.unknownAccounts || []);
      if ((gm.unknownAccounts || []).length === 0 && !gm.defaultAccountId && (gm.needsDefaultAccount || gm.data?.needs_default_account)) {
        gm.step = 'B';
        window.MinEkonomiApp.toast('Välj ett målkonto i Steg B innan du bekräftar importen.', 'warning');
        render();
        return;
      }
      const isPensionConfirm = gm.aiDomain === 'PENSION_SNAPSHOT';
      for (const u of (gm.unknownAccounts || [])) {
        const acctKey = u.account_key || u.bidx;
        const dec = gm.accountDecisions[acctKey] || gm.accountDecisions[u.bidx] || null;
        const act = String(dec?.action || '').toUpperCase();
        if (act === 'LINK_EXISTING') {
          const targetId = Number(dec?.target_account_id || 0);
          if (!Number.isInteger(targetId) || targetId <= 0) {
            gm.step = 'B';
            window.MinEkonomiApp.toast(`Välj ett befintligt konto för "${u.suggested_display_name || u.label_masked || 'konto'}" i Steg B.`, 'warning');
            render();
            return;
          }
        } else if (act === 'CREATE_NEW' && (dec?.account_category === 'PENSION' || isPensionConfirm)) {
          dec.account_category = 'PENSION';
          if (!Number(dec.owner_user_id || 0)) {
            dec.owner_user_id = Number(gm.data?.current_user_id || window.MinEkonomiApp.getUser()?.id || 0);
          }
        }
      }
      try {
        const isAiDoc = (gm.data?.extraction_mode || '') === 'AI_DOCUMENT';
        const body = isAiDoc
          ? {
              action: 'commit',
              staging_token: gm.data.staging_token,
              source_name: gm.aiSourceName,
              target_domain: gm.aiDomain,
              snapshot_date: gm.snapshotDate || null,
              invert_amount_sign: Boolean(gm.aiInvertSign),
              document_total_sek: gm.documentTotalSek || null,
              default_account_id: gm.defaultAccountId ? Number(gm.defaultAccountId) : null,
              account_decisions: gm.accountDecisions,
              rows: gm.aiRows,
              pension_accounts: gm.aiPensionAccounts,
              save_blueprint: Boolean(gm.saveBlueprint && gm.data?.can_save_blueprint),
              blueprint: buildBlueprintDraftPayload(gm),
            }
          : {
              action: 'commit',
              staging_token: gm.data.staging_token,
              save_profile: gm.saveProfile,
              save_default_account: gm.saveDefaultAccount,
              default_account_id: gm.defaultAccountId ? Number(gm.defaultAccountId) : null,
              snapshot_date: gm.snapshotDate || null,
              transaction_type_mappings: gm.typeDecisions || {},
              deduplicate_paired_issue_qty: gm.deduplicatePairedIssueQty !== false,
              account_decisions: gm.accountDecisions,
              profile: {
                source_name: gm.profileDraft.source_name,
                target_domain: gm.profileDraft.target_domain,
                header_row_index: Number(gm.profileDraft.profile_json.header_row_index || 0),
                column_map: gm.profileDraft.profile_json.column_map || {},
                parsing_rules: gm.profileDraft.profile_json.parsing_rules || {},
                account_source: gm.profileDraft.profile_json.account_source || undefined,
              },
            };
        const res = await window.MinEkonomiApp.apiFetch('/api/import/universal-confirm.php', {
          method: 'POST',
          body,
        });
        state.universalGateModal = null;
        state.lastUniversalReceipt = res.data;
        window.MinEkonomiApp.toast(`Import klar: ${res.data.inserted_new || 0} nya rader.`, 'success');
        loadAll();
      } catch (err) {
        window.MinEkonomiApp.toast(err.message || 'Kunde inte slutföra importen.', 'error');
      }
    });

    // Spår 2 (AI_DOCUMENT) mallpanel, iterativ förfining & inline-redigering
    document.getElementById('ai-tpl-toggle-btn')?.addEventListener('click', () => {
      const gm = state.universalGateModal;
      if (!gm) return;
      gm.templatePanelOpen = !gm.templatePanelOpen;
      render();
    });
    document.getElementById('ai-tpl-name')?.addEventListener('input', (e) => {
      if (state.universalGateModal?.blueprintDraft) state.universalGateModal.blueprintDraft.template_name = e.target.value;
    });
    document.getElementById('ai-tpl-extraction-rules')?.addEventListener('input', (e) => {
      if (state.universalGateModal?.blueprintDraft) state.universalGateModal.blueprintDraft.extraction_rules_text = e.target.value;
    });
    document.getElementById('ai-tpl-ignore-rules')?.addEventListener('input', (e) => {
      if (state.universalGateModal?.blueprintDraft) state.universalGateModal.blueprintDraft.ignore_rules_text = e.target.value;
    });
    document.getElementById('ai-tpl-feedback')?.addEventListener('input', (e) => {
      if (state.universalGateModal) state.universalGateModal.userFeedback = e.target.value;
    });
    document.getElementById('ai-tpl-save-cb')?.addEventListener('change', (e) => {
      if (state.universalGateModal) state.universalGateModal.saveBlueprint = e.target.checked;
    });
    document.getElementById('ai-tpl-refine-btn')?.addEventListener('click', async () => {
      const gm = state.universalGateModal;
      if (!gm || gm.refiningTemplate) return;
      gm.refiningTemplate = true;
      render();
      try {
        const res = await window.MinEkonomiApp.apiFetch('/api/import/universal-confirm.php', {
          method: 'POST',
          body: {
            action: 'refine_template',
            staging_token: gm.data.staging_token,
            blueprint: buildBlueprintDraftPayload(gm),
            user_feedback: (gm.userFeedback || '').trim(),
          },
        });
        const rd = res.data || {};
        applyAiGateResponseToModal(gm, rd, true);
        gm.userFeedback = '';
        window.MinEkonomiApp.toast(
          rd.balance_check?.status === 'VERIFIED'
            ? 'Mallen uppdaterades och kontrollsummorna verifierades!'
            : 'Mallen uppdaterades — granska resultatet nedan.',
          rd.balance_check?.status === 'VERIFIED' ? 'success' : 'info'
        );
      } catch (err) {
        window.MinEkonomiApp.toast(err.message || 'Kunde inte förfina dokumentmallen.', 'error');
      } finally {
        gm.refiningTemplate = false;
        render();
      }
    });
    document.getElementById('ai-pension-doc-total')?.addEventListener('input', (e) => {
      if (state.universalGateModal) state.universalGateModal.documentTotalSek = e.target.value;
    });
    c.querySelectorAll('[data-ai-pacc]').forEach((el) => {
      el.addEventListener('input', () => {
        const idx = Number(el.getAttribute('data-ai-pacc'));
        const field = el.getAttribute('data-ai-pfield');
        const gm = state.universalGateModal;
        if (gm && Array.isArray(gm.aiPensionAccounts) && gm.aiPensionAccounts[idx] && field) {
          gm.aiPensionAccounts[idx][field] = el.value;
        }
      });
      el.addEventListener('change', () => {
        if (el.tagName === 'SELECT') {
          const idx = Number(el.getAttribute('data-ai-pacc'));
          const field = el.getAttribute('data-ai-pfield');
          const gm = state.universalGateModal;
          if (gm && Array.isArray(gm.aiPensionAccounts) && gm.aiPensionAccounts[idx] && field) {
            gm.aiPensionAccounts[idx][field] = el.value;
          }
        }
      });
    });
    c.querySelectorAll('[data-ai-del-pacc]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const idx = Number(btn.getAttribute('data-ai-del-pacc'));
        const gm = state.universalGateModal;
        if (gm && Array.isArray(gm.aiPensionAccounts)) {
          gm.aiPensionAccounts.splice(idx, 1);
          triggerAiDocumentPreview();
        }
      });
    });

    document.getElementById('ai-doc-source-name')?.addEventListener('input', (e) => {
      if (state.universalGateModal) {
        state.universalGateModal.aiSourceName = e.target.value;
        if (state.universalGateModal.blueprintDraft) {
          state.universalGateModal.blueprintDraft.source_name = e.target.value;
        }
      }
    });
    document.getElementById('ai-doc-target-domain')?.addEventListener('change', (e) => {
      if (state.universalGateModal) {
        state.universalGateModal.aiDomain = e.target.value;
        if (state.universalGateModal.blueprintDraft) {
          state.universalGateModal.blueprintDraft.target_domain = e.target.value;
        }
        triggerAiDocumentPreview();
      }
    });
    document.getElementById('ai-doc-snapshot-date')?.addEventListener('change', (e) => {
      if (state.universalGateModal) {
        state.universalGateModal.snapshotDate = e.target.value;
        triggerAiDocumentPreview();
      }
    });
    document.getElementById('ai-doc-invert-sign')?.addEventListener('change', (e) => {
      if (state.universalGateModal) {
        state.universalGateModal.aiInvertSign = e.target.checked;
        triggerAiDocumentPreview();
      }
    });
    document.getElementById('ai-doc-recheck-btn')?.addEventListener('click', () => {
      triggerAiDocumentPreview();
    });
    document.getElementById('ai-doc-add-row-btn')?.addEventListener('click', () => {
      const gm = state.universalGateModal;
      if (!gm || !Array.isArray(gm.aiRows)) return;
      const nextNo = gm.aiRows.length + 1;
      gm.aiRows.push({
        row_no: nextNo,
        date: gm.snapshotDate || new Date().toISOString().slice(0, 10),
        description: '',
        instrument_name: '',
        amount: '',
        balance: '',
        quantity: '',
        avg_cost_sek: '',
        broker_type_raw: '',
        validation_errors: [],
      });
      render();
    });
    c.querySelectorAll('[data-ai-row]').forEach((inp) => {
      inp.addEventListener('input', () => {
        const idx = Number(inp.getAttribute('data-ai-row'));
        const field = inp.getAttribute('data-ai-field');
        const gm = state.universalGateModal;
        if (gm && Array.isArray(gm.aiRows) && gm.aiRows[idx] && field) {
          gm.aiRows[idx][field] = inp.value;
        }
      });
    });
    c.querySelectorAll('[data-ai-del-row]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const idx = Number(btn.getAttribute('data-ai-del-row'));
        const gm = state.universalGateModal;
        if (gm && Array.isArray(gm.aiRows)) {
          gm.aiRows.splice(idx, 1);
          triggerAiDocumentPreview();
        }
      });
    });

    // Gate-modalens event
    c.querySelectorAll('[data-gate-action]').forEach((radio) => {
      radio.addEventListener('change', () => {
        const bidx = radio.getAttribute('data-gate-action');
        if (state.gateModal && bidx) {
          state.gateModal.decisions[bidx] = state.gateModal.decisions[bidx] || {};
          state.gateModal.decisions[bidx].action = radio.value;
          if (radio.value === 'LINK_EXISTING_ACCOUNT' && !state.gateModal.decisions[bidx].target_account_id && state.investmentAccounts.length > 0) {
            state.gateModal.decisions[bidx].target_account_id = String(state.investmentAccounts[0].id);
          }
          render();
        }
      });
    });
    c.querySelectorAll('[data-gate-target]').forEach((sel) => {
      sel.addEventListener('change', () => {
        const bidx = sel.getAttribute('data-gate-target');
        if (state.gateModal && bidx) {
          state.gateModal.decisions[bidx].target_account_id = sel.value;
        }
      });
    });
    c.querySelectorAll('[data-gate-name]').forEach((inp) => {
      inp.addEventListener('input', () => {
        const bidx = inp.getAttribute('data-gate-name');
        if (state.gateModal && bidx) {
          state.gateModal.decisions[bidx].display_name = inp.value;
        }
      });
    });
    c.querySelectorAll('[data-gate-reason]').forEach((inp) => {
      inp.addEventListener('input', () => {
        const bidx = inp.getAttribute('data-gate-reason');
        if (state.gateModal && bidx) {
          state.gateModal.decisions[bidx].reason = inp.value;
        }
      });
    });

    const cancelGate = async () => {
      const g = state.gateModal;
      if (!g) return;
      try {
        await window.MinEkonomiApp.apiFetch('/api/import/avanza-gate.php', {
          method: 'POST',
          body: { batch_id: g.batch_id, action: 'CANCEL' },
        });
        state.gateModal = null;
        window.MinEkonomiApp.toast('Avanza-importen avbröts och källfilen raderades.', 'info');
        loadAll();
      } catch (err) {
        window.MinEkonomiApp.toast(err.message || 'Kunde inte avbryta importen.', 'error');
      }
    };
    document.getElementById('gate-cancel-btn')?.addEventListener('click', cancelGate);
    document.getElementById('gate-cancel-x')?.addEventListener('click', () => {
      state.gateModal = null;
      render();
    });

    document.getElementById('gate-confirm-btn')?.addEventListener('click', async () => {
      const g = state.gateModal;
      if (!g) return;
      const decisions = Object.entries(g.decisions).map(([bidx, d]) => ({
        account_number_bidx: bidx,
        action: d.action,
        target_account_id: d.target_account_id ? Number(d.target_account_id) : 0,
        display_name: d.display_name || '',
        reason: d.reason || 'Privat pension',
      }));
      try {
        const res = await window.MinEkonomiApp.apiFetch('/api/import/avanza-gate.php', {
          method: 'POST',
          body: { batch_id: g.batch_id, action: 'RESOLVE', decisions },
        });
        state.gateModal = null;
        state.lastAvanzaReceipt = res.data;
        window.MinEkonomiApp.toast(`Avanza-import slutförd (${res.data.inserted_new || 0} nya rader).`, 'success');
        loadAll();
      } catch (err) {
        window.MinEkonomiApp.toast(err.message || 'Kunde inte slutföra Avanza Gate.', 'error');
      }
    });
  }

  function openGateModalFromPayload(payload) {
    const decisions = {};
    const invAccounts = state.investmentAccounts || [];
    for (const u of payload.unknown_accounts || []) {
      const label = String(u.label_masked || '');
      const lower = label.toLowerCase();
      const looksPension = lower.includes('pension') || lower.includes('tjänstepension');
      let defaultAction = looksPension ? 'IGNORE_PERMANENT' : 'ADD_FAMILY_ACCOUNT';
      let defaultTarget = '';
      if (!looksPension && u.is_numeric === false && invAccounts.length > 0) {
        defaultAction = 'LINK_EXISTING_ACCOUNT';
        defaultTarget = String(invAccounts[0].id);
      }
      decisions[u.account_number_bidx] = {
        action: defaultAction,
        target_account_id: defaultTarget,
        display_name: u.is_numeric === false ? label : `Avanza ${label}`,
        reason: 'Privat pension',
      };
    }
    state.gateModal = {
      batch_id: payload.batch_id,
      source_type: payload.source_type,
      filename: payload.filename,
      unknown_accounts: payload.unknown_accounts || [],
      decisions,
    };
  }

  function normalizeColumnMapForUi(colMap, domain) {
    const out = {};
    const dom = String(domain || '').toUpperCase();
    const aliases = {
      account_ref: dom === 'ACCOUNT_BALANCES' ? 'account_name' : 'account',
      account_name: dom === 'ACCOUNT_BALANCES' ? 'account_name' : 'account',
      external_account_ref: 'account',
      account_number: 'account',
      account_no: 'account',
      kontonummer: 'account',
      konto: 'account',
      asset_name: dom === 'BANK_TRANSACTIONS' ? 'description' : 'instrument_name',
      security_name: dom === 'BANK_TRANSACTIONS' ? 'description' : 'instrument_name',
      instrument: dom === 'BANK_TRANSACTIONS' ? 'description' : 'instrument_name',
      name: dom === 'BANK_TRANSACTIONS' ? 'description' : 'instrument_name',
      short_name: 'ticker',
      symbol: 'ticker',
      kortnamn: 'ticker',
      volume: 'quantity',
      shares: 'quantity',
      units: 'quantity',
      market_value: 'market_value_sek',
      value_sek: 'market_value_sek',
      value: 'market_value_sek',
      gav: 'avg_cost_sek',
      gav_sek: 'avg_cost_sek',
      avg_cost: 'avg_cost_sek',
      average_price: 'avg_cost_sek',
      avg_price: 'avg_cost_sek',
      last_price: dom === 'INVESTMENT_POSITIONS' ? 'market_price_native' : 'price_native',
      price: dom === 'INVESTMENT_POSITIONS' ? 'market_price_native' : 'price_native',
      type: dom === 'INVESTMENT_POSITIONS' ? 'asset_type' : 'broker_type_raw',
      market: 'market_mic',
      exchange: 'market_mic',
      land: 'country',
    };
    Object.entries(colMap || {}).forEach(([k, v]) => {
      if (v === null || v === undefined || String(v).trim() === '') return;
      const lower = String(k).trim().toLowerCase();
      const target = aliases[lower] || k;
      if (target === k || !out[target]) {
        out[target] = v;
      }
    });
    return out;
  }

  function deriveShortInstitution(sourceName, headers) {
    const hdrs = (headers || []).map((h) => String(h || '').trim().toLowerCase());
    const looksAvanzaTx = hdrs.includes('värdepapper/beskrivning') && hdrs.includes('typ av transaktion') && hdrs.includes('courtage');
    const looksAvanzaPos = hdrs.includes('kontonummer') && hdrs.includes('volym') && hdrs.includes('marknadsvärde') && hdrs.includes('gav (sek)') && hdrs.includes('isin');
    const looksAvanza = looksAvanzaTx || looksAvanzaPos;
    const trimmed = String(sourceName || '').trim();
    const lower = trimmed.toLowerCase();
    const isGeneric = !trimmed
      || trimmed.length > 28
      || /(bankfil|värdepappersaffärer|transaktioner|kontoutdrag|export|fil\s+med|okänd\s+källa|manuell\s+källa)/i.test(lower);
    if (isGeneric) {
      return looksAvanza ? 'Avanza' : '';
    }
    return trimmed;
  }

  function findDuplicateAccountByName(name, familyAccounts) {
    const norm = String(name || '').trim().toLowerCase().replace(/\s+/g, ' ');
    if (!norm) return null;
    for (const a of (familyAccounts || [])) {
      const aNorm = String(a?.display_name || '').trim().toLowerCase().replace(/\s+/g, ' ');
      if (aNorm && aNorm === norm) {
        return a;
      }
    }
    return null;
  }

  function renderDuplicateAccountWarning(acctKey, displayName, familyAccounts, readOnly) {
    const dup = findDuplicateAccountByName(displayName, familyAccounts);
    if (!dup) return '';
    const label = `${dup.display_name || ''}${dup.account_number_masked ? ` (${dup.account_number_masked})` : ''}`;
    return `
      <div data-ug-dup-wrap="${esc(acctKey)}" class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-xs text-amber-950">
        <span>Det finns redan ett konto som heter <strong>'${esc(label)}'</strong> — vill du koppla till det i stället?</span>
        ${!readOnly ? `
          <button type="button" data-ug-switch-existing="${esc(acctKey)}" data-target-id="${esc(String(dup.id))}" class="shrink-0 rounded-md border border-amber-400 bg-white px-2.5 py-1 text-[11px] font-semibold text-amber-900 hover:bg-amber-100">
            Koppla till befintligt
          </button>
        ` : ''}
      </div>
    `;
  }

  function syncAccountDecisionsForModal(gm, unknownAccounts) {
    if (!gm) return;
    const d = gm.data || {};
    const selfId = Number(d.current_user_id || window.MinEkonomiApp.getUser()?.id || 0);
    const memberPensionOnly = Boolean(d.member_pension_only_mode);
    const isAiDoc = (d.extraction_mode || '') === 'AI_DOCUMENT';
    const rawSrcName = isAiDoc ? (gm.aiSourceName || d.source_name || '') : (gm.profileDraft?.source_name || d.source_name || '');
    const shortInst = deriveShortInstitution(rawSrcName, gm.availableHeaders || d.available_headers || []);
    const prev = gm.accountDecisions || {};
    const prevByLabel = {};
    const prevByBidx = {};
    Object.values(prev).forEach((dec) => {
      const lbl = String(dec?.label_masked || '').trim().toLowerCase();
      if (lbl) prevByLabel[lbl] = dec;
      if (dec?.bidx) prevByBidx[String(dec.bidx)] = dec;
    });
    const next = {};
    for (const u of unknownAccounts || []) {
      const acctKey = u.account_key || u.bidx;
      const lbl = String(u.display_label || u.label_masked || '').trim();
      const lblKey = lbl.toLowerCase();
      const existing = prev[acctKey] || prev[u.bidx] || (u.bidx ? prevByBidx[u.bidx] : null) || (lblKey ? prevByLabel[lblKey] : null);
      const isPensionDomain = isAiDoc && (gm.aiDomain === 'PENSION_SNAPSHOT' || d.target_domain === 'PENSION_SNAPSHOT');
      if (existing) {
        next[acctKey] = Object.assign({}, existing, {
          account_key: u.account_key || existing.account_key || '',
          bidx: u.bidx || existing.bidx || '',
          label_masked: u.label_masked || existing.label_masked || '',
        });
        if (isPensionDomain || memberPensionOnly) {
          next[acctKey].account_category = 'PENSION';
        }
        if (next[acctKey].account_category === 'PENSION' && !next[acctKey].owner_user_id) {
          next[acctKey].owner_user_id = selfId;
        }
        continue;
      }
      const cat = (memberPensionOnly || isPensionDomain)
        ? 'PENSION'
        : (u.suggested_account_category || d.suggested_account_category || 'LIQUID_BANK');
      const isMaskedNumeric = lbl.startsWith('****');
      const fallbackDisplayName = (isMaskedNumeric && shortInst) ? `${shortInst} ${lbl}` : lbl;
      const suggestedLinkId = (u.suggested_action === 'LINK_EXISTING' && u.suggested_target_account_id)
        ? String(u.suggested_target_account_id)
        : '';
      next[acctKey] = {
        action: suggestedLinkId ? 'LINK_EXISTING' : 'CREATE_NEW',
        target_account_id: suggestedLinkId,
        account_key: u.account_key || '',
        bidx: u.bidx || '',
        label_masked: u.label_masked || '',
        display_name: u.suggested_display_name || fallbackDisplayName,
        institution: (u.suggested_institution !== undefined && u.suggested_institution !== null) ? u.suggested_institution : shortInst,
        account_category: cat,
        owner_user_id: cat === 'PENSION' ? selfId : '',
        reason: 'Privat pension',
      };
    }
    gm.accountDecisions = next;
  }

  function openUniversalGateModal(data) {
    if ((data.extraction_mode || '') === 'AI_DOCUMENT') {
      const bp = data.blueprint || {};
      const bpSource = data.blueprint_source || 'NEW_PROPOSED';
      const isMatched = bpSource === 'MATCHED_PROFILE' || bpSource === 'AI_MATCHED_PROFILE';
      const bc = data.balance_check || { status: 'NOT_APPLICABLE', mismatches: [] };
      const parseStats = data.parse_stats || { valid_count: 0, total_data_rows: 0 };
      const gm = {
        step: 'A',
        data,
        aiSourceName: data.source_name || '',
        aiDomain: data.target_domain || 'BANK_TRANSACTIONS',
        aiInvertSign: Boolean(data.invert_amount_sign),
        aiRows: JSON.parse(JSON.stringify(data.rows || [])),
        aiPensionAccounts: JSON.parse(JSON.stringify(data.pension_accounts || [])),
        documentTotalSek: data.document_total_sek || '',
        balanceCheck: bc,
        knownAccounts: data.known_accounts || [],
        unknownAccounts: data.unknown_accounts || [],
        ignoredAccounts: data.ignored_accounts || [],
        needsDefaultAccount: Boolean(data.needs_default_account),
        parseStats,
        defaultAccountId: '',
        saveProfile: false,
        saveBlueprint: Boolean(data.default_save_blueprint && data.can_save_blueprint),
        saveDefaultAccount: false,
        snapshotDate: data.snapshot_date || new Date().toISOString().slice(0, 10),
        blueprintDraft: {
          template_name: bp.template_name || data.matched_profile_name || data.source_name || '',
          source_name: bp.source_name || data.source_name || '',
          target_domain: bp.target_domain || data.target_domain || 'BANK_TRANSACTIONS',
          extraction_rules_text: Array.isArray(bp.extraction_rules) ? bp.extraction_rules.join('\n') : '',
          ignore_rules_text: Array.isArray(bp.ignore_rules) ? bp.ignore_rules.join('\n') : '',
        },
        templatePanelOpen: !isMatched || bc.status === 'MISMATCH' || (parseStats.invalid_count || 0) > 0,
        userFeedback: '',
        refiningTemplate: false,
        accountDecisions: {},
        previewLoading: false,
      };
      syncAccountDecisionsForModal(gm, gm.unknownAccounts);
      state.universalGateModal = gm;
      return;
    }

    const profileCopy = JSON.parse(JSON.stringify(data.profile || {}));
    profileCopy.profile_json = profileCopy.profile_json || {};
    profileCopy.profile_json.column_map = normalizeColumnMapForUi(
      profileCopy.profile_json.column_map || {},
      profileCopy.target_domain
    );
    if (!profileCopy.profile_json.column_map.account
      && profileCopy.profile_json.account_source?.mode === 'COLUMN'
      && profileCopy.profile_json.account_source?.column_name
    ) {
      profileCopy.profile_json.column_map.account = profileCopy.profile_json.account_source.column_name;
    }
    profileCopy.profile_json.parsing_rules = profileCopy.profile_json.parsing_rules || {
      date_format: 'YYYY-MM-DD',
      decimal_separator: ',',
      invert_amount_sign: false,
    };

    const decisions = {};
    const unknownTypes = Array.isArray(data.unknown_type_suggestions) ? data.unknown_type_suggestions : [];
    const typeDecisions = {};
    unknownTypes.forEach((ut) => {
      if (ut && ut.raw_type_normalized) {
        typeDecisions[ut.raw_type_normalized] = ut.suggested_primitive || '';
      }
    });
    const pairedDup = data.paired_issue_duplicates || { count: 0, samples: [], deduplicate_paired_issue_qty: true };

    state.universalGateModal = {
      step: data.requires_format_step ? 'A' : (unknownTypes.length > 0 ? 'T' : 'B'),
      data,
      profileDraft: profileCopy,
      availableHeaders: data.available_headers || [],
      previewRows: data.preview_rows || [],
      parseStats: data.parse_stats || { valid_count: 0, validity_pct: 0 },
      unknownAccounts: data.unknown_accounts || [],
      unknownTypes,
      typeDecisions,
      primitiveOptions: Array.isArray(data.primitive_options) ? data.primitive_options : [],
      pairedIssueDuplicates: pairedDup,
      deduplicatePairedIssueQty: pairedDup.deduplicate_paired_issue_qty !== false,
      defaultAccountId: profileCopy.default_account_id ? String(profileCopy.default_account_id) : '',
      saveProfile: true,
      saveDefaultAccount: Boolean(data.needs_default_account),
      snapshotDate: data.snapshot_date_resolved || new Date().toISOString().slice(0, 10),
      accountDecisions: decisions,
      previewLoading: false,
      aiReanalyzing: false,
    };
    syncAccountDecisionsForModal(state.universalGateModal, state.universalGateModal.unknownAccounts);
  }

  function mount(container) {
    state.container = container;
    loadAll();
  }

  return { mount };
})();