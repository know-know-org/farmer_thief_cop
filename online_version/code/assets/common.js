// Helpers shared by the player page (play.js) and the teacher page (host.js).
'use strict';

const CARD_FILE = { F: 'farmer', T: 'thief', C: 'cop' };

// Page data and texts, handed over by PHP as JSON (see js_boot in inc/layout.php).
const BOOT = (() => {
  const el = document.getElementById('boot');
  try { return el ? JSON.parse(el.textContent) : {}; } catch (e) { return {}; }
})();

function T(key, vars = {}) {
  let s = (BOOT.texts || {})[key] ?? key;
  for (const [k, v] of Object.entries(vars)) s = s.split('{' + k + '}').join(String(v));
  return s;
}

function esc(s) {
  return String(s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

function cardImg(card, variant, small) {
  return `cards/${CARD_FILE[card]}_${variant || 0}${small ? '_s' : ''}.jpg`;
}

function fmtPts(n) {
  if (n > 0) return '+' + n;
  if (n < 0) return '−' + Math.abs(n);
  return '0';
}

class ApiErr extends Error {}

async function api(action, params = {}, post = false, headers = {}) {
  const body = new URLSearchParams(params);
  const ctrl = new AbortController();
  const timer = setTimeout(() => ctrl.abort(), 8000);
  let res;
  try {
    res = post
      ? await fetch('api.php?a=' + action, { method: 'POST', body, headers, credentials: 'same-origin', signal: ctrl.signal })
      : await fetch('api.php?a=' + action + '&' + body, { headers, credentials: 'same-origin', cache: 'no-store', signal: ctrl.signal });
  } finally {
    clearTimeout(timer);
  }
  let data = null;
  try { data = await res.json(); } catch (e) { /* not JSON */ }
  if (!res.ok || !data || data.error) throw new ApiErr((data && data.error) || 'generic');
  return data;
}

function showOffline(on) {
  const el = document.getElementById('offline');
  if (el) el.hidden = !on;
}

/** Polling has ended (page open too long): tell the user to reload. */
function showExpired() {
  showOffline(false);
  if (document.getElementById('expired')) return;
  const box = document.createElement('div');
  box.id = 'expired';
  box.className = 'overlay';
  box.innerHTML = `<div class="reveal-box"><div class="big-icon">💤</div><p class="big-msg">${esc(T('expired'))}</p>`
    + `<button type="button" class="big-btn">${esc(T('reload_btn'))}</button></div>`;
  box.querySelector('button').addEventListener('click', () => location.reload());
  document.body.appendChild(box);
}

/**
 * Calls fn about once a second (1 s + random 0–1 s, so not all devices hit
 * the server at the same moment); every 10 s while the tab is hidden.
 * Stops for good BOOT.pollMs after page load. Returns a function that polls right away.
 */
function startPolling(fn) {
  let timer = null, running = false, again = false, stopped = false;
  const deadline = Date.now() + (BOOT.pollMs || 4 * 3600 * 1000);
  async function tick() {
    if (stopped) return;
    if (Date.now() > deadline) {
      stopped = true;
      clearTimeout(timer);
      showExpired();
      return;
    }
    if (running) { again = true; return; }
    clearTimeout(timer);
    running = true;
    try {
      await fn();
      showOffline(false);
    } catch (e) {
      if (!(e instanceof ApiErr) || e.message === 'generic') showOffline(true);
      console.warn(e);
    }
    running = false;
    if (again) { again = false; tick(); return; }
    const delay = document.hidden ? 10000 : 1000 + Math.random() * 1000;
    timer = setTimeout(tick, Math.min(delay, Math.max(0, deadline - Date.now()) + 50));
  }
  document.addEventListener('visibilitychange', () => { if (!document.hidden) tick(); });
  tick();
  return tick;
}

/** What happened in a round, as a sentence (null when cards are hidden). */
function outcome(round) {
  const cards = Object.values(round.cards);
  if (cards.includes('?')) return null;
  const has = (c) => cards.includes(c);
  if (!has('T')) return T('out_peace');
  if (!has('F')) return T('out_nothing');
  if (has('C')) return T('out_caught');
  return T('out_stolen');
}

function cardFace(card, variant, label, cls = '') {
  return `<div class="card card-${card} ${cls}"><img src="${cardImg(card, variant)}" alt=""><span class="card-label">${esc(label)}</span></div>`;
}

/** Table with one line per round and one column per player. */
function boardTable(s, meId) {
  if (!s.rounds.length) return '';
  const ps = s.players;
  const meCls = (p) => (p.id === meId ? ' class="me"' : '');
  let h = `<h3>${esc(T('rounds_title'))}</h3><div class="table-wrap"><table class="board"><thead><tr><th></th>`;
  h += ps.map((p) => `<th${meCls(p)}>${esc(p.name)}</th>`).join('');
  h += '</tr></thead><tbody>';
  for (const r of s.rounds) {
    h += `<tr><th>${r.n}</th>`;
    for (const p of ps) {
      const card = r.cards[p.id];
      const pts = r.points[p.id];
      let cell;
      if (card === undefined) cell = '';
      else if (card === '?') cell = `<div class="mini back" title="${esc(T('secret'))}">?</div>`;
      else if (card === null) cell = `<div class="mini none">–</div><small>${esc(T('no_card'))}</small>`;
      else cell = `<img class="mini card-${card}" src="${cardImg(card, p.v[card], true)}" alt=""><small>${esc(T('card_' + card))}</small>`;
      if (pts !== null && pts !== undefined) {
        cell += `<span class="pts ${pts > 0 ? 'pos' : pts < 0 ? 'neg' : ''}">${fmtPts(pts)}</span>`;
      }
      h += `<td${meCls(p)}>${cell}</td>`;
    }
    h += '</tr>';
  }
  h += `<tr class="totals"><th>Σ</th>` + ps.map((p) => `<td${meCls(p)}>${p.total}</td>`).join('') + '</tr>';
  return h + '</tbody></table></div>';
}

function winnerIds(players) {
  if (!players.length) return [];
  const max = Math.max(...players.map((p) => p.total));
  return players.filter((p) => p.total === max).map((p) => p.id);
}

/** Ranked list of players with a bar for their points. */
function scoreList(s, meId, showWinners) {
  const sorted = [...s.players].sort((a, b) => b.total - a.total || a.name.localeCompare(b.name));
  const max = Math.max(1, ...sorted.map((p) => Math.abs(p.total)));
  const winners = showWinners ? winnerIds(s.players) : [];
  let h = `<h3>${esc(T('scores'))}</h3><ol class="scores">`;
  for (const p of sorted) {
    const cls = [p.id === meId ? 'me' : '', winners.includes(p.id) ? 'winner' : ''].join(' ');
    const w = Math.round((Math.max(0, p.total) / max) * 100);
    h += `<li class="${cls}"><span class="name">${winners.includes(p.id) ? '👑 ' : ''}${esc(p.name)}</span>`
      + `<span class="bar"><span style="width:${w}%"></span></span><span class="total">${p.total}</span></li>`;
  }
  return h + '</ol>';
}

/** The "game over" block: winners, or the class result in "live well" mode. */
function resultBlock(s, meId) {
  let h = `<div class="panel result"><h2 class="game-over">${esc(T('game_over'))}</h2>`;
  if (s.settings.goal === 'live') {
    const sum = s.players.reduce((a, p) => a + p.total, 0);
    const n = s.players.length * Math.max(1, s.rounds.length);
    h += `<p class="big-number">${esc(T('class_total', { n: sum }))}</p>`;
    h += `<p>${esc(T('class_avg', { n: (sum / n).toFixed(1) }))}</p>`;
  } else {
    const w = winnerIds(s.players);
    const names = s.players.filter((p) => w.includes(p.id)).map((p) => esc(p.name)).join(', ');
    if (meId && w.includes(meId)) h += `<p class="big-number">🏆 ${esc(T('you_won'))}</p>`;
    h += `<p class="winners">👑 ${esc(T(w.length > 1 ? 'winners' : 'winner'))}: <strong>${names}</strong></p>`;
  }
  return h + '</div>';
}

/** Cards of one round that turn over one after another. */
function revealCards(round, players, onlyId) {
  let h = '<div class="reveal-cards">';
  let i = 0;
  for (const p of players) {
    if (onlyId && p.id !== onlyId) continue;
    const card = round.cards[p.id];
    if (card === undefined || card === '?') continue;
    const pts = round.points[p.id];
    const front = card === null
      ? `<div class="card card-none"><span class="none-mark">–</span><span class="card-label">${esc(p.name)}</span></div>`
      : cardFace(card, p.v[card], p.name);
    h += `<div class="flip" style="--d:${i * 140}ms"><div class="flip-inner"><div class="flip-face flip-back"></div>`
      + `<div class="flip-face flip-front">${front}</div></div>`
      + (pts !== null && pts !== undefined ? `<span class="pts ${pts > 0 ? 'pos' : pts < 0 ? 'neg' : ''}">${fmtPts(pts)}</span>` : '')
      + '</div>';
    i++;
  }
  return i ? h + '</div>' : '';
}

let confettiFire = null;
function confettiBurst() {
  if (typeof confetti !== 'function') return;
  // own instance without a web worker (the default one needs a blob: worker,
  // which the Content-Security-Policy doesn't allow)
  confettiFire = confettiFire || confetti.create(null, { resize: true, useWorker: false });
  const end = Date.now() + 1500;
  (function frame() {
    confettiFire({ particleCount: 6, angle: 60, spread: 60, origin: { x: 0 } });
    confettiFire({ particleCount: 6, angle: 120, spread: 60, origin: { x: 1 } });
    if (Date.now() < end) requestAnimationFrame(frame);
  })();
}
