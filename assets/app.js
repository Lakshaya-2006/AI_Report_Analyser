const $ = (id) => document.getElementById(id);
const messages = $('messages');

if (typeof Chart !== 'undefined') {
  Chart.defaults.color = '#94A3B8';
  Chart.defaults.borderColor = '#293650';
  Chart.defaults.font.family = "'Inter', system-ui, -apple-system, 'Segoe UI', sans-serif";
  Chart.defaults.elements.arc.borderColor = '#1B2740';
}

function esc(s) {
  return String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

function addMsg(cls, html) {
  const div = document.createElement('div');
  div.className = 'msg ' + cls;
  div.innerHTML = html;
  messages.appendChild(div);
  messages.scrollTop = messages.scrollHeight;
  return div;
}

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

function renderSection(sec, chartJobs) {
  let html = '<div class="report-section">';
  if (sec.title) html += `<h4 class="sec-title">${esc(sec.title)}</h4>`;
  if (sec.answer) html += `<p class="sec-answer">${esc(sec.answer)}</p>`;
  html += kpisHtml(sec.kpis);
  if (sec.insights && sec.insights.length) {
    html += '<ul class="insights">' + sec.insights.map((i) => `<li>${esc(i)}</li>`).join('') + '</ul>';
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

function suggestionsFor(schema) {
  const num = schema.filter((c) => c.type === 'number' && !/(^|_)(id|no|num|code)$/i.test(c.name)).map((c) => c.name);
  const date = schema.filter((c) => c.type === 'date').map((c) => c.name);
  const txt = schema.filter((c) => c.type === 'text').map((c) => c.name);
  const s = ['Give me a summary report of this data'];
  if (num[0]) s.push(`What is the total ${num[0]}?`);
  if (txt[0] && num[0]) s.push(`Top 5 ${txt[0]} by ${num[0]}`);
  if (date[0] && num[0]) s.push(`Show monthly ${num[0]} trend`);
  if (txt[0] && num[0] && date[0]) s.push(`Show total ${num[0]}, top 5 ${txt[0]}, and monthly ${num[0]} trend`);
  else if (txt[0] && num[0]) s.push(`Show ${num[0]} by ${txt[0]} as a pie chart`);
  return s;
}

$('uploadForm').addEventListener('submit', async (e) => {
  e.preventDefault();
  const file = $('file').files[0];
  if (!file) return;
  const fd = new FormData();
  fd.append('file', file);
  const note = addMsg('bot', 'Reading your file…');
  try {
    const res = await fetch('upload.php', { method: 'POST', body: fd });
    const d = await res.json();
    if (!d.ok) { note.textContent = d.error; return; }

    $('sidebar').hidden = false;
    $('fileName').textContent = d.file;
    let infoTxt = `${d.info.rows} rows, ${d.info.columns} columns. ${d.info.duplicates_removed} duplicates removed, ${d.info.missing_cells} blank cells`;
    if (d.info.blank_rows_removed) infoTxt += `, ${d.info.blank_rows_removed} empty rows skipped`;
    if (d.info.type_inconsistencies) infoTxt += `, ${d.info.type_inconsistencies} inconsistent values cleaned`;
    $('fileInfo').textContent = infoTxt + '.';
    $('columnList').innerHTML = d.schema.map((c) => `<li>${esc(c.name)} <span class="type">${c.type}</span></li>`).join('');
    $('suggestions').innerHTML = '';
    suggestionsFor(d.schema).forEach((q) => {
      const b = document.createElement('button');
      b.className = 'chip'; b.type = 'button'; b.textContent = q;
      b.onclick = () => { $('question').value = q; $('chatForm').requestSubmit(); };
      $('suggestions').appendChild(b);
    });

    note.innerHTML = `Loaded <b>${esc(d.file)}</b>. Here is a preview:` + tableHtml(d.columns, d.preview) + '<br>Ask me anything about this data.';
    $('question').disabled = false; $('sendBtn').disabled = false; $('question').focus();
  } catch (err) {
    note.textContent = 'Upload failed: ' + err.message;
  }
});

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
    wait.textContent = 'Analysing… ' + s + 's' + (s > 20 ? ' (the first question can be slow while the model loads)' : '');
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
    catch (e) { throw new Error('Server did not return valid JSON. Start of reply: ' + raw.slice(0, 300)); }
    let html = '';
    const chartJobs = [];
    if (d.ok) {
      if (d.sections && d.sections.length) {
        html += '<div class="lead-answer">' + esc(d.answer).replace(/\n/g, '<br>') + '</div>';
        d.sections.forEach((sec) => { html += renderSection(sec, chartJobs); });
      } else {
        html += '<div class="lead-answer">' + esc(d.answer).replace(/\n/g, '<br>') + '</div>';
        html += kpisHtml(d.kpis);
        if (d.insights && d.insights.length) html += '<ul class="insights">' + d.insights.map((i) => `<li>${esc(i)}</li>`).join('') + '</ul>';
        if (d.table && d.table.rows.length) {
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
      html += esc(d.answer).replace(/\n/g, '<br>');
      if (d.debug) {
        html += '<details><summary><small>Model output (debug)</small></summary><pre style="white-space:pre-wrap;font-size:12px">' + esc(d.debug) + '</pre></details>';
      }
    }
    clearInterval(timer);
    wait.innerHTML = html;
    if (d.ok && chartJobs.length) {
      chartJobs.forEach((job) => {
        const canvas = document.getElementById(job.id);
        if (canvas) new Chart(canvas, job.config);
      });
    }
  } catch (err) {
    clearInterval(timer);
    wait.textContent = err.name === 'AbortError' ? 'Timed out. Ollama is too slow: try a smaller model (see config.php).' : 'Something went wrong: ' + err.message;
  }
  clearTimeout(abortTimer);
  $('sendBtn').disabled = false;
  messages.scrollTop = messages.scrollHeight;
});
