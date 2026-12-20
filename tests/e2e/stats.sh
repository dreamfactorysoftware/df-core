#!/usr/bin/env bash
#
# End-to-end check of request statistics on a running DreamFactory instance (development tool, not shipped).
#
# Sends a known mix of REST requests, moves the recorded requests into the database with df:stats flush/rollup, and
# compares the new hourly rows with the expected ones:
#   REST 200 with an app key, /index.php/api/v2/..., an invalid session token (401), no API key (400), a rate limit
#   (429, needs df-limits), a cached GET, a PHP scripted service making two platform.api calls, a route that does
#   not exist (404).
#
# Usage:
#   DF_URL=http://127.0.0.1:8080 DF_ADMIN_EMAIL=admin@example.com DF_ADMIN_PASSWORD=... \
#   DF_EXEC="docker exec -i <web container>" tests/e2e/stats.sh
#
# DF_EXEC is a command prefix that runs a command inside the instance (default: run locally). DF_ROOT is the install
# directory there (default /opt/dreamfactory), DF_RUN_AS the web server user (default www-data).
# CHECK_CACHE=1 also expects the cache flag on the cached GET (needs the matching df-database), CHECK_SCRIPT_X=1 the
# per-engine script line (needs the matching df-script). Requires curl and jq.

set -euo pipefail

DF_URL=${DF_URL:?set DF_URL}
DF_ADMIN_EMAIL=${DF_ADMIN_EMAIL:?set DF_ADMIN_EMAIL}
DF_ADMIN_PASSWORD=${DF_ADMIN_PASSWORD:?set DF_ADMIN_PASSWORD}
DF_EXEC=${DF_EXEC:-}
DF_ROOT=${DF_ROOT:-/opt/dreamfactory}
DF_RUN_AS=${DF_RUN_AS:-www-data}
CHECK_CACHE=${CHECK_CACHE:-0}
CHECK_SCRIPT_X=${CHECK_SCRIPT_X:-0}
ADMIN_APP_KEY=6498a8ad1beb9d84d63035c5d1120c007fad6de706734db9689f8996707e0f7d
TAG=e2e$(date +%s)
WORK=$(mktemp -d)
trap 'rm -rf "$WORK"' EXIT
FAILS=0

say() { printf '%s\n' "$*"; }
fail() { say "FAIL: $*"; FAILS=$((FAILS + 1)); }
ok() { say "ok:   $*"; }

inside() { $DF_EXEC bash -c "cd '$DF_ROOT' && runuser -u '$DF_RUN_AS' -- $*"; }
artisan() { inside php artisan "$@"; }

api() {   # api <method> <path> [json body] -> body; status in $WORK/status
    local m=$1 p=$2 body=${3:-}
    local args=(-s -o "$WORK/body" -w '%{http_code}' -X "$m" -H "X-DreamFactory-API-Key: $ADMIN_APP_KEY"
        -H "X-DreamFactory-Session-Token: $TOKEN" -H 'Content-Type: application/json')
    [ -n "$body" ] && args+=(--data "$body")
    curl "${args[@]}" "$DF_URL$p" > "$WORK/status"
    cat "$WORK/body"
}

status_of() {   # status_of <curl args...> -> HTTP status
    curl -s -o /dev/null -w '%{http_code}' "$@"
}

# Today's hourly and still staged rows of the test services and the route-less channel, as JSON lines.
dump_rows() {
    $DF_EXEC bash -c "cd '$DF_ROOT' && runuser -u '$DF_RUN_AS' -- php" <<'PHP'
<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$days = [(int)gmdate('Ymd'), (int)gmdate('Ymd', time() - 3600)];
foreach (['stat_hour', 'stat_bucket'] as $t) {
    foreach (DB::table($t)->whereIn('day', array_unique($days))->where(function ($q) {
        $q->where('service_name', 'like', 'e2e%')->orWhere('channel', 'other')->orWhere('stop', '<>', 'service');
    })->get() as $r) {
        $r = (array)$r;
        echo json_encode([
            'kind' => $r['kind'], 'channel' => $r['channel'], 'origin' => $r['origin'],
            'svc' => preg_replace('/^e2e\d+_/', '', $r['service_name']), 'verb' => $r['verb'],
            'status' => (int)$r['status'], 'stop' => $r['stop'], 'cache' => (int)$r['cache_hit'],
            'type' => $r['service_type'], 'n' => (int)$r['n'], 'units' => (int)$r['units'],
        ]), "\n";
    }
}
PHP
}

# Sums n by the given jq key expression over a rows file.
sum_by() {   # sum_by <file> <jq filter selecting rows>
    jq -s "[.[] | select($2) | .n] | add // 0" "$1"
}

expect() {   # expect <label> <jq filter> <expected delta>
    local before after delta
    before=$(sum_by "$WORK/before" "$2")
    after=$(sum_by "$WORK/after" "$2")
    delta=$((after - before))
    if [ "$delta" -eq "$3" ]; then ok "$1: $delta"; else fail "$1: expected $3, got $delta"; fi
}

flush_and_rollup() {
    artisan df:stats flush --all > /dev/null
    artisan df:stats rollup --force > /dev/null
}

say "== setup ($TAG)"
TOKEN=$(curl -s -X POST "$DF_URL/api/v2/system/admin/session" -H "X-DreamFactory-API-Key: $ADMIN_APP_KEY" \
    --data-urlencode "email=$DF_ADMIN_EMAIL" --data-urlencode "password=$DF_ADMIN_PASSWORD" | jq -r .session_token)
[ -n "$TOKEN" ] && [ "$TOKEN" != null ] || { say "cannot log in"; exit 2; }

svc() {   # svc <name> <type> <config json> -> id
    api POST /api/v2/system/service "{\"resource\":[{\"name\":\"$1\",\"label\":\"$1\",\"type\":\"$2\",\"is_active\":true,\"config\":$3}]}" \
        | jq -r '.resource[0].id'
}
DB_ID=$(svc "${TAG}_db" sqlite '{"database":"'"$TAG"'.sqlite"}')
CACHED_ID=$(svc "${TAG}_cached" sqlite '{"database":"'"$TAG"'.sqlite","cache_enabled":true,"cache_ttl":60}')
LIMITED_ID=$(svc "${TAG}_limited" sqlite '{"database":"'"$TAG"'.sqlite"}')
PHP_SRC='$get = $platform["api"]->get; $get("'"${TAG}"'_db/_table"); $get("'"${TAG}"'_db/_table"); return ["ok" => true];'
PHP_ID=$(svc "${TAG}_php" php "$(jq -cn --arg c "$PHP_SRC" '{content: $c}')")
for v in DB_ID CACHED_ID LIMITED_ID PHP_ID; do
    [[ ${!v} =~ ^[0-9]+$ ]] || { say "cannot create service ($v): $(cat "$WORK/body")"; exit 2; }
done
ROLE_ID=$(api POST /api/v2/system/role "$(jq -cn --arg n "${TAG}_role" --argjson ids "[$DB_ID,$CACHED_ID,$LIMITED_ID,$PHP_ID]" \
    '{resource: [{name: $n, is_active: true, role_service_access_by_role_id:
      [$ids[] | {service_id: ., component: "*", verb_mask: 31, requestor_mask: 3}]}]}')" | jq -r '.resource[0].id')
APP_KEY=$(api POST "/api/v2/system/app?fields=api_key" "$(jq -cn --arg n "${TAG}_app" --argjson r "$ROLE_ID" \
    '{resource: [{name: $n, is_active: true, type: 0, role_id: $r}]}')" | jq -r '.resource[0].api_key')
[[ $APP_KEY =~ ^[0-9a-f]{64}$ ]] || { say "cannot create app: $(cat "$WORK/body")"; exit 2; }
LIMITS=0
if api POST /api/v2/system/limit "$(jq -cn --arg n "${TAG}_limit" --argjson s "$LIMITED_ID" \
    '{resource: [{name: $n, type: "instance.service", service_id: $s, rate: 2, period: "minute", is_active: true}]}')" \
    | jq -e '.resource[0].id' > /dev/null 2>&1; then LIMITS=1; fi

flush_and_rollup
dump_rows > "$WORK/before"

say "== requests"
K=(-H "X-DreamFactory-API-Key: $APP_KEY")
for i in 1 2 3; do s=$(status_of "${K[@]}" "$DF_URL/api/v2/${TAG}_db/_table"); [ "$s" = 200 ] || fail "GET db $s"; done
s=$(status_of "${K[@]}" "$DF_URL/index.php/api/v2/${TAG}_db/_table"); [ "$s" = 200 ] || fail "GET /index.php $s"
s=$(status_of "${K[@]}" -H 'X-DreamFactory-Session-Token: not.a.token' "$DF_URL/api/v2/${TAG}_db/_table")
[ "$s" = 401 ] || fail "invalid token gave $s"
s=$(status_of "$DF_URL/api/v2/${TAG}_db/_table"); [ "$s" = 400 ] || fail "no key gave $s"
for i in 1 2; do status_of "${K[@]}" "$DF_URL/api/v2/${TAG}_cached/_table" > /dev/null; done
s=$(status_of "${K[@]}" "$DF_URL/api/v2/${TAG}_php"); [ "$s" = 200 ] || fail "PHP script gave $s"
if [ "$LIMITS" = 1 ]; then
    for i in 1 2 3; do s=$(status_of "${K[@]}" "$DF_URL/api/v2/${TAG}_limited/_table"); done
    [ "$s" = 429 ] || fail "rate limit gave $s"
fi
s=$(status_of "$DF_URL/${TAG}/no/such/route"); [ "$s" = 404 ] || fail "missing route gave $s"

flush_and_rollup
dump_rows > "$WORK/after"

say "== rows"
E='.kind=="e" and .origin=="ext"'
expect "REST 200 on db (incl. /index.php)" "$E and .svc==\"db\" and .channel==\"api\" and .status==200 and .stop==\"service\"" 4
expect "invalid session token: 401 auth" "$E and .status==401 and .stop==\"auth\"" 1
expect "no API key: 400 access" "$E and .status==400 and .stop==\"access\"" 1
expect "cached service GETs" "$E and .svc==\"cached\" and .status==200" 2
[ "$CHECK_CACHE" = 1 ] && expect "cache hits" "$E and .svc==\"cached\" and .cache==1" 1
expect "PHP script entry" "$E and .svc==\"php\" and .status==200 and .stop==\"service\"" 1
expect "script platform.api calls (inner)" ".kind==\"i\" and .origin==\"script\" and .svc==\"db\"" 2
[ "$CHECK_SCRIPT_X" = 1 ] && expect "script executions" ".kind==\"x\" and .type==\"php\"" 1
if [ "$LIMITS" = 1 ]; then
    expect "limited service 200" "$E and .svc==\"limited\" and .status==200" 2
    expect "rate limit 429 (not reached)" "$E and .status==429 and .stop==\"limit\"" 1
else
    say "skip: df-limits not available"
fi
expect "missing route: other/route 404" "$E and .channel==\"other\" and .status==404 and .stop==\"route\"" 1
expect "no entries counted twice" "$E and .svc==\"db\" and .channel!=\"api\"" 0

say "== commands"
artisan df:stats show --view=requests --by=service --json > "$WORK/show"
n=$(jq "[.[] | select(.service_name==\"${TAG}_db\") | .value] | add // 0" "$WORK/show")
[ "$n" -eq 4 ] && ok "df:stats show: requests on db = $n" || fail "df:stats show: requests on db = $n"
artisan df:stats verify > "$WORK/verify" && ok "df:stats verify: $(head -1 "$WORK/verify")" \
    || fail "df:stats verify: $(cat "$WORK/verify")"
artisan df:stats checkin --dry-run | grep -q "https://updates.dreamfactory.com/stat-report/v1" \
    && ok "licence reports go to DreamFactory" || fail "licence report destination not shown"

say "== cleanup"
[ "$LIMITS" = 1 ] && api DELETE "/api/v2/system/limit?filter=name%3D${TAG}_limit" > /dev/null || true
api DELETE "/api/v2/system/app?filter=name%3D${TAG}_app" > /dev/null || true
api DELETE "/api/v2/system/role?filter=name%3D${TAG}_role" > /dev/null || true
for id in "$PHP_ID" "$LIMITED_ID" "$CACHED_ID" "$DB_ID"; do api DELETE "/api/v2/system/service/$id" > /dev/null || true; done

if [ "$FAILS" -gt 0 ]; then say "$FAILS check(s) failed"; exit 1; fi
say "all checks passed"
