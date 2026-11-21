# Audio/Video Calls — HTTPS Fix Summary

**Date:** 2026-11-05
**Environment:** XAMPP Apache (80/443) + Laravel Reverb (8080) + web client at `/Atutu/public/web/`

## ပြဿနာ

Web app ကို `http://10.133.69.157/Atutu/public/web/` (LAN IP + plain HTTP) နဲ့ ဖွင့်ထားတာမို့
browser က insecure origin အဖြစ် သတ်မှတ်ပြီး `navigator.mediaDevices` ကို လုံးဝ ဖျောက်ထားသည်။
ဒါကြောင့် call နှိပ်တိုင်း "Calls need HTTPS (or localhost)..." toast ပြနေခြင်း ဖြစ်သည်။
HTTPS / secure context မရှိရင် JavaScript နဲ့ `getUserMedia` ကို ပြန်မရနိုင်ပါ။

## ပြင်ဆင်ချက်များ

- **Apache HTTPS**: `10.133.69.157`, `localhost`, `127.0.0.1`, `DESKTOP-OK45K0C` အတွက်
  SAN ပါတဲ့ self-signed cert အသစ် (2029 အထိ သက်တမ်း) ထုတ်ပြီး အစားထိုး။
  Per-user Trusted Root store ထဲ ထည့်ထားသဖြင့် browser warning မပေါ်။
- **Apache WebSocket proxy**: `mod_proxy_http` နှင့် `mod_proxy_wstunnel` ဖွင့်ပြီး
  `/app/` → `ws://127.0.0.1:8080/app/` ကို port 80 နှင့် 443 vhost နှစ်ခုလုံးမှာ proxy လုပ်။
  (port 80 ရှိ proxy က Flutter client ရဲ့ `/app/atutu-key` 404 ကိုပါ ပြေလည်စေ)
- **`public/web/app.js:595`**: realtime URL ကို hardcoded `:8080` အစား server က ပြန်ပေးတဲ့
  `realtime.url` (HTTPS မှာ `wss://10.133.69.157`) ကို သုံးအောင် ပြင်။
  `enterApp` မှာ `/app/config` load ပြီးမှ realtime connect ဖြစ်အောင် ပြင်သည်။
- **`public/web/app.js:783`**: error message ကို "secure connection မရှိ" နှင့်
  "browser မပံ့ပိုး" ဟူ၍ ခွဲပြ။
- **`public/web/index.html:361`**: cache အဟောင်း မသုံးအောင် `app.js?v=20261105-calls2` သို့ bump။
- `httpd -t` နဲ့ config စစ်ပြီး Apache ကို restart။

### Config backups

| File | Backup |
| --- | --- |
| `C:\xampp\apache\conf\httpd.conf` | `httpd.conf.bak-atutu` |
| `C:\xampp\apache\conf\extra\httpd-ssl.conf` | `httpd-ssl.conf.bak-atutu` |
| `C:\xampp\apache\conf\ssl.crt\server.crt` | `server.crt.bak-atutu` |
| `C:\xampp\apache\conf\ssl.key\server.key` | `server.key.bak-atutu` |

## သက်သေပြချက် (Verification)

- `https://10.133.69.157/Atutu/public/web/` → `isSecureContext: true`,
  `navigator.mediaDevices.getUserMedia` ရနိုင် (ဝင်ရောက်နိုင်၊ HTTP 200)
- `wss://10.133.69.157/app/atutu-key` → Apache မှတဆင့် `101 Switching Protocols`
  နှင့် Pusher `connection_established`
- HTTPS origin ပေါ်တွင် **video call အပြည့်**:
  - နှစ်ဖက်လုံး 10fps, 320×240
  - bot ဘက် inbound 93 frames / outbound 94 frames
  - app remote tile မှာ video render၊ timer လည်ပတ်၊ Mute / camera toggle အလုပ်
  - End နဲ့ ရှင်းရှင်းလင်းလင်း ပိတ်ပြီး DB status `ended`
- Audio call နှင့် backend tests (CallTest / ClientConfigTest / BroadcastTest) —
  34 tests, 209 assertions OK

## အသုံးပြုရန်

- Web app ကို `https://10.133.69.157/Atutu/public/web/` နဲ့ ဖွင့်ပါ။
  HTTPS origin သစ်ဖြစ်တာမို့ login တစ်ခါ ပြန်ဝင်ရနိုင်သည် (localStorage က origin အလိုက် ခွဲထားသည်)။
- တခြား device / phone ကနေ ဝင်ရင်တော့ cert ကို ထို device မှာ trust လုပ်ရန် လိုနိုင်သည်။
- HTTP URL ကနေ chat သုံးလို့ရဆဲဖြစ်ပြီး၊ call နှိပ်ရင် HTTPS သုံးဖို့ အသိပေးချက် ပြမည်။

## လက်ရှိ Run နေသော Services

| Service | Address |
| --- | --- |
| Apache (HTTP/HTTPS) | `0.0.0.0:80`, `0.0.0.0:443` |
| Laravel Reverb | `0.0.0.0:8080` (Apache `/app/` proxy မှတဆင့် `ws`/`wss`) |
| Laravel dev server (`php artisan serve`) | `127.0.0.1:8000` |
