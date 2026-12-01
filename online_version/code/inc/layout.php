<?php
declare(strict_types=1);

/** Shows a friendly error page for unexpected errors (details go to the server log only). */
set_exception_handler(function (Throwable $e) {
    error_log('ftc: ' . $e);
    if ($e instanceof ApiError) {
        error_page(t('err_' . $e->getMessage()), $e->status);
    }
    error_page(t('err_generic'), 500);
});

function page_head(string $title, string $bodyClass = ''): void
{
    send_security_headers();
    $v = ASSET_VERSION;
    ?>
<!doctype html>
<html lang="<?= h(lang()) ?>" dir="<?= lang_dir() ?>" data-theme="light">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex">
<title><?= h($title) ?></title>
<link rel="icon" href="cards/farmer_0_s.jpg">
<link rel="stylesheet" href="assets/vendor/pico.min.css?v=<?= $v ?>">
<link rel="stylesheet" href="assets/vendor/fonts/fredoka.css?v=<?= $v ?>">
<link rel="stylesheet" href="assets/style.css?v=<?= $v ?>">
</head>
<body class="<?= h($bodyClass) ?>">
<?php
}

/** Language pulldown. Keeps the other query parameters (except the teacher key k). */
function lang_picker(): string
{
    $hidden = '';
    foreach ($_GET as $key => $value) {
        if ($key === 'lang' || $key === 'k' || !is_string($key) || !is_string($value)) {
            continue;
        }
        $hidden .= '<input type="hidden" name="' . h($key) . '" value="' . h($value) . '">';
    }
    $options = '';
    foreach (languages() as $code => $name) {
        $options .= '<option value="' . h($code) . '"' . ($code === lang() ? ' selected' : '') . '>' . h($name) . '</option>';
    }
    return '<form class="lang-picker" method="get">' . $hidden
        . '<select name="lang" aria-label="' . h(t('language')) . '" title="' . h(t('language')) . '">' . $options . '</select>'
        . '<noscript><button type="submit" class="small">OK</button></noscript></form>';
}

/** Hands the texts of the current language and page data to the JavaScript (as data, not code). */
function js_boot(array $data): void
{
    $data['texts'] = js_dict();
    $data['pollMs'] = (int)round((float)cfg('POLL_HOURS', 4) * 3600 * 1000);
    $flags = JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
    echo '<script type="application/json" id="boot">' . json_encode($data, $flags) . "</script>\n";
}

function page_foot(array $scripts = [], string $extra = ''): void
{
    echo '<footer class="site-foot">' . $extra . '<p>' . h(t('license')) . '</p></footer>' . "\n";
    foreach (array_merge(['assets/ui.js'], $scripts) as $s) {
        echo '<script src="' . h($s) . '?v=' . ASSET_VERSION . '"></script>' . "\n";
    }
    echo "</body>\n</html>\n";
}

function error_page(string $msg, int $status = 404): void
{
    if (!headers_sent()) {
        http_response_code($status);
    }
    page_head(t('app_name'));
    echo '<main class="container narrow"><div class="panel center"><h2>😕</h2><p>' . h($msg) . '</p><a href="index.php" role="button">' . h(t('app_name')) . '</a></div></main>';
    page_foot();
    exit;
}
