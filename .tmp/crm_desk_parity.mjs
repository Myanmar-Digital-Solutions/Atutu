/**
 * Layout parity check: does the CRM desk emit the same shell, classes, routes and
 * view targets as the Books desk, with nothing left over from the old hero layout?
 */
import { readFileSync, writeFileSync } from 'node:fs';

const root = 'C:/xampp/htdocs/Atutu/';
const app = readFileSync(root + 'public/web/app.js', 'utf8');
const css = readFileSync(root + 'public/web/styles.css', 'utf8');
const routes = readFileSync(root + '.tmp/books_routes.txt', 'utf8').split(/\r?\n/).filter(Boolean);

function body(name) {
    const at = app.indexOf(`async function ${name}(view) {`);
    if (at < 0) throw new Error(`${name} not found`);
    let depth = 0;
    for (let i = app.indexOf('{', at); i < app.length; i += 1) {
        if (app[i] === '{') depth += 1;
        else if (app[i] === '}') {
            depth -= 1;
            if (depth === 0) return app.slice(at, i + 1);
        }
    }
    throw new Error(`${name} body not closed`);
}

function classes(slice) {
    const found = new Set();
    for (const m of slice.matchAll(/class:\s*'([^']+)'/g)) m[1].split(/\s+/).forEach((c) => c && found.add(c));
    for (const m of slice.matchAll(/class=(["'])([^"']+)\1/g)) m[2].split(/\s+/).forEach((c) => c && found.add(c));
    for (const m of slice.matchAll(/classList\.(?:add|remove|toggle)\('([^']+)'/g)) found.add(m[1]);
    for (const m of slice.matchAll(/class:\s*`([^`]+)`/g)) m[1].replace(/\$\{[^}]*\}/g, '').split(/\s+/).forEach((c) => c && found.add(c));
    return found;
}

const books = body('buildSuiteBooks');
const crm = body('buildSuiteCrm');
const booksClasses = classes(books);
const crmClasses = classes(crm);
const known = new Set([...css.matchAll(/\.([a-zA-Z][\w-]*)/g)].map((m) => m[1]));

const report = { shell: {}, unstyled: [], onlyInBooks: [], api: [], views: [], leftovers: [] };

// 1. The shared desk primitives both desks must call.
for (const piece of ['deskMenu', 'deskButton', 'deskOverflow', 'deskFilterBar', 'deskSearchInput',
    'deskSegmented', 'deskDateStep', 'deskPeriod', 'deskPeriodLabel', 'deskCaption', 'deskTable',
    'deskCell', 'deskMoney', 'deskActions', 'suiteTabs', 'DESK_RAIL_KEY',
    'suite-desk-head', 'suite-desk-tabs', 'suite-desk-body', 'suite-desk-main']) {
    report.shell[piece] = { books: books.includes(piece), crm: crm.includes(piece) };
}

// 2. Classes Books uses that CRM never emits (a layout gap, not a data gap).
for (const name of [...booksClasses].sort()) {
    if (!crmClasses.has(name)) report.onlyInBooks.push(name);
}

// 3. Every CRM class must have a rule.
for (const name of [...crmClasses].sort()) {
    if (!known.has(name)) report.unstyled.push(name);
}

// 4. CRM api paths must exist in the route table.
const routePaths = new Set(routes.map((line) => line.split(/\s+/).slice(1).join(' ').trim().replace(/\{[^}]*\}/g, '{id}')));
// A client call `/suite/crm/leads` lands on the `api/v1/suite/crm/leads` route.
const norm = (path) => ('api/v1' + path).replace(/\{[^}]*\}/g, '{id}');
const apiCalls = new Set();
for (const m of crm.matchAll(/suiteApi\(\s*[`'"]([^`'"]+)[`'"]/g)) apiCalls.add(m[1].replace(/\$\{[^}]*\}/g, '{id}'));
for (const m of crm.matchAll(/api\(\s*[`'"]([^`'"]+)[`'"]/g)) apiCalls.add(m[1].replace(/\$\{[^}]*\}/g, '{id}'));
const normalized = routePaths;
for (const path of [...apiCalls].sort()) {
    const hit = normalized.has(norm(path));
    report.api.push({ path, hit });
}

// 5. Views CRM navigates to must be dispatched by renderMini.
const viewNames = new Set();
for (const m of crm.matchAll(/name:\s*'(suite-[a-z-]+)'/g)) viewNames.add(m[1]);
for (const name of [...viewNames].sort()) {
    report.views.push({ name, hit: new RegExp(`case '${name}'`).test(app) });
}

// 6. Nothing of the retired hero/stat layout may remain in the CRM desk.
// `mini-wrap` is allowed only inside the load-failure branch, as in Books.
for (const stale of ['svcCard', 'miniSection', 'suiteHero', 'svc-hero', 'heroCard', 'statStrip', 'svcStats', 'mini-hero']) {
    if (crm.includes(stale)) report.leftovers.push(stale);
}
const deskRoot = /const root = h\('div', \{ class: `suite-desk/.test(crm);
const heroWrapRoot = /const root = h\('div', \{ class: 'mini-wrap' \}\)/.test(crm);
report.leftovers.push(`root is desk: ${deskRoot}`, `root is old wrap: ${heroWrapRoot}`);

writeFileSync(root + '.tmp/crm_desk_parity.json', JSON.stringify(report, null, 2));

const mismatch = Object.entries(report.shell).filter(([, v]) => v.books !== v.crm);
const unused = Object.entries(report.shell).filter(([, v]) => !v.books && !v.crm).map(([k]) => k);
console.log(`shell: ${Object.keys(report.shell).length} primitives, ${mismatch.length} used by only one desk`);
for (const [piece, v] of mismatch) console.log(`  ISSUE ${piece} books=${v.books} crm=${v.crm}`);
if (unused.length) console.log(`  (not found in either body, likely a helper-name mismatch: ${unused.join(', ')})`);
console.log(`classes: books=${booksClasses.size} crm=${crmClasses.size}`);
console.log(`  crm unstyled: ${report.unstyled.length ? report.unstyled.join(', ') : 'none'}`);
console.log(`  only in books (check if layout-relevant): ${report.onlyInBooks.join(', ') || 'none'}`);
console.log(`api: ${report.api.length} distinct, ${report.api.filter((a) => !a.hit).length} unresolved`);
for (const a of report.api.filter((x) => !x.hit)) console.log(`  MISS ${a.path}`);
console.log(`views: ${report.views.length}, ${report.views.filter((v) => !v.hit).length} undispatched`);
for (const v of report.views.filter((x) => !x.hit)) console.log(`  MISS ${v.name}`);
console.log(`leftovers of the old layout: ${report.leftovers.filter((x) => !x.startsWith('root')).join(', ') || 'none'}`);
console.log(`root: ${report.leftovers.filter((x) => x.startsWith('root')).join(' | ')}`);
