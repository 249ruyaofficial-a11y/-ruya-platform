#!/bin/bash
# Security Regression Tests — منصة رؤية
# تشغيل: bash tests/security_checks.sh https://yourdomain.com

BASE_URL="${1:-http://localhost/ruya}"
PASS=0; FAIL=0

check() {
    local name="$1" cmd="$2" expect="$3" invert="${4:-0}"
    result=$(eval "$cmd" 2>/dev/null)
    if [ "$invert" = "1" ]; then
        matched=$(echo "$result" | grep -c "$expect")
        [ "$matched" -eq 0 ] && ok=1 || ok=0
    else
        echo "$result" | grep -q "$expect" && ok=1 || ok=0
    fi
    if [ "$ok" -eq 1 ]; then echo "✅ $name"; ((PASS++))
    else echo "❌ $name"; ((FAIL++)); fi
}

echo "=== Security Regression Tests === $BASE_URL"; echo ""

check "X-Frame-Options DENY"       "curl -sI $BASE_URL/login.php"    "X-Frame-Options: DENY"
check "X-Content-Type-Options"     "curl -sI $BASE_URL/login.php"    "nosniff"
check "CSP nonce present"          "curl -sI $BASE_URL/login.php"    "nonce-"
check "No unsafe-inline in CSP"    "curl -sI $BASE_URL/login.php"    "unsafe-inline" 1
check "config/ blocked"            "curl -so /dev/null -w '%{http_code}' $BASE_URL/config/app.php" "403\|404"
check "logs/ blocked"              "curl -so /dev/null -w '%{http_code}' $BASE_URL/logs/app.log" "403\|404"
check ".user.ini blocked"          "curl -so /dev/null -w '%{http_code}' $BASE_URL/.user.ini" "403\|404"
check "PHP in uploads blocked"     "curl -so /dev/null -w '%{http_code}' $BASE_URL/uploads/x.php" "403\|404"
check "API requires Bearer token"  "curl -so /dev/null -w '%{http_code}' $BASE_URL/api/v1/courses/" "401"
check "Open Redirect blocked"      "curl -sI '$BASE_URL/login.php?redirect=https://evil.com'" "evil.com" 1

echo ""; echo "=== Results: $PASS passed, $FAIL failed ==="
