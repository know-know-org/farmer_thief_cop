// Teacher page: QR code, lobby, live dashboard for the projector.
'use strict';
(function () {
  const { c, joinUrl } = BOOT;   // the teacher key travels in a cookie, not in the page
  const app = document.getElementById('app');
  const qrPanel = document.getElementById('qr-panel');
  const qrToggle = document.getElementById('qr-toggle');
  const chips = document.getElementById('chips');

  let state = null, lastJson = '';
  let qrOpen = false;                    // QR shown during a game (toggle button)
  let seenGame = null, seenRounds = 0, celebrated = null;

  // ------------------------------------------------------------ QR code & link

  if (typeof QRCode === 'function') {
    new QRCode(document.getElementById('qr'), {
      text: joinUrl, width: 320, height: 320, correctLevel: QRCode.CorrectLevel.M,
    });
  }

  document.querySelectorAll('[data-copy]').forEach((btn) => btn.addEventListener('click', async () => {
    const src = document.getElementById(btn.dataset.copy);
    try {
      await navigator.clipboard.writeText(src.textContent);
    } catch (ex) {
      const r = document.createRange();
      r.selectNodeContents(src);
      getSelection().removeAllRanges();
      getSelection().addRange(r);
      document.execCommand('copy');
    }
    btn.textContent = T('copied');
    setTimeout(() => { btn.textContent = T('copy'); }, 1500);
  }));

  qrToggle.addEventListener('click', () => { qrOpen = !qrOpen; layout(); });

  document.getElementById('restart').addEventListener('click', (e) => {
    if (state && state.phase === 'playing' && !confirm(T('restart_q'))) e.preventDefault();
  });

  // ------------------------------------------------------------ polling

  const pollNow = startPolling(async () => {
    const s = await api('hstate', { c });
    const json = JSON.stringify(s);
    if (json === lastJson) return;
    lastJson = json;
    state = s;
    render();
  });

  function refresh() { lastJson = ''; pollNow(); }

  function layout() {
    const lobby = !state || state.phase === 'lobby' || state.phase === 'none';
    qrPanel.hidden = !(lobby || qrOpen);
    qrPanel.classList.toggle('compact', !lobby);
    qrToggle.hidden = lobby;
    qrToggle.textContent = T(qrOpen ? 'hide_qr' : 'show_qr');
  }

  // ------------------------------------------------------------ views

  function chipsView(st) {
    const list = [
      st.police ? T('set_police_on') : T('set_police_off'),
      st.steal ? T('set_steal') : T('set_steal_off'),
      st.anonymous ? T('set_anon') : T('set_open'),
      st.goal === 'live' ? T('set_goal_live') : T('set_goal_win'),
    ];
    return list.map((x) => `<span class="chip">${esc(x)}</span>`).join('');
  }

  function kickBtn(p) {
    return `<button type="button" class="kick" data-kick="${p.id}" data-name="${esc(p.name)}" title="${esc(T('remove'))}" aria-label="${esc(T('remove'))}">×</button>`;
  }

  function lobbyView(s) {
    const n = s.active.length;
    const exp = s.settings ? s.settings.expected : null;
    let h = `<section class="panel"><h2>${esc(exp ? T('joined_nm', { n, m: exp }) : T('joined_n', { n }))}</h2>`;
    h += n
      ? `<div class="bubbles big">${s.active.map((p) => `<span class="bubble pop"><span class="dot${p.online ? ' on' : ''}"></span>${esc(p.name)}${kickBtn(p)}</span>`).join('')}</div>`
      : `<p class="muted">${esc(T('nobody_yet'))}</p>`;
    if (n >= BOOT.maxPlayers) {
      h += `<p class="full-note">${esc(T('host_full'))} <a href="setup.php" target="_blank" rel="noopener">${esc(T('new_game_tab'))}</a></p>`;
    }
    h += `<div class="center"><button type="button" id="go" class="big-btn"${n < BOOT.minPlayers ? ' disabled' : ''}>${esc(T('host_go'))}</button>`;
    if (n < BOOT.minPlayers) h += `<p class="muted">${esc(T('host_go_min'))}</p>`;
    return h + '</div></section>';
  }

  function statusView(s) {
    const played = s.players.filter((p) => p.played).length;
    let h = `<section class="panel status"><div class="status-head"><span class="round-big">${esc(T('round', { n: s.round }))}</span>`
      + `<span class="progress-text">${esc(T('played_count', { n: played, m: s.players.length }))}</span></div>`
      + `<progress value="${played}" max="${s.players.length || 1}"></progress><div class="tiles">`;
    for (const p of s.players) {
      h += `<div class="tile${p.played ? ' done' : ''}"><span class="dot${p.online ? ' on' : ''}"></span>`
        + `<span class="name">${esc(p.name)}</span><span class="state">${p.played ? '✓' : '…'}</span>${kickBtn(p)}</div>`;
    }
    h += `</div><div class="center"><button type="button" id="skip" class="outline secondary">${esc(T('skip'))}</button></div>`;
    if (s.waiting && s.waiting.length) {
      h += `<p class="muted">${esc(T('waiting_next'))} ${s.waiting.map((p) => esc(p.name)).join(', ')}</p>`;
    }
    return h + '</section>';
  }

  function lastRoundView(s, animate) {
    if (!s.rounds.length) return '';
    const r = s.rounds[s.rounds.length - 1];
    let cards = revealCards(r, s.players, null);
    if (!cards) return '';
    if (!animate) cards = cards.replace('class="reveal-cards"', 'class="reveal-cards static"');
    const out = outcome(r);
    return `<section class="panel last-round"><h2>${esc(T('reveal_title', { n: r.n }))}</h2>${cards}`
      + (out ? `<p class="outcome">${esc(out)}</p>` : '') + '</section>';
  }

  function render() {
    const s = state;
    layout();
    if (s.settings) chips.innerHTML = chipsView(s.settings);

    // animate the reveal only when a round has just finished
    let animate = false;
    if (s.phase === 'playing' || s.phase === 'finished') {
      if (seenGame !== s.game) { seenGame = s.game; seenRounds = s.rounds.length; }
      else if (s.rounds.length > seenRounds) { seenRounds = s.rounds.length; animate = true; }
    }

    let h = '';
    if (s.phase === 'lobby' || s.phase === 'none') {
      h = lobbyView(s);
    } else if (s.phase === 'playing') {
      h = statusView(s) + lastRoundView(s, animate)
        + `<div class="grid-2"><section class="panel">${scoreList(s, null, false)}</section>`
        + (s.rounds.length ? `<section class="panel">${boardTable(s, null)}</section>` : '') + '</div>';
    } else if (s.phase === 'finished') {
      h = resultBlock(s, null) + lastRoundView(s, animate)
        + `<div class="grid-2"><section class="panel">${scoreList(s, null, s.settings.goal === 'win')}</section>`
        + `<section class="panel">${boardTable(s, null)}</section></div>`;
      if (celebrated !== s.game) { celebrated = s.game; setTimeout(confettiBurst, 800); }
    }
    app.innerHTML = h;
  }

  // ------------------------------------------------------------ actions

  async function act(action, params = {}) {
    try {
      await api(action, { c, ...params }, true);
    } catch (ex) {
      alert(T(action === 'start' ? 'host_go_min' : 'err_' + ex.message));
    }
    refresh();
  }

  app.addEventListener('click', (e) => {
    const kick = e.target.closest('[data-kick]');
    if (kick) {
      if (confirm(T('kick_q', { name: kick.dataset.name }))) act('kick', { player: kick.dataset.kick });
      return;
    }
    if (e.target.closest('#go')) { e.target.closest('#go').disabled = true; act('start'); return; }
    if (e.target.closest('#skip') && confirm(T('skip_q'))) act('skip');
  });
})();
