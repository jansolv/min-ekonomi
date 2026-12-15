'use strict';

/**
 * Min Ekonomi — Import & Avstämning (/import)
 * Stöder Skandiabanken (.xlsx, .csv, text-PDF), Generisk bank-CSV/Excel med konfigurerbar
 * kolumnmappning, Karantän och Batchhistorik med One-Click Rollback.
 */
window.MinEkonomiImport = (() => {
  const state = {
    activeTab: 'upload', // upload | quarantine | history
    loading: false,
    uploading: false,
    batches: [],
    quarantineRows: [],
    accounts: [],
    aliases: [],
    canRollback: false,
    importerMode: 'AUTO', // AUTO | GENERIC_CSV
    selectedAccountId: '',
    sourceProfile: 'GENERIC_BANK',
    invertAmounts: false,
    selectedFile: null,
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
      const [bankRes, quarRes] = await Promise.all([
        window.MinEkonomiApp.apiFetch('/api/import/bank.php'),
        window.MinEkonomiApp.apiFetch('/api/import/quarantine.php'),
      ]);
      state.batches = bankRes.data?.batches || [];
      state.accounts = bankRes.data?.accounts || [];
      state.aliases = bankRes.data?.aliases || [];
      state.canRollback = Boolean(bankRes.data?.can_rollback);
      state.quarantineRows = quarRes.data?.rows || [];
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
    const tabs = [
      { id: 'upload', label: 'Ladda upp bankfil' },
      { id: 'quarantine', label: 'Karantän', count: qCount, warn: qCount > 0 },
      { id: 'history', label: 'Batchhistorik', count: state.batches.length },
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
        ${state.activeTab === 'quarantine' ? renderQuarantineTab() : ''}
        ${state.activeTab === 'history' ? renderHistoryTab() : ''}
      </div>

      ${renderRollbackModal()}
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
                  <button type="button" data-q-import="${q.id}"
                    class="rounded-lg bg-teal-700 px-3 py-1.5 text-xs font-semibold text-white hover:bg-teal-800">
                    Importera rad
                  </button>
                </div>
              </div>
            </div>
          `;
        }).join('')}
      </div>
    `;
  }

  function renderHistoryTab() {
    if (state.batches.length === 0) {
      return `
        <div class="rounded-xl border border-slate-200 bg-white p-12 text-center">
          <p class="text-sm font-medium text-slate-700">Ingen bankimport har körts ännu.</p>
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
              <th class="px-4 py-3 text-right">Karantän</th>
              <th class="px-4 py-3 text-left">Status</th>
              <th class="px-4 py-3 text-right">Åtgärd</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            ${state.batches.map((b) => `
              <tr class="hover:bg-slate-50/70">
                <td class="px-4 py-3 text-xs tabular-nums text-slate-600">
                  #${b.id}<div class="text-[11px] text-slate-400">${esc(b.created_at)}</div>
                </td>
                <td class="px-4 py-3">
                  <div class="text-xs font-semibold text-slate-900">${esc(b.original_filename)}</div>
                  <div class="text-[11px] text-slate-500">${esc(b.source_type)}</div>
                </td>
                <td class="px-4 py-3 text-xs text-slate-700">
                  ${esc(b.account_display_name || '—')}
                  ${b.account_number_masked ? `<span class="text-slate-400 tabular-nums">(${esc(b.account_number_masked)})</span>` : ''}
                </td>
                <td class="px-4 py-3 text-right text-xs font-semibold tabular-nums text-emerald-700">${b.inserted_new}</td>
                <td class="px-4 py-3 text-right text-xs tabular-nums text-slate-500">${b.skipped_duplicates}</td>
                <td class="px-4 py-3 text-right text-xs tabular-nums ${b.quarantined_rows > 0 ? 'font-semibold text-amber-700' : 'text-slate-400'}">${b.quarantined_rows}</td>
                <td class="px-4 py-3">
                  ${b.status === 'COMMITTED'
                    ? '<span class="rounded-full bg-emerald-50 px-2 py-0.5 text-[11px] font-semibold text-emerald-700">COMMITTED</span>'
                    : b.status === 'ROLLED_BACK'
                      ? '<span class="rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-semibold text-slate-600">ROLLED_BACK</span>'
                      : `<span class="rounded-full bg-rose-50 px-2 py-0.5 text-[11px] font-semibold text-rose-700">${esc(b.status)}</span>`
                  }
                </td>
                <td class="px-4 py-3 text-right">
                  ${state.canRollback && b.status === 'COMMITTED' ? `
                    <button type="button" data-rollback-batch="${b.id}"
                      class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-1.5 text-xs font-semibold text-rose-700 hover:bg-rose-100">
                      Rulla tillbaka batch
                    </button>
                  ` : '—'}
                </td>
              </tr>
            `).join('')}
          </tbody>
        </table>
      </div>
    `;
  }

  function renderRollbackModal() {
    const b = state.rollbackModalBatch;
    if (!b) return '';
    return `
      <div class="fixed inset-0 z-40 flex items-center justify-center bg-slate-900/40 p-4">
        <div class="w-full max-w-md rounded-xl border border-rose-200 bg-white p-6 shadow-xl">
          <h3 class="text-base font-semibold text-rose-900">Bekräfta rollback av Batch #${b.id}</h3>
          <p class="mt-2 text-xs leading-relaxed text-slate-600">
            Detta raderar samtliga <strong>${b.inserted_new}</strong> transaktioner, eventuella splittar, AI-förslag och transfer-länkar från filen <strong>${esc(b.original_filename)}</strong>. Åtgärden sker i en databastransaktion och kan inte ångras.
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
        state.rollbackModalBatch = state.batches.find((b) => Number(b.id) === bid) || null;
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
  }

  function mount(container) {
    state.container = container;
    loadAll();
  }

  return { mount };
})();
