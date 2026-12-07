#!/usr/bin/env bash
#
# runTests.sh — unified entry point for local and CI test runs.
#
# Mirrors the conventions from the TYPO3 Tea reference extension. The
# script intentionally depends only on composer-installed binaries in
# vendor/bin/ so it works in any environment (DDEV, bare host, CI).
#
# Usage:
#   Build/Scripts/runTests.sh -s <suite> [-p <php>]
#
#   Suites: lint | unit | unit-coverage | functional | functional-coverage | architecture | phpstan | cgl | js | composer | audit | ci

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_ROOT="$(cd "${SCRIPT_DIR}/../.." && pwd)"

cd "${PROJECT_ROOT}"

SUITE=""
PHP_VERSION=""
PHP_MEMORY_LIMIT="${PHP_MEMORY_LIMIT:-1G}"

usage() {
    cat <<'EOF'
Usage: Build/Scripts/runTests.sh -s <suite> [-p <php>]

Suites:
  lint                 PHP syntax check and XLIFF well-formedness.
  unit                 Unit test suite.
  unit-coverage        Unit test suite with Clover, HTML, and text coverage reports.
  functional           Functional test suite (needs a database via env vars).
  functional-coverage  Functional test suite with Clover, HTML, and text coverage reports.
  architecture         PHPat architecture rules.
  phpstan              Static analysis at PHPStan level 8 with strict rules and PHPat.
  cgl                  PHP-CS-Fixer dry run.
  js                   JavaScript unit tests with the test runner of Node.js (no dependencies to install).
  composer             composer validate --strict (no lock file is committed).
  audit                composer audit; fail on advisories or abandoned dependencies.
  ci                   composer, lint, cgl, phpstan, unit and js (functional needs a DB, audit is required).

Options:
  -p <php>       Require the selected PHP runtime (e.g. 8.4 or 8.5).
  -h             Show this help.

Environment:
  PHP_MEMORY_LIMIT  Memory limit for PHPUnit runs (default: 1G).
EOF
}

while getopts "s:p:h" opt; do
    case "${opt}" in
        s) SUITE="${OPTARG}" ;;
        p) PHP_VERSION="${OPTARG}" ;;
        h) usage; exit 0 ;;
        *) usage; exit 64 ;;
    esac
done

if [[ -z "${SUITE}" ]]; then
    usage
    exit 64
fi

if [[ -n "${PHP_VERSION}" && "$(php -r 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;')" != "${PHP_VERSION}" ]]; then
    echo "Run this command using PHP ${PHP_VERSION} in PATH." >&2
    exit 1
fi

ensure_coverage_driver() {
    if ! php -m | grep -Eiq '^(xdebug|pcov)$'; then
        echo "Coverage suites require Xdebug or PCOV. Enable a coverage driver or run the non-coverage suite." >&2
        exit 65
    fi
}

run_lint() {
    local failed=0 output
    while IFS= read -r -d '' file; do
        if ! output=$(php -l "${file}" 2>&1); then
            echo "${output}" >&2
            failed=1
        fi
    done < <(find Classes Configuration Tests -name '*.php' -print0; printf '%s\0' ext_localconf.php rector.php .php-cs-fixer.dist.php)
    # XLIFF well-formedness. GitHub runners no longer ship xmllint, and PHP's
    # DOM extension is always present here, so validate with PHP and keep the
    # check identical locally and in CI.
    if ! php -r '
        $failed = 0;
        foreach (glob("Resources/Private/Language/*.xlf") as $file) {
            libxml_use_internal_errors(true);
            $dom = new DOMDocument();
            if (!$dom->load($file)) {
                foreach (libxml_get_errors() as $error) {
                    fwrite(STDERR, sprintf("%s:%d %s", $file, $error->line, $error->message));
                }
                libxml_clear_errors();
                $failed = 1;
            }
        }
        exit($failed);
    '; then
        failed=1
    fi
    [[ "${failed}" -eq 0 ]]
}

run_unit() {
    php -d memory_limit="${PHP_MEMORY_LIMIT}" vendor/bin/phpunit -c Build/phpunit/UnitTests.xml
}

run_unit_coverage() {
    ensure_coverage_driver
    mkdir -p var/log/coverage/unit-html
    XDEBUG_MODE=coverage php -d memory_limit="${PHP_MEMORY_LIMIT}" vendor/bin/phpunit -c Build/phpunit/UnitTests.xml \
        --coverage-clover var/log/unit-coverage.xml \
        --coverage-html var/log/coverage/unit-html \
        --coverage-text
}

run_functional() {
    # The testing framework needs database credentials from the environment; default to
    # SQLite so a local run works without a database server (CI overrides with MariaDB).
    typo3DatabaseDriver="${typo3DatabaseDriver:-pdo_sqlite}" \
        php -d memory_limit="${PHP_MEMORY_LIMIT}" vendor/bin/phpunit -c Build/phpunit/FunctionalTests.xml
}

run_functional_coverage() {
    ensure_coverage_driver
    mkdir -p var/log/coverage/functional-html
    XDEBUG_MODE=coverage php -d memory_limit="${PHP_MEMORY_LIMIT}" vendor/bin/phpunit -c Build/phpunit/FunctionalTests.xml \
        --coverage-clover var/log/functional-coverage.xml \
        --coverage-html var/log/coverage/functional-html \
        --coverage-text
}

run_architecture() {
    # PHPat rule classes under Tests/Architecture/ are evaluated by PHPStan
    # via vendor/phpat/phpat/extension.neon. There is no separate runner.
    vendor/bin/phpstan analyse --no-progress --memory-limit=512M
}

run_phpstan() {
    vendor/bin/phpstan analyse --no-progress --memory-limit=512M
}

run_cgl() {
    vendor/bin/php-cs-fixer fix --dry-run --diff
}

run_js() {
    # The canvas modules under test are plain ES modules without imports, so
    # Node.js runs them as they are: no package.json, no node_modules.
    if ! command -v node >/dev/null 2>&1; then
        echo "The js suite needs Node.js 20 or newer in PATH." >&2
        exit 66
    fi
    # The files and not the directory: "node --test <directory>" fails on Node.js 22 and 24.
    node --test Tests/JavaScript/*.test.js
}

run_composer() {
    composer validate --strict --no-check-lock
}

run_audit() {
    composer audit --abandoned=fail
}

case "${SUITE}" in
    lint)                run_lint ;;
    unit)                run_unit ;;
    unit-coverage)       run_unit_coverage ;;
    functional)          run_functional ;;
    functional-coverage) run_functional_coverage ;;
    architecture)        run_architecture ;;
    phpstan)             run_phpstan ;;
    cgl)                 run_cgl ;;
    js)                  run_js ;;
    composer)            run_composer ;;
    audit)               run_audit ;;
    ci)
        run_composer
        run_lint
        run_cgl
        # run_phpstan also evaluates the PHPat architecture rules.
        run_phpstan
        run_unit
        run_js
        ;;
    *)
        echo "Unknown suite: ${SUITE}" >&2
        usage
        exit 64
        ;;
esac
