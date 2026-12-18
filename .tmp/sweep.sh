#!/usr/bin/env bash
# LAN smoke sweep: one bearer token across independent modules, over HTTPS on the box's LAN address.
B="https://192.168.1.11/Atutu/public/api/v1"
PHONE="+959100000001"
H=(-H "Content-Type: application/json" -H "Accept: application/json")

code_of() { curl -sk -m 90 -o "$1" -w "%{http_code} %{time_total}" "${@:2}"; }

REQ=$(curl -sk -m 90 -X POST "$B/auth/otp/request" "${H[@]}" -d "{\"phone\":\"$PHONE\",\"purpose\":\"login\"}")
OTP=$(printf '%s' "$REQ" | sed -n 's/.*"debug_code":"\([0-9]*\)".*/\1/p')
if [ -z "$OTP" ]; then echo "OTP request failed: $(printf '%.160s' "$REQ")"; exit 1; fi
echo "otp issued: yes"

VER=$(curl -sk -m 90 -X POST "$B/auth/otp/verify" "${H[@]}" -d "{\"phone\":\"$PHONE\",\"purpose\":\"login\",\"code\":\"$OTP\"}")
TOK=$(printf '%s' "$VER" | sed -n 's/.*"token":"\([^"]*\)".*/\1/p')
if [ -z "$TOK" ]; then echo "verify failed: $(printf '%.160s' "$VER")"; exit 1; fi
echo "token issued: yes"
echo

printf "%-34s %-6s %s\n" "GET endpoint" "code" "time"
pass=0; fail=0
for ep in auth/me app/config notifications notifications/counts wallet wallet/transactions \
          mini-apps mini-apps/recent mini-apps/manifest businesses rewards jobs jobs/meta \
          markets expo suite/overview; do
  out=$(code_of ".tmp/sweep-body.json" "$B/$ep" -H "Authorization: Bearer $TOK" "${H[@]}")
  c=${out% *}; t=${out#* }
  ok=$(sed -n 's/.*"ok":\(true\|false\).*/\1/p' .tmp/sweep-body.json | head -1)
  flag=$([ "$c" = "200" ] && [ "$ok" = "true" ] && echo "ok" || echo "CHECK")
  [ "$flag" = "ok" ] && pass=$((pass+1)) || fail=$((fail+1))
  printf "%-34s %-6s %ss  %s\n" "/$ep" "$c" "$t" "$flag"
done

echo
printf "envelope-ok: %s pass / %s flagged\n" "$pass" "$fail"
printf "unauth check: %s (expect 401)\n" "$(curl -sk -m 60 -o /dev/null -w '%{http_code}' "$B/notifications" "${H[@]}")"
echo "logout: $(curl -sk -m 60 -X POST "$B/auth/logout" -H "Authorization: Bearer $TOK" "${H[@]}" -o /dev/null -w '%{http_code}')"
rm -f .tmp/sweep-body.json
