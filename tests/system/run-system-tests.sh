#!/usr/bin/env bash
set -euo pipefail

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$REPO_ROOT"

USE_SUDO_DOCKER="${USE_SUDO_DOCKER:-0}"
DOCKER=(docker)
if [[ "$USE_SUDO_DOCKER" == "1" ]]; then
  DOCKER=(sudo docker)
fi

IMAGE_TAG="codeception-system-test:php82"

# Strip ANSI escape sequences for anchored OK-line matching.
strip_ansi() {
  sed -E 's/\x1B\[[0-9;]*[[:alpha:]]//g' "$1"
}

# Allowed skipped scenarios in codecept-main progress output (PHPUnit 11 gate).
CODECEPT_MAIN_ALLOWED_SKIP_RE='^S ErrorExpectationsCest: Expect (notice|warning|error|deprecation) works '

assert_strict_ok_output() {
  local label="$1"
  local stripped="$2"
  local ec="$3"
  local is_codecept_main="${4:-0}"

  if grep -qE '^(PHP )?Warning:' "$stripped"; then
    echo "FAIL ${label}: Warning in output" >&2
    return 1
  fi
  if grep -qE '^(PHP )?Deprecated:' "$stripped"; then
    echo "FAIL ${label}: Deprecated in output" >&2
    return 1
  fi
  if [[ "$ec" -ne 0 ]]; then
    echo "FAIL ${label}: non-zero exit ${ec}" >&2
    return 1
  fi
  if grep -qE '^FAILURES!|^ERRORS!|^WARNINGS!' "$stripped"; then
    echo "FAIL ${label}: defect banner in output" >&2
    return 1
  fi
  if [[ "$is_codecept_main" == "1" ]]; then
    if grep -qE '^OK, but incomplete, skipped, or useless tests!' "$stripped"; then
      echo "FAIL ${label}: skip-summary footer not allowed" >&2
      return 1
    fi
    if grep -qE '^Tests: [0-9]+, Assertions: [0-9]+, Skipped:' "$stripped"; then
      echo "FAIL ${label}: skip-summary Tests line not allowed" >&2
      return 1
    fi
    local skip_lines bad_skip
    skip_lines="$(grep -E '^S ' "$stripped" || true)"
    if [[ -n "$skip_lines" ]]; then
      bad_skip="$(printf '%s\n' "$skip_lines" | grep -vE "${CODECEPT_MAIN_ALLOWED_SKIP_RE}" || true)"
      if [[ -n "$bad_skip" ]]; then
        echo "FAIL ${label}: unexpected skipped test(s)" >&2
        printf '%s\n' "$bad_skip" >&2
        return 1
      fi
    fi
  fi
  if ! grep -qE '^OK \([0-9]+ tests?, [0-9]+ assertions?\)$' "$stripped"; then
    echo "FAIL ${label}: missing anchored OK line (exit ${ec})" >&2
    return 1
  fi
  grep -E '^OK \([0-9]+ tests?, [0-9]+ assertions?\)$' "$stripped"
  return 0
}

run_in_container() {
  export COMPOSER_ALLOW_SUPERUSER=1
  export COMPOSER_ROOT_VERSION="${COMPOSER_ROOT_VERSION:-5.3.99}"
  export COMPOSER_PREFER_STABLE="${COMPOSER_PREFER_STABLE:-1}"
  export COLUMNS="${COLUMNS:-120}"
  export XDEBUG_MODE="${XDEBUG_MODE:-coverage}"

  strict_run() {
    local label="$1"
    local is_codecept_main=0
    if [[ "$label" == "codecept-main" ]]; then
      is_codecept_main=1
    fi
    shift
    local outfile stripped
    outfile="$(mktemp)"
    stripped="$(mktemp)"
    set +e
    "$@" >"$outfile" 2>&1
    local ec=$?
    set -e
    strip_ansi "$outfile" >"$stripped"
    if ! assert_strict_ok_output "$label" "$stripped" "$ec" "$is_codecept_main"; then
      cat "$outfile" >&2
      rm -f "$outfile" "$stripped"
      exit 1
    fi
    rm -f "$outfile" "$stripped"
  }

  echo "== composer update =="
  composer update --no-interaction --no-progress --ansi

  echo "== pin check (expect success) =="
  php tests/system/check-pins.php

  echo "== pin check negative (expect failure) =="
  cp vendor/composer/installed.php vendor/composer/installed.php.bak-pin-demo
  php <<'PHP'
<?php
$f = 'vendor/composer/installed.php';
$c = file_get_contents($f);
$wrong = str_repeat('0', 40);
$c2 = preg_replace(
    "/('codeception\\/module-asserts'\\s*=>\\s*array\\(.*?\\x27reference\\x27\\s*=>\\s*\\x27)[a-f0-9]{40}/is",
    '${1}' . $wrong,
    $c,
    1,
    $count
);
if ($count !== 1) {
    fwrite(STDERR, "Could not inject wrong SHA for demo (count={$count})\n");
    exit(2);
}
file_put_contents($f, $c2);
PHP
  set +e
  php tests/system/check-pins.php >/tmp/pin-check-wrong.out 2>&1
  pin_demo_ec=$?
  set -e
  if [[ "$pin_demo_ec" -eq 0 ]]; then
    echo "FAIL: pin check should have failed with wrong SHA" >&2
    cat /tmp/pin-check-wrong.out >&2
    mv vendor/composer/installed.php.bak-pin-demo vendor/composer/installed.php
    exit 1
  fi
  echo "Pin check correctly failed with exit ${pin_demo_ec}"
  mv vendor/composer/installed.php.bak-pin-demo vendor/composer/installed.php
  php tests/system/check-pins.php

  echo "== composer audit =="
  composer audit --no-interaction --abandoned=report | tee /tmp/composer-audit.out
  audit_ec=${PIPESTATUS[0]}
  if [[ "$audit_ec" -ne 0 ]]; then
    echo "composer audit failed with exit ${audit_ec}" >&2
    exit "$audit_ec"
  fi

  echo "== consumer phpunit suite =="
  strict_run consumer-phpunit vendor/bin/phpunit --colors=never -c tests/phpunit/phpunit.xml.dist

  echo "== strict OK gate demo (skip-summary must fail) =="
  demo_gate="$(mktemp)"
  demo_stripped="$(mktemp)"
  cat >"$demo_gate" <<'EOF'
OK, but incomplete, skipped, or useless tests!
Tests: 557, Assertions: 1688, Skipped: 4.
EOF
  strip_ansi "$demo_gate" >"$demo_stripped"
  if assert_strict_ok_output codecept-main-demo "$demo_stripped" 0 1 2>/dev/null; then
    echo "FAIL: strict gate should reject skip-summary footer" >&2
    rm -f "$demo_gate" "$demo_stripped"
    exit 1
  fi
  rm -f "$demo_gate" "$demo_stripped"
  echo "strict OK gate demo: rejected skip-summary footer"

  echo "== codecept cli,unit,coverage =="
  php -d pcov.directory="${REPO_ROOT}/tests/data/app" -S 127.0.0.1:8008 -t tests/data/app >/tmp/php8008.log 2>&1 &
  srv8008=$!
  cleanup() {
    kill "$srv8008" 2>/dev/null || true
    wait "$srv8008" 2>/dev/null || true
  }
  trap cleanup EXIT
  sleep 1
  php codecept build --no-ansi
  strict_run codecept-main php codecept run cli,unit,coverage --no-ansi --env COVERAGE=1 \
    -x error_expectations_phpunit_legacy

  echo "== module-asserts =="
  strict_run module-asserts php codecept run --no-ansi -c vendor/codeception/module-asserts/

  echo "== module-filesystem =="
  strict_run module-filesystem php codecept run --no-ansi -c vendor/codeception/module-filesystem/

  echo "== module-db sqlite =="
  strict_run module-db-sqlite php codecept run --no-ansi -c vendor/codeception/module-db/ unit :Sqlite

  echo "== module-phpbrowser =="
  (
    cd vendor/codeception/module-phpbrowser
    php -S 127.0.0.1:8000 -t tests/data/app >/tmp/mphp8000.log 2>&1 &
    p0=$!
    php -S 127.0.0.1:8010 -t tests/data/rest >/tmp/mphp8010.log 2>&1 &
    p1=$!
    sleep 1
    set +e
    php ../../../codecept run --no-ansi tests/unit/Codeception/Module/PhpBrowserTest.php >"$REPO_ROOT/tmp-phpbrowser.out" 2>&1
    ec=$?
    set -e
    kill "$p0" "$p1" 2>/dev/null || true
    wait "$p0" 2>/dev/null || true
    wait "$p1" 2>/dev/null || true
    stripped="$(mktemp)"
    strip_ansi "$REPO_ROOT/tmp-phpbrowser.out" >"$stripped"
    if ! assert_strict_ok_output module-phpbrowser "$stripped" "$ec" 0; then
      cat "$REPO_ROOT/tmp-phpbrowser.out" >&2
      rm -f "$stripped"
      exit 1
    fi
    rm -f "$stripped"
  )

  echo "== system cluster phpunit =="
  strict_run system-cluster vendor/bin/phpunit --colors=never -c tests/system/phpunit.xml.dist

  echo "== module-webdriver unit =="
  strict_run module-webdriver-unit php codecept run --no-ansi -c vendor/codeception/module-webdriver/ unit

  echo "== module-webdriver web chromedriver =="
  php -S 127.0.0.1:8000 -t vendor/codeception/module-webdriver/tests/data/app >/tmp/wdapp.log 2>&1 &
  wdapp=$!
  chromedriver --port=9515 --allowed-ips=127.0.0.1 --allowed-origins='*' --url-base=/wd/hub >/tmp/chromedriver.log 2>&1 &
  wd=$!
  sleep 2
  set +e
  php codecept run --no-ansi -c vendor/codeception/module-webdriver/ web --env chromedriver \
    -o 'modules: config: WebDriver: capabilities: {"goog:chromeOptions": {"args": ["--headless=new", "--disable-gpu", "--no-sandbox", "--disable-dev-shm-usage"], "binary": "/usr/bin/chromium"}}' \
    >"$REPO_ROOT/tmp-wdweb.out" 2>&1
  wdec=$?
  set -e
  kill "$wd" "$wdapp" 2>/dev/null || true
  wait "$wd" 2>/dev/null || true
  wait "$wdapp" 2>/dev/null || true
  wd_stripped="$(mktemp)"
  strip_ansi "$REPO_ROOT/tmp-wdweb.out" >"$wd_stripped"
  if ! assert_strict_ok_output module-webdriver-web "$wd_stripped" "$wdec" 0; then
    cat "$REPO_ROOT/tmp-wdweb.out" >&2
    rm -f "$wd_stripped"
    exit 1
  fi
  rm -f "$wd_stripped"

  echo "All system test steps completed."
}

if [[ "${CODECEPTION_SYSTEM_IN_CONTAINER:-}" == "1" ]]; then
  run_in_container
  exit 0
fi

echo "Building digest-pinned image ${IMAGE_TAG}..."
"${DOCKER[@]}" build -f tests/system/Dockerfile -t "$IMAGE_TAG" tests/system

echo "Running system tests inside container..."
set +e
"${DOCKER[@]}" run --rm \
  -e CODECEPTION_SYSTEM_IN_CONTAINER=1 \
  -e COMPOSER_ROOT_VERSION=5.3.99 \
  -e COMPOSER_PREFER_STABLE=1 \
  -v "$REPO_ROOT:/src" \
  -w /src \
  "$IMAGE_TAG" \
  bash tests/system/run-system-tests.sh
docker_ec=$?
set -e
exit "$docker_ec"