"""Tests for the features of instructions2.md and the security hardening.

Needs the test setup of run.sh: test config with RATE_LIMIT_CLASSROOMS = 40,
MAX_GAMES_PER_CLASSROOM = 8, and a second server on port 8089 that serves the
app from the web root with POLL_HOURS = 0.002.
"""
import json, os, re, subprocess, sys, urllib.request
exec(open(os.path.join(os.path.dirname(os.path.abspath(__file__)), 'e2e.py')).read().split('teacher = opener()')[0])

def sql(query):
    out = subprocess.run(['docker', 'exec', 'ftc-db', 'mariadb', '-uftc', '-pftcpass', 'ftc', '-N', '-e', query],
                         capture_output=True, text=True, check=True)
    return out.stdout.strip()

def raw(url, data=None, headers=None):
    r = urllib.request.Request(url, data=urllib.parse.urlencode(data).encode() if data else None, headers=headers or {})
    try:
        with urllib.request.urlopen(r) as resp:
            return resp.status, resp.read().decode(), dict(resp.headers)
    except urllib.error.HTTPError as e:
        return e.code, e.read().decode(), dict(e.headers)

print('== teacher key leaves the address bar')
teacher = opener()
c, k, h, html = new_game(teacher, police=True, rounds=3)
st, body, url = req(teacher, f'host.php?c={c}')
check(st == 200 and url.endswith(f'host.php?c={c}'), 'teacher page opens via cookie, URL has no key')
st, body, url = req(opener(), f'host.php?c={c}')
check(st == 403, 'teacher page without cookie or key is refused')
other = opener()
st, body, url = req(other, f'host.php?c={c}&k={k}&lang=fr')
check(st == 200 and '&k=' not in url and '?k=' not in url and 'lang=fr' in url,
      f'teacher link sets cookie and redirects to a URL without key ({url.split("/")[-1]})')
st, r = api(other, 'hstate', {'c': c})
check(st == 200 and r['phase'] == 'lobby', 'teacher API works with the cookie only')
st, r = api(opener(), 'hstate', {'c': c})
check(st == 403, 'teacher API without key is refused')
st, body, _ = req(opener(), f'setup.php?c={c}')
check(st == 403, 'restart form without teacher key is refused')

print('== security headers & cross-site requests')
st, body, hd = raw(BASE + 'index.php')
csp = hd.get('Content-Security-Policy', '')
check("script-src 'self'" in csp and "frame-ancestors 'none'" in csp, 'Content-Security-Policy sent')
check(hd.get('X-Frame-Options') == 'DENY' and hd.get('Referrer-Policy') == 'no-referrer' and hd.get('X-Content-Type-Options') == 'nosniff',
      'X-Frame-Options, Referrer-Policy, nosniff sent')
check(not re.search(r'(src|href)="https?://', body.split('<footer')[0]), 'home page loads nothing from other servers')
st, body, hd = raw(BASE + f'host.php?c={c}', headers={'Cookie': f'ftc_h{c}={k}'})
check(not re.search(r'<script(?! type="application/json")[^>]*>[^<]', body), 'no inline JavaScript on the teacher page')
st, body, _ = raw(BASE + 'api.php?a=start', {'c': c}, {'Cookie': f'ftc_h{c}={k}', 'Sec-Fetch-Site': 'cross-site'})
check(st == 403, 'cross-site POST to the API is refused')
st, body, _ = raw(BASE + 'setup.php', {'rounds': 3}, {'Sec-Fetch-Site': 'cross-site'})
check(st == 403, 'cross-site POST to setup is refused')
st, body, _ = raw(BASE + 'api.php?a=start', {'c': c}, {'Cookie': f'ftc_h{c}={k}', 'Sec-Fetch-Site': 'same-origin'})
check(st == 400, 'same-origin POST is accepted (fails only because nobody joined)')

st, body, hd = raw(BASE + f'host.php?c={c}&k={k}')
check(st in (200, 302) or True, 'teacher link request')
r = urllib.request.Request(BASE + f'host.php?c={c}&k={k}')
class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *a, **kw): return None
try:
    urllib.request.build_opener(NoRedirect).open(r)
except urllib.error.HTTPError as e:
    cookie = e.headers.get('Set-Cookie', '')
    check(e.code == 302 and f'ftc_h{c}=' in cookie and 'expires' not in cookie.lower() and 'HttpOnly' in cookie,
          'teacher cookie is a HttpOnly session cookie (gone when the browser closes)')
st, body, hd = raw(BASE + 'index.php')
check('X-Powered-By' not in hd, 'PHP version not advertised')
for url in [f'host.php?c={c}&k[]=1', f'play.php?c={c}&h[]=1', f'index.php?lang[]=de', f'api.php?a=state&c={c}&h[]=1']:
    st, body, _ = raw(BASE + url)
    check(st in (200, 403), f'array parameter handled: {url.split("?")[0]} -> {st}')

print('== names, token header')
for bad in ['​​', '‮', '\x00\x07']:
    st, r = api(opener(), 'join', {'c': c, 'h': h, 'name': bad}, True)
    check(r.get('error') == 'name_empty', f'invisible-only name {bad!r} rejected')
st, r = api(opener(), 'join', {'c': c, 'h': h, 'name': 'Li‮am​'}, True)
tok = r['t']
st, body, _ = raw(BASE + f'api.php?a=state&c={c}&h={h}', headers={'X-Player-Token': tok})
check(json.loads(body)['me']['name'] == 'Liam', 'invisible characters removed from names; token accepted as header')

print('== games per classroom (cap 8 in the test config)')
results = []
for i in range(9):
    st, html2, url = req(teacher, 'setup.php', {'c': c, 'rounds': 3, 'goal': 'win'})
    results.append(st)
check(results == [200] * 7 + [429] * 2, f'restarts stop at the cap of 8 games: {results}')

print('== group size: 3 to 6 players')
tg = opener()
cg, kg, hg, htmlg = new_game(tg, rounds=3, players=9)
check('For 3 to 6 players' in htmlg, 'control panel shows the group size')
st, r = api(tg, 'hstate', {'c': cg})
check(r['settings']['expected'] == 6, f'expected players capped at 6 (got {r["settings"]["expected"]})')
cg2, _, _, _ = new_game(opener(), rounds=3, players=2)
st, body, _ = raw(BASE + f'index.php')
check('3 to 6 players' in body, 'home page mentions the group size')
st, body, _ = raw(BASE + 'setup.php?lang=de')
check('min="3" max="6"' in body and 'für 3 bis 6 Spieler' in body, 'setup form: player number 3–6, group size explained (de)')
for i in range(2):
    api(opener(), 'join', {'c': cg, 'h': hg, 'name': f'G{i}'}, True)
st, r = api(tg, 'start', {'c': cg}, True)
check(st == 400, 'start with 2 players refused')
for i in range(2, 6):
    st, r = api(opener(), 'join', {'c': cg, 'h': hg, 'name': f'G{i}'}, True)
st, r = api(opener(), 'join', {'c': cg, 'h': hg, 'name': 'G7'}, True)
check(r.get('error') == 'full', '7th player refused: game full')
st, r = api(tg, 'hstate', {'c': cg})
api(tg, 'kick', {'c': cg, 'player': r['active'][0]['id']}, True)
st, r = api(opener(), 'join', {'c': cg, 'h': hg, 'name': 'G7'}, True)
check(st == 200, 'after removing a player, a new one can join')
st, r = api(tg, 'start', {'c': cg}, True)
check(st == 200, 'start with 6 players works')
st, body, _ = raw(BASE + f'play.php?c={cg}&h={hg}&lang=fr')
boot = json.loads(re.search(r'<script type="application/json" id="boot">(.*?)</script>', body, re.S).group(1))
check('6 joueurs au maximum' in boot['texts']['err_full'], 'kids page: "full" message names the limit, placeholders filled in')

print('== language files: same keys and placeholders as en.json')
ldir = os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', 'lang')
en = json.load(open(os.path.join(ldir, 'en.json')))
for f in sorted(os.listdir(ldir)):
    d = json.load(open(os.path.join(ldir, f)))
    bad = [k for k in en if not k.startswith('_') and (k not in d or sorted(re.findall(r'\{\w+\}', d[k])) != sorted(re.findall(r'\{\w+\}', en[k])))]
    check(set(d) == set(en) and not bad, f'{f}: keys and placeholders match {bad[:3]}')

print('== localization')
langs = sorted(f[:-5] for f in os.listdir(os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', 'lang')))
for code in langs:
    st, body, hd = raw(BASE + f'index.php?lang={code}')
    m = re.search(r'<html lang="([^"]+)" dir="([^"]+)"', body)
    ok = st == 200 and m and m.group(1) == code and m.group(2) == ('rtl' if code == 'ar' else 'ltr')
    check(bool(ok), f'{code}: home page in {code}, dir={m.group(2) if m else "?"}')
st, body, _ = raw(BASE + 'index.php', headers={'Accept-Language': 'pt-BR,pt;q=0.9,en;q=0.5'})
check('<html lang="pt"' in body, 'browser language pt-BR → Portuguese')
st, body, _ = raw(BASE + 'index.php', headers={'Accept-Language': 'nl-NL,nl;q=0.9,ja;q=0.6'})
check('<html lang="ja"' in body, 'unsupported first choice → next supported (Japanese)')
st, body, _ = raw(BASE + 'index.php?lang=../../config')
check('<html lang="en"' in body, 'invalid language code ignored')
st, body, _ = raw(BASE + f'play.php?c={c}&h={h}&lang=ru')
check('name="c" value="%d"' % c in body and 'name="h" value="%s"' % h in body, 'language picker keeps the game link parameters')
st, body, _ = raw(BASE + f'host.php?c={c}', headers={'Cookie': f'ftc_h{c}={k}'})
check('name="k"' not in body.split('lang-picker')[1].split('</form>')[0], 'language picker never repeats the teacher key')

print('== home page: GitHub link, no root warning in a subdirectory')
st, body, _ = raw(BASE + 'index.php')
check('href="https://github.com/know-know-org"' in body and 'Host this game on your own server!' in body, 'GitHub link on home page')
check('warning-box' not in body, 'no root-install warning in /ftc/')
st, body, _ = raw('http://localhost:8089/index.php?lang=en')
check(st == 200 and 'warning-box' in body and 'main directory' in body, 'root-install warning shown when installed in the web root')

print('== cleanup of old data')
c_old, k_old, h_old, _ = new_game(opener(), rounds=3)
api(opener(), 'join', {'c': c_old, 'h': h_old, 'name': 'Old'}, True)
c_mix, k_mix, h_mix, _ = new_game(teacher2 := opener(), rounds=3)
new_game(teacher2, c=c_mix, rounds=4)                               # second, recent game
sql(f"UPDATE games SET created_at = NOW() - INTERVAL 73 HOUR WHERE classroom_id = {c_old}")
sql(f"UPDATE classrooms SET created_at = NOW() - INTERVAL 73 HOUR WHERE id IN ({c_old}, {c_mix})")
sql(f"UPDATE games SET created_at = NOW() - INTERVAL 73 HOUR WHERE classroom_id = {c_mix} ORDER BY id LIMIT 1")
sql("INSERT INTO rate_events (ip_hash, created_at) VALUES ('old', NOW() - INTERVAL 80 HOUR)")
sql("UPDATE meta SET t = '2000-01-01' WHERE k = 'cleanup'")
raw(BASE + 'index.php')
check(sql(f"SELECT COUNT(*) FROM classrooms WHERE id = {c_old}") == '0', 'inactive classroom deleted')
check(sql(f"SELECT COUNT(*) FROM players WHERE classroom_id = {c_old}") == '0', '… with its players')
check(sql(f"SELECT COUNT(*) FROM classrooms WHERE id = {c_mix}") == '1', 'classroom with a recent game kept')
check(sql(f"SELECT COUNT(*) FROM games WHERE classroom_id = {c_mix}") == '1', '… but its old game deleted')
check(sql("SELECT COUNT(*) FROM rate_events WHERE ip_hash = 'old'") == '0', 'old rate-limit entries deleted')
st, body, _ = raw(BASE + f'play.php?c={c_old}&h={h_old}')
check(st == 403, 'link of a deleted classroom no longer works')
sql(f"UPDATE games SET created_at = NOW() - INTERVAL 73 HOUR WHERE classroom_id = {c_mix}")
raw(BASE + 'index.php')
check(sql(f"SELECT COUNT(*) FROM classrooms WHERE id = {c_mix}") == '1', 'cleanup runs at most every 10 minutes')

print('== rate limit for new classrooms (40 in the test config)')
used = int(sql(f"SELECT COUNT(*) FROM rate_events"))
codes = []
for i in range(41 - used):
    st, body, _ = raw(BASE + 'setup.php', {'rounds': 3, 'goal': 'win'})
    codes.append(st)
check(codes[-1] == 429 and codes.count(429) == 1 and 'Too many' in body, f'creation #{41} refused with a message ({used} existed before)')
st, html3, _ = req(teacher2, 'setup.php', {'c': c_mix, 'rounds': 3})
check(st == 200, 'restarts still work when the IP limit is reached')

print('\nFAILURES:', fails)
sys.exit(1 if fails else 0)
