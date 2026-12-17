const fs = require('fs');

const routes = JSON.parse(fs.readFileSync('C:/xampp/htdocs/Atutu/.tmp/routes.json', 'utf8'));
const js = fs.readFileSync('C:/xampp/htdocs/Atutu/public/web/app.js', 'utf8');

// Registered API routes: uri like "api/mini-apps" or "api/v1/mini-apps", method "GET|POST".
const table = new Map(); // 'GET api/mini-apps' -> true
for (const r of routes) {
    if (!r.uri) continue;
    if (!/^api\//.test(r.uri)) continue;
    for (const m of (r.method || '').split('|')) {
        if (m === 'HEAD' || m === 'OPTIONS') continue;
        table.set(m + ' ' + r.uri, true);
    }
}

// Client call sites: api('/x', {method}), cachedApi('/x'), `${API_BASE}/x`
const calls = [];
const reCall = /(?:^|[^A-Za-z0-9_$.])(?:api|cachedApi|rawApi)\s*\(\s*(`[^`]*`|'[^']*'|"[^"]*")/g;
let m;
while ((m = reCall.exec(js))) {
    calls.push({ raw: m[1], pos: m.index, kind: m[0].trim().split(/\s*\(/)[0] });
}
const reFetch = /API_BASE\}?\s*(?:\+\s*)?(`[^`]*`|'[^']*'|"[^"]*")/g;
while ((m = reFetch.exec(js))) {
    calls.push({ raw: m[1], pos: m.index, kind: 'fetch' });
}
// template starting with ${API_BASE} inside a full template literal
const reTpl = /`(\$\{API_BASE\}[^`]*)`/g;
while ((m = reTpl.exec(js))) {
    calls.push({ raw: m[1], pos: m.index, kind: 'fetch' });
}

function normalize(lit) {
    let s = lit.replace(/^[`'"]|[`'"]$/g, '');
    if (!s.startsWith('/')) return null;
    // ${expr} -> {param}
    s = s.replace(/\$\{[^}]*\}/g, '{param}');
    s = s.split('#')[0];
    s = s.split('?')[0];
    s = s.replace(/\/+$/, '');
    if (s === '' || s === '/') return null;
    return s;
}

// method detection: look ahead ~400 chars for method: 'POST' etc.
function methodNear(from) {
    const win = js.slice(from, from + 400);
    const mm = win.match(/method:\s*['"`]([A-Za-z]+)['"`]/);
    if (mm) return mm[1].toUpperCase();
    return 'GET';
}

function matches(uriNoPrefix, method) {
    const candidates = ['api' + uriNoPrefix, 'api/v1' + uriNoPrefix];
    for (const c of candidates) {
        if (table.has(method + ' ' + c)) return true;
        // route params: {param} in client <-> any {x} in route
        for (const [key] of table) {
            const [km, kUri] = key.split(' ');
            if (km !== method) continue;
            if (kUri !== c && !kUri.startsWith('api/') && !kUri.startsWith('api/v1/')) continue;
            const base = kUri.startsWith('api/v1') ? 'api/v1' : 'api';
            const shape = c.slice(base.length);
            const rShape = kUri.slice(base.length);
            if (rShape === shape) return true;
            const rp = rShape.split('/').filter(Boolean);
            const sp = shape.split('/').filter(Boolean);
            if (rp.length !== sp.length) continue;
            let ok = true;
            for (let i = 0; i < rp.length; i++) {
                const isVar = /^\{.*\}$/.test(rp[i]) || /^\{.*\}$/.test(sp[i]);
                if (!isVar && rp[i] !== sp[i]) { ok = false; break; }
            }
            if (ok) return true;
        }
    }
    return false;
}

const missing = [];
const seen = new Set();
for (const c of calls) {
    const n = normalize(c.raw);
    if (!n) continue;
    const methods = methodNear(Math.max(0, c.pos - 120));
    const key = methods.join('|') + ' ' + n;
    if (seen.has(key)) continue;
    seen.add(key);
    if (!methods.every((method) => matches(n, method))) missing.push({ key, kind: c.kind, line: js.slice(0, c.pos).split('\n').length });
}

console.log('client call sites parsed:', calls.length, 'unique:', seen.size);
console.log('registered api route/method pairs:', table.size);
console.log('--- unmatched ---');
for (const x of missing.sort((a, b) => a.line - b.line)) {
    console.log(`line ${x.line}\t${x.key}\t(${x.kind})`);
}
console.log('total unmatched:', missing.length);
