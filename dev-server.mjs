import http from 'node:http';
import fs from 'node:fs';
import path from 'node:path';

const PORT = Number(process.env.PORT || 3000);
const ROOT = process.cwd();

function escapeHtml(value) {
	return String(value)
		.replaceAll('&', '&amp;')
		.replaceAll('<', '&lt;')
		.replaceAll('>', '&gt;')
		.replaceAll('"', '&quot;')
		.replaceAll("'", '&#39;');
}

function readPluginHeader() {
	try {
		const content = fs.readFileSync(path.join(ROOT, 'archondigital-autoblog.php'), 'utf8');
		const name = content.match(/^\s*\*\s*Plugin Name:\s*(.+)$/m)?.[1]?.trim() || 'ArchonDigital AutoBlog';
		const version = content.match(/^\s*\*\s*Version:\s*(.+)$/m)?.[1]?.trim() || '';
		const desc = content.match(/^\s*\*\s*Description:\s*(.+)$/m)?.[1]?.trim() || '';
		return { name, version, desc };
	} catch {
		return { name: 'ArchonDigital AutoBlog', version: '', desc: '' };
	}
}

const server = http.createServer((req, res) => {
	const urlPath = (req.url || '/').split('?')[0];

	if (urlPath === '/favicon.ico') {
		res.writeHead(204);
		res.end();
		return;
	}

	if (urlPath === '/healthz') {
		res.writeHead(200, { 'Content-Type': 'application/json; charset=utf-8' });
		res.end(JSON.stringify({ ok: true }));
		return;
	}

	const plugin = readPluginHeader();
	const html = `<!doctype html>
<html lang="en">
<head>
	<meta charset="utf-8" />
	<meta name="viewport" content="width=device-width, initial-scale=1" />
	<title>${escapeHtml(plugin.name)} — WordPress Plugin Workspace</title>
	<style>
		body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; margin: 0; background: #f6f7f7; color: #1d2327; }
		main { max-width: 720px; margin: 48px auto; background: #fff; border: 1px solid #dcdcde; border-radius: 6px; padding: 28px 32px; box-shadow: 0 1px 2px rgba(0,0,0,.04); }
		h1 { margin: 0 0 8px; font-size: 22px; }
		.meta { color: #50575e; font-size: 14px; margin-bottom: 18px; }
		p { line-height: 1.6; }
		code, pre { background: #f0f0f1; border-radius: 4px; font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 13px; }
		code { padding: 2px 6px; }
		pre { padding: 12px 14px; overflow-x: auto; }
	</style>
</head>
<body>
	<main>
		<h1>${escapeHtml(plugin.name)}${plugin.version ? ` v${escapeHtml(plugin.version)}` : ''}</h1>
		<div class="meta">WordPress PHP Plugin Workspace</div>
		<p>${escapeHtml(plugin.desc)}</p>
		<p>This repository is a WordPress PHP plugin (entry point <code>archondigital-autoblog.php</code>). Run WordPress admin UI tests and PHPUnit-free integration suites inside your Laragon PHP environment:</p>
		<pre>php tests/run.php</pre>
	</main>
</body>
</html>`;

	res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
	res.end(html);
});

server.listen(PORT, '0.0.0.0', () => {
	console.log(`Preview server listening on http://0.0.0.0:${PORT}`);
});
