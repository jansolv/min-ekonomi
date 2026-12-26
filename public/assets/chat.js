'use strict';

/**
 * Min Ekonomi — AI-Chatt (/chat & global slide-over drawer, Fas 2.1d, v2.0.0)
 * XSS-säker GFM Markdown-rendering (tabeller, rubriker, listor),
 * inline `[[CHART:i]]`-placering (ApexCharts med stacked/horizontal/sort),
 * kopiera svar / kopiera hela chatten (Markdown), auto-växande Shift+Enter-textarea,
 * bolagskontext-pill (`context_asset_id`) och 3-läges modellväljare.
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
    contextAsset: null, // null | { id, name, ticker }
    clearContextPending: false,
    mobileHistoryOpen: false,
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
   * Strikt XSS-säker inline-formatering: escapar ALL HTML först.
   */
  function formatInlineMarkdown(rawText) {
    const escaped = esc(String(rawText || ''));
    return escaped
      .replace(/`([^`]+)`/g, '<code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-[11px] text-slate-800">$1</code>')
      .replace(/\*\*([^*]+)\*\*/g, '<strong class="font-semibold text-slate-900">$1</strong>')
      .replace(/\*([^*\n]+)\*/g, '<em>$1</em>');
  }

  function splitMarkdownTableCells(line) {
    let trimmed = String(line || '').trim();
    if (trimmed.startsWith('|')) trimmed = trimmed.slice(1);
    if (trimmed.endsWith('|')) trimmed = trimmed.slice(0, -1);
    return trimmed.split('|').map((c) => c.trim());
  }

  function isMarkdownTableSeparator(line) {
    const trimmed = String(line || '').trim();
    if (!trimmed.includes('|') || !trimmed.includes('-')) return false;
    const cells = splitMarkdownTableCells(trimmed);
    if (cells.length === 0) return false;
    return cells.every((c) => /^:?-{2,}:?$/.test(c));
  }

  function parseTableAlignments(separatorLine) {
    return splitMarkdownTableCells(separatorLine).map((cell) => {
      const startsColon = cell.startsWith(':');
      const endsColon = cell.endsWith(':');
      if (startsColon && endsColon) return 'center';
      if (endsColon) return 'right';
      return 'left';
    });
  }

  function looksNumericCell(rawCell) {
    const c = String(rawCell || '').trim();
    if (c === '' || c === '—' || c === '-' || c === '–') return false;
    return /^[−+\-]?\d[\d\s\u00A0.,]*\s*(%|kr|SEK|USD|EUR|DKK|NOK|MSEK|pp|st)?$/i.test(c);
  }

  function renderMarkdownTableHTML(headerLine, separatorLine, bodyLines) {
    const headers = splitMarkdownTableCells(headerLine);
    const alignments = parseTableAlignments(separatorLine);
    const colCount = Math.max(headers.length, alignments.length);

    // Auto-högerjustera kolumner där majoriteten av cellerna är numeriska om ingen explicit alignment angetts
    const colIsNumeric = Array.from({ length: colCount }, (_, idx) => {
      if (bodyLines.length === 0) return false;
      let numCount = 0;
      bodyLines.forEach((rowLine) => {
        const cells = splitMarkdownTableCells(rowLine);
        if (looksNumericCell(cells[idx])) numCount++;
      });
      return numCount > 0 && numCount >= Math.ceil(bodyLines.length / 2);
    });

    const alignClass = (idx) => {
      const a = alignments[idx] || 'left';
      if (a === 'right' || (a === 'left' && colIsNumeric[idx])) return 'text-right tabular-nums';
      if (a === 'center') return 'text-center';
      return 'text-left';
    };

    const headCells = Array.from({ length: colCount }, (_, idx) => {
      const cellText = headers[idx] ?? '';
      return `<th scope="col" class="px-2.5 py-2 text-[11px] font-semibold uppercase tracking-wide text-slate-600 whitespace-nowrap ${alignClass(idx)}">${formatInlineMarkdown(cellText)}</th>`;
    }).join('');

    const bodyRows = bodyLines
      .map((rowLine) => {
        const cells = splitMarkdownTableCells(rowLine);
        const tds = Array.from({ length: colCount }, (_, idx) => {
          const cellText = cells[idx] ?? '';
          return `<td class="px-2.5 py-1.5 text-xs text-slate-700 align-top ${alignClass(idx)}">${formatInlineMarkdown(cellText)}</td>`;
        }).join('');
        return `<tr class="even:bg-slate-50/60 hover:bg-teal-50/30 transition-colors">${tds}</tr>`;
      })
      .join('');

    return `
      <div class="my-2.5 max-w-full overflow-x-auto rounded-lg border border-slate-200">
        <table class="min-w-full border-collapse text-left">
          <thead class="border-b border-slate-200 bg-slate-50">
            <tr>${headCells}</tr>
          </thead>
          <tbody class="divide-y divide-slate-100 bg-white">${bodyRows}</tbody>
        </table>
      </div>
    `;
  }

  /**
   * Strikt XSS-säker Markdown-renderare med stöd för GFM-tabeller, rubriker, listor och inline-kod.
   * All text HTML-escapas i `formatInlineMarkdown` / `esc` före HTML-taggar skapas.
   */
  function renderSafeMarkdown(rawText) {
    const lines = String(rawText || '').replace(/\r\n/g, '\n').split('\n');
    const html = [];
    let listType = null;
    let i = 0;

    const closeList = () => {
      if (listType) {
        html.push(listType === 'ul' ? '</ul>' : '</ol>');
        listType = null;
      }
    };

    while (i < lines.length) {
      const line = lines[i];
      const trimmed = line.trim();

      // GFM-tabell: rubrikrad med | följt av separatorrad | --- |
      if (trimmed.includes('|') && i + 1 < lines.length && isMarkdownTableSeparator(lines[i + 1])) {
        closeList();
        const headerLine = line;
        const sepLine = lines[i + 1];
        const bodyLines = [];
        let j = i + 2;
        while (j < lines.length) {
          const nextTrim = lines[j].trim();
          if (nextTrim === '' || !nextTrim.includes('|') || isMarkdownTableSeparator(lines[j])) {
            break;
          }
          bodyLines.push(lines[j]);
          j++;
        }
        html.push(renderMarkdownTableHTML(headerLine, sepLine, bodyLines));
        i = j;
        continue;
      }

      if (trimmed === '') {
        closeList();
        i++;
        continue;
      }

      const hMatch = trimmed.match(/^#{1,4}\s+(.*)$/);
      if (hMatch) {
        closeList();
        html.push(`<p class="pt-1 font-semibold text-slate-900 break-words">${formatInlineMarkdown(hMatch[1])}</p>`);
        i++;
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
        html.push(`<li>${formatInlineMarkdown(ulMatch[1])}</li>`);
      } else if (olMatch) {
        if (listType !== 'ol') {
          closeList();
          html.push('<ol class="list-decimal pl-5 space-y-1 text-slate-800">');
          listType = 'ol';
        }
        html.push(`<li>${formatInlineMarkdown(olMatch[1])}</li>`);
      } else {
        closeList();
        html.push(`<p class="leading-relaxed break-words">${formatInlineMarkdown(trimmed)}</p>`);
      }
      i++;
    }

    closeList();
    return html.join('');
  }

  function renderChartCardHTML(chartSpec, chartDomId) {
    const badges = [];
    if (chartSpec.stacked) badges.push('Staplad');
    if (chartSpec.type === 'horizontal_bar' || chartSpec.horizontal) badges.push('Liggande');
    if (chartSpec.sort === 'desc') badges.push('Sorterad ↓');
    else if (chartSpec.sort === 'asc') badges.push('Sorterad ↑');
    const badgeText = badges.length > 0 ? badges.join(' · ') : 'ApexCharts';

    return `
      <div class="my-2 rounded-lg border border-slate-200 bg-slate-50/50 p-3 min-w-0 max-w-full overflow-hidden">
        <div class="mb-1 flex items-start justify-between gap-2">
          <div class="text-[11px] font-semibold text-slate-700 break-words">${esc(chartSpec.title || 'Diagram')}</div>
          <span class="shrink-0 rounded border border-slate-200 bg-white px-1.5 py-0.5 text-[10px] font-medium text-slate-500">${esc(badgeText)}</span>
        </div>
        <div id="${chartDomId}" class="min-h-[220px] w-full max-w-full overflow-hidden"></div>
      </div>
    `;
  }

  function renderAssistantBodyWithInlineCharts(message, mIdx) {
    const raw = String(message.content || '');
    const charts = Array.isArray(message.charts) ? message.charts.slice(0, 4) : [];
    const renderedIdx = new Set();

    const parts = raw.split(/(\[\[CHART:\d+\]\])/g);
    const fragments = [];

    for (const part of parts) {
      const match = part.match(/^\[\[CHART:(\d+)\]\]$/);
      if (match) {
        const idx = Number(match[1]);
        if (charts[idx]) {
          renderedIdx.add(idx);
          fragments.push(renderChartCardHTML(charts[idx], `chat-chart-${mIdx}-${idx}`));
        }
      } else if (part.trim() !== '') {
        fragments.push(`<div class="space-y-1.5 min-w-0">${renderSafeMarkdown(part)}</div>`);
      }
    }

    // Bakåtkompatibilitet: visa orefererade diagram under texten
    charts.forEach((ch, idx) => {
      if (!renderedIdx.has(idx)) {
        fragments.push(renderChartCardHTML(ch, `chat-chart-${mIdx}-${idx}`));
      }
    });

    return fragments.join('');
  }

  function formatMessageForClipboard(message) {
    const raw = String(message.content || '');
    const charts = Array.isArray(message.charts) ? message.charts.slice(0, 4) : [];
    const used = new Set();

    let out = raw.replace(/\[\[CHART:(\d+)\]\]/g, (_, idxStr) => {
      const idx = Number(idxStr);
      if (!charts[idx]) return '';
      used.add(idx);
      return `[Diagram: ${charts[idx].title || 'Diagram'}]`;
    });

    const trailing = [];
    charts.forEach((ch, idx) => {
      if (!used.has(idx)) {
        trailing.push(`[Diagram: ${ch.title || 'Diagram'}]`);
      }
    });
    if (trailing.length > 0) {
      out = `${out.trim()}\n\n${trailing.join('\n')}`;
    }

    return out.replace(/\n{3,}/g, '\n\n').trim();
  }

  function formatFullChatAsMarkdown() {
    const title = state.activeSession?.title || 'AI-konversation';
    const focusLine = state.contextAsset
      ? `Fokusbolag: ${state.contextAsset.name}${state.contextAsset.ticker ? ` (${state.contextAsset.ticker})` : ''}`
      : null;
    const lines = [`# ${title}`];
    if (focusLine) lines.push(focusLine);
    lines.push(`Exporterad: ${new Date().toISOString().slice(0, 16).replace('T', ' ')}`, '');

    state.messages.forEach((m) => {
      const time = m.created_at ? String(m.created_at).slice(11, 16) : '';
      if (String(m.role).toUpperCase() === 'USER') {
        lines.push(`**Du**${time ? ` (${time})` : ''}:`);
        lines.push(String(m.content || '').trim());
        lines.push('');
      } else {
        const meta = [time, m.model_mode || 'standard'].filter(Boolean).join(' · ');
        lines.push(`**Min Ekonomi AI**${meta ? ` (${meta})` : ''}:`);
        lines.push(formatMessageForClipboard(m));
        lines.push('');
      }
    });

    return lines.join('\n').trim();
  }

  async function copyToClipboard(text) {
    if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
      try {
        await navigator.clipboard.writeText(text);
        return true;
      } catch {
        // Fallback nedan
      }
    }
    try {
      const ta = document.createElement('textarea');
      ta.value = text;
      ta.setAttribute('readonly', 'readonly');
      ta.style.position = 'fixed';
      ta.style.top = '-9999px';
      ta.style.left = '-9999px';
      document.body.appendChild(ta);
      ta.select();
      const ok = document.execCommand('copy');
      ta.remove();
      return Boolean(ok);
    } catch {
      return false;
    }
  }

  function flashCopied(btn, label = '✓ Kopierad') {
    if (!btn) return;
    const orig = btn.getAttribute('data-orig-text') || btn.textContent;
    if (!btn.getAttribute('data-orig-text')) {
      btn.setAttribute('data-orig-text', orig);
    }
    const prev = Number(btn.getAttribute('data-copy-timer') || 0);
    if (prev) window.clearTimeout(prev);
    btn.textContent = label;
    btn.classList.add('text-emerald-700', 'border-emerald-200', 'bg-emerald-50');
    const tid = window.setTimeout(() => {
      btn.textContent = orig;
      btn.classList.remove('text-emerald-700', 'border-emerald-200', 'bg-emerald-50');
      btn.removeAttribute('data-copy-timer');
    }, 2000);
    btn.setAttribute('data-copy-timer', String(tid));
  }

  function autoResizeTextarea(el) {
    if (!el) return;
    el.style.height = 'auto';
    const next = Math.min(el.scrollHeight, 160);
    el.style.height = `${Math.max(40, next)}px`;
    el.style.overflowY = el.scrollHeight > 160 ? 'auto' : 'hidden';
  }

  async function loadHistory(sessionId = null, preserveContextAsset = false) {
    state.loading = true;
    render();
    try {
      const qs = sessionId ? `?session_id=${encodeURIComponent(String(sessionId))}` : '';
      const res = await window.MinEkonomiApp.apiFetch(`/api/chat/history.php${qs}`);
      const d = res.data || {};
      state.sessions = d.sessions || [];
      state.activeSession = d.active_session || null;
      state.messages = d.messages || [];
      if (!preserveContextAsset) {
        state.contextAsset = d.active_session?.context_asset || null;
        state.clearContextPending = false;
      }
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
      const payload = {
        session_id: state.activeSession?.id || null,
        model_mode: state.modelMode,
        user_message: text,
        context_filters: state.contextFilters || {},
      };
      if (state.clearContextPending) {
        payload.clear_context_asset = true;
        payload.context_asset_id = null;
      } else if (state.contextAsset?.id) {
        payload.context_asset_id = Number(state.contextAsset.id);
      }

      const res = await window.MinEkonomiApp.apiFetch('/api/chat/send.php', {
        method: 'POST',
        body: payload,
      });
      const d = res.data || {};
      state.activeSession = d.session || state.activeSession;
      state.contextAsset = d.session?.context_asset || (state.clearContextPending ? null : state.contextAsset);
      state.clearContextPending = false;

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

  async function startNewChat(contextAssetOverride = undefined) {
    const nextAsset = contextAssetOverride !== undefined ? contextAssetOverride : state.contextAsset;
    try {
      const body = { action: 'new', model_mode: state.modelMode };
      if (nextAsset?.id) {
        body.context_asset_id = Number(nextAsset.id);
      }
      const res = await window.MinEkonomiApp.apiFetch('/api/chat/history.php', {
        method: 'POST',
        body,
      });
      const sess = res.data?.session;
      if (sess) {
        state.sessions.unshift(sess);
        state.activeSession = sess;
        state.messages = [];
        state.contextAsset = sess.context_asset || nextAsset || null;
        state.clearContextPending = false;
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
      const ca = state.contextAsset;
      const starters = ca
        ? [
            `Sammanfatta senaste kvartalsrapporten och värderingsbanden för ${ca.name}.`,
            `Vilka är de största riskerna och möjligheterna i ${ca.name} just nu?`,
            `Hur påverkar de senaste nyheterna vår syn på ${ca.name}?`,
            `Jämför ${ca.name} mot övriga innehav i familjens portfölj.`,
          ]
        : [
            'Hur ligger vi till mot årets budget hittills?',
            'Vilka utgiftskategorier avviker mest från budget?',
            'Vilka aktier handlas i Negativ eller Positiv värderingszon just nu?',
            'Sammanfatta våra största innehav i portföljen med 1M-utveckling och RSI.',
          ];
      return `
        <div class="flex flex-1 flex-col items-center justify-center p-6 text-center">
          <div class="flex h-11 w-11 items-center justify-center rounded-xl border border-indigo-100 bg-indigo-50 text-indigo-600">
            <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M8 10h.01M12 10h.01M16 10h.01M9 16H5a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v8a2 2 0 01-2 2h-5l-5 5v-5z" />
            </svg>
          </div>
          <h3 class="mt-3 text-sm font-semibold text-slate-900">
            ${ca ? `Fråga om ${esc(ca.name)}` : 'Fråga om familjens ekonomi & portfölj'}
          </h3>
          <p class="mt-1 max-w-sm text-xs text-slate-500">
            ${ca
              ? 'AI har direkt tillgång till bolagets senaste 6-sektionsrapport, värderingsspann, 5 senaste nyheter och kopplade certifikat.'
              : 'Svar baseras enbart på deterministiskt beräknade nyckeltal (Zero AI Math), familjens AI-baskontext och portföljens värderingsband.'}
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
            <div class="max-w-[85%] whitespace-pre-wrap break-words rounded-2xl rounded-br-sm bg-teal-700 px-4 py-2.5 text-xs leading-relaxed text-white">${esc(m.content)}</div>
          </div>
        `;
      }
      const followUps = Array.isArray(m.follow_up_suggestions) ? m.follow_up_suggestions.slice(0, 4) : [];
      const costText = formatCostBadge(m.cost_usd, m.cost_sek);
      const isLast = mIdx === state.messages.length - 1;

      return `
        <div class="space-y-2.5">
          <div class="rounded-2xl rounded-bl-sm border border-slate-200 bg-white px-4 py-3 text-xs text-slate-800 space-y-2 min-w-0">
            ${renderAssistantBodyWithInlineCharts(m, mIdx)}
            <div class="flex flex-wrap items-center justify-between gap-2 border-t border-slate-100 pt-2 text-[10px] text-slate-400">
              <span>${esc(m.model_mode || 'standard')} · krypterad historik</span>
              <div class="flex items-center gap-2">
                ${costText ? `<span class="tabular-nums">${esc(costText)}</span>` : ''}
                <button type="button" data-copy-msg="${mIdx}"
                  class="rounded border border-slate-200 bg-white px-2 py-0.5 text-[10px] font-medium text-slate-600 hover:bg-slate-50 hover:text-slate-900">
                  Kopiera svar
                </button>
              </div>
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
    }).join('') + (state.sending ? '<div class="rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-xs text-slate-500 animate-pulse">Analyserar ekonomi- &amp; portföljdata…</div>' : '');
  }

  function renderMainChatPane() {
    const sessCost = state.activeSession ? formatCostBadge(state.activeSession.total_cost_usd, state.activeSession.total_cost_sek) : '';
    const ca = state.contextAsset;

    return `
      <div class="flex flex-col h-full min-h-0">
        <!-- Kontrollrad -->
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 bg-white px-4 py-2.5 shrink-0">
          <div class="flex flex-wrap items-center gap-2">
            <div class="inline-flex rounded-lg border border-slate-200 bg-slate-50 p-0.5 text-[11px]">
              ${MODE_OPTIONS.map(([val, lbl]) => `
                <button type="button" data-chat-mode="${val}"
                  class="rounded-md px-2.5 py-1 font-semibold transition-colors ${state.modelMode === val ? 'bg-indigo-600 text-white' : 'text-slate-600 hover:text-slate-900'}">
                  ${lbl}
                </button>
              `).join('')}
            </div>
            ${state.contextFilters?.pension_only ? `
              <span class="inline-flex items-center gap-1 rounded-full border border-teal-200 bg-teal-50 px-2.5 py-1 text-[11px] font-semibold text-teal-800" title="AI-chatten inkluderar enbart dina synliga pensionskonton">
                Fokus: Endast pension
              </span>
            ` : (state.contextFilters?.include_pension ? `
              <span class="inline-flex items-center gap-1 rounded-full border border-teal-200 bg-teal-50 px-2.5 py-1 text-[11px] font-semibold text-teal-800" title="AI-chatten inkluderar dina synliga pensionskonton">
                Inkl. pension
              </span>
            ` : '')}
            ${ca ? `
              <span class="inline-flex items-center gap-1.5 rounded-full border border-indigo-200 bg-indigo-50 px-2.5 py-1 text-[11px] font-semibold text-indigo-800" title="AI har tillgång till bolagets 6-sektionsrapport, värderingsspann och 5 senaste nyheter">
                <span>Fokus: ${esc(ca.name)}${ca.ticker ? ` (${esc(ca.ticker)})` : ''}</span>
                <button type="button" data-clear-context-asset aria-label="Ta bort bolagsfokus" class="rounded-full px-1 text-indigo-600 hover:bg-indigo-100 hover:text-indigo-900">✕</button>
              </span>
            ` : ''}
          </div>
          <div class="flex items-center gap-2">
            ${sessCost ? `<span class="text-[10px] tabular-nums text-slate-400" title="Total AI-kostnad för denna chatt">${esc(sessCost)}</span>` : ''}
            ${state.messages.length > 0 ? `
              <button type="button" data-copy-chat title="Kopiera hela konversationen som Markdown" class="rounded-lg border border-slate-300 bg-white px-2.5 py-1 text-[11px] font-semibold text-slate-700 hover:bg-slate-50">
                Kopiera chatt (Markdown)
              </button>
            ` : ''}
            <button type="button" data-chat-new class="rounded-lg border border-slate-300 bg-white px-2.5 py-1 text-[11px] font-semibold text-slate-700 hover:bg-slate-50">
              + Ny chatt
            </button>
          </div>
        </div>

        <!-- Meddelandelista -->
        <div data-chat-scroll class="flex-1 overflow-y-auto p-4 space-y-3 bg-slate-50/70">
          ${renderMessages()}
        </div>

        <!-- Inmatningsfält (auto-växande Shift+Enter) -->
        <form data-chat-form class="border-t border-slate-200 bg-white p-3 shrink-0">
          <div class="flex gap-2">
            <textarea data-chat-input rows="1" placeholder="${ca ? `Fråga om ${esc(ca.name)} (Shift+Enter för ny rad)…` : 'Ställ en fråga om budget, kassaflöde, aktier eller rapporter (Shift+Enter för ny rad)…'}"
              class="flex-1 min-h-[40px] max-h-[160px] resize-none rounded-lg border border-slate-300 px-3 py-2 text-xs leading-relaxed text-slate-900 placeholder:text-slate-400 focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-500/20">${esc(state.draft)}</textarea>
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
    } else if (state.mode === 'mobile') {
      c.innerHTML = renderMobileChatPane();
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
                const sAsset = s.context_asset || null;
                return `
                  <div class="flex items-center justify-between gap-2 px-3.5 py-2.5 text-xs cursor-pointer ${active ? 'bg-indigo-50/70' : 'hover:bg-slate-50'}" data-chat-session="${s.id}">
                    <div class="min-w-0 flex-1">
                      <div class="truncate font-medium ${active ? 'text-indigo-900' : 'text-slate-800'}">${esc(s.title)}</div>
                      <div class="flex items-center gap-1.5 text-[10px] text-slate-400">
                        <span class="tabular-nums">${esc(formatCostBadge(s.total_cost_usd, s.total_cost_sek) || '0,00 kr')}</span>
                        ${sAsset ? `<span class="truncate rounded bg-indigo-50 px-1 text-indigo-700">${esc(sAsset.ticker || sAsset.name)}</span>` : ''}
                      </div>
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
      btn.addEventListener('click', () => startNewChat(null));
    });
    c.querySelector('[data-clear-context-asset]')?.addEventListener('click', () => {
      state.contextAsset = null;
      state.clearContextPending = true;
      render();
      window.MinEkonomiApp.toast('Bolagsfokus borttaget — chatten använder nu bred familjekontext.', 'info');
    });
    c.querySelectorAll('[data-copy-msg]').forEach((btn) => {
      btn.addEventListener('click', async () => {
        const idx = Number(btn.getAttribute('data-copy-msg'));
        const msg = state.messages[idx];
        if (!msg) return;
        const ok = await copyToClipboard(formatMessageForClipboard(msg));
        if (ok) flashCopied(btn, '✓ Kopierad');
      });
    });
    c.querySelector('[data-copy-chat]')?.addEventListener('click', async (e) => {
      const ok = await copyToClipboard(formatFullChatAsMarkdown());
      if (ok) flashCopied(e.currentTarget, '✓ Kopierad');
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
        if (sid > 0) loadHistory(sid, false);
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
    if (input) {
      autoResizeTextarea(input);
      input.addEventListener('input', (e) => {
        state.draft = e.target.value;
        autoResizeTextarea(e.target);
      });
      input.addEventListener('keydown', (e) => {
        if (e.key === 'Enter' && !e.shiftKey) {
          e.preventDefault();
          sendQuestion();
        }
      });
    }
    c.querySelector('[data-chat-form]')?.addEventListener('submit', (e) => {
      e.preventDefault();
      sendQuestion();
    });
    c.querySelectorAll('[data-chat-mobile-history]').forEach((btn) => {
      btn.addEventListener('click', () => {
        state.mobileHistoryOpen = !state.mobileHistoryOpen;
        render();
      });
    });
    c.querySelectorAll('[data-chat-mobile-close-history]').forEach((el) => {
      el.addEventListener('click', (e) => {
        if (el.hasAttribute('data-chat-backdrop') && e.target !== el) return;
        state.mobileHistoryOpen = false;
        render();
      });
    });
  }

  function renderMobileChatPane() {
    const sessCost = state.activeSession ? formatCostBadge(state.activeSession.total_cost_usd, state.activeSession.total_cost_sek) : '';
    const ca = state.contextAsset;
    const historySheet = state.mobileHistoryOpen ? `
      <div class="fixed inset-0 z-50 flex items-end mobile-sheet-backdrop" data-chat-mobile-close-history data-chat-backdrop="1">
        <div class="w-full max-h-[75vh] flex flex-col rounded-t-2xl border-t border-slate-200 bg-white shadow-xl">
          <div class="flex items-center justify-between border-b border-slate-200 px-4 py-3">
            <h3 class="text-sm font-semibold text-slate-900">Tidigare chattar</h3>
            <button type="button" data-chat-mobile-close-history class="min-h-[44px] min-w-[44px] rounded-lg text-slate-500 hover:bg-slate-100" aria-label="Stäng">✕</button>
          </div>
          <div class="flex-1 overflow-y-auto divide-y divide-slate-100">
            ${state.sessions.length === 0 ? '<div class="p-5 text-sm text-slate-400">Inga sparade chattar ännu.</div>' : state.sessions.map((s) => {
              const active = Number(state.activeSession?.id) === Number(s.id);
              const sAsset = s.context_asset || null;
              return `
                <div class="flex items-center justify-between gap-2 px-4 py-3 ${active ? 'bg-indigo-50/70' : ''}" data-chat-session="${s.id}">
                  <button type="button" class="min-w-0 flex-1 text-left">
                    <div class="truncate text-sm font-medium ${active ? 'text-indigo-900' : 'text-slate-800'}">${esc(s.title)}</div>
                    <div class="flex items-center gap-1.5 text-xs text-slate-400">
                      <span class="tabular-nums">${esc(formatCostBadge(s.total_cost_usd, s.total_cost_sek) || '0,00 kr')}</span>
                      ${sAsset ? `<span class="truncate rounded bg-indigo-50 px-1.5 py-0.5 text-[11px] text-indigo-700">${esc(sAsset.ticker || sAsset.name)}</span>` : ''}
                    </div>
                  </button>
                  <button type="button" data-chat-del="${s.id}" title="Radera chatt" class="min-h-[44px] min-w-[44px] rounded-lg text-slate-400 hover:bg-rose-50 hover:text-rose-600">✕</button>
                </div>
              `;
            }).join('')}
          </div>
        </div>
      </div>
    ` : '';

    return `
      <div class="mobile-chat-shell flex flex-col bg-slate-50">
        <!-- Kompakt toppkontrollrad -->
        <div class="shrink-0 border-b border-slate-200 bg-white px-3 py-2 space-y-2">
          <div class="flex items-center justify-between gap-2">
            <div class="inline-flex rounded-lg border border-slate-200 bg-slate-50 p-0.5 text-xs">
              ${MODE_OPTIONS.map(([val, lbl]) => `
                <button type="button" data-chat-mode="${val}"
                  class="min-h-[34px] rounded-md px-2.5 py-1 font-semibold transition-colors ${state.modelMode === val ? 'bg-indigo-600 text-white' : 'text-slate-600'}">
                  ${val === 'deep' ? 'Djup' : lbl}
                </button>
              `).join('')}
            </div>
            <div class="flex items-center gap-1.5">
              <button type="button" data-chat-mobile-history class="min-h-[36px] rounded-lg border border-slate-300 bg-white px-2.5 text-xs font-semibold text-slate-700">
                Tidigare
              </button>
              <button type="button" data-chat-new class="min-h-[36px] rounded-lg bg-indigo-50 border border-indigo-200 px-2.5 text-xs font-semibold text-indigo-700">
                + Ny
              </button>
            </div>
          </div>
          ${(ca || sessCost || state.contextFilters?.pension_only || state.contextFilters?.include_pension) ? `
            <div class="flex flex-wrap items-center justify-between gap-2 text-[11px]">
              <div class="flex flex-wrap items-center gap-1.5">
                ${state.contextFilters?.pension_only ? '<span class="rounded-full border border-teal-200 bg-teal-50 px-2 py-0.5 font-semibold text-teal-800">Endast pension</span>' : (state.contextFilters?.include_pension ? '<span class="rounded-full border border-teal-200 bg-teal-50 px-2 py-0.5 font-semibold text-teal-800">Inkl. pension</span>' : '')}
                ${ca ? `<span class="inline-flex items-center gap-1 rounded-full border border-indigo-200 bg-indigo-50 px-2 py-0.5 font-semibold text-indigo-800">${esc(ca.ticker || ca.name)} <button type="button" data-clear-context-asset aria-label="Ta bort fokus">✕</button></span>` : ''}
              </div>
              ${sessCost ? `<span class="tabular-nums text-slate-400">${esc(sessCost)}</span>` : ''}
            </div>
          ` : ''}
        </div>

        <!-- Meddelandelista -->
        <div data-chat-scroll class="flex-1 min-h-0 overflow-y-auto px-3 py-3 space-y-3">
          ${renderMessages()}
        </div>

        <!-- Sticky inmatningsfält -->
        <form data-chat-form class="shrink-0 border-t border-slate-200 bg-white px-3 py-2">
          <div class="flex items-end gap-2">
            <textarea data-chat-input rows="1" placeholder="${ca ? `Fråga om ${esc(ca.name)}…` : 'Ställ en fråga om ekonomin…'}"
              class="flex-1 min-h-[44px] max-h-[120px] resize-none rounded-xl border border-slate-300 px-3 py-2.5 text-sm leading-snug text-slate-900 placeholder:text-slate-400 focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-500/20">${esc(state.draft)}</textarea>
            <button type="submit" ${state.sending ? 'disabled' : ''} aria-label="Skicka"
              class="flex h-[44px] w-[44px] shrink-0 items-center justify-center rounded-xl bg-indigo-600 text-white hover:bg-indigo-700 disabled:opacity-50">
              <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 12h14M12 5l7 7-7 7" />
              </svg>
            </button>
          </div>
        </form>
      </div>
      ${historySheet}
    `;
  }

  function parseMountOptions(rawOpts = {}) {
    if (!rawOpts || typeof rawOpts !== 'object') {
      return { contextFilters: {}, contextAsset: null };
    }
    const assetId = rawOpts.contextAssetId ?? rawOpts.context_asset_id ?? null;
    if (assetId && Number(assetId) > 0) {
      return {
        contextFilters: rawOpts.contextFilters && typeof rawOpts.contextFilters === 'object' ? rawOpts.contextFilters : {},
        contextAsset: {
          id: Number(assetId),
          name: String(rawOpts.contextAssetName || rawOpts.context_asset_name || `Bolag #${assetId}`),
          ticker: rawOpts.contextAssetTicker || rawOpts.context_asset_ticker || null,
        },
      };
    }
    return {
      contextFilters: rawOpts.contextFilters && typeof rawOpts.contextFilters === 'object' ? rawOpts.contextFilters : rawOpts,
      contextAsset: null,
    };
  }

  function mountFullPage(container, rawOpts = {}) {
    const { contextFilters, contextAsset } = parseMountOptions(rawOpts);
    state.mode = 'full';
    state.container = container;
    state.contextFilters = contextFilters;
    if (contextAsset) {
      state.contextAsset = contextAsset;
      state.clearContextPending = false;
      loadHistory(null, true);
      return;
    }
    loadHistory(state.activeSession?.id || null, false);
  }

  function mountDrawer(container, rawOpts = {}) {
    const { contextFilters, contextAsset } = parseMountOptions(rawOpts);
    state.mode = 'drawer';
    state.container = container;
    state.contextFilters = contextFilters;

    if (contextAsset || contextFilters?.pension_only) {
      // Fokusläge från "Fråga AI om detta bolag" eller "Fråga AI om min pension"
      state.contextAsset = contextAsset || null;
      state.clearContextPending = !contextAsset;
      state.activeSession = null;
      state.messages = [];
      state.loading = false;
      render();
      return;
    }

    loadHistory(state.activeSession?.id || null, false);
  }

  function mountMobile(container, rawOpts = {}) {
    const { contextFilters, contextAsset } = parseMountOptions(rawOpts);
    state.mode = 'mobile';
    state.container = container;
    state.contextFilters = contextFilters;
    state.mobileHistoryOpen = false;
    if (contextAsset) {
      state.contextAsset = contextAsset;
      state.clearContextPending = false;
      loadHistory(null, true);
      return;
    }
    loadHistory(state.activeSession?.id || null, false);
  }

  function clearState() {
    state.sessions = [];
    state.activeSession = null;
    state.messages = [];
    state.contextFilters = {};
    state.contextAsset = null;
    state.clearContextPending = false;
    state.mobileHistoryOpen = false;
    state.draft = '';
    state.sending = false;
    state.loading = false;
    if (window.MinEkonomiCharts) {
      window.MinEkonomiCharts.destroyPrefix('chat_chart_');
    }
  }

  function openDrawer(options = {}) {
    if (window.MinEkonomiApp?.openChatDrawer) {
      window.MinEkonomiApp.openChatDrawer(options);
    }
  }

  return { mountFullPage, mountDrawer, mountMobile, openDrawer, clearState };
})();
