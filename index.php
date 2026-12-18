<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>AI Report Analyser</title>
<link rel="stylesheet" href="assets/style.css">
<script src="https://cdn.jsdelivr.net/npm/chart.js@4"></script>
</head>
<body>
<header>
  <h1>AI Report Analyser</h1>
  <form id="uploadForm">
    <input type="file" id="file" accept=".csv,.xlsx,.xls" required>
    <button type="submit">Upload</button>
  </form>
</header>

<main>
  <aside id="sidebar" hidden>
    <h3 id="fileName"></h3>
    <p id="fileInfo"></p>
    <h4>Columns</h4>
    <ul id="columnList"></ul>
    <h4>Try asking</h4>
    <div id="suggestions"></div>
  </aside>

  <section id="chat">
    <div id="messages">
      <div class="msg bot">Upload an Excel or CSV file, then ask questions about it in plain English.</div>
    </div>
    <form id="chatForm">
      <input type="text" id="question" placeholder="e.g. Show monthly revenue trend" autocomplete="off" disabled>
      <button type="submit" id="sendBtn" disabled>Send</button>
    </form>
  </section>
</main>
<script src="assets/app.js"></script>
</body>
</html>
