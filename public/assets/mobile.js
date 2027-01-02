'use strict';

/**
 * Min Ekonomi — PWA 4-fliks mobilvy (Fas 2.2, v2.3.0)
 * Aktiveras under 768px eller med ?view=mobile.
 * Strikt Vanilla JS IIFE (0 ESM, 0 ES2020 ?./?? för bred kompatibilitet).
 */
window.MinEkonomiMobile = (function () {
  var MONTHS_SV = [
    'Januari', 'Februari', 'Mars', 'April', 'Maj', 'Juni',
    'Juli', 'Augusti', 'September', 'Oktober', 'November', 'December'
  ];

  var DOMAIN_LABELS = {
    BANK_TRANSACTIONS: 'Banktransaktioner',
    INVESTMENT_TRANSACTIONS: 'Investeringstransaktioner',
    INVESTMENT_POSITIONS: 'Investeringspositioner',
    ACCOUNT_BALANCES: 'Kontosaldon'
  };

  var ACCOUNT_CATEGORY_LABELS = {
    LIQUID_BANK: 'Bankkonto',
    CREDIT_CARD: 'Kreditkort',
    INVESTMENT: 'Investeringskonto',
    PENSION: 'Pensionssparande',
    RECEIVABLE: 'Fordran / Utlägg',
    LIABILITY: 'Skuld / Bolån',
    MANUAL_ASSET: 'Manuell tillgång'
  };

  var MONTHS_SHORT_SV = [
    'Jan', 'Feb', 'Mar', 'Apr', 'Maj', 'Jun',
    'Jul', 'Aug', 'Sep', 'Okt', 'Nov', 'Dec'
  ];

  function currentYearMonth() {
    var now = new Date();
    var m = now.getMonth() + 1;
    return now.getFullYear() + '-' + (m < 10 ? '0' + m : String(m));
  }

  function shiftYearMonth(ym, deltaMonths) {
    var parts = String(ym || currentYearMonth()).split('-');
    var y = parseInt(parts[0], 10);
    var m = parseInt(parts[1], 10);
    if (!isFinite(y) || !isFinite(m)) return currentYearMonth();
    var total = y * 12 + (m - 1) + deltaMonths;
    var ny = Math.floor(total / 12);
    var nm = (total % 12) + 1;
    return ny + '-' + (nm < 10 ? '0' + nm : String(nm));
  }

  function formatRangeFallback(endYm) {
    var startYm = shiftYearMonth(endYm, -11);
    var sp = startYm.split('-');
    var ep = endYm.split('-');
    var sy = parseInt(sp[0], 10);
    var sm = parseInt(sp[1], 10);
    var ey = parseInt(ep[0], 10);
    var em = parseInt(ep[1], 10);
    if (!sy || !sm || !ey || !em) return '';
    return MONTHS_SHORT_SV[sm - 1] + ' ' + sy + ' – ' + MONTHS_SHORT_SV[em - 1] + ' ' + ey;
  }

  var state = {
    activePath: '/',
    menuOpen: false,
    reviewBadgeCount: 0,
    allowScrollablePcView: false,

    // Flik 1: Översikt
    overviewLoading: false,
    overviewData: null,
    overviewYear: new Date().getFullYear(),
    overviewMonth: new Date().getMonth() + 1,
    includeRealEstate: true,
    includePension: false,
    chartMode: 'monthly', // monthly | r12
    chartEndMonth: currentYearMonth(),
    expandedGroupIds: {},
    subcatSheet: null, // { title, loading, transactions }

    // Flik 2: Granska
    reviewLoading: false,
    reviewItems: [],
    reviewFilter: 'all', // all | ai | uncategorized
    reviewAccounts: [],
    reviewCategoryTree: [],
    reviewFlatCategories: [],
    reviewCounts: { review: 0 },
    categorySheetTx: null,
    categorySearch: '',
    ruleSheetTx: null,
    aiCategorizing: false,

    // Flik 3: Ladda upp
    uploadBusy: false,
    uploadReceipt: null,
    uploadBatches: [],
    uploadAccounts: [],
    uploadMembers: [],
    gateSession: null, // { staging_token, data, rows, accountDecisions, defaultAccountId, invertSign, snapshotDate, sourceName, targetDomain }
    uploadPreviewBusy: false,
    uploadCommitBusy: false,

    // Kontextöverlämning till mobilchatten (t.ex. från "Fråga AI om detta bolag")
    pendingChatContext: null
  };

  function app() {
    return window.MinEkonomiApp;
  }

  function esc(val) {
    return app().escapeHtml(val);
  }

  function currentUser() {
    return app().getUser() || {};
  }

  function isFamilyAdmin() {
    return currentUser().family_role === 'FAMILY_ADMIN';
  }

  function formatKr(value, decimals) {
    var dec = typeof decimals === 'number' ? decimals : 0;
    var num = Number.parseFloat(String(value === null || value === undefined ? '0' : value));
    if (!Number.isFinite(num)) {
      return dec > 0 ? '0,00 kr' : '0 kr';
    }
    var isNeg = num < 0;
    var abs = Math.abs(num);
    var fixed = abs.toFixed(dec);
    var parts = fixed.split('.');
    var grouped = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, '\u00A0');
    var sign = isNeg ? '\u2212' : '';
    return dec > 0 ? (sign + grouped + ',' + parts[1] + ' kr') : (sign + grouped + ' kr');
  }

  function formatPct(value, decimals) {
    var dec = typeof decimals === 'number' ? decimals : 1;
    if (value === null || value === undefined || value === '') return '—';
    var num = Number.parseFloat(String(value));
    if (!Number.isFinite(num)) return '—';
    var sign = num < 0 ? '\u2212' : '';
    return sign + Math.abs(num).toFixed(dec).replace('.', ',') + ' %';
  }

  function numVal(v) {
    var n = Number.parseFloat(String(v === null || v === undefined ? '0' : v));
    return Number.isFinite(n) ? n : 0;
  }

  function txDescription(tx) {
    if (!tx) return 'Transaktion';
    var keys = ['description_clean', 'description', 'clean_description', 'merchant_name', 'raw_description', 'bank_text'];
    for (var i = 0; i < keys.length; i++) {
      var val = tx[keys[i]];
      if (val !== null && val !== undefined && String(val).trim() !== '') {
        return String(val).trim();
      }
    }
    return 'Transaktion';
  }

  function txSecondaryRaw(tx, primary) {
    if (!tx) return '';
    var p = String(primary || '').trim().toLowerCase();
    var keys = ['raw_description', 'bank_text', 'memo', 'extraordinary_note'];
    for (var i = 0; i < keys.length; i++) {
      var val = tx[keys[i]];
      if (val !== null && val !== undefined) {
        var s = String(val).trim();
        if (s !== '' && s.toLowerCase() !== p) {
          return s;
        }
      }
    }
    return '';
  }

  function txCategoryLabel(tx) {
    if (!tx) return 'Okategoriserad';
    if (tx.category_name) {
      var grp = tx.group_name || tx.category_group_name || '';
      return (grp ? grp + ' › ' : '') + tx.category_name;
    }
    if (tx.ai_suggestion && tx.ai_suggestion.category_name) {
      return tx.ai_suggestion.category_name;
    }
    return 'Okategoriserad';
  }

  function txEffectiveCategoryId(tx) {
    if (!tx) return null;
    if (tx.category_id) return Number(tx.category_id);
    if (tx.ai_suggestion && tx.ai_suggestion.suggested_category_id) {
      return Number(tx.ai_suggestion.suggested_category_id);
    }
    return null;
  }

  function statusToneBarClass(tone, role, overBudget, pct) {
    if (tone === 'unfavorable' || overBudget) return 'bg-rose-500';
    if (tone === 'warning') return 'bg-amber-500';
    if (tone === 'favorable') return role === 'INCOME' ? 'bg-teal-600' : 'bg-emerald-500';
    if (role === 'INCOME') return 'bg-teal-600';
    return pct >= 90 ? 'bg-amber-500' : 'bg-emerald-500';
  }

  function formatSignedKr(value, decimals) {
    var n = numVal(value);
    if (n === 0) return formatKr(0, decimals);
    return (n > 0 ? '+' : '') + formatKr(n, decimals);
  }

  function activeTabKey(path) {
    if (path === '/mobile/review' || path === '/transactions') return 'review';
    if (path === '/mobile/upload' || path === '/import') return 'upload';
    if (path === '/chat') return 'chat';
    if (path === '/') return 'overview';
    return 'other';
  }

  function pageTitleForPath(path) {
    if (path === '/') return 'Översikt';
    if (path === '/mobile/review' || path === '/transactions') return 'Granska';
    if (path === '/mobile/upload' || path === '/import') return 'Ladda upp';
    if (path === '/chat') return 'AI-Chatt';
    if (path === '/investments' || /^\/investments\/asset\/\d+$/.test(path)) return 'Investeringar';
    if (path === '/pension') return 'Pensionssparande';
    if (path === '/news') return 'Nyheter';
    if (path === '/budget') return 'Budget';
    if (path === '/admin') return 'Inställningar';
    if (path === '/sysadmin') return 'Systemadmin';
    if (path === '/guide') return 'Användarhandledning';
    return 'Min Ekonomi';
  }

  function flattenCategoryTree(tree) {
    var out = [];
    var groups = Array.isArray(tree) ? tree : [];
    for (var i = 0; i < groups.length; i++) {
      var g = groups[i];
      var cats = Array.isArray(g.categories) ? g.categories : [];
      for (var j = 0; j < cats.length; j++) {
        var c = cats[j];
        out.push({
          id: c.id,
          name: c.name,
          group_id: g.id,
          group_name: g.name,
          flow_type: g.flow_type,
          label: g.name + ' › ' + c.name
        });
      }
    }
    return out;
  }

  function roleLabel(user) {
    if (!user) return '';
    if (user.family_role === 'FAMILY_ADMIN') return 'Familjeadministratör';
    if (user.family_role === 'FAMILY_MEMBER') return 'Familjemedlem';
    if (user.is_system_admin) return 'Systemadministratör';
    return 'Användare';
  }

  // ---------------------------------------------------------------------------
  // Skal: Toppbar, Användarmeny & 4 Bottenflikar
  // ---------------------------------------------------------------------------
  function renderBottomNav(tabKey) {
    var badge = state.reviewBadgeCount > 0
      ? '<span data-mobile-review-badge class="absolute -top-1 -right-2 inline-flex min-w-[18px] h-[18px] items-center justify-center rounded-full bg-amber-500 px-1 text-[10px] font-bold text-white tabular-nums">'
        + (state.reviewBadgeCount > 99 ? '99+' : state.reviewBadgeCount) + '</span>'
      : '<span data-mobile-review-badge class="hidden"></span>';

    var items = [
      {
        key: 'overview',
        href: '/',
        label: 'Översikt',
        icon: '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.85" d="M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0h6" />'
      },
      {
        key: 'review',
        href: '/mobile/review',
        label: 'Granska',
        badge: badge,
        icon: '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.85" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />'
      },
      {
        key: 'upload',
        href: '/mobile/upload',
        label: 'Ladda upp',
        icon: '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.85" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12" />'
      },
      {
        key: 'chat',
        href: '/chat',
        label: 'Chatt',
        icon: '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.85" d="M8 10h.01M12 10h.01M16 10h.01M9 16H5a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v8a2 2 0 01-2 2h-5l-5 5v-5z" />'
      }
    ];

    var html = '';
    for (var i = 0; i < items.length; i++) {
      var it = items[i];
      var isAct = tabKey === it.key;
      html += '<a href="' + it.href + '" data-spa-link '
        + 'class="flex flex-1 min-h-[56px] flex-col items-center justify-center gap-0.5 px-1 text-[11px] font-semibold transition-colors '
        + (isAct ? 'text-teal-700' : 'text-slate-500') + '">'
        + '<span class="relative inline-flex items-center justify-center">'
        + '<svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">' + it.icon + '</svg>'
        + (it.badge || '')
        + '</span>'
        + '<span>' + it.label + '</span>'
        + '</a>';
    }

    return '<nav class="mobile-bottom-nav fixed bottom-0 inset-x-0 z-30 border-t border-slate-200 bg-white/95 backdrop-blur flex items-stretch" aria-label="Mobilnavigation">'
      + html
      + '</nav>';
  }

  function renderUserMenuSheet() {
    if (!state.menuOpen) return '';
    var u = currentUser();
    var timeouts = [15, 30, 60, 120, 240, 480];
    var opts = '';
    for (var i = 0; i < timeouts.length; i++) {
      var m = timeouts[i];
      opts += '<option value="' + m + '"' + (u.idle_timeout_minutes === m ? ' selected' : '') + '>' + m + ' min</option>';
    }

    var links = [
      { href: '/investments', label: 'Investeringar', desc: 'Portfölj & innehav' },
      { href: '/pension', label: 'Pensionssparande', desc: 'Endast pension & fullmakter' },
      { href: '/news', label: 'Nyheter & Veckobrev', desc: 'AI-nyhetssvep & analyser' },
      { href: '/transactions', label: 'Alla transaktioner', desc: 'Sök & filtrera historik' }
    ];
    if (u.is_system_admin) {
      links.push({ href: '/sysadmin', label: 'Systemadmin', desc: 'PC-anpassad vy' });
    }

    var linkHtml = '';
    for (var j = 0; j < links.length; j++) {
      linkHtml += '<a href="' + links[j].href + '" data-spa-link data-mobile-close-menu '
        + 'class="flex min-h-[48px] items-center justify-between rounded-xl border border-slate-200 bg-slate-50 px-3.5 py-2.5 text-left">'
        + '<div><div class="text-sm font-semibold text-slate-900">' + esc(links[j].label) + '</div>'
        + '<div class="text-xs text-slate-500">' + esc(links[j].desc) + '</div></div>'
        + '<span class="text-slate-400">›</span></a>';
    }

    return '<div class="fixed inset-0 z-50 flex items-end mobile-sheet-backdrop" data-mobile-menu-backdrop="1">'
      + '<div class="w-full max-h-[85vh] overflow-y-auto rounded-t-2xl border-t border-slate-200 bg-white p-4 space-y-4 shadow-xl">'
      + '<div class="flex items-start justify-between border-b border-slate-100 pb-3">'
      + '<div class="min-w-0">'
      + '<div class="truncate text-base font-semibold text-slate-900">' + esc(u.display_name || 'Användare') + '</div>'
      + '<div class="truncate text-xs text-slate-500">' + esc(u.email || '') + '</div>'
      + '<div class="mt-1.5 flex flex-wrap gap-1.5">'
      + (u.active_family_name ? '<span class="rounded-full bg-teal-50 border border-teal-200 px-2 py-0.5 text-[11px] font-medium text-teal-800">' + esc(u.active_family_name) + '</span>' : '')
      + '<span class="rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-medium text-slate-700">' + esc(roleLabel(u)) + '</span>'
      + '</div></div>'
      + '<button type="button" data-mobile-close-menu class="min-h-[44px] min-w-[44px] rounded-lg text-slate-500 hover:bg-slate-100" aria-label="Stäng">✕</button>'
      + '</div>'
      + '<div class="space-y-2">'
      + '<div class="text-xs font-semibold uppercase tracking-wider text-slate-400">Fler vyer</div>'
      + linkHtml
      + '</div>'
      + '<div class="border-t border-slate-100 pt-3 space-y-2">'
      + '<div class="text-xs font-semibold uppercase tracking-wider text-slate-400">Hjälp</div>'
      + '<a href="/guide" data-spa-link data-mobile-close-menu '
      + 'class="flex min-h-[48px] items-center justify-between gap-3 rounded-xl border border-teal-200 bg-teal-50/70 px-3.5 py-2.5 text-left">'
      + '<div class="flex items-center gap-3 min-w-0">'
      + '<svg class="h-5 w-5 shrink-0 text-teal-700" fill="none" viewBox="0 0 24 24" stroke="currentColor">'
      + '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253" />'
      + '</svg>'
      + '<div class="min-w-0"><div class="text-sm font-semibold text-teal-900">Användarhandledning</div>'
      + '<div class="text-xs text-teal-700/80">Guide för alla funktioner</div></div>'
      + '</div><span class="text-teal-600">›</span></a>'
      + '</div>'
      + '<form id="mobile-timeout-form" class="border-t border-slate-100 pt-3 space-y-2">'
      + '<label for="mobile-timeout-select" class="block text-xs font-semibold uppercase tracking-wider text-slate-400">Sessionstimeout</label>'
      + '<div class="flex gap-2">'
      + '<select id="mobile-timeout-select" class="flex-1 min-h-[44px] rounded-lg border border-slate-300 bg-white px-3 text-sm tabular-nums text-slate-900">' + opts + '</select>'
      + '<button type="submit" class="min-h-[44px] rounded-lg bg-teal-700 px-4 text-sm font-semibold text-white">Spara</button>'
      + '</div></form>'
      + '<button type="button" id="mobile-logout-btn" class="min-h-[44px] w-full rounded-xl border border-rose-200 bg-rose-50 px-4 text-sm font-semibold text-rose-700">Logga ut</button>'
      + (app().getAppVersion() ? '<div class="text-center text-xs text-slate-400 tabular-nums">Min Ekonomi v' + esc(app().getAppVersion()) + '</div>' : '')
      + '</div></div>';
  }

  function renderShell() {
    var root = document.getElementById('app');
    if (!root) return;

    var tabKey = activeTabKey(state.activePath);
    var title = pageTitleForPath(state.activePath);
    document.title = title + ' – Min Ekonomi';

    var bodyPad = tabKey === 'chat' ? '' : 'mobile-content-pad px-3.5 py-3.5';

    var isGuidePage = state.activePath === '/guide';
    var topbarLeftHtml = isGuidePage
      ? '<div class="flex items-center gap-1.5 min-w-0">'
        + '<button type="button" id="mobile-guide-back-btn" aria-label="Tillbaka" class="flex min-h-[44px] min-w-[44px] -ml-1.5 items-center justify-center rounded-xl text-slate-700 hover:bg-slate-100">'
        + '<svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">'
        + '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" />'
        + '</svg></button>'
        + '<span class="truncate text-base font-semibold tracking-tight text-slate-900">' + esc(title) + '</span>'
        + '</div>'
      : '<a href="/" data-spa-link class="flex items-center gap-2.5 min-w-0">'
        + '<img src="/assets/icons/logo-mark.png?v=2.3.5" alt="Min Ekonomi" class="h-8 w-8 shrink-0 rounded-lg object-contain">'
        + '<span class="truncate text-base font-semibold tracking-tight text-slate-900">' + esc(title) + '</span>'
        + '</a>';

    root.innerHTML = '<div class="flex min-h-screen flex-col bg-slate-50 max-w-full overflow-x-hidden">'
      + '<header class="mobile-topbar sticky top-0 z-20 border-b border-slate-200 bg-white/95 backdrop-blur">'
      + '<div class="flex h-14 items-center justify-between px-3.5">'
      + topbarLeftHtml
      + '<button type="button" id="mobile-menu-btn" aria-label="Meny" class="flex min-h-[44px] min-w-[44px] items-center justify-center rounded-xl border border-slate-200 bg-slate-50 text-slate-700">'
      + '<svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">'
      + '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.85" d="M4 6h16M4 12h16M4 18h16" />'
      + '</svg></button>'
      + '</div></header>'
      + '<main id="mobile-main" class="flex-1 min-w-0 ' + bodyPad + '"></main>'
      + renderBottomNav(tabKey)
      + renderUserMenuSheet()
      + '</div>';

    bindShellEvents();
    renderActiveContent();
  }

  function bindShellEvents() {
    var guideBackBtn = document.getElementById('mobile-guide-back-btn');
    if (guideBackBtn) {
      guideBackBtn.addEventListener('click', function () {
        if (window.history.length > 1) {
          window.history.back();
        } else {
          app().navigate('/');
        }
      });
    }

    var menuBtn = document.getElementById('mobile-menu-btn');
    if (menuBtn) {
      menuBtn.addEventListener('click', function () {
        state.menuOpen = true;
        renderShell();
      });
    }

    var closeBtns = document.querySelectorAll('[data-mobile-close-menu]');
    for (var i = 0; i < closeBtns.length; i++) {
      closeBtns[i].addEventListener('click', function () {
        state.menuOpen = false;
        var backdrop = document.querySelector('[data-mobile-menu-backdrop]');
        if (backdrop) backdrop.remove();
      });
    }

    var backdrop = document.querySelector('[data-mobile-menu-backdrop]');
    if (backdrop) {
      backdrop.addEventListener('click', function (e) {
        if (e.target === backdrop) {
          state.menuOpen = false;
          backdrop.remove();
        }
      });
    }

    var timeoutForm = document.getElementById('mobile-timeout-form');
    if (timeoutForm) {
      timeoutForm.addEventListener('submit', function (e) {
        e.preventDefault();
        var sel = document.getElementById('mobile-timeout-select');
        var minutes = Number.parseInt(sel ? sel.value : '120', 10);
        app().apiFetch('/api/auth/session-settings.php', {
          method: 'PATCH',
          body: { idle_timeout_minutes: minutes }
        }).then(function (res) {
          currentUser().idle_timeout_minutes = res.data.idle_timeout_minutes;
          app().toast(res.data.message || 'Sessionstimeout sparad.', 'success');
        }).catch(function (err) {
          app().toast(err.message || 'Kunde inte spara timeout.', 'error');
        });
      });
    }

    var logoutBtn = document.getElementById('mobile-logout-btn');
    if (logoutBtn) {
      logoutBtn.addEventListener('click', function () {
        state.menuOpen = false;
        app().logout();
      });
    }
  }

  function updateBottomBadgeDom() {
    var badges = document.querySelectorAll('[data-mobile-review-badge]');
    for (var i = 0; i < badges.length; i++) {
      var el = badges[i];
      if (state.reviewBadgeCount > 0) {
        el.className = 'absolute -top-1 -right-2 inline-flex min-w-[18px] h-[18px] items-center justify-center rounded-full bg-amber-500 px-1 text-[10px] font-bold text-white tabular-nums';
        el.textContent = state.reviewBadgeCount > 99 ? '99+' : String(state.reviewBadgeCount);
      } else {
        el.className = 'hidden';
        el.textContent = '';
      }
    }
  }

  function refreshReviewBadge() {
    if (!currentUser().active_family_id) return;
    app().apiFetch('/api/transactions/index.php?tab=review&page=1&per_page=1').then(function (res) {
      var counts = (res.data && res.data.counts) ? res.data.counts : {};
      state.reviewBadgeCount = Number(counts.review || 0);
      updateBottomBadgeDom();
    }).catch(function () {
      // Tyst fallback
    });
  }

  // ---------------------------------------------------------------------------
  // Flik 1 — Översikt (/)
  // ---------------------------------------------------------------------------
  function loadOverview() {
    state.overviewLoading = true;
    renderOverview();

    var qs = new URLSearchParams({
      year: String(state.overviewYear),
      period_mode: 'MONTH',
      month: String(state.overviewMonth),
      end_month: state.chartEndMonth,
      budget_version: 'current',
      include_extraordinary: '0',
      include_real_estate: state.includeRealEstate ? '1' : '0',
      include_pension: state.includePension ? '1' : '0'
    });

    app().apiFetch('/api/dashboard/overview.php?' + qs.toString()).then(function (res) {
      state.overviewData = res.data || null;
      var actions = (state.overviewData && Array.isArray(state.overviewData.action_items)) ? state.overviewData.action_items : [];
      for (var i = 0; i < actions.length; i++) {
        var href = String(actions[i].href || '');
        if (href.indexOf('tab=review') >= 0 || String(actions[i].label || '').toLowerCase().indexOf('granska') >= 0) {
          if (typeof actions[i].count === 'number') {
            state.reviewBadgeCount = actions[i].count;
            updateBottomBadgeDom();
          }
        }
      }
    }).catch(function (err) {
      app().toast(err.message || 'Kunde inte hämta månadsöversikten.', 'error');
    }).then(function () {
      state.overviewLoading = false;
      if (state.activePath === '/') renderOverview();
    });
  }

  function openSubcatTransactions(catId, title) {
    state.subcatSheet = { catId: Number(catId), title: title, loading: true, transactions: [] };
    renderOverview();

    var qs = new URLSearchParams({
      tab: 'all',
      year: String(state.overviewYear),
      month: String(state.overviewMonth),
      category_id: String(catId),
      include_extraordinary: '0',
      per_page: '50'
    });
    app().apiFetch('/api/transactions/index.php?' + qs.toString()).then(function (res) {
      var list = (res.data && Array.isArray(res.data.transactions)) ? res.data.transactions : [];
      state.subcatSheet = { catId: Number(catId), title: title, loading: false, transactions: list };
      if (state.activePath === '/') renderOverview();
    }).catch(function (err) {
      state.subcatSheet = null;
      app().toast(err.message || 'Kunde inte hämta transaktioner.', 'error');
      if (state.activePath === '/') renderOverview();
    });
  }

  function renderSubcatSheet() {
    var s = state.subcatSheet;
    if (!s) return '';
    var content = '';
    if (s.loading) {
      content = '<div class="p-5 space-y-2.5"><div class="h-10 animate-pulse rounded-lg bg-slate-100"></div><div class="h-10 animate-pulse rounded-lg bg-slate-100"></div></div>';
    } else if (!s.transactions.length) {
      content = '<div class="p-6 text-center text-sm text-slate-500">Inga transaktioner i vald månad.</div>';
    } else {
      for (var i = 0; i < s.transactions.length; i++) {
        var tx = s.transactions[i];
        var displayAmt = numVal(tx.amount_sek);
        var splitNote = '';
        if (tx.is_split && Array.isArray(tx.splits) && tx.splits.length > 0 && s.catId) {
          var splitSum = 0;
          var matchedSplit = false;
          for (var sp = 0; sp < tx.splits.length; sp++) {
            if (Number(tx.splits[sp].category_id) === Number(s.catId)) {
              splitSum += numVal(tx.splits[sp].amount_sek);
              matchedSplit = true;
            }
          }
          if (matchedSplit) {
            splitNote = '<div class="text-[11px] text-teal-700 tabular-nums">✂ Del av splitt (totalt ' + formatKr(tx.amount_sek, 2) + ')</div>';
            displayAmt = splitSum;
          }
        }
        content += '<div class="flex items-center justify-between gap-3 px-4 py-3">'
          + '<div class="min-w-0">'
          + '<div class="break-words text-sm font-medium text-slate-900">' + esc(txDescription(tx)) + '</div>'
          + '<div class="text-xs text-slate-500 tabular-nums">' + esc(tx.booking_date || '') + (tx.account_display_name ? ' · ' + esc(tx.account_display_name) : '') + '</div>'
          + splitNote
          + '</div>'
          + '<div class="shrink-0 text-right text-sm font-semibold tabular-nums ' + (displayAmt < 0 ? 'text-rose-700' : 'text-emerald-700') + '">'
          + formatKr(displayAmt, 2) + '</div></div>';
      }
    }

    return '<div class="fixed inset-0 z-50 flex items-end mobile-sheet-backdrop" data-mobile-subcat-backdrop="1">'
      + '<div class="w-full max-h-[80vh] flex flex-col rounded-t-2xl border-t border-slate-200 bg-white shadow-xl">'
      + '<div class="flex items-center justify-between border-b border-slate-200 px-4 py-3">'
      + '<div class="min-w-0"><div class="truncate text-sm font-semibold text-slate-900">' + esc(s.title) + '</div>'
      + '<div class="text-xs text-slate-500">' + esc(MONTHS_SV[state.overviewMonth - 1] + ' ' + state.overviewYear) + '</div></div>'
      + '<button type="button" data-mobile-close-subcat class="min-h-[44px] min-w-[44px] rounded-lg text-slate-500 hover:bg-slate-100" aria-label="Stäng">✕</button>'
      + '</div>'
      + '<div class="flex-1 overflow-y-auto divide-y divide-slate-100">' + content + '</div>'
      + '</div></div>';
  }

  function renderOverview() {
    var main = document.getElementById('mobile-main');
    if (!main) return;

    if (!currentUser().active_family_id) {
      main.innerHTML = '<div class="rounded-2xl border border-amber-200 bg-amber-50 p-5 text-sm text-amber-900">'
        + 'Ingen aktiv familj är kopplad till ditt konto. Öppna Systemadmin på PC för att skapa eller välja familj.</div>';
      return;
    }

    var monthLabel = MONTHS_SV[state.overviewMonth - 1] + ' ' + state.overviewYear;

    if (state.overviewLoading && !state.overviewData) {
      main.innerHTML = '<div class="space-y-3">'
        + '<div class="h-12 animate-pulse rounded-xl bg-white border border-slate-200"></div>'
        + '<div class="grid grid-cols-2 gap-3">'
        + '<div class="h-24 animate-pulse rounded-xl bg-white border border-slate-200"></div>'
        + '<div class="h-24 animate-pulse rounded-xl bg-white border border-slate-200"></div>'
        + '<div class="h-24 animate-pulse rounded-xl bg-white border border-slate-200"></div>'
        + '<div class="h-24 animate-pulse rounded-xl bg-white border border-slate-200"></div>'
        + '</div>'
        + '<div class="h-44 animate-pulse rounded-xl bg-white border border-slate-200"></div>'
        + '</div>';
      return;
    }

    var d = state.overviewData || {};
    var kpis = d.kpis || {};
    var inc = kpis.income || {};
    var exp = kpis.expenses || {};
    var sav = kpis.savings_rate || {};
    var nw = kpis.net_worth || {};
    var resultSek = sav.net_result_period_sek !== undefined
      ? numVal(sav.net_result_period_sek)
      : (numVal(inc.actual_sek) - numVal(exp.actual_sek));
    var expBud = numVal(exp.budget_sek);
    var expAct = numVal(exp.actual_sek);
    var expPct = expBud > 0 ? Math.min(100, Math.round((Math.abs(expAct) / Math.abs(expBud)) * 100)) : 0;
    var expBarCls = (expBud > 0 && Math.abs(expAct) > Math.abs(expBud)) ? 'bg-rose-500' : (expPct >= 90 ? 'bg-amber-500' : 'bg-emerald-500');

    // Att göra-remsa
    var actionItems = Array.isArray(d.action_items) ? d.action_items : [];
    var todoHtml = '';
    for (var ai = 0; ai < actionItems.length; ai++) {
      var item = actionItems[ai];
      var cnt = Number(item.count || 0);
      if (cnt <= 0) continue;
      var targetHref = '/';
      var itemKey = String(item.key || '');
      var lblLower = String(item.label || '').toLowerCase();
      if (itemKey === 'unreconciled_accounts') targetHref = '/admin?tab=accounts&reconcile=1';
      else if (itemKey === 'uncategorized') targetHref = '/transactions?tab=all&source=UNASSIGNED';
      else if (itemKey === 'quarantine' || itemKey === 'pending_staging' || lblLower.indexOf('karantän') >= 0) targetHref = '/mobile/upload';
      else if (itemKey === 'needs_review' || lblLower.indexOf('granska') >= 0) targetHref = '/mobile/review';
      else targetHref = String(item.href || '/mobile/review');
      todoHtml += '<a href="' + targetHref + '" data-spa-link '
        + 'class="flex min-h-[44px] items-center justify-between gap-2 rounded-xl border border-amber-200 bg-amber-50 px-3.5 py-2 text-xs font-semibold text-amber-900">'
        + '<span>' + esc(item.label) + '</span>'
        + '<span class="rounded-full bg-amber-500 px-2 py-0.5 text-[11px] font-bold text-white tabular-nums">' + cnt + '</span></a>';
    }

    // Kategorier (Nivå 1 -> Nivå 2 -> Bottom-sheet transaktioner)
    var groups = Array.isArray(d.budget_groups) ? d.budget_groups : [];
    var groupsHtml = '';
    if (!groups.length) {
      groupsHtml = '<div class="p-4 text-sm text-slate-400">Ingen budget- eller utfallsdata för vald månad.</div>';
    } else {
      for (var gi = 0; gi < groups.length; gi++) {
        var g = groups[gi];
        var gId = Number(g.group_id || g.id || 0);
        var expanded = Boolean(state.expandedGroupIds[gId]);
        var gAct = numVal(g.actual_period !== undefined ? g.actual_period : (g.actual_period_sek !== undefined ? g.actual_period_sek : g.actual_sek));
        var gBud = numVal(g.budget_period !== undefined ? g.budget_period : (g.budget_period_sek !== undefined ? g.budget_period_sek : g.budget_sek));
        var gRole = String(g.role || g.flow_type || 'EXPENSE');
        var isInc = gRole === 'INCOME';
        var overBud = !isInc && gBud > 0 && Math.abs(gAct) > Math.abs(gBud);
        var gUtilRaw = g.utilization_pct;
        var gPct = (gUtilRaw !== null && gUtilRaw !== undefined && gUtilRaw !== '')
          ? Math.max(0, Math.min(100, Math.round(numVal(gUtilRaw))))
          : (gBud !== 0 ? Math.min(100, Math.round((Math.abs(gAct) / Math.abs(gBud)) * 100)) : 0);
        var gPctLabel = (gUtilRaw !== null && gUtilRaw !== undefined && gUtilRaw !== '')
          ? (Math.round(numVal(gUtilRaw)) + ' %')
          : (gBud !== 0 ? (gPct + ' %') : '—');
        var gTone = String(g.status_tone || '');
        var gBar = statusToneBarClass(gTone, gRole, overBud, gPct);
        var gVarHtml = (g.variance_kr !== null && g.variance_kr !== undefined && gBud !== 0)
          ? ' · Avv. ' + formatSignedKr(g.variance_kr, 0)
          : '';

        var subHtml = '';
        if (expanded) {
          var subs = Array.isArray(g.subcategories) ? g.subcategories : (Array.isArray(g.categories) ? g.categories : []);
          for (var si = 0; si < subs.length; si++) {
            var sc = subs[si];
            var scId = Number(sc.category_id || sc.id || 0);
            var scAct = numVal(sc.actual_period !== undefined ? sc.actual_period : (sc.actual_period_sek !== undefined ? sc.actual_period_sek : sc.actual_sek));
            var scBud = numVal(sc.budget_period !== undefined ? sc.budget_period : (sc.budget_period_sek !== undefined ? sc.budget_period_sek : sc.budget_sek));
            var scOver = !isInc && scBud > 0 && Math.abs(scAct) > Math.abs(scBud);
            var scUtilRaw = sc.utilization_pct;
            var scPct = (scUtilRaw !== null && scUtilRaw !== undefined && scUtilRaw !== '')
              ? Math.max(0, Math.min(100, Math.round(numVal(scUtilRaw))))
              : (scBud !== 0 ? Math.min(100, Math.round((Math.abs(scAct) / Math.abs(scBud)) * 100)) : 0);
            var scTone = String(sc.status_tone || '');
            var scBar = statusToneBarClass(scTone, gRole, scOver, scPct);
            subHtml += '<button type="button" data-mobile-subcat="' + scId + '" data-mobile-subcat-name="' + esc(sc.name || '') + '" '
              + 'class="w-full min-h-[48px] border-t border-slate-100 bg-slate-50/70 px-4 py-2.5 text-left">'
              + '<div class="flex items-center justify-between gap-2 text-xs">'
              + '<span class="truncate font-medium text-slate-700">' + esc(sc.name || '') + '</span>'
              + '<span class="shrink-0 tabular-nums font-semibold ' + (scTone === 'unfavorable' || scOver ? 'text-rose-700' : 'text-slate-800') + '">'
              + formatKr(scAct, 0) + ' <span class="font-normal text-slate-400">/ ' + formatKr(scBud, 0) + '</span></span></div>'
              + '<div class="mt-1.5 h-1.5 w-full overflow-hidden rounded-full bg-slate-200">'
              + '<div class="h-full rounded-full ' + scBar + '" style="width:' + scPct + '%"></div></div>'
              + '</button>';
          }
        }

        groupsHtml += '<div class="border-b border-slate-100 last:border-b-0">'
          + '<button type="button" data-mobile-group-toggle="' + gId + '" class="w-full min-h-[56px] px-4 py-3 text-left">'
          + '<div class="flex items-center justify-between gap-2">'
          + '<span class="flex items-center gap-1.5 min-w-0 text-sm font-semibold text-slate-900">'
          + '<span class="text-slate-400 text-xs">' + (expanded ? '▾' : '▸') + '</span>'
          + '<span class="truncate">' + esc(g.name || g.group_name || '') + '</span></span>'
          + '<span class="shrink-0 text-right text-sm font-semibold tabular-nums ' + (gTone === 'unfavorable' || overBud ? 'text-rose-700' : 'text-slate-900') + '">'
          + formatKr(gAct, 0) + '</span></div>'
          + '<div class="mt-1 flex items-center justify-between gap-2 text-[11px] text-slate-500 tabular-nums">'
          + '<span class="truncate">Budget: ' + formatKr(gBud, 0) + gVarHtml + '</span>'
          + '<span class="shrink-0">' + gPctLabel + '</span></div>'
          + '<div class="mt-1.5 h-1.5 w-full overflow-hidden rounded-full bg-slate-100">'
          + '<div class="h-full rounded-full ' + gBar + '" style="width:' + gPct + '%"></div></div>'
          + '</button>'
          + subHtml
          + '</div>';
      }
    }

    // Kontosaldon per kontoklass
    var classes = Array.isArray(d.accounts_by_class) ? d.accounts_by_class : [];
    var accountsHtml = '';
    for (var ci = 0; ci < classes.length; ci++) {
      var cls = classes[ci];
      var accs = Array.isArray(cls.accounts) ? cls.accounts : [];
      if (!accs.length) continue;
      var rowsHtml = '';
      for (var ak = 0; ak < accs.length; ak++) {
        var a = accs[ak];
        var dot = a.reconciliation_status === 'OK'
          ? 'bg-emerald-500'
          : (a.reconciliation_status === 'DISCREPANCY' ? 'bg-rose-500' : 'bg-amber-400');
        var ownerBadge = '';
        if (cls.class_code === 'PENSION') {
          ownerBadge = a.is_owner
            ? '<span class="rounded-full bg-teal-50 border border-teal-200 px-1.5 py-0.5 text-[10px] font-semibold text-teal-800">Mitt</span>'
            : '<span class="rounded-full bg-indigo-50 border border-indigo-200 px-1.5 py-0.5 text-[10px] font-semibold text-indigo-800">Delat</span>';
        }
        var recBadge = a.needs_reconciliation
          ? '<span class="shrink-0 rounded-full bg-amber-100 border border-amber-200 px-1.5 py-0.5 text-[9px] font-semibold text-amber-900">'
            + (a.reconciliation_status === 'DISCREPANCY' ? 'Avvikelse' : 'Stäm av') + '</span>'
          : '';
        rowsHtml += '<div class="py-2 text-xs">'
          + '<div class="flex items-center justify-between gap-2">'
          + '<div class="flex flex-wrap items-center gap-1.5 min-w-0">'
          + '<span class="h-2 w-2 shrink-0 rounded-full ' + dot + '"></span>'
          + '<span class="truncate text-slate-700">' + esc(a.display_name || '') + '</span>'
          + (a.account_number_masked ? '<span class="shrink-0 tabular-nums text-[11px] text-slate-400">' + esc(a.account_number_masked) + '</span>' : '')
          + ownerBadge + recBadge
          + '</div>'
          + '<span class="shrink-0 font-semibold tabular-nums ' + (numVal(a.current_balance_sek) < 0 ? 'text-rose-700' : 'text-slate-900') + '">'
          + formatKr(a.current_balance_sek, 0) + '</span></div>'
          + (a.needs_reconciliation && a.reconciliation_reason
              ? '<div class="mt-0.5 pl-3.5 text-[11px] font-medium text-amber-800">' + esc(a.reconciliation_reason) + '</div>'
              : '')
          + '</div>';
      }
      accountsHtml += '<div class="p-3.5 border-b border-slate-100 last:border-b-0">'
        + '<div class="flex items-center justify-between text-xs font-semibold text-slate-800 mb-1">'
        + '<span>' + esc(cls.label || '') + '</span>'
        + '<span class="tabular-nums ' + (numVal(cls.subtotal_sek) < 0 ? 'text-rose-700' : 'text-slate-900') + '">' + formatKr(cls.subtotal_sek, 0) + '</span></div>'
        + '<div class="divide-y divide-slate-50">' + rowsHtml + '</div></div>';
    }

    main.innerHTML = '<div class="space-y-3.5">'
      // Månadsväljare + 2 toggle-pills
      + '<div class="rounded-2xl border border-slate-200 bg-white p-2.5 space-y-2.5">'
      + '<div class="flex items-center justify-between">'
      + '<button type="button" id="mobile-prev-month" aria-label="Föregående månad" class="flex min-h-[44px] min-w-[44px] items-center justify-center rounded-xl border border-slate-200 text-lg font-semibold text-slate-700">‹</button>'
      + '<div class="text-sm font-semibold text-slate-900 tabular-nums">' + esc(monthLabel) + '</div>'
      + '<button type="button" id="mobile-next-month" aria-label="Nästa månad" class="flex min-h-[44px] min-w-[44px] items-center justify-center rounded-xl border border-slate-200 text-lg font-semibold text-slate-700">›</button>'
      + '</div>'
      + '<div class="grid grid-cols-2 gap-2">'
      + '<button type="button" id="mobile-toggle-realestate" class="min-h-[40px] rounded-xl border px-2.5 text-xs font-semibold '
      + (state.includeRealEstate ? 'border-teal-600 bg-teal-50 text-teal-800' : 'border-slate-200 bg-slate-50 text-slate-600') + '">'
      + (state.includeRealEstate ? '✓ ' : '') + 'Inkl. bostad/lån</button>'
      + '<button type="button" id="mobile-toggle-pension" class="min-h-[40px] rounded-xl border px-2.5 text-xs font-semibold '
      + (state.includePension ? 'border-violet-600 bg-violet-50 text-violet-800' : 'border-slate-200 bg-slate-50 text-slate-600') + '">'
      + (state.includePension ? '✓ ' : '') + 'Inkl. pension</button>'
      + '</div></div>'

      // 2x2 KPI-kort
      + '<div class="grid grid-cols-2 gap-2.5">'
      + '<div class="rounded-2xl border border-slate-200 bg-white p-3.5">'
      + '<div class="text-[11px] font-medium text-slate-500">Utgifter vs. budget</div>'
      + '<div class="mt-1 text-lg font-bold tabular-nums text-slate-900">' + formatKr(exp.actual_sek, 0) + '</div>'
      + '<div class="mt-0.5 text-[11px] text-slate-500 tabular-nums">av ' + formatKr(exp.budget_sek, 0) + '</div>'
      + '<div class="mt-2 h-1.5 w-full overflow-hidden rounded-full bg-slate-100">'
      + '<div class="h-full rounded-full ' + expBarCls + '" style="width:' + expPct + '%"></div></div></div>'

      + '<div class="rounded-2xl border border-slate-200 bg-white p-3.5">'
      + '<div class="text-[11px] font-medium text-slate-500">Resultat / Kvar</div>'
      + '<div class="mt-1 text-lg font-bold tabular-nums ' + (resultSek < 0 ? 'text-rose-700' : 'text-emerald-700') + '">' + formatKr(resultSek, 0) + '</div>'
      + '<div class="mt-0.5 text-[11px] text-slate-500 tabular-nums">Inkomst: ' + formatKr(inc.actual_sek, 0) + '</div></div>'

      + '<div class="rounded-2xl border border-slate-200 bg-white p-3.5">'
      + '<div class="text-[11px] font-medium text-slate-500">Likvida medel</div>'
      + '<div class="mt-1 text-lg font-bold tabular-nums text-slate-900">' + formatKr(nw.available_liquidity_sek, 0) + '</div>'
      + '<div class="mt-0.5 text-[11px] text-slate-500">Bank minus kreditkort</div></div>'

      + '<div class="rounded-2xl border border-slate-200 bg-white p-3.5">'
      + '<div class="text-[11px] font-medium text-slate-500">Nettoförmögenhet</div>'
      + '<div class="mt-1 text-lg font-bold tabular-nums text-slate-900">' + formatKr(nw.net_worth_sek, 0) + '</div>'
      + '<div class="mt-0.5 text-[11px] text-slate-500 tabular-nums">Inv: ' + formatKr(nw.investments_sek, 0)
      + (state.includePension && numVal(nw.pension_sek) > 0 ? ' · Pen: ' + formatKr(nw.pension_sek, 0) : '') + '</div></div>'
      + '</div>'

      // Att göra-remsa
      + (todoHtml ? '<div class="space-y-2">' + todoHtml + '</div>' : '')

      // Diagram (12 mån) — Månadsvis | Rullande 12-mån snitt + end_month
      + (function () {
          var chartsObj = d.charts || {};
          var win = chartsObj.window || {};
          var curYm = currentYearMonth();
          var endYm = win.end_month ? String(win.end_month) : state.chartEndMonth;
          var avail = win.available_months || {};
          var minYm = avail.min ? String(avail.min) : '';
          var maxYm = avail.max ? String(avail.max) : '';
          var rangeLbl = win.range_label ? String(win.range_label) : formatRangeFallback(endYm);
          var periodLbl = win.period_label ? String(win.period_label) : rangeLbl;
          var nwFcCount = Number((d.charts && d.charts.net_worth_series && d.charts.net_worth_series.forecast_count !== undefined)
            ? d.charts.net_worth_series.forecast_count
            : (win.forecast_count || 0));
          var isR12 = state.chartMode === 'r12';
          var atMin = Boolean(minYm && endYm <= minYm);
          var atMax = Boolean(maxYm && endYm >= maxYm);
          var isNow = endYm === curYm;
          var cfTitle = isR12 ? 'Kassaflöde (Rullande 12-mån snitt)' : 'Kassaflöde &amp; Ackumulerad prognos';
          var cfSub = isR12 ? ('Snitt 12 mån · ' + periodLbl) : ('Månadsvis · ' + periodLbl);
          var nwTitle = isR12 ? 'Likviditet &amp; Nettoförmögenhet (Rullande 12-mån snitt)' : 'Likviditet &amp; Nettoförmögenhet';
          var nwSub = isR12
            ? ('Snitt 12 mån · ' + periodLbl)
            : ((nwFcCount > 0 ? 'Månadsslut & budgetprognos' : 'Månadsslut') + ' · ' + periodLbl);

          return '<section class="rounded-2xl border border-slate-200 bg-white p-3.5 space-y-3 overflow-hidden">'
            + '<div class="space-y-2">'
            + '<div class="grid grid-cols-2 rounded-xl border border-slate-200 bg-slate-50 p-0.5 text-xs">'
            + '<button type="button" data-mobile-chart-mode="monthly" class="min-h-[40px] rounded-lg font-semibold '
            + (!isR12 ? 'bg-teal-700 text-white' : 'text-slate-600') + '">Månadsvis</button>'
            + '<button type="button" data-mobile-chart-mode="r12" class="min-h-[40px] rounded-lg font-semibold '
            + (isR12 ? 'bg-teal-700 text-white' : 'text-slate-600') + '">Rullande 12-mån snitt</button>'
            + '</div>'
            + '<div class="flex flex-wrap items-center justify-between gap-2">'
            + '<div class="inline-flex items-center rounded-xl border border-slate-300 bg-white overflow-hidden max-w-full">'
            + '<button type="button" id="mobile-chart-prev" ' + (atMin ? 'disabled ' : '') + 'aria-label="Föregående månad" class="min-h-[44px] min-w-[40px] text-base font-semibold text-slate-700 disabled:opacity-40">‹</button>'
            + '<input type="month" id="mobile-chart-end-month" value="' + esc(endYm) + '"'
            + (minYm ? ' min="' + esc(minYm) + '"' : '') + (maxYm ? ' max="' + esc(maxYm) + '"' : '')
            + ' aria-label="Slutmånad för 12-månadersfönster" class="min-h-[44px] min-w-0 max-w-[140px] border-x border-slate-200 px-2 text-sm font-semibold tabular-nums text-slate-900 bg-white">'
            + '<button type="button" id="mobile-chart-next" ' + (atMax ? 'disabled ' : '') + 'aria-label="Nästa månad" class="min-h-[44px] min-w-[40px] text-base font-semibold text-slate-700 disabled:opacity-40">›</button>'
            + '</div>'
            + (!isNow ? '<button type="button" id="mobile-chart-now" class="min-h-[44px] rounded-xl border border-teal-200 bg-teal-50 px-3 text-xs font-semibold text-teal-800">Nu</button>' : '')
            + '</div>'
            + '<div class="text-[11px] font-medium tabular-nums text-slate-500">12 mån t.o.m.: ' + esc(rangeLbl) + '</div>'
            + '</div>'
            + '<div class="border-t border-slate-100 pt-3 min-w-0">'
            + '<div class="text-xs font-semibold text-slate-900">' + cfTitle + '</div>'
            + '<div class="text-[11px] text-slate-500 tabular-nums mb-1">' + esc(cfSub) + '</div>'
            + '<div id="mobile-cashflow-chart" class="min-h-[240px] w-full overflow-hidden"></div>'
            + '</div>'
            + '<div class="border-t border-slate-100 pt-3 min-w-0">'
            + '<div class="text-xs font-semibold text-slate-900">' + nwTitle + '</div>'
            + '<div class="text-[11px] text-slate-500 tabular-nums mb-1">' + esc(nwSub) + '</div>'
            + '<div id="mobile-networth-chart" class="min-h-[240px] w-full overflow-hidden"></div>'
            + '</div>'
            + '</section>';
        })()

      // Månadens kategoristatus
      + '<section class="rounded-2xl border border-slate-200 bg-white overflow-hidden">'
      + '<div class="border-b border-slate-200 px-4 py-3 text-sm font-semibold text-slate-900">Månadens kategoristatus</div>'
      + groupsHtml
      + '</section>'

      // Kontosaldon
      + '<section class="rounded-2xl border border-slate-200 bg-white overflow-hidden">'
      + '<div class="border-b border-slate-200 px-4 py-3 text-sm font-semibold text-slate-900">Kontosaldon</div>'
      + (accountsHtml || '<div class="p-4 text-sm text-slate-400">Inga aktiva konton.</div>')
      + '</section>'
      + '</div>'
      + renderSubcatSheet();

    // Diagramrendering (ApexCharts)
    if (window.MinEkonomiCharts) {
      var mCharts = d.charts || {};
      var mWin = mCharts.window || {};
      var mPeriodLbl = mWin.period_label ? String(mWin.period_label) : (mWin.range_label ? String(mWin.range_label) : '');
      window.MinEkonomiCharts.renderCashflowChart(
        document.getElementById('mobile-cashflow-chart'),
        Array.isArray(mCharts.monthly_cashflow) ? mCharts.monthly_cashflow : [],
        {
          mode: state.chartMode,
          r12Data: Array.isArray(mCharts.cashflow_r12) ? mCharts.cashflow_r12 : [],
          chartKey: 'mobile_cashflow',
          periodLabel: mPeriodLbl
        }
      );
      window.MinEkonomiCharts.renderNetWorthChart(
        document.getElementById('mobile-networth-chart'),
        mCharts.net_worth_series || null,
        Boolean(state.includeRealEstate),
        Boolean(state.includePension),
        { mode: state.chartMode, chartKey: 'mobile_networth', periodLabel: mPeriodLbl }
      );
    }

    // Händelser
    var mChartModeBtns = main.querySelectorAll('[data-mobile-chart-mode]');
    for (var mci = 0; mci < mChartModeBtns.length; mci++) {
      mChartModeBtns[mci].addEventListener('click', function () {
        var nextMode = this.getAttribute('data-mobile-chart-mode') === 'r12' ? 'r12' : 'monthly';
        if (state.chartMode !== nextMode) {
          state.chartMode = nextMode;
          renderOverview();
        }
      });
    }
    var mChartPrev = document.getElementById('mobile-chart-prev');
    if (mChartPrev) {
      mChartPrev.addEventListener('click', function () {
        var next = shiftYearMonth(state.chartEndMonth, -1);
        var minYm = (d.charts && d.charts.window && d.charts.window.available_months && d.charts.window.available_months.min)
          ? String(d.charts.window.available_months.min) : '';
        if (minYm && next < minYm) return;
        state.chartEndMonth = next;
        loadOverview();
      });
    }
    var mChartNext = document.getElementById('mobile-chart-next');
    if (mChartNext) {
      mChartNext.addEventListener('click', function () {
        var next = shiftYearMonth(state.chartEndMonth, 1);
        var maxYm = (d.charts && d.charts.window && d.charts.window.available_months && d.charts.window.available_months.max)
          ? String(d.charts.window.available_months.max) : '';
        if (maxYm && next > maxYm) return;
        state.chartEndMonth = next;
        loadOverview();
      });
    }
    var mChartInput = document.getElementById('mobile-chart-end-month');
    if (mChartInput) {
      mChartInput.addEventListener('change', function () {
        var val = String(this.value || '').trim();
        if (/^\d{4}-(0[1-9]|1[0-2])$/.test(val)) {
          state.chartEndMonth = val;
          loadOverview();
        }
      });
    }
    var mChartNow = document.getElementById('mobile-chart-now');
    if (mChartNow) {
      mChartNow.addEventListener('click', function () {
        state.chartEndMonth = currentYearMonth();
        loadOverview();
      });
    }
    var prevBtn = document.getElementById('mobile-prev-month');
    if (prevBtn) {
      prevBtn.addEventListener('click', function () {
        if (state.overviewMonth === 1) {
          state.overviewMonth = 12;
          state.overviewYear -= 1;
        } else {
          state.overviewMonth -= 1;
        }
        loadOverview();
      });
    }
    var nextBtn = document.getElementById('mobile-next-month');
    if (nextBtn) {
      nextBtn.addEventListener('click', function () {
        if (state.overviewMonth === 12) {
          state.overviewMonth = 1;
          state.overviewYear += 1;
        } else {
          state.overviewMonth += 1;
        }
        loadOverview();
      });
    }
    var reBtn = document.getElementById('mobile-toggle-realestate');
    if (reBtn) {
      reBtn.addEventListener('click', function () {
        state.includeRealEstate = !state.includeRealEstate;
        loadOverview();
      });
    }
    var pBtn = document.getElementById('mobile-toggle-pension');
    if (pBtn) {
      pBtn.addEventListener('click', function () {
        state.includePension = !state.includePension;
        loadOverview();
      });
    }

    var groupBtns = main.querySelectorAll('[data-mobile-group-toggle]');
    for (var gbi = 0; gbi < groupBtns.length; gbi++) {
      groupBtns[gbi].addEventListener('click', function () {
        var id = Number(this.getAttribute('data-mobile-group-toggle'));
        state.expandedGroupIds[id] = !state.expandedGroupIds[id];
        renderOverview();
      });
    }

    var subBtns = main.querySelectorAll('[data-mobile-subcat]');
    for (var sbi = 0; sbi < subBtns.length; sbi++) {
      subBtns[sbi].addEventListener('click', function () {
        var sid = Number(this.getAttribute('data-mobile-subcat'));
        var sname = this.getAttribute('data-mobile-subcat-name') || 'Underkategori';
        if (sid > 0) openSubcatTransactions(sid, sname);
      });
    }

    var closeSub = main.querySelectorAll('[data-mobile-close-subcat]');
    for (var csi = 0; csi < closeSub.length; csi++) {
      closeSub[csi].addEventListener('click', function () {
        state.subcatSheet = null;
        renderOverview();
      });
    }
    var subBackdrop = main.querySelector('[data-mobile-subcat-backdrop]');
    if (subBackdrop) {
      subBackdrop.addEventListener('click', function (e) {
        if (e.target === subBackdrop) {
          state.subcatSheet = null;
          renderOverview();
        }
      });
    }
  }

  // ---------------------------------------------------------------------------
  // Flik 2 — Granska (/mobile/review)
  // ---------------------------------------------------------------------------
  function loadReviewQueue() {
    state.reviewLoading = true;
    renderReview();

    app().apiFetch('/api/transactions/index.php?tab=review&include_meta=1&per_page=50').then(function (res) {
      var d = res.data || {};
      state.reviewItems = Array.isArray(d.transactions) ? d.transactions : [];
      state.reviewCounts = d.counts || { review: state.reviewItems.length };
      state.reviewBadgeCount = Number(state.reviewCounts.review || state.reviewItems.length || 0);
      if (Array.isArray(d.accounts)) state.reviewAccounts = d.accounts;
      if (Array.isArray(d.category_tree)) {
        state.reviewCategoryTree = d.category_tree;
        state.reviewFlatCategories = flattenCategoryTree(d.category_tree);
      }
      updateBottomBadgeDom();
    }).catch(function (err) {
      app().toast(err.message || 'Kunde inte ladda granskningskön.', 'error');
    }).then(function () {
      state.reviewLoading = false;
      if (activeTabKey(state.activePath) === 'review') renderReview();
    });
  }

  function filteredReviewItems() {
    var list = state.reviewItems || [];
    if (state.reviewFilter === 'ai') {
      return list.filter(function (tx) {
        var src = String(tx.categorization_source || tx.category_status || '').toUpperCase();
        return src === 'AI_PENDING' || src === 'AI_AUTO' || Boolean(tx.ai_suggestion);
      });
    }
    if (state.reviewFilter === 'uncategorized') {
      return list.filter(function (tx) {
        return !txEffectiveCategoryId(tx);
      });
    }
    return list;
  }

  function approveReviewTx(tx) {
    if (!tx) return;
    var catId = txEffectiveCategoryId(tx);
    if (!catId) {
      state.categorySheetTx = tx;
      state.categorySearch = '';
      renderReview();
      app().toast('Välj en kategori för transaktionen.', 'info');
      return;
    }
    app().apiFetch('/api/transactions/review.php', {
      method: 'POST',
      body: {
        transaction_id: tx.id,
        action: 'VERIFIED',
        category_id: Number(catId)
      }
    }).then(function () {
      state.reviewItems = state.reviewItems.filter(function (item) { return Number(item.id) !== Number(tx.id); });
      state.reviewBadgeCount = Math.max(0, state.reviewBadgeCount - 1);
      updateBottomBadgeDom();
      app().toast('Godkänd!', 'success');
      renderReview();
    }).catch(function (err) {
      app().toast(err.message || 'Kunde inte godkänna transaktionen.', 'error');
    });
  }

  function assignReviewCategory(tx, categoryId) {
    if (!tx || !categoryId) return;
    app().apiFetch('/api/transactions/review.php', {
      method: 'POST',
      body: {
        transaction_id: tx.id,
        action: 'VERIFIED',
        category_id: Number(categoryId)
      }
    }).then(function () {
      state.categorySheetTx = null;
      state.categorySearch = '';
      state.reviewItems = state.reviewItems.filter(function (item) { return Number(item.id) !== Number(tx.id); });
      state.reviewBadgeCount = Math.max(0, state.reviewBadgeCount - 1);
      updateBottomBadgeDom();
      app().toast('Kategori sparad och godkänd.', 'success');
      renderReview();
    }).catch(function (err) {
      app().toast(err.message || 'Kunde inte uppdatera kategori.', 'error');
    });
  }

  function toggleExtraordinary(tx) {
    if (!tx) return;
    var next = !tx.is_extraordinary;
    app().apiFetch('/api/transactions/update.php', {
      method: 'PATCH',
      body: { id: tx.id, is_extraordinary: next, extraordinary_note: tx.extraordinary_note || '' }
    }).then(function () {
      tx.is_extraordinary = next;
      app().toast(next ? 'Markerad som extraordinär.' : 'Extraordinär-flagga borttagen.', 'info');
      renderReview();
    }).catch(function (err) {
      app().toast(err.message || 'Kunde inte ändra flagga.', 'error');
    });
  }

  function renderCategoryPickerSheet() {
    var tx = state.categorySheetTx;
    if (!tx) return '';
    var q = state.categorySearch.trim().toLowerCase();
    var filtered = state.reviewFlatCategories.filter(function (c) {
      return !q || c.label.toLowerCase().indexOf(q) >= 0;
    });

    var listHtml = '';
    for (var i = 0; i < filtered.length; i++) {
      var c = filtered[i];
      var selected = Number(tx.category_id) === Number(c.id);
      listHtml += '<button type="button" data-mobile-pick-cat="' + c.id + '" '
        + 'class="flex min-h-[48px] w-full items-center justify-between px-4 py-2.5 text-left text-sm '
        + (selected ? 'bg-teal-50 font-semibold text-teal-800' : 'text-slate-800') + '">'
        + '<span class="truncate">' + esc(c.label) + '</span>'
        + (selected ? '<span>✓</span>' : '') + '</button>';
    }

    return '<div class="fixed inset-0 z-50 flex items-end mobile-sheet-backdrop" data-mobile-cat-backdrop="1">'
      + '<div class="w-full max-h-[82vh] flex flex-col rounded-t-2xl border-t border-slate-200 bg-white shadow-xl">'
      + '<div class="flex items-center justify-between border-b border-slate-200 px-4 py-3">'
      + '<div class="min-w-0"><div class="text-sm font-semibold text-slate-900">Välj kategori</div>'
      + '<div class="truncate text-xs text-slate-500">' + esc(txDescription(tx)) + '</div></div>'
      + '<button type="button" data-mobile-close-cat class="min-h-[44px] min-w-[44px] rounded-lg text-slate-500" aria-label="Stäng">✕</button>'
      + '</div>'
      + '<div class="p-3 border-b border-slate-100">'
      + '<input type="search" id="mobile-cat-search" value="' + esc(state.categorySearch) + '" placeholder="Sök kategori..." '
      + 'class="w-full min-h-[44px] rounded-xl border border-slate-300 px-3.5 text-sm text-slate-900"></div>'
      + '<div class="flex-1 overflow-y-auto divide-y divide-slate-100">' + (listHtml || '<div class="p-5 text-center text-sm text-slate-400">Inga matchande kategorier.</div>') + '</div>'
      + '</div></div>';
  }

  function renderRuleSheet() {
    var tx = state.ruleSheetTx;
    if (!tx || !isFamilyAdmin()) return '';
    var catOpts = '';
    for (var i = 0; i < state.reviewFlatCategories.length; i++) {
      var c = state.reviewFlatCategories[i];
      catOpts += '<option value="' + c.id + '"' + (Number(tx.category_id) === Number(c.id) ? ' selected' : '') + '>' + esc(c.label) + '</option>';
    }
    return '<div class="fixed inset-0 z-50 flex items-end mobile-sheet-backdrop" data-mobile-rule-backdrop="1">'
      + '<form id="mobile-rule-form" class="w-full max-h-[85vh] overflow-y-auto rounded-t-2xl border-t border-slate-200 bg-white p-4 space-y-3 shadow-xl">'
      + '<div class="flex items-center justify-between border-b border-slate-100 pb-2.5">'
      + '<h3 class="text-sm font-semibold text-slate-900">+ Skapa kategoriseringsregel</h3>'
      + '<button type="button" data-mobile-close-rule class="min-h-[44px] min-w-[44px] rounded-lg text-slate-500">✕</button>'
      + '</div>'
      + '<div><label class="block text-xs font-medium text-slate-600 mb-1">Textmönster (innehåller)</label>'
      + '<input type="text" id="mobile-rule-pattern" required value="' + esc(txDescription(tx)) + '" class="w-full min-h-[44px] rounded-xl border border-slate-300 px-3 text-sm"></div>'
      + '<div><label class="block text-xs font-medium text-slate-600 mb-1">Målkategori</label>'
      + '<select id="mobile-rule-category" required class="w-full min-h-[44px] rounded-xl border border-slate-300 bg-white px-3 text-sm">' + catOpts + '</select></div>'
      + '<label class="flex items-center gap-2 text-xs text-slate-700 min-h-[36px]">'
      + '<input type="checkbox" id="mobile-rule-apply" checked class="h-4 w-4 rounded border-slate-300 text-teal-700">'
      + '<span>Applicera direkt på befintliga ej låsta transaktioner</span></label>'
      + '<button type="submit" class="min-h-[44px] w-full rounded-xl bg-teal-700 text-sm font-semibold text-white">Spara regel</button>'
      + '</form></div>';
  }

  function renderReview() {
    var main = document.getElementById('mobile-main');
    if (!main) return;

    if (!currentUser().active_family_id) {
      main.innerHTML = '<div class="rounded-2xl border border-amber-200 bg-amber-50 p-5 text-sm text-amber-900">Välj en aktiv familj för att granska transaktioner.</div>';
      return;
    }

    var items = filteredReviewItems();
    var filterPills = [
      { key: 'all', label: 'Alla' },
      { key: 'ai', label: 'AI-förslag' },
      { key: 'uncategorized', label: 'Okategoriserade' }
    ];
    var pillsHtml = '';
    for (var fi = 0; fi < filterPills.length; fi++) {
      var fp = filterPills[fi];
      var active = state.reviewFilter === fp.key;
      pillsHtml += '<button type="button" data-mobile-review-filter="' + fp.key + '" '
        + 'class="min-h-[38px] rounded-full border px-3.5 text-xs font-semibold '
        + (active ? 'border-teal-700 bg-teal-700 text-white' : 'border-slate-200 bg-white text-slate-600') + '">'
        + fp.label + '</button>';
    }

    var bodyHtml = '';
    if (state.reviewLoading && !state.reviewItems.length) {
      bodyHtml = '<div class="h-56 animate-pulse rounded-2xl border border-slate-200 bg-white"></div>';
    } else if (!items.length) {
      bodyHtml = '<div class="rounded-2xl border border-emerald-200 bg-white p-8 text-center space-y-3">'
        + '<div class="mx-auto flex h-14 w-14 items-center justify-center rounded-full bg-emerald-50 text-2xl text-emerald-600">✓</div>'
        + '<h2 class="text-lg font-semibold text-slate-900">Allt klart!</h2>'
        + '<p class="text-sm text-slate-500">Inga transaktioner väntar på granskning i detta filter.</p>'
        + (isFamilyAdmin()
          ? '<button type="button" id="mobile-run-ai-btn" ' + (state.aiCategorizing ? 'disabled' : '')
            + ' class="mt-2 min-h-[44px] w-full rounded-xl bg-indigo-600 px-4 text-sm font-semibold text-white disabled:opacity-50">'
            + (state.aiCategorizing ? 'Kör AI-kategorisering…' : 'Kör AI-kategorisering på okategoriserade') + '</button>'
          : '')
        + '</div>';
    } else {
      var tx = items[0];
      var amt = numVal(tx.amount_sek);
      var primaryDesc = txDescription(tx);
      var secondaryRaw = txSecondaryRaw(tx, primaryDesc);
      var catName = txCategoryLabel(tx);
      var aiSug = tx.ai_suggestion || null;
      var aiConf = (aiSug && aiSug.confidence_pct !== null && aiSug.confidence_pct !== undefined)
        ? aiSug.confidence_pct
        : (tx.ai_confidence_pct !== null && tx.ai_confidence_pct !== undefined ? tx.ai_confidence_pct : null);
      var aiReason = (aiSug && aiSug.reason) ? String(aiSug.reason) : (tx.ai_reason ? String(tx.ai_reason) : '');
      var isAmbiguous = Boolean(tx.is_ambiguous || tx.always_review);

      var badgeHtml = '';
      if (aiConf !== null && Number(aiConf) > 0) {
        badgeHtml += '<span class="rounded-full bg-indigo-50 border border-indigo-200 px-2.5 py-0.5 text-xs font-semibold text-indigo-700 tabular-nums">AI ' + Math.round(numVal(aiConf)) + ' %</span>';
      } else if (String(tx.categorization_source || '').toUpperCase() === 'AI_PENDING' || aiSug) {
        badgeHtml += '<span class="rounded-full bg-indigo-50 border border-indigo-200 px-2.5 py-0.5 text-xs font-semibold text-indigo-700">AI-förslag</span>';
      }
      if (isAmbiguous) {
        badgeHtml += '<span class="rounded-full bg-amber-50 border border-amber-200 px-2.5 py-0.5 text-xs font-semibold text-amber-800">Tvetydig</span>';
      }
      if (tx.is_extraordinary) {
        badgeHtml += '<span class="rounded-full bg-violet-50 border border-violet-200 px-2.5 py-0.5 text-xs font-semibold text-violet-700">⚡ Extraordinär</span>';
      }

      var acctMeta = esc(tx.account_display_name || '') + (tx.account_number_masked ? ' (' + esc(tx.account_number_masked) + ')' : '');

      bodyHtml = '<div id="mobile-swipe-card" class="mobile-swipe-card rounded-2xl border border-slate-200 bg-white p-5 shadow-sm space-y-4">'
        + '<div>'
        + '<div class="text-base font-bold leading-snug text-slate-900 break-words">' + esc(primaryDesc) + '</div>'
        + (secondaryRaw ? '<div class="mt-1 text-xs text-slate-500 break-words">' + esc(secondaryRaw) + '</div>' : '')
        + '<div class="mt-2 flex flex-wrap items-center gap-x-2 gap-y-0.5 text-xs font-medium text-slate-500 tabular-nums">'
        + '<span>' + esc(tx.booking_date || '') + '</span>'
        + (acctMeta ? '<span>·</span><span>' + acctMeta + '</span>' : '')
        + '</div>'
        + '<div class="mt-2.5 text-2xl font-bold tabular-nums ' + (amt < 0 ? 'text-rose-700' : 'text-emerald-700') + '">' + formatKr(tx.amount_sek, 2) + '</div>'
        + '</div>'
        + (isAmbiguous
          ? '<div class="rounded-xl border border-amber-200 bg-amber-50 px-3 py-2 text-xs font-medium text-amber-900">⚠ Tvetydig leverantör (t.ex. Ellevio/Fortum) — kontrollera belopp/bostad före godkännande.</div>'
          : '')
        + '<div class="rounded-xl bg-slate-50 border border-slate-100 p-3 space-y-1.5">'
        + '<div class="text-[11px] font-semibold uppercase tracking-wider text-slate-400">Föreslagen kategori</div>'
        + '<div class="text-sm font-semibold text-slate-900">' + esc(catName) + '</div>'
        + (badgeHtml ? '<div class="flex flex-wrap gap-1.5 pt-1">' + badgeHtml + '</div>' : '')
        + (aiReason ? '<div class="text-xs text-slate-600 leading-relaxed">' + esc(aiReason) + '</div>' : '')
        + '</div>'
        + '<div class="text-center text-[11px] text-slate-400">Svep höger för godkänn · Svep vänster för byt kategori</div>'
        + '<div class="grid grid-cols-2 gap-2.5">'
        + '<button type="button" id="mobile-tx-change-cat" class="min-h-[48px] rounded-xl border border-slate-300 bg-white text-sm font-semibold text-slate-800">Byt kategori</button>'
        + '<button type="button" id="mobile-tx-approve" class="min-h-[48px] rounded-xl bg-teal-700 text-sm font-semibold text-white">✓ Godkänn</button>'
        + '</div>'
        + '<div class="flex gap-2">'
        + '<button type="button" id="mobile-tx-extra" class="flex-1 min-h-[44px] rounded-xl border border-violet-200 bg-violet-50 text-xs font-semibold text-violet-800">'
        + (tx.is_extraordinary ? 'Ta bort ⚡' : '⚡ Extraordinär') + '</button>'
        + (isFamilyAdmin() ? '<button type="button" id="mobile-tx-rule" class="flex-1 min-h-[44px] rounded-xl border border-slate-200 bg-slate-50 text-xs font-semibold text-slate-700">+ Skapa regel</button>' : '')
        + '</div>'
        + '</div>';

      // Förhandsvisning av nästa kort i kön
      if (items.length > 1) {
        bodyHtml += '<div class="space-y-2">'
          + '<div class="text-xs font-semibold uppercase tracking-wider text-slate-400 px-1">Nästa i kön (' + (items.length - 1) + ')</div>';
        for (var qi = 1; qi < Math.min(items.length, 4); qi++) {
          var nextTx = items[qi];
          bodyHtml += '<div class="flex items-center justify-between gap-2 rounded-xl border border-slate-200 bg-white px-3.5 py-2.5 text-xs">'
            + '<div class="min-w-0 pr-2"><div class="truncate font-medium text-slate-800">' + esc(txDescription(nextTx)) + '</div>'
            + '<div class="text-[11px] text-slate-400 tabular-nums">' + esc(nextTx.booking_date || '') + '</div></div>'
            + '<div class="shrink-0 font-semibold tabular-nums ' + (numVal(nextTx.amount_sek) < 0 ? 'text-rose-700' : 'text-emerald-700') + '">' + formatKr(nextTx.amount_sek, 2) + '</div></div>';
        }
        bodyHtml += '</div>';
      }
    }

    main.innerHTML = '<div class="space-y-3.5">'
      + '<div class="flex items-center justify-between gap-2">'
      + '<div class="text-sm font-semibold text-slate-900 tabular-nums">' + items.length + ' kvar att granska</div>'
      + '<button type="button" id="mobile-review-refresh" class="min-h-[38px] rounded-lg border border-slate-200 bg-white px-3 text-xs font-semibold text-slate-600">Uppdatera</button>'
      + '</div>'
      + '<div class="flex flex-wrap gap-2">' + pillsHtml + '</div>'
      + bodyHtml
      + '</div>'
      + renderCategoryPickerSheet()
      + renderRuleSheet();

    // Events
    var filterBtns = main.querySelectorAll('[data-mobile-review-filter]');
    for (var i = 0; i < filterBtns.length; i++) {
      filterBtns[i].addEventListener('click', function () {
        state.reviewFilter = this.getAttribute('data-mobile-review-filter') || 'all';
        renderReview();
      });
    }

    var refBtn = document.getElementById('mobile-review-refresh');
    if (refBtn) refBtn.addEventListener('click', loadReviewQueue);

    var aiBtn = document.getElementById('mobile-run-ai-btn');
    if (aiBtn) {
      aiBtn.addEventListener('click', function () {
        state.aiCategorizing = true;
        renderReview();
        app().apiFetch('/api/transactions/index.php', {
          method: 'POST',
          body: { use_ai: true }
        }).then(function () {
          app().toast('AI-kategorisering körd!', 'success');
          loadReviewQueue();
        }).catch(function (err) {
          app().toast(err.message || 'Kunde inte köra AI-kategorisering.', 'error');
        }).then(function () {
          state.aiCategorizing = false;
          renderReview();
        });
      });
    }

    if (items.length > 0) {
      var activeTx = items[0];
      var approveBtn = document.getElementById('mobile-tx-approve');
      if (approveBtn) approveBtn.addEventListener('click', function () { approveReviewTx(activeTx); });

      var changeBtn = document.getElementById('mobile-tx-change-cat');
      if (changeBtn) changeBtn.addEventListener('click', function () {
        state.categorySheetTx = activeTx;
        state.categorySearch = '';
        renderReview();
      });

      var extraBtn = document.getElementById('mobile-tx-extra');
      if (extraBtn) extraBtn.addEventListener('click', function () { toggleExtraordinary(activeTx); });

      var ruleBtn = document.getElementById('mobile-tx-rule');
      if (ruleBtn) ruleBtn.addEventListener('click', function () {
        state.ruleSheetTx = activeTx;
        renderReview();
      });

      // Touch-/pointer-svep
      var card = document.getElementById('mobile-swipe-card');
      if (card) {
        var startX = 0;
        var currentDx = 0;
        var dragging = false;
        card.addEventListener('touchstart', function (e) {
          if (e.touches && e.touches.length === 1) {
            startX = e.touches[0].clientX;
            currentDx = 0;
            dragging = true;
          }
        }, { passive: true });
        card.addEventListener('touchmove', function (e) {
          if (!dragging || !e.touches || e.touches.length !== 1) return;
          currentDx = e.touches[0].clientX - startX;
          if (Math.abs(currentDx) > 12) {
            card.style.transform = 'translateX(' + (currentDx * 0.65) + 'px)';
          }
        }, { passive: true });
        card.addEventListener('touchend', function () {
          if (!dragging) return;
          dragging = false;
          card.style.transform = '';
          if (currentDx > 90) {
            approveReviewTx(activeTx);
          } else if (currentDx < -90) {
            state.categorySheetTx = activeTx;
            state.categorySearch = '';
            renderReview();
          }
          currentDx = 0;
        });
      }
    }

    // Kategori-sheet events
    var catSearch = document.getElementById('mobile-cat-search');
    if (catSearch) {
      catSearch.addEventListener('input', function () {
        state.categorySearch = this.value;
        var cursorPos = this.selectionStart;
        renderReview();
        var nextInput = document.getElementById('mobile-cat-search');
        if (nextInput) {
          nextInput.focus();
          try { nextInput.setSelectionRange(cursorPos, cursorPos); } catch (e) {}
        }
      });
    }
    var pickCats = main.querySelectorAll('[data-mobile-pick-cat]');
    for (var pi = 0; pi < pickCats.length; pi++) {
      pickCats[pi].addEventListener('click', function () {
        var cid = Number(this.getAttribute('data-mobile-pick-cat'));
        assignReviewCategory(state.categorySheetTx, cid);
      });
    }
    var closeCat = main.querySelectorAll('[data-mobile-close-cat]');
    for (var cci = 0; cci < closeCat.length; cci++) {
      closeCat[cci].addEventListener('click', function () {
        state.categorySheetTx = null;
        renderReview();
      });
    }
    var catBackdrop = main.querySelector('[data-mobile-cat-backdrop]');
    if (catBackdrop) {
      catBackdrop.addEventListener('click', function (e) {
        if (e.target === catBackdrop) {
          state.categorySheetTx = null;
          renderReview();
        }
      });
    }

    // Regel-sheet events
    var ruleForm = document.getElementById('mobile-rule-form');
    if (ruleForm) {
      ruleForm.addEventListener('submit', function (e) {
        e.preventDefault();
        var pattern = (document.getElementById('mobile-rule-pattern') || {}).value || '';
        var catId = Number((document.getElementById('mobile-rule-category') || {}).value || 0);
        var applyNow = Boolean((document.getElementById('mobile-rule-apply') || {}).checked);
        app().apiFetch('/api/rules/index.php', {
          method: 'POST',
          body: {
            pattern: pattern,
            match_type: 'CONTAINS',
            target_category_id: catId,
            priority: 100
          }
        }).then(function (res) {
          var ruleId = res.data && res.data.rule ? res.data.rule.id : null;
          state.ruleSheetTx = null;
          if (applyNow && ruleId) {
            return app().apiFetch('/api/transactions/recategorize.php', {
              method: 'POST',
              body: { rule_id: ruleId, include_manual: false, run_ai: false, dry_run: false }
            });
          }
          return null;
        }).then(function () {
          app().toast('Regel skapad!', 'success');
          loadReviewQueue();
        }).catch(function (err) {
          app().toast(err.message || 'Kunde inte skapa regel.', 'error');
        });
      });
    }
    var closeRule = main.querySelectorAll('[data-mobile-close-rule]');
    for (var cri = 0; cri < closeRule.length; cri++) {
      closeRule[cri].addEventListener('click', function () {
        state.ruleSheetTx = null;
        renderReview();
      });
    }
    var ruleBackdrop = main.querySelector('[data-mobile-rule-backdrop]');
    if (ruleBackdrop) {
      ruleBackdrop.addEventListener('click', function (e) {
        if (e.target === ruleBackdrop) {
          state.ruleSheetTx = null;
          renderReview();
        }
      });
    }
  }

  // ---------------------------------------------------------------------------
  // Flik 3 — Ladda upp (/mobile/upload)
  // ---------------------------------------------------------------------------
  function loadUploadMeta() {
    Promise.allSettled([
      app().apiFetch('/api/import/bank.php'),
      app().apiFetch('/api/accounts/index.php?include_archived=0')
    ]).then(function (results) {
      if (results[0].status === 'fulfilled' && results[0].value.data) {
        state.uploadBatches = Array.isArray(results[0].value.data.batches) ? results[0].value.data.batches.slice(0, 5) : [];
        if (Array.isArray(results[0].value.data.accounts)) {
          state.uploadAccounts = results[0].value.data.accounts;
        }
      }
      if (results[1].status === 'fulfilled' && results[1].value.data) {
        state.uploadAccounts = Array.isArray(results[1].value.data.accounts) ? results[1].value.data.accounts : state.uploadAccounts;
        state.uploadMembers = Array.isArray(results[1].value.data.family_members) ? results[1].value.data.family_members : [];
      }
      if (activeTabKey(state.activePath) === 'upload') renderUpload();
    });
  }

  function handleMobileFileSelect(file) {
    if (!file || state.uploadBusy) return;
    state.uploadBusy = true;
    state.uploadReceipt = null;
    renderUpload();

    var fd = new FormData();
    fd.append('file', file);

    app().apiUpload('/api/import/universal.php', fd).then(function (res) {
      var data = res.data || {};
      if (data.status === 'NEEDS_CONFIRMATION' && data.staging_token) {
        var previewRows = Array.isArray(data.preview_rows) ? data.preview_rows : (Array.isArray(data.rows) ? data.rows : []);
        var clonedRows = [];
        for (var i = 0; i < previewRows.length; i++) {
          clonedRows.push(Object.assign({}, previewRows[i]));
        }
        var detected = Array.isArray(data.unknown_accounts) ? data.unknown_accounts : (Array.isArray(data.detected_accounts) ? data.detected_accounts : []);
        var decisions = {};
        for (var j = 0; j < detected.length; j++) {
          var da = detected[j];
          var key = da.account_key || da.bidx || da.external_ref || da.masked_label || String(j);
          var isSuggestedLink = (da.suggested_action === 'LINK_EXISTING' && da.suggested_target_account_id) || da.matched_account_id;
          decisions[key] = {
            account_key: da.account_key || key,
            bidx: da.bidx || '',
            label_masked: da.label_masked || da.display_label || '',
            action: isSuggestedLink ? 'LINK_EXISTING' : 'CREATE_NEW',
            target_account_id: da.suggested_target_account_id || da.matched_account_id || '',
            display_name: da.suggested_display_name || da.suggested_name || da.display_label || da.label_masked || '',
            institution: da.suggested_institution || '',
            account_category: da.suggested_account_category || da.suggested_category || 'LIQUID_BANK',
            owner_user_id: currentUser().id || ''
          };
        }
        var unknownTypes = Array.isArray(data.unknown_type_suggestions) ? data.unknown_type_suggestions : [];
        var typeDecisions = {};
        for (var ti = 0; ti < unknownTypes.length; ti++) {
          var ut = unknownTypes[ti];
          if (ut && ut.raw_type_normalized) {
            typeDecisions[ut.raw_type_normalized] = ut.suggested_primitive || '';
          }
        }
        var pairedDup = data.paired_issue_duplicates || { count: 0, samples: [], deduplicate_paired_issue_qty: true };
        state.gateSession = {
          staging_token: data.staging_token,
          data: data,
          rows: clonedRows,
          accountDecisions: decisions,
          unknownTypes: unknownTypes,
          typeDecisions: typeDecisions,
          primitiveOptions: Array.isArray(data.primitive_options) ? data.primitive_options : [],
          pairedIssueDuplicates: pairedDup,
          deduplicatePairedIssueQty: pairedDup.deduplicate_paired_issue_qty !== false,
          defaultAccountId: data.default_account_id || '',
          invertSign: Boolean(data.invert_amount_sign),
          snapshotDate: data.snapshot_date_resolved || data.snapshot_date || new Date().toISOString().slice(0, 10),
          sourceName: (data.profile && data.profile.source_name) || data.source_name || '',
          targetDomain: (data.profile && data.profile.target_domain) || data.target_domain || 'BANK_TRANSACTIONS'
        };
        app().toast('Granska underlaget innan import.', 'info');
      } else {
        state.uploadReceipt = data;
        app().toast('Filen importerades!', 'success');
        loadUploadMeta();
      }
    }).catch(function (err) {
      app().toast(err.message || 'Uppladdningen misslyckades.', 'error');
    }).then(function () {
      state.uploadBusy = false;
      renderUpload();
    });
  }

  function renderBalanceBadge(bc) {
    if (!bc || typeof bc !== 'object') return '';
    if (bc.verified || bc.status === 'OK') {
      return '<div class="rounded-xl border border-emerald-200 bg-emerald-50 px-3 py-2 text-xs font-semibold text-emerald-800">✓ Saldokontroll verifierad (bcmath)</div>';
    }
    if (bc.message || bc.status === 'MISMATCH') {
      return '<div class="rounded-xl border border-amber-200 bg-amber-50 px-3 py-2 text-xs font-semibold text-amber-900">⚠ ' + esc(bc.message || 'Saldoavvikelse upptäckt') + '</div>';
    }
    return '';
  }

  function renderMobileGate() {
    var gs = state.gateSession;
    if (!gs) return '';
    var d = gs.data || {};
    var isDoc = d.extraction_mode === 'AI_DOCUMENT';
    var detected = Array.isArray(d.unknown_accounts) ? d.unknown_accounts : (Array.isArray(d.detected_accounts) ? d.detected_accounts : []);
    var unknownTypes = Array.isArray(gs.unknownTypes) ? gs.unknownTypes : [];
    var pairedDup = gs.pairedIssueDuplicates || { count: 0 };

    var domainOpts = '';
    var domKeys = Object.keys(DOMAIN_LABELS);
    for (var di = 0; di < domKeys.length; di++) {
      var dk = domKeys[di];
      domainOpts += '<option value="' + dk + '"' + (gs.targetDomain === dk ? ' selected' : '') + '>' + esc(DOMAIN_LABELS[dk]) + '</option>';
    }

    var accOpts = '<option value="">— Välj konto —</option>';
    for (var ai = 0; ai < state.uploadAccounts.length; ai++) {
      var ac = state.uploadAccounts[ai];
      accOpts += '<option value="' + ac.id + '">' + esc(ac.display_name || '') + (ac.account_number_masked ? ' (' + esc(ac.account_number_masked) + ')' : '') + '</option>';
    }

    var memberOpts = '';
    for (var mi = 0; mi < state.uploadMembers.length; mi++) {
      var mem = state.uploadMembers[mi];
      var memId = mem.user_id || mem.id;
      memberOpts += '<option value="' + memId + '"' + (Number(memId) === Number(currentUser().id) ? ' selected' : '') + '>' + esc(mem.display_name || mem.email || '') + '</option>';
    }

    var rowCards = '';
    for (var ri = 0; ri < gs.rows.length; ri++) {
      var r = gs.rows[ri];
      var rDate = r.booking_date || r.date || r.transaction_date || r.balance_date || '';
      var rDesc = r.description || r.asset_name || r.label || '';
      var rAmt = r.amount_sek !== undefined ? r.amount_sek : (r.amount !== undefined ? r.amount : (r.balance_sek !== undefined ? r.balance_sek : ''));
      if (isDoc) {
        rowCards += '<div class="rounded-xl border border-slate-200 bg-white p-3 space-y-2">'
          + '<div class="flex items-center justify-between"><span class="text-[11px] font-semibold text-slate-400">Rad ' + (ri + 1) + '</span>'
          + '<button type="button" data-mgate-del-row="' + ri + '" class="min-h-[34px] px-2 text-xs font-semibold text-rose-600">Ta bort</button></div>'
          + '<div class="grid grid-cols-2 gap-2">'
          + '<input type="date" data-mgate-row-idx="' + ri + '" data-mgate-row-field="date" value="' + esc(String(rDate).slice(0, 10)) + '" class="min-h-[40px] rounded-lg border border-slate-300 px-2.5 text-xs tabular-nums">'
          + '<input type="text" data-mgate-row-idx="' + ri + '" data-mgate-row-field="amount" value="' + esc(String(rAmt)) + '" class="min-h-[40px] rounded-lg border border-slate-300 px-2.5 text-right text-xs tabular-nums">'
          + '</div>'
          + '<input type="text" data-mgate-row-idx="' + ri + '" data-mgate-row-field="description" value="' + esc(String(rDesc)) + '" placeholder="Beskrivning" class="w-full min-h-[40px] rounded-lg border border-slate-300 px-2.5 text-xs">'
          + '</div>';
      } else {
        rowCards += '<div class="flex items-center justify-between gap-2 rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-xs">'
          + '<div class="min-w-0"><div class="truncate font-medium text-slate-800">' + esc(String(rDesc)) + '</div>'
          + '<div class="text-[11px] text-slate-400 tabular-nums">' + esc(String(rDate)) + '</div></div>'
          + '<div class="shrink-0 font-semibold tabular-nums ' + (numVal(rAmt) < 0 ? 'text-rose-700' : 'text-emerald-700') + '">' + formatKr(rAmt, 2) + '</div></div>';
      }
    }

    var unknownTypesHtml = '';
    if (unknownTypes.length > 0) {
      var primOpts = Array.isArray(gs.primitiveOptions) ? gs.primitiveOptions : [];
      var utCards = '';
      for (var uti = 0; uti < unknownTypes.length; uti++) {
        var utItem = unknownTypes[uti];
        var utNorm = utItem.raw_type_normalized || '';
        var utSel = (gs.typeDecisions && gs.typeDecisions[utNorm]) || utItem.suggested_primitive || '';
        var utConf = Number(utItem.confidence || 0);
        var utBadgeCls = utConf >= 90 ? 'border-emerald-200 bg-emerald-50 text-emerald-800' : (utConf >= 70 ? 'border-amber-200 bg-amber-50 text-amber-800' : 'border-rose-200 bg-rose-50 text-rose-800');
        var selOpts = '';
        for (var poi = 0; poi < primOpts.length; poi++) {
          var po = primOpts[poi];
          selOpts += '<option value="' + esc(po.code) + '"' + (utSel === po.code ? ' selected' : '') + '>' + esc(po.label) + '</option>';
        }
        utCards += '<div class="rounded-xl border border-slate-200 bg-white p-3.5 space-y-2">'
          + '<div class="flex flex-wrap items-center justify-between gap-2">'
          + '<span class="text-sm font-semibold text-slate-900">' + esc(utItem.raw_type || utNorm) + ' <span class="text-[11px] font-normal text-slate-500 tabular-nums">(' + (utItem.row_count || 0) + ' rader)</span></span>'
          + '<span class="rounded-full border px-2 py-0.5 text-[10px] font-semibold tabular-nums ' + utBadgeCls + '">' + utConf + ' %</span></div>'
          + '<div class="text-[11px] text-slate-500">' + esc(utItem.pattern_badge || '') + '</div>'
          + '<select data-mgate-type-norm="' + esc(utNorm) + '" class="w-full min-h-[44px] rounded-lg border border-slate-300 bg-white px-3 text-xs font-medium text-slate-900">' + selOpts + '</select>'
          + '<div class="text-[11px] text-slate-500">' + esc(utItem.ai_reason || '') + '</div>'
          + '</div>';
      }
      unknownTypesHtml = '<div class="space-y-2">'
        + '<div class="text-xs font-semibold uppercase tracking-wider text-amber-800">Transaktionstyper (' + unknownTypes.length + ')</div>'
        + utCards
        + '</div>';
    }

    var pairedDupHtml = '';
    if (pairedDup && Number(pairedDup.count || 0) > 0) {
      pairedDupHtml = '<label class="flex items-start gap-2.5 rounded-xl border border-teal-200 bg-teal-50/70 p-3 text-xs text-teal-950 min-h-[44px]">'
        + '<input type="checkbox" id="mgate-dedup-paired" ' + (gs.deduplicatePairedIssueQty !== false ? 'checked' : '') + ' class="mt-0.5 h-5 w-5 rounded border-teal-400 text-teal-700">'
        + '<span>Hittade ' + Number(pairedDup.count) + ' dubbelbokade emissionsrader — räkna antalet bara en gång (rekommenderas).</span></label>';
    }

    var accountsHtml = '';
    if (detected.length > 0) {
      for (var dai = 0; dai < detected.length; dai++) {
        var da = detected[dai];
        var key = da.account_key || da.bidx || da.external_ref || da.masked_label || String(dai);
        var dec = gs.accountDecisions[key] || { action: 'CREATE_NEW', account_category: 'LIQUID_BANK', owner_user_id: currentUser().id || '' };
        var isMember = !isFamilyAdmin();

        var catOptions = '';
        var catKeys = Object.keys(ACCOUNT_CATEGORY_LABELS);
        for (var cki = 0; cki < catKeys.length; cki++) {
          var ck = catKeys[cki];
          if (isMember && ck !== 'PENSION') continue;
          catOptions += '<option value="' + ck + '"' + (dec.account_category === ck ? ' selected' : '') + '>' + esc(ACCOUNT_CATEGORY_LABELS[ck]) + '</option>';
        }

        var actLink = dec.action === 'LINK_EXISTING' || dec.action === 'LINK';
        var actCreate = dec.action === 'CREATE_NEW' || dec.action === 'CREATE';
        var actIgnore = dec.action === 'IGNORE_PERMANENT' || dec.action === 'IGNORE';
        var targetAid = dec.target_account_id || dec.account_id || '';
        var newName = dec.display_name || dec.new_account_name || '';

        var labelLine = da.display_label || da.label_masked || da.masked_label || key;
        var matchBadgeHtml = (da.suggested_action === 'LINK_EXISTING' && da.suggested_target_account_id)
          ? '<div class="rounded-lg border border-emerald-200 bg-emerald-50 px-2.5 py-1.5 text-[11px] font-semibold text-emerald-800">'
            + esc(da.suggested_match_reason || ('Förslag: Koppla till ' + (da.suggested_match_label || '')))
            + '</div>'
          : '';
        var dupWarnHtml = actCreate
          ? '<div data-mgate-dup-host="' + esc(key) + '">' + renderMobileDupWarning(key, newName, accounts) + '</div>'
          : '';

        accountsHtml += '<div class="rounded-xl border border-slate-200 bg-white p-3.5 space-y-2.5">'
          + '<div class="flex items-center justify-between gap-2">'
          + '<span class="text-sm font-semibold text-slate-900">' + esc(labelLine) + '</span>'
          + '<span class="text-[11px] text-slate-500 tabular-nums">' + (da.row_count || 0) + ' rader</span></div>'
          + matchBadgeHtml
          + '<select data-mgate-acc-key="' + esc(key) + '" data-mgate-acc-field="action" class="w-full min-h-[44px] rounded-lg border border-slate-300 bg-white px-3 text-xs">'
          + '<option value="LINK_EXISTING"' + (actLink ? ' selected' : '') + '>Koppla till befintligt konto</option>'
          + '<option value="CREATE_NEW"' + (actCreate ? ' selected' : '') + '>Skapa nytt konto</option>'
          + (!isMember ? '<option value="IGNORE_PERMANENT"' + (actIgnore ? ' selected' : '') + '>Ignorera permanent</option>' : '')
          + '</select>'
          + (actLink
            ? '<select data-mgate-acc-key="' + esc(key) + '" data-mgate-acc-field="target_account_id" class="w-full min-h-[44px] rounded-lg border border-slate-300 bg-white px-3 text-xs">'
              + accOpts.replace('value="' + targetAid + '"', 'value="' + targetAid + '" selected') + '</select>'
            : '')
          + (actCreate
            ? '<div class="space-y-2">'
              + '<input type="text" data-mgate-acc-key="' + esc(key) + '" data-mgate-acc-field="display_name" value="' + esc(newName) + '" placeholder="Kontonamn" class="w-full min-h-[44px] rounded-lg border border-slate-300 px-3 text-xs">'
              + dupWarnHtml
              + '<select data-mgate-acc-key="' + esc(key) + '" data-mgate-acc-field="account_category" class="w-full min-h-[44px] rounded-lg border border-slate-300 bg-white px-3 text-xs">' + catOptions + '</select>'
              + (dec.account_category === 'PENSION'
                ? '<select data-mgate-acc-key="' + esc(key) + '" data-mgate-acc-field="owner_user_id" class="w-full min-h-[44px] rounded-lg border border-slate-300 bg-white px-3 text-xs">' + memberOpts + '</select>'
                : '')
              + '</div>'
            : '')
          + '</div>';
      }
    } else {
      accountsHtml = '<div class="rounded-xl border border-slate-200 bg-white p-3.5 space-y-2">'
        + '<label class="block text-xs font-semibold text-slate-700">Målkonto</label>'
        + '<select id="mgate-default-account" class="w-full min-h-[44px] rounded-lg border border-slate-300 bg-white px-3 text-xs">'
        + accOpts.replace('value="' + gs.defaultAccountId + '"', 'value="' + gs.defaultAccountId + '" selected') + '</select></div>';
    }

    return '<div class="space-y-3.5 pb-20">'
      + '<div class="rounded-2xl border border-teal-200 bg-teal-50/50 p-3.5 space-y-2">'
      + '<div class="text-sm font-semibold text-slate-900">Granska före import</div>'
      + (isDoc ? '<p class="text-xs text-slate-600">Originalfilen har redan raderats från servern. Kontrollerade rader sparas krypterat i max 24 h.</p>' : '')
      + renderBalanceBadge(d.balance_check)
      + '<div class="grid grid-cols-1 gap-2 pt-1">'
      + '<input type="text" id="mgate-source-name" value="' + esc(gs.sourceName) + '" placeholder="Källa / Bank" class="w-full min-h-[42px] rounded-lg border border-slate-300 bg-white px-3 text-xs">'
      + '<select id="mgate-domain" class="w-full min-h-[42px] rounded-lg border border-slate-300 bg-white px-3 text-xs">' + domainOpts + '</select>'
      + '<label class="flex items-center gap-2 text-xs text-slate-700 min-h-[36px]">'
      + '<input type="checkbox" id="mgate-invert" ' + (gs.invertSign ? 'checked' : '') + ' class="h-4 w-4 rounded border-slate-300 text-teal-700">'
      + '<span>Invertera belopp (+/−)</span></label>'
      + '<button type="button" id="mgate-preview-btn" ' + (state.uploadPreviewBusy ? 'disabled' : '') + ' class="min-h-[42px] rounded-lg border border-teal-600 bg-white text-xs font-semibold text-teal-800">'
      + (state.uploadPreviewBusy ? 'Kontrollerar…' : 'Räkna om & kontrollera saldo') + '</button>'
      + '</div></div>'

      + pairedDupHtml
      + unknownTypesHtml
      + '<div class="space-y-2">'
      + '<div class="text-xs font-semibold uppercase tracking-wider text-slate-400">Konton &amp; källa</div>'
      + accountsHtml
      + '</div>'

      + '<div class="space-y-2">'
      + '<div class="flex items-center justify-between">'
      + '<span class="text-xs font-semibold uppercase tracking-wider text-slate-400">Rader (' + gs.rows.length + ')</span>'
      + (isDoc ? '<button type="button" id="mgate-add-row" class="min-h-[36px] rounded-lg bg-slate-100 px-3 text-xs font-semibold text-slate-700">+ Lägg till rad</button>' : '')
      + '</div>'
      + rowCards
      + '</div>'
      + '</div>'

      + '<div class="mobile-fixed-above-nav fixed inset-x-0 z-20 border-t border-slate-200 bg-white/95 backdrop-blur px-3.5 py-2.5 flex gap-2">'
      + '<button type="button" id="mgate-cancel-btn" class="flex-1 min-h-[46px] rounded-xl border border-rose-200 bg-rose-50 text-sm font-semibold text-rose-700">Avbryt &amp; radera</button>'
      + '<button type="button" id="mgate-commit-btn" ' + (state.uploadCommitBusy ? 'disabled' : '') + ' class="flex-1 min-h-[46px] rounded-xl bg-teal-700 text-sm font-semibold text-white disabled:opacity-50">'
      + (state.uploadCommitBusy ? 'Importerar…' : 'Bekräfta & importera') + '</button>'
      + '</div>';
  }

  function renderUpload() {
    var main = document.getElementById('mobile-main');
    if (!main) return;

    if (!currentUser().active_family_id) {
      main.innerHTML = '<div class="rounded-2xl border border-amber-200 bg-amber-50 p-5 text-sm text-amber-900">Välj en aktiv familj för att ladda upp filer.</div>';
      return;
    }

    if (state.gateSession) {
      main.innerHTML = renderMobileGate();
      bindMobileGateEvents(main);
      return;
    }

    var receiptHtml = '';
    if (state.uploadReceipt) {
      var r = state.uploadReceipt;
      var balSyncHtml = '';
      if (Number(r.balance_snapshots_upserted || 0) > 0 && Array.isArray(r.updated_account_balances) && r.updated_account_balances.length > 0) {
        balSyncHtml = '<div class="rounded-lg border border-emerald-200 bg-emerald-50/70 p-2.5 text-[11px] text-emerald-900 space-y-0.5">'
          + '<div class="font-semibold">Kontosaldo uppdaterat (' + Number(r.balance_snapshots_upserted) + ')</div>'
          + r.updated_account_balances.map(function (ub) {
            var masked = ub.account_number_masked ? ' (' + esc(ub.account_number_masked) + ')' : '';
            return '<div class="flex items-center justify-between gap-2">'
              + '<span class="truncate">' + esc(ub.account_display_name || 'Konto') + masked + '</span>'
              + '<span class="shrink-0 font-semibold tabular-nums">' + formatKr(ub.latest_balance_sek, 2) + ' (' + esc(ub.latest_snapshot_date || '') + ')</span>'
              + '</div>';
          }).join('')
          + '</div>';
      }
      receiptHtml = '<div class="rounded-2xl border border-emerald-200 bg-white p-4 space-y-2.5">'
        + '<div class="text-sm font-semibold text-emerald-800">✓ Import klar (Batch #' + esc(r.batch_id || '') + ')</div>'
        + '<div class="grid grid-cols-2 gap-2 text-xs">'
        + '<div class="rounded-lg bg-slate-50 p-2.5"><div class="text-slate-500">Nya rader</div><div class="text-base font-bold tabular-nums text-emerald-700">' + (r.inserted_new || 0) + '</div></div>'
        + '<div class="rounded-lg bg-slate-50 p-2.5"><div class="text-slate-500">Dubbletter</div><div class="text-base font-bold tabular-nums text-slate-700">' + (r.skipped_duplicates || 0) + '</div></div>'
        + '</div>' + balSyncHtml + '</div>';
    }

    var batchesHtml = '';
    for (var i = 0; i < state.uploadBatches.length; i++) {
      var b = state.uploadBatches[i];
      batchesHtml += '<div class="flex items-center justify-between gap-2 px-4 py-3 text-xs">'
        + '<div class="min-w-0">'
        + '<div class="truncate font-semibold text-slate-800">' + esc(b.original_file_name || ('Batch #' + b.id)) + '</div>'
        + '<div class="text-[11px] text-slate-400 tabular-nums">' + esc(String(b.created_at || '').slice(0, 16)) + ' · ' + esc(b.source_type || '') + '</div></div>'
        + '<span class="shrink-0 font-semibold tabular-nums text-teal-700">' + (b.inserted_rows || b.row_count || 0) + ' rad</span></div>';
    }

    main.innerHTML = '<div class="space-y-4">'
      + '<div class="rounded-2xl border border-teal-200 bg-white p-4 space-y-3">'
      + '<div><h2 class="text-base font-semibold text-slate-900">Ladda upp underlag</h2>'
      + '<p class="mt-1 text-xs text-slate-500">Skärmdumpar, kvitton, PDF, CSV eller Excel — tolkas automatiskt via tvåspårsmodellen.</p></div>'
      + '<input type="file" id="mobile-file-picker" accept="image/*,.pdf,.csv,.xlsx,.xlsm,.txt" class="hidden">'
      + '<input type="file" id="mobile-camera-picker" accept="image/*" capture="environment" class="hidden">'
      + '<button type="button" id="mobile-pick-file-btn" ' + (state.uploadBusy ? 'disabled' : '') + ' class="flex min-h-[56px] w-full items-center justify-center gap-2.5 rounded-xl bg-teal-700 px-4 text-sm font-semibold text-white disabled:opacity-50">'
      + '<svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12" /></svg>'
      + '<span>' + (state.uploadBusy ? 'Analyserar fil…' : 'Välj skärmdump eller fil') + '</span></button>'
      + '<button type="button" id="mobile-camera-btn" ' + (state.uploadBusy ? 'disabled' : '') + ' class="flex min-h-[56px] w-full items-center justify-center gap-2.5 rounded-xl border border-teal-600 bg-teal-50 px-4 text-sm font-semibold text-teal-800 disabled:opacity-50">'
      + '<svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 9a2 2 0 012-2h.93a2 2 0 001.664-.89l.812-1.22A2 2 0 0110.07 4h3.86a2 2 0 011.664.89l.812 1.22A2 2 0 0018.07 7H19a2 2 0 012 2v9a2 2 0 01-2 2H5a2 2 0 01-2-2V9z" /><circle cx="12" cy="13" r="3" stroke-width="2" /></svg>'
      + '<span>Fota kvitto / underlag</span></button>'
      + '<p class="text-[11px] leading-snug text-slate-500 text-center">Originalfilen raderas automatiskt från servern direkt efter inläsning.</p>'
      + '</div>'
      + receiptHtml
      + '<section class="rounded-2xl border border-slate-200 bg-white overflow-hidden">'
      + '<div class="border-b border-slate-200 px-4 py-3 text-sm font-semibold text-slate-900">Senaste importer</div>'
      + '<div class="divide-y divide-slate-100">' + (batchesHtml || '<div class="p-4 text-xs text-slate-400">Inga importer ännu.</div>') + '</div>'
      + '</section></div>';

    var pickBtn = document.getElementById('mobile-pick-file-btn');
    var fileInp = document.getElementById('mobile-file-picker');
    if (pickBtn && fileInp) {
      pickBtn.addEventListener('click', function () { fileInp.click(); });
      fileInp.addEventListener('change', function () {
        if (this.files && this.files[0]) handleMobileFileSelect(this.files[0]);
      });
    }

    var camBtn = document.getElementById('mobile-camera-btn');
    var camInp = document.getElementById('mobile-camera-picker');
    if (camBtn && camInp) {
      camBtn.addEventListener('click', function () { camInp.click(); });
      camInp.addEventListener('change', function () {
        if (this.files && this.files[0]) handleMobileFileSelect(this.files[0]);
      });
    }
  }

  function findDuplicateAccountByName(name, accounts) {
    var norm = String(name || '').trim().toLowerCase().replace(/\s+/g, ' ');
    if (!norm) return null;
    var list = Array.isArray(accounts) ? accounts : [];
    for (var i = 0; i < list.length; i++) {
      var a = list[i];
      var aNorm = String((a && a.display_name) || '').trim().toLowerCase().replace(/\s+/g, ' ');
      if (aNorm && aNorm === norm) {
        return a;
      }
    }
    return null;
  }

  function renderMobileDupWarning(key, name, accounts) {
    var dup = findDuplicateAccountByName(name, accounts);
    if (!dup) return '';
    var lbl = (dup.display_name || '') + (dup.account_number_masked ? ' (' + dup.account_number_masked + ')' : '');
    return '<div class="rounded-lg border border-amber-300 bg-amber-50 p-2.5 text-xs text-amber-950 space-y-2">'
      + '<div>Det finns redan ett konto som heter <strong>\'' + esc(lbl) + '\'</strong> — vill du koppla till det i stället?</div>'
      + '<button type="button" data-mgate-switch-existing="' + esc(key) + '" data-target-id="' + esc(String(dup.id)) + '" class="min-h-[44px] w-full rounded-lg border border-amber-400 bg-white px-3 text-xs font-semibold text-amber-900">'
      + 'Koppla till befintligt</button></div>';
  }

  function bindMobileGateEvents(main) {
    var gs = state.gateSession;
    if (!gs) return;

    function bindMobileDupButtons(scope) {
      var btns = (scope || main).querySelectorAll('[data-mgate-switch-existing]');
      for (var bi = 0; bi < btns.length; bi++) {
        btns[bi].addEventListener('click', function () {
          var k = this.getAttribute('data-mgate-switch-existing');
          var tid = this.getAttribute('data-target-id') || '';
          if (k && tid) {
            if (!gs.accountDecisions[k]) gs.accountDecisions[k] = { account_key: k };
            gs.accountDecisions[k].action = 'LINK_EXISTING';
            gs.accountDecisions[k].target_account_id = String(tid);
            renderUpload();
          }
        });
      }
    }
    bindMobileDupButtons(main);

    var srcInp = document.getElementById('mgate-source-name');
    if (srcInp) srcInp.addEventListener('input', function () { gs.sourceName = this.value; });
    var domSel = document.getElementById('mgate-domain');
    if (domSel) domSel.addEventListener('change', function () { gs.targetDomain = this.value; });
    var invChk = document.getElementById('mgate-invert');
    if (invChk) invChk.addEventListener('change', function () { gs.invertSign = this.checked; });
    var defAcc = document.getElementById('mgate-default-account');
    if (defAcc) defAcc.addEventListener('change', function () { gs.defaultAccountId = this.value; });

    var accInputs = main.querySelectorAll('[data-mgate-acc-key]');
    for (var ai = 0; ai < accInputs.length; ai++) {
      accInputs[ai].addEventListener('change', function () {
        var key = this.getAttribute('data-mgate-acc-key');
        var field = this.getAttribute('data-mgate-acc-field');
        if (!gs.accountDecisions[key]) gs.accountDecisions[key] = { account_key: key };
        gs.accountDecisions[key][field] = this.value;
        if (field === 'action' || field === 'account_category') renderUpload();
      });
      if (accInputs[ai].getAttribute('data-mgate-acc-field') === 'display_name') {
        accInputs[ai].addEventListener('input', function () {
          var key = this.getAttribute('data-mgate-acc-key');
          if (!gs.accountDecisions[key]) gs.accountDecisions[key] = { account_key: key };
          gs.accountDecisions[key].display_name = this.value;
          var hosts = main.querySelectorAll('[data-mgate-dup-host]');
          for (var hi = 0; hi < hosts.length; hi++) {
            if (hosts[hi].getAttribute('data-mgate-dup-host') === key) {
              hosts[hi].innerHTML = renderMobileDupWarning(key, this.value, state.uploadAccounts || (gs.data && gs.data.family_accounts) || []);
              bindMobileDupButtons(hosts[hi]);
              break;
            }
          }
        });
      }
    }

    var rowInputs = main.querySelectorAll('[data-mgate-row-idx]');
    for (var ri = 0; ri < rowInputs.length; ri++) {
      rowInputs[ri].addEventListener('change', function () {
        var idx = Number(this.getAttribute('data-mgate-row-idx'));
        var field = this.getAttribute('data-mgate-row-field');
        if (!gs.rows[idx]) return;
        if (field === 'date') gs.rows[idx].booking_date = this.value;
        else if (field === 'amount') gs.rows[idx].amount_sek = this.value;
        else if (field === 'description') gs.rows[idx].description = this.value;
      });
    }

    var delBtns = main.querySelectorAll('[data-mgate-del-row]');
    for (var di = 0; di < delBtns.length; di++) {
      delBtns[di].addEventListener('click', function () {
        var idx = Number(this.getAttribute('data-mgate-del-row'));
        gs.rows.splice(idx, 1);
        renderUpload();
      });
    }

    var addBtn = document.getElementById('mgate-add-row');
    if (addBtn) {
      addBtn.addEventListener('click', function () {
        gs.rows.push({
          booking_date: new Date().toISOString().slice(0, 10),
          description: '',
          amount_sek: '0.00'
        });
        renderUpload();
      });
    }

    var dedupChk = document.getElementById('mgate-dedup-paired');
    if (dedupChk) {
      dedupChk.addEventListener('change', function () {
        gs.deduplicatePairedIssueQty = this.checked;
        var pBtn = document.getElementById('mgate-preview-btn');
        if (pBtn) pBtn.click();
      });
    }
    var typeSelects = main.querySelectorAll('[data-mgate-type-norm]');
    for (var tsi = 0; tsi < typeSelects.length; tsi++) {
      typeSelects[tsi].addEventListener('change', function () {
        var norm = this.getAttribute('data-mgate-type-norm');
        if (!gs.typeDecisions) gs.typeDecisions = {};
        if (norm) gs.typeDecisions[norm] = this.value;
        var pBtn = document.getElementById('mgate-preview-btn');
        if (pBtn) pBtn.click();
      });
    }

    var previewBtn = document.getElementById('mgate-preview-btn');
    if (previewBtn) {
      previewBtn.addEventListener('click', function () {
        state.uploadPreviewBusy = true;
        renderUpload();
        app().apiFetch('/api/import/universal-confirm.php', {
          method: 'POST',
          body: {
            action: 'preview',
            staging_token: gs.staging_token,
            source_name: gs.sourceName,
            target_domain: gs.targetDomain,
            invert_amount_sign: gs.invertSign,
            snapshot_date: gs.snapshotDate,
            transaction_type_mappings: gs.typeDecisions || {},
            deduplicate_paired_issue_qty: gs.deduplicatePairedIssueQty !== false,
            rows: gs.rows
          }
        }).then(function (res) {
          gs.data = Object.assign({}, gs.data, res.data || {});
          if (res.data && res.data.paired_issue_duplicates) {
            gs.pairedIssueDuplicates = res.data.paired_issue_duplicates;
          }
          if (res.data && Array.isArray(res.data.preview_rows)) {
            gs.rows = res.data.preview_rows;
          }
          app().toast('Förhandsvisning uppdaterad.', 'info');
        }).catch(function (err) {
          app().toast(err.message || 'Kunde inte räkna om.', 'error');
        }).then(function () {
          state.uploadPreviewBusy = false;
          renderUpload();
        });
      });
    }

    var cancelBtn = document.getElementById('mgate-cancel-btn');
    if (cancelBtn) {
      cancelBtn.addEventListener('click', function () {
        var tok = gs.staging_token;
        state.gateSession = null;
        renderUpload();
        app().apiFetch('/api/import/universal-confirm.php', {
          method: 'POST',
          body: { action: 'cancel', staging_token: tok }
        }).then(function () {
          app().toast('Importen avbröts och raderades.', 'info');
        }).catch(function () {});
      });
    }

    var commitBtn = document.getElementById('mgate-commit-btn');
    if (commitBtn) {
      commitBtn.addEventListener('click', function () {
        state.uploadCommitBusy = true;
        renderUpload();
        var decArr = [];
        var decKeys = Object.keys(gs.accountDecisions);
        for (var k = 0; k < decKeys.length; k++) {
          decArr.push(gs.accountDecisions[decKeys[k]]);
        }
        app().apiFetch('/api/import/universal-confirm.php', {
          method: 'POST',
          body: {
            action: 'commit',
            staging_token: gs.staging_token,
            source_name: gs.sourceName,
            target_domain: gs.targetDomain,
            invert_amount_sign: gs.invertSign,
            snapshot_date: gs.snapshotDate,
            default_account_id: gs.defaultAccountId ? Number(gs.defaultAccountId) : null,
            transaction_type_mappings: gs.typeDecisions || {},
            deduplicate_paired_issue_qty: gs.deduplicatePairedIssueQty !== false,
            account_decisions: decArr,
            rows: gs.rows
          }
        }).then(function (res) {
          state.gateSession = null;
          state.uploadReceipt = res.data || {};
          app().toast('Importen slutfördes!', 'success');
          loadUploadMeta();
        }).catch(function (err) {
          app().toast(err.message || 'Kunde inte slutföra importen.', 'error');
        }).then(function () {
          state.uploadCommitBusy = false;
          renderUpload();
        });
      });
    }
  }

  // ---------------------------------------------------------------------------
  // PC-exklusiva vyer & sekundära vyer
  // ---------------------------------------------------------------------------
  function renderPcOnlyCard(main, path) {
    main.innerHTML = '<div class="rounded-2xl border border-slate-200 bg-white p-6 text-center space-y-4">'
      + '<div class="mx-auto flex h-12 w-12 items-center justify-center rounded-xl bg-slate-100 text-slate-600">'
      + '<svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M9.75 17L9 20l-1 1h8l-1-1-.75-3M3 13h18M5 17h14a2 2 0 002-2V5a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z" /></svg>'
      + '</div>'
      + '<div><h2 class="text-base font-semibold text-slate-900">Anpassad för PC (≥ 1280 px)</h2>'
      + '<p class="mt-1 text-sm text-slate-500">Vyn <strong>' + esc(pageTitleForPath(path)) + '</strong> är utformad för större skärmar. Använd mobilflikarna nedan eller öppna i skrollbart läge.</p></div>'
      + '<div class="grid grid-cols-2 gap-2">'
      + '<a href="/" data-spa-link class="flex min-h-[44px] items-center justify-center rounded-xl bg-teal-700 text-xs font-semibold text-white">Översikt</a>'
      + '<a href="/mobile/review" data-spa-link class="flex min-h-[44px] items-center justify-center rounded-xl border border-slate-300 bg-white text-xs font-semibold text-slate-700">Granska</a>'
      + '<a href="/mobile/upload" data-spa-link class="flex min-h-[44px] items-center justify-center rounded-xl border border-slate-300 bg-white text-xs font-semibold text-slate-700">Ladda upp</a>'
      + '<a href="/chat" data-spa-link class="flex min-h-[44px] items-center justify-center rounded-xl border border-indigo-200 bg-indigo-50 text-xs font-semibold text-indigo-700">Chatt</a>'
      + '</div>'
      + '<button type="button" id="mobile-force-pc-view" class="min-h-[44px] w-full rounded-xl border border-slate-200 bg-slate-50 text-xs font-semibold text-slate-600">Visa ändå i skrollbart läge</button>'
      + '</div>';

    var btn = document.getElementById('mobile-force-pc-view');
    if (btn) {
      btn.addEventListener('click', function () {
        state.allowScrollablePcView = true;
        renderActiveContent();
      });
    }
  }

  function renderActiveContent() {
    var main = document.getElementById('mobile-main');
    if (!main) return;
    var path = state.activePath;
    var u = currentUser();

    if (path === '/') {
      loadOverview();
      return;
    }
    if (path === '/mobile/review' || path === '/transactions') {
      loadReviewQueue();
      return;
    }
    if (path === '/mobile/upload' || path === '/import') {
      renderUpload();
      loadUploadMeta();
      return;
    }
    if (path === '/chat') {
      if (!u.active_family_id) {
        main.innerHTML = '<div class="m-4 rounded-2xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">Välj en aktiv familj för att använda AI-chatten.</div>';
        return;
      }
      var chatOpts = Object.assign({ include_pension: state.includePension }, state.pendingChatContext || {});
      state.pendingChatContext = null;
      window.MinEkonomiChat.mountMobile(main, chatOpts);
      return;
    }

    // PC-exklusiva vyer
    if (path === '/budget' || path === '/admin' || path === '/sysadmin') {
      if (!state.allowScrollablePcView) {
        renderPcOnlyCard(main, path);
        return;
      }
      main.innerHTML = '<div class="mb-3"><a href="/" data-spa-link class="inline-flex min-h-[38px] items-center rounded-lg border border-slate-200 bg-white px-3 text-xs font-semibold text-slate-700">← Tillbaka till Översikt</a></div><div id="mobile-scroll-host" class="mobile-secondary-wrap"></div>';
      var pcHost = document.getElementById('mobile-scroll-host');
      if (path === '/budget' && window.MinEkonomiBudget) window.MinEkonomiBudget.mount(pcHost);
      else if (path === '/admin' && window.MinEkonomiAdmin) window.MinEkonomiAdmin.mount(pcHost);
      else if (path === '/sysadmin' && u.is_system_admin && window.MinEkonomiSysadmin) window.MinEkonomiSysadmin.mount(pcHost);
      return;
    }

    // Användarhandledning (/guide)
    if (path === '/guide') {
      if (window.MinEkonomiGuide) {
        window.MinEkonomiGuide.mount(main, { isMobile: true });
      }
      return;
    }

    // Sekundära vyer från toppmenyn (/investments, /pension, /news)
    var assetMatch = path.match(/^\/investments\/asset\/(\d+)$/);
    if (path === '/investments' || assetMatch) {
      var backBar = assetMatch ? '' : '<div class="mb-3"><a href="/" data-spa-link class="inline-flex min-h-[40px] items-center rounded-xl border border-slate-200 bg-white px-3 text-xs font-semibold text-slate-700">← Tillbaka till Översikt</a></div>';
      main.innerHTML = backBar + '<div id="mobile-secondary-host" class="w-full max-w-full min-w-0"></div>';
      var invHost = document.getElementById('mobile-secondary-host');
      if (window.MinEkonomiInvestments) {
        window.MinEkonomiInvestments.mount(invHost, assetMatch ? Number(assetMatch[1]) : null);
      }
      return;
    }
    main.innerHTML = '<div class="mb-3"><a href="/" data-spa-link class="inline-flex min-h-[40px] items-center rounded-xl border border-slate-200 bg-white px-3 text-xs font-semibold text-slate-700">← Tillbaka till Översikt</a></div><div id="mobile-secondary-host" class="w-full max-w-full min-w-0"></div>';
    var host = document.getElementById('mobile-secondary-host');
    if (path === '/pension' && window.MinEkonomiPension) {
      window.MinEkonomiPension.mount(host);
    } else if (path === '/news' && window.MinEkonomiNews) {
      window.MinEkonomiNews.mount(host);
    }
  }

  function openChatWithContext(opts) {
    state.pendingChatContext = opts || null;
    app().navigate('/chat');
  }

  function mount(path) {
    state.activePath = path || '/';
    state.menuOpen = false;
    state.allowScrollablePcView = false;
    renderShell();
    if (state.activePath !== '/' && activeTabKey(state.activePath) !== 'review') {
      refreshReviewBadge();
    }
  }

  function clearState() {
    state.menuOpen = false;
    state.reviewBadgeCount = 0;
    state.overviewData = null;
    state.expandedGroupIds = {};
    state.subcatSheet = null;
    state.reviewItems = [];
    state.reviewAccounts = [];
    state.reviewCategoryTree = [];
    state.reviewFlatCategories = [];
    state.categorySheetTx = null;
    state.ruleSheetTx = null;
    state.uploadReceipt = null;
    state.uploadBatches = [];
    state.uploadAccounts = [];
    state.uploadMembers = [];
    state.gateSession = null;
    state.pendingChatContext = null;
  }

  return {
    mount: mount,
    clearState: clearState,
    refreshReviewBadge: refreshReviewBadge,
    openChatWithContext: openChatWithContext
  };
})();
