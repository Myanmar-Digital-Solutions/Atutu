// Two-member call-signalling probe against the live API + Reverb socket.
// Scratch harness for verification; not part of the app.
const BASE = 'http://localhost/Atutu/public';
const API = `${BASE}/api`;
const WS = 'ws://127.0.0.1:8080/app/atutu-key';

const log = (...a) => console.log(...a);
const fail = (m) => { log(`FAIL  ${m}`); process.exitCode = 1; throw new Error(m); };

async function post(path, body, token) {
  const r = await fetch(`${API}${path}`, {
    method: 'POST',
    headers: {
      'Content-Type': 'application/json',
      Accept: 'application/json',
      ...(token ? { Authorization: `Bearer ${token}` } : {}),
    },
    body: JSON.stringify(body || {}),
  });
  const text = await r.text();
  let json;
  try { json = JSON.parse(text); } catch { json = { raw: text.slice(0, 200) }; }
  return { status: r.status, json };
}
async function get(path, token) {
  const r = await fetch(`${API}${path}`, { headers: { Accept: 'application/json', ...(token ? { Authorization: `Bearer ${token}` } : {}) } });
  const text = await r.text();
  try { return { status: r.status, json: JSON.parse(text) }; } catch { return { status: r.status, json: { raw: text.slice(0, 200) } }; }
}

async function login(phone) {
  const req = await post('/auth/otp/request', { phone });
  if (req.status >= 400) fail(`otp/request ${phone} -> ${req.status} ${JSON.stringify(req.json).slice(0, 200)}`);
  const code = req.json.debug_code ?? req.json.code ?? req.json.otp;
  if (!code) fail(`no debug_code for ${phone}: ${JSON.stringify(req.json).slice(0, 300)}`);
  const ver = await post('/auth/otp/verify', { phone, code });
  if (ver.status >= 400) fail(`otp/verify ${phone} -> ${ver.status} ${JSON.stringify(ver.json).slice(0, 200)}`);
  const token = ver.json.token ?? ver.json.access_token ?? ver.json.data?.token;
  const id = ver.json.user?.id ?? ver.json.data?.user?.id;
  if (!token) fail(`no token for ${phone}: ${JSON.stringify(ver.json).slice(0, 300)}`);
  return { token, id, phone };
}

function connectSocket(token, userId) {
  return new Promise((resolve, reject) => {
    const events = [];
    const ws = new WebSocket(`${WS}?protocol=7`);
    const member = { ws, events, socketId: null };

    ws.onmessage = async (raw) => {
      const msg = JSON.parse(raw.data);
      if (msg.event === 'pusher:connection_established') {
        member.socketId = JSON.parse(msg.data).socket_id;
        const channel = `private-user.${userId}`;
        const auth = await post('/broadcasting/auth', { socket_id: member.socketId, channel_name: channel }, token);
        if (auth.status >= 400 || !auth.json.auth) {
          return reject(new Error(`broadcasting/auth ${auth.status} ${JSON.stringify(auth.json).slice(0, 200)}`));
        }
        ws.send(JSON.stringify({ event: 'pusher:subscribe', data: { channel, auth: auth.json.auth } }));
        return resolve(member);
      }
      if (msg.event === 'pusher_internal:subscription_succeeded') { member.subscribed = true; return; }
      if (msg.event === 'pusher:error') { return reject(new Error(`pusher:error ${JSON.stringify(msg.data)}`)); }
      events.push({ name: msg.event, data: msg.data });
    };
    ws.onerror = (e) => reject(new Error(`ws error ${e.message ?? 'unknown'}`));
    setTimeout(() => reject(new Error('socket handshake timeout')), 8000);
  });
}

const wait = (ms) => new Promise((r) => setTimeout(r, ms));
async function waitFor(member, name, ms = 6000) {
  const until = Date.now() + ms;
  while (Date.now() < until) {
    const hit = member.events.find((e) => e.name === name);
    if (hit) return hit;
    await wait(120);
  }
  return null;
}

(async () => {
  const aung = await login('+959100000001');
  const mine = await login('+959100000002');
  log(`users: caller=${mine.id} callee=${aung.id}`);

  const calleeSock = await connectSocket(aung.token, aung.id);
  await wait(300);
  if (!calleeSock.subscribed) fail('callee never subscribed to private-user channel');
  log('socket: callee subscribed to ' + `private-user.${aung.id}`);

  const conv = await post('/conversations', { user_id: aung.id }, mine.token);
  if (conv.status >= 400) fail(`conversation ${conv.status} ${JSON.stringify(conv.json).slice(0, 200)}`);
  const convId = conv.json.data?.id ?? conv.json.id;
  log('conversation:', convId);

  const started = await post(`/conversations/${convId}/calls`, { media: 'video' }, mine.token);
  if (started.status !== 201) fail(`call start ${started.status} ${JSON.stringify(started.json).slice(0, 300)}`);
  const callId = started.json.id ?? started.json.data?.id;
  log('call created:', callId, 'media=', started.json.media);

  const ringing = await waitFor(calleeSock, 'call.started');
  if (!ringing) fail('callee did NOT receive call.started over the socket');
  log('SIGNAL OK  call.started reached callee');

  const accepted = await post(`/calls/${callId}/accept`, {}, aung.token);
  if (accepted.status >= 400) fail(`accept ${accepted.status} ${JSON.stringify(accepted.json).slice(0, 200)}`);
  log('callee accepted, status=', accepted.json.status);

  const answered = await waitFor(calleeSock, 'call.answered');
  if (!answered) fail('no call.answered broadcast');
  log('SIGNAL OK  call.answered broadcast');

  const sig = await post(`/calls/${callId}/signal`, { type: 'answer', payload: { sdp: 'v=0 probe answer' } }, aung.token);
  if (sig.status >= 400) fail(`signal ${sig.status} ${JSON.stringify(sig.json).slice(0, 200)}`);
  log('SIGNAL OK  answer posted (HTTP', sig.status + ')');

  const ice = await post(`/calls/${callId}/signal`, {
    type: 'ice',
    payload: { candidate: { candidate: 'candidate:1 1 udp 2113937151 192.0.2.1 54320 typ host', sdpMid: '0', sdpMLineIndex: 0 } },
  }, aung.token);
  if (ice.status >= 400) fail(`ice signal ${ice.status} ${JSON.stringify(ice.json).slice(0, 200)}`);
  log('SIGNAL OK  trickle ICE accepted (HTTP', ice.status + ')');

  const ended = await post(`/calls/${callId}/end`, {}, mine.token);
  if (ended.status >= 400) fail(`end ${ended.status} ${JSON.stringify(ended.json).slice(0, 200)}`);
  const endEvt = await waitFor(calleeSock, 'call.ended');
  if (!endEvt) fail('no call.ended broadcast to callee');
  log('SIGNAL OK  call.ended reached callee');

  log('history:', (await get('/calls/history', aung.token)).json?.data?.length, 'rows');
  calleeSock.ws.close();
  log('\nALL CALL SIGNALING CHECKS PASSED');
})().catch((e) => { log('ERROR:', e.message); process.exit(1); });
