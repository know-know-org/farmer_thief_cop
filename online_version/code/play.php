<?php
declare(strict_types=1);
require __DIR__ . '/inc/lib.php';
require __DIR__ . '/inc/layout.php';

lang();
$c = (int)($_GET['c'] ?? 0);
$h = str_param('h');
if (!valid_join($c, $h)) {
    error_page(t('err_link'), 403);
}

page_head(t('app_name'), 'play');
?>
<main class="container narrow">
  <header class="topbar">
    <h1 class="logo"><?= h(t('app_name')) ?></h1>
    <?= lang_picker() ?>
  </header>
  <div id="offline" class="offline" hidden><?= h(t('offline')) ?></div>
  <div id="app"><div class="panel center"><span aria-busy="true"></span></div></div>
</main>
<?php
js_boot(['c' => $c, 'h' => $h]);
page_foot([
    'assets/vendor/confetti.browser.min.js',
    'assets/common.js',
    'assets/play.js',
]);
