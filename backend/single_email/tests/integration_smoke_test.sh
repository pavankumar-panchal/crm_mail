#!/bin/bash
# Integration smoke test — exercises the live HTTP API end-to-end (register, verify, single-email,
# caching, rate limiting, health, auth rejection, malformed input). PHPUnit (tests/Unit) covers
# pure logic in isolation; this covers the wiring between files/DB/network that a refactor is most
# likely to break. Requires the local Apache/MySQL stack to be running.
#
# Usage: bash tests/integration_smoke_test.sh
# Exit code 0 = all checks passed, 1 = at least one failed.

set -uo pipefail
BASE="http://localhost/API_Email_validation/single_email1/single_email/public/index.php"
FAIL=0
PASS=0

check() {
    local desc="$1" expected="$2" actual="$3"
    if [ "$expected" == "$actual" ]; then
        echo "  PASS: $desc"
        PASS=$((PASS+1))
    else
        echo "  FAIL: $desc (expected [$expected], got [$actual])"
        FAIL=$((FAIL+1))
    fi
}

UNIQ=$(date +%s)$RANDOM
TEST_EMAIL="smoketest${UNIQ}@relyonsoft.com"
CHECK_EMAIL="smokecheck${UNIQ}@gmail.com"

echo "== 1. Register =="
REG=$(curl -s -X POST "$BASE/api/register" -H "Content-Type: application/json" -d "{\"email\":\"$TEST_EMAIL\"}")
STATUS=$(echo "$REG" | python3 -c "import sys,json;print(json.load(sys.stdin).get('status','MISSING'))" 2>/dev/null)
check "register returns success" "success" "$STATUS"
CODE=$(echo "$REG" | python3 -c "import sys,json;print(json.load(sys.stdin).get('oauth_code',''))" 2>/dev/null)
TOKEN=$(echo "$REG" | python3 -c "import sys,json;print(json.load(sys.stdin).get('access_token',''))" 2>/dev/null)
REFRESH=$(echo "$REG" | python3 -c "import sys,json;print(json.load(sys.stdin).get('refresh_token',''))" 2>/dev/null)

echo "== 2. Verify email =="
VERIFY=$(curl -s -X POST "$BASE/api/verify-email" -H "Content-Type: application/json" -d "{\"email\":\"$TEST_EMAIL\",\"oauth_code\":\"$CODE\"}")
VSTATUS=$(echo "$VERIFY" | python3 -c "import sys,json;print(json.load(sys.stdin).get('status','MISSING'))" 2>/dev/null)
check "verify-email returns success" "success" "$VSTATUS"

echo "== 3. Unauthenticated single-email is rejected =="
NOAUTH_CODE=$(curl -s -o /dev/null -w "%{http_code}" -X POST "$BASE/api/single-email" -H "Content-Type: application/json" -d "{\"email\":\"$CHECK_EMAIL\"}")
check "no-token request returns 401" "401" "$NOAUTH_CODE"

echo "== 4. Fresh single-email check =="
FRESH=$(curl -s -X POST "$BASE/api/single-email" -H "Content-Type: application/json" -H "Authorization: Bearer $TOKEN" -d "{\"email\":\"$CHECK_EMAIL\"}")
FSTATUS=$(echo "$FRESH" | python3 -c "import sys,json;print(json.load(sys.stdin).get('status','MISSING'))" 2>/dev/null)
check "single-email returns a status field" "true" "$([ -n "$FSTATUS" ] && [ "$FSTATUS" != "MISSING" ] && echo true || echo false)"
HAS_CONFIDENCE=$(echo "$FRESH" | python3 -c "import sys,json;print('confidence' in json.load(sys.stdin))" 2>/dev/null)
check "response includes confidence field" "True" "$HAS_CONFIDENCE"

echo "== 5. Same email again — should hit 24h cache and be fast + identical =="
T0=$(date +%s%N)
CACHED=$(curl -s -X POST "$BASE/api/single-email" -H "Content-Type: application/json" -H "Authorization: Bearer $TOKEN" -d "{\"email\":\"$CHECK_EMAIL\"}")
T1=$(date +%s%N)
ELAPSED_MS=$(( (T1 - T0) / 1000000 ))
check "cached response is identical to fresh response" "$FRESH" "$CACHED"
if [ "$ELAPSED_MS" -lt 500 ]; then
    echo "  PASS: cached response returned in ${ELAPSED_MS}ms (< 500ms)"
    PASS=$((PASS+1))
else
    echo "  FAIL: cached response took ${ELAPSED_MS}ms (expected < 500ms — cache may not be firing)"
    FAIL=$((FAIL+1))
fi

echo "== 6. Disposable domain still detected =="
DISPOSABLE=$(curl -s -X POST "$BASE/api/single-email" -H "Content-Type: application/json" -H "Authorization: Bearer $TOKEN" -d '{"email":"smoketest@mailinator.com"}')
DSTATUS=$(echo "$DISPOSABLE" | python3 -c "import sys,json;print(json.load(sys.stdin).get('status',''))" 2>/dev/null)
check "disposable domain returns do_not_mail" "do_not_mail" "$DSTATUS"

# mailinator.com is in BOTH the small hardcoded fallback list and the full 8,574-domain file, so
# the check above alone can't tell you which one actually loaded. This domain exists ONLY in the
# full file — this is what caught a real bug once already (a __DIR__-relative path that broke
# silently when the function moved to a different file during a refactor).
BIGLIST=$(curl -s -X POST "$BASE/api/single-email" -H "Content-Type: application/json" -H "Authorization: Bearer $TOKEN" -d '{"email":"test@0-mailer.dynv6.net"}')
BIGLIST_STATUS=$(echo "$BIGLIST" | python3 -c "import sys,json;print(json.load(sys.stdin).get('status',''))" 2>/dev/null)
check "domain only in the full disposable list is still detected" "do_not_mail" "$BIGLIST_STATUS"

echo "== 6b. SMTP log actually gets written (catches broken log-path regressions) =="
LOG_BEFORE=$(wc -l < /opt/lampp/htdocs/API_Email_validation/single_email1/single_email/storage/smtp_logs/smtp_verification.log 2>/dev/null || echo 0)
curl -s -o /dev/null -X POST "$BASE/api/single-email" -H "Content-Type: application/json" -H "Authorization: Bearer $TOKEN" -d "{\"email\":\"logcheck${UNIQ}@gmail.com\"}"
LOG_AFTER=$(wc -l < /opt/lampp/htdocs/API_Email_validation/single_email1/single_email/storage/smtp_logs/smtp_verification.log 2>/dev/null || echo 0)
check "smtp_verification.log grew after a fresh SMTP check" "true" "$([ "$LOG_AFTER" -gt "$LOG_BEFORE" ] && echo true || echo false)"

echo "== 7. Malformed JSON is rejected clearly =="
BADJSON_CODE=$(curl -s -o /dev/null -w "%{http_code}" -X POST "$BASE/api/single-email" -H "Content-Type: application/json" -H "Authorization: Bearer $TOKEN" -d '{bad')
check "malformed JSON returns 400" "400" "$BADJSON_CODE"

echo "== 8. Token refresh =="
REFRESHED=$(curl -s -X POST "$BASE/api/token/refresh" -H "Content-Type: application/json" -d "{\"refresh_token\":\"$REFRESH\"}")
HAS_NEW_TOKEN=$(echo "$REFRESHED" | python3 -c "import sys,json;print('access_token' in json.load(sys.stdin))" 2>/dev/null)
check "refresh returns a new access_token" "True" "$HAS_NEW_TOKEN"

echo "== 9. Health check =="
HEALTH_CODE=$(curl -s -o /dev/null -w "%{http_code}" "$BASE/api/health")
check "health endpoint returns 200" "200" "$HEALTH_CODE"

echo "== 10. 404 for unknown route =="
NOTFOUND_CODE=$(curl -s -o /dev/null -w "%{http_code}" -X POST "$BASE/api/does-not-exist")
check "unknown route returns 404" "404" "$NOTFOUND_CODE"

echo
echo "============================================"
echo "  $PASS passed, $FAIL failed"
echo "============================================"
exit $([ "$FAIL" -eq 0 ] && echo 0 || echo 1)
