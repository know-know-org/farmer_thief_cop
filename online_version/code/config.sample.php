<?php
// Copy this file to config.php and fill in your values.

const DB_HOST = 'localhost';
const DB_NAME = 'ftc';
const DB_USER = 'ftc';
const DB_PASS = 'change-me';

// A long random string (at least 32 characters). It protects the game links:
// without it nobody can guess the link of another class. Generate one e.g. with
//   php -r "echo bin2hex(random_bytes(32));"
// Changing it later invalidates all existing game links.
const APP_SECRET = 'replace-with-a-long-random-string';

// Optional: full public URL of this folder, e.g. 'https://example.org/ftc-x7k2'.
// Leave empty to detect it automatically.
const BASE_URL = '';

// Pages stop asking the server for updates this many hours after they were
// opened (so forgotten browser tabs don't keep sending requests forever).
const POLL_HOURS = 4;

// Games older than this are deleted, and so is a game link (classroom) once it
// had no new game for this long. Also the time window of the rate limit below.
const DATA_RETENTION_HOURS = 72;

// At most this many new game links (classrooms) per IP address within
// DATA_RETENTION_HOURS. Note: all devices of a school often share one IP address.
// 0 = no limit.
const RATE_LIMIT_CLASSROOMS = 100;

// At most this many games (restarts) per game link. 0 = no limit.
const MAX_GAMES_PER_CLASSROOM = 50;

// Installation in a subdirectory is highly recommended for reasons of security
// (e.g. https://example.org/ftc-x7k2/ instead of https://example.org/).
// The home page shows a warning when the game is installed in the main directory.
// Deactivate this warning at your own risk.
const WARN_ROOT_INSTALL = true;
