'use strict';

/**
 * Min Ekonomi — Systemadministrationsvy (/sysadmin)
 * Endast åtkomlig för användare med is_system_admin = true.
 */
window.MinEkonomiSysadmin = (() => {
  const state = {
    families: [],
    invitations: [],
    loading: false,
    selectedFamilyForInvite: '',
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
      const [famRes, invRes] = await Promise.all([
        window.MinEkonomiApp.apiFetch('/api/sysadmin/families.php'),
        window.MinEkonomiApp.apiFetch('/api/sysadmin/invitations.php'),
      ]);
      state.families = famRes.data.families || [];
      state.invitations = invRes.data.invitations || [];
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

  function render(container) {
    const activeFamilies = state.families.filter((f) => f.is_active);
    const pendingInvites = state.invitations.filter((i) => i.status === 'PENDING');
    const totalAiSek = state.families.reduce((acc, f) => acc + Number.parseFloat(f.ai_cost_month_sek || '0'), 0);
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
      </div>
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
  }

  return {
    mount(container) {
      loadData(container);
    },
  };
})();
