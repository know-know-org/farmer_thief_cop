#!/bin/sh
# Runs the app in Docker (PHP 8.0 + MariaDB 10.6) and executes the tests.
# Usage: sh online_version/tests/run.sh   – Docker Desktop must be running.
# Afterwards: app in a subdirectory at http://localhost:8088/ftc/
#             app in the web root   at http://localhost:8089/  (polling stops after ~7 s)
# Remove everything: docker rm -f ftc-web ftc-root ftc-db && docker network rm ftc-net
set -e
T="$(cd "$(dirname "$0")" && pwd)"
APP="$(dirname "$T")"
W="${TMPDIR:-/tmp}/ftc-www"

docker network create ftc-net >/dev/null 2>&1 || true
docker start ftc-db >/dev/null 2>&1 || docker run -d --name ftc-db --network ftc-net \
  -e MARIADB_ROOT_PASSWORD=root -e MARIADB_DATABASE=ftc -e MARIADB_USER=ftc -e MARIADB_PASSWORD=ftcpass mariadb:10.6 >/dev/null
docker image inspect ftc-php >/dev/null 2>&1 || docker build -q -t ftc-php "$T" >/dev/null

# serve a copy of the app with the test config (keeps the real folder clean)
mkdir -p "$W"
rsync -a --delete --exclude config.php --exclude tests "$APP/" "$W/"
cp "$T/config.php" "$W/config.php"
docker rm -f ftc-web ftc-root >/dev/null 2>&1 || true
docker run -d --name ftc-web --network ftc-net -p 8088:80 -v "$W":/var/www/html/ftc ftc-php >/dev/null
docker run -d --name ftc-root --network ftc-net -p 8089:80 -v "$W":/var/www/html \
  -v "$T/config_root.php":/var/www/html/config.php:ro ftc-php >/dev/null

# fresh database
until docker exec ftc-db mariadb -uftc -pftcpass ftc -e 'select 1' >/dev/null 2>&1; do sleep 1; done
docker exec ftc-db mariadb -uftc -pftcpass ftc -e 'DROP TABLE IF EXISTS moves, game_players, players, games, classrooms, rate_events, meta'
docker exec -i ftc-db mariadb -uftc -pftcpass ftc < "$APP/schema.sql"
sleep 1

python3 -I "$T/e2e.py"
python3 -I "$T/race.py"
python3 -I "$T/features.py"
echo "PHP warnings/errors in log: $(docker logs ftc-web 2>&1 | grep -cE 'PHP (Warning|Notice|Fatal|Deprecated)|ftc( api|:| cleanup)' || true)"
