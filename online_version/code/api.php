<?php
// JSON API used by the player page (play.js) and the teacher page (host.js).
//   Player: state (GET), join, play, notme (POST) – authenticated with c + h (+ player token)
//   Teacher: hstate (GET), start, skip, kick (POST) – authenticated with c + teacher key
//            (cookie set by host.php, or parameter k)
declare(strict_types=1);
require __DIR__ . '/inc/lib.php';

send_security_headers();
reject_cross_site_post();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function param(string $key): string
{
    $v = $_POST[$key] ?? $_GET[$key] ?? '';
    return is_string($v) ? $v : '';
}

function out(array $data): void
{
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function require_post(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        throw new ApiError('state', 405);
    }
}

function is_participant(int $gid, int $pid): bool
{
    return (bool)q('SELECT 1 FROM game_players WHERE game_id = ? AND player_id = ?', [$gid, $pid])->fetchColumn();
}

// ---------------------------------------------------------------- player

function kid_state(int $c): array
{
    $me = current_player($c);
    if (!$me) {
        return ['me' => null];
    }
    $pid = (int)$me['id'];
    q('UPDATE players SET last_seen = NOW() WHERE id = ? AND (last_seen IS NULL OR last_seen < NOW() - INTERVAL 3 SECOND)', [$pid]);

    $out = [
        'me' => [
            'id'   => $pid,
            'name' => $me['name'],
            'v'    => ['F' => (int)$me['v_farmer'], 'T' => (int)$me['v_thief'], 'C' => (int)$me['v_cop']],
        ],
    ];
    $g = current_game($c);
    if (!$g) {
        return $out + ['phase' => 'none'];
    }
    $out += ['phase' => $g['status'], 'game' => (int)$g['id'], 'settings' => settings_public($g, false)];

    if ($g['status'] === 'lobby') {
        $out['lobby'] = array_map(fn($p) => ['id' => $p['id'], 'name' => $p['name']], active_players($c));
        return $out;
    }
    if (!is_participant((int)$g['id'], $pid)) {
        $out['phase'] = 'late';
        return $out;
    }
    $b = board($g, $pid);
    foreach ($b['players'] as &$p) {
        unset($p['online']);
    }
    unset($p);
    $card = q('SELECT card FROM moves WHERE game_id = ? AND rnd = ? AND player_id = ? AND points IS NULL', [(int)$g['id'], (int)$g['current_round'], $pid])->fetch();
    $out['myCard'] = $card ? $card['card'] : null;
    return $out + $b;
}

function kid_join(int $c): array
{
    $name = clean_name(param('name'));
    if ($name === '') {
        throw new ApiError('name_empty');
    }
    $token = bin2hex(random_bytes(16));
    tx(function () use ($c, $name, $token) {
        q('SELECT id FROM classrooms WHERE id = ? FOR UPDATE', [$c]);   // one join at a time per class
        // the column collation is case-insensitive, so "Lea" and "lea" count as the same name
        if (q('SELECT 1 FROM players WHERE classroom_id = ? AND active = 1 AND name = ?', [$c, $name])->fetchColumn()) {
            throw new ApiError('name_taken');
        }
        if ((int)q('SELECT COUNT(*) FROM players WHERE classroom_id = ? AND active = 1', [$c])->fetchColumn() >= MAX_PLAYERS) {
            throw new ApiError('full');
        }
        q(
            'INSERT INTO players (classroom_id, name, token, v_farmer, v_thief, v_cop, last_seen) VALUES (?, ?, ?, ?, ?, ?, NOW())',
            [$c, $name, $token, random_int(0, CARD_VARIANTS['F'] - 1), random_int(0, CARD_VARIANTS['T'] - 1), random_int(0, CARD_VARIANTS['C'] - 1)]
        );
    });
    set_player_cookie($c, $token, time() + retention_hours() * 3600);
    return ['ok' => true, 't' => $token];
}

function kid_play(int $c): array
{
    $me = current_player($c);
    if (!$me) {
        throw new ApiError('not_player', 403);
    }
    $card = param('card');
    $round = (int)param('round');
    if (!in_array($card, ['F', 'T', 'C'], true)) {
        throw new ApiError('card');
    }
    tx(function () use ($c, $me, $card, $round) {
        $g = current_game($c, true);
        if (!$g || $g['status'] !== 'playing' || (int)$g['current_round'] !== $round) {
            throw new ApiError('round');
        }
        if ($card === 'C' && !$g['police_allowed']) {
            throw new ApiError('card');
        }
        if (!is_participant((int)$g['id'], (int)$me['id'])) {
            throw new ApiError('not_player', 403);
        }
        // INSERT IGNORE: a card can't be changed once played
        q('INSERT IGNORE INTO moves (game_id, rnd, player_id, card) VALUES (?, ?, ?, ?)', [(int)$g['id'], $round, (int)$me['id'], $card]);
        resolve_if_complete($g);
    });
    return ['ok' => true];
}

// ---------------------------------------------------------------- teacher

function host_state(int $c): array
{
    $g = current_game($c);
    $active = active_players($c);
    if (!$g) {
        return ['phase' => 'none', 'active' => $active];
    }
    $out = ['phase' => $g['status'], 'game' => (int)$g['id'], 'settings' => settings_public($g, true), 'active' => $active];
    if ($g['status'] === 'lobby') {
        return $out;
    }
    $b = board($g, null);
    $inGame = array_column($b['players'], 'id');
    $out['waiting'] = array_values(array_filter($active, fn($p) => !in_array($p['id'], $inGame, true)));
    return $out + $b;
}

function host_start(int $c): array
{
    tx(function () use ($c) {
        $g = current_game($c, true);
        if (!$g || $g['status'] !== 'lobby') {
            throw new ApiError('state');
        }
        $ids = array_column(active_players($c), 'id');
        if (count($ids) < MIN_PLAYERS) {
            throw new ApiError('state');
        }
        $ins = db()->prepare('INSERT IGNORE INTO game_players (game_id, player_id) VALUES (?, ?)');
        foreach ($ids as $pid) {
            $ins->execute([(int)$g['id'], $pid]);
        }
        q("UPDATE games SET status = 'playing', current_round = 1 WHERE id = ?", [(int)$g['id']]);
    });
    return ['ok' => true];
}

function host_skip(int $c): array
{
    tx(function () use ($c) {
        $g = current_game($c, true);
        if (!$g || $g['status'] !== 'playing') {
            throw new ApiError('state');
        }
        $gid = (int)$g['id'];
        q(
            'INSERT IGNORE INTO moves (game_id, rnd, player_id, card)
             SELECT ?, ?, player_id, NULL FROM game_players WHERE game_id = ?',
            [$gid, (int)$g['current_round'], $gid]
        );
        resolve_if_complete($g);
    });
    return ['ok' => true];
}

function host_kick(int $c): array
{
    $pid = (int)param('player');
    tx(function () use ($c, $pid) {
        $g = current_game($c, true);
        q('UPDATE players SET active = 0 WHERE id = ? AND classroom_id = ?', [$pid, $c]);
        if ($g && $g['status'] !== 'finished') {
            q('DELETE FROM game_players WHERE game_id = ? AND player_id = ?', [(int)$g['id'], $pid]);
            q('DELETE FROM moves WHERE game_id = ? AND player_id = ?', [(int)$g['id'], $pid]);
            resolve_if_complete($g);          // the removed player may have been the last one missing
        }
    });
    return ['ok' => true];
}

// ---------------------------------------------------------------- router

try {
    $action = $_GET['a'] ?? '';
    $c = (int)param('c');

    if (in_array($action, ['state', 'join', 'play', 'notme'], true)) {
        if (!valid_join($c, param('h'))) {
            throw new ApiError('link', 403);
        }
        switch ($action) {
            case 'state':
                out(kid_state($c));
            case 'join':
                require_post();
                out(kid_join($c));
            case 'play':
                require_post();
                out(kid_play($c));
            case 'notme':
                require_post();
                set_player_cookie($c, '', time() - 3600);
                out(['ok' => true]);
        }
    }

    if (in_array($action, ['hstate', 'start', 'skip', 'kick'], true)) {
        if (!valid_host($c, request_host_key($c))) {
            throw new ApiError('link', 403);
        }
        if ($action === 'hstate') {
            out(host_state($c));
        }
        require_post();
        switch ($action) {
            case 'start':
                out(host_start($c));
            case 'skip':
                out(host_skip($c));
            case 'kick':
                out(host_kick($c));
        }
    }

    throw new ApiError('state', 404);
} catch (ApiError $e) {
    http_response_code($e->status);
    echo json_encode(['error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('ftc api: ' . $e);
    http_response_code(500);
    echo json_encode(['error' => 'generic']);
}
