#!/usr/bin/env bash
# ═══════════════════════════════════════════════════════════════════════
#  «🛟 مسیرِ پشتیبان»: TURN روی TLS و پورتِ ۴۴۳ برای سرورِ LiveKit
#
#  چرا؟ اینترنتِ همراه و بعضی شبکه‌ها UDP را می‌بندند یا محدود می‌کنند؛ آن‌وقت صدا و
#  تصویر فقط از راهِ «TURN روی TLS» می‌رسد. LiveKit به مرورگرها همیشه می‌گوید
#  «turns:<دامنه‌ی TURN>:443» — ولی روی این سرور پورتِ ۴۴۳ مالِ nginx (سایتِ wss) است
#  و TURN روی ۵۳۴۹ گوش می‌دهد؛ پس این مسیر تا حالا عملاً کار نمی‌کرد.
#
#  این اسکریپت:
#   ۱) یک زیردامنه‌ی جدا برای TURN می‌خواهد (مثلاً rtc.starmah.ir) که به همین VPS اشاره کند؛
#   ۲) برایش گواهیِ SSL می‌گیرد (certbot) — یا گواهیِ دستیِ شما را به کار می‌برد؛
#   ۳) جلوی پورتِ ۴۴۳ یک «تقسیم‌کننده» (nginx stream) می‌گذارد: اتصالِ turn.starmah.ir → TURN،
#      بقیه (سایتِ wss) → همان nginxِ قبلی؛
#   ۴) دامنه و گواهیِ TURN را در تنظیماتِ LiveKit می‌نویسد و سرویس‌ها را از نو راه می‌اندازد؛
#   ۵) نتیجه را می‌سنجد و اگر چیزی خراب شد، خودکار همه‌چیز را به حالتِ قبل برمی‌گرداند.
#
#  هیچ رمز یا کلیدی نمی‌خواهد و کلیدهای LiveKit را عوض نمی‌کند.
#
#  اجرا (روی VPS با root):
#      bash enable-turn-443.sh online.starmah.ir rtc.starmah.ir
#  گواهیِ دستی (اگر certbot به اینترنتِ بین‌الملل دسترسی ندارد):
#      TURN_CERT=/root/turn.crt TURN_KEY=/root/turn.key bash enable-turn-443.sh online.starmah.ir rtc.starmah.ir
#  برگشت به حالتِ قبل:
#      bash enable-turn-443.sh --undo
# ═══════════════════════════════════════════════════════════════════════
set -euo pipefail
say()  { printf '\n\033[1;35m▶ %s\033[0m\n' "$*"; }
ok()   { printf '\033[1;32m✔ %s\033[0m\n' "$*"; }
warn() { printf '\033[1;33m⚠ %s\033[0m\n' "$*"; }
die()  { printf '\033[1;31m✖ %s\033[0m\n' "$*"; exit 1; }
[ "$(id -u)" = 0 ] || die "با root اجرا کنید."

LK_CONF=${LK_CONF:-/etc/livekit/livekit.yaml}
NGX=${NGX:-/etc/nginx}
STREAM_CONF="$NGX/starmah-stream.conf"
BACKUP_ROOT=/root/starmah-turn443-backup
INNER=127.0.0.1:8443      # nginxِ سایت از این به بعد این‌جا (فقط داخلی)
TURN_TLS=5349

restart_all() {
  systemctl restart nginx
  systemctl restart livekit
  sleep 3
}

undo() {
  local dir="$1"
  [ -d "$dir" ] || die "پشتیبانی پیدا نشد: $dir"
  warn "برگرداندنِ تنظیماتِ قبلی از $dir"
  rm -f "$STREAM_CONF"
  sed -i '\|include '"$STREAM_CONF"';|d' "$NGX/nginx.conf"
  (cd "$dir" && find . -type f) | while read -r f; do
    f=${f#./}
    case "$f" in
      livekit.yaml) cp -a "$dir/$f" "$LK_CONF" ;;
      nginx/*) cp -a "$dir/$f" "$NGX/${f#nginx/}" ;;
    esac
  done
  nginx -t && restart_all || true
  ok "به حالتِ قبل برگشت."
}

if [ "${1:-}" = "--undo" ]; then
  # همیشه به حالتِ پیش از اولین اجرا (نه پشتیبانِ اجرای آخر که خودش تغییر کرده بود)
  [ -d "$BACKUP_ROOT/original" ] || die "پشتیبانِ حالتِ اول پیدا نشد ($BACKUP_ROOT/original)."
  undo "$BACKUP_ROOT/original"
  mv "$BACKUP_ROOT/original" "$BACKUP_ROOT/undone-$(date +%Y%m%d-%H%M%S)"
  exit 0
fi

DOMAIN="${1:-online.starmah.ir}"
TURN_DOMAIN="${2:-turn.${DOMAIN#*.}}"
[ "$TURN_DOMAIN" != "$DOMAIN" ] || die "دامنه‌ی TURN باید با دامنه‌ی سایتِ wss فرق کند (مثلاً turn.starmah.ir)."
[ -s "$LK_CONF" ] || die "فایلِ تنظیماتِ LiveKit پیدا نشد ($LK_CONF). این اسکریپت برای سرورِ نصب‌شده با install-livekit.sh است."
command -v nginx >/dev/null || die "nginx نصب نیست."
SITE=$(grep -Rl "server_name[^;]*\b${DOMAIN//./\\.}\b" "$NGX/sites-enabled/" 2>/dev/null | head -1 || true)
[ -n "$SITE" ] && SITE=$(readlink -f "$SITE")
[ -n "$SITE" ] || die "تنظیمِ nginx برای $DOMAIN پیدا نشد."

# ── ۱) DNS ───────────────────────────────────────────────────────────────
say "۱/۶ بررسیِ دامنه‌ی $TURN_DOMAIN"
PUBLIC_IP="${PUBLIC_IP:-$(ip -4 route get 1.1.1.1 2>/dev/null | awk '{for(i=1;i<=NF;i++) if($i=="src"){print $(i+1); exit}}')}"
[ -n "$PUBLIC_IP" ] || PUBLIC_IP=$(hostname -I | awk '{print $1}')
DNS_IP=$(getent ahostsv4 "$TURN_DOMAIN" 2>/dev/null | awk 'NR==1{print $1}' || true)
SITE_IP=$(getent ahostsv4 "$DOMAIN" 2>/dev/null | awk 'NR==1{print $1}' || true)
if [ "$DNS_IP" != "$PUBLIC_IP" ] && [ "$DNS_IP" != "$SITE_IP" ] && [ "${FORCE:-0}" != 1 ]; then
  warn "$TURN_DOMAIN الان به «${DNS_IP:-هیچ‌جا}» اشاره می‌کند، نه به این سرور ($PUBLIC_IP)."
  die "در cPanel ← Zone Editor یک رکوردِ A بسازید: نام «${TURN_DOMAIN%%.*}» و مقدار «$PUBLIC_IP». چند دقیقه صبر کنید و دوباره اجرا کنید."
fi
ok "$TURN_DOMAIN → ${DNS_IP:-?}"

# ── ۲) ماژولِ stream برای nginx ─────────────────────────────────────────
say "۲/۶ آماده کردنِ nginx (ماژولِ stream)"
# nginxِ اوبونتو stream را جدا دارد (--with-stream=dynamic)؛ «--with-stream_ssl_module» یعنی داخلی نیست.
# فقط «--with-stream» به‌تنهایی یعنی داخلِ خودِ nginx است.
if ! nginx -V 2>&1 | tr ' ' '\n' | grep -qx -- '--with-stream'; then
  if [ ! -e /usr/lib/nginx/modules/ngx_stream_module.so ]; then
    export DEBIAN_FRONTEND=noninteractive
    apt-get update -y >/dev/null || true
    apt-get install -y libnginx-mod-stream >/dev/null || die "ماژولِ stream نصب نشد. دستی بزنید: apt-get update && apt-get install -y libnginx-mod-stream — بعد دوباره همین اسکریپت."
  fi
  if ! grep -Rqs ngx_stream_module "$NGX/modules-enabled/" "$NGX/nginx.conf"; then
    mkdir -p "$NGX/modules-enabled"
    echo 'load_module modules/ngx_stream_module.so;' > "$NGX/modules-enabled/50-mod-stream.conf"
  fi
fi
# پیش از هر تغییری مطمئن شو nginx واقعاً «stream» و «ssl_preread» را می‌شناسد
TST=$(mktemp)
printf 'include %s/modules-enabled/*.conf;\nevents {}\nstream { server { listen 127.0.0.1:65011; ssl_preread on; return ok; } }\n' "$NGX" > "$TST"
if ! nginx -t -q -c "$TST" 2>/tmp/starmah-stream-test.txt; then
  cat /tmp/starmah-stream-test.txt; rm -f "$TST"
  die "nginx ماژولِ stream را نمی‌شناسد (خطای بالا). هیچ تغییری داده نشد."
fi
rm -f "$TST"
ok "stream آماده است"

# ── پشتیبان ─────────────────────────────────────────────────────────────
BK="$BACKUP_ROOT/$(date +%Y%m%d-%H%M%S)"
mkdir -p "$BK/nginx/sites-available"
cp -a "$LK_CONF" "$BK/livekit.yaml"
cp -a "$NGX/nginx.conf" "$BK/nginx/nginx.conf"
for f in "$SITE" $(grep -RlE 'listen\s+(\[::\]:)?443\b' "$NGX/sites-enabled/" 2>/dev/null | xargs -r readlink -f | sort -u); do
  mkdir -p "$BK/nginx/$(dirname "${f#"$NGX"/}")"
  cp -a "$f" "$BK/nginx/${f#"$NGX"/}"
done
# حالتِ پیش از اولین اجرا جدا نگه داشته می‌شود (برای --undo)
[ -d "$BACKUP_ROOT/original" ] || cp -a "$BK" "$BACKUP_ROOT/original"
trap 'warn "خطا پیش آمد."; undo "$BK"; exit 1' ERR
ok "پشتیبان: $BK"

# ── ۳) گواهی برای دامنه‌ی TURN ─────────────────────────────────────────
say "۳/۶ گواهیِ SSL برای $TURN_DOMAIN"
if [ -n "${TURN_CERT:-}" ]; then
  [ -s "$TURN_CERT" ] && [ -s "${TURN_KEY:-}" ] || die "TURN_CERT و TURN_KEY باید هر دو فایلِ موجود باشند."
  mkdir -p /etc/livekit/ssl; chmod 700 /etc/livekit/ssl
  cp "$TURN_CERT" "/etc/livekit/ssl/$TURN_DOMAIN.crt"; cp "$TURN_KEY" "/etc/livekit/ssl/$TURN_DOMAIN.key"
  chmod 600 "/etc/livekit/ssl/$TURN_DOMAIN.key"
  CERT="/etc/livekit/ssl/$TURN_DOMAIN.crt"; KEY="/etc/livekit/ssl/$TURN_DOMAIN.key"
else
  CERT="/etc/letsencrypt/live/$TURN_DOMAIN/fullchain.pem"; KEY="/etc/letsencrypt/live/$TURN_DOMAIN/privkey.pem"
  if [ ! -s "$CERT" ]; then
    # چالشِ certbot روی پورتِ ۸۰ پاسخ داده می‌شود (certbot خودش بلوکِ موقت می‌سازد)
    certbot certonly --nginx -d "$TURN_DOMAIN" --non-interactive --agree-tos --register-unsafely-without-email \
      || die "گواهی صادر نشد (معمولاً یعنی اینترنتِ بین‌المللِ VPS بسته است). گواهی را جای دیگر بگیرید و با TURN_CERT=… TURN_KEY=… دوباره اجرا کنید."
  fi
  # پس از تمدیدِ خودکار، LiveKit گواهیِ تازه را بخواند
  mkdir -p /etc/letsencrypt/renewal-hooks/deploy
  printf '#!/bin/sh\nsystemctl restart livekit\n' > /etc/letsencrypt/renewal-hooks/deploy/livekit.sh
  chmod +x /etc/letsencrypt/renewal-hooks/deploy/livekit.sh
fi
ok "گواهی: $CERT"

# ── ۴) تنظیماتِ LiveKit ────────────────────────────────────────────────
say "۴/۶ نوشتنِ دامنه و گواهیِ TURN در تنظیماتِ LiveKit"
python3 - "$LK_CONF" "$TURN_DOMAIN" "$CERT" "$KEY" "$TURN_TLS" <<'PY'
import re, sys
path, dom, cert, key, port = sys.argv[1:]
lines = open(path, encoding='utf-8').read().split('\n')
try:
    i = next(n for n, l in enumerate(lines) if re.match(r'^turn:\s*$', l))
except StopIteration:
    sys.exit('بخشِ turn: در livekit.yaml نیست')
j = i + 1
while j < len(lines) and (lines[j].startswith(' ') or lines[j].strip() == '' or lines[j].lstrip().startswith('#')):
    j += 1
block = [l for l in lines[i + 1:j] if not re.match(r'^\s+(domain|tls_port|cert_file|key_file|external_tls|enabled):', l)]
while block and block[-1].strip() == '':
    block.pop()
new = ['  enabled: true', f'  domain: {dom}', f'  tls_port: {port}', f'  cert_file: {cert}', f'  key_file: {key}'] + block
lines[i + 1:j] = new + ['']
open(path, 'w', encoding='utf-8').write('\n'.join(lines))
PY
chmod 600 "$LK_CONF"
ok "livekit.yaml به‌روز شد (domain: $TURN_DOMAIN، tls_port: $TURN_TLS)"

# ── ۵) پورتِ ۴۴۳: تقسیم بر اساسِ نامِ دامنه ────────────────────────────
say "۵/۶ تقسیمِ پورتِ ۴۴۳ (سایت ↔ TURN)"
# سایت‌هایی که روی ۴۴۳ گوش می‌دهند → 127.0.0.1:8443 (نسخه‌ی IPv6 حذف می‌شود؛ stream خودش روی هر دو گوش می‌دهد)
for f in $(grep -RlE 'listen\s+(\[::\]:)?443\b' "$NGX/sites-enabled/" 2>/dev/null | xargs -r readlink -f | sort -u); do
  sed -i -E '/listen\s+\[::\]:443\b/d' "$f"
  sed -i -E "s/listen\s+443\b([^;]*);/listen ${INNER}\1;/" "$f"
done
V6=""
[ -s /proc/net/if_inet6 ] && V6="        listen [::]:443;"
cat > "$STREAM_CONF" <<NGX
# ستاره ماه: پورتِ ۴۴۳ بینِ سایت (wss) و TURN/TLS تقسیم می‌شود (بر اساسِ نامِ دامنه در TLS)
stream {
    map \$ssl_preread_server_name \$starmah_443 {
        ${TURN_DOMAIN}  127.0.0.1:${TURN_TLS};
        default         ${INNER};
    }
    server {
        listen 443;
${V6}
        ssl_preread on;
        proxy_pass \$starmah_443;
        proxy_connect_timeout 5s;
        proxy_timeout 1h;
    }
}
NGX
grep -q "include $STREAM_CONF;" "$NGX/nginx.conf" || printf '\ninclude %s;\n' "$STREAM_CONF" >> "$NGX/nginx.conf"
nginx -t
ok "nginx تأیید شد"

# ── ۶) راه‌اندازی و سنجش ───────────────────────────────────────────────
say "۶/۶ راه‌اندازیِ دوباره و سنجش"
restart_all
fail=""
systemctl is-active --quiet livekit || fail="LiveKit بالا نیامد"
systemctl is-active --quiet nginx || fail="${fail:+$fail؛ }nginx بالا نیامد"
curl -fsS --max-time 10 --resolve "${DOMAIN}:443:127.0.0.1" "https://${DOMAIN}/" >/dev/null || fail="${fail:+$fail؛ }https://${DOMAIN} جواب نداد"
CN=$(echo | timeout 8 openssl s_client -connect 127.0.0.1:443 -servername "$TURN_DOMAIN" 2>/dev/null | openssl x509 -noout -subject -ext subjectAltName 2>/dev/null || true)
echo "$CN" | grep -q "$TURN_DOMAIN" || fail="${fail:+$fail؛ }TURN روی ۴۴۳ گواهیِ $TURN_DOMAIN را نشان نداد"
if [ -n "$fail" ]; then
  journalctl -u livekit -n 20 --no-pager 2>/dev/null || true
  trap - ERR
  undo "$BK"
  die "$fail — همه‌چیز به حالتِ قبل برگشت. خروجیِ بالا را بفرستید."
fi
trap - ERR
ok "سایت (wss) روی ۴۴۳ مثلِ قبل جواب می‌دهد"
ok "TURN/TLS روی ${TURN_DOMAIN}:443 فعال است"
printf '\n\033[1;32m════════ تمام شد 🎉 ════════\033[0m\n'
printf 'حالا در سایت «🔍 آزمایشِ اتصال» را اجرا کنید؛ قدمِ «🛟 مسیرِ پشتیبان» باید «TLS» نشان دهد.\n'
printf 'برگشت به حالتِ قبل (اگر لازم شد):  bash %s --undo\n\n' "$0"
