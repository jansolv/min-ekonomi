'use strict';

/**
 * Min Ekonomi — AI-Chatt (/chat & global slide-over drawer, Fas 1.5, v1.0.0)
 * XSS-säker Markdown-rendering, upp till 4 inline ApexCharts per svar,
 * klickbara uppföljningsfrågor och 3-läges modellväljare (Snabb / Standard / Djupanalys).
 */
window.MinEkonomiChat = (() => {
  const MODE_OPTIONS = [
    ['fast', 'Snabb'],
    ['standard', 'Standard'],
    ['deep', 'Djupanalys'],
  ];

  const state = {
    mode: 'full', // full | drawer
    container: null,
    sessions: [],
    activeSession: null,
    messages: [],
    modelMode: 'standard',
    contextFilters: {},
    loading: false,
    sending: false,
    draft: '',
  };

  function esc(val) {
    return window.MinEkonomiApp.escapeHtml(val);
  }

  function formatCostBadge(usd, sek) {
    const u = Number(usd || 0);
    const s = Number(sek || 0);
    if (u <= 0 && s <= 0) return '';
    return `$${u.toFixed(4)} ≈ ${s.toFixed(2).replace('.', ',')} kr`;
  }

  /**
   * Strikt XSS-säker Markdown-renderare.
   * Escape:ar ALL HTML först och tillåter enbart säkra konstruktioner:
   * p, ul, ol, li, strong, em, code, br.
   */
  function renderSafeMarkdown(rawText) {
    const escaped = esc(rawText || '');
    const formatInline = (line) => line
      .replace(/`([^`]+)`/g, '<code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-[11px] text-slate-800">$1</code>')
      .replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>')
      .replace(/\*([^*\n]+)\*/g, '<em>$1</em>');

    const lines = escaped.replace(/\r\n/g, '\n').split('\n');
    const html = [];
    let listType = null;

    const closeList = () => {
      if (listType) {
        html.push(listType === 'ul' ? '</ul>' : '</ol>');
        listType = null;
      }
    };

    for (const line of lines) {
      const trimmed = line.trim();
      if (trimmed === '') {
        closeList();
        continue;
      }
      const ulMatch = trimmed.match(/^[-•*]\s+(.*)$/);
      const olMatch = trimmed.match(/^\d+\.\s+(.*)$/);
      if (ulMatch) {
        if (listType !== 'ul') {
          closeList();
          html.push('<ul class="list-disc pl-5 space-y-1 text-slate-800">');
          listType = 'ul';
        }
        html.push(`<li>${formatInline(ulMatch[1])}</li>`);
      } else if (olMatch) {
        if (listType !== 'ol') {
          closeList();
          html.push('<ol class="list-decimal pl-5 space-y-1 text-slate-800">');
          listType = 'ol';
        }
        html.push(`<li>${formatInline(olMatch[1])}</li>`);
      } else {
        closeList();
        html.push(`<p class="leading-relaxed">${formatInline(trimmed)}</p>`);
      }
    }
    closeList();
    return html.join('');
  }

  async function loadHistory(sessionId = null) {
    state.loading = true;
    render();
    try {
      const qs = sessionId ? `?session_id=${encodeURIComponent(String(sessionId))}` : '';
      const res = await window.MinEkonomiApp.apiFetch(`/api/chat/history.php${qs}`);
      const d = res.data || {};
      state.sessions = d.sessions || [];
      state.activeSession = d.active_session || null;
      state.messages = d.messages || [];
      if (state.activeSession?.model_mode && ['fast', 'standard', 'deep'].includes(state.activeSession.model_mode)) {
        state.modelMode = state.activeSession.model_mode;
      }
    } catch (err) {
      window.MinEkonomiApp.toast(err.message || 'Kunde inte ladda chatthistorik.', 'error');
    } finally {
      state.loading = false;
      render();
    }
  }

  async function sendQuestion(textOverride = null) {
    const text = String(textOverride !== null ? textOverride : state.draft).trim();
    if (!text || state.sending) return;

    state.sending = true;
    if (textOverride === null) {
      state.draft = '';
    }
    render();

    try {
      const res = await window.MinEkonomiApp.apiFetch('/api/chat/send.php', {
        method: 'POST',
        body: {
          session_id: state.activeSession?.id || null,
          model_mode: state.modelMode,
          user_message: text,
          context_filters: state.contextFilters || {},
        },
      });
      const d = res.data || {};
      state.activeSession = d.session || state.activeSession;
      if (d.user_message) state.messages.push(d.user_message);
      if (d.assistant_message) state.messages.push(d.assistant_message);
      if (d.session) {
        const idx = state.sessions.findIndex((s) => Number(s.id) === Number(d.session.id));
        if (idx >= 0) {
          state.sessions[idx] = d.session;
        } else {
          state.sessions.unshift(d.session);
        }
      }
    } catch (err) {
      window.MinEkonomiApp.toast(err.message || 'Kunde inte skicka chattfrågan.', 'error');
      state.draft = text;
    } finally {
      state.sending = false;
      render();
      scrollToBottom();
    }
  }

  async function startNewChat() {
    try {
      const res = await window.MinEkonomiApp.apiFetch('/api/chat/history.php', {
        method: 'POST',
        body: { action: 'new', model_mode: state.modelMode },
      });
      const sess = res.data?.session;
      if (sess) {
        state.sessions.unshift(sess);
        state.activeSession = sess;
        state.messages = [];
      }
      render();
    } catch (err) {
      window.MinEkonomiApp.toast(err.message || 'Kunde inte starta ny chatt.', 'error');
    }
  }

  async function deleteSession(sessionId) {
    try {
      await window.MinEkonomiApp.apiFetch(`/api/chat/history.php?session_id=${encodeURIComponent(String(sessionId))}`, {
        method: 'DELETE',
      });
      await loadHistory();
      window.MinEkonomiApp.toast('Konversationen raderades.', 'info');
    } catch (err) {
      window.MinEkonomiApp.toast(err.message || 'Kunde inte radera konversation.', 'error');
    }
  }

  function scrollToBottom() {
    const el = state.container?.querySelector('[data-chat-scroll]');
    if (el) {
      el.scrollTop = el.scrollHeight;
    }
  }

  function renderMessages() {
    if (state.loading) {
      return '<div class="p-6 space-y-3"><div class="h-10 w-2/3 animate-pulse rounded-lg bg-slate-100"></div><div class="h-20 w-full animate-pulse rounded-lg bg-slate-100"></div></div>';
    }

    if (state.messages.length === 0) {
      const starters = [
        'Hur ligger vi till mot årets budget hittills?',
        'Vilka utgiftskategorier avviker mest från budget?',
        'Hur ser vår sparkvot och likviditet ut just nu?',
        'Sammanfatta våra största innehav i portföljen.',
      ];
      return `
        <div class="flex flex-1 flex-col items-center justify-center p-6 text-center">
          <div class="flex h-11 w-11 items-center justify-center rounded-xl border border-indigo-100 bg-indigo-50 text-indigo-600">
            <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M8 10h.01M12 10h.01M16 10h.01M9 16H5a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v8a2 2 0 01-2 2h-5l-5 5v-5z" />
            </svg>
          </div>
          <h3 class="mt-3 text-sm font-semibold text-slate-900">Fråga om familjens ekonomi</h3>
          <p class="mt-1 max-w-sm text-xs text-slate-500">
            Svar baseras enbart på deterministiskt beräknade nyckeltal (Zero AI Math). Kontonummer och personnummer skickas aldrig till AI.
          </p>
          <div class="mt-4 flex flex-wrap justify-center gap-2 max-w-md">
            ${starters.map((q) => `
              <button type="button" data-chat-suggestion="${esc(q)}"
                class="rounded-full border border-indigo-200 bg-indigo-50/60 px-3 py-1.5 text-xs font-medium text-indigo-800 hover:bg-indigo-100">
                ${esc(q)}
              </button>
            `).join('')}
          </div>
        </div>
      `;
    }

    return state.messages.map((m, mIdx) => {
      const isUser = String(m.role).toUpperCase() === 'USER';
      if (isUser) {
        return `
          <div class="flex justify-end">
            <div class="max-w-[85%] rounded-2xl rounded-br-sm bg-teal-700 px-4 py-2.5 text-xs leading-relaxed text-white">
              ${esc(m.content)}
            </div>
          </div>
        `;
      }
      const charts = Array.isArray(m.charts) ? m.charts.slice(0, 4) : [];
      const followUps = Array.isArray(m.follow_up_suggestions) ? m.follow_up_suggestions.slice(0, 4) : [];
      const costText = formatCostBadge(m.cost_usd, m.cost_sek);
      const isLast = mIdx === state.messages.length - 1;

      return `
        <div class="space-y-2.5">
          <div class="rounded-2xl rounded-bl-sm border border-slate-200 bg-white px-4 py-3 text-xs text-slate-800 space-y-2">
            ${renderSafeMarkdown(m.content)}
            ${charts.length > 0 ? `
              <div class="pt-2 space-y-3">
                ${charts.map((ch, cIdx) => `
                  <div class="rounded-lg border border-slate-200 bg-slate-50/50 p-3">
                    <div class="mb-1 text-[11px] font-semibold text-slate-700">${esc(ch.title || 'Diagram')}</div>
                    <div id="chat-chart-${mIdx}-${cIdx}" class="min-h-[220px]"></div>
                  </div>
                `).join('')}
              </div>
            ` : ''}
            <div class="flex flex-wrap items-center justify-between gap-2 pt-1 text-[10px] text-slate-400">
              <span>${esc(m.model_mode || 'standard')} · krypterad historik</span>
              ${costText ? `<span class="tabular-nums">${esc(costText)}</span>` : ''}
            </div>
          </div>

          ${isLast && followUps.length > 0 ? `
            <div class="flex flex-wrap gap-1.5 pl-1">
              ${followUps.map((q) => `
                <button type="button" data-chat-suggestion="${esc(q)}"
                  class="rounded-full border border-indigo-200 bg-white px-2.5 py-1 text-[11px] font-medium text-indigo-700 hover:bg-indigo-50">
                  ${esc(q)}
                </button>
              `).join('')}
            </div>
          ` : ''}
        </div>
      `;
    }).join('') + (state.sending ? '<div class="rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-xs text-slate-500 animate-pulse">Analyserar ekonomidata…</div>' : '');
  }

  function renderMainChatPane() {
    const sessCost = state.activeSession ? formatCostBadge(state.activeSession.total_cost_usd, state.activeSession.total_cost_sek) : '';

    return `
      <div class="flex flex-col h-full min-h-0">
        <!-- Kontrollrad -->
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 bg-white px-4 py-2.5 shrink-0">
          <div class="inline-flex rounded-lg border border-slate-200 bg-slate-50 p-0.5 text-[11px]">
            ${MODE_OPTIONS.map(([val, lbl]) => `
              <button type="button" data-chat-mode="${val}"
                class="rounded-md px-2.5 py-1 font-semibold transition-colors ${state.modelMode === val ? 'bg-indigo-600 text-white' : 'text-slate-600 hover:text-slate-900'}">
                ${lbl}
              </button>
            `).join('')}
          </div>
          <div class="flex items-center gap-2">
            ${sessCost ? `<span class="text-[10px] tabular-nums text-slate-400" title="Total AI-kostnad för denna chatt">${esc(sessCost)}</span>` : ''}
            <button type="button" data-chat-new class="rounded-lg border border-slate-300 bg-white px-2.5 py-1 text-[11px] font-semibold text-slate-700 hover:bg-slate-50">
              + Ny chatt
            </button>
          </div>
        </div>

        <!-- Meddelandelista -->
        <div data-chat-scroll class="flex-1 overflow-y-auto p-4 space-y-3 bg-slate-50/70">
          ${renderMessages()}
        </div>

        <!-- Inmatningsfält -->
        <form data-chat-form class="border-t border-slate-200 bg-white p-3 shrink-0">
          <div class="flex gap-2">
            <textarea data-chat-input rows="2" placeholder="Ställ en fråga om budget, kassaflöde, konton eller portfölj…"
              class="flex-1 resize-none rounded-lg border border-slate-300 px-3 py-2 text-xs text-slate-900 placeholder:text-slate-400 focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-500/20">${esc(state.draft)}</textarea>
            <button type="submit" ${state.sending ? 'disabled' : ''}
              class="self-end rounded-lg bg-indigo-600 px-4 py-2 text-xs font-semibold text-white hover:bg-indigo-700 disabled:opacity-50">
              ${state.sending ? 'Skickar…' : 'Skicka'}
            </button>
          </div>
        </form>
      </div>
    `;
  }

  function render() {
    const c = state.container;
    if (!c) return;

    if (window.MinEkonomiCharts) {
      window.MinEkonomiCharts.destroyPrefix('chat_chart_');
    }

    if (state.mode === 'drawer') {
      c.innerHTML = renderMainChatPane();
    } else {
      c.innerHTML = `
        <div class="grid grid-cols-12 gap-4 h-[calc(100vh-110px)] min-h-[560px]">
          <aside class="col-span-3 flex flex-col rounded-xl border border-slate-200 bg-white overflow-hidden">
            <div class="flex items-center justify-between border-b border-slate-200 px-4 py-3">
              <h2 class="text-xs font-semibold uppercase tracking-wider text-slate-600">Konversationer</h2>
              <button type="button" data-chat-new class="rounded bg-indigo-50 px-2 py-1 text-[11px] font-semibold text-indigo-700 hover:bg-indigo-100">+ Ny</button>
            </div>
            <div class="flex-1 overflow-y-auto divide-y divide-slate-100">
              ${state.sessions.length === 0 ? '<div class="p-4 text-xs text-slate-400">Inga sparade chattar ännu.</div>' : state.sessions.map((s) => {
                const active = Number(state.activeSession?.id) === Number(s.id);
                return `
                  <div class="flex items-center justify-between gap-2 px-3.5 py-2.5 text-xs cursor-pointer ${active ? 'bg-indigo-50/70' : 'hover:bg-slate-50'}" data-chat-session="${s.id}">
                    <div class="min-w-0 flex-1">
                      <div class="truncate font-medium ${active ? 'text-indigo-900' : 'text-slate-800'}">${esc(s.title)}</div>
                      <div class="text-[10px] tabular-nums text-slate-400">${esc(formatCostBadge(s.total_cost_usd, s.total_cost_sek) || '0,00 kr')}</div>
                    </div>
                    <button type="button" data-chat-del="${s.id}" title="Radera chatt" class="rounded p-1 text-slate-400 hover:bg-rose-50 hover:text-rose-600">✕</button>
                  </div>
                `;
              }).join('')}
            </div>
          </aside>
          <section class="col-span-9 flex flex-col rounded-xl border border-slate-200 bg-white overflow-hidden min-h-0">
            ${renderMainChatPane()}
          </section>
        </div>
      `;
    }

    bindEvents();

    // Montera alla inline ApexCharts
    if (window.MinEkonomiCharts) {
      state.messages.forEach((m, mIdx) => {
        if (String(m.role).toUpperCase() === 'ASSISTANT' && Array.isArray(m.charts)) {
          m.charts.slice(0, 4).forEach((ch, cIdx) => {
            const el = document.getElementById(`chat-chart-${mIdx}-${cIdx}`);
            if (el) {
              window.MinEkonomiCharts.renderAiChart(`chat_chart_${mIdx}_${cIdx}`, el, ch);
            }
          });
        }
      });
    }
  }

  function bindEvents() {
    const c = state.container;
    if (!c) return;

    c.querySelectorAll('[data-chat-mode]').forEach((btn) => {
      btn.addEventListener('click', () => {
        state.modelMode = btn.getAttribute('data-chat-mode') || 'standard';
        render();
      });
    });
    c.querySelectorAll('[data-chat-new]').forEach((btn) => {
      btn.addEventListener('click', () => startNewChat());
    });
    c.querySelectorAll('[data-chat-suggestion]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const q = btn.getAttribute('data-chat-suggestion') || '';
        sendQuestion(q);
      });
    });
    c.querySelectorAll('[data-chat-session]').forEach((row) => {
      row.addEventListener('click', (e) => {
        if (e.target.closest('[data-chat-del]')) return;
        const sid = Number(row.getAttribute('data-chat-session'));
        if (sid > 0) loadHistory(sid);
      });
    });
    c.querySelectorAll('[data-chat-del]').forEach((btn) => {
      btn.addEventListener('click', (e) => {
        e.stopPropagation();
        const sid = Number(btn.getAttribute('data-chat-del'));
        if (sid > 0) deleteSession(sid);
      });
    });
    const input = c.querySelector('[data-chat-input]');
    input?.addEventListener('input', (e) => {
      state.draft = e.target.value;
    });
    input?.addEventListener('keydown', (e) => {
      if (e.key === 'Enter' && !e.shiftKey) {
        e.preventDefault();
        sendQuestion();
      }
    });
    c.querySelector('[data-chat-form]')?.addEventListener('submit', (e) => {
      e.preventDefault();
      sendQuestion();
    });
  }

  function mountFullPage(container, contextFilters = {}) {
    state.mode = 'full';
    state.container = container;
    state.contextFilters = contextFilters || {};
    loadHistory(state.activeSession?.id || null);
  }

  function mountDrawer(container, contextFilters = {}) {
    state.mode = 'drawer';
    state.container = container;
    state.contextFilters = contextFilters || {};
    loadHistory(state.activeSession?.id || null);
  }

  return { mountFullPage, mountDrawer };
})();
