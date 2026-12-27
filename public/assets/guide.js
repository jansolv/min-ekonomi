/**
 * Min Ekonomi — Inbyggd Användarhandledning (/guide)
 * Vanilla JS IIFE (ES5-kompatibel), 0 ES-moduler, PC + Mobil (PWA).
 */
window.MinEkonomiGuide = (function () {
  'use strict';

  var state = {
    guide: null,
    loading: false,
    error: null,
    searchQuery: '',
    activeSectionId: '',
    matchIndex: 0,
    matchCount: 0,
    scrollCleanup: null,
    searchTimer: null
  };

  function app() {
    return window.MinEkonomiApp;
  }

  function esc(val) {
    return app().escapeHtml(val);
  }

  function cleanupScrollListener() {
    if (typeof state.scrollCleanup === 'function') {
      state.scrollCleanup();
      state.scrollCleanup = null;
    }
    if (state.searchTimer) {
      clearTimeout(state.searchTimer);
      state.searchTimer = null;
    }
  }

  function clearState() {
    cleanupScrollListener();
    state.guide = null;
    state.loading = false;
    state.error = null;
    state.searchQuery = '';
    state.activeSectionId = '';
    state.matchIndex = 0;
    state.matchCount = 0;
  }

  function renderSkeleton(container, isMobile) {
    var pad = isMobile ? 'p-4' : 'p-6 md:p-8';
    container.innerHTML = ''
      + '<div class="space-y-4">'
      + '  <div class="rounded-2xl border border-slate-200 bg-white ' + pad + ' animate-pulse space-y-3">'
      + '    <div class="h-6 w-56 rounded bg-slate-200"></div>'
      + '    <div class="flex gap-2"><div class="h-5 w-20 rounded-full bg-slate-100"></div><div class="h-5 w-24 rounded-full bg-slate-100"></div></div>'
      + '    <div class="h-10 w-full max-w-md rounded-xl bg-slate-100"></div>'
      + '  </div>'
      + '  <div class="rounded-2xl border border-slate-200 bg-white ' + pad + ' animate-pulse space-y-3">'
      + '    <div class="h-5 w-64 rounded bg-slate-200"></div>'
      + '    <div class="h-4 w-full rounded bg-slate-100"></div>'
      + '    <div class="h-4 w-5/6 rounded bg-slate-100"></div>'
      + '    <div class="h-4 w-4/6 rounded bg-slate-100"></div>'
      + '  </div>'
      + '</div>';
  }

  function renderError(container, isMobile, message) {
    var pad = isMobile ? 'p-5' : 'p-6';
    container.innerHTML = ''
      + '<div class="rounded-2xl border border-rose-200 bg-rose-50 ' + pad + ' text-rose-900 space-y-3">'
      + '  <div class="text-sm font-semibold">Kunde inte ladda användarhandledningen</div>'
      + '  <p class="text-sm text-rose-800">' + esc(message || 'Ett oväntat fel inträffade.') + '</p>'
      + '  <button type="button" id="guide-retry-btn" class="inline-flex min-h-[44px] items-center rounded-xl bg-rose-700 px-4 py-2 text-xs font-semibold text-white hover:bg-rose-800">Försök igen</button>'
      + '</div>';

    var retryBtn = document.getElementById('guide-retry-btn');
    if (retryBtn) {
      retryBtn.addEventListener('click', function () {
        state.guide = null;
        state.error = null;
        mount(container, { isMobile: isMobile });
      });
    }
  }

  function buildTocLinksHtml(toc, isMobile) {
    var html = '';
    var list = Array.isArray(toc) ? toc : [];
    for (var i = 0; i < list.length; i++) {
      var item = list[i];
      var isSub = item.level >= 3;
      var active = state.activeSectionId === item.id;
      var baseCls = isMobile
        ? 'flex min-h-[44px] items-center justify-between gap-2 rounded-lg px-3 py-2 text-sm transition-colors '
        : 'flex items-center justify-between gap-2 rounded-lg px-2.5 py-1.5 text-xs transition-colors ';
      var indentCls = isSub ? 'pl-5 ' : '';
      var stateCls = active
        ? 'bg-teal-50 text-teal-800 font-semibold border border-teal-200/80'
        : 'text-slate-600 hover:bg-slate-100 hover:text-slate-900 border border-transparent';
      var badge = item.is_admin
        ? '<span class="shrink-0 rounded bg-amber-100 px-1.5 py-0.5 text-[10px] font-semibold text-amber-800">SYS</span>'
        : '';
      html += '<a href="#' + esc(item.id) + '" data-guide-toc-link="' + esc(item.id) + '" class="' + baseCls + indentCls + stateCls + '">'
        + '<span class="truncate">' + esc(item.title) + '</span>'
        + badge
        + '</a>';
    }
    return html;
  }

  function smoothScrollToId(id) {
    if (!id) return;
    var el = document.getElementById(id);
    if (!el) return;
    if (el.tagName && el.tagName.toLowerCase() === 'details') {
      el.open = true;
    }
    try {
      el.scrollIntoView({ behavior: 'smooth', block: 'start' });
    } catch (e) {
      el.scrollIntoView(true);
    }
    setActiveTocItem(id);
  }

  function setActiveTocItem(id) {
    if (!id) return;
    state.activeSectionId = id;
    var links = document.querySelectorAll('[data-guide-toc-link]');
    for (var i = 0; i < links.length; i++) {
      var link = links[i];
      var match = link.getAttribute('data-guide-toc-link') === id;
      if (match) {
        link.classList.add('bg-teal-50', 'text-teal-800', 'font-semibold', 'border-teal-200/80');
        link.classList.remove('text-slate-600', 'border-transparent');
      } else {
        link.classList.remove('bg-teal-50', 'text-teal-800', 'font-semibold', 'border-teal-200/80');
        link.classList.add('text-slate-600', 'border-transparent');
      }
    }
  }

  function setupScrollSpy(toc) {
    cleanupScrollListener();
    if (!Array.isArray(toc) || toc.length === 0) return;

    var ticking = false;
    function updateActive() {
      ticking = false;
      var offset = 115;
      var currentId = toc[0].id;
      for (var i = 0; i < toc.length; i++) {
        var el = document.getElementById(toc[i].id);
        if (!el) continue;
        var rect = el.getBoundingClientRect();
        if (rect.top <= offset) {
          currentId = toc[i].id;
        } else {
          break;
        }
      }
      if (currentId !== state.activeSectionId) {
        setActiveTocItem(currentId);
      }
    }

    function onScroll() {
      if (!ticking) {
        ticking = true;
        window.requestAnimationFrame(updateActive);
      }
    }

    window.addEventListener('scroll', onScroll, { passive: true });
    state.scrollCleanup = function () {
      window.removeEventListener('scroll', onScroll);
    };
    updateActive();
  }

  function highlightMatchesInArticle(articleEl, query) {
    var trimmed = (query || '').trim();
    if (trimmed.length < 2) {
      return [];
    }

    var qLower = trimmed.toLowerCase();
    var textNodes = [];
    var walker = document.createTreeWalker(articleEl, NodeFilter.SHOW_TEXT, null, false);
    var node;
    while ((node = walker.nextNode())) {
      if (!node.nodeValue || node.nodeValue.toLowerCase().indexOf(qLower) === -1) {
        continue;
      }
      var parent = node.parentNode;
      if (parent && parent.nodeName) {
        var tag = parent.nodeName.toUpperCase();
        if (tag === 'SCRIPT' || tag === 'STYLE' || tag === 'MARK') {
          continue;
        }
      }
      textNodes.push(node);
    }

    var marks = [];
    for (var i = 0; i < textNodes.length; i++) {
      var tn = textNodes[i];
      var text = tn.nodeValue;
      var lower = text.toLowerCase();
      var start = 0;
      var idx = lower.indexOf(qLower, start);
      if (idx === -1) continue;

      var frag = document.createDocumentFragment();
      while (idx !== -1) {
        if (idx > start) {
          frag.appendChild(document.createTextNode(text.slice(start, idx)));
        }
        var mark = document.createElement('mark');
        mark.className = 'guide-mark';
        mark.textContent = text.slice(idx, idx + trimmed.length);
        frag.appendChild(mark);
        marks.push(mark);
        start = idx + trimmed.length;
        idx = lower.indexOf(qLower, start);
      }
      if (start < text.length) {
        frag.appendChild(document.createTextNode(text.slice(start)));
      }
      if (tn.parentNode) {
        tn.parentNode.replaceChild(frag, tn);
      }
    }

    // Öppna hopfällbar ändringshistorik om en träff finns inuti den.
    var changelog = articleEl.querySelector('details.guide-changelog');
    if (changelog && changelog.querySelector('mark.guide-mark')) {
      changelog.open = true;
    }

    return marks;
  }

  function dimTocByMatches(articleEl, toc, hasQuery) {
    var links = document.querySelectorAll('[data-guide-toc-link]');
    if (!hasQuery) {
      for (var r = 0; r < links.length; r++) {
        links[r].classList.remove('opacity-40');
      }
      return;
    }

    var matchedSectionIds = {};
    var marks = articleEl.querySelectorAll('mark.guide-mark');
    for (var m = 0; m < marks.length; m++) {
      var el = marks[m];
      // Hitta närmaste föregående rubrik i articleEl.
      var bestId = '';
      for (var t = 0; t < toc.length; t++) {
        var heading = document.getElementById(toc[t].id);
        if (!heading) continue;
        var pos = heading.compareDocumentPosition(el);
        if (pos & Node.DOCUMENT_POSITION_FOLLOWING || heading.contains(el)) {
          bestId = toc[t].id;
        }
      }
      if (bestId) {
        matchedSectionIds[bestId] = true;
      }
    }

    for (var j = 0; j < links.length; j++) {
      var secId = links[j].getAttribute('data-guide-toc-link');
      if (matchedSectionIds[secId]) {
        links[j].classList.remove('opacity-40');
      } else {
        links[j].classList.add('opacity-40');
      }
    }
  }

  function focusActiveMark(articleEl, scrollToIt) {
    var marks = articleEl.querySelectorAll('mark.guide-mark');
    state.matchCount = marks.length;

    var counterEl = document.getElementById('guide-search-count');
    var navWrap = document.getElementById('guide-search-nav');
    var clearBtn = document.getElementById('guide-search-clear');

    var hasQuery = (state.searchQuery || '').trim().length > 0;
    if (clearBtn) {
      clearBtn.classList.toggle('hidden', !hasQuery);
    }

    if (!marks.length) {
      state.matchIndex = 0;
      if (counterEl) {
        counterEl.textContent = (state.searchQuery || '').trim().length >= 2 ? '0 träffar' : '';
      }
      if (navWrap) {
        navWrap.classList.add('hidden');
      }
      return;
    }

    if (state.matchIndex >= marks.length) state.matchIndex = 0;
    if (state.matchIndex < 0) state.matchIndex = marks.length - 1;

    for (var i = 0; i < marks.length; i++) {
      marks[i].classList.toggle('guide-mark-active', i === state.matchIndex);
    }

    if (counterEl) {
      counterEl.textContent = (state.matchIndex + 1) + ' / ' + marks.length;
    }
    if (navWrap) {
      navWrap.classList.remove('hidden');
    }

    if (scrollToIt) {
      var active = marks[state.matchIndex];
      try {
        active.scrollIntoView({ behavior: 'smooth', block: 'center' });
      } catch (e) {
        active.scrollIntoView(true);
      }
    }
  }

  function renderGuide(container, isMobile) {
    var g = state.guide;
    if (!g) return;

    var toc = Array.isArray(g.toc) ? g.toc : [];
    if (!state.activeSectionId && toc.length > 0) {
      state.activeSectionId = toc[0].id;
    }

    var metaPills = '';
    if (g.doc_version) {
      metaPills += '<span class="inline-flex items-center rounded-full border border-teal-200 bg-teal-50 px-2.5 py-0.5 text-xs font-medium text-teal-800 tabular-nums">Guide ' + esc(g.doc_version) + '</span>';
    }
    if (g.app_version && g.app_version !== '0.0.0-dev') {
      metaPills += '<span class="inline-flex items-center rounded-full border border-slate-200 bg-slate-100 px-2.5 py-0.5 text-xs font-medium text-slate-700 tabular-nums">App v' + esc(g.app_version) + '</span>';
    }
    if (g.updated_at) {
      metaPills += '<span class="inline-flex items-center rounded-full border border-slate-200 bg-white px-2.5 py-0.5 text-xs text-slate-500 tabular-nums">Uppdaterad ' + esc(g.updated_at) + '</span>';
    }

    var headerHtml = ''
      + '<section class="rounded-2xl border border-slate-200 bg-white ' + (isMobile ? 'p-4 space-y-3' : 'p-5 md:p-6 space-y-4') + ' shadow-sm">'
      + '  <div class="flex flex-wrap items-start justify-between gap-3">'
      + '    <div class="min-w-0 space-y-1.5">'
      + '      <h2 class="text-lg md:text-xl font-semibold tracking-tight text-slate-900">Användarhandledning</h2>'
      + '      <div class="flex flex-wrap items-center gap-1.5">' + metaPills + '</div>'
      + '    </div>'
      + '    <button type="button" id="guide-print-btn" class="guide-print-hide hidden md:inline-flex items-center gap-1.5 rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50">'
      + '      <svg class="h-4 w-4 text-slate-500" fill="none" viewBox="0 0 24 24" stroke="currentColor">'
      + '        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z" />'
      + '      </svg>'
      + '      <span>Skriv ut</span>'
      + '    </button>'
      + '  </div>'
      + '  <div class="guide-search-bar flex flex-wrap items-center gap-2">'
      + '    <div class="relative flex-1 min-w-[200px]">'
      + '      <svg class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" fill="none" viewBox="0 0 24 24" stroke="currentColor">'
      + '        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M21 21l-4.35-4.35M10.5 18a7.5 7.5 0 100-15 7.5 7.5 0 000 15z" />'
      + '      </svg>'
      + '      <input id="guide-search-input" type="search" value="' + esc(state.searchQuery) + '" placeholder="Sök i användarhandledningen…" class="w-full min-h-[44px] md:min-h-[38px] rounded-xl border border-slate-300 bg-slate-50 pl-9 pr-9 text-sm text-slate-900 placeholder:text-slate-400 focus:border-teal-600 focus:bg-white focus:outline-none focus:ring-2 focus:ring-teal-600/20">'
      + '      <button type="button" id="guide-search-clear" aria-label="Rensa sökning" class="hidden absolute right-2 top-1/2 -translate-y-1/2 flex h-7 w-7 items-center justify-center rounded-lg text-slate-400 hover:bg-slate-200 hover:text-slate-700">✕</button>'
      + '    </div>'
      + '    <div id="guide-search-nav" class="hidden flex items-center gap-1">'
      + '      <span id="guide-search-count" class="px-1.5 text-xs font-medium text-slate-600 tabular-nums"></span>'
      + '      <button type="button" id="guide-search-prev" aria-label="Föregående träff" class="inline-flex min-h-[38px] min-w-[38px] items-center justify-center rounded-lg border border-slate-300 bg-white text-xs font-semibold text-slate-700 hover:bg-slate-50">↑</button>'
      + '      <button type="button" id="guide-search-next" aria-label="Nästa träff" class="inline-flex min-h-[38px] min-w-[38px] items-center justify-center rounded-lg border border-slate-300 bg-white text-xs font-semibold text-slate-700 hover:bg-slate-50">↓</button>'
      + '    </div>'
      + '  </div>'
      + '</section>';

    var bodyHtml = '';
    if (isMobile) {
      var mobileToc = toc.length > 0
        ? '<details id="guide-mobile-toc" class="guide-toc-mobile rounded-2xl border border-slate-200 bg-white">'
          + '<summary class="flex min-h-[48px] cursor-pointer items-center justify-between px-4 py-3 text-sm font-semibold text-slate-900 list-none">'
          + '  <span>Innehållsförteckning (' + toc.length + ' kapitel)</span>'
          + '  <span class="guide-toc-chevron text-slate-400 text-xs">▼</span>'
          + '</summary>'
          + '<nav class="border-t border-slate-100 p-2 space-y-1" aria-label="Innehållsförteckning">'
          + buildTocLinksHtml(toc, true)
          + '</nav></details>'
        : '';

      bodyHtml = '<div class="space-y-4 w-full max-w-full min-w-0">'
        + headerHtml
        + mobileToc
        + '<article id="guide-article" class="guide-article rounded-2xl border border-slate-200 bg-white p-4 min-w-0 max-w-full shadow-sm">'
        + g.html
        + '</article>'
        + '<div class="guide-print-hide flex justify-center pt-1 pb-4">'
        + '  <button type="button" id="guide-top-btn" class="inline-flex min-h-[44px] items-center gap-1.5 rounded-xl border border-slate-300 bg-white px-5 py-2.5 text-sm font-semibold text-slate-700 shadow-sm">↑ Till toppen</button>'
        + '</div>'
        + '</div>';
    } else {
      var desktopToc = toc.length > 0
        ? '<aside class="guide-toc-desktop hidden lg:block sticky top-[72px] max-h-[calc(100vh-96px)] overflow-y-auto rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">'
          + '<div class="mb-2.5 px-2 text-[11px] font-semibold uppercase tracking-wider text-slate-400">Innehåll</div>'
          + '<nav class="space-y-1" aria-label="Innehållsförteckning">'
          + buildTocLinksHtml(toc, false)
          + '</nav></aside>'
        : '';

      bodyHtml = '<div class="space-y-5">'
        + headerHtml
        + '<div class="grid grid-cols-1 lg:grid-cols-[260px_minmax(0,1fr)] gap-6 items-start">'
        + desktopToc
        + '<div class="rounded-2xl border border-slate-200 bg-white p-6 md:p-8 shadow-sm min-w-0">'
        + '  <article id="guide-article" class="guide-article max-w-[74ch]">' + g.html + '</article>'
        + '</div>'
        + '</div>'
        + '</div>';
    }

    container.innerHTML = bodyHtml;
    bindGuideEvents(container, isMobile, toc);
    setupScrollSpy(toc);

    // Återapplicera eventuell aktiv sökning direkt vid omrendering.
    if ((state.searchQuery || '').trim().length >= 2) {
      applySearch(state.searchQuery, toc, false);
    }
  }

  function applySearch(query, toc, scrollToFirst) {
    state.searchQuery = query;
    var articleEl = document.getElementById('guide-article');
    if (!articleEl || !state.guide) return;

    articleEl.innerHTML = state.guide.html;
    state.matchIndex = 0;
    var marks = highlightMatchesInArticle(articleEl, query);
    dimTocByMatches(articleEl, toc, (query || '').trim().length >= 2);
    focusActiveMark(articleEl, scrollToFirst && marks.length > 0);
  }

  function bindGuideEvents(container, isMobile, toc) {
    var printBtn = document.getElementById('guide-print-btn');
    if (printBtn) {
      printBtn.addEventListener('click', function () {
        window.print();
      });
    }

    var topBtn = document.getElementById('guide-top-btn');
    if (topBtn) {
      topBtn.addEventListener('click', function () {
        try {
          window.scrollTo({ top: 0, behavior: 'smooth' });
        } catch (e) {
          window.scrollTo(0, 0);
        }
      });
    }

    var tocLinks = container.querySelectorAll('[data-guide-toc-link]');
    for (var i = 0; i < tocLinks.length; i++) {
      tocLinks[i].addEventListener('click', function (e) {
        e.preventDefault();
        var targetId = this.getAttribute('data-guide-toc-link');
        if (isMobile) {
          var mobileToc = document.getElementById('guide-mobile-toc');
          if (mobileToc) mobileToc.open = false;
        }
        smoothScrollToId(targetId);
      });
    }

    var articleEl = document.getElementById('guide-article');
    if (articleEl) {
      articleEl.addEventListener('click', function (e) {
        var link = e.target.closest('a');
        if (!link) return;
        if (link.getAttribute('data-guide-spa-link') === '1') {
          e.preventDefault();
          var href = link.getAttribute('href');
          if (href) app().navigate(href);
          return;
        }
        var rawHref = link.getAttribute('href') || '';
        if (rawHref.indexOf('#') === 0 && rawHref.length > 1) {
          e.preventDefault();
          smoothScrollToId(rawHref.slice(1));
        }
      });
    }

    var searchInput = document.getElementById('guide-search-input');
    var clearBtn = document.getElementById('guide-search-clear');
    var prevBtn = document.getElementById('guide-search-prev');
    var nextBtn = document.getElementById('guide-search-next');

    if (searchInput) {
      searchInput.addEventListener('input', function () {
        var val = searchInput.value;
        if (clearBtn) {
          clearBtn.classList.toggle('hidden', val.trim().length === 0);
        }
        if (state.searchTimer) clearTimeout(state.searchTimer);
        state.searchTimer = setTimeout(function () {
          applySearch(val, toc, true);
        }, 150);
      });
      searchInput.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') {
          e.preventDefault();
          if (state.matchCount > 0 && articleEl) {
            state.matchIndex = (state.matchIndex + (e.shiftKey ? -1 : 1) + state.matchCount) % state.matchCount;
            focusActiveMark(articleEl, true);
          } else {
            applySearch(searchInput.value, toc, true);
          }
        }
      });
    }

    if (clearBtn && searchInput) {
      clearBtn.addEventListener('click', function () {
        searchInput.value = '';
        applySearch('', toc, false);
        searchInput.focus();
      });
    }

    if (prevBtn && articleEl) {
      prevBtn.addEventListener('click', function () {
        if (state.matchCount === 0) return;
        state.matchIndex--;
        focusActiveMark(articleEl, true);
      });
    }

    if (nextBtn && articleEl) {
      nextBtn.addEventListener('click', function () {
        if (state.matchCount === 0) return;
        state.matchIndex++;
        focusActiveMark(articleEl, true);
      });
    }
  }

  function mount(container, options) {
    if (!container) return;
    cleanupScrollListener();
    var isMobile = !!(options && options.isMobile);

    if (state.guide) {
      renderGuide(container, isMobile);
      return;
    }

    renderSkeleton(container, isMobile);
    state.loading = true;
    state.error = null;

    app().apiFetch('/api/help/guide.php').then(function (res) {
      state.loading = false;
      state.guide = res.data || null;
      if (!state.guide) {
        renderError(container, isMobile, 'Tomt svar från servern.');
        return;
      }
      renderGuide(container, isMobile);
    }).catch(function (err) {
      state.loading = false;
      state.error = (err && err.message) ? err.message : 'Kunde inte hämta guiden.';
      renderError(container, isMobile, state.error);
    });
  }

  return {
    mount: mount,
    clearState: clearState
  };
})();
