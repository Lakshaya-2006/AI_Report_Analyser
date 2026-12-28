const $ = (id) => document.getElementById(id);
const messages = $('messages');
const activeCharts = [];
let overviewChart = null;
let currentImagesByFilename = {};
let currentUploadData = null;
let currentInsightsCards = [];
let currentConversation = null;
let conversationHistory = [];

const HISTORY_STORAGE_KEY = 'ai_report_history_v1';
const BOT_AVATAR_SVG = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="10" width="4" height="10" rx="1"/><rect x="10" y="4" width="4" height="16" rx="1"/><rect x="17" y="8" width="4" height="12" rx="1"/></svg>';
const LIGHTBULB_SVG = '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M9 18h6M10 22h4M12 2a7 7 0 0 0-4 12.7c.7.6 1 1.3 1 2.3h6c0-1 .3-1.7 1-2.3A7 7 0 0 0 12 2z"/></svg>';

function getThemePalette(theme) {
  return theme === 'light'
    ? { text: '#475569', title: '#0F172A', border: '#E2E8F0', arcBorder: '#FFFFFF' }
    : { text: '#94A3B8', title: '#F8FAFC', border: '#23314B', arcBorder: '#17233B' };
}

function applyChartTheme(theme) {
  if (typeof Chart === 'undefined') return;
  const p = getThemePalette(theme);
  Chart.defaults.color = p.text;
  Chart.defaults.borderColor = p.border;
  Chart.defaults.font.family = "'Inter', system-ui, -apple-system, 'Segoe UI', sans-serif";
  Chart.defaults.elements.arc.borderColor = p.arcBorder;

  const list = overviewChart ? [overviewChart, ...activeCharts] : activeCharts;
  list.forEach((chart) => {
    if (!chart || !chart.options) return;
    if (chart.options.plugins?.title) chart.options.plugins.title.color = p.title;
    if (chart.options.plugins?.legend?.labels) chart.options.plugins.legend.labels.color = p.text;
    if (chart.options.scales) {
      Object.values(chart.options.scales).forEach((scale) => {
        if (scale.ticks) scale.ticks.color = p.text;
        if (scale.grid) scale.grid.color = p.border;
      });
    }
    chart.update();
  });
}

function applyTheme(theme) {
  const normalized = theme === 'light' ? 'light' : 'dark';
  document.documentElement.setAttribute('data-theme', normalized);
  try { localStorage.setItem('ai_report_theme', normalized); } catch (e) {}

  const icon = $('themeIcon');
  const label = $('themeLabel');
  if (icon && label) {
    if (normalized === 'light') {
      icon.textContent = '🌙';
      label.textContent = 'Dark Mode';
    } else {
      icon.textContent = '☀️';
      label.textContent = 'White Mode';
    }
  }
  applyChartTheme(normalized);
}

applyTheme(document.documentElement.getAttribute('data-theme') || 'dark');

$('themeToggle')?.addEventListener('click', () => {
  const cur = document.documentElement.getAttribute('data-theme') || 'dark';
  applyTheme(cur === 'dark' ? 'light' : 'dark');
});

function pulseElement(el) {
  if (!el) return;
  el.classList.remove('panel-highlight');
  void el.offsetWidth;
  el.classList.add('panel-highlight');
  setTimeout(() => el.classList.remove('panel-highlight'), 950);
}

// Workspace Left Nav actions
document.querySelectorAll('.nav-item[data-nav]').forEach((btn) => {
  btn.addEventListener('click', () => {
    document.querySelectorAll('.nav-item').forEach((n) => n.classList.remove('active'));
    btn.classList.add('active');

    const nav = btn.dataset.nav;
    if (nav === 'dashboard') {
      $('insightsWorkspaceCard').hidden = true;
      $('top')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
      return;
    }

    if (nav === 'insights') {
      showInsightsView();
      return;
    }

    const target = document.getElementById(btn.dataset.target);
    if (target && !target.hidden) {
      target.scrollIntoView({ behavior: 'smooth', block: 'start' });
      pulseElement(target);
    } else {
      const dz = $('dropzone');
      dz?.scrollIntoView({ behavior: 'smooth', block: 'start' });
      pulseElement(dz);
    }
  });
});

function showInsightsView() {
  const card = $('insightsWorkspaceCard');
  const body = $('insightsWorkspaceBody');
  const rightSec = $('insightsSection');

  if (currentInsightsCards.length) {
    const icons = [LIGHTBULB_SVG, '↗', '✓'];
    const classes = ['purple', 'blue', 'green'];
    body.innerHTML = currentInsightsCards.map((c, idx) => `
      <div class="ai-insight-card">
        <div class="insight-head"><span class="ins-ico ${classes[idx % 3]}">${icons[idx % 3]}</span> <strong>${esc(c.title)}</strong></div>
        <p>${esc(c.text)}</p>
      </div>
    `).join('');
  } else {
    body.innerHTML = `
      <div class="ai-insight-card">
        <div class="insight-head"><span class="ins-ico purple">${LIGHTBULB_SVG}</span> <strong>No File Indexed Yet</strong></div>
        <p>Upload a CSV, Excel, PDF, Word document, or PowerPoint file first to generate automatic AI insights, trends, and anomaly checks.</p>
      </div>
    `;
  }

  card.hidden = false;
  card.scrollIntoView({ behavior: 'smooth', block: 'start' });
  pulseElement(card);
  pulseElement(rightSec);
}

$('closeInsightsCardBtn')?.addEventListener('click', () => {
  $('insightsWorkspaceCard').hidden = true;
});

function triggerFilePick() {
  $('file').value = '';
  $('file').click();
}

async function startNewAnalysis(openPicker = true) {
  // Archive current conversation if it exists
  if (currentConversation) {
    await persistCurrentConversation();
  }

  // Clear active charts
  if (overviewChart) {
    overviewChart.destroy();
    overviewChart = null;
  }
  while (activeCharts.length) {
    const ch = activeCharts.pop();
    if (ch) ch.destroy();
  }

  currentImagesByFilename = {};
  currentUploadData = null;
  currentInsightsCards = [];
  currentConversation = null;

  // Reset center workspace UI
  messages.innerHTML = '';
  addMsg('bot', 'Started a new analysis. Upload a CSV, Excel, PDF, Word document, or PowerPoint file above to begin.');
  $('suggestions').innerHTML = '';
  $('overviewChartCard').hidden = true;
  $('overviewVisualsGallery').hidden = true;
  $('overviewVisualsGallery').innerHTML = '';
  $('overviewChartWrap').hidden = true;
  $('previewCard').hidden = true;
  $('previewContent').innerHTML = '';
  $('insightsWorkspaceCard').hidden = true;

  // Reset left sidebar
  $('fileStatusPill').classList.add('waiting');
  $('fileStatusText').textContent = 'Waiting';
  $('fileName').textContent = 'No file uploaded';
  $('metaType').textContent = '—';
  $('metaCount1Label').textContent = 'Rows';
  $('metaCount1Val').textContent = '—';
  $('metaCount2Label').textContent = 'Cols';
  $('metaCount2Val').textContent = '—';
  $('structureTitle').textContent = 'Data Columns';
  $('structureCount').textContent = '0 fields';
  $('columnList').innerHTML = '<li class="empty-col">Upload a file to inspect fields</li>';

  // Reset right sidebar
  $('overviewHeading').textContent = 'Dataset Overview';
  $('ovLabel1').textContent = 'Total Rows';
  $('ovVal1').textContent = '—';
  $('ovLabel2').textContent = 'Total Columns';
  $('ovVal2').textContent = '—';
  $('ovLabel3').textContent = 'Missing Values';
  $('ovVal3').textContent = '—';
  $('ovLabel4').textContent = 'Duplicates Removed';
  $('ovVal4').textContent = '—';
  renderDefaultInsights();

  // Disable chat until a new file is uploaded
  $('question').value = '';
  $('question').disabled = true;
  $('sendBtn').disabled = true;

  // Reset backend PHP session dataset & chat history
  try {
    await fetch('history.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ action: 'reset' }),
    });
  } catch (e) {}

  renderHistoryList();
  $('top')?.scrollIntoView({ behavior: 'smooth', block: 'start' });

  if (openPicker) {
    triggerFilePick();
  }
}

$('uploadTriggerBtn')?.addEventListener('click', triggerFilePick);
$('navNewAnalysis')?.addEventListener('click', () => startNewAnalysis(true));
$('topNewAnalysisBtn')?.addEventListener('click', () => startNewAnalysis(true));

// Drag & Drop support on Welcome Card
const dropzone = $('dropzone');
if (dropzone) {
  ['dragenter', 'dragover'].forEach((ev) => {
    dropzone.addEventListener(ev, (e) => {
      e.preventDefault();
      dropzone.classList.add('dragover');
    });
  });
  ['dragleave', 'drop'].forEach((ev) => {
    dropzone.addEventListener(ev, (e) => {
      e.preventDefault();
      dropzone.classList.remove('dragover');
    });
  });
  dropzone.addEventListener('drop', (e) => {
    const file = e.dataTransfer?.files?.[0];
    if (file) uploadFile(file);
  });
}

$('file').addEventListener('change', () => {
  const file = $('file').files[0];
  if (file) uploadFile(file);
});

function esc(s) {
  return String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

function formatRichText(s) {
  return esc(s)
    .replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>')
    .replace(/\n/g, '<br>');
}

function addMsg(role, html) {
  const row = document.createElement('div');
  row.className = 'msg-row ' + (role === 'user' ? 'user-row' : 'bot-row');

  const avatar = document.createElement('div');
  avatar.className = 'avatar ' + (role === 'user' ? 'user-avatar' : 'bot-avatar');
  avatar.setAttribute('aria-hidden', 'true');
  if (role === 'user') {
    avatar.textContent = '👤';
  } else {
    avatar.innerHTML = BOT_AVATAR_SVG;
  }

  const bubble = document.createElement('div');
  bubble.className = 'msg ' + role;
  bubble.innerHTML = html;

  if (role === 'user') {
    row.appendChild(bubble);
    row.appendChild(avatar);
  } else {
    row.appendChild(avatar);
    row.appendChild(bubble);
  }

  messages.appendChild(row);
  messages.scrollTop = messages.scrollHeight;
  return bubble;
}

function renderDefaultInsights() {
  const container = $('aiInsightsList');
  if (!container) return;
  container.innerHTML = `
    <div class="ai-insight-card">
      <div class="insight-head"><span class="ins-ico purple">${LIGHTBULB_SVG}</span> <strong>Key Findings</strong></div>
      <p>Upload a spreadsheet or document to unlock automatic insights, trends, and visual analysis.</p>
    </div>
    <div class="ai-insight-card">
      <div class="insight-head"><span class="ins-ico blue">↗</span> <strong>Important Trends</strong></div>
      <p>Time-series trajectories, category rankings, and key document highlights will appear here.</p>
    </div>
    <div class="ai-insight-card">
      <div class="insight-head"><span class="ins-ico green">✓</span> <strong>Anomaly &amp; Visual Check</strong></div>
      <p>Outliers, data quality checks, OCR results, and PDF diagrams are surfaced automatically.</p>
    </div>
  `;
}

function renderRightInsights(cards) {
  const container = $('aiInsightsList');
  if (!container || !cards || !cards.length) return;
  currentInsightsCards = cards;
  const styles = [
    { cls: 'purple', icon: LIGHTBULB_SVG },
    { cls: 'blue', icon: '↗' },
    { cls: 'green', icon: '✓' },
  ];
  container.innerHTML = cards.slice(0, 3).map((c, idx) => {
    const st = styles[idx % styles.length];
    return `<div class="ai-insight-card">
      <div class="insight-head"><span class="ins-ico ${st.cls}">${st.icon}</span> <strong>${esc(c.title)}</strong></div>
      <p>${esc(c.text)}</p>
    </div>`;
  }).join('');
}

function loadLocalHistory() {
  try {
    const raw = localStorage.getItem(HISTORY_STORAGE_KEY);
    const parsed = raw ? JSON.parse(raw) : [];
    conversationHistory = Array.isArray(parsed) ? parsed : [];
  } catch (e) {
    conversationHistory = [];
  }
}

function saveLocalHistory() {
  try {
    localStorage.setItem(HISTORY_STORAGE_KEY, JSON.stringify(conversationHistory.slice(0, 20)));
  } catch (e) {}
}

async function syncHistoryFromServer() {
  loadLocalHistory();
  try {
    const res = await fetch('history.php');
    const data = await res.json();
    if (data.ok && Array.isArray(data.conversations) && data.conversations.length) {
      const merged = [...data.conversations];
      conversationHistory.forEach((loc) => {
        if (!merged.some((m) => m.id === loc.id)) {
          merged.push(loc);
        }
      });
      conversationHistory = merged.slice(0, 20);
      saveLocalHistory();
    }
  } catch (e) {}
  renderHistoryList();
}

async function persistCurrentConversation() {
  if (!currentConversation) return;
  conversationHistory = [
    currentConversation,
    ...conversationHistory.filter((c) => c.id !== currentConversation.id),
  ].slice(0, 20);
  saveLocalHistory();
  renderHistoryList();

  try {
    await fetch('history.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ action: 'save', conversation: currentConversation }),
    });
  } catch (e) {}
}

function renderHistoryList() {
  const list = $('recentActivity');
  const clearBtn = $('clearHistoryBtn');
  if (!list) return;

  if (!conversationHistory.length) {
    list.innerHTML = '<li class="activity-item empty-act"><span>No previous conversations yet</span><span class="act-status muted">Idle</span></li>';
    if (clearBtn) clearBtn.hidden = true;
    return;
  }

  if (clearBtn) clearBtn.hidden = false;
  list.innerHTML = '';

  conversationHistory.slice(0, 10).forEach((conv) => {
    const li = document.createElement('li');
    const isActive = currentConversation && currentConversation.id === conv.id;
    li.className = 'activity-item clickable' + (isActive ? ' active-conv' : '');
    const count = (conv.turns || []).length;
    const sub = `${conv.updatedAt || conv.createdAt || ''} · ${count} ${count === 1 ? 'question' : 'questions'}`;
    li.innerHTML = `
      <div class="act-meta">
        <span class="act-title" title="${esc(conv.file)}">${esc(conv.file)}</span>
        <span class="act-sub">${esc(sub)}</span>
      </div>
      <span class="act-status">${isActive ? 'Active' : 'Open'}</span>
    `;
    li.onclick = () => restoreConversation(conv);
    list.appendChild(li);
  });
}

$('clearHistoryBtn')?.addEventListener('click', async () => {
  conversationHistory = [];
  saveLocalHistory();
  renderHistoryList();
  try {
    await fetch('history.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ action: 'clear' }),
    });
  } catch (e) {}
});

function tableHtml(columns, rows) {
  const fmt = (v) => (typeof v === 'number' ? v.toLocaleString(undefined, { maximumFractionDigits: 2 }) : esc(v ?? ''));
  let h = '<div class="tablewrap"><table><thead><tr>' + columns.map((c) => `<th>${esc(c)}</th>`).join('') + '</tr></thead><tbody>';
  rows.forEach((r) => { h += '<tr>' + columns.map((c) => `<td>${fmt(r[c])}</td>`).join('') + '</tr>'; });
  return h + '</tbody></table></div>';
}

function kpisHtml(kpis) {
  if (!kpis || !kpis.length) return '';
  return '<div class="kpis">' + kpis.map((k) =>
    `<div class="kpi"><span class="kpi-label">${esc(k.label)}</span><strong class="kpi-val">${esc(k.value)}</strong></div>`
  ).join('') + '</div>';
}

function visualFindingsHtml(findings) {
  if (!findings || !findings.length) return '';
  return '<div class="visual-cards">' + findings.map((vf) => {
    const imgMeta = vf.filename && currentImagesByFilename[vf.filename] ? currentImagesByFilename[vf.filename] : null;
    const imgTag = imgMeta
      ? `<img src="${esc(imgMeta.url)}" alt="${esc(vf.title)}" data-url="${esc(imgMeta.url)}" data-caption="${esc(vf.title + (vf.location ? ' (' + vf.location + ')' : ''))}" class="inline-visual-thumb">`
      : '';
    const loc = vf.location ? ` · ${esc(vf.location)}` : '';
    return `<div class="visual-card">
      ${imgTag}
      <div class="visual-card-head">
        <span class="visual-card-title">${esc(vf.title)}</span>
        <span class="visual-badge">${esc(vf.type || 'diagram')}${loc}</span>
      </div>
      <p>${formatRichText(vf.summary)}</p>
    </div>`;
  }).join('') + '</div>';
}

function renderSection(sec, chartJobs) {
  let html = '<div class="report-section">';
  if (sec.title) html += `<h4 class="sec-title">${esc(sec.title)}</h4>`;
  if (sec.answer) html += `<p class="sec-answer">${formatRichText(sec.answer)}</p>`;
  html += kpisHtml(sec.kpis);
  if (sec.insights && sec.insights.length) {
    html += '<ul class="insights">' + sec.insights.map((i) => `<li>${formatRichText(i)}</li>`).join('') + '</ul>';
  }
  if (sec.table && sec.table.rows && sec.table.rows.length) {
    html += tableHtml(sec.table.columns, sec.table.rows);
    if (sec.table.total > sec.table.rows.length) {
      html += `<small>Showing ${sec.table.rows.length} of ${sec.table.total} rows.</small>`;
    }
  } else if (sec.table) {
    html += '<br><small>No matching rows.</small>';
  }
  if (sec.chart) {
    const cid = 'chart_' + Math.random().toString(36).slice(2, 10);
    html += `<div class="chartbox"><canvas id="${cid}"></canvas></div>`;
    chartJobs.push({ id: cid, config: sec.chart });
  }
  html += '</div>';
  return html;
}

function buildBotResponseHtml(d) {
  let html = '';
  const chartJobs = [];
  if (d.ok) {
    if (d.sections && d.sections.length) {
      html += '<div class="lead-answer">' + formatRichText(d.answer) + '</div>';
      d.sections.forEach((sec) => { html += renderSection(sec, chartJobs); });
    } else {
      html += '<div class="lead-answer">' + formatRichText(d.answer) + '</div>';
      html += kpisHtml(d.kpis);
      if (d.insights && d.insights.length) {
        html += '<ul class="insights">' + d.insights.map((i) => `<li>${formatRichText(i)}</li>`).join('') + '</ul>';
      }
      html += visualFindingsHtml(d.visual_findings);
      if (d.table && d.table.rows && d.table.rows.length) {
        html += tableHtml(d.table.columns, d.table.rows);
        if (d.table.total > d.table.rows.length) html += `<small>Showing ${d.table.rows.length} of ${d.table.total} rows.</small>`;
      } else if (d.table) {
        html += '<br><small>No matching rows.</small>';
      }
      if (d.chart) {
        const cid = 'chart_' + Math.random().toString(36).slice(2, 10);
        html += `<div class="chartbox"><canvas id="${cid}"></canvas></div>`;
        chartJobs.push({ id: cid, config: d.chart });
      }
    }
  } else {
    html += formatRichText(d.answer || 'Unable to answer.');
    if (d.debug) {
      html += '<details><summary><small>Model output (debug)</small></summary><pre style="white-space:pre-wrap;font-size:12px">' + esc(d.debug) + '</pre></details>';
    }
  }
  return { html, chartJobs };
}

function suggestionsForTabular(schema) {
  const num = schema.filter((c) => c.type === 'number' && !/(^|_)(id|no|num|code)$/i.test(c.name)).map((c) => c.name);
  const date = schema.filter((c) => c.type === 'date').map((c) => c.name);
  const txt = schema.filter((c) => c.type === 'text').map((c) => c.name);
  const s = ['Summarize this dataset'];
  if (num[0]) s.push(`What is the total ${num[0]}?`);
  if (txt[0] && num[0]) s.push(`Top 5 ${txt[0]} by ${num[0]}`);
  if (date[0] && num[0]) s.push(`Show monthly ${num[0]} trend`);
  else if (txt[0] && num[0]) s.push(`Show ${num[0]} by ${txt[0]} as a pie chart`);
  return s;
}

function suggestionsForDocument(d) {
  const label = d.doc_type === 'pdf' ? 'PDF' : (d.doc_type === 'powerpoint' ? 'PowerPoint' : 'document');
  return [
    `Summarize this ${label}`,
    'Analyse all diagrams, charts, and images',
    'Extract key metrics and findings into a table',
    d.doc_type === 'pdf' ? 'Explain figures and flowcharts page by page' : 'List main action items and takeaways',
  ];
}

function createThemedChart(canvas, config, maintainAspect = true) {
  const theme = document.documentElement.getAttribute('data-theme') || 'dark';
  const p = getThemePalette(theme);
  const cfg = JSON.parse(JSON.stringify(config));
  cfg.options = cfg.options || {};
  cfg.options.maintainAspectRatio = maintainAspect;
  cfg.options.plugins = cfg.options.plugins || {};
  if (cfg.options.plugins.title) cfg.options.plugins.title.color = p.title;
  cfg.options.plugins.legend = cfg.options.plugins.legend || {};
  cfg.options.plugins.legend.labels = Object.assign({}, cfg.options.plugins.legend.labels, { color: p.text });
  return new Chart(canvas, cfg);
}

function mapSchemaTypeLabel(t) {
  if (t === 'number') return 'FLOAT/NUM';
  if (t === 'date') return 'DATE';
  return 'STRING';
}

function openLightbox(url, caption) {
  $('lightboxImg').src = url;
  $('lightboxCaption').textContent = caption;
  $('lightbox').hidden = false;
}

$('lightboxClose')?.addEventListener('click', () => { $('lightbox').hidden = true; });
$('lightbox')?.addEventListener('click', (e) => {
  if (e.target === $('lightbox')) $('lightbox').hidden = true;
});
$('lightboxAskBtn')?.addEventListener('click', () => {
  const cap = $('lightboxCaption').textContent || 'this image';
  $('lightbox').hidden = true;
  $('question').value = `Analyse the diagram or image "${cap}" in detail and explain what it shows.`;
  $('chatForm').requestSubmit();
});

document.addEventListener('click', (e) => {
  const thumb = e.target.closest('.inline-visual-thumb');
  if (thumb) openLightbox(thumb.dataset.url, thumb.dataset.caption || '');
});

function renderUploadedWorkspace(d) {
  currentUploadData = d;
  currentImagesByFilename = {};
  $('fileStatusPill').classList.remove('waiting');
  $('fileStatusText').textContent = 'Ready';
  $('fileName').textContent = d.file;
  $('metaType').textContent = d.ext || (d.doc_type ? d.doc_type.toUpperCase() : 'FILE');

  if (overviewChart) {
    overviewChart.destroy();
    overviewChart = null;
  }

  if (d.mode === 'document') {
    const unitCount = d.info.pages ?? d.info.slides ?? d.info.sections ?? 0;
    const unitName = d.doc_type === 'pdf' ? 'Pages' : (d.doc_type === 'powerpoint' ? 'Slides' : 'Sections');
    $('metaCount1Label').textContent = unitName;
    $('metaCount1Val').textContent = unitCount.toLocaleString();
    $('metaCount2Label').textContent = 'Images';
    $('metaCount2Val').textContent = (d.info.images_count || 0).toLocaleString();

    $('structureTitle').textContent = 'Document Structure';
    $('structureCount').textContent = `${(d.outline || []).length} ${unitName.toLowerCase()}`;
    $('columnList').innerHTML = (d.outline || []).map((item) =>
      `<li><span class="col-name" title="${esc(item.label)}">${esc(item.label)}</span><span class="col-type">${esc(item.badge || 'DOC')}</span></li>`
    ).join('') || '<li class="empty-col">Visual / scanned document</li>';

    $('overviewHeading').textContent = 'Document Overview';
    $('ovLabel1').textContent = unitName;
    $('ovVal1').textContent = unitCount.toLocaleString();
    $('ovLabel2').textContent = 'Total Words';
    $('ovVal2').textContent = (d.info.word_count || 0).toLocaleString();
    $('ovLabel3').textContent = 'Images / Diagrams';
    $('ovVal3').textContent = (d.info.images_count || 0).toLocaleString();
    $('ovLabel4').textContent = 'OCR / Tables';
    $('ovVal4').textContent = `${d.info.ocr_count || 0} / ${d.info.tables_count || 0}`;

    if (d.overview_insights) renderRightInsights(d.overview_insights);

    if (d.images && d.images.length) {
      $('overviewChartCard').hidden = false;
      $('overviewChartTitle').textContent = 'Extracted Images & Diagrams';
      $('overviewChartSub').textContent = `${d.images.length} visual(s) ready for AI diagram & visual analysis (click to inspect)`;
      $('overviewChartBadge').textContent = (d.info.ocr_engine && d.info.ocr_engine !== 'none') ? `OCR: ${d.info.ocr_engine}` : 'Multimodal';
      $('overviewChartWrap').hidden = true;
      $('overviewVisualsGallery').hidden = false;
      $('overviewVisualsGallery').innerHTML = d.images.slice(0, 6).map((img) => {
        currentImagesByFilename[img.filename] = img;
        const cap = `${unitName.slice(0, -1)} ${img.page} (${img.filename})`;
        return `<div class="visual-card">
          <img src="${esc(img.url)}" alt="${esc(cap)}" data-url="${esc(img.url)}" data-caption="${esc(cap)}" class="inline-visual-thumb">
          <div class="visual-card-head"><span class="visual-card-title">${esc(cap)}</span><span class="visual-badge">${esc(img.source || 'image')}</span></div>
          <p>${img.ocr_preview ? 'OCR: ' + esc(img.ocr_preview) : 'Click image to inspect or ask AI to explain it.'}</p>
        </div>`;
      }).join('');
    } else {
      $('overviewChartCard').hidden = true;
      $('overviewVisualsGallery').hidden = true;
      $('overviewVisualsGallery').innerHTML = '';
    }

    $('previewCard').hidden = false;
    $('previewTitle').textContent = 'Document Preview';
    $('previewMeta').textContent = `${unitCount} ${unitName.toLowerCase()} · ${(d.info.word_count || 0).toLocaleString()} words`;
    let prevHtml = '';
    if (d.preview && d.preview.length && d.columns && d.columns.length) {
      prevHtml += tableHtml(d.columns, d.preview.slice(0, 5));
    } else {
      prevHtml += '<div class="doc-outline-grid">' + (d.outline || []).slice(0, 6).map((o) =>
        `<div class="doc-outline-card"><strong>${esc(o.label)}</strong><p>${esc(o.excerpt || '(Visual/no text)')}</p></div>`
      ).join('') + '</div>';
    }
    $('previewContent').innerHTML = prevHtml;

    $('suggestions').innerHTML = '';
    suggestionsForDocument(d).forEach((q) => {
      const b = document.createElement('button');
      b.className = 'chip'; b.type = 'button'; b.textContent = q;
      b.onclick = () => { $('question').value = q; $('chatForm').requestSubmit(); };
      $('suggestions').appendChild(b);
    });

    return `I have indexed <strong>${esc(d.file)}</strong> (${unitCount} ${unitName.toLowerCase()}, ${(d.info.images_count || 0)} images/diagrams). Ask me to summarize sections, extract metrics, or explain any diagrams and charts.`;
  }

  // Tabular mode (CSV / Excel)
  $('metaCount1Label').textContent = 'Rows';
  $('metaCount1Val').textContent = d.info.rows.toLocaleString();
  $('metaCount2Label').textContent = 'Cols';
  $('metaCount2Val').textContent = d.info.columns.toLocaleString();

  $('structureTitle').textContent = 'Data Columns';
  $('structureCount').textContent = `${d.schema.length} fields`;
  $('columnList').innerHTML = d.schema.map((c) =>
    `<li><span class="col-name" title="${esc(c.name)}">${esc(c.name)}</span><span class="col-type">${mapSchemaTypeLabel(c.type)}</span></li>`
  ).join('');

  $('overviewHeading').textContent = 'Dataset Overview';
  $('ovLabel1').textContent = 'Total Rows';
  $('ovVal1').textContent = d.info.rows.toLocaleString();
  $('ovLabel2').textContent = 'Total Columns';
  $('ovVal2').textContent = d.info.columns.toLocaleString();
  $('ovLabel3').textContent = 'Missing Values';
  $('ovVal3').textContent = d.info.missing_cells.toLocaleString();
  $('ovLabel4').textContent = 'Duplicates Removed';
  $('ovVal4').textContent = d.info.duplicates_removed.toLocaleString();

  if (d.overview_insights) renderRightInsights(d.overview_insights);

  if (d.overview_chart) {
    $('overviewChartCard').hidden = false;
    $('overviewChartTitle').textContent = d.overview_title || 'Dataset Trend Overview';
    $('overviewChartSub').textContent = `Generated from active dataset (${d.info.rows.toLocaleString()} clean rows)`;
    $('overviewChartBadge').textContent = d.overview_chart.type.toUpperCase();
    $('overviewVisualsGallery').hidden = true;
    $('overviewVisualsGallery').innerHTML = '';
    $('overviewChartWrap').hidden = false;
    overviewChart = createThemedChart($('overviewChartCanvas'), d.overview_chart, false);
  } else {
    $('overviewChartCard').hidden = true;
    $('overviewVisualsGallery').hidden = true;
  }

  $('previewCard').hidden = false;
  $('previewTitle').textContent = 'Data Preview';
  const topRows = d.preview.slice(0, 5);
  $('previewMeta').textContent = `Showing top ${topRows.length} of ${d.info.rows.toLocaleString()} rows`;
  $('previewContent').innerHTML = tableHtml(d.columns, topRows);

  $('suggestions').innerHTML = '';
  suggestionsForTabular(d.schema).forEach((q) => {
    const b = document.createElement('button');
    b.className = 'chip'; b.type = 'button'; b.textContent = q;
    b.onclick = () => { $('question').value = q; $('chatForm').requestSubmit(); };
    $('suggestions').appendChild(b);
  });

  return `I have indexed <strong>${esc(d.file)}</strong> (${d.info.rows.toLocaleString()} rows, ${d.info.columns} columns). Ask me to summarize performance, rank top records, or inspect trends.`;
}

function restoreConversation(conv) {
  if (!conv || !conv.uploadData) return;

  while (activeCharts.length) {
    const ch = activeCharts.pop();
    if (ch) ch.destroy();
  }

  currentConversation = conv;
  messages.innerHTML = '';
  const intro = renderUploadedWorkspace(conv.uploadData);
  addMsg('bot', intro);

  (conv.turns || []).forEach((turn) => {
    addMsg('user', esc(turn.q));
    const { html, chartJobs } = buildBotResponseHtml(turn.response);
    addMsg('bot', html);
    chartJobs.forEach((job) => {
      const canvas = document.getElementById(job.id);
      if (canvas) activeCharts.push(createThemedChart(canvas, job.config, true));
    });
  });

  $('question').disabled = false;
  $('sendBtn').disabled = false;
  renderHistoryList();
  $('chat')?.scrollIntoView({ behavior: 'smooth', block: 'start' });

  fetch('history.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ action: 'activate', id: conv.id }),
  }).catch(() => {});
}

async function uploadFile(file) {
  // Archive previous conversation and clear chat before loading the new file
  if (currentConversation) {
    await persistCurrentConversation();
  }

  while (activeCharts.length) {
    const ch = activeCharts.pop();
    if (ch) ch.destroy();
  }
  messages.innerHTML = '';
  $('insightsWorkspaceCard').hidden = true;

  const fd = new FormData();
  fd.append('file', file);
  const note = addMsg('bot', `Indexing <b>${esc(file.name)}</b>…`);
  $('fileStatusPill').classList.add('waiting');
  $('fileStatusText').textContent = 'Reading…';

  try {
    const res = await fetch('upload.php', { method: 'POST', body: fd });
    const d = await res.json();
    if (!d.ok) {
      note.textContent = d.error;
      $('fileStatusText').textContent = 'Error';
      return;
    }

    const intro = renderUploadedWorkspace(d);
    note.innerHTML = intro;

    const now = new Date();
    const timeStr = now.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
    currentConversation = {
      id: 'conv_' + Date.now() + '_' + Math.random().toString(36).slice(2, 6),
      file: d.file,
      createdAt: timeStr,
      updatedAt: timeStr,
      uploadData: d,
      turns: [],
    };
    await persistCurrentConversation();

    $('question').disabled = false;
    $('sendBtn').disabled = false;
    $('question').focus();
  } catch (err) {
    note.textContent = 'Upload failed: ' + err.message;
    $('fileStatusText').textContent = 'Error';
  }
}

$('chatForm').addEventListener('submit', async (e) => {
  e.preventDefault();
  const q = $('question').value.trim();
  if (!q) return;
  $('question').value = '';
  addMsg('user', esc(q));
  const wait = addMsg('bot', 'Analysing… 0s');
  $('sendBtn').disabled = true;
  const t0 = Date.now();
  const timer = setInterval(() => {
    const s = Math.round((Date.now() - t0) / 1000);
    wait.textContent = 'Analysing… ' + s + 's' + (s > 20 ? ' (multimodal synthesis in progress)' : '');
  }, 1000);
  const ctrl = new AbortController();
  const abortTimer = setTimeout(() => ctrl.abort(), 320000);
  try {
    const res = await fetch('chat.php', {
      method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ message: q }), signal: ctrl.signal,
    });
    const raw = await res.text();
    let d;
    try { d = JSON.parse(raw); }
    catch (err) { throw new Error('Server did not return valid JSON. Start of reply: ' + raw.slice(0, 300)); }

    clearInterval(timer);
    const { html, chartJobs } = buildBotResponseHtml(d);
    wait.innerHTML = html;

    if (d.ok) {
      if (d.insights && d.insights.length) {
        renderRightInsights(d.insights.slice(0, 3).map((txt, i) => ({
          title: ['Key Finding', 'Trend / Pattern', 'Recommendation'][i] || 'Insight',
          text: txt,
        })));
      }
      if (chartJobs.length) {
        chartJobs.forEach((job) => {
          const canvas = document.getElementById(job.id);
          if (canvas) activeCharts.push(createThemedChart(canvas, job.config, true));
        });
      }
      if (currentConversation) {
        currentConversation.turns.push({ q, response: d });
        currentConversation.updatedAt = new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
        await persistCurrentConversation();
      }
    }
  } catch (err) {
    clearInterval(timer);
    wait.textContent = err.name === 'AbortError' ? 'Request timed out. Please try again with a more specific question.' : 'Something went wrong: ' + err.message;
  }
  clearTimeout(abortTimer);
  $('sendBtn').disabled = false;
  messages.scrollTop = messages.scrollHeight;
});

syncHistoryFromServer();
