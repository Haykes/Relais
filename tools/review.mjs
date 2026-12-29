// Run with node tools/review.mjs before.json report.json review.html
import { readFile, writeFile } from 'node:fs/promises';
import { extname, resolve } from 'node:path';

const families = [
  ['Effort', 'Estimated effort'],
  ['Difficulty', 'Difficulty'],
  ['LCOM', 'Class cohesion'],
  ['Maintainability', 'Maintainability'],
  ['', 'Other findings'],
];

const escapeHtml = (value) =>
  String(value)
    .replaceAll('&', '&amp;')
    .replaceAll('<', '&lt;')
    .replaceAll('>', '&gt;')
    .replaceAll('"', '&quot;')
    .replaceAll("'", '&#39;');
const number = (value) => value.toLocaleString('en-US', { maximumFractionDigits: 10 });
const difference = (delta) => (delta > 0 ? '+' : '') + number(delta);

// Ignore object key order only. Keep array order, types, case and full messages, including
// thresholds computed by the analyzer.
function signature(problem) {
  return JSON.stringify(problem, (_, value) => {
    if (value === null || typeof value !== 'object' || Array.isArray(value)) return value;
    return Object.fromEntries(
      Object.keys(value)
        .sort()
        .map((key) => [key, value[key]]),
    );
  });
}

function indexFiles(report) {
  const slash = (value) => value.replaceAll('\\', '/');
  const root = slash(report.project.commonPath ?? '').replace(/\/?$/, '/');
  const relative = (name) => {
    const path = slash(name);
    if (path.startsWith(root) && root !== '/') return path.slice(root.length);
    // Keep absolute paths from the local machine out of the report.
    return /^(?:[a-z]:)?\//i.test(path) ? path.split('/').at(-1) : path;
  };
  const entities = new Map(report.files.map(({ id, name }) => [id, relative(name)]));
  const files = new Map([...entities.values()].map((path) => [path, 0]));
  for (const { id, metrics } of report.classes) {
    if (metrics.filePath) entities.set(id, relative(metrics.filePath));
  }
  for (const { id, metrics } of report.functions) {
    const owner = metrics.classInfo?.split(',')[0].trim();
    // Some enums are absent from the class list. Their methods provide the ID and qualified name
    // needed to recover the PSR-4 path.
    const source = relative(metrics.filePath ?? '');
    const fallback = source.startsWith('App/') ? source.slice(4) + '.php' : source;
    const path = entities.get(owner) ?? fallback;
    if (!files.has(path)) continue;
    if (owner) entities.set(owner, path);
    entities.set(id, path);
  }
  return { entities, files };
}

// Match methods within their own files. Identical names across paths do not imply a rename.
function effortByFile(functions, entities) {
  const methods = new Map();
  let total = 0;
  let maximum = 0;
  let measured = 0;
  for (const { id, name, metrics } of functions) {
    const value = metrics.effort;
    if (!Number.isFinite(value)) continue;
    measured++;
    total += value;
    maximum = Math.max(maximum, value);
    const path = entities.get(id);
    if (!path) continue;
    if (!methods.has(path)) methods.set(path, new Map());
    methods.get(path).set(name, value);
  }
  return { methods, total, maximum, measured };
}

function effortSummary(before, now) {
  if (!before.measured || !now.measured) return '';
  const measures = [
    ['Combined effort', before.total, now.total],
    ['Mean per method', before.total / before.measured, now.total / now.measured],
    ['Highest single method', before.maximum, now.maximum],
  ];
  const rows = measures
    .map(([title, a, b]) => {
      const change = a ? evolution(Math.round(((b - a) * 1000) / a) / 10) + ' %' : '—';
      return `<tr><th scope="row">${title}</th>
      <td>${number(Math.round(a))}</td><td><strong>${number(Math.round(b))}</strong></td>
      <td>${change}</td></tr>`;
    })
    .join('');
  return `<section><h2>Estimated effort by method</h2>
  <p>The current ${number(now.measured)} methods are compared with ${number(before.measured)} methods at baseline. The estimate includes new methods. It reflects operations in the code and has no unit of time.</p>
  <table class="effort"><thead><tr><th>Metric</th><th>Baseline</th><th>Current</th><th>Change</th></tr></thead>
  <tbody>${rows}</tbody></table>
  <p>The threshold follows the mean. As the mean falls, an unchanged method can cross it. Expand a file below to inspect individual methods.</p></section>`;
}

function fileDetails(path, before, now) {
  const name = path.split('/').at(-1);
  const title = `<small>${escapeHtml(path.slice(0, -name.length))}</small>${escapeHtml(name)}`;
  const methods = now.effort.methods.get(path);
  if (!methods?.size) return title;
  const previous = before.effort.methods.get(path);
  const entries = [...methods]
    .sort((a, b) => b[1] - a[1])
    .map(([method, value]) => {
      const old = previous?.get(method);
      const initial = old === undefined ? '—' : number(Math.round(old));
      return `<li><code>${escapeHtml(method)}()</code> <span>${initial} → <b>${number(Math.round(value))}</b></span></li>`;
    })
    .join('');
  return `<details><summary>${title}</summary><div>Estimated effort · baseline → current</div><ul>${entries}</ul></details>`;
}

// Count the methods the visitor actually checked. A class without eligible methods
// gets 100% by default, so averaging class percentages would overstate coverage.
function documentation(functions) {
  const inspected = functions.filter(({ metrics }) => typeof metrics.hasDocBlock === 'boolean');
  const documented = inspected.filter(({ metrics }) => metrics.hasDocBlock).length;
  return { documented, total: inspected.length };
}

function documentationSummary(before, now) {
  if (!before.total || !now.total) return '';
  const row = (title, { documented, total }) =>
    `<tr><th scope="row">${title}</th>
      <td>${number(documented)} / ${number(total)}</td>
      <td>${number(total - documented)}</td>
      <td><strong>${number(Math.round((1000 * documented) / total) / 10)} %</strong></td></tr>`;
  return `<section><h2>PHP documentation</h2>
  <p>The tool checks public methods including those in interfaces and enums. Magic methods such as <code>__construct</code> are excluded.</p>
  <table><thead><tr><th>Version</th><th>With PHPDoc</th><th>Without PHPDoc</th><th>Coverage</th></tr></thead>
  <tbody>${row('Baseline', before)}${row('Current', now)}</tbody></table>
  <p>Coverage measures the presence of a PHPDoc block. Review its accuracy separately. Test coverage is a different metric.</p></section>`;
}

async function loadReport(filename) {
  const data = JSON.parse((await readFile(filename, 'utf8')).replace(/^\uFEFF/, ''));
  const score = data.project?.metrics?.healthScore?.value;
  const grade = data.project?.metrics?.healthScoreGrade?.value;
  if (
    !Number.isFinite(score) ||
    typeof grade !== 'string' ||
    !['files', 'classes', 'functions', 'problems'].every((key) => Array.isArray(data[key]))
  ) {
    throw new Error('Incomplete PHPCodeArcheology report.');
  }
  const { entities, files } = indexFiles(data);
  const seen = new Set();
  const counts = families.map(() => 0);
  let unassigned = 0;
  let warnings = 0;
  for (const problem of data.problems) {
    const key = signature(problem);
    if (seen.has(key)) continue;
    seen.add(key);
    const family = families.findIndex(([prefix]) => String(problem.message).startsWith(prefix));
    counts[family]++;
    if (problem.level === 'warning') warnings++;
    const path = entities.get(problem.entityId);
    if (files.has(path)) files.set(path, files.get(path) + 1);
    else unassigned++;
  }
  const raw = data.problems.length;
  return {
    score,
    grade,
    raw,
    distinct: seen.size,
    repeated: raw - seen.size,
    counts,
    files,
    unassigned,
    warnings,
    docs: documentation(data.functions),
    effort: effortByFile(data.functions, entities),
  };
}

function evolution(delta) {
  return `<span class="${delta > 0 ? 'up' : delta < 0 ? 'down' : 'stable'}">${difference(delta)}</span>`;
}

function indicators(before, now) {
  return [
    ['score', 'Code health'],
    ['raw', 'Raw findings'],
    ['distinct', 'Distinct findings'],
    ['repeated', 'Exact duplicates'],
  ]
    .map(([key, title]) => {
      const score = key === 'score';
      return `<div class="stat"><div>${title}</div>
      <strong>${score ? '<b>' + escapeHtml(now.grade) + '</b>' : ''}${number(now[key])}${score ? '<small> / 100</small>' : ''}</strong>
      <span>Baseline &nbsp;${score ? escapeHtml(before.grade) + ' · ' : ''}${number(before[key])}</span>
    </div>`;
    })
    .join('');
}

function familyRows(before, now) {
  const maximum = Math.max(1, ...before.counts, ...now.counts);
  return families
    .map(([, title], index) => {
      const a = before.counts[index],
        b = now.counts[index];
      if (!a && !b) return '';
      return `<tr><th scope="row">${title}</th>
      <td class="plot" aria-hidden="true"><div><i style="width:${(100 * b) / maximum}%"></i><em style="left:${(100 * a) / maximum}%"></em></div></td>
      <td>${number(a)}</td><td><strong>${number(b)}</strong></td><td>${evolution(b - a)}</td></tr>`;
    })
    .join('');
}

function ranking(before, now) {
  const modules = new Set();
  const rows = [...now.files]
    .sort(([left, a], [right, b]) => b - a || left.localeCompare(right, 'en'))
    .map(([path, total]) => {
      const module = path.includes('/') ? path.split('/')[0] : 'Root';
      modules.add(module);
      const previous = before.files.get(path);
      const added = previous === undefined;
      return `<tr data-module="${escapeHtml(module)}" data-total="${total}" data-path="${escapeHtml(path)}">
      <th scope="row">${fileDetails(path, before, now)}</th>
      <td>${added ? '—' : number(previous)}</td><td><strong>${number(total)}</strong></td>
      <td>${added ? '<span class="new">New</span>' : evolution(total - previous)}</td></tr>`;
    })
    .join('');
  const options = [...modules]
    .sort()
    .map((module) => `<option>${escapeHtml(module)}</option>`)
    .join('');
  return `<div class="filters">
    <label>Search<input type="search" placeholder="File name or path" id="query"></label>
    <label>Module<select id="module"><option value="">All modules</option>${options}</select></label>
    <label class="toggle"><input id="active" type="checkbox"> Only files with findings</label>
    <button type="button" id="reset">Reset</button>
    </div>
    <p id="results" role="status">${now.files.size} files · ${number(now.distinct - now.unassigned)} distinct findings</p>
    <table id="files"><thead><tr><th scope="col">File</th><th>Baseline</th><th>Current</th><th>Change</th></tr></thead>
    <tbody>${rows}</tbody></table>`;
}

// This script is fixed. Never interpret report text as JavaScript.
function filterFiles() {
  const get = (id) => document.getElementById(id);
  const fold = (value) => value.trim().toLocaleLowerCase('en');
  const rows = [...document.querySelectorAll('#files tbody tr')];
  const query = get('query'),
    module = get('module'),
    active = get('active');
  function update() {
    const term = fold(query.value);
    let count = 0,
      total = 0;
    for (const row of rows) {
      const alerts = Number(row.dataset.total);
      row.hidden =
        (module.value && row.dataset.module !== module.value) ||
        (active.checked && alerts === 0) ||
        !fold(row.dataset.path).includes(term);
      if (!row.hidden) {
        count++;
        total += alerts;
      }
    }
    get('results').textContent = count
      ? `${count} of ${rows.length} files · ${total} distinct finding${total === 1 ? '' : 's'}`
      : 'No files match the current filters.';
  }
  for (const control of [query, module, active]) control.addEventListener('input', update);
  get('reset').addEventListener('click', () => {
    for (const detail of document.querySelectorAll('#files details[open]')) detail.open = false;
    query.value = module.value = '';
    active.checked = false;
    update();
    query.focus();
  });
  update();
}
const css = /* CSS */ `
*{box-sizing:border-box}
:root{color:#26233c;background:#f7f7fc;font:15px/1.5 system-ui,sans-serif;font-variant-numeric:tabular-nums;--line:#e6e5f0;--accent:#6745cb;--muted:#65657b}
body{margin:0}main{max-width:1080px;margin:auto;padding:36px 26px 56px}
.brand,.filters,.toggle,.stat strong{display:flex;align-items:center;gap:12px}
.brand{font-weight:750;color:#493685;font-size:17px}
.brand span{color:var(--muted);font-size:14px;font-weight:450;border-left:1px solid #d5d4e5;padding-left:13px}
h1{font-size:clamp(28px,4vw,40px);margin:24px 0 0;letter-spacing:-.04em}
h2{font-size:21px;margin:0;letter-spacing:-.025em}
p{margin:5px 0 16px;color:var(--muted);font-size:14px}
section,.stats{background:white;border:1px solid var(--line);border-radius:18px;margin-top:22px;overflow:hidden;box-shadow:0 3px 8px #2c224008}
section{padding:24px 28px 14px}
.stats{display:grid;grid-template-columns:repeat(4,1fr)}
.stat{padding:21px 24px;color:var(--muted);font-size:14px}
.stat strong{font-size:32px;color:#26233c;line-height:1.3;margin:7px 0;letter-spacing:-.03em;gap:8px}
.stat strong small{font-size:14px;letter-spacing:0;font-weight:450}
.stat:first-child{background:linear-gradient(125deg,#5430b0,#7855da);color:#eae5ff}
.stat:first-child strong{color:white}
.stat strong b{background:#ffffff26;border:1px solid #ffffff50;display:grid;place-items:center;width:34px;height:34px;border-radius:10px;font-size:20px}
.stat:nth-child(n+3){border-left:1px solid var(--line)}
table{border-collapse:collapse;width:100%;text-align:right;font-size:14px}
td,th{padding:11px 8px;border-top:1px solid var(--line);width:12%}
th:first-child{text-align:left;width:auto;padding-left:0;overflow-wrap:anywhere;font-weight:550}
th:last-child,td:last-child{padding-right:0}
thead th{font-weight:550;color:var(--muted);font-size:13px}
.plot{width:37%}.plot div{position:relative;background:#f0edfc;border-radius:8px;height:8px}
.plot i{display:block;background:#7a58d9;height:100%;border-radius:8px}
.plot em{position:absolute;background:#292445;width:2px;height:14px;top:-3px}
.up,.down,.stable,.new{padding:3px 8px;font-size:13px;font-weight:600;display:inline-block;border-radius:7px}
.up{color:#954a24;background:#fff0df}.down{color:#08634b;background:#e1f7f0}
.stable,small{color:var(--muted)}.new{background:#efeaff;color:#563aa3}
small{font-weight:400;font-size:13px}
.filters{flex-wrap:wrap;align-items:end;gap:16px;margin-top:16px}
label,button{font-size:13px;font-weight:550}
label:first-child{flex:1;min-width:200px}
input[type=search],select,button{font:inherit;background:white;border-radius:9px;color:inherit;padding:0 12px;border:1px solid #d8d6e5;display:block;margin-top:5px;width:100%;height:40px}
input[type=checkbox]{accent-color:var(--accent);height:16px;width:16px}
button{color:#5432b0;background:#f1edfc;border:1px solid transparent;width:auto;cursor:pointer;font-size:14px}
.toggle{height:40px;gap:6px;cursor:pointer}
button:hover{background:#e8e1fe}
:focus-visible{outline:3px solid #8a66e4;outline-offset:2px}
summary{cursor:pointer;color:#5432b0}details[open] summary{margin-bottom:10px}
details div{font-weight:500;color:var(--muted);font-size:13px}
details ul{margin:4px 0;padding:0;list-style:none}
details li{display:flex;flex-wrap:wrap;justify-content:space-between;font-size:13px;gap:4px 14px;padding:5px 0;border-bottom:1px solid var(--line);font-weight:400}
details span,.effort td{white-space:nowrap}details code{min-width:0}#files td{vertical-align:top}
#results{margin:16px 0;color:#563aa3}
tbody tr:hover{background:#faf9ff}
@media(max-width:850px){.stats{grid-template-columns:repeat(2,1fr)}.stat:nth-child(n+3){border-top:1px solid var(--line)}.stat:nth-child(3){border-left:none}.plot{width:22%}}
@media(max-width:620px){main{padding:18px 12px}.stat{padding:16px 10px;font-size:13px}.stat strong{font-size:25px;gap:4px}.stat strong b{width:26px;height:26px;font-size:17px}.stat strong small{font-size:12px}section{padding:18px 12px 10px}td,th{padding:10px 4px;font-size:13px}.plot{display:none}.filters{gap:9px}.filters label:not(.toggle){width:100%}.new,.up,.down,.stable{padding:2px 4px;font-size:12px}small{display:block;overflow-wrap:anywhere}.brand{gap:8px}.brand span{font-size:12px}}
`;

function page(before, now) {
  const absent = [...before.files.keys()].filter((path) => !now.files.has(path));
  const removed = absent.reduce((sum, path) => sum + before.files.get(path), 0);
  return `<!doctype html>
<html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta http-equiv="Content-Security-Policy" content="default-src 'none'; script-src 'unsafe-inline'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'">
<title>Relais · PHP code quality</title><style>${css}</style></head>
<body><main>
<header><div class="brand">
<svg width="32" height="32" viewBox="0 0 32 32" aria-hidden="true"><rect width="32" height="32" rx="9" fill="#6845ce"/><path d="M8 11h15l-4-4M24 21H9l4 4" fill="none" stroke="white" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/></svg>
Relais <span>PHPCodeArcheology report</span></div>
<h1>PHP code quality</h1>
<p>Baseline and current analysis · ${before.files.size} files at baseline, ${now.files.size} in the current report</p></header>
<div class="stats">${indicators(before, now)}</div>
${documentationSummary(before.docs, now.docs)}
<section><h2>Findings by category</h2>
<p>Each distinct finding counts once. The purple bar shows the current count and the vertical marker shows the baseline.</p>
<table><thead><tr><th>Category</th><th class="plot" aria-hidden="true"></th><th>Baseline</th><th>Current</th><th>Change</th></tr></thead><tbody>${familyRows(before, now)}</tbody></table>
</section>
${effortSummary(before.effort, now.effort)}
<section><h2>Reading the results</h2>
<p>Scores come from the original reports. Only identical entries across all fields are grouped together. A finding reported at file, class and method level counts three times.</p>
<p>Effort, cohesion and maintainability use thresholds relative to the codebase. A method can cross a threshold without changing. Treat findings as prompts for a code review.</p>
<p>Warning-level findings account for ${now.warnings} of ${now.distinct} distinct findings in this report and ${before.warnings} of ${before.distinct} at baseline.</p>
</section>
<section><h2>Current files</h2>
<p>Files are ranked by the number of distinct findings across files, classes and methods. The comparison uses file paths. Filters affect only this table.</p>
${absent.length ? `<p>Removed or renamed files (${absent.length}) accounted for ${removed} baseline findings.</p>` : ''}
${before.unassigned || now.unassigned ? `<p>Totals include findings without an identified file (${before.unassigned} at baseline and ${now.unassigned} now).</p>` : ''}
${ranking(before, now)}</section>
</main><script>(${filterFiles.toString()})();</script></body></html>`;
}

async function main(args) {
  const [beforeFile, currentFile, out] = args;
  if (
    args.length !== 3 ||
    extname(out).toLowerCase() !== '.html' ||
    [beforeFile, currentFile].some((file) => resolve(out) === resolve(file))
  ) {
    throw new Error('Usage: node tools/review.mjs <before.json> <report.json> <output.html>');
  }
  const [before, now] = await Promise.all([loadReport(beforeFile), loadReport(currentFile)]);
  await writeFile(out, page(before, now), 'utf8');
  console.log(
    `Distinct findings ${before.distinct} → ${now.distinct}. Unassigned findings in the current report ${now.unassigned}.`,
  );
}
main(process.argv.slice(2)).catch((error) => {
  console.error(error.message);
  process.exitCode = 1;
});
