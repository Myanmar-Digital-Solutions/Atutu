#!/usr/bin/env bash
# LAN smoke sweep over HTTPS using a pre-minted bearer token in .tmp/tok.
B="https://192.168.1.11/Atutu/public/api/v1"
TOK=$(cat .tmp/tok)
H=(-H "Accept: application/json" -H "Authorization: Bearer $TOK")

pass=0; fail=0
printf "%-32s %-6s %-8s %s\n" "GET endpoint" "code" "time" "envelope"
for ep in auth/me app/config notifications notifications/counts wallet wallet/transactions \
          mini-apps mini-apps/recent mini-apps/manifest businesses rewards jobs jobs/meta \
          markets expo "job-teams/slug/demo-team"; do
  c=$(curl -sk -m 90 -o .tmp/body.json -w "%{http_code} %{time_total}" "${H[@]}" "$B/$ep")
  code=${c% *}; t=${c#* }
  ok=$(sed -n 's/.*"ok":\(true\|false\).*/\1/p' .tmp/body.json | head -1)
  if [ "$code" = "200" ] && [ "$ok" = "true" ]; then flag="ok"; pass=$((pass+1)); else flag="FLAG"; fail=$((fail+1)); fi
  printf "%-32s %-6s %-8s %s\n" "/$ep" "$code" "${t}s" "$flag"
done
echo
printf "envelope-ok: %s pass / %s flagged\n" "$pass" "$fail"
echo "unauth /notifications -> $(curl -sk -m 60 -o /dev/null -w '%{http_code}' -H 'Accept: application/json' "$B/notifications") (expect 401)"
rm -f .tmp/body.json
