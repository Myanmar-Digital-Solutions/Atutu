import assert from 'node:assert/strict';
import { readFile, writeFile } from 'node:fs/promises';

const fixture = JSON.parse(await readFile(new URL('../../storage/framework/testing/moments-web-fixture.json', import.meta.url)));
const output = new URL('../../storage/framework/testing/', import.meta.url);
const target = await fetch('http://127.0.0.1:9223/json/new?about:blank', { method: 'PUT' }).then((response) => response.json());
const socket = new WebSocket(target.webSocketDebuggerUrl);
await new Promise((resolve, reject) => { socket.onopen = resolve; socket.onerror = reject; });
let sequence = 0;
const pending = new Map();
socket.onmessage = ({ data }) => {
    const message = JSON.parse(data);
    if (!message.id) return;
    const request = pending.get(message.id);
    if (!request) return;
    pending.delete(message.id);
    clearTimeout(request.timer);
    if (message.error) request.reject(new Error(message.error.message));
    else request.resolve(message.result);
};
function send(method, params = {}) {
    return new Promise((resolve, reject) => {
        const id = ++sequence;
        const timer = setTimeout(() => { pending.delete(id); reject(new Error(`Timed out: ${method}`)); }, 45000);
        pending.set(id, { resolve, reject, timer });
        socket.send(JSON.stringify({ id, method, params }));
    });
}
async function evaluate(expression) {
    const result = await send('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true });
    if (result.exceptionDetails) throw new Error(result.exceptionDetails.exception?.description || result.exceptionDetails.text);
    return result.result.value;
}
async function check(name, source) {
    const result = await evaluate(`(async () => { ${source} return true; })()`);
    assert.equal(result, true, name);
    console.log(`PASS ${name}`);
}
async function screenshot(name) {
    const { data } = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: false });
    await writeFile(new URL(name, output), Buffer.from(data, 'base64'));
}

try {
    await send('Page.enable');
    await send('Runtime.enable');
    await send('Emulation.setDeviceMetricsOverride', { width: 1280, height: 900, deviceScaleFactor: 1, mobile: false });
    await send('Page.addScriptToEvaluateOnNewDocument', { source: `
        if (location.origin === 'http://127.0.0.1:8011') localStorage.setItem('atutu.token', ${JSON.stringify(fixture.users.owner.token)});
        window.confirm = () => true;
        window.testErrors = [];
        window.addEventListener('error', event => testErrors.push(event.message));
        window.addEventListener('unhandledrejection', event => testErrors.push(String(event.reason)));
        window.mt = {
            wait: async (test) => { for (let n = 0; n < 600; n++) { if (test()) return; await new Promise(r => setTimeout(r, 25)); } throw Error('UI condition timed out'); },
            click: (label, root = document) => { const button = [...root.querySelectorAll('button')].find(b => b.textContent.trim() === label); if (!button) throw Error('Missing button: ' + label); button.click(); },
            set: (input, value) => { input.value = value; input.dispatchEvent(new Event('input', { bubbles: true })); },
            select: (input, value) => { input.value = value; input.dispatchEvent(new Event('change', { bubbles: true })); },
            check: (condition, label) => { if (!condition) throw Error(label); },
            body: () => document.querySelector('#miniapps-body'),
            form: () => document.querySelector('.moment-compose-form'),
            api: async (path, options = {}) => { const response = await fetch('/api' + path, { ...options, headers: { Accept: 'application/json', Authorization: 'Bearer ' + localStorage.getItem('atutu.token'), ...options.headers } }); if (!response.ok) throw Error('API ' + response.status + ': ' + await response.text()); return response.status === 204 ? null : response.json(); },
            home: async () => { document.querySelector('#moments-entry').click(); await mt.wait(() => document.querySelector('.moments-toolbar')); },
        };
    ` });
    await send('Page.navigate', { url: fixture.browser.url });
    await check('Feed, authenticated image and lightbox', `
        await mt.wait(() => document.querySelector('#main-view') && !document.querySelector('#main-view').hidden);
        await mt.home();
        await mt.wait(() => document.querySelector('.moment-photo')?.naturalWidth > 0);
        mt.check(document.querySelectorAll('.moment-card').length === 20, 'Expected first page of 20');
        mt.check(!mt.body().innerText.includes('null'), 'Rendered null placeholder');
        document.querySelector('.moment-photo').click();
        await mt.wait(() => document.querySelector('.moment-lightbox-img')?.naturalWidth > 0);
        mt.check(document.querySelector('.moment-lightbox').getAttribute('aria-modal') === 'true', 'Missing accessible modal');
        document.querySelector('.moment-lightbox-close').dispatchEvent(new KeyboardEvent('keydown',{key:'Escape',bubbles:true}));
        mt.check(!document.querySelector('.moment-lightbox') && !document.querySelector('#miniapps-pane').hidden, 'Escape closed Moments instead of the lightbox');
    `);
    await screenshot('moments-desktop.png');
    await check('Feed and pinned profile pagination', `
        mt.click('Load more', mt.body());
        await mt.wait(() => document.querySelectorAll('.moment-card').length > 20);
        let cards = [...document.querySelectorAll('.moment-card')];
        mt.check(cards.length === new Set(cards.map(c => c.dataset.momentId)).size, 'Duplicate feed post');
        mt.click('My moments'); await mt.wait(() => document.querySelector('.moment-wall-head'));
        mt.check(document.querySelector('.moment-card').dataset.momentId === '${fixture.moments.oldest_pinned_id}', 'Missing top pin');
        mt.click('Load more', mt.body()); await mt.wait(() => document.querySelectorAll('.moment-card').length > 20);
        cards = [...document.querySelectorAll('.moment-card')];
        mt.check(cards.length === 28 && new Set(cards.map(c => c.dataset.momentId)).size === 28, 'Profile skips or repeats posts');
    `);
    await check('Empty validation, audience eligibility and complete draft restoration', `
        mt.click('New moment'); await mt.wait(() => mt.form());
        mt.click('Share moment', mt.form());
        mt.check(mt.form().querySelector('.form-error').textContent.includes('caption'), 'Empty post accepted');
        mt.set(mt.form().querySelector('textarea'), 'Draft privacy check');
        mt.select(mt.form().querySelector('select'), 'partial');
        mt.click('Share moment', mt.form());
        mt.check(mt.form().querySelector('.form-error').textContent.includes('Select'), 'Empty audience accepted');
        mt.form().querySelector('.moment-picker input[value="2"]').click();
        const reminders = mt.form().querySelectorAll('.moment-picker')[1];
        mt.check(reminders.querySelectorAll('input').length === 1 && reminders.querySelector('input').value === '2', 'Ineligible reminder exposed');
        reminders.querySelector('input').click();
        mt.set(mt.form().querySelector('input[type=text]'), 'Test location');
        mt.click('Save draft & close'); await mt.wait(() => document.querySelector('.moment-wall-head'));
        mt.click('New moment'); await mt.wait(() => mt.form());
        mt.check(mt.form().querySelector('textarea').value === 'Draft privacy check', 'Draft body lost');
        mt.check(mt.form().querySelector('select').value === 'partial', 'Draft privacy lost');
        mt.check(mt.form().querySelectorAll('.moment-picker input:checked').length === 2, 'Draft audience/reminder lost');
        mt.check(mt.form().querySelector('input[type=text]').value === 'Test location', 'Draft location lost');
    `);
    await screenshot('moments-composer.png');
    const png = await readFile(fixture.media.absolute_path);
    await evaluate(`window.testPng = ${JSON.stringify(png.toString('base64'))}; window.testCaption = 'Web Moments check ' + Date.now();`);
    await check('Upload validation and photo post with mentions', `
        const picker = mt.form().querySelector('input[type=file]');
        mt.upload = files => { const transfer = new DataTransfer(); files.forEach(file => transfer.items.add(file)); const input = mt.form().querySelector('input[type=file]'); input.files = transfer.files; input.dispatchEvent(new Event('change', { bubbles: true })); };
        mt.upload([new File(['bad'], 'bad.txt', { type: 'text/plain' })]);
        mt.check(!document.querySelector('.moment-thumb'), 'Unsupported upload accepted');
        mt.upload([new File([new Uint8Array(26*1024*1024)], 'large.png', { type: 'image/png' })]);
        mt.check(!document.querySelector('.moment-thumb'), 'Oversize upload accepted');
        const bytes = Uint8Array.from(atob(testPng), c => c.charCodeAt(0));
        mt.upload(Array.from({length:10}, (_, i) => new File([bytes], i+'.png', {type:'image/png'})));
        mt.check(document.querySelectorAll('.moment-thumb').length === 9, 'Photo limit not enforced');
        while(document.querySelectorAll('.moment-thumb').length > 1) document.querySelector('.moment-thumb-remove').click();
        mt.upload([new File(['bad'], 'mix.webm', {type:'video/webm'})]);
        mt.check(document.querySelectorAll('.moment-thumb').length === 1, 'Mixed media accepted');
        mt.set(mt.form().querySelector('textarea'), testCaption + ' @moments_web_friend');
        mt.click('Share moment', mt.form()); await mt.wait(() => document.querySelector('.moments-toolbar'));
        await mt.wait(() => document.querySelector('.moment-body')?.textContent.includes(testCaption));
        window.createdMomentId = Number(document.querySelector('.moment-card').dataset.momentId);
        const post = await mt.api('/moments/' + createdMomentId);
        mt.check(post.media.length === 1 && post.visibility === 'partial' && post.audience_user_ids[0] === 2, 'Post payload incorrect');
        mt.check(post.reminded_user_ids[0] === 2 && post.mentions[0].id === 2, 'Reminder/mention missing');
        const friendResponse = await fetch('/api/moments/' + createdMomentId, {headers:{Accept:'application/json',Authorization:'Bearer ${fixture.users.friend.token}'}});
        const excludedResponse = await fetch('/api/moments/' + createdMomentId, {headers:{Accept:'application/json',Authorization:'Bearer ${fixture.users.excluded.token}'}});
        mt.check(friendResponse.status === 200 && excludedResponse.status === 404, 'Audience privacy not enforced');
        mt.check(!localStorage.getItem('atutu.momentDraft.v1.1'), 'Published draft was retained');
    `);
    await check('Edit clears relationships and refreshes detail without realtime', `
        mt.click('View moment', document.querySelector('.moment-card')); await mt.wait(() => document.querySelector('.is-detail'));
        mt.click('Edit', document.querySelector('.moment-card')); await mt.wait(() => mt.form());
        mt.set(mt.form().querySelector('textarea'), testCaption + ' edited');
        mt.select(mt.form().querySelector('select'), 'public');
        const reminder = mt.form().querySelectorAll('.moment-picker')[1].querySelector('input:checked');
        if(reminder) reminder.click();
        mt.click('Save changes', mt.form()); await mt.wait(() => document.querySelector('.is-detail'));
        mt.check(document.querySelector('.moment-body').textContent === testCaption + ' edited', 'Stale edit detail');
        const post = await mt.api('/moments/' + createdMomentId);
        mt.check(post.audience_user_ids.length === 0 && post.reminded_user_ids.length === 0 && post.mentions.length === 0, 'Relationships not cleared');
    `);
    await check('Reactions and pin/unpin update immediately', `
        document.querySelector('[aria-label="Choose reaction"]').click();
        document.querySelector('.moment-reaction-option[aria-label="Love"]').click();
        await mt.wait(() => document.querySelector('.moment-reaction-btn').textContent.includes('Love'));
        mt.check((await mt.api('/moments/' + createdMomentId)).my_reaction === 'love', 'Reaction not saved');
        document.querySelector('.moment-reaction-btn').click();
        await mt.wait(() => document.querySelector('.moment-reaction-btn').textContent === 'Like');
        mt.click('Pin to profile'); await mt.wait(() => [...document.querySelectorAll('button')].some(b => b.textContent === 'Unpin'));
        mt.click('Unpin'); await mt.wait(() => [...document.querySelectorAll('button')].some(b => b.textContent === 'Pin to profile'));
        await mt.api('/moments/${fixture.moments.oldest_pinned_id}/pin', {method:'POST'});
    `);
    await check('Comments, reply cancellation, reply and deletion stay fresh', `
        const input = document.querySelector('.moment-comment-input'); mt.set(input, 'Browser comment');
        document.querySelector('.moment-comment-form').requestSubmit();
        mt.check(input.disabled, 'Pending comment allows newer typing');
        await mt.wait(() => [...document.querySelectorAll('.moment-comment')].some(c => c.textContent.includes('Browser comment')));
        mt.click('Reply', document.querySelector('.moment-comment'));
        mt.click('Cancel reply', document.querySelector('.moment-comment-form'));
        mt.check(document.querySelector('.moment-comment-input').placeholder === 'Add a comment…', 'Reply cancellation failed');
        mt.click('Reply', document.querySelector('.moment-comment'));
        mt.set(document.querySelector('.moment-comment-input'), 'Browser reply');
        document.querySelector('.moment-comment-form').requestSubmit();
        await mt.wait(() => document.querySelectorAll('.moment-comment').length === 2);
        mt.check(document.querySelectorAll('.moment-comment')[1].textContent.includes('→'), 'Missing reply target');
        mt.click('Delete', document.querySelector('.moment-comment'));
        await mt.wait(() => document.querySelector('.moment-empty-comments'));
        mt.check((await mt.api('/moments/' + createdMomentId)).comments_count === 0, 'Reply descendants not deleted');
    `);
    await check('Moment notifications open the web detail', `
        await mt.api('/moments/' + createdMomentId + '/comments', {method:'POST',headers:{'Content-Type':'application/json',Authorization:'Bearer ${fixture.users.friend.token}'},body:JSON.stringify({body:'Browser notification target'})});
        await mt.home(); document.querySelector('#notif-btn').click();
        await mt.wait(() => [...document.querySelectorAll('.notif-item')].some(item => item.textContent.includes('Browser notification target')));
        [...document.querySelectorAll('.notif-item')].find(item => item.textContent.includes('Browser notification target')).click();
        await mt.wait(() => document.querySelector('.is-detail'));
        mt.check(document.querySelector('.moment-card').dataset.momentId === String(createdMomentId), 'Notification opened wrong moment');
        mt.check(document.querySelector('#notif-panel').hidden, 'Notification panel did not close');
    `);
    await check('Video-only private moment uploads and plays', `
        await mt.home(); document.querySelector('.moments-compose-btn').click(); await mt.wait(() => mt.form());
        const canvas = document.createElement('canvas'); canvas.width=64; canvas.height=64;
        const context = canvas.getContext('2d'); context.fillStyle='#07c160'; context.fillRect(0,0,64,64);
        const stream = canvas.captureStream(10); const chunks=[];
        const recorder = new MediaRecorder(stream,{mimeType:'video/webm'});
        recorder.ondataavailable = event => chunks.push(event.data);
        const complete = new Promise(resolve => { recorder.onstop=resolve; });
        recorder.start();
        let frame=0;
        const drawing=setInterval(() => { context.fillStyle=frame++%2?'#07c160':'#3390ec'; context.fillRect(0,0,64,64); stream.getVideoTracks()[0].requestFrame(); },50);
        await new Promise(r => setTimeout(r,700)); clearInterval(drawing); recorder.stop(); await complete;
        stream.getTracks().forEach(track => track.stop());
        mt.upload([new File(chunks,'moment.webm',{type:'video/webm'})]);
        mt.select(mt.form().querySelector('select'),'private');
        mt.check(mt.form().querySelectorAll('.moment-picker')[1].hidden, 'Private reminders are visible');
        mt.click('Share moment',mt.form()); await mt.wait(() => document.querySelector('.moments-toolbar'));
        await mt.wait(() => document.querySelector('.moment-video'));
        window.videoMomentId = Number(document.querySelector('.moment-card').dataset.momentId);
        await mt.wait(() => document.querySelector('.moment-video')?.readyState >= 2);
        const video=document.querySelector('.moment-video'); video.muted=true; await video.play();
        mt.check(!video.paused, 'Video cannot play'); video.pause();
        const response = await fetch('/api/moments/' + videoMomentId, {headers:{Accept:'application/json',Authorization:'Bearer ${fixture.users.friend.token}'}});
        mt.check(response.status===404,'Private video visible to friend');
        mt.click('Delete',document.querySelector('.moment-owner-actions'));
        await mt.wait(() => document.querySelector('.moments-toolbar') && !document.querySelector('[data-moment-id="' + videoMomentId + '"]'));
    `);
    await check('Paginated comments and reporting', `
        await mt.home();
        const friend = document.querySelector('[data-moment-id="${fixture.moments.friend_id}"]');
        mt.click('View moment', friend); await mt.wait(() => document.querySelector('.is-detail'));
        mt.check(document.querySelectorAll('.moment-comment').length === 30, 'Initial comment page incorrect');
        mt.click('Load more comments'); await mt.wait(() => document.querySelectorAll('.moment-comment').length === 33);
        const reportPost = await mt.api('/moments', { method: 'POST', headers: { 'Content-Type': 'application/json', Authorization: 'Bearer ${fixture.users.friend.token}' }, body: JSON.stringify({body:'Isolated browser reporting target'}) });
        window.reportMomentId = reportPost.id;
        await mt.home(); document.querySelector('[aria-label="Refresh moments"]').click();
        await mt.wait(() => document.querySelector('[data-moment-id="' + reportMomentId + '"]'));
        mt.click('View moment', document.querySelector('[data-moment-id="' + reportMomentId + '"]'));
        await mt.wait(() => document.querySelector('.is-detail'));
        mt.click('Report'); await mt.wait(() => mt.form());
        mt.select(mt.form().querySelector('select'), 'other'); mt.set(mt.form().querySelector('textarea'), 'Isolated browser test report');
        mt.click('Submit report'); await mt.wait(() => document.querySelector('.is-detail'));
        mt.click('Report'); await mt.wait(() => mt.form()); mt.click('Submit report');
        await mt.wait(() => mt.form()?.querySelector('.form-error').textContent.includes('already'));
        mt.click('Cancel'); await mt.wait(() => document.querySelector('.is-detail'));
    `);
    await send('Emulation.setDeviceMetricsOverride', { width: 390, height: 844, deviceScaleFactor: 1, mobile: true });
    await check('Mobile layout and safe text rendering', `
        await mt.home();
        mt.check(document.documentElement.scrollWidth <= 390, 'Mobile horizontal overflow');
        document.querySelector('.moments-compose-btn').click(); await mt.wait(() => mt.form());
        mt.set(mt.form().querySelector('textarea'), '<img src=x onerror=alert(1)>');
        mt.click('Save draft & close'); await mt.wait(() => document.querySelector('.moments-toolbar'));
        document.querySelector('.moments-compose-btn').click(); await mt.wait(() => mt.form());
        mt.check(mt.form().querySelector('textarea').value === '<img src=x onerror=alert(1)>', 'Text draft changed');
        mt.check(!mt.form().querySelector('img[src="x"]'), 'Draft rendered as HTML');
        mt.click('Discard draft'); await mt.wait(() => document.querySelector('.moments-toolbar'));
        mt.check(!localStorage.getItem('atutu.momentDraft.v1.1'), 'Discard failed');
    `);
    await screenshot('moments-mobile.png');
    await check('Delete moment and retain other application navigation', `
        const card = document.querySelector('[data-moment-id="' + createdMomentId + '"]');
        mt.click('View moment', card); await mt.wait(() => document.querySelector('.is-detail'));
        mt.click('Delete', document.querySelector('.moment-owner-actions'));
        await mt.wait(() => document.querySelector('.moments-toolbar'));
        mt.check(!document.querySelector('[data-moment-id="' + createdMomentId + '"]'), 'Deleted post remains');
        document.querySelector('#miniapps-entry').click(); await mt.wait(() => document.querySelector('#miniapps-title').textContent === 'Mini apps');
        mt.check(!document.querySelector('#miniapps-pane').hidden, 'Mini apps navigation regressed');
        mt.check(testErrors.length === 0, 'JavaScript errors: ' + testErrors.join('; '));
    `);
    console.log('All Moments browser checks passed. Screenshots saved under storage/framework/testing.');
} finally {
    const created = await evaluate('[{role:"owner",id:window.createdMomentId},{role:"owner",id:window.videoMomentId},{role:"friend",id:window.reportMomentId}]').catch(() => []);
    for (const {role, id} of created) {
        if (!id) continue;
        await fetch(fixture.browser.url.replace('/web/', '/api/moments/') + id, {
            method: 'DELETE', headers: { Authorization: `Bearer ${fixture.users[role].token}`, Accept: 'application/json' },
        }).catch(() => {});
    }
    await send('Page.close').catch(() => {});
    socket.close();
}
