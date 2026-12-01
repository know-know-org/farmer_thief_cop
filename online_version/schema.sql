-- Farmer, Thief, Cop – database schema (MySQL 5.7+ / MariaDB 10.3+)
-- Import once, e.g. with phpMyAdmin or:  mysql -u USER -p DBNAME < schema.sql

-- A classroom is what the QR code points to. It stays the same when the
-- teacher restarts with new settings; every restart creates a new game.
CREATE TABLE IF NOT EXISTS classrooms (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  current_game_id INT UNSIGNED NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS games (
  id               INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  classroom_id     INT UNSIGNED NOT NULL,
  police_allowed   TINYINT(1) NOT NULL DEFAULT 1,
  steal_wealth     TINYINT(1) NOT NULL DEFAULT 0,
  anonymous        TINYINT(1) NOT NULL DEFAULT 0,
  goal             VARCHAR(8) NOT NULL DEFAULT 'win',      -- 'win' or 'live'
  rounds           TINYINT UNSIGNED NOT NULL DEFAULT 6,
  expected_players SMALLINT UNSIGNED NULL,
  status           VARCHAR(10) NOT NULL DEFAULT 'lobby',   -- lobby, playing, finished
  current_round    TINYINT UNSIGNED NOT NULL DEFAULT 0,
  created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_games_classroom (classroom_id),
  KEY idx_games_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Players belong to a classroom, so they stay joined across restarts.
CREATE TABLE IF NOT EXISTS players (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  classroom_id INT UNSIGNED NOT NULL,
  name         VARCHAR(40) NOT NULL,
  token        CHAR(32) NOT NULL,
  v_farmer     TINYINT UNSIGNED NOT NULL DEFAULT 0,  -- which card illustration this player gets
  v_thief      TINYINT UNSIGNED NOT NULL DEFAULT 0,
  v_cop        TINYINT UNSIGNED NOT NULL DEFAULT 0,
  active       TINYINT(1) NOT NULL DEFAULT 1,        -- 0 = removed by the teacher
  last_seen    DATETIME NULL,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_players_token (token),
  KEY idx_players_classroom (classroom_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Who takes part in a game (fixed when the teacher presses "Go").
CREATE TABLE IF NOT EXISTS game_players (
  game_id   INT UNSIGNED NOT NULL,
  player_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (game_id, player_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per player and round. card NULL = did not play (teacher skipped).
-- points NULL = round not finished yet.
CREATE TABLE IF NOT EXISTS moves (
  game_id    INT UNSIGNED NOT NULL,
  rnd        TINYINT UNSIGNED NOT NULL,
  player_id  INT UNSIGNED NOT NULL,
  card       CHAR(1) NULL,
  points     INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (game_id, rnd, player_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Rate limit: one row per newly created classroom. The IP address is stored
-- only as a keyed hash. Rows are deleted after DATA_RETENTION_HOURS.
CREATE TABLE IF NOT EXISTS rate_events (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  ip_hash    CHAR(32) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_rate_ip (ip_hash, created_at),
  KEY idx_rate_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Small key/time store, e.g. when old data was last cleaned up.
CREATE TABLE IF NOT EXISTS meta (
  k VARCHAR(32) NOT NULL PRIMARY KEY,
  t DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
