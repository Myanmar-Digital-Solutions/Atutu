/**
 * Structural parity check for the Books client slice: every API path the screens call
 * must exist in the route table, every class they emit must have a rule in styles.css,
 * and every view they navigate to must be dispatched by renderMini().
 */
import { readFileSync, writeFileSync } from 'node:fs';

const root = 'C:/xampp/htdocs/Atutu/';
const app = readFileSync(root + 'public/web/app.js', 'utf8');
const css = readFileSync(root + 'public/web/styles.css', 'utf8');
const routes = readFileSync(root + '.tmp/books_routes.txt', 'utf8').split(/\r?\n/).filter(Boolean);

const start = app.indexOf('const BOOKS_GRID_LIMIT');
const end = app.indexOf('Music artists, previews, tips and the artist studio');
if (start < 0 || end < 0 || end < start) {
    throw new Error(`Books slice not located (start ${start}, end ${end})`);
}
const slice = app.slice(start, end);

const report = { views: [], api: [], classes: [], missing: [] };

// 1. API paths
const apiCalls = new Set();
for (const match of slice.matchAll(/api\(\s*[`'"]([^`'"]+)[`'"]/g)) {
    apiCalls.add(match[1].replace(/\$\{[^}]*\}/g, '{id}'));
}
const routePaths = new Set(routes.map((line) => line.split(/\s+/).slice(1).join(' ').trim()));
for (const path of [...apiCalls].sort()) {
    const needle = '/api/' + path.replace(/^\//, '');
    const hit = [...routePaths].some((route) => route.replace(/\{[^}]*\}/g, '{id}') === needle.replace(/\{[^}]*\}/g, '{id}'));
    report.api.push({ path, hit });
    if (!hit) report.missing.push(`route ${needle}`);
}

// 2. Classes
const classes = new Set();
for (const match of slice.matchAll(/class:\s*'([^']+)'/g)) {
    for (const name of match[1].split(/\s+/)) if (name) classes.add(name);
}
for (const match of slice.matchAll(/classList\.(?:add|remove|toggle)\('([^']+)'/g)) {
    classes.add(match[1]);
}
for (const match of slice.matchAll(/class=(["'])([^"']+)\1/g)) {
    for (const name of match[2].split(/\s+/)) if (name) classes.add(name);
}
const known = new Set([...css.matchAll(/\.([a-zA-Z][\w-]*)/g)].map((m) => m[1]));
for (const name of [...classes].sort()) {
    const hit = known.has(name);
    report.classes.push({ name, hit });
    if (!hit) report.missing.push(`css .${name}`);
}

// 3. Views
const viewNames = new Set();
for (const match of slice.matchAll(/name:\s*'(book[a-z-]*)'/g)) viewNames.add(match[1]);
for (const name of [...viewNames].sort()) {
    const hit = new RegExp(`case '${name}'`).test(app);
    report.views.push({ name, hit });
    if (!hit) report.missing.push(`view ${name}`);
}

writeFileSync(root + '.tmp/books_client_check.json', JSON.stringify(report, null, 2));
console.log(`views: ${report.views.map((v) => `${v.name}=${v.hit ? 'ok' : 'MISSING'}`).join(', ')}`);
console.log(`api: ${report.api.length} distinct, ${report.api.filter((a) => !a.hit).length} unresolved`);
for (const a of report.api) console.log(`  ${a.hit ? 'ok  ' : 'MISS'} ${a.path}`);
console.log(`classes: ${report.classes.length} distinct, ${report.classes.filter((c) => !c.hit).length} unstyled`);
for (const c of report.classes.filter((x) => !x.hit)) console.log(`  MISS .${c.name}`);
console.log(report.missing.length ? `\n${report.missing.length} problems` : '\nno problems');
