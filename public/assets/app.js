'use strict';

/**
 * Min Ekonomi — Huvudapplikation (PC-först SPA i Nordisk Fintech-stil, 0 externa ramverk)
 */
window.MinEkonomiApp = (() => {
  const AUTH_SYNC_CHANNEL = 'min-ekonomi-auth';
  const AUTH_SYNC_STORAGE_KEY = 'minekonomi_auth_sync';

  const state = {
    authenticated: false,
    user: null,
    csrfToken: null,
    appVersion: '',
    sidebarCollapsed: localStorage.getItem('minekonomi_sidebar_collapsed') === '1',
    userMenuOpen: false,
    chatDrawerOpen: false,
    loginPollTimer: null,
    loginCountdownTimer: null,
    authSyncCleanup: null,
  };

  function isStandalonePwa() {
    try {
      const mql = typeof window.matchMedia === 'function'
        ? window.matchMedia('(display-mode: standalone)')
        : null;
      return Boolean((mql && mql.matches) || window.navigator.standalone === true);
    } catch {
      return false;
    }
  }

  function notifyAuthSync(type) {
    const payload = { type, ts: Date.now(), nonce: Math.random() };
    try {
      if (typeof BroadcastChannel === 'function') {
        const ch = new BroadcastChannel(AUTH_SYNC_CHANNEL);
        ch.postMessage(payload);
        ch.close();
      }
    } catch {
      // BroadcastChannel ej tillgänglig
    }
    try {
      localStorage.setItem(AUTH_SYNC_STORAGE_KEY, JSON.stringify(payload));
    } catch {
      // localStorage ej tillgänglig
    }
  }

  function stopLoginTimers() {
    if (state.loginPollTimer !== null) {
      window.clearInterval(state.loginPollTimer);
      state.loginPollTimer = null;
    }
    if (state.loginCountdownTimer !== null) {
      window.clearInterval(state.loginCountdownTimer);
      state.loginCountdownTimer = null;
    }
    if (typeof state.authSyncCleanup === 'function') {
      state.authSyncCleanup();
      state.authSyncCleanup = null;
    }
  }

  const NAV_ITEMS = [
    {
      path: '/',
      label: 'Översikt',
      phase: 'Fas 1.5',
      title: 'Ekonomiöversikt',
      desc: 'Här visas 5 KPI-kort (Nettoförmögenhet, Disponibel likviditet, Periodens resultat vs. budget, Helårsprognos, Investeringar & Sparande), Budget vs. Utfall med 3-nivåers drill-down samt balans- och kontostatus.',
      icon: '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0h6" />',
    },
    {
      path: '/transactions',
      label: 'Transaktioner',
      phase: 'Fas 1.3',
      title: 'Transaktioner & Granskningskö',
      desc: 'Här arbetar du med 4-stegs hybrid kategorisering, snabbgranskning av AI-förslag, tvetydiga leverantörer (Ellevio/Fortum), splittade transaktioner samt extraordinära poster.',
      icon: '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M4 6h16M4 12h16M4 18h10" />',
    },
    {
      path: '/budget',
      label: 'Budget & Prognos',
      phase: 'Fas 1.2',
      title: 'Budget & Helårsprognos',
      desc: 'Här redigerar du familjens 12-månaders budgetmatris, skapar löpande budgetrevideringar (effective_from_month) och följer deterministisk helårsprognos (Zero AI Math).',
      icon: '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M9 17v-2m3 2v-4m3 4v-6m2 10H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />',
    },
    {
      path: '/investments',
      label: 'Investeringar',
      phase: 'Fas 1.4',
      title: 'Investeringsportfölj',
      desc: 'Här följer du familjens investeringskonton (med valfritt 3-läges pensionsfilter), GAV, realiserat/orealiserat resultat, utdelningar och utveckling mot OMXSPI.',
      icon: '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M13 7h8m0 0v8m0-8l-8 8-4-4-6 6" />',
    },
    {
      path: '/pension',
      label: 'Pension',
      phase: 'Fas 2.2',
      title: 'Pensionsöversikt',
      desc: 'Dedikerad "Endast pension"-vy för dina privata pensionskonton och konton med beviljad läsfullmakt (strikt privata som standard).',
      icon: '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z" />',
    },
    {
      path: '/news',
      label: 'Nyheter & Veckobrev',
      phase: 'Fas 2.1c',
      title: 'Nyheter & Veckobrev',
      desc: 'Dagligt AI-nyhetssvep för familjens aktier och makroämnen samt fredags-veckobrev med värderingsmätare och signalöversikt.',
      icon: '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M19 20H5a2 2 0 01-2-2V6a2 2 0 012-2h10a2 2 0 012 2v1m2 13a2 2 0 01-2-2V7m2 13a2 2 0 002-2V9a2 2 0 00-2-2h-2m-4-3H9M7 16h6M7 8h6v4H7V8z" />',
    },
    {
      path: '/import',
      label: 'Import & Avstämning',
      phase: 'v2.2',
      title: 'Import & Avstämning',
      desc: 'Enhetlig tvåspårsimport för bank, Avanza, pension och kontosaldon (CSV/Excel med formatprofiler + PDF/skärmdumpar med AI-extraktion och bcmath-saldokontroll), karantän och rollback.',
      icon: '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12" />',
    },
    {
      path: '/chat',
      label: 'AI-Chatt',
      phase: 'v1.0',
      title: 'AI-Chatt & Analys',
      desc: 'Ställ frågor om familjens budget, kassaflöde, konton och investeringar baserat på deterministiskt beräknade nyckeltal.',
      icon: '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M8 10h.01M12 10h.01M16 10h.01M9 16H5a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v8a2 2 0 01-2 2h-5l-5 5v-5z" />',
    },
    {
      path: '/admin',
      label: 'Inställningar',
      phase: 'Fas 1.1 – 1.2',
      title: 'Inställningar & Familjekonton',
      desc: 'Hantera din sessionstimeout redan idag. I Fas 1.2 tillkommer kontoregister (6 kontoklasser med AES-256-GCM-krypterade kontonummer), kategoriträd, regler och inbjudan av familjemedlemmar.',
      icon: '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z" /><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />',
    },
  ];

  function escapeHtml(val) {
    return String(val ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  function toast(message, type = 'info') {
    const container = document.getElementById('toast-container');
    if (!container) return;

    const styles = {
      success: 'border-emerald-200 bg-emerald-50 text-emerald-900',
      error: 'border-rose-200 bg-rose-50 text-rose-900',
      info: 'border-slate-200 bg-white text-slate-800',
    };
    const el = document.createElement('div');
    el.className = `pointer-events-auto rounded-lg border px-4 py-3 text-sm shadow-sm transition-opacity duration-200 ${styles[type] || styles.info}`;
    el.textContent = message;
    container.appendChild(el);

    setTimeout(() => {
      el.classList.add('opacity-0');
      setTimeout(() => el.remove(), 220);
    }, 4200);
  }

  async function refreshCsrfToken() {
    try {
      const res = await fetch('/api/auth/me.php', {
        method: 'GET',
        credentials: 'same-origin',
        cache: 'no-store',
        headers: { Accept: 'application/json' },
      });
      const payload = await res.json();
      const fresh = payload?.data?.csrf_token || payload?.csrf_token || '';
      if (fresh && typeof fresh === 'string') {
        state.csrfToken = fresh;
        return fresh;
      }
    } catch {
      // Ignorera och låt ursprungliga anropet kasta fel
    }
    return '';
  }

  function isCsrfMismatch(status, payload) {
    if (status !== 403 || !payload || typeof payload !== 'object') return false;
    const code = String(payload?.error?.code || '').toUpperCase();
    const msg = String(payload?.error?.message || '');
    return code.includes('CSRF') || /csrf/i.test(msg);
  }

  async function apiFetch(url, options = {}) {
    const method = (options.method || 'GET').toUpperCase();
    const isMutating = ['POST', 'PUT', 'PATCH', 'DELETE'].includes(method);

    const sendOnce = async (token) => {
      const isFormData = typeof FormData !== 'undefined' && options.body instanceof FormData;
      const headers = {
        Accept: 'application/json',
        ...(options.headers || {}),
      };
      if (options.body !== undefined && !isFormData) {
        headers['Content-Type'] = 'application/json';
      }
      if (token && isMutating) {
        headers['X-CSRF-Token'] = token;
      }
      const res = await fetch(url, {
        method,
        headers,
        credentials: 'same-origin',
        signal: options.signal,
        body: options.body !== undefined ? (isFormData ? options.body : JSON.stringify(options.body)) : undefined,
      });
      let payload = null;
      try {
        payload = await res.json();
      } catch {
        throw new Error(`Oväntat serversvar (HTTP ${res.status}).`);
      }
      return { res, payload };
    };

    let { res, payload } = await sendOnce(state.csrfToken);

    // CSRF auto-heal: exakt 1 retry med färsk token vid 403 CSRF-mismatch
    if (isMutating && isCsrfMismatch(res.status, payload)) {
      const freshToken = await refreshCsrfToken();
      if (freshToken) {
        ({ res, payload } = await sendOnce(freshToken));
      }
    }

    if (!res.ok || !payload || payload.ok === false) {
      if (res.status === 401 && state.authenticated) {
        clearClientSessionState();
        navigate('/login', true);
      }
      const baseMsg = payload?.error?.message || `Begäran misslyckades (HTTP ${res.status}).`;
      const msg = payload?.error?.error_id ? `${baseMsg} (Fel-ID: ${payload.error.error_id})` : baseMsg;
      const error = new Error(msg);
      error.code = payload?.error?.code || 'REQUEST_FAILED';
      error.errorId = payload?.error?.error_id || null;
      error.status = res.status;
      throw error;
    }

    return payload;
  }

  async function apiUpload(url, formData) {
    const sendOnce = async (token) => {
      const headers = { Accept: 'application/json' };
      if (token) {
        headers['X-CSRF-Token'] = token;
      }
      const res = await fetch(url, {
        method: 'POST',
        headers,
        credentials: 'same-origin',
        body: formData,
      });
      let payload = null;
      try {
        payload = await res.json();
      } catch {
        throw new Error(`Oväntat serversvar vid filuppladdning (HTTP ${res.status}).`);
      }
      return { res, payload };
    };

    let { res, payload } = await sendOnce(state.csrfToken);

    if (isCsrfMismatch(res.status, payload)) {
      const freshToken = await refreshCsrfToken();
      if (freshToken) {
        ({ res, payload } = await sendOnce(freshToken));
      }
    }

    if (!res.ok || !payload || payload.ok === false) {
      if (res.status === 401 && state.authenticated) {
        clearClientSessionState();
        navigate('/login', true);
      }
      const baseMsg = payload?.error?.message || `Filuppladdning misslyckades (HTTP ${res.status}).`;
      const msg = payload?.error?.error_id ? `${baseMsg} (Fel-ID: ${payload.error.error_id})` : baseMsg;
      const error = new Error(msg);
      error.code = payload?.error?.code || 'UPLOAD_FAILED';
      error.errorId = payload?.error?.error_id || null;
      error.status = res.status;
      throw error;
    }

    return payload;
  }

  function hasMobilePreviewParam() {
    return new URLSearchParams(window.location.search).get('view') === 'mobile';
  }

  function isMobileMode() {
    if (hasMobilePreviewParam()) return true;
    return window.innerWidth < 768;
  }

  function currentPath() {
    return window.location.pathname || '/';
  }

  function navigate(path, replace = false) {
    state.userMenuOpen = false;
    state.chatDrawerOpen = false;
    let target = path;
    if (hasMobilePreviewParam() && typeof target === 'string' && !target.includes('view=mobile') && !target.startsWith('/login') && !target.startsWith('/invite')) {
      target += (target.includes('?') ? '&' : '?') + 'view=mobile';
    }
    if (replace) {
      window.history.replaceState({}, '', target);
    } else if (window.location.pathname + window.location.search !== target) {
      window.history.pushState({}, '', target);
    }
    renderRoute();
  }

  function clearClientCaches() {
    try {
      if (navigator.serviceWorker && navigator.serviceWorker.controller) {
        navigator.serviceWorker.controller.postMessage({ type: 'CLEAR_CACHES' });
      }
    } catch {
      // Ignorera SW-meddelandefel
    }
  }

  function clearClientSessionState() {
    state.authenticated = false;
    state.user = null;
    state.csrfToken = null;
    state.userMenuOpen = false;
    state.chatDrawerOpen = false;
    window.MinEkonomiMobile?.clearState?.();
    window.MinEkonomiChat?.clearState?.();
    window.MinEkonomiGuide?.clearState?.();
    clearClientCaches();
  }

  function registerServiceWorkerIfAllowed() {
    const path = currentPath();
    if (!state.authenticated || path === '/login' || path === '/login/verify' || path === '/invite') {
      return;
    }
    if ('serviceWorker' in navigator) {
      navigator.serviceWorker.register('/sw.js', { scope: '/' }).catch(() => {
        // SW är progressiv förbättring; tyst fallback
      });
    }
  }

  async function logout() {
    try {
      await apiFetch('/api/auth/logout.php', { method: 'POST' });
    } catch {
      // Ignorera eventuellt utgången session vid utloggning
    }
    clearClientSessionState();
    toast('Du har loggats ut.', 'info');
    navigate('/login', true);
  }

  function roleLabel(user) {
    if (!user) return '';
    if (user.family_role === 'FAMILY_ADMIN') return 'Familjeadministratör';
    if (user.family_role === 'FAMILY_MEMBER') return 'Familjemedlem';
    if (user.is_system_admin) return 'Systemadministratör';
    return 'Användare';
  }

  function renderLoginView() {
    stopLoginTimers();
    const params = new URLSearchParams(window.location.search);
    const urlToken = (params.get('token') || '').trim();
    const app = document.getElementById('app');

    document.title = 'Logga in – Min Ekonomi';

    const renderFrame = (innerHtml) => {
      app.innerHTML = `
        <div class="flex min-h-screen flex-col items-center justify-center bg-slate-50 px-4 py-12">
          <div class="w-full max-w-md">
            <div class="mb-6 text-center">
              <img src="/assets/icons/logo-mark.png?v=2.3.5" alt="Min Ekonomi" class="mx-auto mb-3 h-14 w-14 rounded-2xl object-contain">
              <h1 class="text-2xl font-semibold tracking-tight text-slate-900">Min Ekonomi</h1>
            </div>
            <div class="rounded-xl border border-slate-200 bg-white p-7">
              ${innerHtml}
            </div>
            <p class="mt-5 text-center text-xs text-slate-400">
              Endast inbjudna familjer kan logga in. Kontakta din familje- eller systemadministratör vid behov.
            </p>
            ${
              state.appVersion
                ? `<p class="mt-2 text-center text-xs text-slate-400 tabular-nums">Min Ekonomi v${escapeHtml(state.appVersion)}</p>`
                : ''
            }
          </div>
        </div>
      `;
    };

    const showEmailForm = (prefillEmail = '') => {
      stopLoginTimers();
      renderFrame(`
        <div>
          <h2 class="text-lg font-semibold text-slate-900">Logga in</h2>
          <p class="mt-1 text-sm text-slate-500">Ange den e-postadress som är registrerad för ditt konto i Min Ekonomi.</p>

          <form id="request-link-form" class="mt-5 space-y-4">
            <div>
              <label for="login-email" class="block text-xs font-medium uppercase tracking-wider text-slate-600">E-postadress</label>
              <input
                id="login-email"
                name="email"
                type="email"
                required
                autocomplete="email"
                inputmode="email"
                value="${escapeHtml(prefillEmail)}"
                placeholder="namn@exempel.se"
                class="mt-1.5 block min-h-[44px] w-full rounded-lg border border-slate-300 bg-white px-3.5 py-2.5 text-sm text-slate-900 placeholder:text-slate-400 focus:border-teal-600 focus:outline-none focus:ring-2 focus:ring-teal-600/20"
              >
              <p class="mt-1.5 text-xs text-slate-500">Vi skickar en engångslänk till din e-post — inget lösenord behövs.</p>
            </div>
            <div id="request-link-error" class="hidden rounded-lg border border-rose-200 bg-rose-50 px-3.5 py-2.5 text-sm text-rose-800" role="alert"></div>
            <button
              type="submit"
              class="min-h-[44px] w-full rounded-lg bg-teal-700 px-4 py-2.5 text-sm font-semibold text-white hover:bg-teal-800 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600 focus-visible:ring-offset-1"
            >
              Skicka inloggningslänk
            </button>
          </form>
        </div>
      `);

      const form = document.getElementById('request-link-form');
      const emailInput = document.getElementById('login-email');
      const errorBox = document.getElementById('request-link-error');
      window.setTimeout(() => emailInput?.focus(), 30);

      form?.addEventListener('submit', async (e) => {
        e.preventDefault();
        const email = emailInput.value.trim();
        const btn = form.querySelector('button[type="submit"]');
        errorBox.classList.add('hidden');
        if (!email) {
          errorBox.textContent = 'Ange din e-postadress.';
          errorBox.classList.remove('hidden');
          emailInput.focus();
          return;
        }
        btn.disabled = true;
        btn.textContent = 'Skickar länk…';

        try {
          const standalone = isStandalonePwa();
          const res = await apiFetch('/api/auth/request-link.php', {
            method: 'POST',
            body: {
              email,
              is_standalone: standalone,
              client_mode: standalone ? 'pwa' : 'browser',
            },
          });
          const d = res.data || {};
          showWaitingView(
            email,
            d.poll_token || '',
            String(d.verification_code || ''),
            Number(d.expires_in || 900),
            d.message || ''
          );
        } catch (err) {
          errorBox.textContent = err.message || 'Kunde inte skicka inloggningslänk.';
          errorBox.classList.remove('hidden');
          btn.disabled = false;
          btn.textContent = 'Skicka inloggningslänk';
        }
      });
    };

    const showWaitingView = (email, pollToken, verificationCode, expiresInSeconds, infoMessage) => {
      stopLoginTimers();
      let remainingSeconds = Math.max(0, Number(expiresInSeconds) || 900);
      const formatTimer = (sec) => {
        const m = Math.floor(sec / 60);
        const s = sec % 60;
        return `${String(m).padStart(2, '0')}:${String(s).padStart(2, '0')}`;
      };

      renderFrame(`
        <div class="space-y-5">
          <div>
            <h2 class="text-lg font-semibold text-slate-900">Kontrollera din inkorg</h2>
            <p class="mt-1 text-sm text-slate-600">${escapeHtml(infoMessage || `Vi har skickat en inloggningslänk till ${email}.`)}</p>
          </div>

          <div class="rounded-xl border border-teal-200 bg-teal-50/70 p-4 text-center" aria-label="Kontrollkod ${escapeHtml(verificationCode)}">
            <div class="text-xs font-semibold uppercase tracking-wider text-teal-700">KONTROLLKOD</div>
            <div class="mt-1 text-4xl font-bold tracking-[0.16em] text-slate-900 tabular-nums">${escapeHtml(verificationCode)}</div>
            <p class="mt-1.5 text-xs text-slate-600">Om du öppnar länken på en annan enhet kontrollerar du att koden stämmer.</p>
          </div>

          <div id="login-poll-status" class="flex items-center justify-center gap-2 text-sm text-slate-600" role="status">
            <span class="h-2.5 w-2.5 animate-pulse rounded-full bg-teal-600" aria-hidden="true"></span>
            <span>Väntar på godkännande från länken i mejlet…</span>
          </div>

          <p class="text-center text-xs text-slate-500">
            Länken är giltig i <span id="login-countdown" class="font-semibold tabular-nums">${formatTimer(remainingSeconds)}</span> min.
          </p>

          <button
            type="button"
            id="login-other-email-btn"
            class="min-h-[44px] w-full rounded-lg border border-slate-300 bg-white px-4 py-2.5 text-sm font-medium text-slate-700 hover:bg-slate-50"
          >
            Använd en annan e-postadress
          </button>
        </div>
      `);

      const statusRow = document.getElementById('login-poll-status');
      const timerLabel = document.getElementById('login-countdown');

      document.getElementById('login-other-email-btn')?.addEventListener('click', () => {
        showEmailForm(email);
      });

      const showPollMessage = (msg) => {
        stopLoginTimers();
        if (statusRow) {
          statusRow.innerHTML = `<span class="text-center text-xs font-medium text-amber-800">${escapeHtml(msg)}</span>`;
        }
      };

      const finishAuthenticatedLogin = (user, csrfToken) => {
        stopLoginTimers();
        state.authenticated = true;
        state.user = user;
        state.csrfToken = csrfToken;
        registerServiceWorkerIfAllowed();
        toast(`Välkommen tillbaka, ${user.display_name || user.email}!`, 'success');
        const landing = state.user.is_system_admin && !state.user.active_family_id ? '/sysadmin' : '/';
        navigate(landing, true);
      };

      let sessionCheckInFlight = false;
      const checkExistingSession = async () => {
        if (sessionCheckInFlight || state.authenticated) return false;
        sessionCheckInFlight = true;
        try {
          const meRes = await apiFetch('/api/auth/me.php');
          const md = meRes.data || {};
          if (md.authenticated && md.user) {
            finishAuthenticatedLogin(md.user, md.csrf_token);
            return true;
          }
        } catch {
          // Tyst fallback till polling
        } finally {
          sessionCheckInFlight = false;
        }
        return false;
      };

      let pollInFlight = false;
      const checkPoll = async () => {
        if (!pollToken || pollInFlight || state.authenticated) return;
        pollInFlight = true;
        try {
          const res = await apiFetch('/api/auth/poll-login.php', {
            method: 'POST',
            body: { poll_token: pollToken },
          });
          const d = res.data || {};
          if (d.status === 'authenticated' && d.user) {
            notifyAuthSync('login_completed');
            finishAuthenticatedLogin(d.user, d.csrf_token);
            return;
          }
          if (d.status === 'completed_elsewhere' || d.status === 'consumed') {
            showPollMessage(d.message || 'Inloggningen slutfördes på den andra enheten. Begär en ny länk för att logga in här.');
            return;
          }
          if (d.status === 'expired') {
            showPollMessage('Inloggningslänken har gått ut. Begär en ny länk nedan.');
          }
        } catch {
          // Tillfälligt nätverksfel — fortsätt polla tyst
        } finally {
          pollInFlight = false;
        }
      };

      const handleAuthSyncEvent = (data) => {
        if (!data || typeof data !== 'object' || state.authenticated) return;
        if (data.type === 'magic_link_approved') {
          checkPoll();
        } else if (data.type === 'login_completed') {
          checkExistingSession().then((ok) => {
            if (!ok) checkPoll();
          });
        }
      };

      let authChannel = null;
      try {
        if (typeof BroadcastChannel === 'function') {
          authChannel = new BroadcastChannel(AUTH_SYNC_CHANNEL);
          authChannel.addEventListener('message', (ev) => handleAuthSyncEvent(ev?.data));
        }
      } catch {
        authChannel = null;
      }
      const onStorageSync = (ev) => {
        if (ev.key !== AUTH_SYNC_STORAGE_KEY || !ev.newValue) return;
        try {
          handleAuthSyncEvent(JSON.parse(ev.newValue));
        } catch {
          // Ignorera ogiltig synkpayload
        }
      };
      window.addEventListener('storage', onStorageSync);
      state.authSyncCleanup = () => {
        if (authChannel) {
          try {
            authChannel.close();
          } catch {
            // Ignorera
          }
          authChannel = null;
        }
        window.removeEventListener('storage', onStorageSync);
      };

      state.loginPollTimer = window.setInterval(checkPoll, 2500);
      state.loginCountdownTimer = window.setInterval(() => {
        remainingSeconds = Math.max(0, remainingSeconds - 1);
        if (timerLabel) timerLabel.textContent = formatTimer(remainingSeconds);
        if (remainingSeconds <= 0) {
          showPollMessage('Inloggningslänken har gått ut. Begär en ny länk nedan.');
        }
      }, 1000);
    };

    const showVerifyView = async (token) => {
      stopLoginTimers();
      const backToRequest = () => {
        window.history.replaceState({}, '', '/login');
        showEmailForm();
      };

      renderFrame(`
        <div class="flex items-center justify-center gap-3 py-4">
          <div class="h-6 w-6 animate-spin rounded-full border-2 border-slate-200 border-t-teal-700" role="status"></div>
          <p class="text-sm text-slate-600">Kontrollerar inloggningslänken…</p>
        </div>
      `);

      let check;
      try {
        const viewerStandalone = isStandalonePwa();
        const res = await apiFetch('/api/auth/verify-inspect.php', {
          method: 'POST',
          body: {
            token,
            is_standalone: viewerStandalone,
            client_mode: viewerStandalone ? 'pwa' : 'browser',
          },
        });
        check = res.data || {};
      } catch (err) {
        renderFrame(`
          <div class="space-y-4 text-center">
            <h2 class="text-base font-semibold text-rose-700">Kunde inte verifiera länken</h2>
            <p class="text-sm text-slate-600">${escapeHtml(err.message || 'Ett fel uppstod.')}</p>
            <button type="button" id="verify-retry-btn" class="min-h-[44px] w-full rounded-lg bg-teal-700 px-4 py-2.5 text-sm font-semibold text-white hover:bg-teal-800">
              Gå till inloggning
            </button>
          </div>
        `);
        document.getElementById('verify-retry-btn')?.addEventListener('click', backToRequest);
        return;
      }

      if (!check.valid) {
        renderFrame(`
          <div class="space-y-4 text-center">
            <h2 class="text-base font-semibold text-rose-700">Länken kan inte användas</h2>
            <p class="text-sm text-slate-600">${escapeHtml(check.message || 'Inloggningslänken är ogiltig eller har gått ut.')}</p>
            <button type="button" id="verify-retry-btn" class="min-h-[44px] w-full rounded-lg bg-teal-700 px-4 py-2.5 text-sm font-semibold text-white hover:bg-teal-800">
              Begär en ny inloggningslänk
            </button>
          </div>
        `);
        document.getElementById('verify-retry-btn')?.addEventListener('click', backToRequest);
        return;
      }

      const completeHere = async () => {
        renderFrame(`
          <div class="flex items-center justify-center gap-3 py-4">
            <div class="h-6 w-6 animate-spin rounded-full border-2 border-slate-200 border-t-teal-700" role="status"></div>
            <p class="text-sm text-slate-600">Loggar in i Min Ekonomi…</p>
          </div>
        `);
        try {
          const res = await apiFetch('/api/auth/verify.php', {
            method: 'POST',
            body: { token, mode: 'login_here' },
          });
          state.authenticated = true;
          state.user = res.data.user;
          state.csrfToken = res.data.csrf_token;
          notifyAuthSync('login_completed');
          registerServiceWorkerIfAllowed();
          toast('Inloggning lyckades.', 'success');
          const landing = state.user.is_system_admin && !state.user.active_family_id ? '/sysadmin' : '/';
          navigate(landing, true);
        } catch (err) {
          renderFrame(`
            <div class="space-y-4 text-center">
              <h2 class="text-base font-semibold text-rose-700">Inloggningen misslyckades</h2>
              <p class="text-sm text-slate-600">${escapeHtml(err.message || 'Länken har gått ut.')}</p>
              <button type="button" id="verify-retry-btn" class="min-h-[44px] w-full rounded-lg bg-teal-700 px-4 py-2.5 text-sm font-semibold text-white hover:bg-teal-800">
                Gå till inloggning
              </button>
            </div>
          `);
          document.getElementById('verify-retry-btn')?.addEventListener('click', backToRequest);
        }
      };

      // Samma webbläsare (initiator-cookie matchar och inte PWA öppnad i vanlig flik) -> logga in direkt
      if (!check.requires_approval && check.same_browser) {
        await completeHere();
        return;
      }

      // Annan enhet (Cross-Device) eller Desktop PWA öppnad i vanlig webbläsarflik -> 1-klicks godkännande
      const deviceName = check.request_device_label || check.device_name || 'Okänd enhet';
      const verificationCode = String(check.control_code || check.verification_code || '');
      const requestedFromPwa = Boolean(check.requested_from_pwa);

      renderFrame(`
        <div class="space-y-5">
          <div>
            <h2 class="text-lg font-semibold text-slate-900">Godkänn inloggning</h2>
            <p class="mt-1 text-sm text-slate-600">En inloggning begärdes från <strong>${escapeHtml(deviceName)}</strong>.</p>
          </div>

          <div class="rounded-xl border border-teal-200 bg-teal-50/70 p-4 text-center" aria-label="Kontrollkod ${escapeHtml(verificationCode)}">
            <div class="text-xs font-semibold uppercase tracking-wider text-teal-700">KONTROLLKOD</div>
            <div class="mt-1 text-4xl font-bold tracking-[0.16em] text-slate-900 tabular-nums">${escapeHtml(verificationCode)}</div>
            <p class="mt-1.5 text-xs text-slate-600">Kontrollera att koden stämmer med skärmen där du loggar in.</p>
          </div>

          <div class="space-y-2.5">
            <button
              type="button"
              id="approve-cross-device-btn"
              class="min-h-[48px] w-full rounded-lg bg-teal-700 px-4 py-2.5 text-sm font-semibold text-white hover:bg-teal-800"
            >
              Godkänn inloggning
            </button>
            <button
              type="button"
              id="login-here-instead-btn"
              class="min-h-[44px] w-full rounded-lg px-4 py-2 text-xs font-medium text-slate-500 hover:bg-slate-50 hover:text-teal-700"
            >
              Logga in på den här enheten istället
            </button>
          </div>
        </div>
      `);

      const approveBtn = document.getElementById('approve-cross-device-btn');
      const hereBtn = document.getElementById('login-here-instead-btn');

      approveBtn?.addEventListener('click', async () => {
        approveBtn.disabled = true;
        if (hereBtn) hereBtn.disabled = true;
        approveBtn.textContent = 'Godkänner…';
        try {
          const res = await apiFetch('/api/auth/verify.php', {
            method: 'POST',
            body: { token, mode: 'approve_remote' },
          });
          notifyAuthSync('magic_link_approved');

          const alreadyAuthHere = Boolean(state.authenticated);
          if (requestedFromPwa) {
            renderFrame(`
              <div class="space-y-4 text-center py-2">
                <div class="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-emerald-50 text-xl font-bold text-emerald-700 border border-emerald-200">✓</div>
                <h2 class="text-lg font-semibold text-slate-900">✓ Inloggningen är godkänd!</h2>
                <p class="text-sm text-slate-600">Du kan nu stänga det här fönstret och återgå till Min Ekonomi-appen.</p>
                <div class="pt-1 space-y-1.5">
                  <button
                    type="button"
                    id="open-in-browser-after-approve-btn"
                    class="min-h-[40px] w-full rounded-lg px-4 py-2 text-xs font-medium text-slate-500 hover:bg-slate-50 hover:text-teal-700"
                  >
                    Öppna i webbläsaren istället
                  </button>
                </div>
              </div>
            `);
            const openBrowserBtn = document.getElementById('open-in-browser-after-approve-btn');
            openBrowserBtn?.addEventListener('click', async () => {
              openBrowserBtn.disabled = true;
              openBrowserBtn.textContent = 'Öppnar…';
              const tryAttach = async () => {
                const meRes = await apiFetch('/api/auth/me.php');
                const md = meRes.data || {};
                if (md.authenticated && md.user) {
                  state.authenticated = true;
                  state.user = md.user;
                  state.csrfToken = md.csrf_token;
                  registerServiceWorkerIfAllowed();
                  const landing = state.user.is_system_admin && !state.user.active_family_id ? '/sysadmin' : '/';
                  navigate(landing, true);
                  return true;
                }
                return false;
              };
              try {
                if (await tryAttach()) return;
                await new Promise((r) => window.setTimeout(r, 700));
                if (await tryAttach()) return;
              } catch {
                // Fallback nedan
              }
              toast('Öppna Min Ekonomi-appen eller begär en ny länk för webbläsaren.', 'info');
              backToRequest();
            });
          } else {
            renderFrame(`
              <div class="space-y-4 text-center py-2">
                <div class="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-emerald-50 text-xl font-bold text-emerald-700 border border-emerald-200">✓</div>
                <h2 class="text-lg font-semibold text-slate-900">✓ Inloggningen är godkänd!</h2>
                <p class="text-sm text-slate-600">${escapeHtml(res.data?.message || 'Du kan nu stänga det här fönstret och återgå till den andra enheten.')}</p>
                ${alreadyAuthHere ? '<a href="/" data-spa-link class="mt-2 inline-flex min-h-[42px] items-center justify-center rounded-lg border border-slate-200 bg-slate-50 px-4 text-xs font-semibold text-teal-800 hover:bg-slate-100">Tillbaka till Min Ekonomi</a>' : ''}
              </div>
            `);
          }
        } catch (err) {
          toast(err.message || 'Kunde inte godkänna inloggningen.', 'error');
          approveBtn.disabled = false;
          if (hereBtn) hereBtn.disabled = false;
          approveBtn.textContent = 'Godkänn inloggning';
        }
      });

      hereBtn?.addEventListener('click', () => {
        completeHere();
      });
    };

    if (urlToken) {
      showVerifyView(urlToken);
    } else {
      showEmailForm();
    }
  }

  async function renderInviteView() {
    const params = new URLSearchParams(window.location.search);
    const token = (params.get('token') || '').trim();
    const app = document.getElementById('app');

    document.title = 'Acceptera inbjudan – Min Ekonomi';

    app.innerHTML = `
      <div class="flex min-h-screen flex-col items-center justify-center bg-slate-50 px-4 py-12">
        <div class="w-full max-w-md">
          <div class="mb-6 text-center">
            <img src="/assets/icons/logo-mark.png?v=2.3.5" alt="Min Ekonomi" class="mx-auto mb-3 h-14 w-14 rounded-2xl object-contain">
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">Min Ekonomi</h1>
            <p class="mt-1 text-sm text-slate-600">Familjeinbjudan</p>
          </div>
          <div id="invite-card" class="rounded-xl border border-slate-200 bg-white p-7">
            <div class="animate-pulse space-y-3">
              <div class="h-5 w-40 rounded bg-slate-200"></div>
              <div class="h-4 w-full rounded bg-slate-100"></div>
              <div class="h-10 w-full rounded bg-slate-100"></div>
            </div>
          </div>
        </div>
      </div>
    `;

    const card = document.getElementById('invite-card');
    if (!token) {
      card.innerHTML = `
        <h2 class="text-base font-semibold text-rose-700">Ogiltig inbjudningslänk</h2>
        <p class="mt-2 text-sm text-slate-600">Länken saknar en inbjudningstoken. Öppna den fullständiga länken från e-postmeddelandet.</p>
        <a href="/login" data-spa-link class="mt-5 inline-flex items-center rounded-lg bg-teal-700 px-4 py-2 text-sm font-medium text-white hover:bg-teal-800">Gå till inloggning</a>
      `;
      return;
    }

    try {
      const res = await apiFetch(`/api/auth/accept-invite.php?token=${encodeURIComponent(token)}`);
      const info = res.data;
      const roleText = info.role === 'FAMILY_ADMIN' ? 'Familjeadministratör' : 'Familjemedlem';

      card.innerHTML = `
        <div class="inline-flex items-center rounded-full border border-teal-200 bg-teal-50 px-2.5 py-0.5 text-xs font-medium text-teal-800">
          ${escapeHtml(roleText)}
        </div>
        <h2 class="mt-3 text-lg font-semibold text-slate-900">Välkommen till ${escapeHtml(info.family_name)}</h2>
        <p class="mt-1.5 text-sm text-slate-600">
          Inbjudan gäller <span class="font-medium text-slate-800">${escapeHtml(info.email_masked)}</span> och löper ut <span class="tabular-nums">${escapeHtml(String(info.expires_at).slice(0, 16))}</span>.
        </p>

        <form id="accept-invite-form" class="mt-5 space-y-4">
          <div>
            <label for="invite-display-name" class="block text-xs font-medium uppercase tracking-wider text-slate-600">Ditt namn</label>
            <input
              id="invite-display-name"
              name="display_name"
              type="text"
              required
              minlength="2"
              maxlength="120"
              value="${escapeHtml(info.existing_display_name || '')}"
              placeholder="Förnamn Efternamn"
              class="mt-1.5 block w-full rounded-lg border border-slate-300 bg-white px-3.5 py-2.5 text-sm text-slate-900 focus:border-teal-600 focus:outline-none focus:ring-2 focus:ring-teal-600/20"
            >
          </div>
          <div id="invite-error" class="hidden rounded-lg border border-rose-200 bg-rose-50 px-3.5 py-2.5 text-sm text-rose-800"></div>
          <button
            type="submit"
            class="w-full rounded-lg bg-teal-700 px-4 py-2.5 text-sm font-semibold text-white hover:bg-teal-800 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600"
          >
            Acceptera inbjudan &amp; logga in
          </button>
        </form>
      `;

      document.getElementById('accept-invite-form')?.addEventListener('submit', async (e) => {
        e.preventDefault();
        const displayName = document.getElementById('invite-display-name').value.trim();
        const errBox = document.getElementById('invite-error');
        const btn = e.target.querySelector('button[type="submit"]');
        btn.disabled = true;
        errBox.classList.add('hidden');

        try {
          const postRes = await apiFetch('/api/auth/accept-invite.php', {
            method: 'POST',
            body: { token, display_name: displayName },
          });
          state.authenticated = true;
          state.user = postRes.data.user;
          state.csrfToken = postRes.data.csrf_token;
          toast(`Du är nu ansluten till ${info.family_name}.`, 'success');
          navigate('/', true);
        } catch (err) {
          errBox.textContent = err.message || 'Kunde inte acceptera inbjudan.';
          errBox.classList.remove('hidden');
        } finally {
          btn.disabled = false;
        }
      });
    } catch (err) {
      card.innerHTML = `
        <h2 class="text-base font-semibold text-rose-700">Inbjudan kan inte användas</h2>
        <p class="mt-2 text-sm text-slate-600">${escapeHtml(err.message || 'Inbjudningslänken är ogiltig eller har löpt ut.')}</p>
        <a href="/login" data-spa-link class="mt-5 inline-flex items-center rounded-lg bg-teal-700 px-4 py-2 text-sm font-medium text-white hover:bg-teal-800">Gå till inloggning</a>
      `;
    }
  }

  function renderPlaceholderView(container, navItem) {
    const isAdminRoute = navItem.path === '/admin';
    const user = state.user;

    const sessionCard = isAdminRoute
      ? `
        <section class="mt-5 rounded-xl border border-slate-200 bg-white p-6">
          <h2 class="text-base font-semibold text-slate-800">Säkerhet &amp; inaktivitetstimeout</h2>
          <p class="mt-1 text-sm text-slate-500">Välj hur länge din inloggning hålls aktiv utan aktivitet (15–480 minuter).</p>
          <form id="admin-timeout-form" class="mt-4 flex flex-wrap items-end gap-3">
            <div>
              <label for="admin-timeout-select" class="block text-xs font-medium uppercase tracking-wider text-slate-500">Sessionstimeout</label>
              <select id="admin-timeout-select" name="idle_timeout_minutes" class="mt-1.5 rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm tabular-nums text-slate-900 focus:border-teal-600 focus:outline-none focus:ring-2 focus:ring-teal-600/20">
                ${[15, 30, 60, 120, 240, 480]
                  .map(
                    (m) =>
                      `<option value="${m}" ${user.idle_timeout_minutes === m ? 'selected' : ''}>${m} minuter${m === 120 ? ' (standard)' : ''}</option>`
                  )
                  .join('')}
              </select>
            </div>
            <button type="submit" class="rounded-lg bg-teal-700 px-4 py-2 text-sm font-medium text-white hover:bg-teal-800 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600">
              Spara timeout
            </button>
          </form>
        </section>
      `
      : '';

    const noFamilyNotice =
      !user.active_family_id && user.is_system_admin
        ? `
        <div class="mb-5 flex items-center justify-between rounded-xl border border-amber-200 bg-amber-50 px-5 py-3.5 text-sm text-amber-900">
          <span>Du är inloggad som <strong>Systemadministratör</strong> utan kopplad familj ännu. Skapa en familj och bjud in en familjeadministratör i Systemadmin-panelen.</span>
          <a href="/sysadmin" data-spa-link class="shrink-0 ml-4 rounded-lg bg-slate-900 px-3 py-1.5 text-xs font-medium text-white hover:bg-slate-800">Öppna Systemadmin →</a>
        </div>
      `
        : '';

    container.innerHTML = `
      ${noFamilyNotice}
      <div class="rounded-xl border border-slate-200 bg-white p-10 text-center">
        <div class="mx-auto flex h-12 w-12 items-center justify-center rounded-xl bg-teal-50 text-teal-700 border border-teal-100">
          <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">${navItem.icon}</svg>
        </div>
        <div class="mt-4 inline-flex items-center rounded-full border border-slate-200 bg-slate-50 px-2.5 py-0.5 text-xs font-medium text-slate-600">
          Planerad leverans: ${escapeHtml(navItem.phase)}
        </div>
        <h2 class="mt-3 text-lg font-semibold text-slate-900">${escapeHtml(navItem.title)}</h2>
        <p class="mx-auto mt-2 max-w-xl text-sm leading-relaxed text-slate-600">${escapeHtml(navItem.desc)}</p>
      </div>
      ${sessionCard}
    `;

    if (isAdminRoute) {
      const form = container.querySelector('#admin-timeout-form');
      form?.addEventListener('submit', async (e) => {
        e.preventDefault();
        const val = Number.parseInt(document.getElementById('admin-timeout-select').value, 10);
        const btn = form.querySelector('button[type="submit"]');
        btn.disabled = true;
        try {
          const res = await apiFetch('/api/auth/session-settings.php', {
            method: 'PATCH',
            body: { idle_timeout_minutes: val },
          });
          state.user.idle_timeout_minutes = res.data.idle_timeout_minutes;
          toast(res.data.message, 'success');
        } catch (err) {
          toast(err.message || 'Kunde inte uppdatera sessionstimeout.', 'error');
        } finally {
          btn.disabled = false;
        }
      });
    }
  }

  function renderShell(activePath) {
    window.MinEkonomiCharts?.destroyAll?.();
    const user = state.user;
    const isSysadminActive = activePath === '/sysadmin';
    const isGuideActive = activePath === '/guide';
    const assetDetailMatch = activePath.match(/^\/investments\/asset\/(\d+)$/);
    const navMatchPath = isGuideActive ? '' : (assetDetailMatch ? '/investments' : activePath);
    const currentNav = NAV_ITEMS.find((item) => item.path === navMatchPath) || NAV_ITEMS[0];
    const pageTitle = isSysadminActive
      ? 'Systemadministration'
      : (isGuideActive ? 'Användarhandledning' : (assetDetailMatch ? 'Värdepappersdetalj' : currentNav.title));

    document.title = `${pageTitle} – Min Ekonomi`;

    const navHtml = NAV_ITEMS.map((item) => {
      const isActive = item.path === navMatchPath;
      return `
        <a
          href="${item.path}"
          data-spa-link
          title="${escapeHtml(item.label)}"
          class="nav-item flex items-center gap-3 rounded-lg px-3 py-2 text-sm font-medium transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600 ${
            isActive
              ? 'bg-teal-50 text-teal-800 border border-teal-200/80'
              : 'text-slate-600 hover:bg-slate-100 hover:text-slate-900 border border-transparent'
          }"
        >
          <svg class="h-5 w-5 shrink-0 ${isActive ? 'text-teal-700' : 'text-slate-400'}" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            ${item.icon}
          </svg>
          <span class="nav-label truncate">${escapeHtml(item.label)}</span>
        </a>
      `;
    }).join('');

    const sysadminNavHtml = user.is_system_admin
      ? `
        <div class="mt-auto border-t border-slate-200 pt-3">
          <div class="sysadmin-section-label px-3 pb-1.5 text-[11px] font-semibold uppercase tracking-wider text-slate-400">Plattform</div>
          <a
            href="/sysadmin"
            data-spa-link
            title="Systemadmin"
            class="nav-item flex items-center gap-3 rounded-lg px-3 py-2 text-sm font-medium transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-amber-500 ${
              isSysadminActive
                ? 'bg-slate-900 text-white'
                : 'bg-slate-900/5 text-slate-800 hover:bg-slate-900 hover:text-white'
            }"
          >
            <svg class="h-5 w-5 shrink-0 text-amber-500" fill="none" viewBox="0 0 24 24" stroke="currentColor">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z" />
            </svg>
            <span class="nav-label flex-1 truncate">Systemadmin</span>
            <span class="nav-label rounded bg-amber-500/20 px-1.5 py-0.5 text-[10px] font-semibold uppercase text-amber-400">SYS</span>
          </a>
        </div>
      `
      : '';

    const app = document.getElementById('app');
    app.innerHTML = `
      <div class="flex min-h-screen bg-slate-50">
        <!-- Fast vänster sidomeny (224px, hopfällbar till 64px) -->
        <aside id="sidebar" class="sticky top-0 flex h-screen w-[224px] shrink-0 flex-col border-r border-slate-200 bg-white transition-all duration-150 ${
          state.sidebarCollapsed ? 'sidebar-collapsed' : ''
        }">
          <div class="flex h-14 items-center justify-between border-b border-slate-200 px-3.5">
            <a href="/" data-spa-link class="flex items-center gap-2.5 overflow-hidden">
              <img src="/assets/icons/logo-mark.png?v=2.3.5" alt="Min Ekonomi" class="h-8 w-8 shrink-0 rounded-lg object-contain">
              <span class="brand-text truncate text-sm font-semibold tracking-tight text-slate-900">Min Ekonomi</span>
            </a>
            <button
              type="button"
              id="sidebar-toggle-btn"
              title="Fäll ihop/expandera meny"
              class="rounded-md p-1.5 text-slate-400 hover:bg-slate-100 hover:text-slate-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600"
            >
              <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M4 6h16M4 12h10M4 18h16" />
              </svg>
            </button>
          </div>

          <nav class="flex flex-1 flex-col gap-1 overflow-y-auto p-3" aria-label="Huvudnavigation">
            ${navHtml}
            ${sysadminNavHtml}
          </nav>

          ${
            state.appVersion
              ? `
          <div class="border-t border-slate-200 px-3 py-2.5 text-center text-xs text-slate-400 tabular-nums">
            <span class="version-full">Min Ekonomi v${escapeHtml(state.appVersion)}</span>
            <span class="version-short" title="Min Ekonomi v${escapeHtml(state.appVersion)}">v${escapeHtml(state.appVersion)}</span>
          </div>`
              : ''
          }
        </aside>

        <!-- Huvudkolumn -->
        <div class="flex min-w-0 flex-1 flex-col">
          <!-- Sticky toppbar (56px) -->
          <header class="sticky top-0 z-20 flex h-14 items-center justify-between border-b px-6 ${
            isSysadminActive ? 'border-slate-800 bg-slate-900 text-white' : 'border-slate-200 bg-white text-slate-900'
          }">
            <div class="flex items-center gap-3 min-w-0">
              <h1 class="truncate text-lg font-semibold tracking-tight ${isSysadminActive ? 'text-white' : 'text-slate-900'}">
                ${escapeHtml(pageTitle)}
              </h1>
              ${
                isSysadminActive
                  ? '<span class="rounded-full bg-amber-500/20 border border-amber-400/40 px-2.5 py-0.5 text-xs font-medium text-amber-300">SYSTEM_ADMIN</span>'
                  : ''
              }
            </div>

            <div class="flex items-center gap-3">
              <!-- Familjeindikator -->
              <span class="hidden sm:inline-flex items-center gap-1.5 rounded-full border px-3 py-1 text-xs font-medium ${
                isSysadminActive
                  ? 'border-slate-700 bg-slate-800 text-slate-200'
                  : 'border-slate-200 bg-slate-50 text-slate-700'
              }">
                <span class="h-1.5 w-1.5 rounded-full ${user.active_family_name ? 'bg-emerald-500' : 'bg-amber-500'}"></span>
                ${escapeHtml(user.active_family_name || 'Systemläge')}
              </span>

              <!-- AI-chatt platshållarknapp -->
              <button
                type="button"
                id="ai-chat-btn"
                class="inline-flex items-center gap-1.5 rounded-lg border border-indigo-200 bg-indigo-50 px-3 py-1.5 text-xs font-semibold text-indigo-700 hover:bg-indigo-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
              >
                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M8 10h.01M12 10h.01M16 10h.01M9 16H5a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v8a2 2 0 01-2 2h-5l-5 5v-5z" />
                </svg>
                <span>AI-Chatt</span>
              </button>

              <!-- Användarmeny -->
              <div class="relative">
                <button
                  type="button"
                  id="user-menu-btn"
                  aria-expanded="false"
                  class="inline-flex items-center gap-2 rounded-lg border px-2.5 py-1.5 text-xs font-medium focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600 ${
                    isSysadminActive
                      ? 'border-slate-700 bg-slate-800 text-slate-100 hover:bg-slate-700'
                      : 'border-slate-200 bg-white text-slate-700 hover:bg-slate-50'
                  }"
                >
                  <span class="flex h-6 w-6 items-center justify-center rounded-full bg-teal-700 text-[11px] font-semibold text-white">
                    ${escapeHtml((user.display_name || user.email || '?').slice(0, 1).toUpperCase())}
                  </span>
                  <span class="max-w-[140px] truncate">${escapeHtml(user.display_name || user.email)}</span>
                  <svg class="h-3.5 w-3.5 opacity-60" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
                  </svg>
                </button>

                <div
                  id="user-menu-dropdown"
                  class="hidden absolute right-0 mt-2 w-72 rounded-xl border border-slate-200 bg-white p-4 text-slate-900 shadow-lg z-30"
                >
                  <div class="border-b border-slate-100 pb-3">
                    <div class="text-sm font-semibold text-slate-900 truncate">${escapeHtml(user.display_name || 'Användare')}</div>
                    <div class="text-xs text-slate-500 truncate">${escapeHtml(user.email)}</div>
                    <div class="mt-1.5 inline-flex items-center rounded bg-slate-100 px-2 py-0.5 text-[11px] font-medium text-slate-700">
                      ${escapeHtml(roleLabel(user))}
                    </div>
                  </div>

                  <form id="quick-timeout-form" class="border-b border-slate-100 py-3 space-y-2">
                    <label for="quick-timeout-select" class="block text-xs font-medium text-slate-600">Inaktivitetstimeout</label>
                    <div class="flex gap-2">
                      <select id="quick-timeout-select" class="flex-1 rounded-md border border-slate-300 bg-white px-2.5 py-1.5 text-xs tabular-nums text-slate-900 focus:border-teal-600 focus:outline-none">
                        ${[15, 30, 60, 120, 240, 480]
                          .map(
                            (m) =>
                              `<option value="${m}" ${user.idle_timeout_minutes === m ? 'selected' : ''}>${m} min</option>`
                          )
                          .join('')}
                      </select>
                      <button type="submit" class="rounded-md bg-teal-700 px-2.5 py-1.5 text-xs font-medium text-white hover:bg-teal-800">
                        Spara
                      </button>
                    </div>
                  </form>

                  <div class="border-b border-slate-100 py-2">
                    <a
                      href="/guide"
                      data-spa-link
                      id="user-menu-guide-link"
                      class="flex items-center gap-2.5 rounded-lg px-2.5 py-2 text-xs font-medium text-slate-700 hover:bg-slate-100 hover:text-teal-800 transition-colors"
                    >
                      <svg class="h-4 w-4 shrink-0 text-teal-700" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253" />
                      </svg>
                      <span>Användarhandledning</span>
                    </a>
                  </div>

                  <div class="pt-3">
                    <button
                      type="button"
                      id="logout-btn"
                      class="w-full rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-left text-xs font-semibold text-rose-700 hover:bg-rose-100"
                    >
                      Logga ut
                    </button>
                  </div>
                </div>
              </div>
            </div>
          </header>

          <!-- Arbetsyta (max-w-[1600px]) -->
          <main id="page-content" class="w-full max-w-[1600px] mx-auto px-6 py-5 flex-1"></main>
        </div>
      </div>

      <!-- AI-Chatt Slide-Over Drawer (Fas 1.5, v1.0.0) -->
      <div id="chat-drawer-overlay" class="hidden fixed inset-0 z-40 drawer-backdrop">
        <div class="fixed inset-y-0 right-0 flex w-full max-w-[520px] flex-col border-l border-slate-200 bg-white shadow-2xl">
          <div class="flex h-14 items-center justify-between border-b border-slate-200 px-5 shrink-0">
            <div class="flex items-center gap-2">
              <span class="h-2 w-2 rounded-full bg-indigo-600"></span>
              <h2 class="text-sm font-semibold text-slate-900">AI-Chatt</h2>
              <a href="/chat" data-spa-link class="rounded bg-indigo-50 px-2 py-0.5 text-[11px] font-medium text-indigo-700 hover:bg-indigo-100">Helskärm →</a>
            </div>
            <button type="button" id="close-chat-drawer" class="rounded-md p-1.5 text-slate-400 hover:bg-slate-100 hover:text-slate-700" aria-label="Stäng">
              ✕
            </button>
          </div>
          <div id="chat-drawer-body" class="flex-1 min-h-0 flex flex-col"></div>
        </div>
      </div>
    `;

    bindShellEvents();

    const pageContent = document.getElementById('page-content');
    if (isSysadminActive) {
      if (!user.is_system_admin) {
        pageContent.innerHTML = `
          <div class="rounded-xl border border-rose-200 bg-rose-50 p-6 text-sm text-rose-800">
            Åtkomst nekad. Denna vy kräver behörigheten <strong>SYSTEM_ADMIN</strong>.
          </div>
        `;
      } else {
        window.MinEkonomiSysadmin.mount(pageContent);
      }
    } else if (activePath === '/transactions') {
      if (!user.active_family_id) {
        renderPlaceholderView(pageContent, currentNav);
      } else {
        window.MinEkonomiTransactions.mount(pageContent);
      }
    } else if (activePath === '/import') {
      if (!user.active_family_id) {
        renderPlaceholderView(pageContent, currentNav);
      } else {
        window.MinEkonomiImport.mount(pageContent);
      }
    } else if (activePath === '/budget') {
      if (!user.active_family_id) {
        renderPlaceholderView(pageContent, currentNav);
      } else {
        window.MinEkonomiBudget.mount(pageContent);
      }
    } else if (activePath === '/investments' || assetDetailMatch) {
      if (!user.active_family_id) {
        renderPlaceholderView(pageContent, currentNav);
      } else {
        window.MinEkonomiInvestments.mount(pageContent, assetDetailMatch ? Number(assetDetailMatch[1]) : null);
      }
    } else if (activePath === '/pension') {
      if (!user.active_family_id) {
        renderPlaceholderView(pageContent, currentNav);
      } else if (window.MinEkonomiPension) {
        window.MinEkonomiPension.mount(pageContent);
      } else {
        renderPlaceholderView(pageContent, currentNav);
      }
    } else if (activePath === '/news') {
      if (!user.active_family_id) {
        renderPlaceholderView(pageContent, currentNav);
      } else {
        window.MinEkonomiNews.mount(pageContent);
      }
    } else if (activePath === '/chat') {
      if (!user.active_family_id) {
        renderPlaceholderView(pageContent, currentNav);
      } else {
        const dashFilters = window.MinEkonomiDashboard?.getFilters ? window.MinEkonomiDashboard.getFilters() : {};
        window.MinEkonomiChat.mountFullPage(pageContent, dashFilters);
      }
    } else if (activePath === '/guide') {
      if (window.MinEkonomiGuide) {
        window.MinEkonomiGuide.mount(pageContent, { isMobile: false });
      }
    } else if (activePath === '/admin') {
      window.MinEkonomiAdmin.mount(pageContent);
    } else {
      if (!user.active_family_id) {
        renderPlaceholderView(pageContent, currentNav);
      } else if (window.MinEkonomiDashboard) {
        window.MinEkonomiDashboard.mount(pageContent);
      } else {
        renderPlaceholderView(pageContent, currentNav);
      }
    }
  }

  function bindShellEvents() {
    document.getElementById('sidebar-toggle-btn')?.addEventListener('click', () => {
      state.sidebarCollapsed = !state.sidebarCollapsed;
      localStorage.setItem('minekonomi_sidebar_collapsed', state.sidebarCollapsed ? '1' : '0');
      document.getElementById('sidebar')?.classList.toggle('sidebar-collapsed', state.sidebarCollapsed);
    });

    const userBtn = document.getElementById('user-menu-btn');
    const dropdown = document.getElementById('user-menu-dropdown');
    userBtn?.addEventListener('click', (e) => {
      e.stopPropagation();
      state.userMenuOpen = !state.userMenuOpen;
      dropdown?.classList.toggle('hidden', !state.userMenuOpen);
      userBtn.setAttribute('aria-expanded', state.userMenuOpen ? 'true' : 'false');
    });

    const chatOverlay = document.getElementById('chat-drawer-overlay');
    document.getElementById('ai-chat-btn')?.addEventListener('click', () => {
      const dashFilters = window.MinEkonomiDashboard?.getFilters ? window.MinEkonomiDashboard.getFilters() : {};
      openChatDrawer(dashFilters);
    });
    document.getElementById('close-chat-drawer')?.addEventListener('click', () => {
      state.chatDrawerOpen = false;
      chatOverlay?.classList.add('hidden');
    });
    chatOverlay?.addEventListener('click', (e) => {
      if (e.target === chatOverlay) {
        state.chatDrawerOpen = false;
        chatOverlay.classList.add('hidden');
      }
    });

    document.getElementById('quick-timeout-form')?.addEventListener('submit', async (e) => {
      e.preventDefault();
      const select = document.getElementById('quick-timeout-select');
      const minutes = Number.parseInt(select.value, 10);
      try {
        const res = await apiFetch('/api/auth/session-settings.php', {
          method: 'PATCH',
          body: { idle_timeout_minutes: minutes },
        });
        state.user.idle_timeout_minutes = res.data.idle_timeout_minutes;
        toast(res.data.message, 'success');
      } catch (err) {
        toast(err.message || 'Kunde inte spara timeout.', 'error');
      }
    });

    document.getElementById('user-menu-guide-link')?.addEventListener('click', () => {
      state.userMenuOpen = false;
      dropdown?.classList.add('hidden');
      userBtn?.setAttribute('aria-expanded', 'false');
    });

    document.getElementById('logout-btn')?.addEventListener('click', () => {
      logout();
    });
  }

  function renderRoute() {
    stopLoginTimers();
    window.MinEkonomiCharts?.destroyAll?.();
    const path = currentPath();

    if (path === '/invite') {
      renderInviteView();
      return;
    }

    // Tillåt alltid 1-klicks cross-device-godkännande även om Enhet B (t.ex. mobilen) redan är inloggad
    if (path === '/login/verify' && new URLSearchParams(window.location.search).get('token')) {
      renderLoginView();
      return;
    }

    if (!state.authenticated) {
      if (path !== '/login' && path !== '/login/verify') {
        window.history.replaceState({}, '', '/login');
      }
      renderLoginView();
      return;
    }

    if (path === '/login' || path === '/login/verify') {
      const target = state.user.is_system_admin && !state.user.active_family_id ? '/sysadmin' : '/';
      window.history.replaceState({}, '', target);
      if (isMobileMode() && window.MinEkonomiMobile) {
        window.MinEkonomiMobile.mount(target);
      } else {
        renderShell(target);
      }
      registerServiceWorkerIfAllowed();
      return;
    }

    const allowedPaths = ['/', '/transactions', '/budget', '/investments', '/pension', '/news', '/import', '/chat', '/admin', '/sysadmin', '/guide', '/mobile/review', '/mobile/upload'];
    const isAssetDetail = /^\/investments\/asset\/\d+$/.test(path);
    const normalized = (allowedPaths.includes(path) || isAssetDetail) ? path : '/';

    if (isMobileMode() && window.MinEkonomiMobile) {
      window.MinEkonomiMobile.mount(normalized);
    } else if (normalized === '/mobile/review') {
      renderShell('/transactions');
    } else if (normalized === '/mobile/upload') {
      renderShell('/import');
    } else {
      renderShell(normalized);
    }
    registerServiceWorkerIfAllowed();
  }

  async function init() {
    // Global klickhantering för SPA-länkar & stängning av användarmeny
    document.addEventListener('click', (e) => {
      const link = e.target.closest('a[data-spa-link]');
      if (link && !e.metaKey && !e.ctrlKey && !e.shiftKey && !e.altKey) {
        e.preventDefault();
        navigate(link.getAttribute('href'));
        return;
      }

      if (state.userMenuOpen && !e.target.closest('#user-menu-dropdown') && !e.target.closest('#user-menu-btn')) {
        state.userMenuOpen = false;
        document.getElementById('user-menu-dropdown')?.classList.add('hidden');
      }
    });

    // Tangentbordsstöd: Esc stänger dropdown och slide-over
    document.addEventListener('keydown', (e) => {
      if (e.key === 'Escape') {
        if (state.chatDrawerOpen) {
          state.chatDrawerOpen = false;
          document.getElementById('chat-drawer-overlay')?.classList.add('hidden');
        }
        if (state.userMenuOpen) {
          state.userMenuOpen = false;
          document.getElementById('user-menu-dropdown')?.classList.add('hidden');
        }
      }
    });

    window.addEventListener('popstate', () => renderRoute());

    if (typeof window.matchMedia === 'function') {
      let lastMobile = isMobileMode();
      const mq = window.matchMedia('(max-width: 767px)');
      const onMqChange = () => {
        const nextMobile = isMobileMode();
        if (nextMobile !== lastMobile) {
          lastMobile = nextMobile;
          renderRoute();
        }
      };
      if (typeof mq.addEventListener === 'function') {
        mq.addEventListener('change', onMqChange);
      } else if (typeof mq.addListener === 'function') {
        mq.addListener(onMqChange);
      }
    }

    try {
      const res = await apiFetch('/api/auth/me.php');
      state.authenticated = Boolean(res.data?.authenticated);
      state.user = res.data?.user || null;
      state.csrfToken = res.data?.csrf_token || null;
      state.appVersion = res.data?.version ? String(res.data.version) : '';
    } catch {
      state.authenticated = false;
      state.user = null;
      state.csrfToken = null;
    }

    renderRoute();
  }

  function openChatDrawer(options = {}) {
    if (!state.user?.active_family_id) {
      toast('Välj en aktiv familj för att använda AI-chatten.', 'info');
      return;
    }
    if (isMobileMode() && window.MinEkonomiMobile?.openChatWithContext) {
      window.MinEkonomiMobile.openChatWithContext(options || {});
      return;
    }
    const overlay = document.getElementById('chat-drawer-overlay');
    const body = document.getElementById('chat-drawer-body');
    if (!overlay || !body || !window.MinEkonomiChat) return;
    state.chatDrawerOpen = true;
    overlay.classList.remove('hidden');
    window.MinEkonomiChat.mountDrawer(body, options || {});
  }

  document.addEventListener('DOMContentLoaded', init);

  return {
    apiFetch,
    apiUpload,
    toast,
    escapeHtml,
    navigate,
    logout,
    openChatDrawer,
    isMobileMode,
    getAppVersion: () => state.appVersion,
    getUser: () => state.user,
  };
})();
