"""End-to-end test of the online game through its HTTP API."""
import json, re, urllib.request, urllib.parse, urllib.error, http.cookiejar

BASE = 'http://localhost:8088/ftc/'
fails = 0

def check(cond, msg):
    global fails
    print(('  ok  ' if cond else '  FAIL ') + msg)
    if not cond:
        fails += 1

def opener():
    return urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))

def req(op, path, data=None):
    body = urllib.parse.urlencode(data).encode() if data is not None else None
    try:
        r = op.open(BASE + path, body)
        return r.status, r.read().decode(), r.geturl()
    except urllib.error.HTTPError as e:
        return e.code, e.read().decode(), None

def api(op, action, params, post=False):
    if post:
        st, body, _ = req(op, 'api.php?a=' + action, params)
    else:
        st, body, _ = req(op, 'api.php?a=' + action + '&' + urllib.parse.urlencode(params))
    try:
        return st, json.loads(body)
    except ValueError:
        print('NON-JSON', st, body[:500])
        raise

def new_game(op, c=None, k=None, **s):
    form = {'goal': s.get('goal', 'win'), 'rounds': s.get('rounds', 3)}
    for f in ('police', 'steal', 'anonymous'):
        if s.get(f):
            form[f] = 'on'
    if 'players' in s:
        form['players'] = s['players']
    if c:
        form.update(c=c)        # restart: the teacher key comes from the cookie in op
    st, html, url = req(op, 'setup.php', form)
    c = int(re.search(r'host\.php\?c=(\d+)$', url).group(1))
    k = re.search(r'host\.php\?c=\d+&amp;k=([0-9a-f]+)', html).group(1)   # from the "teacher link" box
    j = re.search(r'play\.php\?c=\d+&amp;h=([0-9a-f]+)', html)
    return c, k, j.group(1), html

teacher = opener()

print('== base game: 3 players, cops allowed, 3 rounds')
c, k, h, html = new_game(teacher, police=True, rounds=3, players=4)
check('Scan' in html or 'Scannen' in html, 'host page renders with QR section')
kids = {}
for name in ['Ana', 'Ben', 'Cy']:
    op = opener()
    st, r = api(op, 'join', {'c': c, 'h': h, 'name': name}, True)
    check(st == 200 and len(r.get('t', '')) == 32, f'{name} joins')
    kids[name] = (op, r['t'])
st, r = api(opener(), 'join', {'c': c, 'h': h, 'name': ' ana '}, True)
check(r.get('error') == 'name_taken', 'duplicate name (other case, spaces) rejected')
st, r = api(opener(), 'join', {'c': c, 'h': h, 'name': '   '}, True)
check(r.get('error') == 'name_empty', 'empty name rejected')
st, r = api(opener(), 'state', {'c': c, 'h': 'deadbeefdeadbeef'})
check(st == 403 and r.get('error') == 'link', 'wrong join hash rejected')
st, r = api(opener(), 'hstate', {'c': c, 'k': h})
check(st == 403, 'join hash does not work as teacher key')

op, t = kids['Ana']
st, r = api(op, 'state', {'c': c, 'h': h})          # cookie only
check(r['me']['name'] == 'Ana' and r['phase'] == 'lobby', 'kid recognized by cookie, sees lobby')
check(len(r['lobby']) == 3 and r['settings']['expected'] == 4, 'lobby lists 3 players, expected 4')
check('rounds' not in r['settings'], 'kids are not told the number of rounds')

st, r = api(teacher, 'start', {'c': c, 'k': k}, True)
check(r.get('ok'), 'teacher starts the game')
st, r = api(teacher, 'start', {'c': c, 'k': k}, True)
check(r.get('error') == 'state', 'cannot start twice')

late = opener()
api(late, 'join', {'c': c, 'h': h, 'name': 'Dan'}, True)
st, r = api(late, 'state', {'c': c, 'h': h})
check(r['phase'] == 'late', 'late joiner waits for next game')

def play(name, card, rnd):
    op, t = kids[name]
    return api(op, 'play', {'c': c, 'h': h, 't': t, 'card': card, 'round': rnd}, True)

# round 1: F, F, T -> thieves get 20
play('Ana', 'F', 1); play('Ben', 'F', 1)
st, r = play('Ana', 'T', 1)
check(r.get('ok'), 'second play accepted silently (INSERT IGNORE)')
st, r = api(kids['Ana'][0], 'state', {'c': c, 'h': h, 't': kids['Ana'][1]})
check(r['myCard'] == 'F', 'card cannot be changed after playing')
st, r = api(teacher, 'hstate', {'c': c, 'k': k})
check([p['played'] for p in r['players']] == [True, True, False], 'teacher sees who has played')
check(r['rounds'] == [], 'no cards visible before round ends')
play('Cy', 'T', 1)
st, r = api(teacher, 'hstate', {'c': c, 'k': k})
pts = {p['name']: p['total'] for p in r['players']}
check(pts == {'Ana': 0, 'Ben': 0, 'Cy': 20}, f'round 1 F,F,T -> {pts}')
check(r['round'] == 2, 'round advanced to 2')
check([w['name'] for w in r['waiting']] == ['Dan'], 'teacher sees Dan waiting for next game')

# round 2: F, C, T -> farmer 5, cop 5, thief 0
st, r = play('Ana', 'F', 1)
check(r.get('error') == 'round', 'playing an old round rejected')
play('Ana', 'F', 2); play('Ben', 'C', 2); play('Cy', 'T', 2)
# round 3: C, F, F with skip for Cy -> farmer 10 each (no thief), cop 0
play('Ana', 'C', 3); play('Ben', 'F', 3)
st, r = api(teacher, 'skip', {'c': c, 'k': k}, True)
check(r.get('ok'), 'teacher skips Cy in round 3')
st, r = api(teacher, 'hstate', {'c': c, 'k': k})
pts = {p['name']: p['total'] for p in r['players']}
check(pts == {'Ana': 5, 'Ben': 15, 'Cy': 20}, f'totals after 3 rounds -> {pts}')
check(r['phase'] == 'finished', 'game finished after 3 rounds')
cy = [p['id'] for p in r['players'] if p['name'] == 'Cy'][0]
check(r['rounds'][2]['cards'][str(cy)] is None, 'skipped player shows as no card')

print('== restart: same link, players stay, no cops, steal everything, anonymous')
c2, k2, h2, _ = new_game(teacher, c=c, k=k, rounds=3, steal=True, anonymous=True)
check((c2, k2, h2) == (c, k, h), 'restart keeps the same links')
st, r = api(kids['Ana'][0], 'state', {'c': c, 'h': h, 't': kids['Ana'][1]})
check(r['phase'] == 'lobby' and len(r['lobby']) == 4, 'kids are back in the lobby (Dan included)')
st, r = api(teacher, 'kick', {'c': c, 'k': k, 'player': [p['id'] for p in r['lobby'] if p['name'] == 'Dan'][0]}, True)
st, r = api(late, 'state', {'c': c, 'h': h})
check(r['me'] is None, 'removed player is logged out')
api(teacher, 'start', {'c': c, 'k': k}, True)
st, r = play('Ana', 'C', 1)
check(r.get('error') == 'card', 'cop card refused when police not allowed')
# round 1: F,F,F -> 10 each; round 2: F,T,F -> Ana 0... thief takes wealth
for n in ['Ana', 'Ben', 'Cy']:
    play(n, 'F', 1)
play('Ana', 'T', 2); play('Ben', 'F', 2); play('Cy', 'F', 2)
st, r = api(teacher, 'hstate', {'c': c, 'k': k})
pts = {p['name']: p['total'] for p in r['players']}
check(pts == {'Ana': 50, 'Ben': 0, 'Cy': 0}, f'steal-everything: thief takes savings -> {pts}')
check(all(v == '?' for rd in r['rounds'] for v in rd['cards'].values()), 'anonymous: teacher sees no cards during game')
st, r = api(kids['Ben'][0], 'state', {'c': c, 'h': h, 't': kids['Ben'][1]})
ben = r['me']['id']
cards = r['rounds'][1]['cards']
check(cards[str(ben)] == 'F' and sum(v == '?' for v in cards.values()) == 2, 'anonymous: kid sees only own card')
check(r['rounds'][1]['points'][str(ben)] == -10, 'kid sees own (negative) points')
# kick Cy mid round 3 after Ana and Ben played -> round resolves
play('Ana', 'F', 3); play('Ben', 'F', 3)
api(teacher, 'kick', {'c': c, 'k': k, 'player': [p['id'] for p in api(teacher, 'hstate', {'c': c, 'k': k})[1]['players'] if p['name'] == 'Cy'][0]}, True)
st, r = api(teacher, 'hstate', {'c': c, 'k': k})
check(r['phase'] == 'finished' and len(r['players']) == 2, 'kicking the last missing player finishes the round')
check(all(v != '?' for rd in r['rounds'] for v in rd['cards'].values()), 'anonymous: teacher sees all cards at the end')

print('== pages')
for page in ['index.php', 'index.php?lang=de', 'setup.php', f'host.php?c={c}&k={k}', f'play.php?c={c}&h={h}']:
    st, body, _ = req(opener(), page)
    php_error = re.search(r'(Warning|Fatal error|Deprecated|Notice)</b>:|on line <b>\d+', body)
    check(st == 200 and not php_error, f'{page} -> {st}')
for page in [f'host.php?c={c}&k=00', f'play.php?c={c}&h=00', f'host.php?c=999&k={k}']:
    st, body, _ = req(opener(), page)
    check(st == 403, f'{page} -> {st} (bad key)')

print('\nFAILURES:', fails)
