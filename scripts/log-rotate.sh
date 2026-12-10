#!/bin/bash
# =====================================================
# scripts/log-rotate.sh — Daily Log Rotation + gzip
# Cron: 0 0 * * * /var/www/ruya/scripts/log-rotate.sh
# =====================================================
LOG_DIR="$(dirname "$(dirname "$0")")/logs"
DATE=$(date +%Y%m%d)
KEEP_DAYS=30

echo "[$(date)] Starting log rotation..."

for log in "${LOG_DIR}"/*.log; do
  [ -f "$log" ] || continue
  name=$(basename "$log" .log)
  size=$(wc -c < "$log")

  if [ "$size" -gt 5242880 ]; then  # 5MB
    gzip -c "$log" > "${LOG_DIR}/${name}_${DATE}.log.gz"
    > "$log"  # truncate (keep file for handles)
    echo "[$(date)] Rotated: $name (${size} bytes)"
  fi
done

# Delete old archives
find "$LOG_DIR" -name "*.log.gz" -mtime +${KEEP_DAYS} -delete
echo "[$(date)] Log rotation complete"
