// Screenshots of all screens in headless Chrome, plus a check of the browser console
// (Content-Security-Policy violations, JavaScript errors).
// Usage: python3 -I demo.py e2e.py > demo.json
//        node --experimental-websocket shots.js demo.json <outDir>
const { spawn } = require('child_process');
const fs = require('fs');
const [, , demoFile, outDir] = process.argv;
const demo = JSON.parse(fs.readFileSync(demoFile, 'utf8'));
const B = 'http://localhost:8088/ftc/';
const ROOT = 'http://localhost:8089/';
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const keep = setInterval(() => {}, 1000);
const problems = [];

(async () => {
  const chrome = spawn('/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
    ['--headless=new', '--remote-debugging-port=9333', '--user-data-dir=' + outDir + '/profile', '--no-first-run', '--hide-scrollbars', 'about:blank'], { stdio: 'ignore' });
  let page;
  for (let i = 0; i < 40 && !page; i++) {
    try { page = (await (await fetch('http://localhost:9333/json')).json()).find((t) => t.type === 'page'); } catch (e) { await sleep(250); }
  }
  const ws = new WebSocket(page.webSocketDebuggerUrl);
  await new Promise((r) => ws.addEventListener('open', r));
  let id = 0; const pending = {};
  let current = '';
  ws.addEventListener('message', (ev) => {
    const m = JSON.parse(ev.data);
    if (m.id && pending[m.id]) { pending[m.id](m); delete pending[m.id]; return; }
    if (m.method === 'Log.entryAdded' && ['error', 'warning'].includes(m.params.entry.level)) {
      problems.push(`${current}: ${m.params.entry.source} ${m.params.entry.text}`);
    }
    if (m.method === 'Runtime.exceptionThrown') problems.push(`${current}: JS exception ${m.params.exceptionDetails.text} ${JSON.stringify(m.params.exceptionDetails.exception?.description || '')}`);
    if (m.method === 'Runtime.consoleAPICalled' && m.params.type === 'error') problems.push(`${current}: console.error ${JSON.stringify(m.params.args.map((a) => a.value || a.description))}`);
  });
  const send = (method, params = {}) => new Promise((r) => { const i = ++id; pending[i] = r; ws.send(JSON.stringify({ id: i, method, params })); });
  await send('Page.enable'); await send('Network.enable'); await send('Log.enable'); await send('Runtime.enable');

  async function capture(name, w, full) {
    let clip;
    if (full) {
      const m = await send('Page.getLayoutMetrics');
      clip = { x: 0, y: 0, width: w, height: Math.min(Math.ceil(m.result.cssContentSize.height), 4000), scale: 1 };
    }
    const r = await send('Page.captureScreenshot', { format: 'png', clip, captureBeyondViewport: !!full });
    fs.writeFileSync(`${outDir}/${name}.png`, Buffer.from(r.result.data, 'base64'));
    console.log('saved', name);
  }
  async function shot(name, url, { w = 390, h = 844, mobile = true, cookie, lang = 'en', full = true, wait = 3500, base = B, path = '/ftc/' } = {}) {
    current = name;
    await send('Network.clearBrowserCookies');
    await send('Network.setCookie', { name: 'lang', value: lang, domain: 'localhost', path });
    if (cookie) await send('Network.setCookie', { ...cookie, domain: 'localhost', path });
    await send('Emulation.setDeviceMetricsOverride', { width: w, height: h, deviceScaleFactor: 1, mobile });
    await send('Page.navigate', { url: base + url });
    await sleep(wait);
    await capture(name, w, full);
  }
  const post = (a, body) => fetch(B + 'api.php?a=' + a, { method: 'POST', body: new URLSearchParams(body) });
  const P = demo.playing, F = demo.finished, L = demo.lobby, V = demo.live;
  const desk = { w: 1280, h: 800, mobile: false };

  await shot('01_home_de', 'index.php', { lang: 'de' });
  await shot('02_setup_es', 'setup.php', { lang: 'es' });
  await shot('03_host_lobby_en', `host.php?c=${L.c}&k=${L.k}`, { ...desk });
  await shot('04_kid_join_zh', `play.php?c=${L.c}&h=${L.h}`, { lang: 'zh', full: false });
  await shot('05_kid_choose_ar', `play.php?c=${P.c}&h=${P.h}`, { lang: 'ar', cookie: { name: 'ftc_' + P.c, value: P.tokens.Ana } });
  await shot('06_kid_waiting_ru', `play.php?c=${P.c}&h=${P.h}`, { lang: 'ru', cookie: { name: 'ftc_' + P.c, value: P.tokens.Ben }, full: false });
  await shot('07_host_playing_ja', `host.php?c=${P.c}&k=${P.k}`, { ...desk, lang: 'ja', full: false });
  await shot('08_host_finished_ar', `host.php?c=${F.c}&k=${F.k}`, { ...desk, lang: 'ar' });
  await shot('09_kid_finished_it', `play.php?c=${F.c}&h=${F.h}`, { lang: 'it', cookie: { name: 'ftc_' + F.c, value: F.tokens.Ben } });
  await shot('10_host_live_pt', `host.php?c=${V.c}&k=${V.k}`, { ...desk, lang: 'pt', full: false });

  // live reveal: Ana's page is open (French) while the last three players play
  await shot('11_kid_before_fr', `play.php?c=${P.c}&h=${P.h}`, { lang: 'fr', cookie: { name: 'ftc_' + P.c, value: P.tokens.Ana }, full: false, wait: 2500 });
  for (const [n, card] of [['Ana', 'F'], ['Chiara', 'C'], ['Elif', 'T']]) await post('play', { c: P.c, h: P.h, t: P.tokens[n], card, round: 3 });
  current = '12_kid_reveal_fr';
  await sleep(3500);
  await capture('12_kid_reveal_fr', 390, false);

  // installed in the web root (port 8089): warning on the home page; polling stops after ~7 s
  await shot('13_root_home_en', 'index.php', { base: ROOT, path: '/', full: false });
  await shot('14_root_expired_de', `play.php?c=${P.c}&h=${P.h}`, { base: ROOT, path: '/', lang: 'de', cookie: { name: 'ftc_' + P.c, value: P.tokens.Ben }, full: false, wait: 10000 });

  console.log(problems.length ? 'BROWSER PROBLEMS:\n' + problems.join('\n') : 'browser console: no errors, no CSP violations');
  ws.close(); chrome.kill(); clearInterval(keep);
})().catch((e) => { console.error('ERR', e); process.exit(1); });
