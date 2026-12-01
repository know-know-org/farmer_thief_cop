<?php
declare(strict_types=1);
require __DIR__ . '/inc/lib.php';
require __DIR__ . '/inc/layout.php';

lang();
$c = (int)($_GET['c'] ?? 0);

// Opened with the teacher link (…&k=SECRET): remember the key in a cookie and
// reload without it, so the secret isn't visible in the address bar on the projector.
if (isset($_GET['k'])) {
    if (!valid_host($c, str_param('k'))) {
        error_page(t('err_link'), 403);
    }
    set_host_cookie($c);
    $q = $_GET;
    unset($q['k']);
    header('Location: host.php?' . http_build_query($q));
    exit;
}
if (!valid_host($c, request_host_key($c))) {
    error_page(t('err_host'), 403);
}
set_host_cookie($c);                              // keep the cookie alive while the page is used

page_head(t('app_name'), 'host');
?>
<main class="container wide">
  <header class="topbar">
    <h1 class="logo"><?= h(t('app_name')) ?></h1>
    <div class="topbar-right">
      <button id="qr-toggle" class="secondary outline small" hidden><?= h(t('show_qr')) ?></button>
      <a id="restart" href="setup.php?c=<?= $c ?>" role="button" class="secondary small"><?= h(t('restart')) ?></a>
      <?= lang_picker() ?>
    </div>
  </header>
  <div id="chips" class="chips"></div>
  <div id="offline" class="offline" hidden><?= h(t('offline')) ?></div>

  <section id="qr-panel" class="panel qr-panel">
    <div class="qr-box"><div id="qr"></div></div>
    <div class="qr-text">
      <h2><?= h(t('host_scan')) ?></h2>
      <p class="group-size"><?= h(t('host_size')) ?></p>
      <p><?= h(t('host_link')) ?></p>
      <p class="join-url"><code id="join-url"><?= h(join_url($c)) ?></code></p>
      <button id="copy" class="outline small" data-copy="join-url"><?= h(t('copy')) ?></button>
      <p class="hint"><?= h(t('host_bookmark')) ?></p>
    </div>
  </section>

  <div id="app"></div>

  <details class="teacher-link">
    <summary><?= h(t('teacher_link')) ?></summary>
    <p class="hint"><?= h(t('teacher_link_h')) ?></p>
    <p><code id="teacher-url"><?= h(teacher_url($c)) ?></code></p>
    <button class="outline small" data-copy="teacher-url"><?= h(t('copy')) ?></button>
  </details>
</main>
<?php
js_boot(['c' => $c, 'joinUrl' => join_url($c), 'minPlayers' => MIN_PLAYERS, 'maxPlayers' => MAX_PLAYERS]);
page_foot([
    'assets/vendor/qrcode.min.js',
    'assets/vendor/confetti.browser.min.js',
    'assets/common.js',
    'assets/host.js',
]);
