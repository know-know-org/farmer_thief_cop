<?php
// Test configuration (Docker). Low limits so the tests can reach them.
const DB_HOST = 'ftc-db';
const DB_NAME = 'ftc';
const DB_USER = 'ftc';
const DB_PASS = 'ftcpass';
const APP_SECRET = 'test-secret-0123456789abcdef0123456789abcdef';
const BASE_URL = '';
const POLL_HOURS = 4;
const DATA_RETENTION_HOURS = 72;
const RATE_LIMIT_CLASSROOMS = 40;
const MAX_GAMES_PER_CLASSROOM = 8;
const WARN_ROOT_INSTALL = true;
