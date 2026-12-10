#!/bin/bash
# =====================================================
# scripts/run-tests.sh — Test Runner
# =====================================================
set -e

echo "🧪 Running Ruya Test Suite..."
echo ""

ROOT="$(dirname "$(dirname "$0")")"
cd "$ROOT"

# Check PHPUnit available
if [ ! -f vendor/bin/phpunit ]; then
    echo "⚠️  PHPUnit not found — run: composer install --dev"
    exit 1
fi

# Run by suite
case "${1:-all}" in
    unit)
        echo "▶ Unit Tests"
        vendor/bin/phpunit --testsuite=Unit --testdox
        ;;
    feature)
        echo "▶ Feature Tests"
        vendor/bin/phpunit --testsuite=Feature --testdox
        ;;
    all)
        echo "▶ All Tests"
        vendor/bin/phpunit --testdox
        ;;
    coverage)
        echo "▶ Coverage Report"
        XDEBUG_MODE=coverage vendor/bin/phpunit \
            --coverage-html=storage/coverage \
            --testdox
        echo "📊 Coverage: storage/coverage/index.html"
        ;;
    *)
        echo "Usage: $0 [unit|feature|all|coverage]"
        exit 1
        ;;
esac

echo ""
echo "✅ Done"
