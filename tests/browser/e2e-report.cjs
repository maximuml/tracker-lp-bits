// HTML report generator: embeds screenshots as base64, groups results by area.
const fs = require('fs');
const OUT = '/tmp/e2e';
const results = JSON.parse(fs.readFileSync(OUT + '/results.json'));
function esc(s){ return (s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;'); }
function img64(file) {
  try { return 'data:image/png;base64,' + fs.readFileSync(OUT + '/shots/' + file).toString('base64'); }
  catch { return null; }
}
const byArea = {};
for (const r of results) { (byArea[r.area] = byArea[r.area] || []).push(r); }
const counts = { PASS: 0, FAIL: 0, ERROR: 0, DONE: 0, SKIP: 0, WARN: 0 };
results.forEach(r => counts[r.status] = (counts[r.status]||0) + 1);
let html = `<!DOCTYPE html><html><head><meta charset="utf-8"><title>Pre-release E2E Report — tracker-lp-bits</title>
<style>
body{font-family:-apple-system,'Segoe UI',Roboto,sans-serif;margin:0;background:#f4f5f7;color:#1a1a1a}
header{background:#1e293b;color:#fff;padding:28px 40px}
h1{margin:0 0 6px;font-size:24px}
.meta{opacity:.75;font-size:13px}
.summary{display:flex;gap:14px;padding:20px 40px;flex-wrap:wrap}
.chip{background:#fff;border-radius:8px;padding:12px 20px;box-shadow:0 1px 3px rgba(0,0,0,.1);font-size:14px}
.chip b{font-size:22px;display:block}
.pass b{color:#16a34a}.fail b{color:#dc2626}.done b{color:#2563eb}.other b{color:#64748b}
section{margin:24px 40px}
h2{font-size:18px;border-bottom:2px solid #cbd5e1;padding-bottom:6px;text-transform:capitalize}
.case{background:#fff;border-radius:8px;margin:12px 0;padding:14px 18px;box-shadow:0 1px 2px rgba(0,0,0,.08)}
.case h3{margin:0 0 4px;font-size:15px;display:flex;align-items:center;gap:10px}
.badge{font-size:11px;padding:2px 10px;border-radius:10px;color:#fff;font-weight:600}
.badge.PASS{background:#16a34a}.badge.FAIL{background:#dc2626}.badge.ERROR{background:#ea580c}.badge.DONE{background:#2563eb}.badge.SKIP{background:#94a3b8}.badge.WARN{background:#d97706}
.detail{font-size:12px;color:#64748b;font-family:monospace;margin:4px 0 10px}
img{max-width:100%;border:1px solid #e2e8f0;border-radius:6px;display:block;margin-top:8px}
details{cursor:pointer}summary{font-size:12px;color:#2563eb;margin-top:6px}
footer{padding:20px 40px;font-size:12px;color:#94a3b8}
</style></head><body>
<header><h1>Pre-release E2E Report — tracker-lp-bits</h1>
<div class="meta">Generated: ${new Date().toISOString()} · Themes tested: Unshatter light/dark, Classic light/dark · Base: pre-release branch state</div></header>
<div class="summary">
<div class="chip pass"><b>${counts.PASS||0}</b>PASS</div>
<div class="chip fail"><b>${(counts.FAIL||0)+(counts.ERROR||0)}</b>FAIL/ERROR</div>
<div class="chip done"><b>${counts.DONE||0}</b>ACTIONS DONE</div>
<div class="chip other"><b>${results.length}</b>TOTAL CHECKS</div>
</div>`;
const order = Object.keys(byArea).sort((a,b) => a.localeCompare(b));
for (const area of order) {
  html += `<section><h2>${esc(area)}</h2>`;
  for (const r of byArea[area]) {
    const img = r.shot ? img64(r.shot) : null;
    html += `<div class="case"><h3>${esc(r.name)} <span class="badge ${r.status}">${r.status}</span></h3>
<div class="detail">${esc(r.detail)} · ${esc(r.ts)}</div>`;
    if (img) html += `<details open><summary>Screenshot (full page)</summary><img src="${img}" alt="${esc(r.name)}"></details>`;
    else if (r.shot) html += `<div class="detail">screenshot missing: ${esc(r.shot)}</div>`;
    html += `</div>`;
  }
  html += `</section>`;
}
html += `<footer>tracker-lp-bits pre-release e2e · full-page screenshots embedded base64</footer></body></html>`;
fs.writeFileSync(OUT + '/report.html', html);
console.log('report written: ' + (html.length/1024/1024).toFixed(1) + ' MB html, checks=' + results.length);
