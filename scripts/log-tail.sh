#!/bin/bash
# =====================================================
# scripts/log-tail.sh — JSON Log Viewer
# Usage: ./scripts/log-tail.sh [app|security|queue] [--level=error] [--follow]
# =====================================================
LOG_DIR="$(dirname "$(dirname "$0")")/logs"

FILE="app"
LEVEL=""
FOLLOW=""

for arg in "$@"; do
  case $arg in
    app|security|queue|db) FILE="$arg" ;;
    --level=*) LEVEL="${arg#*=}" ;;
    -f|--follow) FOLLOW="-f" ;;
  esac
done

LOG_FILE="${LOG_DIR}/${FILE}.log"

if [ ! -f "$LOG_FILE" ]; then
  echo "Log file not found: $LOG_FILE"
  exit 1
fi

# Requires jq for pretty printing
if ! command -v jq &>/dev/null; then
  echo "⚠️  Install jq for pretty output: apt install jq"
  if [ -n "$FOLLOW" ]; then tail -f "$LOG_FILE"; else cat "$LOG_FILE"; fi
  exit 0
fi

JQ_FILTER='.'
if [ -n "$LEVEL" ]; then
  JQ_FILTER="select(.level == \"$LEVEL\" or .level == \"critical\")"
fi

if [ -n "$FOLLOW" ]; then
  tail -f "$LOG_FILE" | jq -r --argjson f "null" \
    "if ($JQ_FILTER) then \"[\(.ts)] [\(.level | ascii_upcase)] uid=\(.uid // 0) \(.msg) \(if .ctx then .ctx | tostring else \"\" end)\" else empty end" 2>/dev/null
else
  jq -r "if ($JQ_FILTER) then \"[\(.ts)] [\(.level | ascii_upcase)] uid=\(.uid // 0) \(.msg) \(if .ctx then .ctx | tostring else \"\" end)\" else empty end" "$LOG_FILE" 2>/dev/null
fi
