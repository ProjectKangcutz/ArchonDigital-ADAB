import http from 'node:http';
import fs from 'node:fs';
import path from 'node:path';

const PORT = Number(process.env.PORT || 3000);
const HOST = '0.0.0.0';
const ROOT = process.cwd();
const PLUGIN_DIR = path.join(ROOT, 'wp-content', 'plugins', 'archondigital-autoblog');

function escapeHtml(value) {
  return String(value)
    .replaceAll('&', '&amp;')
    .replaceAll('<', '&lt;')
    .replaceAll('>', '&gt;')
    .replaceAll('"', '&quot;')
    .replaceAll("'", '&#39;');
}

function listFilesRecursive(dir, baseDir = dir) {
  if (!fs.existsSync(dir)) return [];
  const entries = fs.readdirSync(dir, { withFileTypes: true });
  const files = [];
  for (const entry of entries) {
    const full = path.join(dir, entry.name);
    if (entry.isDirectory()) {
      files.push(...listFilesRecursive(full, baseDir));
    } else if (entry.isFile()) {
      files.push(path.relative(baseDir, full).replaceAll('\\', '/'));
    }
  }
  return files.sort();
}

function renderPage() {
  const pluginFiles = listFilesRecursive(PLUGIN_DIR);
  const phpFiles = pluginFiles.filter((f) => f.endsWith('.php'));
  const docFiles = pluginFiles.filter((f) => f.startsWith('docs/'));
  const testFiles = pluginFiles.filter((f) => f.startsWith('tests/'));

  const fileItems = pluginFiles
    .map((f) => `<li><code>${escapeHtml(f)}</code></li>`)
    .join('\n');

  return `<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <title>ArchonDigital AutoBlog — Workspace Status</title>
  <style>
    body { font-family: system-ui, -apple-system, sans-serif; background: #f3f6fa; color: #10243b; margin: 0; padding: 24px; line-height: 1.5; }
    .container { max-width: 960px; margin: 0 auto; }
    .hero { background: #10243b; color: #fff; padding: 20px 24px; border-radius: 10px; margin-bottom: 16px; }
    .hero h1 { margin: 0 0 6px; font-size: 22px; }
    .hero p { margin: 0; color: #29d5e8; font-size: 14px; }
    .notice { background: #fff; border-left: 4px solid #29d5e8; padding: 14px 16px; border-radius: 6px; margin-bottom: 16px; }
    .grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap: 16px; margin-bottom: 16px; }
    .card { background: #fff; border: 1px solid #dfe6ef; border-radius: 10px; padding: 16px 18px; }
    .card h2 { margin: 0 0 10px; font-size: 16px; border-bottom: 2px solid #29d5e8; padding-bottom: 6px; }
    .badge { display: inline-block; padding: 2px 10px; border-radius: 999px; font-size: 12px; font-weight: 600; background: #fff3e0; color: #8a5a00; border: 1px solid #f0b429; }
    .badge-ok { background: #e3f7fb; color: #0b6e7d; border-color: #29d5e8; }
    ul { margin: 8px 0 0; padding-left: 18px; max-height: 320px; overflow: auto; }
    li { margin: 3px 0; font-size: 13px; }
    code { background: #f3f6fa; padding: 1px 5px; border-radius: 4px; }
  </style>
</head>
<body>
  <div class="container">
    <header class="hero">
      <h1>ArchonDigital AutoBlog — WordPress Plugin Workspace</h1>
      <p>Tahap 1 (Foundation) · Source Commit: df6bdae4c769fc4b554c8bddd0e5372b3a353d98</p>
    </header>

    <div class="notice">
      <strong>Read-only Node.js Preview Host:</strong> This AI Studio container runs Node.js without PHP 8.2+, WordPress 6.8+, or MySQL. The original WordPress PHP codebase is preserved untouched with no Node.js conversion or in-memory database simulation.
    </div>

    <div class="grid">
      <section class="card">
        <h2>Repository Source</h2>
        <p><span class="badge badge-ok">INTACT</span> <code>ProjectKangcutz/ARCHONDIGITAL-AUTOBLOG</code> (<code>main</code>)</p>
        <p>Plugin files present: <strong>${pluginFiles.length}</strong> (${phpFiles.length} PHP files, ${docFiles.length} docs, ${testFiles.length} test files)</p>
      </section>

      <section class="card">
        <h2>Runtime &amp; Test Status</h2>
        <p><span class="badge">NOT RUN</span> PHP syntax lint (<code>php -l</code>)</p>
        <p><span class="badge">NOT RUN</span> Unit tests (<code>tests/run.php</code>)</p>
        <p><span class="badge">NOT RUN</span> WordPress / MySQL migrations (10 <code>$wpdb-&gt;prefix</code> tables)</p>
      </section>
    </div>

    <section class="card">
      <h2>Plugin Files (<code>wp-content/plugins/archondigital-autoblog/</code>)</h2>
      <ul>
        ${fileItems || '<li>No plugin files found.</li>'}
      </ul>
    </section>
  </div>
</body>
</html>`;
}

const server = http.createServer((req, res) => {
  if (req.url === '/health') {
    res.writeHead(200, { 'Content-Type': 'application/json; charset=utf-8' });
    res.end(JSON.stringify({ status: 'ok', mode: 'read-only-wordpress-workspace' }));
    return;
  }

  res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
  res.end(renderPage());
});

server.listen(PORT, HOST, () => {
  console.log(`Workspace status server listening on http://${HOST}:${PORT}`);
});
