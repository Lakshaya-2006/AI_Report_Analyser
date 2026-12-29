<!DOCTYPE html>
<html lang="en" data-theme="dark">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>AI_REPORT_ANALYSER</title>
<script>
  (function () {
    try {
      var saved = localStorage.getItem('ai_report_theme');
      var theme = (saved === 'light' || saved === 'dark') ? saved : 'dark';
      document.documentElement.setAttribute('data-theme', theme);
    } catch (e) {}
  })();
</script>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap">
<link rel="stylesheet" href="assets/style.css">
<script src="https://cdn.jsdelivr.net/npm/chart.js@4"></script>
</head>
<body>
<div class="app-shell">
  <!-- LEFT WORKSPACE SIDEBAR -->
  <aside class="left-sidebar">
    <div class="brand-box">
      <div class="brand-logo" aria-hidden="true">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 3v18h18"/><rect x="7" y="10" width="3" height="7" rx="1"/><rect x="12" y="6" width="3" height="11" rx="1"/><rect x="17" y="13" width="3" height="4" rx="1"/></svg>
      </div>
      <div>
        <div class="brand-title">AI_REPORT_ANALYSER</div>
        <div class="brand-sub">Intelligent Data Analysis</div>
      </div>
    </div>

    <div class="nav-label">Workspace</div>
    <nav class="side-nav" aria-label="Workspace navigation">
      <button type="button" class="nav-item active" data-nav="dashboard" data-target="top">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/></svg>
        <span>Dashboard</span>
      </button>
      <button type="button" class="nav-item" id="navNewAnalysis">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="9"/><path d="M12 8v8M8 12h8"/></svg>
        <span>New Analysis</span>
      </button>
      <button type="button" class="nav-item" data-nav="preview" data-target="previewCard">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="16" rx="2"/><path d="M3 10h18M9 10v10"/></svg>
        <span>Data Preview</span>
      </button>
      <button type="button" class="nav-item" id="navInsights" data-nav="insights" data-target="insightsSection">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 18h6M10 22h4M12 2a7 7 0 0 0-4 12.7c.7.6 1 1.3 1 2.3h6c0-1 .3-1.7 1-2.3A7 7 0 0 0 12 2z"/></svg>
        <span>Insights</span>
      </button>
      <button type="button" class="nav-item" data-nav="charts" data-target="overviewChartCard">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 20h18M7 16v-5M12 16V7M17 16v-8"/></svg>
        <span>Charts</span>
      </button>
    </nav>

    <div class="uploaded-card">
      <div class="uploaded-head">
        <span>Uploaded File</span>
        <span id="fileStatusPill" class="status-pill waiting"><span class="dot"></span> <span id="fileStatusText">Waiting</span></span>
      </div>
      <div class="uploaded-file-row">
        <div class="file-icon-box" aria-hidden="true">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
        </div>
        <div id="fileName" class="uploaded-filename">No file uploaded</div>
      </div>
      <div class="uploaded-meta-grid">
        <div>
          <span class="meta-k">Type</span>
          <strong id="metaType" class="meta-v">—</strong>
        </div>
        <div>
          <span id="metaCount1Label" class="meta-k">Rows</span>
          <strong id="metaCount1Val" class="meta-v">—</strong>
        </div>
        <div>
          <span id="metaCount2Label" class="meta-k">Cols</span>
          <strong id="metaCount2Val" class="meta-v">—</strong>
        </div>
      </div>
    </div>

    <div class="columns-section">
      <div class="columns-head">
        <span id="structureTitle">Data Columns</span>
        <span id="structureCount" class="muted-count">0 fields</span>
      </div>
      <ul id="columnList" class="column-pills">
        <li class="empty-col">Upload a file to inspect fields</li>
      </ul>
    </div>
  </aside>

  <!-- CENTER WORKSPACE -->
  <main class="center-main" id="top">
    <header class="topbar">
      <div>
        <h1>AI_REPORT_ANALYSER</h1>
        <p class="topbar-sub">Turn your data &amp; documents into meaningful insights</p>
      </div>
      <div class="topbar-actions">
        <span class="engine-pill"><span class="dot"></span> AI Engine Online</span>
        <button type="button" id="themeToggle" class="btn-outline" aria-label="Toggle dark and white mode" title="Toggle Dark / White mode">
          <span id="themeIcon" aria-hidden="true">☀️</span>
          <span id="themeLabel">White Mode</span>
        </button>
        <button type="button" id="topNewAnalysisBtn" class="btn-outline">+ New Analysis</button>
      </div>
    </header>

    <!-- WELCOME / UPLOAD DROPZONE CARD -->
    <section id="dropzone" class="welcome-card">
      <div class="welcome-left">
        <div class="welcome-icon" aria-hidden="true">
          <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><path d="M12 18v-6M9 15l3-3 3 3"/></svg>
        </div>
        <div>
          <h2>Welcome to AI_REPORT_ANALYSER</h2>
          <p>Upload your dataset or document and ask questions in natural language.</p>
          <div class="formats-row">
            <span>Supported formats:</span>
            <span class="fmt-pill">CSV</span>
            <span class="fmt-pill">XLSX</span>
            <span class="fmt-pill">XLS</span>
            <span class="fmt-pill">PDF</span>
            <span class="fmt-pill">DOCX</span>
            <span class="fmt-pill">PPTX</span>
            <span class="fmt-pill">TXT</span>
            <span class="fmt-pill">PNG</span>
            <span class="fmt-pill">JPG</span>
            <span class="fmt-pill">IMG</span>
          </div>
        </div>
      </div>
      <form id="uploadForm" class="welcome-right">
        <input type="file" id="file" accept=".csv,.xlsx,.xls,.pdf,.pptx,.ppt,.docx,.doc,.odt,.rtf,.txt,.md,.png,.jpg,.jpeg,.webp,.gif,.bmp,.img,image/*" hidden>
        <button type="button" id="uploadTriggerBtn" class="btn-primary">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
          <span>Upload Dataset / Doc</span>
        </button>
      </form>
    </section>

    <!-- OVERVIEW CHART / VISUAL DIAGRAMS CARD -->
    <section id="overviewChartCard" class="panel-card" hidden>
      <div class="card-head">
        <div>
          <h3 id="overviewChartTitle">Monthly Overview</h3>
          <p id="overviewChartSub" class="card-sub">Generated from active upload</p>
        </div>
        <span id="overviewChartBadge" class="badge-soft">Auto Visual</span>
      </div>
      <div id="overviewChartWrap" class="overview-chart-wrap" hidden>
        <canvas id="overviewChartCanvas"></canvas>
      </div>
      <div id="overviewVisualsGallery" class="visual-cards" hidden></div>
    </section>

    <!-- DATA / DOCUMENT PREVIEW CARD -->
    <section id="previewCard" class="panel-card" hidden>
      <div class="card-head">
        <h3 id="previewTitle">Data Preview</h3>
        <span id="previewMeta" class="card-sub">Showing top 5 rows</span>
      </div>
      <div id="previewContent"></div>
    </section>

    <!-- DEDICATED INSIGHTS VIEW CARD (SHOWN WHEN INSIGHTS TAB IS CLICKED) -->
    <section id="insightsWorkspaceCard" class="panel-card" hidden>
      <div class="card-head">
        <div>
          <h3>AI Insights Summary</h3>
          <p class="card-sub">Key findings, trends, anomalies, and visual highlights from the active file</p>
        </div>
        <button type="button" id="closeInsightsCardBtn" class="btn-outline">Close</button>
      </div>
      <div id="insightsWorkspaceBody" class="insights-workspace-grid"></div>
    </section>

    <!-- CHAT WORKSPACE CARD -->
    <section id="chat" class="panel-card chat-card">
      <div class="card-head chat-head">
        <h3>Ask your data anything</h3>
        <span class="card-sub">Natural language SQL, document &amp; diagram synthesis</span>
      </div>

      <div id="messages">
        <div class="msg-row bot-row">
          <div class="avatar bot-avatar" aria-hidden="true">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="10" width="4" height="10" rx="1"/><rect x="10" y="4" width="4" height="16" rx="1"/><rect x="17" y="8" width="4" height="12" rx="1"/></svg>
          </div>
          <div class="msg bot">Upload a CSV, Excel, PDF, Word document, or PowerPoint file above, then ask questions about its numbers, text, images, or diagrams.</div>
        </div>
      </div>

      <div id="suggestions" class="suggestions-bar"></div>

      <form id="chatForm" class="chat-input-bar">
        <input type="text" id="question" placeholder="Ask a question about your dataset or document..." autocomplete="off" disabled>
        <button type="submit" id="sendBtn" class="btn-send" disabled aria-label="Send question">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg>
        </button>
      </form>
    </section>
  </main>

  <!-- RIGHT OVERVIEW SIDEBAR -->
  <aside class="right-sidebar" id="insightsPanel">
    <section class="overview-block">
      <h3 id="overviewHeading" class="side-heading">Dataset Overview</h3>
      <div class="kpi-grid-2x2">
        <div class="ov-kpi">
          <span id="ovLabel1" class="ov-k">Total Rows</span>
          <strong id="ovVal1" class="ov-v">—</strong>
        </div>
        <div class="ov-kpi">
          <span id="ovLabel2" class="ov-k">Total Columns</span>
          <strong id="ovVal2" class="ov-v">—</strong>
        </div>
        <div class="ov-kpi">
          <span id="ovLabel3" class="ov-k">Missing Values</span>
          <strong id="ovVal3" class="ov-v accent-green">—</strong>
        </div>
        <div class="ov-kpi">
          <span id="ovLabel4" class="ov-k">Duplicates Removed</span>
          <strong id="ovVal4" class="ov-v accent-amber">—</strong>
        </div>
      </div>
    </section>

    <section class="insights-block" id="insightsSection">
      <h3 class="side-heading">AI Insights</h3>
      <div id="aiInsightsList" class="ai-insights-stack">
        <div class="ai-insight-card">
          <div class="insight-head">
            <span class="ins-ico purple"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M9 18h6M10 22h4M12 2a7 7 0 0 0-4 12.7c.7.6 1 1.3 1 2.3h6c0-1 .3-1.7 1-2.3A7 7 0 0 0 12 2z"/></svg></span>
            <strong>Key Findings</strong>
          </div>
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
      </div>
    </section>

    <section class="activity-block">
      <div class="history-head">
        <h3 class="side-heading">Conversation History</h3>
        <button type="button" id="clearHistoryBtn" class="btn-link" hidden>Clear</button>
      </div>
      <ul id="recentActivity" class="activity-list">
        <li class="activity-item empty-act"><span>No previous conversations yet</span><span class="act-status muted">Idle</span></li>
      </ul>
    </section>
  </aside>
</div>

<div id="lightbox" class="lightbox" hidden>
  <div class="lightbox-card">
    <button type="button" id="lightboxClose" class="lightbox-close" aria-label="Close preview">&times;</button>
    <img id="lightboxImg" src="" alt="Extracted visual">
    <p id="lightboxCaption"></p>
    <button type="button" id="lightboxAskBtn" class="chip">Analyse this image / diagram</button>
  </div>
</div>

<script src="assets/app.js"></script>
</body>
</html>
