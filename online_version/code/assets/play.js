// Player page: join, choose cards, watch the results.
'use strict';
(function () {
  const { c, h } = BOOT;
  const KEY = 'ftc_t_' + c;
  const app = document.getElementById('app');

  // The player token lives in a cookie (survives closing the tab) and in
  // sessionStorage (so several tabs in one browser can be different players).
  let token = null;
  try { token = sessionStorage.getItem(KEY); } catch (e) { /* storage blocked */ }

  let state = null, lastJson = '';
  let selected = null, selectedRound = null, sending = false;
  let seenGame = null, seenRounds = 0, celebrated = null;

  // the token goes in a header, so it doesn't end up in server logs
  function call(action, params = {}, post = false) {
    return api(action, { c, h, ...params }, post, token ? { 'X-Player-Token': token } : {});
  }

  function saveToken(t) {
    token = t;
    try { t ? sessionStorage.setItem(KEY, t) : sessionStorage.removeItem(KEY); } catch (e) { /* ignore */ }
  }

  const pollNow = startPolling(async () => {
    let s;
    try {
      s = await call('state');
    } catch (e) {
      if (e.message === 'link') app.innerHTML = msgPanel('😕', T('err_link'));
      throw e;
    }
    if (!s.me && token) saveToken(null);   // removed by the teacher: forget the old token
    const json = JSON.stringify(s);
    if (json === lastJson) return;
    lastJson = json;
    state = s;
    render();
  });

  function refresh() { lastJson = ''; pollNow(); }

  function msgPanel(icon, text, extra = '') {
    return `<div class="panel center"><div class="big-icon">${icon}</div><p class="big-msg">${esc(text)}</p>${extra}</div>`;
  }

  // ------------------------------------------------------------ views

  function joinView() {
    const faces = ['F', 'T', 'C'].map((k, i) => cardFace(k, [2, 0, 1][i], T('card_' + k), 'tilt-' + k)).join('');
    return `<form id="join-form" class="panel join" autocomplete="off">
      <div class="hero-cards small">${faces}</div>
      <h2>${esc(T('join_title'))}</h2>
      <input name="name" maxlength="20" placeholder="${esc(T('your_name'))}" aria-label="${esc(T('your_name'))}" required>
      <p class="error" id="join-err" hidden></p>
      <button type="submit" class="big-btn">${esc(T('join_btn'))}</button>
    </form>`;
  }

  function notMe(s) {
    return `<p class="not-me"><a href="#" id="not-me">${esc(T('not_me', { name: s.me.name }))}</a></p>`;
  }

  function lobbyView(s) {
    const names = s.lobby || [];
    const exp = s.settings.expected;
    const missing = exp && names.length < exp;
    const count = exp ? T('joined_nm', { n: names.length, m: exp }) : T('joined_n', { n: names.length });
    return `<div class="panel center">
        <h2>${esc(T('hi', { name: s.me.name }))}</h2>
        <p class="big-msg">${esc(missing ? T('not_all_joined') : T('wait_start'))}</p>
        <div class="loader-dots"><span></span><span></span><span></span></div>
        <p class="muted">${esc(count)}</p>
        <div class="bubbles">${names.map((p) => `<span class="bubble${p.id === s.me.id ? ' me' : ''}">${esc(p.name)}</span>`).join('')}</div>
      </div>` + notMe(s);
  }

  function myTotal(s) {
    const me = s.players.find((p) => p.id === s.me.id);
    return me ? me.total : 0;
  }

  function statusBar(s) {
    return `<div class="status-bar"><span class="round-badge">${esc(T('round', { n: s.round }))}</span>`
      + `<span class="my-total" title="${esc(T('your_points'))}">⭐ ${myTotal(s)}</span></div>`;
  }

  function playingView(s) {
    if (selectedRound !== s.round) { selected = null; selectedRound = s.round; }
    let h = statusBar(s);
    const playedN = s.players.filter((p) => p.played).length;
    const progress = `<p class="muted center">${esc(T('played_count', { n: playedN, m: s.players.length }))}</p>`;
    if (!s.myCard) {
      const cards = s.settings.police ? ['F', 'T', 'C'] : ['F', 'T'];
      h += `<h2 class="center choose">${esc(T('choose'))}</h2><div class="hand n${cards.length}">`;
      h += cards.map((k) => `<button type="button" class="pick${selected === k ? ' selected' : ''}" data-card="${k}">${cardFace(k, s.me.v[k], T('card_' + k))}</button>`).join('');
      h += '</div>';
      h += `<button type="button" id="play-btn" class="big-btn play-btn"${selected && !sending ? '' : ' disabled'}>`
        + esc(selected ? T('play_btn', { card: T('card_' + selected) }) : T('choose')) + '</button>';
      h += progress;
    } else {
      h += `<div class="panel played center">${cardFace(s.myCard, s.me.v[s.myCard], T('card_' + s.myCard), 'played-card')}
        <p class="big-msg">${esc(T('you_played', { card: T('card_' + s.myCard) }))}</p>
        <div class="loader-dots"><span></span><span></span><span></span></div>
        <p class="muted">${esc(T('waiting_others'))} ${esc(T('played_count', { n: playedN, m: s.players.length }))}</p></div>`;
    }
    h += `<section class="panel">${scoreList(s, s.me.id, false)}</section>`;
    h += boardTable(s, s.me.id) ? `<section class="panel">${boardTable(s, s.me.id)}</section>` : '';
    return h;
  }

  function finishedView(s) {
    let h = resultBlock(s, s.me.id);
    h += `<p class="center muted">${esc(T('wait_restart'))}</p>`;
    h += `<section class="panel">${scoreList(s, s.me.id, s.settings.goal === 'win')}</section>`;
    h += `<section class="panel">${boardTable(s, s.me.id)}</section>`;
    return h;
  }

  function render() {
    const s = state;
    if (!s) return;
    if (!s.me) {
      if (!document.getElementById('join-form')) {
        app.innerHTML = joinView();
        const input = app.querySelector('input[name=name]');
        if (input) input.focus();
      }
      return;
    }
    switch (s.phase) {
      case 'lobby': app.innerHTML = lobbyView(s); break;
      case 'late': app.innerHTML = msgPanel('⏳', T('late_join')) + notMe(s); break;
      case 'playing': app.innerHTML = playingView(s); break;
      case 'finished': app.innerHTML = finishedView(s); break;
      default: app.innerHTML = msgPanel('⏳', T('wait_restart')) + notMe(s);
    }
    checkReveal(s);
    if (s.phase === 'finished' && celebrated !== s.game) {
      celebrated = s.game;
      const sum = s.players.reduce((a, p) => a + p.total, 0);
      const avg = sum / (s.players.length * Math.max(1, s.rounds.length));
      if (s.settings.goal === 'win' ? winnerIds(s.players).includes(s.me.id) : avg >= 7) setTimeout(confettiBurst, 600);
    }
  }

  // Show the cards of a round that just finished (not on first page load).
  function checkReveal(s) {
    if (s.phase !== 'playing' && s.phase !== 'finished') return;
    const n = s.rounds.length;
    if (seenGame !== s.game) { seenGame = s.game; seenRounds = n; return; }
    if (n <= seenRounds) return;
    seenRounds = n;
    const r = s.rounds[n - 1];
    const cards = revealCards(r, s.players, s.hidden ? s.me.id : null);
    if (!cards) return;
    const out = s.hidden ? null : outcome(r);
    document.querySelectorAll('.overlay').forEach((o) => o.remove());
    const ov = document.createElement('div');
    ov.className = 'overlay';
    ov.innerHTML = `<div class="reveal-box"><h2>${esc(T('reveal_title', { n: r.n }))}</h2>${cards}`
      + (out ? `<p class="outcome">${esc(out)}</p>` : '') + `<p class="tap">${esc(T('tap_close'))}</p></div>`;
    document.body.appendChild(ov);
    const close = () => ov.remove();
    ov.addEventListener('click', close);
    setTimeout(close, 8000 + 140 * s.players.length);
  }

  // ------------------------------------------------------------ actions

  app.addEventListener('submit', async (e) => {
    if (e.target.id !== 'join-form') return;
    e.preventDefault();
    const form = e.target;
    const err = form.querySelector('#join-err');
    const btn = form.querySelector('button');
    const name = form.querySelector('input[name=name]').value.trim();
    if (!name) { err.textContent = T('err_name_empty'); err.hidden = false; return; }
    btn.setAttribute('aria-busy', 'true');
    btn.disabled = true;
    try {
      const res = await api('join', { c, h, name }, true);
      saveToken(res.t);
      refresh();
    } catch (ex) {
      err.textContent = T('err_' + ex.message);
      err.hidden = false;
    } finally {
      btn.removeAttribute('aria-busy');
      btn.disabled = false;
    }
  });

  app.addEventListener('click', async (e) => {
    const pick = e.target.closest('.pick');
    if (pick) {
      selected = pick.dataset.card;
      render();
      return;
    }
    if (e.target.closest('#play-btn')) {
      if (!selected || sending) return;
      sending = true;
      const card = selected;
      render();
      try {
        await call('play', { card, round: state.round }, true);
        state.myCard = card;          // show it right away, the next poll confirms
      } catch (ex) {
        alert(T('err_' + ex.message));
      }
      sending = false;
      render();
      refresh();
      return;
    }
    if (e.target.closest('#not-me')) {
      e.preventDefault();
      try { await api('notme', { c, h }, true); } catch (ex) { /* ignore */ }
      saveToken(null);
      app.innerHTML = '';
      refresh();
    }
  });
})();
