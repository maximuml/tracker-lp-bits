#!/usr/bin/env bash
# Pre-release E2E pack (wave-2 formalization of the 2026-12 ad-hoc harness):
# functional flows + 4-theme screenshot matrix + supplementary probes +
# self-contained HTML report with embedded full-page screenshots.
#
# Prereqs: docker stack up, BrowserExtendedSeeder applied (30 users/30+
# torrents with mediainfo), security.iv=no, sysop/TestPass2026 admin.
#
#   bash tests/browser/e2e-prerelease-run.sh
#
# Output: /tmp/e2e/results.json + /tmp/e2e/shots/*.png + /tmp/e2e/report.html
set -u
cd "$(dirname "$0")"
mkdir -p /tmp/e2e/shots
rm -f /tmp/e2e/results.json

settheme() {
  local RPW
  RPW=$(grep REDIS_PASSWORD ../../.env | cut -d= -f2 | tr -d '"' | tr -d "'")
  docker exec -i nexusphp-mysql sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" nexusphp' 2>/dev/null <<SQL
UPDATE users SET stylesheet=$1, theme='$2' WHERE id=1;
SQL
  docker exec nexusphp-redis redis-cli -a "$RPW" FLUSHDB >/dev/null 2>&1
}

echo "== functional pass (unshatter-light)"
settheme 5 light
MODE=functional node e2e-prerelease.cjs

for combo in "5 light unshatter-light" "5 dark unshatter-dark" "4 light classic-light" "4 dark classic-dark"; do
  set -- $combo
  echo "== matrix: $3"
  settheme "$1" "$2"
  MODE=matrix COMBO="$3" node e2e-prerelease.cjs
done

echo "== supplementary probes"
node e2e-supplement.cjs

echo "== report"
node e2e-report.cjs
echo "DONE — /tmp/e2e/report.html"
