# Farmer, Thief, Cop – online version

A classroom version of the game: the teacher projects a QR code, the kids scan it with phones or tablets and play from there.

PHP + MySQL, no framework, no build step. The pages poll the server about once per second (no websockets), so it runs on ordinary shared LAMP hosting. All files, including fonts and libraries, are served from your own server: the game makes no requests to Google, CDNs or other third parties.

## Installation

1. Upload the folder to your web space, **into a subdirectory with a name that is hard to guess**, e.g. `/ftc-x7k2/`. The `tests/` folder is not needed.
2. Create a MySQL database and import `schema.sql`, for example with phpMyAdmin.
3. Copy `config.sample.php` to `config.php` and fill in:
   - the database credentials;
   - `APP_SECRET`, a random string of at least 32 characters.
   - The other settings are optional (see below).
4. Open `https://your-domain/ftc-x7k2/` and press **Start!**

Requirements:
- PHP 8.0 or newer, with the `pdo_mysql` and `mbstring` extensions.
- MySQL 5.7+ or MariaDB 10.3+.
- Apache with `.htaccess` support. With nginx, deny access to `inc/`, `tests/`, `*.sql` and `*.md` yourself.
- HTTPS is strongly recommended.

**Upgrading from the first version** (before November 10, 2026):
1. Import `upgrade_v2.sql`.
2. Make sure `APP_SECRET` is at least 32 characters long.
3. Optionally add the new settings from `config.sample.php` to your `config.php`. Without them, the defaults apply.

## Settings in `config.php`

| Setting | Default | Meaning |
|---|---|---|
| `BASE_URL` | `''` (automatic) | Public URL of the folder. Set it if the QR code points to a wrong address, e.g. behind a reverse proxy. |
| `POLL_HOURS` | `4` | Pages stop asking for updates this long after they were opened, and ask to be reloaded. This stops forgotten tabs from sending requests forever. |
| `DATA_RETENTION_HOURS` | `72` | Games older than this are deleted. A game link (classroom) is deleted with its players once it had no new game for this long. The cleanup runs when somebody opens the home page, at most every 10 minutes. |
| `RATE_LIMIT_CLASSROOMS` | `100` | New game links per IP address within `DATA_RETENTION_HOURS`. Restarts in an existing game link don't count. `0` = no limit. |
| `MAX_GAMES_PER_CLASSROOM` | `50` | Games (restarts) per game link. `0` = no limit. |
| `WARN_ROOT_INSTALL` | `true` | The home page shows a warning if the game is installed in the main directory of the web server. |

## How a session works

**Group size:** one game is for **3 to 6 players**. With fewer than 3, the cop makes no sense (somebody has to play farmer and thief). With more, it gets crowded. For a whole class, start one game per group, each in its own browser tab. Every group gets its own QR code.

1. **Teacher:** opens the home page, presses Start! and chooses the settings. They land on the **control panel**, which shows the QR code.
2. **Kids:** scan the code, type a name and wait in the lobby. Their names pop up on the teacher screen.
3. **Teacher:** presses **Go!** once everybody is in (at least 3). A 7th kid is told the game is full. The control panel then offers a link to start another game in a new tab.
4. **Each round:** every kid picks a card. When all have played, the cards flip over on every screen and the points are added.
   - The teacher screen shows who has already chosen, without showing which card.
   - **Don't wait any longer** ends a round for kids who are stuck. They get 0 points.
5. **End:** after the chosen number of rounds, the result is shown: the winner in "win" mode, or the class total in "live well" mode.
6. **Restart:** opens the settings again. The QR code stays the same and the kids stay joined, so you can play the next variant right away.

**The teacher link:** the address bar of the control panel shows only `host.php?c=…`, without the secret, so it's safe to project.
- The browser remembers the teacher until it is closed.
- To come back later or on another device, open the **teacher link** from the collapsed box at the bottom of the control panel. Keep it secret: anyone who has it can control the game.

## Game options

| Option | Effect |
|---|---|
| Cops allowed | Off: the cop card is not offered (variant "absence of police"). |
| Thieves steal everything | Thieves take all the points the farmers have collected so far, not only this round's harvest. If a cop is present, only the current harvest is at stake. |
| Anonymous mode | Kids see only their own cards and their own points per round, plus everybody's totals. The teacher screen hides the cards until the game is over. |
| Goal | "Win" crowns the player with the most points. "Live well" shows the class total and the average per player and round. |
| Number of rounds | 3–9. Nobody is told how many rounds there are, so nobody can plan a last-round steal. |
| Number of players | Optional, 3–6. It's only used to show "4 of 5 joined"; the teacher still decides when to start. |

## Languages

All texts are in `lang/<code>.json`, one file per language: English, German, French, Italian, Spanish, Portuguese, Russian, Arabic (right-to-left), simplified Chinese and Japanese.

- **Adding a language:** copy `en.json` to e.g. `nl.json` and translate the values. Keep the `{placeholders}`. `_name` is the name shown in the language menu, and `_dir` is `ltr` or `rtl`. The new language appears in the menu automatically.
- **Which language is shown:** the language chosen in the menu, otherwise the browser's language, otherwise English. The kids' QR link carries the teacher's language.
- **Fonts:** the Fredoka font covers Latin scripts. Russian, Arabic, Chinese and Japanese are shown in the device's system font.
- **Review:** the translations other than German and English were written by an AI. Have native speakers check them before using them with a class.

## Security and privacy

- **Links:** the kids' link contains `h`, the teacher link `k`. Both are derived from the class number and `APP_SECRET` (HMAC), so they can't be guessed or derived from each other.
- **Teacher authentication:**
  - The teacher key is moved from the link into a cookie, so it never stays in the address bar.
  - That cookie is HttpOnly and is deleted when the browser closes. On a shared school computer, the next person can't open the control panel.
- **Player authentication:** each kid gets a random token, stored in a cookie and in the browser tab.
- **HTTP headers:** a strict Content-Security-Policy allows only this server's own scripts, styles, fonts and images. Framing is forbidden (clickjacking), and no referrer is sent (the links contain secrets).
- **Requests from other websites:** these are refused (`Sec-Fetch-Site` check plus SameSite cookies).
- **Player names:** invisible and control characters are removed. All output is escaped.
- **Error messages:** PHP errors are logged, never shown.
- **Stored data:**
  - player names and game moves, deleted after `DATA_RETENTION_HOURS`;
  - for the rate limit, a keyed hash of the IP address, never the address itself.
  - Nothing is sent to third parties.

**Limitations you should know:**
- **Shared IP addresses:** schools often send all their devices through one IP address, so the rate limit counts the whole school together. Since every group of 3–6 needs its own game link, a school uses up the limit faster (a class of 24 needs 4–8 links). If a big school hits it, raise `RATE_LIMIT_CLASSROOMS`.
- **Reverse proxies:** behind a reverse proxy or a service like Cloudflare, every visitor appears with the proxy's address. The rate limit then applies to everybody together.
- **Open joining:** anyone with the kids' link can join with any name. That's in the nature of a QR-code game. The teacher can remove players.
- **Subdirectory name:** a hard-to-guess name only keeps automated scanners away. It doesn't protect against someone who knows the address.
- **Unsupported scripts:** names in scripts that the system fonts can't display show as boxes.

## Tips

- **Testing alone:** open the kids' link in at least 3 tabs. In each new tab, click "Not …? Join with another name" to create one more player.
- **A kid lost their seat** (for example on a new device): remove the old name on the teacher screen with ×. The kid can then join again with the same name. They'll play from the next game on.
- **Error 500 right after uploading:** some hosts don't allow `Options -Indexes` in `.htaccess`. Delete that line.

## Files

| File | Purpose |
|---|---|
| `index.php` | Home page (also triggers the cleanup of old data) |
| `setup.php` | Settings form (new game or restart) |
| `host.php` | Teacher control panel / projector view |
| `play.php` | Kid's page |
| `api.php` | JSON API the pages poll |
| `inc/lib.php` | Configuration, security, languages, scoring and game logic |
| `inc/layout.php` | Page frame, language menu, error page |
| `lang/` | Texts, one JSON file per language |
| `assets/` | CSS and JavaScript; `assets/vendor/` holds the bundled libraries and font (licenses in `LICENSES.md`) |
| `cards/` | Card illustrations: several variants per card, each kid gets their own |
| `schema.sql`, `upgrade_v2.sql` | Database tables (new installation / upgrade) |
| `tests/` | Docker-based tests (`sh tests/run.sh`). Not needed on the server |
