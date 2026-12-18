/*
 * Trade Expo Desk. Runs in the host's sandboxed WebView, where `window.Atutu` is the only
 * way out: every call goes back through the phone's authenticated client, so the bundle
 * never sees a token and the fair's own permission rules stay on the server.
 *
 * The desk is write-heavy — a booth moved to occupied a hundred times a day — so every
 * action reports its result in one line the operator can read over the noise of a hall.
 */
(function () {
  'use strict';

  var bridge = window.Atutu || null;
  var params = (bridge && bridge.params) || {};

  var LABELS = {
    en: {
      name: 'Trade Expo Desk',
      switch: 'Change fair',
      fairs: 'Fairs you run',
      noFairs: 'No fair is assigned to this account yet.',
      pulse: 'Live board',
      floor: 'Booth wall',
      notice: 'Write a notice',
      gate: 'Gate scan',
      visitors: 'Visitors today',
      touches: 'Taps recorded',
      halls: 'Halls',
      booths: 'Booths',
      filled: 'Floor taken',
      hours: 'Who came when',
      busiest: 'Busiest halls',
      topBooths: 'Most-touched booths',
      noData: 'Nothing recorded yet.',
      refresh: 'Refresh',
      statusAvailable: 'Free',
      statusReserved: 'Reserved',
      statusOccupied: 'Taken',
      statusClosed: 'Closed',
      noteLabel: 'Note for the team',
      save: 'Save',
      cancel: 'Cancel',
      pick: 'Tap a booth on the plan above.',
      kind: 'Kind of notice',
      title: 'Title',
      titleMy: 'Title (Burmese)',
      body: 'Message',
      bodyMy: 'Message (Burmese)',
      pinned: 'Pin to the top of every screen',
      urgent: 'Mark urgent',
      send: 'Publish notice',
      noticeHint: 'Visitors see this on the fair page as soon as they next open it.',
      code: 'Booth or visitor code',
      scan: 'Check in',
      scans: 'Scans this session',
      noScans: 'Nothing scanned yet.',
      gateHint: 'A stand that receives a walk-in scan is counted on the live board.',
      needsApp: 'Open this desk inside the Atutu app.',
      saved: 'Saved.',
      published: 'Notice published.',
      failed: 'That did not go through.',
      loading: 'Loading…'
    },
    my: {
      name: 'ကုန်စည်ပြပွဲ စီစဉ်ရေး',
      switch: 'ပြပွဲပြောင်းရန်',
      fairs: 'ကိုယ်ပိုင် ပြပွဲများ',
      noFairs: 'ဤ account နှင့် သတ်မှတ်ထားသော ပြပွဲ မရှိသေးပါ။',
      pulse: 'လူသွားလုပ်',
      floor: 'Booth အခြေအနေ',
      notice: 'အသိပေးချက်',
      gate: 'တံခါးစစ်',
      visitors: 'ယနေ့ ဧည့်သည်',
      touches: 'မှတ်တမ်းတင်ထားသော နှိပ်ချက်',
      halls: 'ခန်းမ',
      booths: 'Booth',
      filled: 'နေရာဖောက်ပြီး',
      hours: 'ဘယ်အချိန် ဘယ်လောက်လာ',
      busiest: 'လူအများဆုံး ခန်းမ',
      topBooths: 'အများဆုံး နှိပ်ခံရသော Booth',
      noData: 'မှတ်တမ်း မရှိသေးပါ။',
      refresh: 'ပြန်ကြည့်ရန်',
      statusAvailable: 'နေရာလွတ်',
      statusReserved: 'ချန်ထားသည်',
      statusOccupied: 'အသုံးပြုနေသည်',
      statusClosed: 'ပိတ်ထားသည်',
      noteLabel: 'အဖွဲ့အတွက် မှတ်ချက်',
      save: 'သိမ်းရန်',
      cancel: 'ပယ်ဖျက်ရန်',
      pick: 'အပေါ်က ပြပွဲပုံထဲမှာ Booth ကို နှိပ်ပါ။',
      kind: 'အသိပေးချက် အမျိုးအစား',
      title: 'ခေါင်းစဉ်',
      titleMy: 'ခေါင်းစဉ် (မြန်မာ)',
      body: 'ချက်ချင်းပြောရန်',
      bodyMy: 'ချက်ချင်းပြောရန် (မြန်မာ)',
      pinned: 'နေရာအားလုံးထိပ်တွင် ပင်တိုင်ပြရန်',
      urgent: 'အရေးကြီးဟု သတ်မှတ်ရန်',
      send: 'ကြေညာရန်',
      noticeHint: 'ပြပွဲစာမျက်နှာပေါ်တွင် ဧည့်သည်များ ပြန်ဖွင့်သည်နှင့် တစ်ပြိုင်နက် မြင်ပါမည်။',
      code: 'Booth သို့မဟုတ် ဧည့်သည် ကုဒ်',
      scan: 'စစ်ဆေးရန်',
      scans: 'ဤလှည့်၏ စစ်ဆေးချက်များ',
      noScans: 'စစ်ဆေးထားခြင်း မရှိသေးပါ။',
      gateHint: 'တံခါးစစ်ဆေးချက်များကို လူသွားလုပ်ဘုတ်တွင် ထည့်တွက်ပါမည်။',
      needsApp: 'ဤ desk ကို Atutu app အတွင်းမှာ ဖွင့်ပါ။',
      saved: 'သိမ်းပြီးပါပြီ။',
      published: 'အသိပေးချက် ထုတ်ပြန်ပြီးပါပြီ။',
      failed: 'အောင်မမြင်နိုင်ပါ။',
      loading: 'တင်နေသည်…'
    }
  };

  var STATUSES = ['available', 'reserved', 'occupied', 'closed'];
  var KINDS = ['info', 'schedule', 'security', 'transport', 'lost_found', 'promo'];

  var state = {
    lang: params.lang === 'en' ? 'en' : 'my',
    screen: 'pulse',
    fairs: [],
    fair: null,
    wall: null,
    pulse: null,
    hall: null,
    booth: null,
    scans: [],
    busy: false
  };

  function t(key) {
    return (LABELS[state.lang] && LABELS[state.lang][key]) || LABELS.en[key] || key;
  }

  function el(tag, className, text) {
    var node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined && text !== null) node.textContent = String(text);
    return node;
  }

  function fill(hostId, nodes) {
    var host = document.getElementById(hostId);
    if (!host) return;
    host.textContent = '';
    nodes.forEach(function (node) { host.appendChild(node); });
  }

  function say(textId, text) {
    var node = document.getElementById(textId);
    if (node) node.textContent = text;
  }

  function status(text, kind) {
    var node = document.getElementById('status');
    node.textContent = text || '';
    node.className = text ? 'status' + (kind ? ' status--' + kind : '') : 'status';
  }

  function api(method, path, body) {
    if (!bridge || !bridge.request) {
      return Promise.reject(new Error(t('needsApp')));
    }
    return bridge.request(method, path, body || {}).then(function (response) {
      var payload = response && response.data !== undefined ? response.data : response;
      return payload;
    });
  }

  function fail(error) {
    status(t('failed') + (error && error.message ? ' ' + error.message : ''), 'bad');
  }

  function ready() {
    if (bridge && bridge.ready) {
      bridge.ready({
        name: t('name'),
        version: '1.0.1',
        height: document.body.scrollHeight
      });
    }
  }

  /* ---------------------------------------------------------------- shell */

  function paintShell() {
    document.getElementById('fair-name').textContent = state.fair ? state.fair.name : t('name');

    var switcher = document.getElementById('switch-fair');
    switcher.textContent = state.fair ? t('switch') : '';
    switcher.hidden = !state.fair;

    var chip = document.getElementById('fair-chip');
    chip.textContent = state.fair
      ? (state.fair.is_open_now ? t('pulse') : state.fair.status)
      : '';
    chip.className = 'chip' + (state.fair && state.fair.is_open_now ? ' chip--live' : '');

    document.getElementById('lang').textContent = state.lang === 'my' ? 'EN' : 'မြန်မာ';
    document.getElementById('refresh').textContent = t('refresh');
    say('fairs-title', t('fairs'));

    Array.prototype.forEach.call(document.querySelectorAll('.tab'), function (button) {
      var screen = button.getAttribute('data-screen');
      button.textContent = t(screen);
      button.classList.toggle('tab--on', screen === state.screen);
    });

    ['home', 'pulse', 'floor', 'notice', 'gate'].forEach(function (screen) {
      var panel = document.getElementById('screen-' + screen);
      if (panel) panel.hidden = !(state.fair ? screen === state.screen : screen === 'home');
    });
  }

  function show(screen) {
    state.screen = screen;
    paintShell();
    if (!state.fair) return;
    if (screen === 'pulse') loadPulse();
    if (screen === 'floor') loadFloor();
    if (screen === 'notice') paintNotice();
    if (screen === 'gate') paintGate();
    ready();
  }

  /* ---------------------------------------------------------------- fairs */

  function loadFairs() {
    api('GET', 'expo/desk').then(function (rows) {
      state.fairs = Array.isArray(rows) ? rows : [];
      paintShell();
      var host = document.getElementById('fairs');
      host.textContent = '';
      if (!state.fairs.length) {
        host.appendChild(el('p', 'empty', t('noFairs')));
        return;
      }
      state.fairs.forEach(function (fair) {
        var row = el('button', 'row');
        row.type = 'button';
        var body = el('div', 'row__body');
        body.appendChild(el('p', 'row__title', fair.name));
        body.appendChild(el('p', 'row__sub', [fair.city, fair.role, fair.is_open_now ? '' : fair.status]
          .filter(Boolean).join(' · ')));
        row.appendChild(body);
        if (fair.name_myanmar) row.appendChild(el('span', 'row__tag', fair.name_myanmar));
        row.addEventListener('click', function () { openFair(fair); });
        host.appendChild(row);
      });
    }).catch(fail);
  }

  function openFair(fair) {
    state.fair = fair;
    state.screen = 'pulse';
    state.wall = null;
    state.hall = null;
    state.booth = null;
    state.pulse = null;
    paintShell();
    loadPulse();
    ready();
  }

  /* ---------------------------------------------------------------- board */

  function loadPulse() {
    if (!state.fair) return;
    var kpis = document.getElementById('kpis');
    fill('hours', [el('p', 'empty', t('loading'))]);
    api('GET', 'expo/desk/' + state.fair.slug + '/pulse').then(function (pulse) {
      state.pulse = pulse;
      paintPulse();
      ready();
    }).catch(fail);
    if (kpis) kpis.textContent = '';
  }

  function kpi(label, value) {
    var box = el('div', 'kpi');
    box.appendChild(el('span', 'kpi__value', value));
    box.appendChild(el('span', 'kpi__label', label));
    return box;
  }

  function paintPulse() {
    say('hours-title', t('hours'));
    say('halls-title', t('busiest'));
    say('booths-title', t('topBooths'));

    var pulse = state.pulse || {};
    var floor = pulse.floor || {};

    fill('kpis', [
      kpi(t('visitors'), String(pulse.visitors || 0)),
      kpi(t('touches'), String(pulse.touches || 0)),
      kpi(t('booths'), String(floor.total || 0)),
      kpi(t('filled'), (floor.filled_pct || 0) + '%')
    ]);

    var hours = pulse.hours || [];
    var peak = hours.reduce(function (high, row) {
      return Math.max(high, row.visitors || 0);
    }, 0);

    fill('hours', hours.length ? hours.map(function (row) {
      var bar = el('div', 'bar');
      bar.style.height = (peak ? 4 + 44 * ((row.visitors || 0) / peak) : 4) + 'px';
      bar.title = row.hour + ':00';
      return bar;
    }) : [el('p', 'empty', t('noData'))]);

    var halls = (pulse.halls || []).slice(0, 6).map(function (hall) {
      var row = el('div', 'row');
      var body = el('div', 'row__body');
      body.appendChild(el('p', 'row__title', hall.name));
      body.appendChild(el('p', 'row__sub', hall.visitors + ' · ' + hall.booths));
      row.appendChild(body);
      return row;
    });

    var booths = (pulse.booths || []).slice(0, 6).map(function (row) {
      var box = el('div', 'row');
      var body = el('div', 'row__body');
      body.appendChild(el('p', 'row__title', row.code || row.name || String(row.target)));
      body.appendChild(el('p', 'row__sub', row.visitors + ' · ' + row.touches));
      box.appendChild(body);
      return box;
    });

    fill('hall-rows', halls.length ? halls : [el('p', 'empty', t('noData'))]);
    fill('booth-rows', booths.length ? booths : [el('p', 'empty', t('noData'))]);

    document.getElementById('floor-note').textContent = pulse.date || '';
    status('');
  }

  /* ----------------------------------------------------------- booth wall */

  function loadFloor() {
    if (!state.fair) return;

    fill('wall', [el('p', 'empty', t('loading'))]);

    // The desk reads its own wall: the public payload is cached and carries no staff note.
    api('GET', 'expo/desk/' + state.fair.slug + '/floor').then(function (floor) {
      state.wall = floor;
      if (!state.hall && floor.halls.length) {
        state.hall = floor.halls[0].id;
      }
      paintFloor();
      ready();
    }).catch(fail);
  }

  function paintFloor() {
    var chips = document.getElementById('hall-chips');
    chips.textContent = '';

    (state.wall ? state.wall.halls : []).forEach(function (hall) {
      var chip = el('button', 'chip' + (hall.id === state.hall ? ' chip--on' : ''),
        hall.name_myanmar && state.lang === 'my' ? hall.name_myanmar : hall.name);
      chip.type = 'button';
      chip.addEventListener('click', function () {
        state.hall = hall.id;
        state.booth = null;
        paintFloor();
      });
      chips.appendChild(chip);
    });

    var hall = state.wall && state.wall.halls.filter(function (item) {
      return item.id === state.hall;
    })[0];

    var wall = document.getElementById('wall');
    wall.textContent = '';

    if (!hall) {
      wall.appendChild(el('p', 'empty', t('loading')));
      return;
    }

    hall.booths.forEach(function (booth) {
      var node = el('button', 'stand stand--' + booth.status, booth.code);
      node.type = 'button';
      if (booth.label) node.title = booth.label;
      node.addEventListener('click', function () {
        state.booth = booth;
        paintEditor();
      });
      wall.appendChild(node);
    });

    paintEditor();
  }

  function paintEditor() {
    var editor = document.getElementById('editor');
    var booth = state.booth;

    editor.hidden = !booth;
    if (!booth) {
      say('editor-head', t('pick'));
      return;
    }

    say('editor-head', booth.code + (booth.label ? ' · ' + booth.label : ''));
    document.getElementById('staff-note').value = booth.staff_note || '';

    var choices = document.getElementById('choices');
    choices.textContent = '';
    STATUSES.forEach(function (value) {
      var node = el('button', 'choice' + (booth.status === value ? ' choice--on' : ''), t('status' + value.charAt(0).toUpperCase() + value.slice(1)));
      node.type = 'button';
      node.addEventListener('click', function () {
        booth.status = value;
        paintEditor();
      });
      choices.appendChild(node);
    });

    say('note-label', t('noteLabel'));
    say('save-booth', t('save'));
    say('cancel-booth', t('cancel'));
  }

  function saveBooth() {
    if (!state.booth || state.busy) return;
    state.busy = true;

    api('PATCH', 'expo/desk/' + state.fair.slug + '/booths/' + state.booth.id, {
      status: state.booth.status,
      staff_note: document.getElementById('staff-note').value || null
    }).then(function () {
      state.booth = null;
      state.busy = false;
      status(t('saved'), 'good');
      // Re-read rather than paint from what we sent: another staffer may have moved the
      // same stand while this request was in flight, and the wall must show the truth.
      loadFloor();
    }).catch(function (error) {
      state.busy = false;
      fail(error);
    });
  }

  /* -------------------------------------------------------------- notices */

  function paintNotice() {
    var select = document.getElementById('kind');
    if (!select.options.length) {
      KINDS.forEach(function (kind) {
        var option = el('option', null, kind);
        option.value = kind;
        select.appendChild(option);
      });
    }

    say('kind-label', t('kind'));
    say('title-label', t('title'));
    say('title-my-label', t('titleMy'));
    say('body-label', t('body'));
    say('body-my-label', t('bodyMy'));
    say('pinned-label', t('pinned'));
    say('urgent-label', t('urgent'));
    say('send-notice', t('send'));
    document.getElementById('notice-hint').textContent = t('noticeHint');
  }

  function sendNotice() {
    if (state.busy) return;

    var title = document.getElementById('title').value.trim();
    var body = document.getElementById('body').value.trim();

    if (!title || !body) {
      status(t('failed'), 'bad');
      return;
    }

    state.busy = true;
    api('POST', 'expo/desk/' + state.fair.slug + '/announcements', {
      title: title,
      title_myanmar: document.getElementById('title-my').value.trim() || null,
      body: body,
      body_myanmar: document.getElementById('body-my').value.trim() || null,
      kind: document.getElementById('kind').value,
      is_pinned: document.getElementById('pinned').checked,
      is_urgent: document.getElementById('urgent').checked,
      publish: true
    }).then(function () {
      state.busy = false;
      status(t('published'), 'good');
      document.getElementById('title').value = '';
      document.getElementById('body').value = '';
      document.getElementById('title-my').value = '';
      document.getElementById('body-my').value = '';
      document.getElementById('pinned').checked = false;
      document.getElementById('urgent').checked = false;

      if (bridge && bridge.notify) {
        bridge.notify({ title: title, body: body.slice(0, 140), topic: 'expo' });
      }
    }).catch(fail);
  }

  /* ----------------------------------------------------------------- gate */

  function paintGate() {
    say('code-label', t('code'));
    say('scan', t('scan'));
    say('scans-title', t('scans'));
    document.getElementById('gate-hint').textContent = t('gateHint');
    paintScans();
  }

  function paintScans() {
    fill('scans', state.scans.length ? state.scans.map(function (scan) {
      var row = el('div', 'row');
      var body = el('div', 'row__body');
      body.appendChild(el('p', 'row__title', scan.code));
      body.appendChild(el('p', 'row__sub', scan.at));
      row.appendChild(body);
      return row;
    }) : [el('p', 'empty', t('noScans'))]);
  }

  function scan() {
    var code = document.getElementById('booth-code').value.trim();
    if (!code || state.busy) return;

    state.busy = true;
    api('POST', 'expo/desk/' + state.fair.slug + '/gate', { booth_code: code }).then(function (result) {
      state.busy = false;
      document.getElementById('booth-code').value = '';
      state.scans.unshift({
        code: (result && result.booth) || code,
        at: new Date().toLocaleTimeString()
      });
      paintScans();
      status(t('saved'), 'good');
    }).catch(fail);
  }

  /* --------------------------------------------------------------- wiring */

  Array.prototype.forEach.call(document.querySelectorAll('.tab'), function (button) {
    button.addEventListener('click', function () { show(button.getAttribute('data-screen')); });
  });

  document.getElementById('lang').addEventListener('click', function () {
    state.lang = state.lang === 'my' ? 'en' : 'my';
    paintShell();
    if (state.pulse) paintPulse();
    if (state.wall) paintFloor();
    paintNotice();
    paintGate();
    ready();
  });

  document.getElementById('switch-fair').addEventListener('click', function () {
    state.fair = null;
    state.wall = null;
    state.pulse = null;
    state.booth = null;
    state.hall = null;
    paintShell();
    loadFairs();
    ready();
  });

  document.getElementById('refresh').addEventListener('click', function () {
    loadPulse();
  });

  document.getElementById('save-booth').addEventListener('click', saveBooth);
  document.getElementById('cancel-booth').addEventListener('click', function () {
    state.booth = null;
    paintEditor();
  });
  document.getElementById('send-notice').addEventListener('click', sendNotice);
  document.getElementById('scan').addEventListener('click', scan);
  document.getElementById('booth-code').addEventListener('keydown', function (event) {
    if (event.key === 'Enter') scan();
  });

  if (!bridge) {
    status(t('needsApp'), 'bad');
    paintShell();
    return;
  }

  paintShell();

  if (params.slug) {
    api('GET', 'expo/desk').then(function (rows) {
      state.fairs = Array.isArray(rows) ? rows : [];
      var match = state.fairs.filter(function (fair) { return fair.slug === params.slug; })[0];
      if (match) openFair(match);
      else loadFairs();
    }).catch(fail);
  } else {
    loadFairs();
  }

  ready();
})();
