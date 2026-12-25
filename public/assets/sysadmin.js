'use strict';

/**
 * Min Ekonomi — Systemadministrationsvy (/sysadmin)
 * Endast åtkomlig för användare med is_system_admin = true.
 */
window.MinEkonomiSysadmin = (() => {
  const state = {
    activeTab: 'tenants', // tenants | import_profiles
    families: [],
    invitations: [],
    globalProfiles: [],
    promotableProfiles: [],
    loading: false,
    selectedFamilyForInvite: '',
    promoteModal: null, // { sourceProfile, sourceName, targetDomain, jsonText, overwrite, deleteSource, conflictMsg, busy }
    editModal: null, // { profile, sourceName, targetDomain, isVerified, jsonText, busy }
    importJsonModal: null, // { jsonText, overwrite, conflictMsg, busy }
    deleteModal: null, // { profile, busy }
  };

  const DOMAIN_LABELS = {
    BANK_TRANSACTIONS: 'Banktransaktioner',
    INVESTMENT_TRANSACTIONS: 'Investeringstransaktioner',
    INVESTMENT_POSITIONS: 'Investeringspositioner',
    ACCOUNT_BALANCES: 'Kontosaldon',
  };

  function formatSek(value, decimals = 2) {
    const num = Number.parseFloat(String(value ?? '0'));
    if (!Number.isFinite(num)) return '0,00 kr';
    const isNeg = num < 0;
    const abs = Math.abs(num);
    const fixed = abs.toFixed(decimals);
    const [intPart, decPart] = fixed.split('.');
    const grouped = intPart.replace(/\B(?=(\d{3})+(?!\d))/g, '\u00A0');
    const sign = isNeg ? '\u2212' : '';
    return decimals > 0 ? `${sign}${grouped},${decPart} kr` : `${sign}${grouped} kr`;
  }

  function formatDate(isoLike) {
    if (!isoLike) return '—';
    return String(isoLike).slice(0, 16);
  }

  function esc(str) {
    return window.MinEkonomiApp.escapeHtml(str);
  }

  function statusBadge(status) {
    const map = {
      PENDING: { label: 'Väntar', cls: 'bg-amber-50 text-amber-700 border-amber-200' },
      ACCEPTED: { label: 'Accepterad', cls: 'bg-emerald-50 text-emerald-700 border-emerald-200' },
      EXPIRED: { label: 'Utgången', cls: 'bg-slate-100 text-slate-600 border-slate-200' },
      REVOKED: { label: 'Återkallad', cls: 'bg-rose-50 text-rose-700 border-rose-200' },
    };
    const item = map[status] || { label: status, cls: 'bg-slate-100 text-slate-600 border-slate-200' };
    return `<span class="inline-flex items-center rounded-full border px-2 py-0.5 text-xs font-medium ${item.cls}">${esc(item.label)}</span>`;
  }

  function roleBadge(role) {
    if (role === 'FAMILY_ADMIN') {
      return '<span class="inline-flex items-center rounded-md bg-teal-50 px-2 py-0.5 text-xs font-medium text-teal-800 border border-teal-200">Familjeadmin</span>';
    }
    return '<span class="inline-flex items-center rounded-md bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-700 border border-slate-200">Medlem</span>';
  }

  async function loadData(container) {
    state.loading = true;
    render(container);

    try {
      const [famRes, invRes, gpRes] = await Promise.all([
        window.MinEkonomiApp.apiFetch('/api/sysadmin/families.php'),
        window.MinEkonomiApp.apiFetch('/api/sysadmin/invitations.php'),
        window.MinEkonomiApp.apiFetch('/api/sysadmin/import-profiles.php'),
      ]);
      state.families = famRes.data.families || [];
      state.invitations = invRes.data.invitations || [];
      state.globalProfiles = gpRes.data.global_profiles || [];
      state.promotableProfiles = gpRes.data.promotable_family_profiles || [];
      if (!state.selectedFamilyForInvite && state.families.length > 0) {
        const firstActive = state.families.find((f) => f.is_active) || state.families[0];
        state.selectedFamilyForInvite = String(firstActive.id);
      }
    } catch (err) {
      window.MinEkonomiApp.toast(err.message || 'Kunde inte hämta systemdata.', 'error');
    } finally {
      state.loading = false;
      render(container);
    }
  }

  function renderGlobalProfilesTab() {
    const gRows = state.loading
      ? `<tr><td colspan="7" class="px-4 py-6"><div class="animate-pulse h-4 w-1/2 rounded bg-slate-200"></div></td></tr>`
      : state.globalProfiles.length === 0
        ? `<tr><td colspan="7" class="px-4 py-8 text-center text-sm text-slate-500">Inga globala importmallar registrerade ännu.</td></tr>`
        : state.globalProfiles
            .map(
              (gp) => `
          <tr class="border-t border-slate-200 hover:bg-slate-50/80">
            <td class="px-4 py-3">
              <div class="font-medium text-slate-900">${esc(gp.source_name)}</div>
              <div class="text-[11px] font-mono text-slate-400" title="${esc(gp.format_fingerprint)}">${esc(String(gp.format_fingerprint || '').slice(0, 14))}…</div>
            </td>
            <td class="px-4 py-3 text-xs font-medium text-slate-700">${esc(gp.file_kind)}</td>
            <td class="px-4 py-3 text-xs text-slate-700">${esc(DOMAIN_LABELS[gp.target_domain] || gp.target_domain)}</td>
            <td class="px-4 py-3">
              ${
                gp.is_verified
                  ? '<span class="inline-flex items-center rounded-full border border-emerald-200 bg-emerald-50 px-2.5 py-0.5 text-xs font-medium text-emerald-700">Aktiv</span>'
                  : '<span class="inline-flex items-center rounded-full border border-slate-200 bg-slate-100 px-2.5 py-0.5 text-xs font-medium text-slate-600">Inaktiv</span>'
              }
            </td>
            <td class="px-4 py-3 text-right tabular-nums text-xs text-slate-700">${gp.matching_families_count ?? 0}</td>
            <td class="px-4 py-3 tabular-nums text-xs text-slate-500">${esc(formatDate(gp.last_used_at))}</td>
            <td class="px-4 py-3 text-right whitespace-nowrap space-x-1.5">
              <button type="button" data-gp-edit="${gp.id}" class="rounded-md border border-slate-200 bg-white px-2.5 py-1 text-xs font-medium text-slate-700 hover:bg-slate-50">Visa / Redigera</button>
              <button type="button" data-gp-export="${gp.id}" class="rounded-md border border-slate-200 bg-white px-2.5 py-1 text-xs font-medium text-slate-700 hover:bg-slate-50">Exportera</button>
              <button type="button" data-gp-toggle="${gp.id}" data-next-verified="${gp.is_verified ? '0' : '1'}" class="rounded-md border border-amber-200 bg-amber-50 px-2.5 py-1 text-xs font-medium text-amber-800 hover:bg-amber-100">
                ${gp.is_verified ? 'Inaktivera' : 'Aktivera'}
              </button>
              <button type="button" data-gp-delete="${gp.id}" class="rounded-md border border-rose-200 bg-rose-50 px-2.5 py-1 text-xs font-medium text-rose-700 hover:bg-rose-100">Radera</button>
            </td>
          </tr>`
            )
            .join('');

    const pRows = state.loading
      ? `<tr><td colspan="6" class="px-4 py-6"><div class="animate-pulse h-4 w-1/2 rounded bg-slate-200"></div></td></tr>`
      : state.promotableProfiles.length === 0
        ? `<tr><td colspan="6" class="px-4 py-8 text-center text-sm text-slate-500">Inga verifierade familjeprofiler tillgängliga för befordran.</td></tr>`
        : state.promotableProfiles
            .map((fp) => {
              const cols = Object.values(fp.sanitized_profile_json?.column_map || {}).filter(Boolean).slice(0, 4).join(', ');
              const badge = !fp.has_global_match
                ? '<span class="inline-flex items-center rounded-full border border-amber-200 bg-amber-50 px-2 py-0.5 text-[11px] font-medium text-amber-800">Ny globalt</span>'
                : fp.differs_from_global
                  ? '<span class="inline-flex items-center rounded-full border border-indigo-200 bg-indigo-50 px-2 py-0.5 text-[11px] font-medium text-indigo-700">Uppdaterad lokalt</span>'
                  : '<span class="inline-flex items-center rounded-full border border-emerald-200 bg-emerald-50 px-2 py-0.5 text-[11px] font-medium text-emerald-700">Matchar global mall</span>';
              return `
          <tr class="border-t border-slate-200 hover:bg-slate-50/80">
            <td class="px-4 py-3">
              <div class="font-medium text-slate-900">${esc(fp.source_name)}</div>
              <div class="text-[11px] font-mono text-slate-400" title="${esc(fp.format_fingerprint)}">${esc(String(fp.format_fingerprint || '').slice(0, 14))}…</div>
            </td>
            <td class="px-4 py-3 text-xs font-medium text-slate-700">${esc(fp.file_kind)}</td>
            <td class="px-4 py-3 text-xs text-slate-700">${esc(DOMAIN_LABELS[fp.target_domain] || fp.target_domain)}</td>
            <td class="px-4 py-3 text-xs text-slate-600">${cols ? esc(cols) : '—'}</td>
            <td class="px-4 py-3">${badge}</td>
            <td class="px-4 py-3 text-right whitespace-nowrap">
              <button type="button" data-fp-promote="${fp.id}" class="rounded-md border border-teal-200 bg-teal-50 px-3 py-1 text-xs font-semibold text-teal-800 hover:bg-teal-100">
                Befordra till global mall
              </button>
            </td>
          </tr>`;
            })
            .join('');

    return `
      <div class="space-y-5">
        <div class="flex flex-wrap items-center justify-between gap-3">
          <p class="text-xs text-slate-600">
            Globala mallar (<code class="rounded bg-slate-100 px-1 py-0.5">family_id IS NULL</code>) är alltid sanitiserade utan privata konton, kontonummer eller transaktionsdata. Familjens egen verifierade profil prioriteras alltid före global mall.
          </p>
          <button type="button" id="gp-import-json-btn" class="rounded-lg bg-teal-700 px-4 py-2 text-xs font-semibold text-white hover:bg-teal-800">
            + Importera global mall (JSON)
          </button>
        </div>

        <section class="rounded-xl border border-slate-200 bg-white overflow-hidden">
          <div class="flex items-center justify-between border-b border-slate-200 px-5 py-3.5">
            <h2 class="text-base font-semibold text-slate-800">Aktiva &amp; inaktiva globala mallar</h2>
            <span class="text-xs text-slate-500 tabular-nums">${state.globalProfiles.length} st</span>
          </div>
          <div class="overflow-x-auto">
            <table class="w-full text-left border-collapse">
              <thead>
                <tr class="bg-slate-50 text-xs font-medium uppercase tracking-wider text-slate-500">
                  <th class="px-4 py-2.5">Källa</th>
                  <th class="px-4 py-2.5">Filtyp</th>
                  <th class="px-4 py-2.5">Måldomän</th>
                  <th class="px-4 py-2.5">Status</th>
                  <th class="px-4 py-2.5 text-right">Familjer</th>
                  <th class="px-4 py-2.5">Senast använd</th>
                  <th class="px-4 py-2.5 text-right">Åtgärder</th>
                </tr>
              </thead>
              <tbody>${gRows}</tbody>
            </table>
          </div>
        </section>

        <section class="rounded-xl border border-slate-200 bg-white overflow-hidden">
          <div class="flex items-center justify-between border-b border-slate-200 px-5 py-3.5">
            <div>
              <h2 class="text-base font-semibold text-slate-800">Verifierade familjeprofiler redo att befordras</h2>
              <p class="text-xs text-slate-500">Endast anonymiserad teknisk strukturmetadata visas — inga familje-ID, kontonamn eller kontonummer exponeras.</p>
            </div>
            <span class="text-xs text-slate-500 tabular-nums">${state.promotableProfiles.length} st</span>
          </div>
          <div class="overflow-x-auto">
            <table class="w-full text-left border-collapse">
              <thead>
                <tr class="bg-slate-50 text-xs font-medium uppercase tracking-wider text-slate-500">
                  <th class="px-4 py-2.5">Källa</th>
                  <th class="px-4 py-2.5">Filtyp</th>
                  <th class="px-4 py-2.5">Måldomän</th>
                  <th class="px-4 py-2.5">Mappade kolumner</th>
                  <th class="px-4 py-2.5">Global status</th>
                  <th class="px-4 py-2.5 text-right">Åtgärd</th>
                </tr>
              </thead>
              <tbody>${pRows}</tbody>
            </table>
          </div>
        </section>
      </div>
    `;
  }

  function renderModals() {
    let html = '';

    if (state.promoteModal) {
      const m = state.promoteModal;
      html += `
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4 overflow-y-auto">
          <div class="w-full max-w-2xl rounded-xl border border-slate-200 bg-white p-6 shadow-2xl space-y-4">
            <div class="flex items-start justify-between border-b border-slate-100 pb-3">
              <div>
                <h3 class="text-base font-semibold text-slate-900">Befordra till global importmall</h3>
                <p class="text-xs text-slate-500">${esc(m.sourceProfile.file_kind)} · Sanitiserad struktur (default_account_id &amp; privata nycklar tas alltid bort)</p>
              </div>
              <button type="button" data-modal-close="promote" class="rounded p-1 text-slate-400 hover:bg-slate-100">✕</button>
            </div>
            ${m.conflictMsg ? `<div class="rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900">${esc(m.conflictMsg)}</div>` : ''}
            <div class="grid grid-cols-2 gap-3">
              <div>
                <label class="block text-xs font-medium text-slate-700">Globalt visningsnamn</label>
                <input type="text" id="gp-promote-name" value="${esc(m.sourceName)}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
              </div>
              <div>
                <label class="block text-xs font-medium text-slate-700">Måldomän</label>
                <select id="gp-promote-domain" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm">
                  ${Object.entries(DOMAIN_LABELS).map(([k, lbl]) => `<option value="${k}" ${m.targetDomain === k ? 'selected' : ''}>${esc(lbl)}</option>`).join('')}
                </select>
              </div>
            </div>
            <div>
              <label class="block text-xs font-medium text-slate-700">Sanitiserad profile_json (kan justeras före publicering)</label>
              <textarea id="gp-promote-json" rows="9" class="mt-1 w-full rounded-lg border border-slate-300 bg-slate-50 px-3 py-2 font-mono text-xs">${esc(m.jsonText)}</textarea>
            </div>
            <div class="space-y-1.5 text-xs">
              <label class="flex items-center gap-2 text-slate-700">
                <input type="checkbox" id="gp-promote-overwrite" ${m.overwrite ? 'checked' : ''} class="rounded border-slate-300 text-teal-700">
                Skriv över befintlig global mall om samma format_fingerprint redan finns
              </label>
              <label class="flex items-center gap-2 text-slate-600">
                <input type="checkbox" id="gp-promote-delete-src" ${m.deleteSource ? 'checked' : ''} class="rounded border-slate-300 text-rose-600">
                Radera källfamiljens lokala profil efter global publicering (standard: behåll)
              </label>
            </div>
            <div class="flex justify-end gap-2 border-t border-slate-100 pt-3">
              <button type="button" data-modal-close="promote" class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50">Avbryt</button>
              <button type="button" id="gp-promote-submit" ${m.busy ? 'disabled' : ''} class="rounded-lg bg-teal-700 px-4 py-2 text-xs font-semibold text-white hover:bg-teal-800 disabled:opacity-50">
                ${m.busy ? 'Publicerar…' : 'Publicera globalt'}
              </button>
            </div>
          </div>
        </div>`;
    }

    if (state.editModal) {
      const m = state.editModal;
      html += `
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4 overflow-y-auto">
          <div class="w-full max-w-2xl rounded-xl border border-slate-200 bg-white p-6 shadow-2xl space-y-4">
            <div class="flex items-start justify-between border-b border-slate-100 pb-3">
              <div>
                <h3 class="text-base font-semibold text-slate-900">Redigera global importmall (#${m.profile.id})</h3>
                <p class="text-[11px] font-mono text-slate-400">${esc(m.profile.file_kind)} · ${esc(m.profile.format_fingerprint)}</p>
              </div>
              <button type="button" data-modal-close="edit" class="rounded p-1 text-slate-400 hover:bg-slate-100">✕</button>
            </div>
            <div class="grid grid-cols-2 gap-3">
              <div>
                <label class="block text-xs font-medium text-slate-700">Källnamn</label>
                <input type="text" id="gp-edit-name" value="${esc(m.sourceName)}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
              </div>
              <div>
                <label class="block text-xs font-medium text-slate-700">Måldomän</label>
                <select id="gp-edit-domain" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm">
                  ${Object.entries(DOMAIN_LABELS).map(([k, lbl]) => `<option value="${k}" ${m.targetDomain === k ? 'selected' : ''}>${esc(lbl)}</option>`).join('')}
                </select>
              </div>
            </div>
            <label class="flex items-center gap-2 text-xs font-medium text-slate-700">
              <input type="checkbox" id="gp-edit-verified" ${m.isVerified ? 'checked' : ''} class="rounded border-slate-300 text-teal-700">
              Aktiv global mall (matchas automatiskt för alla familjer)
            </label>
            <div>
              <label class="block text-xs font-medium text-slate-700">profile_json</label>
              <textarea id="gp-edit-json" rows="10" class="mt-1 w-full rounded-lg border border-slate-300 bg-slate-50 px-3 py-2 font-mono text-xs">${esc(m.jsonText)}</textarea>
            </div>
            <div class="flex justify-end gap-2 border-t border-slate-100 pt-3">
              <button type="button" data-modal-close="edit" class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50">Avbryt</button>
              <button type="button" id="gp-edit-submit" ${m.busy ? 'disabled' : ''} class="rounded-lg bg-teal-700 px-4 py-2 text-xs font-semibold text-white hover:bg-teal-800 disabled:opacity-50">
                ${m.busy ? 'Sparar…' : 'Spara ändringar'}
              </button>
            </div>
          </div>
        </div>`;
    }

    if (state.importJsonModal) {
      const m = state.importJsonModal;
      html += `
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4 overflow-y-auto">
          <div class="w-full max-w-2xl rounded-xl border border-slate-200 bg-white p-6 shadow-2xl space-y-4">
            <div class="flex items-start justify-between border-b border-slate-100 pb-3">
              <div>
                <h3 class="text-base font-semibold text-slate-900">Importera global importmall (JSON)</h3>
                <p class="text-xs text-slate-500">Klistra in en exporterad mall-JSON med source_name, file_kind, target_domain och profile_json.</p>
              </div>
              <button type="button" data-modal-close="import" class="rounded p-1 text-slate-400 hover:bg-slate-100">✕</button>
            </div>
            ${m.conflictMsg ? `<div class="rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900">${esc(m.conflictMsg)}</div>` : ''}
            <textarea id="gp-import-textarea" rows="12" placeholder='{"source_name":"Exempelbank PDF","file_kind":"PDF_TEXT","target_domain":"BANK_TRANSACTIONS","profile_json":{...}}' class="w-full rounded-lg border border-slate-300 bg-slate-50 px-3 py-2 font-mono text-xs">${esc(m.jsonText)}</textarea>
            <label class="flex items-center gap-2 text-xs text-slate-700">
              <input type="checkbox" id="gp-import-overwrite" ${m.overwrite ? 'checked' : ''} class="rounded border-slate-300 text-teal-700">
              Skriv över om samma format_fingerprint redan finns globalt
            </label>
            <div class="flex justify-end gap-2 border-t border-slate-100 pt-3">
              <button type="button" data-modal-close="import" class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50">Avbryt</button>
              <button type="button" id="gp-import-submit" ${m.busy ? 'disabled' : ''} class="rounded-lg bg-teal-700 px-4 py-2 text-xs font-semibold text-white hover:bg-teal-800 disabled:opacity-50">
                ${m.busy ? 'Importerar…' : 'Importera mall'}
              </button>
            </div>
          </div>
        </div>`;
    }

    if (state.deleteModal) {
      const m = state.deleteModal;
      html += `
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4">
          <div class="w-full max-w-md rounded-xl border border-slate-200 bg-white p-6 shadow-2xl space-y-4">
            <h3 class="text-base font-semibold text-slate-900">Radera global importmall?</h3>
            <p class="text-xs text-slate-600">
              Är du säker på att du vill radera <strong>${esc(m.profile.source_name)}</strong> (${esc(m.profile.file_kind)})? Historiska importbatcher bevaras (<code>import_profile_id</code> sätts till NULL).
            </p>
            <div class="flex justify-end gap-2 border-t border-slate-100 pt-3">
              <button type="button" data-modal-close="delete" class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50">Avbryt</button>
              <button type="button" id="gp-delete-submit" ${m.busy ? 'disabled' : ''} class="rounded-lg bg-rose-600 px-4 py-2 text-xs font-semibold text-white hover:bg-rose-700 disabled:opacity-50">
                ${m.busy ? 'Raderar…' : 'Radera permanent'}
              </button>
            </div>
          </div>
        </div>`;
    }

    return html;
  }

  function render(container) {
    const activeFamilies = state.families.filter((f) => f.is_active);
    const pendingInvites = state.invitations.filter((i) => i.status === 'PENDING');
    const totalAiSek = state.families.reduce((acc, f) => acc + Number.parseFloat(f.ai_cost_month_sek || '0'), 0);
    const newPromotableCount = state.promotableProfiles.filter((p) => !p.has_global_match).length;
    const appVersion = window.MinEkonomiApp.getAppVersion ? window.MinEkonomiApp.getAppVersion() : '';

    const familyOptions = activeFamilies
      .map(
        (f) =>
          `<option value="${f.id}" ${String(f.id) === String(state.selectedFamilyForInvite) ? 'selected' : ''}>${esc(f.name)} (#${f.id})</option>`
      )
      .join('');

    const familyRows = state.loading
      ? `<tr><td colspan="6" class="px-4 py-6"><div class="animate-pulse space-y-2"><div class="h-4 w-2/3 rounded bg-slate-200"></div><div class="h-4 w-1/2 rounded bg-slate-100"></div></div></td></tr>`
      : state.families.length === 0
        ? `<tr><td colspan="6" class="px-4 py-8 text-center text-sm text-slate-500">Inga familjer skapade ännu. Skapa den första familjen ovan.</td></tr>`
        : state.families
            .map(
              (f) => `
          <tr class="border-t border-slate-200 hover:bg-slate-50/80">
            <td class="px-4 py-3">
              <div class="font-medium text-slate-900">${esc(f.name)}</div>
              <div class="text-xs text-slate-400 tabular-nums">ID ${f.id} · ${esc(f.slug)}</div>
            </td>
            <td class="px-4 py-3 text-right tabular-nums text-sm text-slate-700">${f.member_count}</td>
            <td class="px-4 py-3 text-right tabular-nums text-sm text-slate-700">${f.pending_invitations}</td>
            <td class="px-4 py-3 text-right tabular-nums text-sm text-slate-700">${formatSek(f.ai_cost_month_sek, 2)}</td>
            <td class="px-4 py-3">
              ${
                f.is_active
                  ? '<span class="inline-flex items-center gap-1.5 rounded-full bg-emerald-50 border border-emerald-200 px-2.5 py-0.5 text-xs font-medium text-emerald-700"><span class="h-1.5 w-1.5 rounded-full bg-emerald-600"></span>Aktiv</span>'
                  : '<span class="inline-flex items-center gap-1.5 rounded-full bg-slate-100 border border-slate-200 px-2.5 py-0.5 text-xs font-medium text-slate-600"><span class="h-1.5 w-1.5 rounded-full bg-slate-400"></span>Inaktiverad</span>'
              }
            </td>
            <td class="px-4 py-3 text-right whitespace-nowrap">
              ${
                f.is_active
                  ? `<button type="button" data-action="prefill-invite" data-family-id="${f.id}" class="mr-2 rounded-md border border-teal-200 bg-teal-50 px-2.5 py-1 text-xs font-medium text-teal-800 hover:bg-teal-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600">Bjud in admin</button>`
                  : ''
              }
              <button type="button" data-action="toggle-family" data-family-id="${f.id}" data-next-active="${f.is_active ? '0' : '1'}" class="rounded-md border border-slate-200 bg-white px-2.5 py-1 text-xs font-medium text-slate-700 hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600">
                ${f.is_active ? 'Inaktivera' : 'Aktivera'}
              </button>
            </td>
          </tr>`
            )
            .join('');

    const invitationRows = state.loading
      ? `<tr><td colspan="6" class="px-4 py-6"><div class="animate-pulse h-4 w-1/2 rounded bg-slate-200"></div></td></tr>`
      : state.invitations.length === 0
        ? `<tr><td colspan="6" class="px-4 py-8 text-center text-sm text-slate-500">Inga skickade inbjudningar ännu.</td></tr>`
        : state.invitations
            .map(
              (inv) => `
          <tr class="border-t border-slate-200 hover:bg-slate-50/80">
            <td class="px-4 py-3 text-sm font-medium text-slate-900">${esc(inv.family_name)}</td>
            <td class="px-4 py-3 text-sm text-slate-700">${esc(inv.email)}</td>
            <td class="px-4 py-3">${roleBadge(inv.role)}</td>
            <td class="px-4 py-3">${statusBadge(inv.status)}</td>
            <td class="px-4 py-3 text-right tabular-nums text-xs text-slate-500">${esc(formatDate(inv.expires_at))}</td>
            <td class="px-4 py-3 text-right">
              ${
                inv.status === 'PENDING'
                  ? `<button type="button" data-action="revoke-invite" data-invite-id="${inv.id}" class="rounded-md border border-rose-200 bg-rose-50 px-2.5 py-1 text-xs font-medium text-rose-700 hover:bg-rose-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rose-500">Återkalla</button>`
                  : '<span class="text-xs text-slate-400">—</span>'
              }
            </td>
          </tr>`
            )
            .join('');

    container.innerHTML = `
      <div class="space-y-5">
        <!-- Info-list om sekretessavgränsning & appversion -->
        <div class="flex items-center justify-between rounded-xl border border-slate-800 bg-slate-900 px-5 py-3.5 text-slate-100">
          <div class="flex items-center gap-3 min-w-0">
            <span class="inline-flex shrink-0 items-center rounded-md bg-amber-500/20 border border-amber-400/40 px-2 py-0.5 text-xs font-semibold uppercase tracking-wider text-amber-300">Systemadmin</span>
            <p class="text-sm text-slate-200">Hantera familjer (tenants), skicka inbjudan till första Familjeadministratör och följ aggregerad AI-kostnad utan insyn i familjers privata data.</p>
          </div>
          <div class="flex shrink-0 items-center gap-3 ml-4">
            ${
              appVersion
                ? `<span class="text-xs text-slate-400 tabular-nums" title="Installerad applikationsversion">v${esc(appVersion)}</span>`
                : ''
            }
            <button type="button" id="sysadmin-refresh-btn" class="rounded-lg border border-slate-700 bg-slate-800 px-3 py-1.5 text-xs font-medium text-slate-200 hover:bg-slate-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-amber-400">
              Uppdatera
            </button>
          </div>
        </div>

        <!-- Fliknavigering -->
        <div class="flex items-center gap-1.5 border-b border-slate-200 pb-3">
          <button type="button" data-sysadmin-tab="tenants" class="inline-flex items-center gap-2 rounded-lg px-3.5 py-2 text-xs font-semibold transition-colors ${state.activeTab === 'tenants' ? 'bg-teal-700 text-white' : 'border border-slate-200 bg-white text-slate-700 hover:bg-slate-50'}">
            Familjer &amp; Inbjudningar
            <span class="rounded-full px-1.5 py-0.5 text-[11px] tabular-nums ${state.activeTab === 'tenants' ? 'bg-teal-800 text-teal-50' : 'bg-slate-100 text-slate-600'}">${state.families.length}</span>
          </button>
          <button type="button" data-sysadmin-tab="import_profiles" class="inline-flex items-center gap-2 rounded-lg px-3.5 py-2 text-xs font-semibold transition-colors ${state.activeTab === 'import_profiles' ? 'bg-teal-700 text-white' : 'border border-slate-200 bg-white text-slate-700 hover:bg-slate-50'}">
            Globala importmallar
            <span class="rounded-full px-1.5 py-0.5 text-[11px] tabular-nums ${state.activeTab === 'import_profiles' ? 'bg-teal-800 text-teal-50' : (newPromotableCount > 0 ? 'bg-amber-100 text-amber-800' : 'bg-slate-100 text-slate-600')}">${state.globalProfiles.length}${newPromotableCount > 0 ? ` (+${newPromotableCount})` : ''}</span>
          </button>
        </div>

        ${state.activeTab === 'import_profiles' ? renderGlobalProfilesTab() : `
        <!-- KPI-rad -->
        <div class="grid grid-cols-1 gap-4 md:grid-cols-4">
          <div class="rounded-xl border border-slate-200 bg-white p-4">
            <div class="text-xs font-medium uppercase tracking-wider text-slate-500">Totalt familjer</div>
            <div class="mt-2 text-2xl font-bold tabular-nums text-slate-900">${state.families.length}</div>
            <div class="mt-1 text-xs text-slate-500">${activeFamilies.length} aktiva tenants</div>
          </div>
          <div class="rounded-xl border border-slate-200 bg-white p-4">
            <div class="text-xs font-medium uppercase tracking-wider text-slate-500">Aktiva medlemmar</div>
            <div class="mt-2 text-2xl font-bold tabular-nums text-slate-900">${state.families.reduce((s, f) => s + f.member_count, 0)}</div>
            <div class="mt-1 text-xs text-slate-500">Över samtliga familjer</div>
          </div>
          <div class="rounded-xl border border-slate-200 bg-white p-4">
            <div class="text-xs font-medium uppercase tracking-wider text-slate-500">Väntande inbjudningar</div>
            <div class="mt-2 text-2xl font-bold tabular-nums text-slate-900">${pendingInvites.length}</div>
            <div class="mt-1 text-xs text-slate-500">Ej ännu accepterade</div>
          </div>
          <div class="rounded-xl border border-slate-200 bg-white p-4">
            <div class="text-xs font-medium uppercase tracking-wider text-slate-500">AI-kostnad (denna månad)</div>
            <div class="mt-2 text-2xl font-bold tabular-nums text-slate-900">${formatSek(totalAiSek, 2)}</div>
            <div class="mt-1 text-xs text-slate-500">Aggregerat alla familjer</div>
          </div>
        </div>

        <!-- Huvudgrid: Skapa familj + Skicka inbjudan -->
        <div class="grid grid-cols-1 gap-5 lg:grid-cols-12">
          <section class="lg:col-span-5 rounded-xl border border-slate-200 bg-white p-5">
            <h2 class="text-base font-semibold text-slate-800">Skapa ny familj</h2>
            <p class="mt-1 text-xs text-slate-500">Skapar en helt isolerad tenant i databasen (eget family_id).</p>
            <form id="create-family-form" class="mt-4 flex gap-2.5">
              <input
                type="text"
                name="name"
                required
                minlength="2"
                maxlength="120"
                placeholder="t.ex. Familjen Andersson"
                class="flex-1 rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 placeholder:text-slate-400 focus:border-teal-600 focus:outline-none focus:ring-2 focus:ring-teal-600/20"
              >
              <button
                type="submit"
                class="shrink-0 rounded-lg bg-teal-700 px-4 py-2 text-sm font-medium text-white hover:bg-teal-800 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600 focus-visible:ring-offset-1"
              >
                Skapa familj
              </button>
            </form>
          </section>

          <section class="lg:col-span-7 rounded-xl border border-slate-200 bg-white p-5">
            <h2 class="text-base font-semibold text-slate-800">Bjud in första Familjeadministratör</h2>
            <p class="mt-1 text-xs text-slate-500">Skickar en engångslänk via e-post (giltig i 72 timmar). Administratören bjuder därefter själv in övriga familjemedlemmar.</p>
            <form id="create-invite-form" class="mt-4 grid grid-cols-1 gap-2.5 sm:grid-cols-12">
              <select
                name="family_id"
                id="invite-family-select"
                required
                class="sm:col-span-4 rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 focus:border-teal-600 focus:outline-none focus:ring-2 focus:ring-teal-600/20"
              >
                <option value="">Välj familj…</option>
                ${familyOptions}
              </select>
              <input
                type="email"
                name="email"
                id="invite-email-input"
                required
                placeholder="namn@exempel.se"
                class="sm:col-span-4 rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 placeholder:text-slate-400 focus:border-teal-600 focus:outline-none focus:ring-2 focus:ring-teal-600/20"
              >
              <select
                name="role"
                class="sm:col-span-2 rounded-lg border border-slate-300 bg-white px-2.5 py-2 text-sm text-slate-900 focus:border-teal-600 focus:outline-none focus:ring-2 focus:ring-teal-600/20"
              >
                <option value="FAMILY_ADMIN" selected>Admin</option>
                <option value="FAMILY_MEMBER">Medlem</option>
              </select>
              <button
                type="submit"
                ${activeFamilies.length === 0 ? 'disabled' : ''}
                class="sm:col-span-2 rounded-lg bg-teal-700 px-3 py-2 text-sm font-medium text-white hover:bg-teal-800 disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600"
              >
                Skicka
              </button>
            </form>
          </section>
        </div>

        <!-- Familjelista -->
        <section class="rounded-xl border border-slate-200 bg-white overflow-hidden">
          <div class="flex items-center justify-between border-b border-slate-200 px-5 py-3.5">
            <h2 class="text-base font-semibold text-slate-800">Registrerade familjer</h2>
            <span class="text-xs text-slate-500 tabular-nums">${state.families.length} st</span>
          </div>
          <div class="overflow-x-auto">
            <table class="w-full text-left border-collapse">
              <thead>
                <tr class="bg-slate-50 text-xs font-medium uppercase tracking-wider text-slate-500">
                  <th class="px-4 py-2.5">Familj</th>
                  <th class="px-4 py-2.5 text-right">Medlemmar</th>
                  <th class="px-4 py-2.5 text-right">Väntande</th>
                  <th class="px-4 py-2.5 text-right">AI-kostnad (mån)</th>
                  <th class="px-4 py-2.5">Status</th>
                  <th class="px-4 py-2.5 text-right">Åtgärder</th>
                </tr>
              </thead>
              <tbody>${familyRows}</tbody>
            </table>
          </div>
        </section>

        <!-- Inbjudningar -->
        <section class="rounded-xl border border-slate-200 bg-white overflow-hidden">
          <div class="flex items-center justify-between border-b border-slate-200 px-5 py-3.5">
            <h2 class="text-base font-semibold text-slate-800">Aktiva &amp; senaste inbjudningar</h2>
            <span class="text-xs text-slate-500 tabular-nums">${state.invitations.length} st</span>
          </div>
          <div class="overflow-x-auto">
            <table class="w-full text-left border-collapse">
              <thead>
                <tr class="bg-slate-50 text-xs font-medium uppercase tracking-wider text-slate-500">
                  <th class="px-4 py-2.5">Familj</th>
                  <th class="px-4 py-2.5">E-postadress</th>
                  <th class="px-4 py-2.5">Roll</th>
                  <th class="px-4 py-2.5">Status</th>
                  <th class="px-4 py-2.5 text-right">Giltig t.o.m.</th>
                  <th class="px-4 py-2.5 text-right">Åtgärd</th>
                </tr>
              </thead>
              <tbody>${invitationRows}</tbody>
            </table>
          </div>
        </section>
        `}
      </div>
      ${renderModals()}
    `;

    bindEvents(container);
  }

  function bindEvents(container) {
    const refreshBtn = container.querySelector('#sysadmin-refresh-btn');
    if (refreshBtn) {
      refreshBtn.addEventListener('click', () => loadData(container));
    }

    const familyForm = container.querySelector('#create-family-form');
    if (familyForm) {
      familyForm.addEventListener('submit', async (e) => {
        e.preventDefault();
        const input = familyForm.querySelector('input[name="name"]');
        const name = input.value.trim();
        if (!name) return;

        const btn = familyForm.querySelector('button[type="submit"]');
        btn.disabled = true;
        try {
          const res = await window.MinEkonomiApp.apiFetch('/api/sysadmin/families.php', {
            method: 'POST',
            body: { name },
          });
          input.value = '';
          if (res.data?.family?.id) {
            state.selectedFamilyForInvite = String(res.data.family.id);
          }
          window.MinEkonomiApp.toast(`Familjen "${name}" skapades.`, 'success');
          await loadData(container);
        } catch (err) {
          window.MinEkonomiApp.toast(err.message || 'Kunde inte skapa familj.', 'error');
        } finally {
          btn.disabled = false;
        }
      });
    }

    const inviteForm = container.querySelector('#create-invite-form');
    if (inviteForm) {
      inviteForm.addEventListener('submit', async (e) => {
        e.preventDefault();
        const fd = new FormData(inviteForm);
        const familyId = Number.parseInt(String(fd.get('family_id') || '0'), 10);
        const email = String(fd.get('email') || '').trim();
        const role = String(fd.get('role') || 'FAMILY_ADMIN');

        if (!familyId || !email) return;

        const btn = inviteForm.querySelector('button[type="submit"]');
        btn.disabled = true;
        try {
          await window.MinEkonomiApp.apiFetch('/api/sysadmin/invitations.php', {
            method: 'POST',
            body: { family_id: familyId, email, role },
          });
          inviteForm.querySelector('input[name="email"]').value = '';
          window.MinEkonomiApp.toast(`Inbjudan skickades till ${email}.`, 'success');
          await loadData(container);
        } catch (err) {
          window.MinEkonomiApp.toast(err.message || 'Kunde inte skicka inbjudan.', 'error');
        } finally {
          btn.disabled = false;
        }
      });
    }

    container.querySelectorAll('[data-action="prefill-invite"]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const fid = btn.getAttribute('data-family-id');
        state.selectedFamilyForInvite = fid;
        const select = container.querySelector('#invite-family-select');
        const emailInput = container.querySelector('#invite-email-input');
        if (select) select.value = fid;
        if (emailInput) {
          emailInput.focus();
          emailInput.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
      });
    });

    container.querySelectorAll('[data-action="toggle-family"]').forEach((btn) => {
      btn.addEventListener('click', async () => {
        const fid = Number.parseInt(btn.getAttribute('data-family-id') || '0', 10);
        const nextActive = btn.getAttribute('data-next-active') === '1';
        btn.disabled = true;
        try {
          await window.MinEkonomiApp.apiFetch('/api/sysadmin/families.php', {
            method: 'PATCH',
            body: { id: fid, is_active: nextActive },
          });
          window.MinEkonomiApp.toast(nextActive ? 'Familjen aktiverades.' : 'Familjen inaktiverades.', 'success');
          await loadData(container);
        } catch (err) {
          window.MinEkonomiApp.toast(err.message || 'Kunde inte uppdatera familjestatus.', 'error');
          btn.disabled = false;
        }
      });
    });

    container.querySelectorAll('[data-action="revoke-invite"]').forEach((btn) => {
      btn.addEventListener('click', async () => {
        const id = Number.parseInt(btn.getAttribute('data-invite-id') || '0', 10);
        btn.disabled = true;
        try {
          await window.MinEkonomiApp.apiFetch('/api/sysadmin/invitations.php', {
            method: 'DELETE',
            body: { id },
          });
          window.MinEkonomiApp.toast('Inbjudan återkallades.', 'success');
          await loadData(container);
        } catch (err) {
          window.MinEkonomiApp.toast(err.message || 'Kunde inte återkalla inbjudan.', 'error');
          btn.disabled = false;
        }
      });
    });

    // Flikbyte
    container.querySelectorAll('[data-sysadmin-tab]').forEach((btn) => {
      btn.addEventListener('click', () => {
        state.activeTab = btn.getAttribute('data-sysadmin-tab') || 'tenants';
        render(container);
      });
    });

    // Modalstängning
    container.querySelectorAll('[data-modal-close]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const kind = btn.getAttribute('data-modal-close');
        if (kind === 'promote') state.promoteModal = null;
        if (kind === 'edit') state.editModal = null;
        if (kind === 'import') state.importJsonModal = null;
        if (kind === 'delete') state.deleteModal = null;
        render(container);
      });
    });

    // Befordra familjeprofil -> global mall
    container.querySelectorAll('[data-fp-promote]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const id = Number(btn.getAttribute('data-fp-promote'));
        const fp = state.promotableProfiles.find((x) => Number(x.id) === id);
        if (!fp) return;
        state.promoteModal = {
          sourceProfile: fp,
          sourceName: fp.source_name || '',
          targetDomain: fp.target_domain || 'BANK_TRANSACTIONS',
          jsonText: JSON.stringify(fp.sanitized_profile_json || {}, null, 2),
          overwrite: Boolean(fp.has_global_match),
          deleteSource: false,
          conflictMsg: fp.has_global_match ? `Det finns redan en global mall ("${fp.global_source_name}") med samma formatfingeravtryck.` : '',
          busy: false,
        };
        render(container);
      });
    });

    container.querySelector('#gp-promote-submit')?.addEventListener('click', async () => {
      const m = state.promoteModal;
      if (!m) return;
      const sourceName = (container.querySelector('#gp-promote-name')?.value || '').trim();
      const targetDomain = container.querySelector('#gp-promote-domain')?.value || m.targetDomain;
      const jsonText = container.querySelector('#gp-promote-json')?.value || '{}';
      const overwrite = Boolean(container.querySelector('#gp-promote-overwrite')?.checked);
      const deleteSource = Boolean(container.querySelector('#gp-promote-delete-src')?.checked);

      let parsedJson;
      try {
        parsedJson = JSON.parse(jsonText);
      } catch {
        window.MinEkonomiApp.toast('Ogiltig JSON i profile_json.', 'error');
        return;
      }

      m.sourceName = sourceName;
      m.targetDomain = targetDomain;
      m.jsonText = jsonText;
      m.overwrite = overwrite;
      m.deleteSource = deleteSource;
      m.busy = true;
      render(container);
      try {
        await window.MinEkonomiApp.apiFetch('/api/sysadmin/import-profiles.php', {
          method: 'POST',
          body: {
            action: 'promote',
            source_profile_id: m.sourceProfile.id,
            source_name: sourceName,
            target_domain: targetDomain,
            profile_json: parsedJson,
            overwrite,
            delete_source_family_profile: deleteSource,
          },
        });
        state.promoteModal = null;
        window.MinEkonomiApp.toast(`Global importmall "${sourceName}" publicerades.`, 'success');
        await loadData(container);
      } catch (err) {
        m.busy = false;
        if (err.status === 409) {
          m.conflictMsg = err.message;
          m.overwrite = true;
        } else {
          window.MinEkonomiApp.toast(err.message || 'Kunde inte publicera global mall.', 'error');
        }
        render(container);
      }
    });

    // Redigera global mall
    container.querySelectorAll('[data-gp-edit]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const id = Number(btn.getAttribute('data-gp-edit'));
        const gp = state.globalProfiles.find((x) => Number(x.id) === id);
        if (!gp) return;
        state.editModal = {
          profile: gp,
          sourceName: gp.source_name || '',
          targetDomain: gp.target_domain || 'BANK_TRANSACTIONS',
          isVerified: Boolean(gp.is_verified),
          jsonText: JSON.stringify(gp.profile_json || {}, null, 2),
          busy: false,
        };
        render(container);
      });
    });

    container.querySelector('#gp-edit-submit')?.addEventListener('click', async () => {
      const m = state.editModal;
      if (!m) return;
      const sourceName = (container.querySelector('#gp-edit-name')?.value || '').trim();
      const targetDomain = container.querySelector('#gp-edit-domain')?.value || m.targetDomain;
      const isVerified = Boolean(container.querySelector('#gp-edit-verified')?.checked);
      const jsonText = container.querySelector('#gp-edit-json')?.value || '{}';

      let parsedJson;
      try {
        parsedJson = JSON.parse(jsonText);
      } catch {
        window.MinEkonomiApp.toast('Ogiltig JSON i profile_json.', 'error');
        return;
      }

      m.busy = true;
      render(container);
      try {
        await window.MinEkonomiApp.apiFetch('/api/sysadmin/import-profiles.php', {
          method: 'PATCH',
          body: {
            id: m.profile.id,
            source_name: sourceName,
            target_domain: targetDomain,
            is_verified: isVerified,
            profile_json: parsedJson,
          },
        });
        state.editModal = null;
        window.MinEkonomiApp.toast('Global importmall uppdaterades.', 'success');
        await loadData(container);
      } catch (err) {
        m.busy = false;
        window.MinEkonomiApp.toast(err.message || 'Kunde inte uppdatera mallen.', 'error');
        render(container);
      }
    });

    // Exportera global mall som JSON-fil
    container.querySelectorAll('[data-gp-export]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const id = Number(btn.getAttribute('data-gp-export'));
        const gp = state.globalProfiles.find((x) => Number(x.id) === id);
        if (!gp) return;
        const payload = {
          source_name: gp.source_name,
          file_kind: gp.file_kind,
          target_domain: gp.target_domain,
          format_fingerprint: gp.format_fingerprint,
          profile_json: gp.profile_json,
        };
        const blob = new Blob([JSON.stringify(payload, null, 2)], { type: 'application/json' });
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = `importmall_${String(gp.source_name).toLowerCase().replace(/[^a-z0-9]+/g, '_')}_${String(gp.file_kind).toLowerCase()}.json`;
        document.body.appendChild(a);
        a.click();
        a.remove();
        URL.revokeObjectURL(url);
      });
    });

    // Aktivera/Inaktivera global mall
    container.querySelectorAll('[data-gp-toggle]').forEach((btn) => {
      btn.addEventListener('click', async () => {
        const id = Number(btn.getAttribute('data-gp-toggle'));
        const nextVerified = btn.getAttribute('data-next-verified') === '1';
        btn.disabled = true;
        try {
          await window.MinEkonomiApp.apiFetch('/api/sysadmin/import-profiles.php', {
            method: 'PATCH',
            body: { id, is_verified: nextVerified },
          });
          window.MinEkonomiApp.toast(nextVerified ? 'Global mall aktiverades.' : 'Global mall inaktiverades.', 'success');
          await loadData(container);
        } catch (err) {
          window.MinEkonomiApp.toast(err.message || 'Kunde inte ändra status.', 'error');
          btn.disabled = false;
        }
      });
    });

    // Radera global mall
    container.querySelectorAll('[data-gp-delete]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const id = Number(btn.getAttribute('data-gp-delete'));
        const gp = state.globalProfiles.find((x) => Number(x.id) === id);
        if (!gp) return;
        state.deleteModal = { profile: gp, busy: false };
        render(container);
      });
    });

    container.querySelector('#gp-delete-submit')?.addEventListener('click', async () => {
      const m = state.deleteModal;
      if (!m) return;
      m.busy = true;
      render(container);
      try {
        await window.MinEkonomiApp.apiFetch('/api/sysadmin/import-profiles.php', {
          method: 'DELETE',
          body: { id: m.profile.id },
        });
        state.deleteModal = null;
        window.MinEkonomiApp.toast('Global importmall raderades.', 'success');
        await loadData(container);
      } catch (err) {
        m.busy = false;
        window.MinEkonomiApp.toast(err.message || 'Kunde inte radera mallen.', 'error');
        render(container);
      }
    });

    // Importera JSON-mall
    container.querySelector('#gp-import-json-btn')?.addEventListener('click', () => {
      state.importJsonModal = { jsonText: '', overwrite: false, conflictMsg: '', busy: false };
      render(container);
    });

    container.querySelector('#gp-import-submit')?.addEventListener('click', async () => {
      const m = state.importJsonModal;
      if (!m) return;
      const jsonText = (container.querySelector('#gp-import-textarea')?.value || '').trim();
      const overwrite = Boolean(container.querySelector('#gp-import-overwrite')?.checked);
      let template;
      try {
        template = JSON.parse(jsonText);
      } catch {
        window.MinEkonomiApp.toast('Ogiltig JSON i textfältet.', 'error');
        return;
      }
      m.jsonText = jsonText;
      m.overwrite = overwrite;
      m.busy = true;
      render(container);
      try {
        await window.MinEkonomiApp.apiFetch('/api/sysadmin/import-profiles.php', {
          method: 'POST',
          body: { action: 'import_json', template, overwrite },
        });
        state.importJsonModal = null;
        window.MinEkonomiApp.toast('Global importmall importerades.', 'success');
        await loadData(container);
      } catch (err) {
        m.busy = false;
        if (err.status === 409) {
          m.conflictMsg = err.message;
          m.overwrite = true;
        } else {
          window.MinEkonomiApp.toast(err.message || 'Kunde inte importera JSON-mallen.', 'error');
        }
        render(container);
      }
    });
  }

  return {
    mount(container) {
      loadData(container);
    },
  };
})();
