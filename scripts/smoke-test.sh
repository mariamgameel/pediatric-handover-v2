#!/usr/bin/env bash
set -euo pipefail

# Single-domain post-deploy smoke test for Pediatric Handover System
# Usage:
#   bash scripts/smoke-test.sh https://brave-azure-porcupine-93.hostingersite.com
#   bash scripts/smoke-test.sh https://brave-azure-porcupine-93.hostingersite.com --email admin@example.com --password 'YourPassword'

if [[ $# -lt 1 ]]; then
    echo "Usage: $0 <SITE_URL> [--email <email> --password <password>]" >&2
    exit 1
fi

SITE="${1%/}"
shift

EMAIL=""
PASSWORD=""

while [[ $# -gt 0 ]]; do
    case "$1" in
        --email)
            EMAIL="${2:-}"
            shift 2
            ;;
        --password)
            PASSWORD="${2:-}"
            shift 2
            ;;
        *)
            echo "Unknown argument: $1" >&2
            exit 1
            ;;
    esac
done

PASS_COUNT=0
FAIL_COUNT=0

report_pass() {
    echo "PASS: $1"
    PASS_COUNT=$((PASS_COUNT + 1))
}

report_fail() {
    echo "FAIL: $1"
    FAIL_COUNT=$((FAIL_COUNT + 1))
}

TMP_DIR="$(mktemp -d)"
trap 'rm -rf "$TMP_DIR"' EXIT

fetch() {
    local url="$1"
    local headers_file="$2"
    local body_file="$3"
    shift 3
    curl -sS -D "$headers_file" -o "$body_file" -w "%{http_code}" "$@" "$url"
}

echo "Running smoke tests against ${SITE}..."

# 1. SPA root and deep-link fallback return 200
CODE_ROOT="$(fetch "${SITE}/" "$TMP_DIR/root.hdr" "$TMP_DIR/root.body")"
if [[ "$CODE_ROOT" == "200" ]]; then
    report_pass "GET / returned 200"
else
    report_fail "GET / returned ${CODE_ROOT} (expected 200)"
fi

CODE_PATIENTS="$(fetch "${SITE}/patients" "$TMP_DIR/patients.hdr" "$TMP_DIR/patients.body")"
if [[ "$CODE_PATIENTS" == "200" ]]; then
    report_pass "GET /patients returned 200 (SPA fallback)"
else
    report_fail "GET /patients returned ${CODE_PATIENTS} (expected 200)"
fi

# 2. /api/v1/auth/me without token returns 401 with JSON envelope
CODE_ME="$(fetch "${SITE}/api/v1/auth/me" "$TMP_DIR/me.hdr" "$TMP_DIR/me.body" -H "Accept: application/json")"
if [[ "$CODE_ME" == "401" ]] && grep -q '"success"[[:space:]]*:[[:space:]]*false' "$TMP_DIR/me.body" && grep -q '"code"[[:space:]]*:[[:space:]]*"unauthenticated"' "$TMP_DIR/me.body"; then
    report_pass "GET /api/v1/auth/me (no token) returned 401 JSON envelope (unauthenticated)"
else
    report_fail "GET /api/v1/auth/me (no token) returned ${CODE_ME} or unexpected body"
fi

# 3. Sensitive paths and disabled docs must return 403 or 404 (never 200)
BLOCKED_PATHS=(
    "/.env"
    "/composer.json"
    "/laravel/.env"
    "/laravel/storage/logs/laravel.log"
    "/laravel/vendor/autoload.php"
    "/docs/api"
    "/api/docs"
)

for p in "${BLOCKED_PATHS[@]}"; do
    CODE_BLOCK="$(fetch "${SITE}${p}" "$TMP_DIR/blk.hdr" "$TMP_DIR/blk.body" -H "Accept: application/json")"
    if [[ "$CODE_BLOCK" == "403" || "$CODE_BLOCK" == "404" ]]; then
        report_pass "GET ${p} blocked with ${CODE_BLOCK}"
    else
        report_fail "GET ${p} returned ${CODE_BLOCK} (expected 403 or 404)"
    fi
done

# 4. Security headers on SITE/ and Cache-Control: no-store on /api/v1/auth/me
for hdr in "content-security-policy" "strict-transport-security" "x-content-type-options" "referrer-policy"; do
    if grep -iq "^${hdr}:" "$TMP_DIR/root.hdr"; then
        report_pass "GET / includes header ${hdr}"
    else
        report_fail "GET / missing header ${hdr}"
    fi
done

if grep -iq "^cache-control:.*no-store" "$TMP_DIR/me.hdr"; then
    report_pass "GET /api/v1/auth/me includes Cache-Control: no-store"
else
    report_fail "GET /api/v1/auth/me missing Cache-Control: no-store"
fi

# 5. Optional authenticated login + Bearer token check (never prints token or password)
if [[ -n "$EMAIL" && -n "$PASSWORD" ]]; then
    LOGIN_PAYLOAD="$(printf '{"email":"%s","password":"%s","device_name":"smoke-test"}' "$EMAIL" "$PASSWORD")"
    CODE_LOGIN="$(fetch "${SITE}/api/v1/auth/login" "$TMP_DIR/login.hdr" "$TMP_DIR/login.body" \
        -X POST \
        -H "Accept: application/json" \
        -H "Content-Type: application/json" \
        --data "$LOGIN_PAYLOAD")"

    if [[ "$CODE_LOGIN" == "200" ]]; then
        report_pass "POST /api/v1/auth/login succeeded (200)"
        TOKEN="$(php -r '$d = json_decode(file_get_contents($argv[1]), true); echo $d["data"]["token"] ?? "";' "$TMP_DIR/login.body")"
        if [[ -n "$TOKEN" ]]; then
            CODE_AUTH_ME="$(fetch "${SITE}/api/v1/auth/me" "$TMP_DIR/authme.hdr" "$TMP_DIR/authme.body" \
                -H "Accept: application/json" \
                -H "Authorization: Bearer ${TOKEN}")"
            if [[ "$CODE_AUTH_ME" == "200" ]] && grep -q '"success"[[:space:]]*:[[:space:]]*true' "$TMP_DIR/authme.body"; then
                report_pass "GET /api/v1/auth/me with Bearer token returned 200 (Authorization header reached PHP)"
            else
                report_fail "GET /api/v1/auth/me with Bearer token returned ${CODE_AUTH_ME} (check Authorization header forwarding)"
            fi
            # Revoke the temporary smoke-test token
            fetch "${SITE}/api/v1/auth/logout" "$TMP_DIR/logout.hdr" "$TMP_DIR/logout.body" \
                -X POST \
                -H "Accept: application/json" \
                -H "Authorization: Bearer ${TOKEN}" >/dev/null || true
        else
            report_fail "POST /api/v1/auth/login did not return a Bearer token"
        fi
    else
        report_fail "POST /api/v1/auth/login returned ${CODE_LOGIN} (expected 200)"
    fi
fi

echo ""
echo "Summary: ${PASS_COUNT} passed, ${FAIL_COUNT} failed"
[[ "$FAIL_COUNT" -eq 0 ]]
