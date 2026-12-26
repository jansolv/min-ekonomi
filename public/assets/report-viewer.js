'use strict';

/**
 * Min Ekonomi — 6-sektions kvartalsrapportläsare, uppladdningsmodal,
 * 0-token JSON-importmodal & ordlista-tooltips (IIFE, 0 ESM).
 */
window.MinEkonomiReportViewer = (() => {
  let state = {
    selectedReportId: null,
    glossaryOpen: false,
    uploadModalOpen: false,
    jsonModalOpen: false,
    busyAction: null, // null | 'upload' | 'analyze' | 'import_json'
    activeDetail: null,
    onReload: null,
    mountEl: null,
  };

  function esc(val) {
    if (window.MinEkonomiApp?.escapeHtml) {
      return window.MinEkonomiApp.escapeHtml(val);
    }
    return String(val ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#039;');
  }

  function isAdmin() {
    const u = window.MinEkonomiApp?.getUser?.();
    return u?.family_role === 'FAMILY_ADMIN' || Boolean(u?.is_system_admin);
  }

  function formatSizeChars(chars) {
    const n = Number(chars || 0);
    if (!Number.isFinite(n) || n <= 0) return '0 tecken';
    return `${n.toLocaleString('sv-SE')} tecken`;
  }

  function renderTextWithGlossary(text, glossary) {
    if (!text) return '';
    let html = esc(String(text));
    if (!Array.isArray(glossary) || glossary.length === 0) return html;

    // Sortera längsta term först så delsträngar inte bryter längre begrepp
    const sorted = [...glossary]
      .filter((g) => g && g.term)
      .sort((a, b) => String(b.term).length - String(a.term).length);

    const placeholders = [];
    sorted.forEach((entry) => {
      const term = String(entry.term).trim();
      if (term.length < 3) return;
      const escapedTerm = esc(term).replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
      try {
        const re = new RegExp(`(?<![\\p{L}\\p{N}])${escapedTerm}(?![\\p{L}\\p{N}])`, 'giu');
        html = html.replace(re, (match) => {
          const idx = placeholders.length;
          const tip = `${entry.term}: ${entry.explanation || ''}`;
          placeholders.push(
            `<span class="glossary-term" tabindex="0" title="${esc(tip)}" data-glossary-tip="${esc(tip)}">${match}</span>`
          );
          return `\u0000G${idx}\u0000`;
        });
      } catch {
        // Ignorera enskild ordlisteterm om regex inte stöds i webbläsaren
      }
    });

    return html.replace(/\u0000G(\d+)\u0000/g, (_, idx) => placeholders[Number(idx)] || '');
  }

  function renderParagraphs(value, glossary) {
    if (value === null || value === undefined || value === '') {
      return '<p class="text-xs text-slate-400">Ingen uppgift angiven.</p>';
    }
    if (Array.isArray(value)) {
      if (value.length === 0) return '<p class="text-xs text-slate-400">Inga punkter.</p>';
      return `<ul class="list-disc pl-5 space-y-1.5 text-sm text-slate-700 leading-relaxed">${value
        .map((item) => {
          if (typeof item === 'string') return `<li>${renderTextWithGlossary(item, glossary)}</li>`;
          if (item && typeof item === 'object') {
            const label = item.rubrik || item.title || item.kategori || item.namn || '';
            const body = item.beskrivning || item.text || item.detalj || item.kommentar || JSON.stringify(item);
            return `<li>${label ? `<strong class="text-slate-900">${esc(label)}:</strong> ` : ''}${renderTextWithGlossary(body, glossary)}</li>`;
          }
          return `<li>${esc(String(item))}</li>`;
        })
        .join('')}</ul>`;
    }
    if (typeof value === 'object') {
      const entries = Object.entries(value);
      if (entries.length === 0) return '<p class="text-xs text-slate-400">Inga detaljer.</p>';
      return `<div class="space-y-2.5">${entries
        .map(([k, v]) => {
          const prettyKey = String(k).replace(/_/g, ' ');
          return `<div>
            <div class="text-xs font-semibold uppercase tracking-wide text-slate-500 mb-0.5">${esc(prettyKey)}</div>
            <div class="text-sm text-slate-700 leading-relaxed">${renderParagraphs(v, glossary)}</div>
          </div>`;
        })
        .join('')}</div>`;
    }
    return `<p class="text-sm text-slate-700 leading-relaxed whitespace-pre-line">${renderTextWithGlossary(String(value), glossary)}</p>`;
  }

  function renderKpiTable(s2, glossary) {
    if (!s2 || typeof s2 !== 'object') {
      return '<p class="text-xs text-slate-400">Inga nyckeltal extraherade.</p>';
    }

    const std = s2.standardnyckeltal || s2.standard_nyckeltal || s2;
    const rows = [];
    const labelMap = {
      omsattning: 'Omsättning',
      rorelseresultat_ebit: 'Rörelseresultat (EBIT)',
      ebitda: 'EBITDA',
      arets_resultat: 'Årets / Periodens resultat',
      fritt_kassaflode: 'Fritt kassaflöde',
      capex: 'Capex',
    };

    Object.entries(labelMap).forEach(([key, label]) => {
      const val = std[key];
      if (!val || typeof val !== 'object') return;
      rows.push({
        name: label,
        t: val.aktuellt_kvartal ?? val.t ?? val.varde ?? '—',
        tPrev: val.foregaende_ar ?? val.t_minus_1 ?? val.jamforelse ?? '—',
        yoy: val.forandring_yoy ?? val.yoy ?? val.utveckling ?? '—',
        note: val.enhet ? `${val.enhet}` : (val.kommentar || ''),
      });
    });

    const sectorKpis = s2.branschspecifika_nyckeltal || s2.bransch_kpis || [];
    if (Array.isArray(sectorKpis)) {
      sectorKpis.forEach((k) => {
        if (!k || typeof k !== 'object') return;
        rows.push({
          name: k.namn || k.name || k.nyckeltal || 'Nyckeltal',
          t: k.aktuellt_kvartal ?? k.t ?? k.varde ?? '—',
          tPrev: k.foregaende_ar ?? k.t_minus_1 ?? k.jamforelse ?? '—',
          yoy: k.forandring_yoy ?? k.yoy ?? k.utveckling ?? '—',
          note: k.enhet || k.kommentar || '',
        });
      });
    }

    const extraNotes = [];
    if (s2.nettoskuld) extraNotes.push({ title: 'Nettoskuld & skuldsättning', value: s2.nettoskuld });
    if (s2.utestaende_aktier) extraNotes.push({ title: 'Utestående aktier & utspädning', value: s2.utestaende_aktier });

    const tableHtml = rows.length > 0
      ? `<div class="overflow-x-auto rounded-lg border border-slate-200">
          <table class="min-w-full divide-y divide-slate-200 text-xs">
            <thead class="bg-slate-50 text-[11px] font-medium uppercase tracking-wider text-slate-500">
              <tr>
                <th class="px-3 py-2 text-left">Nyckeltal</th>
                <th class="px-3 py-2 text-right">Aktuellt (t)</th>
                <th class="px-3 py-2 text-right">Föregående år (t−1)</th>
                <th class="px-3 py-2 text-right">YoY</th>
                <th class="px-3 py-2 text-left">Enhet / Not</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100 bg-white">
              ${rows.map((r) => `
                <tr>
                  <td class="px-3 py-2 font-medium text-slate-900">${renderTextWithGlossary(r.name, glossary)}</td>
                  <td class="px-3 py-2 text-right font-semibold tabular-nums text-slate-900">${esc(String(r.t))}</td>
                  <td class="px-3 py-2 text-right tabular-nums text-slate-600">${esc(String(r.tPrev))}</td>
                  <td class="px-3 py-2 text-right tabular-nums font-medium text-slate-700">${esc(String(r.yoy))}</td>
                  <td class="px-3 py-2 text-slate-500">${esc(String(r.note))}</td>
                </tr>
              `).join('')}
            </tbody>
          </table>
        </div>`
      : renderParagraphs(s2, glossary);

    const extraHtml = extraNotes.length > 0
      ? `<div class="mt-3 grid grid-cols-1 gap-3 md:grid-cols-2">
          ${extraNotes.map((n) => `
            <div class="rounded-lg border border-slate-200 bg-slate-50/70 p-3">
              <div class="text-[11px] font-semibold uppercase tracking-wider text-slate-500 mb-1">${esc(n.title)}</div>
              <div class="text-xs text-slate-700 leading-relaxed">${renderParagraphs(n.value, glossary)}</div>
            </div>
          `).join('')}
        </div>`
      : '';

    return tableHtml + extraHtml;
  }

  function renderSection6(s6, report, glossary) {
    if (!s6 || typeof s6 !== 'object') {
      return '<p class="text-xs text-slate-400">Inga värderingsscenarier sparade.</p>';
    }
    const ccy = report.valuation_currency || 'SEK';
    const cases = [
      { key: 'negativ_bedomning', title: 'Negativ', cls: 'border-rose-200 bg-rose-50/40', titleCls: 'text-[#BE123C]', range: `${report.neg_min ?? '—'}–${report.neg_max ?? '—'}` },
      { key: 'neutral_bedomning', title: 'Neutral', cls: 'border-blue-200 bg-blue-50/40', titleCls: 'text-[#1D4ED8]', range: `${report.neutral_min ?? '—'}–${report.neutral_max ?? '—'}` },
      { key: 'positiv_bedomning', title: 'Positiv', cls: 'border-emerald-200 bg-emerald-50/40', titleCls: 'text-[#047857]', range: `${report.pos_min ?? '—'}–${report.pos_max ?? '—'}` },
    ];

    return `
      <div class="grid grid-cols-1 gap-3 md:grid-cols-3">
        ${cases.map((c) => {
          const obj = s6[c.key] || {};
          const intervalLabel = obj.motiverad_aktiekurs_spann || obj.spann || obj.kursintervall || obj.intervall || `${c.range} ${ccy}`;
          const motivation = obj.motivering || obj.beskrivning || obj.antaganden || '';
          const mult = obj.multipel || obj.varderingsmultipel || '';
          return `
            <div class="rounded-xl border ${c.cls} p-3.5">
              <div class="flex items-center justify-between gap-2 mb-1.5">
                <span class="text-xs font-bold uppercase tracking-wider ${c.titleCls}">${esc(c.title)}</span>
                <span class="text-xs font-bold tabular-nums text-slate-900">${esc(String(intervalLabel))}</span>
              </div>
              ${mult ? `<div class="text-[11px] font-medium text-slate-600 mb-1.5 tabular-nums">Multipel: ${esc(String(mult))}</div>` : ''}
              <div class="text-xs text-slate-700 leading-relaxed">${renderParagraphs(motivation, glossary)}</div>
            </div>
          `;
        }).join('')}
      </div>
      ${s6.sammanfattning || s6.kommentar ? `<div class="mt-3 text-xs text-slate-600 leading-relaxed">${renderParagraphs(s6.sammanfattning || s6.kommentar, glossary)}</div>` : ''}
    `;
  }

  function renderSixSections(report, glossary) {
    const data = report.ai_analysis_json;
    if (!data || typeof data !== 'object') {
      return `
        <div class="rounded-xl border border-dashed border-slate-300 bg-slate-50/70 p-6 text-center">
          <div class="text-sm font-semibold text-slate-800">Rapporten väntar på AI-analys</div>
          <p class="mt-1 text-xs text-slate-500">Filerna är uppladdade och texten extraherad. Klicka på <strong>Kör AI-analys</strong> eller importera en färdig 6-sektions JSON (0 tokens).</p>
        </div>
      `;
    }

    const s1 = data['1_sektor_och_bolagstyp'] || null;
    const s2 = data['2_radata_och_finansiella_nyckeltal'] || null;
    const s3 = data['3_sekventiell_analys'] || null;
    const s4 = data['4_risker_och_mojligheter'] || null;
    const s5 = data['5_fundamentalt_varderingsresonemang'] || null;
    const s6 = data['6_teoretiska_varderingsscenarier'] || null;

    const blocks = [
      { num: '1', title: 'Sektor & bolagstyp', body: renderParagraphs(s1, glossary) },
      { num: '2', title: 'Rådata & finansiella nyckeltal', body: renderKpiTable(s2, glossary) },
      { num: '3', title: 'Sekventiell analys (mot föregående kvartal)', body: renderParagraphs(s3, glossary) },
      { num: '4', title: 'Risker & möjligheter', body: renderParagraphs(s4, glossary) },
      { num: '5', title: 'Fundamentalt värderingsresonemang', body: renderParagraphs(s5, glossary) },
      { num: '6', title: 'Teoretiska värderingsscenarier', body: renderSection6(s6, report, glossary) },
    ];

    return `
      <div class="space-y-4">
        ${blocks.map((b) => `
          <div class="rounded-xl border border-slate-200 bg-white p-4">
            <h4 class="text-xs font-bold uppercase tracking-wider text-teal-800 mb-2.5">
              ${esc(b.num)}. ${esc(b.title)}
            </h4>
            ${b.body}
          </div>
        `).join('')}
      </div>
    `;
  }

  function renderUploadModal(asset) {
    if (!state.uploadModalOpen) return '';
    const admin = isAdmin();
    const curYear = new Date().getFullYear();
    const isBusy = state.busyAction === 'upload';

    return `
      <div class="fixed inset-0 z-50 flex items-center justify-center drawer-backdrop p-4">
        <div class="w-full max-w-lg rounded-xl border border-slate-200 bg-white p-6 shadow-xl">
          <div class="flex items-center justify-between">
            <h3 class="text-base font-semibold text-slate-900">Ladda upp kvartalsrapport — ${esc(asset.name || '')}</h3>
            <button type="button" data-rv-close-upload class="rounded p-1 text-slate-400 hover:bg-slate-100 hover:text-slate-700">✕</button>
          </div>
          <p class="mt-1 text-xs text-slate-500">
            Publika bolagsrapporter (.pdf, .docx, .xlsx, .pptx, .html, .md, .txt) sparas tenant-isolerat för din familj så originalfilen kan laddas ned och analyseras om. Privata bank-/Avanza-filer raderas alltid direkt i Import-vyn.
          </p>
          <form id="rv-upload-form" class="mt-4 space-y-3.5">
            <div class="grid grid-cols-2 gap-3">
              <div>
                <label class="block text-xs font-medium text-slate-600">År *</label>
                <input type="number" name="year" min="2000" max="${curYear + 1}" required value="${curYear}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm tabular-nums">
              </div>
              <div>
                <label class="block text-xs font-medium text-slate-600">Kvartal *</label>
                <select name="quarter" required class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm">
                  <option value="Q1">Q1</option>
                  <option value="Q2">Q2</option>
                  <option value="Q3">Q3</option>
                  <option value="Q4">Q4</option>
                </select>
              </div>
            </div>
            <div>
              <label class="block text-xs font-medium text-slate-600">Rapportfiler (en eller flera, max 25 MB/fil) *</label>
              <input type="file" name="files[]" multiple required accept=".pdf,.docx,.xlsx,.pptx,.doc,.xls,.ppt,.html,.htm,.md,.txt" class="mt-1 block w-full rounded-lg border border-dashed border-slate-300 bg-slate-50 p-3 text-xs text-slate-700 file:mr-3 file:rounded-md file:border-0 file:bg-teal-700 file:px-3 file:py-1.5 file:text-xs file:font-semibold file:text-white hover:file:bg-teal-800">
            </div>
            ${admin ? `
              <label class="inline-flex items-center gap-2 text-xs text-slate-600">
                <input type="checkbox" name="force_overwrite" value="1" class="rounded border-slate-300 text-teal-700">
                Ersätt befintlig rapport / lägg till filer på redan analyserat kvartal
              </label>
            ` : ''}
            <div class="flex justify-end gap-2 pt-3 border-t border-slate-100">
              <button type="button" data-rv-close-upload class="rounded-lg border border-slate-300 bg-white px-3.5 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50">Avbryt</button>
              <button type="submit" ${isBusy ? 'disabled' : ''} class="rounded-lg bg-teal-700 px-4 py-2 text-xs font-semibold text-white hover:bg-teal-800 disabled:opacity-60">
                ${isBusy ? 'Laddar upp…' : 'Ladda upp & extrahera text'}
              </button>
            </div>
          </form>
        </div>
      </div>
    `;
  }

  function renderJsonModal(asset) {
    if (!state.jsonModalOpen) return '';
    const admin = isAdmin();
    const curYear = new Date().getFullYear();
    const isBusy = state.busyAction === 'import_json';

    return `
      <div class="fixed inset-0 z-50 flex items-center justify-center drawer-backdrop p-4">
        <div class="w-full max-w-2xl rounded-xl border border-slate-200 bg-white p-6 shadow-xl">
          <div class="flex items-center justify-between">
            <h3 class="text-base font-semibold text-slate-900">Importera färdig 6-sektions analys-JSON (0 tokens)</h3>
            <button type="button" data-rv-close-json class="rounded p-1 text-slate-400 hover:bg-slate-100 hover:text-slate-700">✕</button>
          </div>
          <p class="mt-1 text-xs text-slate-500">
            Validerar sektion 1–6, normaliserar eventuell äldre Bear/Bull-taxonomi till Negativ/Positiv och beräknar värderingsband deterministiskt utan MindStudio-anrop.
          </p>
          <form id="rv-json-form" class="mt-4 space-y-3.5">
            <div class="grid grid-cols-2 gap-3">
              <div>
                <label class="block text-xs font-medium text-slate-600">År *</label>
                <input type="number" name="year" min="2000" max="${curYear + 1}" required value="${curYear}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm tabular-nums">
              </div>
              <div>
                <label class="block text-xs font-medium text-slate-600">Kvartal *</label>
                <select name="quarter" required class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm">
                  <option value="Q1">Q1</option>
                  <option value="Q2">Q2</option>
                  <option value="Q3">Q3</option>
                  <option value="Q4">Q4</option>
                </select>
              </div>
            </div>
            <div>
              <label class="block text-xs font-medium text-slate-600">Klistra in 6-sektions JSON *</label>
              <textarea name="analysis_json" rows="9" required placeholder='{"1_sektor_och_bolagstyp": {...}, "2_radata_och_finansiella_nyckeltal": {...}, "6_teoretiska_varderingsscenarier": {...}}' class="mt-1 w-full rounded-lg border border-slate-300 p-2.5 font-mono text-xs text-slate-800"></textarea>
            </div>
            ${admin ? `
              <label class="inline-flex items-center gap-2 text-xs text-slate-600">
                <input type="checkbox" name="force_overwrite" value="1" class="rounded border-slate-300 text-teal-700">
                Ersätt befintlig analys för samma kvartal
              </label>
            ` : ''}
            <div class="flex justify-end gap-2 pt-3 border-t border-slate-100">
              <button type="button" data-rv-close-json class="rounded-lg border border-slate-300 bg-white px-3.5 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50">Avbryt</button>
              <button type="submit" ${isBusy ? 'disabled' : ''} class="rounded-lg bg-teal-700 px-4 py-2 text-xs font-semibold text-white hover:bg-teal-800 disabled:opacity-60">
                ${isBusy ? 'Importerar…' : 'Importera JSON (0 tokens)'}
              </button>
            </div>
          </form>
        </div>
      </div>
    `;
  }

  function renderHtml() {
    const detail = state.activeDetail;
    if (!detail || !detail.asset) return '';
    const asset = detail.asset;
    const assetType = String(asset.asset_type || '').toUpperCase();
    const canUpload = assetType !== 'CERTIFICATE' && assetType !== 'BENCHMARK';
    const reports = Array.isArray(detail.reports) ? detail.reports : [];
    const glossary = Array.isArray(detail.financial_glossary) ? detail.financial_glossary : [];
    const admin = isAdmin();

    if (!state.selectedReportId && reports.length > 0) {
      state.selectedReportId = reports[0].id;
    }
    const activeReport = reports.find((r) => Number(r.id) === Number(state.selectedReportId)) || reports[0] || null;
    if (activeReport) {
      state.selectedReportId = activeReport.id;
    }

    const analyzeBusy = state.busyAction === 'analyze';
    const headerButtons = canUpload
      ? `
        <div class="flex flex-wrap items-center gap-2">
          <button type="button" id="rv-open-upload-btn" class="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50">
            + Ladda upp kvartalsrapport
          </button>
          <button type="button" id="rv-open-json-btn" class="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50">
            Importera analys-JSON (0 tokens)
          </button>
        </div>
      `
      : `<span class="text-xs text-slate-500">Kvartalsrapporter laddas upp på underliggande bolag.</span>`;

    let bodyHtml = '';
    if (reports.length === 0) {
      bodyHtml = `
        <div class="rounded-xl border border-dashed border-slate-300 bg-slate-50/60 p-8 text-center">
          <div class="text-sm font-semibold text-slate-800">Inga kvartalsrapporter ännu</div>
          <p class="mt-1 text-xs text-slate-500">Ladda upp en PDF/DOCX/XLSX/HTML-rapport eller importera färdig 6-sektions analys-JSON för att aktivera värderingsmätaren och analysläsaren.</p>
        </div>
      `;
    } else if (activeReport) {
      const files = Array.isArray(activeReport.files) ? activeReport.files : [];
      const canAnalyze = !activeReport.is_analyzed || admin;
      const analyzeLabel = activeReport.is_analyzed ? 'Kör om AI-analys' : 'Kör AI-analys';

      bodyHtml = `
        <div class="space-y-4">
          <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-slate-50/70 p-3.5">
            <div class="flex flex-wrap items-center gap-2.5">
              <label for="rv-quarter-select" class="text-xs font-medium text-slate-600">Period:</label>
              <select id="rv-quarter-select" class="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs font-semibold text-slate-900">
                ${reports.map((r) => `
                  <option value="${r.id}" ${Number(r.id) === Number(activeReport.id) ? 'selected' : ''}>
                    ${esc(r.period_label)} ${r.is_analyzed ? '✓' : '(väntar)'}
                  </option>
                `).join('')}
              </select>
              ${activeReport.is_analyzed
                ? '<span class="rounded-full border border-emerald-200 bg-emerald-50 px-2 py-0.5 text-[11px] font-semibold text-emerald-700">Analyserad</span>'
                : '<span class="rounded-full border border-amber-200 bg-amber-50 px-2 py-0.5 text-[11px] font-semibold text-amber-700">Väntar på AI-analys</span>'}
              ${activeReport.is_easyread
                ? '<span class="rounded-full border border-blue-200 bg-blue-50 px-2 py-0.5 text-[11px] font-semibold text-blue-700">Lättläst</span>'
                : ''}
            </div>

            <div class="flex flex-wrap items-center gap-2">
              ${canAnalyze && files.length > 0 ? `
                <button type="button" id="rv-run-analyze-btn" ${analyzeBusy ? 'disabled' : ''} class="rounded-lg bg-teal-700 px-3 py-1.5 text-xs font-semibold text-white hover:bg-teal-800 disabled:opacity-60">
                  ${analyzeBusy ? 'Analyserar (upp till 180 s)…' : analyzeLabel}
                </button>
              ` : ''}
              ${activeReport.is_analyzed ? `
                <a href="${esc(activeReport.pdf_url)}" class="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50">
                  ↓ Ladda ned analys-PDF
                </a>
              ` : ''}
            </div>
          </div>

          ${analyzeBusy ? `
            <div class="rounded-lg border border-teal-200 bg-teal-50 px-4 py-3 text-xs text-teal-900 flex items-center gap-2.5">
              <span class="inline-block h-3.5 w-3.5 animate-spin rounded-full border-2 border-teal-600 border-t-transparent"></span>
              <span>MindStudio kör 6-sektions kvartalsrapportanalys (kan ta 90–180 sekunder). Lämna inte sidan medan analysen pågår.</span>
            </div>
          ` : ''}

          ${renderSixSections(activeReport, glossary)}

          <div class="rounded-xl border border-slate-200 bg-slate-50/70 p-3.5">
            <div class="text-[11px] font-semibold uppercase tracking-wider text-slate-500 mb-2">Bifogade originalfiler (${files.length})</div>
            ${files.length === 0
              ? '<div class="text-xs text-slate-400">Inga originalfiler bifogade (analysen kan ha importerats via 0-token JSON).</div>'
              : `<div class="flex flex-wrap gap-2">
                  ${files.map((f) => `
                    <a href="${esc(f.download_url)}" class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium text-slate-700 hover:border-teal-400 hover:text-teal-800">
                      <span>↓ ${esc(f.original_file_name)}</span>
                      <span class="text-[10px] text-slate-400 tabular-nums">(${esc(formatSizeChars(f.extracted_chars))})</span>
                    </a>
                  `).join('')}
                </div>`
            }
          </div>
        </div>
      `;
    }

    const glossaryPanel = glossary.length > 0
      ? `
        <div class="mt-4 rounded-xl border border-slate-200 bg-white overflow-hidden">
          <button type="button" id="rv-toggle-glossary-btn" class="w-full flex items-center justify-between px-4 py-2.5 text-left text-xs font-semibold text-slate-700 hover:bg-slate-50">
            <span>Finansiell ordlista (${glossary.length} begrepp — för muspekaren över markerade ord i analysen)</span>
            <span>${state.glossaryOpen ? '▲' : '▼'}</span>
          </button>
          ${state.glossaryOpen ? `
            <div class="border-t border-slate-100 grid grid-cols-1 gap-2 p-4 md:grid-cols-2 bg-slate-50/50">
              ${glossary.map((g) => `
                <div class="rounded-lg border border-slate-200 bg-white p-2.5 text-xs">
                  <div class="font-semibold text-teal-800">${esc(g.term)}</div>
                  <div class="mt-0.5 text-slate-600 leading-relaxed">${esc(g.explanation)}</div>
                </div>
              `).join('')}
            </div>
          ` : ''}
        </div>
      `
      : '';

    return `
      <div class="rounded-xl border border-slate-200 bg-white p-5">
        <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
          <div>
            <h3 class="text-sm font-semibold text-slate-900">Kvartalsrapporter &amp; 6-sektions analys</h3>
            <p class="text-[11px] text-slate-500">Deterministiska värderingsband · pure-PHP svensk PDF-export · 0 AI Math</p>
          </div>
          ${headerButtons}
        </div>
        ${bodyHtml}
        ${glossaryPanel}
      </div>
      ${renderUploadModal(asset)}
      ${renderJsonModal(asset)}
    `;
  }

  function bindEvents() {
    const el = state.mountEl;
    if (!el || !state.activeDetail) return;
    const asset = state.activeDetail.asset;
    const reports = Array.isArray(state.activeDetail.reports) ? state.activeDetail.reports : [];
    const activeReport = reports.find((r) => Number(r.id) === Number(state.selectedReportId)) || reports[0] || null;

    el.querySelector('#rv-quarter-select')?.addEventListener('change', (e) => {
      state.selectedReportId = Number(e.target.value);
      rerender();
    });

    el.querySelector('#rv-toggle-glossary-btn')?.addEventListener('click', () => {
      state.glossaryOpen = !state.glossaryOpen;
      rerender();
    });

    el.querySelector('#rv-open-upload-btn')?.addEventListener('click', () => {
      state.uploadModalOpen = true;
      rerender();
    });
    el.querySelectorAll('[data-rv-close-upload]').forEach((btn) => {
      btn.addEventListener('click', () => {
        state.uploadModalOpen = false;
        rerender();
      });
    });

    el.querySelector('#rv-open-json-btn')?.addEventListener('click', () => {
      state.jsonModalOpen = true;
      rerender();
    });
    el.querySelectorAll('[data-rv-close-json]').forEach((btn) => {
      btn.addEventListener('click', () => {
        state.jsonModalOpen = false;
        rerender();
      });
    });

    el.querySelector('#rv-upload-form')?.addEventListener('submit', async (e) => {
      e.preventDefault();
      const assetId = Number(asset?.id || 0);
      if (!Number.isInteger(assetId) || assetId <= 0) {
        window.MinEkonomiApp.toast('Ogiltigt värdepappers-ID. Ladda om sidan och försök igen.', 'error');
        return;
      }
      const fileInput = e.target.querySelector('input[type="file"]');
      if (!fileInput || !fileInput.files || fileInput.files.length === 0) {
        window.MinEkonomiApp.toast('Välj minst en rapportfil att ladda upp.', 'error');
        return;
      }
      const fd = new FormData(e.target);
      fd.set('asset_id', String(assetId));
      fd.set('family_asset_id', String(assetId));
      fd.set('report_year', String(fd.get('year') || ''));
      fd.set('report_quarter', String(fd.get('quarter') || ''));
      state.busyAction = 'upload';
      rerender();
      try {
        const res = await window.MinEkonomiApp.apiUpload('/api/reports/upload.php', fd);
        const d = res?.data || {};
        state.uploadModalOpen = false;
        state.busyAction = null;
        if (d.report_id) state.selectedReportId = Number(d.report_id);
        window.MinEkonomiApp.toast(d.message || 'Kvartalsrapport uppladdad.', 'success');
        if (typeof state.onReload === 'function') await state.onReload();
      } catch (err) {
        state.busyAction = null;
        rerender();
        window.MinEkonomiApp.toast(err.message || 'Uppladdningen misslyckades.', 'error');
      }
    });

    el.querySelector('#rv-json-form')?.addEventListener('submit', async (e) => {
      e.preventDefault();
      const fd = new FormData(e.target);
      state.busyAction = 'import_json';
      rerender();
      try {
        const res = await window.MinEkonomiApp.apiFetch('/api/reports/import-json.php', {
          method: 'POST',
          body: {
            asset_id: Number(asset.id),
            year: Number(fd.get('year')),
            quarter: String(fd.get('quarter') || ''),
            analysis_json: String(fd.get('analysis_json') || ''),
            force_overwrite: fd.get('force_overwrite') === '1',
          },
        });
        const d = res?.data || {};
        state.jsonModalOpen = false;
        state.busyAction = null;
        if (d.report_id) state.selectedReportId = Number(d.report_id);
        window.MinEkonomiApp.toast(d.message || 'Analys-JSON importerad.', 'success');
        if (typeof state.onReload === 'function') await state.onReload();
      } catch (err) {
        state.busyAction = null;
        rerender();
        window.MinEkonomiApp.toast(err.message || 'Kunde inte importera JSON.', 'error');
      }
    });

    el.querySelector('#rv-run-analyze-btn')?.addEventListener('click', async () => {
      if (!activeReport) return;
      const forceRerun = Boolean(activeReport.is_analyzed);
      if (forceRerun && !window.confirm(`Vill du köra om AI-analysen för ${activeReport.period_label}?`)) return;
      state.busyAction = 'analyze';
      rerender();
      try {
        const res = await window.MinEkonomiApp.apiFetch('/api/reports/analyze.php', {
          method: 'POST',
          body: {
            report_id: Number(activeReport.id),
            force_rerun: forceRerun,
          },
        });
        const d = res?.data || {};
        state.busyAction = null;
        window.MinEkonomiApp.toast(d.message || 'AI-analys klar!', 'success');
        if (typeof state.onReload === 'function') await state.onReload();
      } catch (err) {
        state.busyAction = null;
        rerender();
        window.MinEkonomiApp.toast(err.message || 'AI-analysen misslyckades.', 'error');
      }
    });
  }

  function rerender() {
    if (!state.mountEl) return;
    state.mountEl.innerHTML = renderHtml();
    bindEvents();
  }

  function mount(mountEl, detail, onReload) {
    if (!mountEl) return;
    const prevAssetId = state.activeDetail?.asset?.id;
    const nextAssetId = detail?.asset?.id;
    if (prevAssetId !== nextAssetId) {
      state.selectedReportId = null;
      state.uploadModalOpen = false;
      state.jsonModalOpen = false;
      state.busyAction = null;
    }
    state.mountEl = mountEl;
    state.activeDetail = detail;
    state.onReload = onReload;
    rerender();
  }

  return { mount };
})();
