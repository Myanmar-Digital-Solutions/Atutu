/*
 * Weather mini app. Runs inside the host's sandboxed WebView, where `window.Atutu`
 * is the only way out: every API call goes back through the phone's authenticated
 * client so the bundle never sees a token, and notifications are refused unless the
 * host granted `notifications.send` at install time.
 */
(function () {
  'use strict';

  var bridge = window.Atutu || null;
  // Bundle-owned reference data: adding a monitored city is a release, not an app build.
  var CITIES = [
    { key: 'yangon', name: 'Yangon', myanmar: 'ရန်ကုန်' },
    { key: 'mandalay', name: 'Mandalay', myanmar: 'မန္တလေး' },
    { key: 'naypyidaw', name: 'Naypyidaw', myanmar: 'နေပြည်တော်' },
    { key: 'mawlamyine', name: 'Mawlamyine', myanmar: 'မော်လမြိုင်' },
    { key: 'taunggyi', name: 'Taunggyi', myanmar: 'တောင်ကြီး' },
    { key: 'sittwe', name: 'Sittwe', myanmar: 'စစ်တွေ' },
    { key: 'myitkyina', name: 'Myitkyina', myanmar: 'မြစ်ကြီးနား' },
    { key: 'dawei', name: 'Dawei', myanmar: 'ထားဝယ်' }
  ];

  var state = { city: 'yangon', cities: CITIES, data: null };

  function api(path, params) {
    if (bridge) {
      return bridge.request('GET', path, params || {});
    }
    var url = new URL('/api/v1/' + path, location.origin);
    Object.keys(params || {}).forEach(function (key) {
      url.searchParams.set(key, params[key]);
    });
    return fetch(url).then(function (res) {
      if (!res.ok) throw new Error('HTTP ' + res.status);
      return res.json();
    });
  }

  function el(tag, className, text) {
    var node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined && text !== null) node.textContent = String(text);
    return node;
  }

  function show(selector, nodes) {
    var host = document.getElementById(selector);
    host.textContent = '';
    nodes.forEach(function (node) { host.appendChild(node); });
  }

  function renderHead(data) {
    var location = data.location || {};
    var current = data.current || {};

    show('city-name', [el('span', null, location.name || 'Myanmar')]);
    show('updated', [el('span', null, stamp(data.updated_at))]);
    show('temp', [el('span', null, unit(current.temperature, '°'))]);
    show('cond', [el('span', null, current.condition || '')]);

    var note = document.getElementById('disclaimer');
    note.textContent = data.disclaimer || '';
  }

  function renderAlerts(alerts) {
    var ordered = alerts.slice().sort(function (a, b) {
      return (b.severity_rank || 0) - (a.severity_rank || 0);
    });

    var count = document.getElementById('alert-count');
    count.textContent = ordered.length === 0 ? '' : String(ordered.length);

    if (ordered.length === 0) {
      count.textContent = '';
      return show('alerts', [
        el('p', 'empty', 'No active alerts for this area.'),
        el('p', 'empty__sub', 'ဤဧရိယာအတွက် သတိပေးချက် မရှိပါ။')
      ]);
    }

    show('alerts', ordered.map(function (alert) {
      var card = el('article', 'alert alert--' + (alert.severity || 'watch'));

      var head = el('div', 'alert__head');
      head.appendChild(el('span', 'alert__hazard', alert.hazard_label || alert.category || 'Alert'));
      head.appendChild(el('span', 'alert__severity', alert.severity || ''));
      card.appendChild(head);

      card.appendChild(el('h3', 'alert__title', alert.title || ''));
      if (alert.title_myanmar) card.appendChild(el('p', 'alert__title-my', alert.title_myanmar));
      if (alert.body) card.appendChild(el('p', 'alert__body', alert.body));

      var facts = [];
      if (alert.place) facts.push(alert.place);
      if (alert.magnitude) facts.push('M' + alert.magnitude);
      if (alert.distance_km !== null && alert.distance_km !== undefined) facts.push(Math.round(alert.distance_km) + ' km');
      if (alert.value && alert.unit) facts.push(alert.value + ' ' + alert.unit);
      if (facts.length) card.appendChild(el('p', 'alert__facts', facts.join(' · ')));

      var advice = (alert.advice || []).slice(0, 3);
      if (advice.length) {
        var list = el('ul', 'alert__advice');
        advice.forEach(function (line) { list.appendChild(el('li', null, line)); });
        card.appendChild(list);
      }

      return card;
    }));
  }

  function renderDays(daily) {
    show('days', daily.slice(0, 5).map(function (day) {
      var cell = el('div', 'day');
      cell.appendChild(el('span', 'day__label', dayLabel(day.date)));
      cell.appendChild(el('span', 'day__icon', glyph(day.code)));
      cell.appendChild(el('span', 'day__high', unit(day.max, '°')));
      cell.appendChild(el('span', 'day__low', unit(day.min, '°')));
      if (day.precipitation_probability) {
        cell.appendChild(el('span', 'day__rain', day.precipitation_probability + '%'));
      }
      return cell;
    }));
  }

  function renderCities() {
    show('cities', state.cities.map(function (city) {
      var btn = el('button', 'chip' + (city.key === state.city ? ' chip--on' : ''), city.name);
      btn.type = 'button';
      btn.addEventListener('click', function () { load(city.key, city.name); });
      return btn;
    }));
  }

  function load(city, label) {
    state.city = city;
    renderCities();
    if (label) show('city-name', [el('span', null, label)]);

    api('weather', { city: city }).then(function (data) {
      state.data = data;
      renderHead(data);
      renderAlerts(data.alerts || []);
      renderDays(data.daily || []);
    }).catch(function (error) {
      show('alerts', [el('p', 'empty', 'Alerts are unavailable right now. ' + error.message)]);
    });
  }

  function requestFollow() {
    if (!bridge || !bridge.notify) {
      document.getElementById('follow').textContent = 'Open in the Atutu app to get alerts.';
      return;
    }
    bridge.notify({
      title: 'Area alerts enabled',
      body: 'You will be notified about hazards near ' + (state.city || 'your area') + '.',
      topic: 'weather:' + state.city
    }).then(function (granted) {
      document.getElementById('follow').textContent = granted ? 'Alerts on for this area' : 'Notifications are off on this phone';
    });
  }

  function stamp(iso) {
    if (!iso) return '';
    var date = new Date(iso);
    return isNaN(date.getTime()) ? '' : date.toLocaleString();
  }

  function unit(value, suffix) {
    return value === undefined || value === null ? '--' : Math.round(value) + suffix;
  }

  function dayLabel(iso) {
    if (!iso) return '';
    var date = new Date(iso);
    return isNaN(date.getTime()) ? iso : date.toLocaleDateString(undefined, { weekday: 'short' });
  }

  function glyph(code) {
    if (code === undefined || code === null) return '•';
    if (code === 0) return '☀';
    if (code <= 3) return '⛅';
    if (code === 45 || code === 48) return '☁';
    if (code >= 51 && code <= 67) return '🌦';
    if (code >= 71 && code <= 77) return '❄';
    if (code >= 80 && code <= 82) return '🌧';
    if (code >= 95) return '⛈';
    return '☁';
  }

  bridge && bridge.ready && bridge.ready({
    name: 'Natural Disasters & Alerts',
    version: '1.0.0',
    height: document.body.scrollHeight
  });

  document.getElementById('follow').addEventListener('click', requestFollow);

  var start = bridge && bridge.params && bridge.params.city;
  state.city = start || 'yangon';
  load(state.city, null);
})();
