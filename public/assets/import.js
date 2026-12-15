'use strict';

/**
 * Min Ekonomi — Import & Avstämning (/import)
 * Stöder Skandiabanken (.xlsx, .csv, text-PDF), Generisk bank-CSV/Excel med konfigurerbar
 * kolumnmappning, Karantän och Batchhistorik med One-Click Rollback.
 */
window.MinEkonomiImport = (() => {
  const state = {
    activeTab: 'upload', // upload | avanza | quarantine | history
    loading: false,
    uploading: false,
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
      const [bankRes, quarRes, avRes] = await Promise.all([
        window.MinEkonomiApp.apiFetch('/api/import/bank.php'),
        window.MinEkonomiApp.apiFetch('/api/import/quarantine.php'),
        window.MinEkonomiApp.apiFetch('/api/import/avanza.php'),
      ]);
      state.batches = bankRes.data?.batches || [];
      state.accounts = bankRes.data?.accounts || [];
      state.aliases = bankRes.data?.aliases || [];
      state.canRollback = Boolean(bankRes.data?.can_rollback);
      state.quarantineRows = quarRes.data?.rows || [];
      state.avanzaBatches = avRes.data?.batches || [];
      state.ignoredAccounts = avRes.data?.ignored_accounts || [];
      state.investmentAccounts = avRes.data?.investment_accounts || [];
      state.canResolveGate = Boolean(avRes.data?.can_resolve_gate);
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
    const allBatchesCount = state.batches.length + state.avanzaBatches.length;
    const tabs = [
      { id: 'upload', label: 'Ladda upp bankfil' },
      { id: 'avanza', label: 'Avanza (Investeringar)' },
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
        ${state.activeTab === 'avanza' ? renderAvanzaTab() : ''}
        ${state.activeTab === 'quarantine' ? renderQuarantineTab() : ''}
        ${state.activeTab === 'history' ? renderHistoryTab() : ''}
      </div>

      ${renderRollbackModal()}
      ${renderAvanzaGateModal()}
    `;

    bindEvents();
  }

  function renderUploadTab() {
    const isGeneric = state.importerMode === 'GENERIC_CSV';

    return `
      <div class="grid grid-cols-12 gap-5">
        <div class="col-span-7 space-y-4 rounded-xl border border-slate-200 bg-white p-6">
          <div>
            <h2 class="text-base font-semibold text-slate-900">Importera bank- eller kreditkortstransaktioner</h2>
            <p class="mt-1 text-xs text-slate-500">
              Stöd för Skandiabanken (<code>.xlsx</code>, <code>.csv</code>, text-PDF) samt generisk CSV/Excel för andra banker (SHB, SEB, Swedbank, Nordea m.fl.).
            </p>
          </div>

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

          <!-- Drag & Drop-zon -->
          <div id="bank-dropzone"
            class="flex flex-col items-center justify-center rounded-xl border-2 border-dashed border-slate-300 bg-slate-50/70 px-6 py-8 text-center transition-colors hover:border-teal-500 hover:bg-teal-50/30 cursor-pointer">
            <svg class="h-8 w-8 text-slate-400" fill="none" viewBox="0 0 24 24" stroke="currentColor">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12" />
            </svg>
            <p class="mt-2 text-sm font-medium text-slate-800">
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
              class="rounded-lg bg-teal-700 px-5 py-2.5 text-sm font-semibold text-white hover:bg-teal-800 disabled:opacity-40 disabled:cursor-not-allowed">
              ${state.uploading ? 'Importerar…' : 'Importera transaktioner'}
            </button>
          </div>
        </div>

        <!-- Högerkolumn: Importkvitto & Status -->
        <div class="col-span-5 space-y-4">
          ${state.lastReceipt ? renderReceiptCard(state.lastReceipt) : `
            <div class="rounded-xl border border-slate-200 bg-white p-6">
              <h3 class="text-sm font-semibold text-slate-900">Så fungerar bankimporten</h3>
              <ul class="mt-3 space-y-2 text-xs text-slate-600 list-disc pl-4">
                <li><strong>Idempotens (0 dubbletter):</strong> Varje rad får en <code>Intra_Day_Sequence</code> och deterministisk SHA-256 <code>Row_Hash</code> så överlappande datumintervall hoppas över automatiskt.</li>
                <li><strong>Interna överföringar:</strong> Överföringar mellan egna konton och kreditkortsbetalningar matchas automatiskt inom ±3 bankdagar.</li>
                <li><strong>4-stegs kategorisering:</strong> Statiska regler → Kontextuella belopps-/kontoregler → Batchad AI (utan kontonummer) → Granskningskö.</li>
                <li><strong>Karantän &amp; Rollback:</strong> Felaktiga rader hamnar i Karantän och hela batcher kan rullas tillbaka med ett klick av <code>FAMILY_ADMIN</code>.</li>
              </ul>
            </div>
          `}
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
    return `
      <div class="fixed inset-0 z-40 flex items-center justify-center bg-slate-900/40 p-4">
        <div class="w-full max-w-md rounded-xl border border-rose-200 bg-white p-6 shadow-xl">
          <h3 class="text-base font-semibold text-rose-900">Bekräfta rollback av Batch #${b.id}</h3>
          <p class="mt-2 text-xs leading-relaxed text-slate-600">
            ${isAvanza
              ? `Detta raderar samtliga <strong>${b.inserted_new}</strong> importerade Avanza-rader (investeringstransaktioner, positionssnapshots och ev. karantänposter) från filen <strong>${esc(b.original_filename)}</strong> samt räknar om portfölj- och kontovärden.`
              : `Detta raderar samtliga <strong>${b.inserted_new}</strong> transaktioner, eventuella splittar, AI-förslag och transfer-länkar från filen <strong>${esc(b.original_filename)}</strong>.`
            } Åtgärden sker i en databastransaktion och kan inte ångras.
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
        window.MinEkonomiApp.toast(
          `Batch #${b.id} tillbakarullad (${res.data.deleted_transactions} transaktioner borttagna).`,
          'success'
        );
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

  function mount(container) {
    state.container = container;
    loadAll();
  }

  return { mount };
})();
