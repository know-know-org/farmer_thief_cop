<?php
declare(strict_types=1);
require __DIR__ . '/inc/lib.php';
require __DIR__ . '/inc/layout.php';

lang();
reject_cross_site_post();

// Without c: a brand-new classroom. With c: restart in an existing classroom (same QR code);
// the teacher key comes from the cookie set by host.php.
$c = (int)($_POST['c'] ?? $_GET['c'] ?? 0);
if ($c !== 0 && !valid_host($c, request_host_key($c))) {
    error_page(t('err_host'), 403);
}
$error = null;

$s = ['police' => true, 'steal' => false, 'anonymous' => false, 'goal' => 'win', 'rounds' => 6, 'players' => null];
if ($c !== 0 && ($g = current_game($c))) {
    $s = [
        'police'    => (bool)$g['police_allowed'],
        'steal'     => (bool)$g['steal_wealth'],
        'anonymous' => (bool)$g['anonymous'],
        'goal'      => $g['goal'],
        'rounds'    => (int)$g['rounds'],
        'players'   => $g['expected_players'] !== null ? (int)$g['expected_players'] : null,
    ];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $players = (int)($_POST['players'] ?? 0);
    $s = [
        'police'    => isset($_POST['police']),
        'steal'     => isset($_POST['steal']),
        'anonymous' => isset($_POST['anonymous']),
        'goal'      => ($_POST['goal'] ?? '') === 'live' ? 'live' : 'win',
        'rounds'    => max(3, min(9, (int)($_POST['rounds'] ?? 6))),
        'players'   => $players >= MIN_PLAYERS ? min($players, MAX_PLAYERS) : null,
    ];
    try {
        $c = tx(function () use ($c, $s) {
            if ($c === 0) {
                rate_limit_new_classroom();
                q('INSERT INTO classrooms () VALUES ()');
                $c = (int)db()->lastInsertId();
            }
            create_game($c, $s);
            return $c;
        });
        set_host_cookie($c);
        header('Location: host.php?c=' . $c);
        exit;
    } catch (ApiError $e) {
        http_response_code($e->status);
        $error = t('err_' . $e->getMessage());
    }
}

page_head(t('setup_title') . ' · ' . t('app_name'), 'setup');
?>
<main class="container narrow">
  <div class="top-right"><?= lang_picker() ?></div>
  <h1 class="page-title"><?= h(t('setup_title')) ?></h1>
  <p class="group-size center"><?= h(t('group_size')) ?></p>
  <?php if ($error !== null): ?>
    <div class="warning-box" role="alert"><?= h($error) ?></div>
  <?php endif; ?>

  <form method="post" class="panel setup-form">
    <?php if ($c !== 0): ?>
      <input type="hidden" name="c" value="<?= $c ?>">
    <?php endif; ?>

    <?php foreach (['police' => 'opt_police', 'steal' => 'opt_steal', 'anonymous' => 'opt_anon'] as $name => $key): ?>
      <label class="switch-row">
        <input type="checkbox" role="switch" name="<?= $name ?>" <?= $s[$name] ? 'checked' : '' ?>>
        <span>
          <strong><?= h(t($key)) ?></strong>
          <small><?= h(t($key . '_h')) ?></small>
        </span>
      </label>
    <?php endforeach; ?>

    <fieldset>
      <legend><strong><?= h(t('opt_goal')) ?></strong></legend>
      <?php foreach (['win', 'live'] as $goal): ?>
        <label class="radio-row">
          <input type="radio" name="goal" value="<?= $goal ?>" <?= $s['goal'] === $goal ? 'checked' : '' ?>>
          <?= h(t('goal_' . $goal)) ?>
        </label>
      <?php endforeach; ?>
    </fieldset>

    <fieldset>
      <legend><strong><?= h(t('opt_rounds')) ?></strong></legend>
      <div class="pills">
        <?php for ($n = 3; $n <= 9; $n++): ?>
          <label class="pill">
            <input type="radio" name="rounds" value="<?= $n ?>" <?= $s['rounds'] === $n ? 'checked' : '' ?>>
            <span><?= $n ?></span>
          </label>
        <?php endfor; ?>
      </div>
      <small><?= h(t('opt_rounds_h')) ?></small>
    </fieldset>

    <label>
      <strong><?= h(t('opt_players')) ?></strong>
      <input type="number" name="players" min="<?= MIN_PLAYERS ?>" max="<?= MAX_PLAYERS ?>" inputmode="numeric"
             value="<?= $s['players'] !== null ? (int)$s['players'] : '' ?>" placeholder="–">
      <small><?= h(t('opt_players_h')) ?></small>
    </label>

    <button type="submit" class="big-btn"><?= h(t('create_btn')) ?></button>
    <?php if ($c !== 0): ?>
      <a href="host.php?c=<?= $c ?>" class="secondary back-link"><?= h(t('back')) ?></a>
    <?php endif; ?>
  </form>
</main>
<?php page_foot(); ?>
