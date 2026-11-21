<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>Your account</title>
    <style>
        :root {
            --ink: #14201d;
            --muted: #5d6b66;
            --line: #e2e8e5;
            --bg: #f6f8f7;
            --card: #ffffff;
            --brand: #12766a;
            --warn: #b4472c;
            --good: #1c7a44;
        }

        @media (prefers-color-scheme: dark) {
            :root {
                --ink: #e8efec;
                --muted: #97a5a0;
                --line: #26332f;
                --bg: #101715;
                --card: #161f1c;
                --brand: #6fd2c1;
                --warn: #ff9a7b;
                --good: #7fdcae;
            }
        }

        * { box-sizing: border-box; }

        [hidden] { display: none !important; }

        body {
            margin: 0;
            background: var(--bg);
            color: var(--ink);
            font: 15px/1.5 -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
            -webkit-text-size-adjust: 100%;
        }

        .wrap { max-width: 880px; margin: 0 auto; padding: 20px 16px 48px; }

        .head { display: flex; flex-wrap: wrap; gap: 8px 16px; align-items: baseline; justify-content: space-between; }

        .head h1 { font-size: 20px; margin: 0; letter-spacing: -.01em; }
        .head .sub { margin: 2px 0 0; color: var(--muted); font-size: 13.5px; }

        .card {
            background: var(--card);
            border: 1px solid var(--line);
            border-radius: 14px;
            padding: 16px;
            margin-top: 16px;
        }

        .balance { display: flex; flex-wrap: wrap; gap: 6px 20px; align-items: center; justify-content: space-between; }
        .balance .label { color: var(--muted); font-size: 13px; }
        .balance .value { font-size: 28px; font-weight: 650; letter-spacing: -.02em; }
        .balance .value.owed { color: var(--warn); }
        .balance .value.clear { color: var(--good); }
        .balance .side { color: var(--muted); font-size: 13px; text-align: right; }

        .tabs { display: flex; gap: 8px; margin-top: 18px; flex-wrap: wrap; }

        .tabs button {
            font: inherit;
            padding: 7px 14px;
            border-radius: 999px;
            border: 1px solid var(--line);
            background: var(--card);
            color: var(--muted);
            cursor: pointer;
        }

        .tabs button.on { background: var(--brand); border-color: var(--brand); color: #fff; }

        @media (prefers-color-scheme: dark) {
            .tabs button.on { color: #06201c; }
        }

        table { width: 100%; border-collapse: collapse; }

        th, td { padding: 9px 8px; border-bottom: 1px solid var(--line); text-align: left; vertical-align: top; font-size: 14px; }
        th { color: var(--muted); font-weight: 600; font-size: 12.5px; text-transform: uppercase; letter-spacing: .04em; }
        td.num, th.num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
        tr:last-child td { border-bottom: 0; }

        .doc { font-weight: 600; }
        .kind { color: var(--muted); font-weight: 400; font-size: 12.5px; }
        .state { font-size: 12px; padding: 2px 8px; border-radius: 999px; border: 1px solid var(--line); white-space: nowrap; }
        .state.open { color: var(--warn); border-color: currentColor; }
        .state.paid { color: var(--good); border-color: currentColor; }
        .state.void { color: var(--muted); }

        .state-strip { display: flex; gap: 14px; flex-wrap: wrap; color: var(--muted); font-size: 13px; }
        .state-strip strong { color: var(--ink); font-variant-numeric: tabular-nums; }

        .note { color: var(--muted); font-size: 13px; margin: 14px 0 0; }
        .big-note { text-align: center; color: var(--muted); padding: 40px 12px; }
        .big-note h2 { color: var(--ink); font-size: 17px; margin: 0 0 6px; }

        footer { margin-top: 26px; color: var(--muted); font-size: 12.5px; }
        footer a { color: var(--brand); }

        @media print {
            body { background: #fff; }
            .tabs, footer .keep { display: none; }
            .card { border-color: #ccc; break-inside: avoid; }
        }

        @media (max-width: 620px) {
            th.hide, td.hide { display: none; }
            .balance .side { text-align: left; }
        }
    </style>
</head>
<body>
<main class="wrap">
    <header class="head">
        <div>
            <h1 id="merchant">Your account</h1>
            <p class="sub" id="who">Reading your account…</p>
        </div>
        <div class="tabs" id="tabs" hidden>
            <button type="button" data-tab="documents" id="tab-documents">Documents</button>
            <button type="button" data-tab="statement" id="tab-statement" hidden>Statement</button>
            <button type="button" id="print" hidden>Print</button>
        </div>
    </header>

    <section class="card balance" id="balance" hidden>
        <div>
            <div class="label">Outstanding on this account</div>
            <div class="value" id="balance-value">—</div>
        </div>
        <div class="side" id="balance-side"></div>
    </section>

    <section class="card" id="documents" hidden></section>
    <section class="card" id="statement" hidden></section>

    <div class="big-note" id="state">
        <h2>One moment</h2>
        <p id="state-body">This page reads the account straight from the business that sent you the link.</p>
    </div>

    <footer id="foot" hidden></footer>
</main>

<script>
    (function () {
        const API = @json($apiBase);
        const SYMBOLS = @json($symbols);

        const node = (id) => document.getElementById(id);
        const put = (element, value) => { element.textContent = value == null || value === '' ? '' : String(value); };

        function money(value, code) {
            const amount = new Intl.NumberFormat('en-US').format(Number(value) || 0);
            const upper = String(code || 'MMK').toUpperCase();

            return SYMBOLS[upper] ? `${SYMBOLS[upper]} ${amount}` : `${amount} ${upper}`;
        }

        function day(value) {
            if (!value) return '—';
            const date = new Date(String(value).length === 10 ? `${value}T00:00:00` : value);

            return Number.isNaN(date.getTime())
                ? String(value)
                : date.toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' });
        }

        function clear() {
            node('state').hidden = false;
            ['balance', 'documents', 'statement', 'tabs'].forEach((id) => { node(id).hidden = true; });
        }

        function note(title, body) {
            put(node('state').querySelector('h2'), title);
            put(node('state').querySelector('p'), body);
            node('state').hidden = false;
        }

        function row(cells) {
            const tr = document.createElement('tr');

            cells.forEach((cell) => {
                const td = document.createElement(cell.tag || 'td');
                if (cell.cls) td.className = cell.cls;
                td.textContent = cell.text == null ? '' : String(cell.text);
                if (cell.append) cell.append.flat(Infinity).forEach((child) => td.append(child));
                tr.append(td);
            });

            return tr;
        }

        function table(head) {
            const el = document.createElement('table');
            const thead = document.createElement('thead');
            const tr = document.createElement('tr');

            head.forEach((column) => {
                const th = document.createElement('th');
                if (column.num) th.className = 'num';
                if (column.hide) th.className = `${th.className} hide`.trim();
                th.textContent = column.text;
                tr.append(th);
            });

            thead.append(tr);
            el.append(thead, document.createElement('tbody'));
            return el;
        }

        function statePill(document_) {
            const span = document.createElement('span');
            const status = String(document_.status || '');
            const cls = status === 'paid' ? 'paid' : (['void', 'cancelled'].includes(status) ? 'void' : 'open');

            span.className = `state ${cls}`;
            span.textContent = document_.is_overdue
                ? 'Overdue'
                : status.replace(/_/g, ' ').replace(/^./, (first) => first.toUpperCase());
            return span;
        }

        function renderDocuments(list, currency) {
            const box = node('documents');

            box.replaceChildren();

            if (!list.length) {
                return;
            }

            const el = table([
                { text: 'Document' },
                { text: 'Issued' },
                { text: 'Due', hide: true },
                { text: 'Total', num: true },
                { text: 'Paid', num: true, hide: true },
                { text: 'Balance', num: true },
                { text: '' },
            ]);

            const isOffer = (item) => item.kind === 'estimate';

            list.forEach((item) => {
                el.tBodies[0].append(row([
                    { cls: 'doc', append: [(() => {
                        const strong = document.createElement('span');
                        strong.textContent = item.number;
                        const kind = document.createElement('span');
                        kind.className = 'kind';
                        kind.textContent = ` · ${(item.kind || '').replace(/_/g, ' ')}`;
                        return [strong, kind];
                    })()] },
                    { text: day(item.issue_date) },
                    { text: day(item.due_date), cls: 'hide' },
                    { cls: 'num', text: money(item.grand_total, currency) },
                    { cls: 'num hide', text: money(item.amount_paid, currency) },
                    { cls: 'num', text: isOffer(item) ? '—' : money(item.balance, currency) },
                    { append: [statePill(item)] },
                ]));
            });

            box.append(el);
            box.hidden = false;
        }

        function renderStatement(statement, currency) {
            const box = node('statement');

            box.replaceChildren();

            const strip = document.createElement('div');

            strip.className = 'state-strip';
            [['From', day(statement.from)], ['To', day(statement.to)], ['Opening', money(statement.opening, currency)], ['Closing', money(statement.closing, currency)]]
                .forEach(([label, value]) => {
                    const span = document.createElement('span');
                    const strong = document.createElement('strong');

                    strong.textContent = value;
                    span.append(`${label} `, strong);
                    strip.append(span);
                });

            const el = table([
                { text: 'Date' },
                { text: 'Reference' },
                { text: 'Charged', num: true },
                { text: 'Paid', num: true },
                { text: 'Balance', num: true },
            ]);

            (statement.rows || []).forEach((item) => {
                el.tBodies[0].append(row([
                    { text: day(item.on) },
                    { text: `${item.number} · ${(item.kind || '').replace(/_/g, ' ')}` },
                    { cls: 'num', text: item.charge ? money(item.charge, currency) : '—' },
                    { cls: 'num', text: item.paid ? money(item.paid, currency) : '—' },
                    { cls: 'num', text: money(item.balance, currency) },
                ]));
            });

            box.append(strip, el);
            box.hidden = false;
        }

        function show(tab) {
            node('documents').hidden = tab !== 'documents' || !hasDocuments;
            node('statement').hidden = tab !== 'statement' || !hasStatement;
            node('tab-documents').classList.toggle('on', tab === 'documents');
            node('tab-statement').classList.toggle('on', tab === 'statement');
        }

        let hasDocuments = false;
        let hasStatement = false;

        function render(home) {
            const currency = home.currency || 'MMK';
            const documents = home.documents || [];
            const statement = home.statement || null;
            const overdue = documents.filter((item) => item.is_overdue).length;

            put(node('merchant'), home.workspace?.name || 'Your account');
            put(node('who'), [home.contact?.name, home.contact?.company].filter(Boolean).join(' · ') || 'Your account with us');
            document.title = `Your account · ${home.workspace?.name || ''}`.trim();

            const balance = Number(home.balance) || 0;

            put(node('balance-value'), money(balance, currency));
            node('balance-value').className = `value ${balance > 0 ? 'owed' : 'clear'}`;
            put(node('balance-side'), balance > 0
                ? `${overdue ? `${overdue} of ${documents.length} document(s) past due` : `${documents.length} document(s) on the account`}`
                : 'Nothing is owed right now.');
            node('balance').hidden = false;

            hasDocuments = documents.length > 0;
            hasStatement = Boolean(statement);

            if (hasDocuments) renderDocuments(documents, currency);
            if (hasStatement) renderStatement(statement, currency);

            node('state').hidden = hasDocuments || hasStatement;

            if (!hasDocuments && !hasStatement) {
                note('Nothing on this account yet', 'The business has not invoiced this account, so there is nothing to show.');
            }

            node('tab-statement').hidden = !hasStatement || !hasDocuments;
            node('print').hidden = !(hasDocuments || hasStatement);
            node('tabs').hidden = !(hasDocuments || hasStatement);
            show(hasDocuments ? 'documents' : 'statement');

            const foot = node('foot');
            const scopes = (home.link?.scopes || []).join(' and ');
            const parts = [
                `A read-only view of ${scopes || 'your account'} with ${home.workspace?.name || 'the business'}.`,
            ];

            if (home.link?.label) parts.push(`This link is labelled “${home.link.label}”.`);
            if (home.link?.expires_at) parts.push(`It stops working on ${day(home.link.expires_at)}.`);
            parts.push('It shows only this account. Nobody else can be reached from it, and it does not ask you to sign in.');

            foot.replaceChildren();
            parts.forEach((text, index) => {
                const p = document.createElement('p');

                p.className = index === parts.length - 1 ? 'note' : '';
                p.textContent = text;
                foot.append(p);
            });
            foot.hidden = false;
        }

        async function load() {
            const key = (new URLSearchParams(window.location.search).get('key') || '').trim();

            if (!key) {
                note('This address is not a portal link', 'Open the link the business sent you, rather than this page on its own.');
                return;
            }

            try {
                const response = await fetch(`${API}?key=${encodeURIComponent(key)}`, { headers: { Accept: 'application/json' } });

                if (response.status === 404) {
                    note('This link is closed', 'It has expired, was withdrawn by the business, or was never one. Ask them for a fresh link.');
                    return;
                }

                if (!response.ok) {
                    note('The account could not be read', 'Try again in a moment, or ask the business to send the link again.');
                    return;
                }

                const body = await response.json();

                render(body && body.data ? body.data : body);
            } catch {
                note('The business could not be reached', 'Check your connection and open the link again.');
            }
        }

        node('tab-documents').onclick = () => show('documents');
        node('tab-statement').onclick = () => show('statement');
        node('print').onclick = () => {
            show('documents');
            if (hasStatement) {
                node('documents').hidden = false;
                node('statement').hidden = false;
            }
            window.print();
        };

        clear();
        load();
    })();
</script>
</body>
</html>
