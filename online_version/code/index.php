<?php
declare(strict_types=1);
require __DIR__ . '/inc/lib.php';
require __DIR__ . '/inc/layout.php';

lang();

// Delete old games now and then (at most every 10 minutes). A database problem
// must not break the home page, so errors are only logged.
try {
    maybe_cleanup();
} catch (Throwable $e) {
    error_log('ftc cleanup: ' . $e);
}

// Installed in the main directory of the web server? (see WARN_ROOT_INSTALL in config.php)
$rootWarning = cfg('WARN_ROOT_INSTALL', true) && base_path() === '';

page_head(t('home_title'), 'home');
?>
<main class="container narrow">
  <?php if ($rootWarning): ?>
    <div class="warning-box" role="alert"><?= h(t('root_warning')) ?></div>
  <?php endif; ?>

  <div class="top-right"><?= lang_picker() ?></div>

  <h1 class="hero-title"><?= h(t('home_title')) ?></h1>

  <div class="hero-cards">
    <?php foreach (['F' => 2, 'T' => 0, 'C' => 1] as $card => $v): ?>
      <figure class="card card-<?= $card ?> tilt-<?= $card ?>">
        <img src="<?= card_img($card, $v) ?>" alt="<?= h(t('card_' . $card)) ?>">
        <figcaption class="card-label"><?= h(t('card_' . $card)) ?></figcaption>
      </figure>
    <?php endforeach; ?>
  </div>

  <p class="intro"><?= h(t('home_intro')) ?></p>

  <div class="start-wrap">
    <a href="setup.php" role="button" class="big-btn pulse"><?= h(t('start_btn')) ?></a>
  </div>

  <section class="rules">
    <?php foreach (['F', 'T', 'C'] as $card): ?>
      <div class="rule rule-<?= $card ?>">
        <strong><?= h(t('card_' . $card)) ?></strong>
        <span><?= h(t('rule_' . $card)) ?></span>
      </div>
    <?php endforeach; ?>
  </section>

  <section class="panel how">
    <h3><?= h(t('how_title')) ?></h3>
    <ol>
      <li><?= h(t('how_1')) ?></li>
      <li><?= h(t('how_2')) ?></li>
      <li><?= h(t('how_3')) ?></li>
    </ol>
    <p class="group-size"><?= h(t('group_size')) ?></p>
  </section>
</main>
<?php page_foot([], '<p class="github"><a href="https://github.com/know-know-org" rel="noopener">' . h(t('github_link')) . '</a></p>'); ?>
