#!/usr/bin/env bash
# =============================================================================
#  GX-Toolbox by KeinFabi  –  Testshop, Backups, Sicherheit & Updates für Gambio GX
#
#  Läuft per SSH auf dem Server, auf dem der Shop liegt:   bash gambio-toolbox.sh
#  Benötigt: bash, mysql/mysqldump (oder mariadb/mariadb-dump), perl, tar, gzip,
#            rsync (empfohlen)
#
#  1) Testshop anlegen / neu aufsetzen (Kopie vom Live-Shop)
#     - eigene (Sub-)Domain oder Unterordner, auch ganz neu inkl. Test-DB + Webserver
#     - Shop-Key, Gambio Hub, Store, Google (Merchant Center/Ads/Analytics) getrennt; E-Mails blockiert; Zahlungsarten,
#       Zeitgesteuerte Aufgaben aus; offline; noindex; Verzeichnisschutz
#     - Live-Shop bleibt online (auf Wunsch für die Dauer der Kopie offline)
#  2) Backup jetzt erstellen (komplett / nur Datenbank / nur Dateien)
#  3) Automatische Backups: täglich komplett + Datenbank mehrmals täglich,
#     Aufbewahrung täglich/wöchentlich/monatlich, Prüfsummen, Platzprüfung,
#     Spiegelung auf zweiten Server, Mail bei Fehlern
#  4) Backups anzeigen, prüfen, löschen
#  5) Backup wiederherstellen (mit Sicherheitskopie vorher)
#  6-9) nutzen das Modul GX-Toolbox im Shop (wird bei Bedarf installiert), per PHP-Kommandozeile:
#  6) Zustand & Sicherheit: Ampel-Übersicht, Sicherheits-Check (Schadcode, veränderte Dateien),
#     Überbleibsel alter Gambio-Versionen entfernen
#  7) Zusatzfunktionen: Wartungsmodus, Cache leeren/aufwärmen, Aufräumen, Datenbank optimieren,
#     Fehlerprotokolle, Systeminfo, PayPal-Hinweis
#  8) Gambio-Update einspielen (Testshop zuerst, Live mit Backup)
#  9) GX-Toolbox-Modul aktualisieren
#
#  Aufruf direkt:  --testshop | --backup | --auto | --list | --restore | --zustand | --extras | --update | --modul
#  Ohne Menü:      --toolbox <shop-ordner> <befehl> …   (Liste: --toolbox <shop-ordner> hilfe)
#  Aus cron:       --auto-backup <konfig> voll|db
#
#  Neueste Fassung (signiert):  curl -fsSLO https://updates.keinfabi.de/gambio-toolbox.sh && bash gambio-toolbox.sh
#  Ersatzquelle:                https://github.com/KeinFabi/gx-toolbox  (Datei gambio-toolbox.sh)
#  Beim Start prüft das Skript, ob es eine neuere Fassung gibt (Signatur wird vor dem Austausch geprüft).
# =============================================================================
# Das ganze Skript steht in { ... }: Bash liest es so vor dem Start vollständig ein,
# ein Austausch der Datei während eines Laufs kann ihn nicht mehr durcheinanderbringen.
{
SCRIPT_VERSION=2026.12.22.2
SH_URL=https://updates.keinfabi.de/gambio-toolbox.sh
ORIG_ARGS=("$@")
set -Eeuo pipefail
umask 022
export PERL_BADLANG=0

# ---------- Farben (nur im Terminal; in Logdateien ohne) --------------------
if [[ -t 1 && ${TERM-dumb} != dumb && -z ${NO_COLOR-} ]]; then
  C_R=$'\e[1;31m'; C_G=$'\e[1;32m'; C_Y=$'\e[1;33m'; C_BL=$'\e[1;34m'; C_M=$'\e[1;35m'
  C_C=$'\e[1;36m'; C_B=$'\e[1m'; C_D=$'\e[2m'; C_0=$'\e[0m'
else
  C_R=""; C_G=""; C_Y=""; C_BL=""; C_M=""; C_C=""; C_B=""; C_D=""; C_0=""
fi

banner() {
  local l=(
    '   ______ _  __      ______            ____              '
    '  / ____/| |/ /     /_  __/___  ____  / / /_  ____  _  __'
    ' / / __  |   /______ / / / __ \/ __ \/ / __ \/ __ \| |/_/'
    '/ /_/ / /   /_____// / / /_/ / /_/ / / /_/ / /_/ />  <  '
    '\____/ /_/|_|      /_/  \____/\____/_/_.___/\____/_/|_|  '
  )
  local c=("$C_C" "$C_C" "$C_BL" "$C_BL" "$C_M") i
  echo
  for i in "${!l[@]}"; do echo "${c[i]}${l[i]}${C_0}"; done
  echo "${C_D}                                              by ${C_0}${C_Y}KeinFabi${C_0}"
  echo "${C_D}  Testshop, Backups, Sicherheit & Updates für Gambio GX · Fassung $SCRIPT_VERSION${C_0}"
}

# ---------- Hilfsfunktionen -------------------------------------------------
info() { echo "${C_G}✔${C_0} $*"; }
warn() { echo "${C_Y}⚠ WARNUNG:${C_0} $*" >&2; }
ON_DIE=""
die()  { echo "${C_R}✖ FEHLER:${C_0} $*" >&2; [[ -n $ON_DIE ]] && "$ON_DIE" "$*"; exit 1; }
head1(){ echo; echo "${C_C}━━ ${C_B}$*${C_0}${C_C} ━━${C_0}"; }
item() { echo "  ${C_Y}$1)${C_0} $2"; }   # Menüpunkt
eof() { echo; die "Eingabe beendet – abgebrochen, nichts wurde verändert."; }
ask() { # ask VAR "Frage" "Default"
  local __var=$1 __q=$2 __def=${3-} __ans
  if [[ -n $__def ]]; then read -r -p "$__q [$__def]: " __ans || eof; __ans=${__ans:-$__def}
  else read -r -p "$__q: " __ans || eof; fi
  printf -v "$__var" '%s' "$__ans"
}
ask_secret() { # ask_secret VAR "Frage" "Default (wird nicht angezeigt)"
  local __var=$1 __q=$2 __def=${3-} __ans
  if [[ -n $__def ]]; then read -r -s -p "$__q [Enter = vorhandenen Wert behalten]: " __ans || eof; __ans=${__ans:-$__def}
  else read -r -s -p "$__q: " __ans || eof; fi
  echo
  printf -v "$__var" '%s' "$__ans"
}
yesno() { # yesno "Frage" j|n
  local ans def=${2:-n}
  read -r -p "$1 [$( [[ $def == j ]] && echo 'J/n' || echo 'j/N')]: " ans || eof
  ans=${ans:-$def}; [[ $ans =~ ^[jJyY] ]]
}
randpw() { # feste Menge Zufallsbytes lesen -> kein "Broken pipe" von tr
  local p; p=$(head -c 1024 /dev/urandom | LC_ALL=C tr -dc 'A-Za-z0-9')
  printf '%s' "${p:0:${1:-20}}"
}

TMPDIR_SCRIPT=$(mktemp -d)
cleanup() { # läuft immer beim Beenden – auch bei Fehler oder Strg+C
  (( ${LIVE_OFF_ACTIVE:-0} )) && { live_online_again || true; }
  [[ -n ${BK_INPROGRESS-} ]] && rm -rf -- "$BK_INPROGRESS"
  rm -rf "$TMPDIR_SCRIPT"
}
trap cleanup EXIT
trap 'exit 130' INT TERM
trap 'exit 129' HUP   # SSH-Verbindung weg -> geordnet aufräumen (Live-Shop zurück)
trap 'die "Abbruch in Zeile $LINENO (Befehl: $BASH_COMMAND)"' ERR

# DB-Zugang aus Gambio-configure.php lesen -> 4 Zeilen: host, user, pass, name
read_db_from_config() {
  perl -0777 -ne '
    my $S = qr{\s*,(?:[ \t]*//[^\n]*)?\s*};   # Komma, optional mit // Kommentar (GX v26)
    if (/^\s*define_database\(\s*(["\x27])(.*?)\1$S(["\x27])(.*?)\3$S(["\x27])(.*?)\5$S(["\x27])(.*?)\7/ms) {
      print join("\n", map { (my $x = $_) =~ s/\\([\x27\\])/$1/g; $x } ($2, $4, $6, $8)), "\n"; exit;
    }
    my %v;
    for my $c (qw(DB_SERVER DB_SERVER_USERNAME DB_SERVER_PASSWORD DB_DATABASE)) {
      $v{$c} = $1 if /^\s*define\(\s*["\x27]$c["\x27]\s*,\s*["\x27](.*?)["\x27]\s*\)/m;
    }
    print join("\n", map { $v{$_} // "" } qw(DB_SERVER DB_SERVER_USERNAME DB_SERVER_PASSWORD DB_DATABASE)), "\n";
  ' "$1"
}

# Host (ohne Schema) und Schema aus HTTPS_SERVER / HTTP_SERVER lesen
read_url_from_config() { # -> "https://host" (erste gefundene Variante, HTTPS bevorzugt wenn ENABLE_SSL)
  perl -0777 -ne '
    my $ssl = /^\s*define\(\s*["\x27]ENABLE_SSL["\x27]\s*,\s*["\x27]?true/mi ? 1 : 0;
    my %u;
    for my $c (qw(HTTPS_SERVER HTTP_SERVER)) {
      $u{$c} = $1 if /^\s*define\(\s*["\x27]$c["\x27]\s*,\s*["\x27](.*?)["\x27]/m;
    }
    my $url = $ssl ? ($u{HTTPS_SERVER} // $u{HTTP_SERVER}) : ($u{HTTP_SERVER} // $u{HTTPS_SERVER});
    $url =~ s#/+$##; print $url // "";' "$1"
}

# mysql-Optionsdatei schreiben (Passwort nicht in der Prozessliste)
write_cnf() { # write_cnf datei host user pass
  local f=$1 host=$2 user=$3 pass=$4 port="" sock=""
  if [[ $host == *:* ]]; then
    local rest=${host#*:}; host=${host%%:*}
    if [[ $rest =~ ^[0-9]+$ ]]; then port=$rest; else sock=$rest; fi
  fi
  pass=${pass//\\/\\\\}; pass=${pass//\"/\\\"}
  ( umask 077
    { echo "[client]"
      echo "host=$host"
      echo "user=$user"
      echo "password=\"$pass\""
      [[ -n $port ]] && echo "port=$port"
      [[ -n $sock ]] && echo "socket=$sock"
      true
    } > "$f" )
}
sql_str() { local s=${1//\\/\\\\}; s=${s//\'/\'\'}; printf "'%s'" "$s"; }

# ---------- Voraussetzungen -------------------------------------------------
MYSQL=$(command -v mysql || command -v mariadb || true)
MYSQLDUMP=$(command -v mysqldump || command -v mariadb-dump || true)
[[ -n $MYSQL && -n $MYSQLDUMP ]] || die "mysql/mysqldump nicht gefunden."
command -v perl >/dev/null || die "perl nicht gefunden."
HAVE_RSYNC=0; command -v rsync >/dev/null && HAVE_RSYNC=1
IS_ROOT=0; [[ $EUID -eq 0 ]] && IS_ROOT=1

# =============================================================================
#  Gemeinsame Bausteine: Shops finden, Shop laden, Cache leeren
# =============================================================================
bad() { echo "${C_Y}  -> $*${C_0}" >&2; }   # Hinweis bei falscher Eingabe, dann erneut fragen
hsize() { numfmt --to=iec --suffix=B "${1:-0}" 2>/dev/null || echo "${1:-0} Bytes"; }
NICE=(nice -n 19); ionice -c3 true 2>/dev/null && NICE=(ionice -c3 nice -n 19)

is_testshop_dir() { [[ -f $1/robots.txt ]] && [[ $(tr -d '\r' < "$1/robots.txt") == $'User-agent: *\nDisallow: /' ]]; }

# Prüft die Test-Domain: steht sie im DNS, zeigt sie auf diesen Server (bzw. den des
# Live-Shops) und liefert der Webserver für sie wirklich den Testshop-Ordner aus?
# Letzteres per Probedatei – nur wenn die Domain hier schon eingerichtet ist.
domain_check() {
  local host=${TEST_HOST%%:*} ips mine liveips ip hit=0 probe token code body u res=""
  command -v getent >/dev/null || return 0
  ips=$(getent ahosts "$host" 2>/dev/null | awk '{print $1}' | sort -u | paste -sd ' ' - || true)
  if [[ -z $ips ]]; then
    warn "$host steht (noch) nicht im DNS – beim Domain-Anbieter einen Eintrag auf diesen Server anlegen."
    (( SETUP_SSL )) && warn "Das SSL-Zertifikat (certbot) klappt erst, wenn die Domain auf diesen Server zeigt."
    return 0
  fi
  mine=$( { hostname -I 2>/dev/null || true; ip -o addr show 2>/dev/null | awk '{sub("/.*","",$4); print $4}' || true; } | tr ' ' '\n' | sort -u | paste -sd ' ' - || true)
  liveips=$(getent ahosts "${LIVE_HOST%%:*}" 2>/dev/null | awk '{print $1}' | sort -u | paste -sd ' ' - || true)
  for ip in $ips; do [[ " $mine $liveips " == *" $ip "* ]] && hit=1; done
  if (( hit )); then
    info "DNS: $host → $ips (dieser Server)."
  else
    warn "DNS: $host zeigt auf $ips – das ist NICHT dieser Server${liveips:+ (Live-Shop: $liveips)}."
    warn "Der Testshop wäre unter dieser Adresse nicht erreichbar. Bitte den DNS-Eintrag prüfen."
    (( SETUP_SSL )) && warn "Das SSL-Zertifikat (certbot) wird so fehlschlagen."
    return 0
  fi
  # Probedatei: nur sinnvoll, wenn der Webserver die Domain schon kennt (nicht bei neu anzulegendem vhost)
  (( SETUP_VHOST )) && return 0
  [[ -d $TEST_DIR && -w $TEST_DIR ]] && command -v curl >/dev/null || return 0
  token=$(randpw 24); probe="gxtb-probe-$(randpw 10).txt"
  printf '%s' "$token" > "$TEST_DIR/$probe" || return 0
  for u in "$LIVE_SCHEME://$TEST_HOST/$probe" "http://$TEST_HOST/$probe"; do
    body=$(curl -sk --max-time 8 -w '\n%{http_code}' "$u" 2>/dev/null || true)
    code=${body##*$'\n'}; body=${body%$'\n'*}
    if [[ $code == 200 && $body == "$token" ]]; then res=ok; break
    elif [[ $code == 401 ]]; then res=auth
    elif [[ -z $res && $code != 000 ]]; then res="HTTP $code"; fi
  done
  rm -f "$TEST_DIR/$probe"
  case $res in
    ok)   info "Domain geprüft: $TEST_HOST liefert genau den Ordner $TEST_REAL aus." ;;
    auth) warn "Ob $TEST_HOST auf $TEST_REAL zeigt, ließ sich nicht prüfen (Verzeichnisschutz)." ;;
    "")   warn "$TEST_HOST antwortet nicht – Webserver/Domain beim Hoster prüfen." ;;
    *)    warn "$TEST_HOST liefert NICHT den Ordner $TEST_REAL aus ($res statt der Probedatei)."
          warn "Bitte beim Hoster prüfen, welches Verzeichnis die Domain verwendet." ;;
  esac
}

FOUND=(); DEF_LIVE=""
find_shops() { # sucht installierte Gambio-Shops -> FOUND, DEF_LIVE; zeigt Liste
  local d i=0 url tag cand=() db=()
  FOUND=(); DEF_LIVE=""
  mapfile -t cand < <(timeout 30 find /var/www /srv /home /usr/share/nginx /opt "$HOME" -maxdepth 7 \
      -path '*/admin/includes/configure.php' -not -path '*/cache/*' -not -path '*/Shopsystem/Dateien/*' 2>/dev/null \
    | sed 's#/admin/includes/configure.php$##' | sort -u || true)
  for d in "${cand[@]}"; do   # nur echte, installierte Shops (configure.php mit Domain + Datenbank)
    [[ -n $(read_url_from_config "$d/includes/configure.php" 2>/dev/null || true) ]] || continue
    mapfile -t db < <(read_db_from_config "$d/includes/configure.php" 2>/dev/null || true)
    [[ -n ${db[3]-} ]] && FOUND+=("$d")
  done
  (( ${#FOUND[@]} )) || return 0
  echo "Gefundene Gambio-Shops auf diesem Server:"
  for d in "${FOUND[@]}"; do
    i=$((i+1)); url=$(read_url_from_config "$d/includes/configure.php" 2>/dev/null || true); tag=""
    if is_testshop_dir "$d"; then tag=" (sieht nach Testshop aus)"
    elif [[ -z $DEF_LIVE ]]; then DEF_LIVE=$i; fi
    printf '  %d) %-40s %s%s\n' "$i" "$d" "${url:-?}" "$tag"
  done
  echo "Nummer wählen oder einen anderen Pfad eintippen."
}

choose_shop() { # choose_shop VAR "Frage" -> Pfad eines Gambio-Shops
  local __out=$1 __frage=$2 __d=""
  while :; do
    ask __d "$__frage" "${DEF_LIVE:-}"
    if [[ $__d =~ ^[0-9]+$ ]]; then
      if (( __d >= 1 && __d <= ${#FOUND[@]} )); then __d=${FOUND[__d-1]}
      else bad "Bitte eine Nummer aus der Liste (1-${#FOUND[@]}) oder einen Pfad eingeben."; __d=""; continue; fi
    fi
    __d=${__d%/}
    if [[ -z $__d ]]; then bad "Bitte Nummer oder Pfad eingeben (z.B. /var/www/meinshop)."
    elif [[ $__d != /* ]]; then bad "Der Pfad muss mit / beginnen, z.B. /var/www/meinshop"; __d=""
    elif [[ ! -f $__d/includes/configure.php ]]; then bad "In $__d liegt kein Gambio-Shop (includes/configure.php fehlt)."; __d=""
    else break; fi
  done
  printf -v "$__out" '%s' "$__d"
}

shop_version() { # Gambio-Version aus dem Code lesen
  local v=""
  v=$(sed -nE "s/.*const VERSION = '([^']+)'.*/\1/p" "$1/GambioCore/Application/Application.php" 2>/dev/null | head -1)
  [[ -n $v ]] || v=$(sed -nE "s/.*gx_version *= *'([^']+)'.*/\1/p" "$1/release_info.php" 2>/dev/null | head -1)
  echo "${v:-unbekannt}"
}

load_shop() { # load_shop DIR -> S_DIR S_REAL S_URL S_HOST S_SLUG S_DB[] S_VERSION, shop_sql()
  S_DIR=${1%/}; S_REAL=$(cd "$S_DIR" && pwd -P)
  mapfile -t S_DB < <(read_db_from_config "$S_DIR/includes/configure.php")
  S_URL=$(read_url_from_config "$S_DIR/includes/configure.php")
  S_HOST=${S_URL#*://}; S_HOST=${S_HOST%%/*}
  S_SLUG=$(printf '%s' "${S_HOST:-$(basename "$S_REAL")}" | tr -c 'A-Za-z0-9.-' '_')
  S_CNF=$TMPDIR_SCRIPT/shop.cnf
  write_cnf "$S_CNF" "${S_DB[0]-}" "${S_DB[1]-}" "${S_DB[2]-}"
  shop_sql -e 'SELECT 1' >/dev/null 2>&1 \
    || die "Keine Verbindung zur Datenbank von $S_DIR (Zugang aus includes/configure.php)."
  S_VERSION=$(shop_version "$S_REAL")
}
shop_sql() { "$MYSQL" --defaults-extra-file="$S_CNF" "${S_DB[3]}" "$@"; }

sub_shops() { # Unterordner, die selbst ein Gambio-Shop sind (z.B. Testshop im Live-Shop)
  local d; for d in "$1"/*/; do d=${d%/}
    [[ -f $d/includes/configure.php && -f $d/admin/includes/configure.php ]] && basename "$d"
  done; true
}

# Besitzer reparieren, ohne die vorhandenen anzutasten: Nur was root gehört (vom Skript als
# root angelegt oder umgeschrieben), bekommt den Besitzer des gleichen Pfads in der VORLAGE,
# sonst den seines Elternordners. Rechte/Besitzer aus rsync -a / tar -p bleiben so erhalten.
fix_owner() { # fix_owner ZIEL [VORLAGE-SHOPDIR]
  local dst=${1%/} src=${2%/} f rel ref
  (( IS_ROOT )) || return 0
  [[ $(stat -c %u "$dst") == 0 ]] && chown --reference="$(dirname "$dst")" "$dst"
  while IFS= read -r -d '' f; do
    rel=${f#"$dst"}; ref=""
    [[ -n $src && -e $src$rel ]] && ref=$src$rel
    [[ -n $ref ]] || ref=$(dirname "$f")
    chown -h --reference="$ref" "$f" 2>/dev/null || true
  done < <(find "$dst" -mindepth 1 -user 0 -print0)
}

# Benutzer:Gruppe, unter dem PHP den Shop ausführt (aus vhost -> php-fpm-Pool, sonst Apache-Benutzer).
# Leer, wenn nicht sicher erkennbar.
php_user() { # php_user VHOST-DATEI
  local vf=${1-} sock="" pool="" u="" g=""
  if [[ -n $vf && -f $vf ]]; then
    sock=$(grep -v '^\s*#' "$vf" | grep -oE 'unix:/[^|";[:space:]]+' | head -1 || true); sock=${sock#unix:}
  fi
  if [[ -n $sock ]]; then
    pool=$(grep -lE "^[[:space:]]*listen[[:space:]]*=[[:space:]]*\"?${sock//./\\.}\"?[[:space:]]*$" \
           /etc/php/*/fpm/pool.d/*.conf /etc/php-fpm.d/*.conf /etc/php*/php-fpm.d/*.conf 2>/dev/null | head -1 || true)
    if [[ -n $pool ]]; then
      u=$(sed -nE 's/^[[:space:]]*user[[:space:]]*=[[:space:]]*"?([^"[:space:];]+).*/\1/p' "$pool" | head -1)
      g=$(sed -nE 's/^[[:space:]]*group[[:space:]]*=[[:space:]]*"?([^"[:space:];]+).*/\1/p' "$pool" | head -1)
    fi
  elif [[ $WEBSERVER == apache && -f /etc/apache2/envvars ]]; then   # mod_php: PHP = Apache-Benutzer
    u=$(set +eu; . /etc/apache2/envvars >/dev/null 2>&1; echo "${APACHE_RUN_USER-}") || u=""
    g=$(set +eu; . /etc/apache2/envvars >/dev/null 2>&1; echo "${APACHE_RUN_GROUP-}") || g=""
  fi
  [[ -n $u && $u != root ]] && id -u "$u" >/dev/null 2>&1 || return 0
  [[ -n $g ]] && getent group "$g" >/dev/null || g=$(id -gn "$u")
  echo "$u:$g"
}

clear_cache() { # clear_cache SHOPDIR [VORLAGE-SHOPDIR für Besitzer]
  local s=$1 d
  mkdir -p "$s"/cache/{cronjobs,sessions,smarty}
  for d in "$s"/cache "$s"/cache/{cronjobs,sessions,smarty}; do [[ -f $d/index.html ]] || : > "$d/index.html"; done
  find "$s/cache" -type f ! -name '.htaccess' ! -name 'index.html' -delete
  find "$s/cache" -type d -exec chmod 777 {} +
  fix_owner "$s" "${2:-}"
  true
}

# =============================================================================
#  BACKUPS
#  Ablage:  <Backup-Ordner>/<JJJJ-MM-TT_HHMMSS>_<voll|db|dateien>_<manuell|auto|vor-wiederherstellung>/
#           datenbank.sql.gz  dateien.tar.gz  info.txt  SHA256SUMS  .komplett
#  Aufbewahrung (nur automatische Backups): Großvater-Vater-Sohn
#           X tägliche + Y wöchentliche + Z monatliche Vollbackups,
#           Datenbank-Zwischensicherungen für N Stunden.
#           Manuelle Backups und Sicherheitskopien löscht das Skript nie selbst.
# =============================================================================
if (( IS_ROOT )); then BK_ROOT_DEFAULT=/var/backups/gambio; CONF_DIR=/etc/gambio-toolbox; INSTALL_PATH=/usr/local/sbin/gambio-toolbox
else BK_ROOT_DEFAULT=$HOME/gambio-backups; CONF_DIR=$HOME/.config/gambio-toolbox; INSTALL_PATH=$HOME/bin/gambio-toolbox; fi

AUTO=0; BK_INPROGRESS=""
log() { if (( AUTO )); then echo "$(date '+%F %T') $*"; else info "$*"; fi; }

check_dest() { # check_dest PFAD -> Fehlermeldung oder leer
  local r; r=$(realpath -m "$1")
  [[ $1 == /* ]] || { echo "Der Pfad muss mit / beginnen."; return; }
  [[ ${#r} -gt 4 && $r != "$HOME" ]] || { echo "Dieses Verzeichnis ist zu allgemein: $r"; return; }
  [[ $r/ != "$S_REAL"/* && $S_REAL/ != "$r"/* ]] || { echo "Der Backup-Ordner darf nicht im Shop liegen (wäre aus dem Internet abrufbar)."; return; }
  local f; for f in "${FOUND[@]}"; do
    [[ $r/ == "$(cd "$f" && pwd -P)"/* ]] && { echo "Der Backup-Ordner liegt im Shop $f (wäre aus dem Internet abrufbar)."; return; }
  done
  true
}

conf_file() { echo "$CONF_DIR/$S_SLUG.conf"; }
load_conf_defaults() { # vorhandene Einstellungen eines Shops laden (falls automatische Backups aktiv)
  DEST=$BK_ROOT_DEFAULT/$S_SLUG; KEEP_DAILY=7; KEEP_WEEKLY=4; KEEP_MONTHLY=6; DB_EVERY_HOURS=4; KEEP_DB_HOURS=48
  BK_TIME=03:15; MIRROR=""; MAIL_TO=""; HAVE_CONF=0
  local c; c=$(conf_file)
  if [[ -f $c ]]; then safe_source "$c"; HAVE_CONF=1; fi
}
safe_source() { # Konfiguration nur laden, wenn sie uns gehört und nur wir schreiben dürfen
  [[ $(stat -c %u "$1") == "$EUID" ]] || die "$1 gehört nicht $(id -un) – aus Sicherheitsgründen nicht geladen."
  [[ $(( 8#$(stat -c %a "$1") & 8#022 )) == 0 ]] || die "$1 ist für andere beschreibbar – aus Sicherheitsgründen nicht geladen."
  # shellcheck disable=SC1090
  source "$1"
}

bk_status() { # bk_status OK|FEHLER|WARNUNG "Text"
  [[ -d ${DEST-} ]] || return 0
  printf '%s\t%s\t%s\n' "$1" "$(date +%s)" "$2" > "$DEST/.status" 2>/dev/null || true
}
notify_mail() { # Mail bei Fehlern (nur wenn eingerichtet und sendmail vorhanden)
  [[ -n ${MAIL_TO-} ]] && command -v sendmail >/dev/null || return 0
  printf 'To: %s\nSubject: [Gambio-Backup] %s: %s\nContent-Type: text/plain; charset=UTF-8\n\n%s\n\nServer: %s\nShop: %s\nProtokoll: %s\n' \
    "$MAIL_TO" "$1" "${S_HOST:-Shop}" "$2" "$(hostname -f 2>/dev/null || hostname)" "${S_DIR-}" "${DEST-}/backup.log" \
    | sendmail -t 2>/dev/null || true
}
auto_fail() { bk_status FEHLER "$1"; notify_mail FEHLER "$1"; }

do_backup() { # do_backup voll|db|dateien manuell|auto|vor-wiederherstellung -> BK_LAST (Pfad)
  local type=$1 trig=$2 name dir dbb fb=0 need avail t0 subs=() excl=() s rc=0 files=() ntab
  t0=$(date +%s)
  mkdir -p "$DEST"; chmod 700 "$DEST"
  # Platz prüfen, bevor etwas geschrieben wird
  dbb=$(shop_sql -N -B -e "SELECT COALESCE(SUM(data_length+index_length),0) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()")
  [[ $type != db ]] && fb=$(du -sb --exclude="$S_REAL/cache" "$S_REAL" 2>/dev/null | cut -f1)
  [[ $type == dateien ]] && dbb=0
  need=$(( ${fb:-0} + dbb / 2 + 100 * 1024 * 1024 ))
  avail=$(( $(df -Pk "$DEST" | awk 'NR==2 {print $4}') * 1024 ))
  if (( avail < need )); then
    die "Zu wenig Speicherplatz in $DEST: frei $(hsize $avail), benötigt ca. $(hsize $need)."
  fi
  name=$(date +%Y-%m-%d_%H%M%S)_${type}_${trig}; dir=$DEST/$name
  mkdir "$dir"; BK_INPROGRESS=$dir
  if [[ $type != dateien ]]; then
    log "Sichere Datenbank ${S_DB[3]} ..."
    "${NICE[@]}" "$MYSQLDUMP" --defaults-extra-file="$S_CNF" --single-transaction --quick --no-tablespaces \
        --routines --triggers --default-character-set=utf8mb4 "${S_DB[3]}" \
      | sed -E 's/DEFINER=`[^`]+`@`[^`]+`//g' | gzip -6 > "$dir/datenbank.sql.gz"
    files+=(datenbank.sql.gz)
  fi
  if [[ $type != db ]]; then
    log "Sichere Dateien aus $S_REAL ..."
    mapfile -t subs < <(sub_shops "$S_REAL")
    excl=(--exclude=./cache/*)
    for s in "${subs[@]}"; do excl+=(--exclude="./$s"); done
    "${NICE[@]}" tar -C "$S_REAL" "${excl[@]}" --warning=no-file-changed --warning=no-file-removed \
      -czf "$dir/dateien.tar.gz" . || rc=$?
    (( rc <= 1 )) || die "tar ist mit Fehler $rc abgebrochen."
    files+=(dateien.tar.gz)
  fi
  ( cd "$dir" && sha256sum "${files[@]}" > SHA256SUMS )
  ntab=$(shop_sql -N -B -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()")
  {
    echo "Shop:            ${S_URL:-?}"
    echo "Verzeichnis:     $S_REAL"
    echo "Gambio-Version:  $S_VERSION"
    echo "Datenbank:       ${S_DB[3]} ($ntab Tabellen)"
    echo "Inhalt:          $type"
    echo "Anlass:          $trig"
    echo "Erstellt:        $(date '+%F %T') auf $(hostname)"
    echo "Dauer:           $(( $(date +%s) - t0 )) s"
    (( ${#subs[@]} )) && echo "Nicht enthalten: cache-Inhalte, ${subs[*]} (eigene Shops in Unterordnern)" || echo "Nicht enthalten: cache-Inhalte"
  } > "$dir/info.txt"
  : > "$dir/.komplett"; BK_INPROGRESS=""
  chmod -R go-rwx "$dir"
  BK_LAST=$dir
  log "Backup fertig: $name ($(hsize "$(du -sb "$dir" | cut -f1)"), $(( $(date +%s) - t0 )) s)"
}

verify_backup() { # verify_backup DIR -> 0 = ok; gibt Problem aus
  local d=$1 f
  [[ -f $d/.komplett ]] || { echo "unvollständig (abgebrochen)"; return 1; }
  ( cd "$d" && sha256sum --quiet -c SHA256SUMS >/dev/null 2>&1 ) || { echo "Prüfsumme falsch – Datei beschädigt"; return 1; }
  for f in "$d"/*.gz; do gzip -t "$f" 2>/dev/null || { echo "$(basename "$f") beschädigt"; return 1; }; done
  if [[ -f $d/datenbank.sql.gz ]] && ! zcat "$d/datenbank.sql.gz" | tail -n 1 | grep -q 'Dump completed'; then
    echo "Datenbank-Sicherung unvollständig"; return 1
  fi
  return 0
}

list_backups() { # -> BK_LIST (neueste zuerst)
  BK_LIST=()
  [[ -d $DEST ]] || return 0
  mapfile -t BK_LIST < <(find "$DEST" -mindepth 1 -maxdepth 1 -type d -name '20??-??-??_*' -printf '%f\n' | sort -r | sed "s#^#$DEST/#")
}
show_backups() {
  local i=0 d b st size
  list_backups
  if (( ! ${#BK_LIST[@]} )); then echo "  (noch keine Backups in $DEST)"; return; fi
  printf '  %-3s %-19s %-8s %-22s %9s  %s\n' "Nr" "Datum" "Inhalt" "Anlass" "Größe" "Version"
  for d in "${BK_LIST[@]}"; do
    i=$((i+1)); b=$(basename "$d")
    IFS=_ read -r day tm ty tr <<<"$b"
    st=""; [[ -f $d/.komplett ]] || st=" ${C_R}UNVOLLSTÄNDIG${C_0}"
    size=$(hsize "$(du -sb "$d" | cut -f1)")
    printf '  %-3s %-19s %-8s %-22s %9s  %s%s\n' "$i" "$day ${tm:0:2}:${tm:2:2}" "$ty" "$tr" "$size" \
      "$(sed -n 's/^Gambio-Version: *//p' "$d/info.txt" 2>/dev/null || true)" "$st"
  done
}

prune_backups() { # Aufbewahrung anwenden (nur automatische Backups)
  local d b day wk mo now ts nd=0 nw=0 nm=0 list=()
  declare -A keep=() sd=() sw=() sm=()
  now=$(date +%s)
  list_backups
  for d in "${BK_LIST[@]}"; do   # abgebrochene Läufe nach einem Tag wegräumen
    [[ -f $d/.komplett || $d == "$BK_INPROGRESS" ]] && continue
    if (( now - $(stat -c %Y "$d") > 86400 )); then rm -rf -- "$d"; log "Entfernt (unvollständig): $(basename "$d")"; fi
  done
  for d in "${BK_LIST[@]}"; do [[ $d == *_voll_auto && -f $d/.komplett ]] && list+=("$d"); done
  (( ${#list[@]} )) && keep[${list[0]}]=1          # das neueste bleibt immer
  for d in "${list[@]}"; do
    b=$(basename "$d"); day=${b:0:10}; mo=${day:0:7}; wk=$(date -d "$day" +%G-%V)
    if [[ -z ${sd[$day]-} ]] && (( nd < KEEP_DAILY ));   then sd[$day]=1; nd=$((nd+1)); keep[$d]=1; fi
    if [[ -z ${sw[$wk]-} ]]  && (( nw < KEEP_WEEKLY ));  then sw[$wk]=1;  nw=$((nw+1)); keep[$d]=1; fi
    if [[ -z ${sm[$mo]-} ]]  && (( nm < KEEP_MONTHLY )); then sm[$mo]=1;  nm=$((nm+1)); keep[$d]=1; fi
  done
  for d in "${list[@]}"; do
    [[ -n ${keep[$d]-} ]] && continue
    rm -rf -- "$d"; log "Entfernt (Aufbewahrung): $(basename "$d")"
  done
  for d in "${BK_LIST[@]}"; do   # Datenbank-Zwischensicherungen nach KEEP_DB_HOURS Stunden
    [[ $d == *_db_auto && -d $d ]] || continue
    b=$(basename "$d"); ts=$(date -d "${b:0:10} ${b:11:2}:${b:13:2}:${b:15:2}" +%s 2>/dev/null || echo "$now")
    if (( now - ts > KEEP_DB_HOURS * 3600 )); then rm -rf -- "$d"; log "Entfernt (DB älter als ${KEEP_DB_HOURS} h): $b"; fi
  done
}

mirror_backups() { # Backup-Ordner an zweiten Ort spiegeln (Ordner oder user@server:/pfad)
  [[ -n ${MIRROR-} ]] || return 0
  command -v rsync >/dev/null || { log "WARNUNG: rsync fehlt – Spiegelung übersprungen."; return 1; }
  log "Spiegele nach $MIRROR ..."
  if rsync -a --delete --exclude='.lock' -e "ssh -o BatchMode=yes -o ConnectTimeout=20" "$DEST/" "$MIRROR/"; then
    log "Spiegelung ok."
  else
    log "WARNUNG: Spiegelung nach $MIRROR fehlgeschlagen."; return 1
  fi
}

disk_warning() { # warnt bei weniger als 10 % freiem Platz
  local p; p=$(df -P "$DEST" | awk 'NR==2 {gsub("%","",$5); print $5}')
  (( p < 90 )) || { echo "Speicherplatz knapp: $p % belegt auf $(df -P "$DEST" | awk 'NR==2 {print $6}')"; return 1; }
}

# ---------- Automatischer Lauf (aus cron) ------------------------------------
run_auto_backup() { # run_auto_backup KONFIG voll|db
  local conf=$1 type=${2:-voll} msg
  AUTO=1; C_R=""; C_G=""; C_Y=""; C_B=""; C_0=""
  [[ -f $conf ]] || { echo "Konfiguration $conf fehlt" >&2; exit 1; }
  safe_source "$conf"
  mkdir -p "$DEST"; chmod 700 "$DEST"
  # Protokoll kurz halten
  [[ -f $DEST/backup.log ]] && tail -n 3000 "$DEST/backup.log" > "$DEST/.log.tmp" && mv "$DEST/.log.tmp" "$DEST/backup.log"
  exec >> "$DEST/backup.log" 2>&1
  ON_DIE=auto_fail
  exec 9> "$DEST/.lock"
  flock -w 7200 9 || die "Ein anderes Backup läuft seit über 2 Stunden – übersprungen."
  log "=== Automatisches Backup ($type) startet"
  load_shop "$SHOP_DIR"
  do_backup "$type" auto
  msg=$(verify_backup "$BK_LAST") || die "Neues Backup fehlerhaft: $msg"
  prune_backups
  if ! mirror_backups; then bk_status WARNUNG "Backup ok, Spiegelung fehlgeschlagen"; notify_mail WARNUNG "Spiegelung nach $MIRROR fehlgeschlagen"; exit 0; fi
  if msg=$(disk_warning); then bk_status OK "$(basename "$BK_LAST")"
  else bk_status WARNUNG "$msg"; log "WARNUNG: $msg"; notify_mail WARNUNG "$msg"; fi
  log "=== fertig"
  exit 0
}

# ---------- Menü: Backup jetzt erstellen -------------------------------------
menu_backup_now() {
  head1 "Backup jetzt erstellen"
  find_shops; choose_shop SEL "Welchen Shop sichern?"; load_shop "$SEL"; load_conf_defaults
  item 1 "Komplett (Datenbank + Dateien) – empfohlen"
  item 2 "Nur Datenbank (schnell, z.B. vor einer Änderung im Admin)"
  item 3 "Nur Dateien"
  local t; while :; do ask t "Auswahl" 1; [[ $t =~ ^[123]$ ]] && break; bad "Bitte 1, 2 oder 3."; done
  case $t in 1) t=voll ;; 2) t=db ;; 3) t=dateien ;; esac
  local msg; while :; do ask DEST "Backup-Ordner" "$DEST"; DEST=${DEST%/}; msg=$(check_dest "$DEST"); [[ -z $msg ]] && break; bad "$msg"; done
  do_backup "$t" manuell
  msg=$(verify_backup "$BK_LAST") && info "Backup geprüft: in Ordnung." || warn "Prüfung: $msg"
  echo "  Ablage: $BK_LAST"
  echo "  Manuelle Backups werden nie automatisch gelöscht."
  disk_warning >/dev/null || warn "$(disk_warning)"
}

# ---------- Menü: Backups anzeigen / prüfen / löschen ------------------------
menu_list() {
  head1 "Backups anzeigen, prüfen, löschen"
  find_shops; choose_shop SEL "Backups welches Shops?"; load_shop "$SEL"; load_conf_defaults
  ask DEST "Backup-Ordner" "$DEST"; DEST=${DEST%/}
  local a n msg d
  while :; do
    echo; show_backups; echo
    [[ -f $DEST/.status ]] && IFS=$'\t' read -r s ts txt < "$DEST/.status" && \
      echo "  Letzter automatischer Lauf: $s, $(date -d "@$ts" '+%F %H:%M') – $txt"
    ask a "Nummer = prüfen, 'a' = alle prüfen, 'l' + Nummer = löschen (z.B. l3), Enter = zurück" "-"
    [[ $a == - ]] && return 0
    if [[ $a == a ]]; then
      for d in "${BK_LIST[@]}"; do
        msg=$(verify_backup "$d") && echo "  ${C_G}ok${C_0}      $(basename "$d")" || echo "  ${C_R}FEHLER${C_0}  $(basename "$d"): $msg"
      done
    elif [[ $a =~ ^[0-9]+$ ]] && (( a >= 1 && a <= ${#BK_LIST[@]} )); then
      d=${BK_LIST[a-1]}; msg=$(verify_backup "$d") && info "$(basename "$d"): in Ordnung." || warn "$(basename "$d"): $msg"
      sed 's/^/      /' "$d/info.txt" 2>/dev/null || true
    elif [[ $a =~ ^[lL]([0-9]+)$ ]] && n=${BASH_REMATCH[1]} && (( n >= 1 && n <= ${#BK_LIST[@]} )); then
      d=${BK_LIST[n-1]}
      yesno "Backup $(basename "$d") ENDGÜLTIG löschen?" n && rm -rf -- "$d" && info "Gelöscht."
    else bad "Eingabe nicht erkannt."; fi
  done
}

# ---------- Menü: automatische Backups ---------------------------------------
cron_lines() { crontab -l 2>/dev/null | grep -v "# gambio-toolbox:$S_SLUG\$" || true; }
ask_int() { # ask_int VAR "Frage" Default  (ganze Zahl >= 0)
  local __n=$1 __x; while :; do ask __x "$2" "$3"; [[ $__x =~ ^[0-9]+$ ]] && break; bad "Bitte eine Zahl (0 = keine)."; done
  printf -v "$__n" "%s" "$((10#$__x))"
}
menu_auto() {
  head1 "Automatische Backups"
  find_shops; choose_shop SEL "Für welchen Shop?"; load_shop "$SEL"; load_conf_defaults
  local c; c=$(conf_file)
  if (( HAVE_CONF )); then
    info "Für $S_HOST sind automatische Backups eingerichtet (täglich $BK_TIME$( (( DB_EVERY_HOURS )) && echo ", Datenbank alle $DB_EVERY_HOURS Std.")) -> $DEST"
    [[ -f $DEST/.status ]] && IFS=$'\t' read -r s ts txt < "$DEST/.status" && echo "  Letzter Lauf: $s, $(date -d "@$ts" '+%F %H:%M') – $txt"
    item 1 "Einstellungen ändern"
    item 2 "Jetzt einmal ausführen (Test)"
    item 3 "Ausschalten (vorhandene Backups bleiben erhalten)"
    local w; while :; do ask w "Auswahl" 1; [[ $w =~ ^[123]$ ]] && break; bad "Bitte 1, 2 oder 3."; done
    if [[ $w == 2 ]]; then run_installed voll; return; fi
    if [[ $w == 3 ]]; then
      command -v crontab >/dev/null && cron_lines | crontab -
      rm -f "$c"; info "Automatische Backups ausgeschaltet. Vorhandene Backups liegen weiter in $DEST."
      return
    fi
  fi
  echo "Die Zugangsdaten zur Datenbank werden bei jedem Lauf frisch aus dem Shop gelesen (nicht gespeichert)."
  local msg; while :; do ask DEST "Backup-Ordner" "$DEST"; DEST=${DEST%/}; msg=$(check_dest "$DEST"); [[ -z $msg ]] && break; bad "$msg"; done
  while :; do ask BK_TIME "Uhrzeit für das tägliche Komplett-Backup (HH:MM)" "$BK_TIME"
    [[ $BK_TIME =~ ^([01]?[0-9]|2[0-3]):[0-5][0-9]$ ]] && break; bad "Bitte z.B. 03:15 eingeben."; done
  echo "Bestellungen landen in der Datenbank. Mehrmals täglich gesichert, geht bei einem Problem kaum etwas verloren."
  if yesno "Datenbank zusätzlich mehrmals täglich sichern?" "$( (( DB_EVERY_HOURS )) && echo j || echo n)"; then
    while :; do ask DB_EVERY_HOURS "Alle wie viele Stunden? (1-12)" "$( (( DB_EVERY_HOURS )) && echo "$DB_EVERY_HOURS" || echo 4)"
      [[ $DB_EVERY_HOURS =~ ^([1-9]|1[0-2])$ ]] && break; bad "Bitte eine Zahl von 1 bis 12."; done
    while :; do ask KEEP_DB_HOURS "Diese Zwischensicherungen wie viele Stunden aufheben?" "$KEEP_DB_HOURS"
      [[ $KEEP_DB_HOURS =~ ^[1-9][0-9]*$ ]] && break; bad "Bitte eine Zahl."; done
  else DB_EVERY_HOURS=0; fi
  echo "Aufbewahrung der Komplett-Backups (ältere werden automatisch gelöscht):"
  ask_int KEEP_DAILY   "  Wie viele tägliche Backups behalten?"   "$KEEP_DAILY"
  ask_int KEEP_WEEKLY  "  Wie viele wöchentliche Backups behalten?" "$KEEP_WEEKLY"
  ask_int KEEP_MONTHLY "  Wie viele monatliche Backups behalten?"  "$KEEP_MONTHLY"
  local v
  (( KEEP_DAILY + KEEP_WEEKLY + KEEP_MONTHLY > 0 )) || { KEEP_DAILY=1; warn "Mindestens 1 Backup wird immer behalten."; }
  if yesno "Backups zusätzlich an einen zweiten Ort spiegeln (anderer Server/NAS, sehr empfohlen)?" "$([[ -n $MIRROR ]] && echo j || echo n)"; then
    echo "  Ordner (z.B. /mnt/nas/backup) oder per SSH: benutzer@server:/pfad (SSH-Schlüssel ohne Passwort nötig)"
    ask MIRROR "  Ziel" "$MIRROR"; MIRROR=${MIRROR%/}
  else MIRROR=""; fi
  if command -v sendmail >/dev/null; then ask MAIL_TO "E-Mail-Adresse für Fehlermeldungen (leer = keine)" "$MAIL_TO"
  else MAIL_TO=""; fi

  # Skript an festen Ort kopieren, damit cron es immer findet
  mkdir -p "$(dirname "$INSTALL_PATH")" "$CONF_DIR"; chmod 700 "$CONF_DIR"
  if [[ $(readlink -f "$0") != "$(readlink -f "$INSTALL_PATH" 2>/dev/null)" ]]; then
    cp "$0" "$INSTALL_PATH"; chmod 700 "$INSTALL_PATH"
  fi
  ( umask 077
    { echo "# Gambio-Toolbox: automatische Backups für $S_HOST – erstellt $(date '+%F %T')"
      for v in SHOP_DIR=$S_REAL DEST=$DEST BK_TIME=$BK_TIME DB_EVERY_HOURS=$DB_EVERY_HOURS KEEP_DB_HOURS=$KEEP_DB_HOURS \
               KEEP_DAILY=$KEEP_DAILY KEEP_WEEKLY=$KEEP_WEEKLY KEEP_MONTHLY=$KEEP_MONTHLY MIRROR=$MIRROR MAIL_TO=$MAIL_TO; do
        printf '%s=%q\n' "${v%%=*}" "${v#*=}"
      done
    } > "$c" )
  local h=${BK_TIME%%:*} m=${BK_TIME##*:} p="PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin"
  local l1 l2=""
  l1="$((10#$m)) $((10#$h)) * * * $p $INSTALL_PATH --auto-backup $c voll >/dev/null 2>&1 # gambio-toolbox:$S_SLUG"
  (( DB_EVERY_HOURS )) && l2="$(( (10#$m + 30) % 60 )) */$DB_EVERY_HOURS * * * $p $INSTALL_PATH --auto-backup $c db >/dev/null 2>&1 # gambio-toolbox:$S_SLUG"
  if command -v crontab >/dev/null; then
    { cron_lines; echo "$l1"; [[ -n $l2 ]] && echo "$l2"; true; } | crontab -
    info "Zeitplan eingetragen (crontab)."
  else
    warn "Auf diesem Server gibt es kein 'crontab'. Bitte im Kundenmenü des Hosters als Cronjob eintragen:"
    echo "    täglich $BK_TIME:  $INSTALL_PATH --auto-backup $c voll"
    (( DB_EVERY_HOURS )) && echo "    alle $DB_EVERY_HOURS Std.:    $INSTALL_PATH --auto-backup $c db"
  fi
  info "Einstellungen gespeichert: $c"
  if yesno "Jetzt gleich ein erstes Backup erstellen (prüft, ob alles klappt)?" j; then run_installed voll; fi
}
run_installed() { # führt den automatischen Lauf sichtbar aus und zeigt das Ergebnis
  local c; c=$(conf_file); info "Starte automatisches Backup (läuft mit niedriger Priorität) ..."
  local rc=0; bash "$INSTALL_PATH" --auto-backup "$c" "$1" || rc=$?
  load_conf_defaults
  tail -n 30 "$DEST/backup.log" | sed -n '/=== Automatisches Backup/,$p' | tail -n 20 | sed 's/^/    /'
  if (( rc == 0 )); then
    list_backups
    local sz; sz=$(du -sb "${BK_LIST[0]}" | cut -f1)
    local n=$(( KEEP_DAILY + KEEP_WEEKLY + KEEP_MONTHLY ))
    info "Ein Komplett-Backup ist $(hsize "$sz") groß. Bei bis zu $n aufgehobenen Backups braucht es ca. $(hsize $(( sz * n ))) Platz (frei: $(hsize $(( $(df -Pk "$DEST" | awk 'NR==2 {print $4}') * 1024 ))))."
  else warn "Das Backup ist fehlgeschlagen – siehe oben bzw. $DEST/backup.log"; fi
}

# ---------- Menü: wiederherstellen -------------------------------------------
# Einzelne Dateien aus einem Backup zurückholen: vergleicht (nur lesend) mit dem jetzigen Stand, Auswahl per Suchbegriff
restore_single_files() { # restore_single_files BACKUPDIR
  local d=$1 list=$TMPDIR_SCRIPT/diff.lst sel=$TMPDIR_SCRIPT/sel.lst mem=$TMPDIR_SCRIPT/mem.lst pat m pre="" keep s
  local skip='^(cache|logfiles|logs|templates_c)/|^(admin/)?includes/configure(\.org)?\.php$|^GXModules/KeinFabi/GXToolbox/'
  for s in $(sub_shops "$S_REAL"); do skip+="|^$s/"; done
  info "Vergleiche das Backup mit dem jetzigen Stand (liest nur, kann etwas dauern) ..."
  { LC_ALL=C tar --compare -zf "$d/dateien.tar.gz" -C "$S_REAL" 2>&1 || true; } \
    | sed -nE 's#^(tar: )?(\./)?([^:]+): (Contents differ|Size differs|Warning: Cannot stat: No such file or directory)$#\3#p' \
    | { grep -vE "$skip" || true; } | sort -u > "$list"
  m=$(wc -l < "$list")
  if (( m == 0 )); then info "Alle Dateien aus dem Backup sind unverändert vorhanden – nichts zurückzuholen."; return 0; fi
  echo "$m Dateien sind heute anders oder fehlen, davon:"
  printf '  Bilder & Icons:            %s\n' "$(grep -ciE '\.(png|jpe?g|gif|svg|webp|ico|bmp|avif)$' "$list" || true)"
  printf '  Programm-Dateien:          %s\n' "$(grep -ciE '\.(php[0-9]?|phtml|inc|js)$' "$list" || true)"
  printf '  Vorlagen, Styles & Texte:  %s\n' "$(grep -ciE '\.(css|scss|less|tpl|html?|ini|json|xml|txt|ya?ml)$' "$list" || true)"
  echo "Tipp: Nach einem Gambio-Update ist es normal, dass viele Programm-Dateien anders sind – meist will man nur eigene Bilder/Vorlagen zurück."
  while :; do
    ask pat "Welche zurückholen? Suchbegriff (z.B. images/icons oder .png), * = alle, ? = Liste ansehen, leer = abbrechen" ""
    [[ -z $pat ]] && { echo "Nichts verändert."; return 0; }
    if [[ $pat == '?' ]]; then
      if [[ -t 1 ]] && command -v less >/dev/null; then less "$list"; else cat "$list"; fi; continue
    fi
    if [[ $pat == '*' ]]; then cp "$list" "$sel"; else grep -iF -- "$pat" "$list" > "$sel" || true; fi
    m=$(wc -l < "$sel")
    (( m )) || { bad "Keine Datei passt zu „$pat“."; continue; }
    head -25 "$sel" | sed 's/^/    /'; (( m > 25 )) && echo "    … und $(( m - 25 )) weitere"
    yesno "Diese $m Datei(en) aus dem Backup zurückholen? (Die jetzigen Fassungen werden vorher gesichert)" n && break
  done
  # jetzige Fassungen aufheben (nur die, die es noch gibt)
  mkdir -p "$DEST/einzeldateien"; chmod 700 "$DEST/einzeldateien"
  keep="$DEST/einzeldateien/$(date +%F_%H%M%S)_vor-zurueckholen.tar.gz"
  ( cd "$S_REAL" && while IFS= read -r f; do [[ -e $f ]] && printf '%s\n' "$f"; done < "$sel" ) > "$mem"
  if [[ -s $mem ]]; then tar -C "$S_REAL" -czf "$keep" -T "$mem" && info "Bisherige Fassungen gesichert: $keep"; fi
  # Namen im Archiv mit oder ohne ./ ?
  local first; first=$( { tar -tzf "$d/dateien.tar.gz" 2>/dev/null || true; } | head -1 )
  [[ $first == ./* ]] && pre=./
  sed "s#^#$pre#" "$sel" > "$mem"
  tar -C "$S_REAL" -xzpf "$d/dateien.tar.gz" -T "$mem" || die "Zurückholen fehlgeschlagen (Meldung oben)."
  clear_cache "$S_REAL"
  info "$m Datei(en) zurückgeholt, Cache geleert. Shop im Browser mit Strg+F5 neu laden."
  [[ -s $keep ]] 2>/dev/null && echo "  Rückgängig: tar -C $S_REAL -xzpf $keep"
  return 0
}

menu_restore() {
  head1 "Backup wiederherstellen"
  find_shops; choose_shop SEL "Welchen Shop wiederherstellen?"; load_shop "$SEL"; load_conf_defaults
  ask DEST "Backup-Ordner" "$DEST"; DEST=${DEST%/}
  echo; show_backups; echo
  (( ${#BK_LIST[@]} )) || die "Keine Backups gefunden."
  local n d msg what bver subs=() s excl=() off_before rc=0
  while :; do ask n "Welches Backup (Nummer)?" 1
    [[ $n =~ ^[0-9]+$ ]] && (( n >= 1 && n <= ${#BK_LIST[@]} )) && break; bad "Bitte eine Nummer aus der Liste."; done
  d=${BK_LIST[n-1]}
  info "Prüfe Backup ..."; msg=$(verify_backup "$d") || die "Backup ist nicht verwendbar: $msg"
  sed 's/^/      /' "$d/info.txt"
  if [[ -f $d/datenbank.sql.gz && -f $d/dateien.tar.gz ]]; then
    item 1 "Alles (Datenbank + Dateien) – empfohlen"
    item 2 "Nur Datenbank"
    item 3 "Nur Dateien"
    item 4 "Einzelne Dateien – vergleichen und auswählen (z.B. nach einem Update ersetzte Icons)"
    while :; do ask what "Was wiederherstellen?" 1; [[ $what =~ ^[1-4]$ ]] && break; bad "Bitte 1 bis 4."; done
  elif [[ -f $d/datenbank.sql.gz ]]; then what=2
  else
    item 3 "Alle Dateien"
    item 4 "Einzelne Dateien – vergleichen und auswählen (z.B. nach einem Update ersetzte Icons)"
    while :; do ask what "Was wiederherstellen?" 3; [[ $what =~ ^[34]$ ]] && break; bad "Bitte 3 oder 4."; done
  fi
  if [[ $what == 4 ]]; then restore_single_files "$d"; return 0; fi
  bver=$(sed -n 's/^Gambio-Version: *//p' "$d/info.txt")
  if [[ $what != 1 && $bver != "$S_VERSION" ]]; then
    warn "Das Backup stammt von Gambio $bver, der Shop ist jetzt auf $S_VERSION."
    warn "Nur Datenbank oder nur Dateien zurückzuspielen passt dann nicht zusammen – besser 'Alles' wählen."
    yesno "Trotzdem fortfahren?" n || die "Abgebrochen – nichts wurde verändert."
  fi
  local SAFETY=0
  yesno "Vorher eine Sicherheitskopie des JETZIGEN Stands anlegen (sehr empfohlen)?" j && SAFETY=1
  echo
  echo "${C_R}Achtung:${C_0} $S_HOST wird auf den Stand vom $(basename "$d" | cut -c1-10) zurückgesetzt."
  echo "Alles, was danach passiert ist (Bestellungen, Kunden, Änderungen), geht im Shop verloren."
  while :; do
    read -r -p "Zum Starten die Shop-Adresse eintippen ($S_HOST), leer = abbrechen: " msg || eof
    [[ -z $msg ]] && die "Abgebrochen – nichts wurde verändert."
    [[ ${msg,,} == "${S_HOST,,}" ]] && break; bad "Stimmt nicht überein."
  done
  (( SAFETY )) && do_backup voll vor-wiederherstellung && info "Sicherheitskopie: $BK_LAST"

  off_before=$(shop_sql -N -B -e "SELECT value FROM gx_configurations WHERE \`key\`='gm_configuration/GM_SHOP_OFFLINE'" 2>/dev/null || true)
  shop_sql -e "UPDATE gx_configurations SET value='checked' WHERE \`key\`='gm_configuration/GM_SHOP_OFFLINE'" 2>/dev/null || true
  info "Shop für die Dauer der Wiederherstellung offline gestellt."
  if [[ $what != 3 ]]; then
    info "Spiele Datenbank zurück ..."
    local drop; drop=$(shop_sql -N -B -e "SELECT CONCAT('DROP ', IF(TABLE_TYPE='VIEW','VIEW','TABLE'), ' IF EXISTS \`', TABLE_NAME, '\`;')
      FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE();")
    [[ -n $drop ]] && printf 'SET FOREIGN_KEY_CHECKS=0;\n%s\nSET FOREIGN_KEY_CHECKS=1;\n' "$drop" | shop_sql
    zcat "$d/datenbank.sql.gz" | shop_sql
    shop_sql -e "UPDATE gx_configurations SET value='checked' WHERE \`key\`='gm_configuration/GM_SHOP_OFFLINE'"
  fi
  if [[ $what != 2 ]]; then
    info "Spiele Dateien zurück ..."
    mapfile -t subs < <(sub_shops "$S_REAL")
    if (( HAVE_RSYNC )); then
      local tmp="$DEST/.restore-$$"; rm -rf "$tmp"; mkdir -p "$tmp"; BK_INPROGRESS=$tmp
      tar -C "$tmp" -xzf "$d/dateien.tar.gz"
      excl=(--exclude=/cache/ --exclude=/includes/configure.php --exclude=/includes/configure.org.php
            --exclude=/admin/includes/configure.php --exclude=/admin/includes/configure.org.php)
      for s in "${subs[@]}"; do excl+=(--exclude="/$s/"); done
      rsync -a --delete "${excl[@]}" "$tmp"/ "$S_REAL"/
      rm -rf "$tmp"; BK_INPROGRESS=""
    else
      warn "rsync fehlt: Dateien werden nur überschrieben, neuere Zusatzdateien bleiben liegen."
      tar -C "$S_REAL" --exclude=./cache --exclude=./includes/configure.php --exclude=./includes/configure.org.php \
        --exclude=./admin/includes/configure.php --exclude=./admin/includes/configure.org.php -xzf "$d/dateien.tar.gz"
    fi
  fi
  clear_cache "$S_REAL"
  shop_sql -e "UPDATE gx_configurations SET value=$(sql_str "$off_before") WHERE \`key\`='gm_configuration/GM_SHOP_OFFLINE'"
  [[ $off_before == checked ]] && info "Shop bleibt offline (war es vorher auch)." || info "Shop ist wieder online."
  info "Wiederherstellung fertig. Cache wurde geleert."
  echo "  Bitte im Admin: Toolbox > Cache > alle Einträge ausführen und den Shop kurz durchklicken."
  (( SAFETY )) && echo "  Zurück auf den Stand von vorhin?  -> Menü 5, Backup '$(basename "$BK_LAST")'"
  true
}

# ---------- Wächter: Live-Shop wieder online, auch wenn das Skript hart stirbt --
# (SSH-Abbruch, kill -9, ...). Läuft als eigener Prozess, wartet bis das Skript
# weg ist und stellt den Live-Shop zurück, falls das nicht schon geschehen ist.
GUARD_ROOT=$HOME/.gambio-toolbox
start_live_guard() {
  GUARD=$GUARD_ROOT/live-offline-$$
  mkdir -p "$GUARD"; chmod 700 "$GUARD_ROOT" "$GUARD"
  cp "$LIVE_CNF" "$GUARD/live.cnf"
  printf '%s\n' "$L_NAME" > "$GUARD/db"; echo $$ > "$GUARD/pid"
  printf "UPDATE gx_configurations SET value=%s WHERE \`key\`='gm_configuration/GM_SHOP_OFFLINE';\n" "$(sql_str "$LIVE_OFF_ORIG")" > "$GUARD/restore.sql"
  : > "$GUARD/aktiv"
  local runner=(nohup); command -v setsid >/dev/null && runner=(setsid nohup)
  "${runner[@]}" bash -c '
    g=$1; pid=$2; m=$3
    while kill -0 "$pid" 2>/dev/null; do sleep 2; done
    if [[ -f $g/aktiv ]]; then
      "$m" --defaults-extra-file="$g/live.cnf" "$(cat "$g/db")" < "$g/restore.sql" \
        && echo "$(date "+%F %T") Wächter: Live-Shop nach Abbruch wieder auf vorherigen Zustand gestellt" >> "$(dirname "$g")/waechter.log"
    fi
    rm -rf "$g"' _ "$GUARD" $$ "$MYSQL" </dev/null >/dev/null 2>&1 &
  disown 2>/dev/null || true
}
recover_guards() { # z.B. nach Server-Neustart: übrig gebliebene Offline-Zustände zurücksetzen
  local g pid
  for g in "$GUARD_ROOT"/live-offline-*; do
    [[ -d $g ]] || continue
    pid=$(cat "$g/pid" 2>/dev/null || echo 0)
    kill -0 "$pid" 2>/dev/null && continue
    if [[ -f $g/aktiv ]]; then
      if "$MYSQL" --defaults-extra-file="$g/live.cnf" "$(cat "$g/db")" < "$g/restore.sql" 2>/dev/null; then
        warn "Ein früherer Lauf wurde hart abgebrochen – der LIVE-Shop wurde jetzt wieder auf den vorherigen Zustand gestellt."
      else
        warn "Ein früherer Lauf hat den LIVE-Shop evtl. offline gelassen und er konnte nicht zurückgestellt werden – bitte im Admin prüfen!"
        continue
      fi
    fi
    rm -rf "$g"
  done
  true
}

# ---------- Status der automatischen Backups (beim Start + --status) ----------
backup_overview() { # gibt 1 zurück, wenn etwas nicht stimmt
  local c bad=0 confs=()
  shopt -s nullglob; confs=("$CONF_DIR"/*.conf); shopt -u nullglob
  (( ${#confs[@]} )) || return 0
  for c in "${confs[@]}"; do
    ( set +e; trap - ERR
      safe_source "$c" >/dev/null 2>&1 || { echo "  ${C_R}✖${C_0} $(basename "$c"): Konfiguration nicht lesbar"; exit 1; }
      host=$(basename "$c" .conf); now=$(date +%s); newest=""
      for d in $(ls -1d "$DEST"/20*_voll_auto 2>/dev/null | sort -r); do [[ -f $d/.komplett ]] && { newest=$d; break; }; done
      st=""; ts=0; txt=""; [[ -f $DEST/.status ]] && IFS=$'\t' read -r st ts txt < "$DEST/.status"
      if [[ -n $newest ]]; then
        b=$(basename "$newest"); age=$(( (now - $(date -d "${b:0:10} ${b:11:2}:${b:13:2}" +%s)) / 3600 ))
        agetxt=$( (( age < 48 )) && echo "vor $age Std." || echo "vor $(( age / 24 )) Tagen")
      else age=-1; agetxt="– noch keins vorhanden"; fi
      if [[ $st == FEHLER ]]; then
        echo "  ${C_R}✖ Backup $host: FEHLER am $(date -d "@$ts" '+%F %H:%M') – $txt${C_0}"; exit 1
      elif (( age > 26 )) || { (( age < 0 )) && (( now - $(stat -c %Y "$c") > 26 * 3600 )); }; then
        echo "  ${C_Y}⚠ Backup $host: letztes Komplett-Backup $agetxt, läuft der Zeitplan (crontab -l)?${C_0}"; exit 1
      elif [[ $st == WARNUNG ]]; then
        echo "  ${C_Y}⚠ Backup $host: $txt${C_0} (letztes Komplett-Backup $agetxt)"; exit 1
      else
        echo "  ${C_G}✔${C_0} Backup $host: in Ordnung, letztes Komplett-Backup $agetxt"
      fi ) || bad=1
  done
  return $bad
}

# =============================================================================
#  GX-TOOLBOX-MODUL: Zustand & Sicherheit, Zusatzfunktionen, Gambio-Update, Modul aktualisieren
#  Die Logik steckt im Modul (GXModules/KeinFabi/GXToolbox). Das Skript ruft sie per PHP-Kommandozeile
#  auf – so prüfen Skript und Admin-Seite exakt gleich, und Korrekturen am Modul gelten für beide.
# =============================================================================
GXTB_REL=GXModules/KeinFabi/GXToolbox
GXTB_FEED=${GXTB_FEED:-https://updates.keinfabi.de/gxtoolbox/latest.json}
GXTB_PUBKEY=G5mmoz4oMZZdVNgXPcbBm2VijMiX8M3S7An+wlX0dHY=
GXTB_MIN=1.3.5   # ab dieser Modul-Version gibt es die Kommandozeile (cli.php)
TB_SHOP=""; TB_PHP=""; TB_AS=()

tb_php_find() { # PHP-Kommandozeile >= 8.0 mit mysqli, zip, sodium, curl (neueste zuerst)
  local p c cands=()
  [[ -n ${PHP_BIN-} ]] && cands+=("$PHP_BIN")
  cands+=(php php8.5 php8.4 php8.3 php8.2 php8.1 php8.0)
  shopt -s nullglob
  cands+=(/opt/plesk/php/8.*/bin/php /opt/alt/php8*/usr/bin/php /opt/cpanel/ea-php8*/root/usr/bin/php /usr/local/php8*/bin/php)
  shopt -u nullglob
  for p in "${cands[@]}"; do
    c=$(command -v "$p" 2>/dev/null) || continue
    "$c" -r 'exit(version_compare(PHP_VERSION, "8.0", ">=") && extension_loaded("mysqli") && extension_loaded("zip")
                  && extension_loaded("sodium") && extension_loaded("curl") ? 0 : 1);' 2>/dev/null && { echo "$c"; return 0; }
  done
  return 1
}

tb_version() { # installierte Modul-Version (leer, wenn nicht installiert)
  sed -nE "s/.*const VERSION *= *'([0-9.]+)'.*/\1/p" "$1/$GXTB_REL/Admin/App/Actions/ShowPage.php" 2>/dev/null | head -1
}
ver_lt() { [[ $1 != "$2" && $(printf '%s\n%s\n' "$1" "$2" | sort -V | head -1) == "$1" ]]; }

tb_owner() { # Benutzer, unter dem die Toolbox-Befehle laufen: Besitzer des Toolbox-Datenordners (legt PHP im Web an),
             # sonst Besitzer des Modulordners bzw. des Shops – so gehören neue Dateien demselben Benutzer wie bisher
  local s=$1 dd="" o
  [[ -f $s/$GXTB_REL/datadir.php ]] && dd=$(sed -nE "s/^return '(.*)';$/\1/p" "$s/$GXTB_REL/datadir.php" | head -1)
  for o in "$dd" "$s/$GXTB_REL" "$s/GXModules" "$s"; do
    [[ -n $o && -d $o ]] && { stat -c %U "$o"; return 0; }
  done
}

tb() { # tb BEFEHL [ARGS] – Toolbox-Befehl im gewählten Shop; Fehlermeldungen zeigt das Modul selbst
  ( cd "$TB_SHOP" && "${TB_AS[@]}" "$TB_PHP" "$TB_SHOP/$GXTB_REL/cli.php" "$@" ) || return $?
}
tbx() { tb "$@" || true; }   # im Menü: Fehler anzeigen, aber weitermachen

tb_install() { # tb_install SHOPDIR [FEED] – Modul vom Update-Server holen, Signatur prüfen, entpacken (wie der Installer)
  local s=$1 feed=${2:-$GXTB_FEED} tmp=$TMPDIR_SCRIPT/tb-install.php
  cat > "$tmp" <<'PHP'
<?php
[$root, $feedUrl, $pub] = array_slice($argv, -3);
$get = static function (string $u): string {
    $c = curl_init($u);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 180, CURLOPT_CONNECTTIMEOUT => 15,
                           CURLOPT_USERAGENT => 'gambio-toolbox.sh', CURLOPT_PROTOCOLS => CURLPROTO_HTTPS]);
    $b = curl_exec($c);
    $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
    if ($b === false || $code !== 200) {
        fwrite(STDERR, "Download fehlgeschlagen (HTTP $code): $u\n");
        exit(1);
    }
    return $b;
};
$f = json_decode($get($feedUrl), true);
if (!is_array($f) || !preg_match('/^\d+\.\d+\.\d+$/', (string)($f['version'] ?? ''))
    || !preg_match('/^gx-toolbox-modul-\d+\.\d+\.\d+\.zip$/', (string)($f['file'] ?? ''))
    || !preg_match('/^[0-9a-f]{64}$/', (string)($f['sha256'] ?? ''))) {
    fwrite(STDERR, "Update-Server lieferte keine gültigen Angaben.\n");
    exit(1);
}
$zip = $get(dirname($feedUrl) . '/' . $f['file']);
$sig = base64_decode((string)($f['sig'] ?? ''), true);
if (!hash_equals($f['sha256'], hash('sha256', $zip)) || $sig === false || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES
    || !sodium_crypto_sign_verify_detached($sig, $zip, base64_decode($pub))) {
    fwrite(STDERR, "Prüfsumme oder Signatur des Pakets stimmt nicht – es wird NICHT installiert.\n");
    exit(1);
}
$tmp = tempnam(sys_get_temp_dir(), 'gxtb');
file_put_contents($tmp, $zip);
$z = new ZipArchive();
if ($z->open($tmp) !== true) {
    fwrite(STDERR, "Paket lässt sich nicht öffnen.\n");
    exit(1);
}
$prefix = 'GXModules/KeinFabi/GXToolbox/';
$n = 0;
for ($i = 0; $i < $z->numFiles; $i++) {
    $name = (string)$z->getNameIndex($i);
    if (strncmp($name, $prefix, strlen($prefix)) !== 0 || preg_match('#(^|/)\.\.(/|$)|\\\\|\0#', $name)) {
        continue;
    }
    $dst = $root . '/' . $name;
    if (substr($name, -1) === '/') {
        is_dir($dst) || mkdir($dst, 0755, true);
        continue;
    }
    is_dir(dirname($dst)) || mkdir(dirname($dst), 0755, true);
    if (file_put_contents($dst . '.new', $z->getFromIndex($i)) === false || !rename($dst . '.new', $dst)) {
        fwrite(STDERR, "Kann $name nicht schreiben (Rechte?).\n");
        exit(1);
    }
    $n++;
}
$z->close();
unlink($tmp);
// Gambio soll das Modul neu einlesen
foreach (['cache/GXModules*', 'cache/*module*', 'cache/*Module*'] as $g) {
    foreach (glob("$root/$g") ?: [] as $c) {
        is_file($c) && @unlink($c);
    }
}
echo "GX-Toolbox {$f['version']} installiert ($n Dateien, Signatur geprüft).\n";
PHP
  # Code über die Standardeingabe: der Shop-Benutzer kann den privaten Temp-Ordner des Skripts nicht lesen
  ( cd "$s" && "${TB_AS[@]}" "$TB_PHP" -- "$s" "$feed" "$GXTB_PUBKEY" < "$tmp" )
}

tb_need() { # tb_need SHOPDIR -> 0, wenn die Toolbox dort per Kommandozeile nutzbar ist (bietet Installation/Update an)
  local s=$1 v own
  TB_SHOP=$s
  TB_PHP=$(tb_php_find) || {
    warn "Keine passende PHP-Kommandozeile gefunden (PHP 8 mit mysqli, zip, sodium, curl)."
    echo "  Mit PHP_BIN=/pfad/zu/php bash $0 lässt sich eine bestimmte angeben."; return 1; }
  TB_AS=()
  own=$(tb_owner "$s")
  if (( IS_ROOT )) && [[ -n $own && $own != root ]]; then
    if command -v runuser >/dev/null; then TB_AS=(runuser -u "$own" --)
    elif command -v sudo >/dev/null; then TB_AS=(sudo -u "$own" -H --)
    else warn "Weder runuser noch sudo gefunden – Befehle laufen als root, neue Dateien gehören dann root."; fi
  elif (( ! IS_ROOT )) && [[ -n $own && $own != "$(id -un)" ]] && [[ ! -w $s/$GXTB_REL || ! -w $s ]]; then
    warn "Die Shop-Dateien gehören '$own' – bitte als '$own' oder root anmelden."; return 1
  fi
  v=$(tb_version "$s")
  if [[ -z $v ]]; then
    echo "In diesem Shop ist das Modul „GX-Toolbox“ noch nicht installiert. Diese Funktionen nutzen es."
    yesno "Jetzt die neueste Version vom Update-Server installieren (Signatur wird geprüft)?" j || return 1
    tb_install "$s" || return 1
    echo "  Danach einmal im Gambio-Admin unter Module > Modul-Center „GX-Toolbox“ installieren,"
    echo "  damit der Menüpunkt im Admin erscheint (für das Skript nicht nötig)."
  elif ver_lt "$v" "$GXTB_MIN" || [[ ! -f $s/$GXTB_REL/cli.php ]]; then
    echo "Im Shop ist GX-Toolbox $v installiert. Für das Skript wird mindestens $GXTB_MIN gebraucht."
    yesno "Jetzt auf die neueste Version aktualisieren (Signatur wird geprüft)?" j || return 1
    tb_install "$s" || return 1
  fi
  v=$(tb_version "$s")
  if [[ ! -f $s/$GXTB_REL/cli.php ]] || ver_lt "$v" "$GXTB_MIN"; then
    echo "Die stabile Version ($v) kann das noch nicht – die Kommandozeile gibt es bisher als Beta-Version."
    if yesno "Die Beta-Version vom Update-Server installieren (Signatur wird geprüft)?" j; then
      tb_install "$s" "${GXTB_FEED%/*}/beta.json" || return 1
      v=$(tb_version "$s")
    fi
  fi
  if [[ ! -f $s/$GXTB_REL/cli.php ]] || ver_lt "$v" "$GXTB_MIN"; then
    warn "Auf dem Update-Server gibt es noch keine Version mit Kommandozeile (installiert: ${v:-keine})."; return 1
  fi
  tb info >/dev/null || { warn "Die Toolbox lässt sich in diesem Shop nicht starten (Meldung oben)."; return 1; }
}

tb_choose() { # Shop wählen + Toolbox bereitstellen
  find_shops
  choose_shop TB_SHOP "Welcher Shop?"
  TB_SHOP=$(cd "$TB_SHOP" && pwd -P)
  tb_need "$TB_SHOP"
}
tb_menu() { # tb_menu "Titel" "Eintrag 1" "Eintrag 2" ... -> TB_PICK (0 = zurück)
  local t=$1 i=0 e; shift
  head1 "$t  ·  $TB_SHOP"
  for e in "$@"; do i=$((i+1)); item "$i" "$e"; done
  item 0 "Zurück"
  while :; do ask TB_PICK "Auswahl" 0; [[ $TB_PICK =~ ^[0-9]+$ ]] && (( TB_PICK <= i )) && break; bad "Bitte eine Zahl von 0 bis $i."; done
}

# ---------- 6) Zustand & Sicherheit -----------------------------------------
menu_health() {
  head1 "Zustand & Sicherheit (GX-Toolbox)"
  tb_choose || return 0
  echo; tbx zustand
  while :; do
    tb_menu "Zustand & Sicherheit" "Übersicht neu laden" "Sicherheits-Check starten (sucht Schadcode, dauert 1–3 Minuten)" \
      "Letztes Check-Ergebnis vollständig anzeigen" "Überbleibsel alter Gambio-Versionen entfernen" \
      "Entfernte Überbleibsel zurücklegen oder endgültig löschen"
    case $TB_PICK in
      0) return 0 ;;
      1) tbx zustand ;;
      2) tbx check ;;
      3) tbx check-ergebnis --alle ;;
      4) tbx reste
         yesno "Diese Dateien jetzt entfernen? (Sie werden zuerst in eine Ablage verschoben und lassen sich zurücklegen)" n \
           && tbx reste-entfernen ;;
      5) tbx reste
         local id; ask id "Nummer der Ablage (z.B. 20261222-101500), leer = zurück" ""
         [[ -z $id ]] && continue
         if yesno "Ablage $id zurücklegen (j) oder endgültig löschen (n)?" j; then tbx reste-zuruecklegen "$id"
         elif yesno "Ablage $id wirklich ENDGÜLTIG löschen? Das lässt sich nicht rückgängig machen." n; then tbx reste-loeschen "$id"; fi ;;
    esac
  done
}

# ---------- 7) Zusatzfunktionen ---------------------------------------------
menu_extras() {
  head1 "Zusatzfunktionen (GX-Toolbox)"
  tb_choose || return 0
  local x
  while :; do
    tb_menu "Zusatzfunktionen" "Wartungsmodus (Shop offline/online)" "Gambio-Cache leeren" "Cache aufwärmen (Shop-Seiten einmal aufrufen)" \
      "Aufräumen: Speicher freigeben" "Datenbank prüfen und optimieren" "Fehlerprotokolle ansehen" \
      "Systeminfo für den Support" "PayPal-Hinweis „Modul veraltet“ aus-/einblenden"
    case $TB_PICK in
      0) return 0 ;;
      1) tbx wartung status
         if yesno "Shop OFFLINE schalten (j) – oder online (n)?" n; then tbx wartung an
         elif yesno "Shop online schalten?" j; then tbx wartung aus; fi ;;
      2) tbx cache-leeren ;;
      3) echo "Rufe die Startseite und die dort verlinkten Seiten auf (bis ca. 40 Sekunden) ..."; tbx cache-aufwaermen ;;
      4) tbx aufraeumen
         ask x "Was aufräumen? (Kürzel aus der ersten Spalte, leer = nichts)" ""
         [[ -n $x ]] && yesno "„$x“ jetzt aufräumen?" j && tbx aufraeumen-los "$x" ;;
      5) tbx db-pruefen
         ask x "Tabelle optimieren (Name, leer = keine)" ""
         [[ -n $x ]] && { echo "Hinweis: Die Tabelle ist währenddessen kurz gesperrt."; yesno "„$x“ jetzt optimieren?" j && tbx db-optimieren "$x"; } ;;
      6) tbx protokolle
         ask x "Protokoll anzeigen (Name, leer = keins)" ""
         if [[ -n $x ]]; then
           if [[ -t 1 ]] && command -v less >/dev/null; then tbx protokoll "$x" | less -R -F -X; else tbx protokoll "$x"; fi
         fi ;;
      7) tbx systeminfo
         echo; echo "${C_D}Zum Kopieren markieren und in die Support-Anfrage einfügen.${C_0}" ;;
      8) if yesno "Hinweis ausblenden (j) – oder wieder anzeigen (n)?" j; then tbx paypal-hinweis aus; else tbx paypal-hinweis an; fi ;;
    esac
  done
}

# ---------- 8) Gambio-Update einspielen -------------------------------------
menu_update() {
  head1 "Gambio-Update einspielen (GX-Toolbox)"
  echo "Ablauf: Paket laden → prüfen → zuerst im Testshop ausprobieren → dann im Live-Shop (mit Backup vorher)."
  echo "Für den Testshop: hier den TESTSHOP als Shop wählen und das Paket dort laden."
  tb_choose || return 0
  local x host keepg=""
  tbx update-info
  while :; do
    tb_menu "Gambio-Update" "Paket von einer Adresse (URL) laden" "Paket aus einer Datei auf dem Server laden" "Prüfung erneut anzeigen" \
      "Update in DIESEM Shop installieren" ".htaccess an Gambios Vorlage angleichen" "Shop wieder online schalten" "Paket verwerfen" \
      "Beim Update ersetzte Dateien zurückholen" "Dateien aus einem Toolbox-Backup zurückholen (z.B. ältere Updates)"
    case $TB_PICK in
      0) return 0 ;;
      1) ask x "Download-Adresse des Update-Pakets (https://…zip)" ""; [[ -n $x ]] && tbx update-laden "$x" && tbx update-info ;;
      2) ask x "Pfad zur ZIP-Datei (z.B. /root/Service-Pack.zip)" ""
         if [[ -n $x && -f $x ]]; then
           tbx update-datei - "$(basename "$x")" < "$x"; tbx update-info   # über die Standardeingabe (Rechte egal)
         elif [[ -n $x ]]; then bad "Datei $x nicht gefunden."; fi ;;
      3) tbx update-info ;;
      4) x=""
         if is_testshop_dir "$TB_SHOP"; then
           echo "Das ist ein Testshop."
           yesno "Update jetzt im Testshop installieren (mit Backup vorher)?" j && x=test
         else
           host=$(tb info | sed -n 's#^SHOP_URL=[a-z]*://##p' | cut -d/ -f1 | cut -d: -f1)
           echo "${C_R}Das ist der LIVE-Shop.${C_0} Der Shop ist während des Updates offline, vorher wird ein Komplett-Backup erstellt."
           echo "Hast du das Update vorher im Testshop ausprobiert?"
           ask x "Zur Bestätigung die Domain „$host“ eintippen (leer = abbrechen)" ""
         fi
         keepg=""
         if [[ -n $x ]]; then tb_update_ask; fi
         if [[ -n $x ]] && tb update-starten live --bestaetigung="$x" ${keepg:+--behalten="$keepg"}; then
           echo "Nächster Schritt: im Browser $(tb info | sed -n 's#^SHOP_URL=##p')/gambio_updater aufrufen und die Datenbank-Aktualisierung"
           echo "durchlaufen lassen. Danach Cache leeren (Menü Zusatzfunktionen) und hier „Shop wieder online schalten“."
         fi ;;
      5) if yesno "Alte Zusatzzeilen, die Gambios Vorlage nicht mehr kennt, dabei entfernen?" n; then tbx htaccess --alte-zeilen-weg
         else tbx htaccess; fi ;;
      6) tbx online ;;
      7) yesno "Geladenes Update-Paket verwerfen?" j && tbx update-verwerfen ;;
      8) tbx ersetzt
         ask x "Welche Ablage? (Kennung aus der ersten Spalte, leer = zurück)" ""
         [[ -n $x ]] || continue
         tbx ersetzt "$x"
         tb_pick_files "tb ersetzt $x --pfade" && tb ersetzt-zurueck "$x" < "$TMPDIR_SCRIPT/sel.lst" || true ;;
      9) tbx backups
         ask x "Welches Backup? (Name aus der Liste, leer = zurück)" ""
         [[ -n $x ]] || continue
         tbx backup-vergleich "$x" --neu
         tb_pick_files "tb backup-vergleich $x --pfade" && tb backup-dateien "$x" < "$TMPDIR_SCRIPT/sel.lst" || true ;;
    esac
  done
}

tb_update_ask() { # vor dem Update: je Gruppe vorhandener Dateien fragen -> keepg (Gruppen, die behalten werden)
  local out gr g
  echo; echo "Prüfe, welche vorhandenen Dateien das Update überschreiben würde ..."
  out=$(tb update-pruefen) || { echo "$out"; return 0; }
  grep -v '^GRUPPEN=' <<<"$out"
  gr=$(sed -n 's/^GRUPPEN=//p' <<<"$out")
  [[ -n $gr ]] || return 0
  echo; echo "Was ersetzt wird, hebt die Toolbox vorher auf; bei behaltenen Dateien legt sie Gambios neue Fassung daneben."
  echo "Beides lässt sich später einzeln zurückholen bzw. einspielen (Menüpunkt „Beim Update ersetzte Dateien zurückholen“)."
  for g in ${gr//,/ }; do
    case $g in
      bilder)    yesno "Bilder & Icons durch Gambios Fassung ersetzen? (n = deine behalten)" n || keepg+=${keepg:+,}bilder ;;
      angepasst) yesno "Angepasste Gambio-Dateien ersetzen? (empfohlen; n = deine behalten, kann das Update stören)" j || keepg+=${keepg:+,}angepasst ;;
      design)    yesno "Vorlagen, Styles & Texte ersetzen? (meist Gambios eigene Änderungen)" j || keepg+=${keepg:+,}design ;;
    esac
  done
  return 0
}

tb_pick_files() { # tb_pick_files "BEFEHL, der Pfade liefert" -> Auswahl in $TMPDIR_SCRIPT/sel.lst (Rückgabe 1 = abgebrochen)
  local list=$TMPDIR_SCRIPT/pick.lst sel=$TMPDIR_SCRIPT/sel.lst pat m
  $1 > "$list" 2>/dev/null || true
  m=$(wc -l < "$list")
  (( m )) || { echo "Keine Dateien zum Zurückholen."; return 1; }
  while :; do
    ask pat "Welche zurückholen? Suchbegriff (z.B. images/icons oder .png), * = alle, leer = abbrechen" ""
    [[ -z $pat ]] && return 1
    if [[ $pat == '*' ]]; then cp "$list" "$sel"; else grep -iF -- "$pat" "$list" > "$sel" || true; fi
    m=$(wc -l < "$sel")
    (( m )) || { bad "Keine Datei passt zu „$pat“."; continue; }
    head -25 "$sel" | sed 's/^/    /'; (( m > 25 )) && echo "    … und $(( m - 25 )) weitere"
    yesno "Diese $m Datei(en) zurückholen? (Die jetzigen Fassungen werden vorher aufgehoben)" n && return 0
  done
}

# ---------- 9) GX-Toolbox-Modul aktualisieren -------------------------------
menu_selfupdate() {
  head1 "GX-Toolbox-Modul aktualisieren"
  tb_choose || return 0
  local x
  while :; do
    tbx toolbox-info
    tb_menu "GX-Toolbox-Modul" "Jetzt auf die neueste Version aktualisieren" "Auf eine gesicherte Version zurückgehen" \
      "Automatische Aktualisierung an/aus" "Kanal wählen (stabil / Beta)"
    case $TB_PICK in
      0) return 0 ;;
      1) tbx toolbox-aktualisieren ;;
      2) ask x "Dateiname der gesicherten Version (backup-…zip, leer = zurück)" ""; [[ -n $x ]] && tbx toolbox-zurueck "$x" ;;
      3) if yesno "Automatische Aktualisierung einschalten (j) – oder aus (n)?" j; then tbx toolbox-auto an; else tbx toolbox-auto aus; fi ;;
      4) if yesno "Beta-Kanal (neue Versionen früher, zum Testen)? n = stabil" n; then tbx toolbox-kanal beta; else tbx toolbox-kanal stabil; fi ;;
    esac
  done
}

# ---------- Skript selbst aktualisieren -------------------------------------
sh_verify() { # sh_verify DATEI SIG-BASE64 -> 0, wenn die Ed25519-Signatur (Schlüssel wie beim Modul) passt
  local php=""
  php=$(tb_php_find 2>/dev/null) || php=$(command -v php 2>/dev/null) || return 2
  "$php" -r '$d = file_get_contents($argv[1]); $s = base64_decode($argv[2], true);
    if (!function_exists("sodium_crypto_sign_verify_detached")) exit(2);
    exit($s !== false && strlen($s) === SODIUM_CRYPTO_SIGN_BYTES && sodium_crypto_sign_verify_detached($s, $d, base64_decode($argv[3])) ? 0 : 1);' \
    "$1" "$2" "$GXTB_PUBKEY"
}
sh_update_check() { # beim Start im Menü: gibt es eine neuere Fassung? -> anbieten
  local j v sha sig new rc=0
  [[ -t 0 ]] && command -v curl >/dev/null || return 0
  j=$(curl -fsS --max-time 6 --proto =https "${SH_URL%.sh}.json" 2>/dev/null) || return 0
  v=$(sed -nE 's/.*"version": *"([0-9.]+)".*/\1/p' <<<"$j" | head -1)
  sha=$(sed -nE 's/.*"sha256": *"([0-9a-f]{64})".*/\1/p' <<<"$j" | head -1)
  sig=$(sed -nE 's/.*"sig": *"([A-Za-z0-9+\/=]+)".*/\1/p' <<<"$j" | head -1)
  [[ -n $v && -n $sha && -n $sig ]] && ver_lt "$SCRIPT_VERSION" "$v" || return 0
  echo
  echo "${C_Y}Es gibt eine neuere Fassung dieses Skripts: $v${C_0} (diese hier: $SCRIPT_VERSION)"
  yesno "Jetzt aktualisieren? (Prüfsumme und Signatur werden geprüft)" j || return 0
  new=$TMPDIR_SCRIPT/neu.sh
  curl -fsS --max-time 60 --proto =https -o "$new" "$SH_URL" || { warn "Download fehlgeschlagen – es geht mit dieser Fassung weiter."; return 0; }
  [[ $(sha256sum "$new" | cut -d' ' -f1) == "$sha" ]] || { warn "Prüfsumme stimmt nicht – NICHT aktualisiert."; return 0; }
  sh_verify "$new" "$sig" || rc=$?
  case $rc in
    0) ;;
    1) warn "Signatur ungültig – NICHT aktualisiert."; return 0 ;;
    *) warn "Signatur nicht prüfbar (PHP mit sodium fehlt) – NICHT automatisch aktualisiert."
       echo "  Von Hand: curl -fsSLO $SH_URL"; return 0 ;;
  esac
  bash -n "$new" || { warn "Neue Fassung lässt sich nicht lesen – NICHT aktualisiert."; return 0; }
  if [[ -f $0 && -w $0 ]]; then
    cat "$new" > "$0"
    [[ -f $INSTALL_PATH && $(realpath "$0") != $(realpath "$INSTALL_PATH") ]] && { cp "$new" "$INSTALL_PATH"; chmod 700 "$INSTALL_PATH"; }
    info "Aktualisiert auf $v – starte neu ..."
    trap - EXIT; rm -rf "$TMPDIR_SCRIPT"
    exec bash "$0" "${ORIG_ARGS[@]}"
  fi
  cp "$new" ./gambio-toolbox.sh 2>/dev/null && info "Neue Fassung gespeichert als $(pwd)/gambio-toolbox.sh – bitte damit neu starten." \
    || warn "Kann die neue Fassung nicht speichern. Von Hand: curl -fsSLO $SH_URL"
}

# =============================================================================
#  Start: Hauptmenü bzw. automatischer Lauf aus cron
# =============================================================================
if [[ ${1-} == --status ]]; then   # für Überwachung: Exit-Code 1 bei Problemen
  C_R=""; C_G=""; C_Y=""; C_0=""; backup_overview && exit 0 || exit 1
fi
if [[ ${1-} == --auto-backup ]]; then run_auto_backup "${2-}" "${3-voll}"; fi
if [[ ${1-} == --toolbox ]]; then   # Toolbox-Befehl ohne Menü, z.B. für eigene Überwachung
  [[ -f ${2-}/includes/configure.php ]] || die "Aufruf: $0 --toolbox <shop-ordner> <befehl> …   (Befehle: … hilfe)"
  TB_SHOP=$(cd "$2" && pwd -P); shift 2
  TB_PHP=$(tb_php_find) || die "Keine passende PHP-Kommandozeile gefunden (PHP 8 mit mysqli, zip, sodium, curl)."
  own=$(tb_owner "$TB_SHOP"); TB_AS=()
  (( IS_ROOT )) && [[ -n $own && $own != root ]] && TB_AS=(runuser -u "$own" --)
  [[ -f $TB_SHOP/$GXTB_REL/cli.php ]] || die "In $TB_SHOP fehlt GX-Toolbox ab $GXTB_MIN (einmal im Menü 6–9 installieren)."
  trap - ERR; rc=0; tb "$@" || rc=$?; exit $rc
fi

banner
sh_update_check
recover_guards
backup_overview || echo "  ${C_D}Details: Menü 4 bzw. Protokoll backup.log im Backup-Ordner${C_0}"
# installierte Kopie (für automatische Backups) aktuell halten
if [[ -f $0 && -f $INSTALL_PATH ]] && ! cmp -s "$0" "$INSTALL_PATH"; then
  cp "$0" "$INSTALL_PATH" && chmod 700 "$INSTALL_PATH" && info "Installierte Version für automatische Backups aktualisiert ($INSTALL_PATH)."
fi
echo "Tipp: Enter übernimmt den Vorschlag in [eckigen Klammern]. Abbrechen jederzeit mit Strg+C."
run_sub() { # Untermenü in eigener Shell: ein Abbruch darin führt zurück ins Hauptmenü
  ( trap '[[ -n ${BK_INPROGRESS-} ]] && rm -rf -- "$BK_INPROGRESS"' EXIT; "$1" ) || true
}
DIRECT=""
case ${1-} in
  --testshop) DIRECT=1 ;; --backup) DIRECT=2 ;; --auto) DIRECT=3 ;; --list) DIRECT=4 ;; --restore) DIRECT=5 ;;
  --zustand) DIRECT=6 ;; --extras) DIRECT=7 ;; --update) DIRECT=8 ;; --modul) DIRECT=9 ;;
esac
while :; do
  if [[ -n $DIRECT ]]; then MAIN=$DIRECT
  else
    head1 "Hauptmenü"
    item 1 "Testshop anlegen / neu aufsetzen (Kopie vom Live-Shop)"
    item 2 "Backup jetzt erstellen"
    item 3 "Automatische Backups einrichten / ändern / ausschalten"
    item 4 "Backups anzeigen, prüfen, löschen"
    item 5 "Backup wiederherstellen"
    echo "  ${C_D}– mit dem Modul GX-Toolbox im Shop –${C_0}"
    item 6 "Zustand & Sicherheit (Ampel, Sicherheits-Check, Überbleibsel)"
    item 7 "Zusatzfunktionen (Wartungsmodus, Cache, Aufräumen, Datenbank, Protokolle)"
    item 8 "Gambio-Update einspielen"
    item 9 "GX-Toolbox-Modul aktualisieren"
    item 0 "Beenden"
    while :; do ask MAIN "Was möchtest du tun?" 1; [[ $MAIN =~ ^[0-9]$ ]] && break; bad "Bitte eine Zahl von 0 bis 9."; done
  fi
  case $MAIN in
    0) echo "Tschüss!"; exit 0 ;;
    1) break ;;
    2) run_sub menu_backup_now ;;
    3) run_sub menu_auto ;;
    4) run_sub menu_list ;;
    5) run_sub menu_restore ;;
    6) run_sub menu_health ;;
    7) run_sub menu_extras ;;
    8) run_sub menu_update ;;
    9) run_sub menu_selfupdate ;;
  esac
  [[ -n $DIRECT ]] && exit 0
done

# =============================================================================
#  1) TESTSHOP anlegen / neu aufsetzen
# =============================================================================
head1 "Testshop anlegen / neu aufsetzen (Kopie Live -> Test)"
echo "Der Live-Shop wird nur gelesen und bleibt online. Vor jeder Änderung gibt es eine Zusammenfassung."

# ---------- 1. Live-Shop ----------------------------------------------------
head1 "1. Live-Shop"
find_shops
choose_shop LIVE_DIR "Welcher ist der LIVE-Shop?"
LIVE_REAL=$(cd "$LIVE_DIR" && pwd -P)
mapfile -t LIVE_DB < <(read_db_from_config "$LIVE_DIR/includes/configure.php")
LIVE_URL=$(read_url_from_config "$LIVE_DIR/includes/configure.php")
LIVE_SCHEME=${LIVE_URL%%://*}; [[ $LIVE_SCHEME == http* ]] || LIVE_SCHEME=https
LIVE_HOST_DEFAULT=${LIVE_URL#*://}
while :; do
  ask LIVE_HOST "Live-Domain (wie im Browser, ohne https://)" "${LIVE_HOST_DEFAULT}"
  LIVE_HOST=${LIVE_HOST#*://}; LIVE_HOST=${LIVE_HOST%%/*}
  [[ $LIVE_HOST =~ ^[A-Za-z0-9.-]+\.[A-Za-z0-9-]+$ ]] && break
  bad "Bitte eine Domain wie www.meinshop.de eingeben."
done
LIVE_BARE=${LIVE_HOST#www.}

# ---------- 2. Wohin soll der Testshop? ------------------------------------
head1 "2. Wo soll der Testshop liegen?"
item 1 "Eigene Domain/Subdomain, z.B. test.$LIVE_BARE"
item 2 "Unterordner im Live-Shop, z.B. $LIVE_HOST/testshop"
while :; do
  ask MODE "Auswahl (1 oder 2)" "${MODE:-1}"
  [[ $MODE == 1 || $MODE == 2 ]] && break
  bad "Bitte 1 oder 2 eingeben."; MODE=""
done

TEST_SUB=""   # nur Variante 2: Ordnername (ohne Slashes)
if [[ $MODE == 1 ]]; then
  while :; do
    ask TEST_HOST "Test-Domain (ohne https://)" "${TEST_HOST:-test.$LIVE_BARE}"
    TEST_HOST=${TEST_HOST#*://}; TEST_HOST=${TEST_HOST%%/*}
    if [[ ! $TEST_HOST =~ ^[A-Za-z0-9.-]+\.[A-Za-z0-9-]+$ ]]; then bad "Bitte eine Domain wie test.meinshop.de eingeben."; TEST_HOST=""
    elif [[ ${TEST_HOST,,} == "${LIVE_HOST,,}" ]]; then bad "Das ist die Live-Domain. Für einen Unterordner oben Variante 2 wählen."; TEST_HOST=""
    else break; fi
  done
  TEST_DIR_DEFAULT="$(dirname "$LIVE_REAL")/$TEST_HOST"
else
  while :; do
    ask TEST_SUB "Name des Unterordners" "${TEST_SUB:-testshop}"
    TEST_SUB=${TEST_SUB#/}; TEST_SUB=${TEST_SUB%/}
    if [[ ! $TEST_SUB =~ ^[A-Za-z0-9._-]+$ ]]; then bad "Nur Buchstaben, Zahlen, . _ - (keine Unterordner)."; TEST_SUB=""; continue; fi
    case $TEST_SUB in
      admin|cache|images|includes|templates|themes|lang|inc|GX*|Gambio*|vendor|media|export|import|logfiles|download|uploads|public|system|gm|gambio_*|api|styleedit|ext|pub|JSEngine|ResponsiveFilemanager|PdfCreator|version_info)
        bad "'$TEST_SUB' ist ein Gambio-Systemordner. Bitte anderen Namen wählen."; TEST_SUB=""; continue ;;
    esac
    break
  done
  TEST_HOST=$LIVE_HOST
  TEST_DIR_DEFAULT="$LIVE_REAL/$TEST_SUB"
fi
TEST_BARE=${TEST_HOST#www.}

# ---------- Webserver erkennen (nur Variante 1) ----------------------------
PANEL=""; WEBSERVER=""; WS_HAS_HOST=0; WS_DOCROOT=""; LIVE_VHOST_FILE=""
[[ -d /usr/local/psa ]] && PANEL="Plesk"
[[ -d /usr/local/cpanel ]] && PANEL="cPanel"
[[ -d /usr/local/ispconfig ]] && PANEL="ISPConfig"
[[ -d /var/www/froxlor || -d /usr/local/froxlor ]] && PANEL="Froxlor"
[[ -d /home/keyhelp ]] && PANEL="KeyHelp"
APACHECTL=$(command -v apache2ctl || command -v apachectl || true)
NGINX=$(command -v nginx || true)
if pgrep -x apache2 >/dev/null 2>&1 || pgrep -x httpd >/dev/null 2>&1; then WEBSERVER=apache
elif pgrep -x nginx >/dev/null 2>&1; then WEBSERVER=nginx; fi

apache_vhost_file() { # host -> Datei mit dem vhost
  "$APACHECTL" -S 2>/dev/null | perl -ne '
    BEGIN { $h = shift @ARGV }
    if (/namevhost\s+(\S+)\s+\((.+?):\d+\)/) { $f = $2; print "$f\n" and exit if lc $1 eq lc $h; }
    elsif (/^\s+alias\s+(\S+)/) { print "$f\n" and exit if lc $1 eq lc $h; }' "$1"
}
nginx_vhost_file() { # host -> Datei mit server_name host
  "$NGINX" -T 2>/dev/null | perl -ne '
    BEGIN { $h = shift @ARGV }
    if (/^# configuration file (.+):\s*$/) { $f = $1; next }
    if (/^\s*server_name\s+([^;]+);/) { for (split /\s+/, $1) { if (lc $_ eq lc $h) { print "$f\n"; exit } } }' "$1"
}
vhost_docroot() { # datei -> DocumentRoot/root
  if [[ $WEBSERVER == apache ]]; then
    perl -ne 'print "$1\n" and exit if /^\s*DocumentRoot\s+"?([^"\s]+)/i' "$1"
  else
    perl -ne 'print "$1\n" and exit if /^\s*root\s+([^;]+);/' "$1"
  fi
}

if [[ $MODE == 1 && -z $PANEL && -n $WEBSERVER ]]; then
  if [[ $WEBSERVER == apache && -n $APACHECTL ]]; then
    f=$(apache_vhost_file "$TEST_HOST" || true); LIVE_VHOST_FILE=$(apache_vhost_file "$LIVE_HOST" || true)
  elif [[ $WEBSERVER == nginx && -n $NGINX ]]; then
    f=$(nginx_vhost_file "$TEST_HOST" || true); LIVE_VHOST_FILE=$(nginx_vhost_file "$LIVE_HOST" || true)
  fi
  if [[ -n ${f-} ]]; then
    WS_HAS_HOST=1; WS_DOCROOT=$(vhost_docroot "$f" || true); WS_DOCROOT=${WS_DOCROOT%/}
    info "Webserver ($WEBSERVER): $TEST_HOST ist bereits eingerichtet ($f), Verzeichnis: ${WS_DOCROOT:-?}"
    [[ -n $WS_DOCROOT ]] && TEST_DIR_DEFAULT=$WS_DOCROOT
  fi
fi

# Sicherheitsprüfungen der Pfade (Verzeichnis wird erst nach der Bestätigung angelegt)
while :; do
  ask TEST_DIR "Verzeichnis für den Testshop" "${TEST_DIR:-$TEST_DIR_DEFAULT}"
  TEST_DIR=${TEST_DIR%/}; msg=""
  if [[ $TEST_DIR != /* ]]; then msg="Der Pfad muss mit / beginnen, z.B. $TEST_DIR_DEFAULT"
  else
    TEST_REAL=$(realpath -m "$TEST_DIR")
    if   [[ $TEST_REAL == "/" || ${#TEST_REAL} -le 5 ]]; then msg="Dieses Verzeichnis ist zu allgemein: $TEST_REAL"
    elif [[ $LIVE_REAL == "$TEST_REAL" ]]; then msg="Das ist das Verzeichnis des Live-Shops!"
    elif [[ $LIVE_REAL/ == "$TEST_REAL"/* ]]; then msg="Der Live-Shop liegt in diesem Verzeichnis – es würde mitgelöscht!"
    elif [[ $TEST_REAL == "$HOME" ]]; then msg="Das ist das Home-Verzeichnis."
    elif [[ $MODE == 1 && $TEST_REAL/ == "$LIVE_REAL"/* ]]; then msg="Das liegt im Live-Shop. Dafür Variante 2 (Unterordner) wählen."
    elif [[ $MODE == 2 && $(dirname "$TEST_REAL") != "$LIVE_REAL" ]]; then msg="Bei Variante 2 muss der Ordner direkt im Live-Shop liegen: $LIVE_REAL/<name>"
    fi
  fi
  [[ -z $msg ]] && break
  bad "$msg"; TEST_DIR=""
done
[[ $MODE == 2 ]] && TEST_SUB=$(basename "$TEST_REAL")
[[ -n $WS_DOCROOT && $WS_DOCROOT != "$TEST_DIR" && $WS_DOCROOT != "$TEST_REAL" ]] && \
  warn "Der Webserver zeigt für $TEST_HOST auf $WS_DOCROOT, nicht auf $TEST_DIR!"

# Vorhandenen Inhalt prüfen: alter Testshop? fremde Dateien?
OLD_TEST=0
OLD_TEST_DB=("" "" "" "")
# Merkzettel pro Testshop: übersteht einen abgebrochenen Lauf (Test-DB-Zugang + Verzeichnisschutz)
STATE=$HOME/.gambio-toolbox/testshop-$(printf '%s' "$TEST_REAL" | tr -c 'A-Za-z0-9._-' '_')
if [[ -f $STATE/in-arbeit ]]; then
  OLD_TEST=1
  mapfile -t OLD_TEST_DB < "$STATE/in-arbeit"
  warn "Der letzte Lauf für diesen Testshop wurde abgebrochen – der Testshop ist unvollständig."
  info "Test-DB-Zugang und Verzeichnisschutz vom letzten Lauf übernommen."
elif [[ -f $TEST_DIR/includes/configure.php ]]; then
  OLD_TEST=1
  mapfile -t OLD_TEST_DB < <(read_db_from_config "$TEST_DIR/includes/configure.php")
  if [[ ${OLD_TEST_DB[3]-} == "${LIVE_DB[3]-}" && ${OLD_TEST_DB[0]%%:*} == "${LIVE_DB[0]%%:*}" ]]; then
    warn "Die configure.php in $TEST_DIR zeigt auf die LIVE-Datenbank (abgebrochene Kopie?) – Zugang NICHT übernommen."
    OLD_TEST_DB=("" "" "" "")
  else
    info "Vorhandener Testshop gefunden – DB-Zugang daraus übernommen."
  fi
elif [[ -n $(ls -A "$TEST_DIR" 2>/dev/null | grep -vE '^(\.htaccess|\.htpasswd.*|\.htuser.*|\.well-known|cgi-bin|index\.html?|robots\.txt|favicon\.ico)$' || true) ]]; then
  warn "In $TEST_DIR liegen Dateien, die KEIN Gambio-Shop sind:"
  ls -A "$TEST_DIR" | head -10 | sed 's/^/      /'
  yesno "Diese Dateien wirklich LÖSCHEN und durch den Testshop ersetzen?" n || die "Abgebrochen – nichts wurde verändert."
fi

# ---------- 3. Datenbanken --------------------------------------------------
head1 "3. Live-Datenbank (aus $LIVE_DIR/includes/configure.php gelesen)"
LIVE_CNF=$TMPDIR_SCRIPT/live.cnf; TEST_CNF=$TMPDIR_SCRIPT/test.cnf
live_sql() { "$MYSQL" --defaults-extra-file="$LIVE_CNF" "$L_NAME" "$@"; }
L_HOST=${LIVE_DB[0]-}; L_USER=${LIVE_DB[1]-}; L_PASS=${LIVE_DB[2]-}; L_NAME=${LIVE_DB[3]-}
echo "Normalerweise einfach 4x Enter – die Werte stammen aus dem Live-Shop."
while :; do
  ask        L_HOST "DB-Host"     "$L_HOST"
  ask        L_USER "DB-Benutzer" "$L_USER"
  ask_secret L_PASS "DB-Passwort" "$L_PASS"
  ask        L_NAME "DB-Name"     "$L_NAME"
  write_cnf "$LIVE_CNF" "$L_HOST" "$L_USER" "$L_PASS"
  if ! live_sql -e 'SELECT 1' >/dev/null 2>&1; then bad "Keine Verbindung zur Live-DB – bitte Angaben prüfen."; continue; fi
  live_sql -N -B -e "SELECT 1 FROM gx_configurations LIMIT 1" >/dev/null 2>&1 \
    || die "In der Live-DB fehlt die Tabelle gx_configurations – Gambio ab Version 4 nötig."
  break
done

head1 "4. Test-Datenbank"
if (( OLD_TEST )); then
  def_name=${OLD_TEST_DB[3]-}; def_user=${OLD_TEST_DB[1]-}; def_pass=${OLD_TEST_DB[2]-}; def_host=${OLD_TEST_DB[0]:-$L_HOST}
else
  echo "Noch kein Testshop vorhanden. Gib eine vorhandene leere Datenbank an – oder neue Namen,"
  echo "dann versucht das Skript, die Datenbank anzulegen (geht nur mit MySQL-Adminrechten,"
  echo "bei Shared Hosting die DB vorher im Kundenmenü des Hosters anlegen)."
  def_name="${L_NAME:0:59}_test"; def_user="${L_USER:0:27}_test"; def_pass=""; def_host=$L_HOST
fi
while :; do
  ask        T_HOST "DB-Host"     "$def_host"
  ask        T_NAME "DB-Name"     "$def_name"
  ask        T_USER "DB-Benutzer" "$def_user"
  if [[ -n $def_pass ]]; then ask_secret T_PASS "DB-Passwort" "$def_pass"
  else ask_secret T_PASS "DB-Passwort (leer = neues Passwort erzeugen, falls die DB angelegt wird)"; fi
  if [[ -z $T_NAME || -z $T_USER ]]; then bad "DB-Name und DB-Benutzer dürfen nicht leer sein."; continue; fi
  if [[ ! $T_NAME =~ ^[A-Za-z0-9_]+$ || ! $T_USER =~ ^[A-Za-z0-9_]+$ ]]; then bad "DB-Name/Benutzer nur aus A-Z, a-z, 0-9 und _"; continue; fi
  if (( ${#T_USER} > 32 )); then bad "DB-Benutzername zu lang (max. 32 Zeichen)."; continue; fi
  if [[ $T_NAME == "$L_NAME" && ${T_HOST%%:*} == "${L_HOST%%:*}" ]]; then
    bad "Das ist die Datenbank des LIVE-Shops! Bitte eine eigene Test-Datenbank angeben."; def_name=""; continue
  fi
  break
done

test_sql() { "$MYSQL" --defaults-extra-file="$TEST_CNF" "$T_NAME" "$@"; }
try_test_conn() { write_cnf "$TEST_CNF" "$T_HOST" "$T_USER" "$T_PASS"; test_sql -e 'SELECT 1' >/dev/null 2>&1; }

CREATE_DB=0; ADMIN_CNF=""
if ! { [[ -n $T_PASS ]] && try_test_conn; }; then
  warn "Mit diesen Angaben ist keine Verbindung zur Test-DB möglich (gibt es sie schon?)."
  # MySQL-Adminzugang suchen: root per Socket / ~/.my.cnf, sonst nachfragen
  if "$MYSQL" -N -B -e "SELECT 1" >/dev/null 2>&1 && "$MYSQL" -N -B -e "SHOW GRANTS" 2>/dev/null | grep -qiE "ALL PRIVILEGES ON \*\.\*|CREATE USER"; then
    ADMIN_CNF="none"
  else
    ask ADM_USER "MySQL-Admin-Benutzer zum Anlegen (leer = abbrechen)" ""
    if [[ -n $ADM_USER ]]; then
      ask_secret ADM_PASS "Passwort für $ADM_USER"
      ADMIN_CNF=$TMPDIR_SCRIPT/admin.cnf; write_cnf "$ADMIN_CNF" "$T_HOST" "$ADM_USER" "$ADM_PASS"
      "$MYSQL" --defaults-extra-file="$ADMIN_CNF" -e "SELECT 1" >/dev/null 2>&1 || die "Admin-Login fehlgeschlagen."
    fi
  fi
  [[ -n $ADMIN_CNF ]] || die "Test-DB nicht erreichbar und keine Adminrechte zum Anlegen.
       Lege im Kundenmenü deines Hosters eine leere Datenbank + Benutzer an
       und starte das Skript erneut mit diesen Zugangsdaten."
  [[ $T_NAME =~ ^[A-Za-z0-9_]+$ && $T_USER =~ ^[A-Za-z0-9_]+$ ]] || die "DB-Name/Benutzer bitte nur aus A-Z, a-z, 0-9, _"
  (( ${#T_USER} <= 32 )) || die "DB-Benutzername zu lang (max. 32 Zeichen)."
  yesno "Datenbank '$T_NAME' und Benutzer '$T_USER' jetzt anlegen?" j || die "Abgebrochen – nichts wurde verändert."
  CREATE_DB=1
  [[ -n $T_PASS ]] || { T_PASS=$(randpw 24); GENERATED_DB_PASS=1; }
fi

# ---------- Sicherheitsprüfung: sieht das ZIEL wie ein echter Live-Shop aus? --
# Testshops dieses Skripts haben keinen Shop-Key und sind offline/geschützt.
LIVE_SIGNS=()
if (( ! CREATE_DB )) && test_sql -N -B -e "SELECT 1 FROM gx_configurations LIMIT 1" >/dev/null 2>&1; then
  tk=$(test_sql -N -B -e "SELECT value FROM gx_configurations WHERE \`key\`='configuration/GAMBIO_SHOP_KEY'" 2>/dev/null || true)
  [[ -n $tk ]] && LIVE_SIGNS+=("In der Ziel-Datenbank '$T_NAME' ist ein Shop-Key eingetragen.")
  toff=$(test_sql -N -B -e "SELECT value FROM gx_configurations WHERE \`key\`='gm_configuration/GM_SHOP_OFFLINE'" 2>/dev/null || true)
  if [[ $toff != checked ]]; then
    nord=$(test_sql -N -B -e "SELECT COUNT(*) FROM orders WHERE date_purchased > NOW() - INTERVAL 14 DAY" 2>/dev/null || echo 0)
    (( ${nord:-0} > 0 )) && LIVE_SIGNS+=("Der Ziel-Shop ist online und hat $nord Bestellungen aus den letzten 14 Tagen.")
  fi
fi
if (( OLD_TEST )) && [[ ! -f $STATE/in-arbeit ]] && ! is_testshop_dir "$TEST_DIR" \
   && ! { [[ -f $TEST_DIR/.htaccess ]] && grep -qiE '^[[:space:]]*AuthType' "$TEST_DIR/.htaccess"; }; then
  LIVE_SIGNS+=("Das Ziel-Verzeichnis ist weder für Suchmaschinen gesperrt noch passwortgeschützt.")
fi
if (( ${#LIVE_SIGNS[@]} )); then
  echo
  echo "${C_R}┏━━ ACHTUNG: Das Ziel sieht nach einem ECHTEN Shop aus! ━━━━━━━━━━━━━━━━━━━━━━━━${C_0}"
  for s in "${LIVE_SIGNS[@]}"; do echo "${C_R}┃${C_0} - $s"; done
  echo "${C_R}┃${C_0} Ziel: $TEST_REAL  /  Datenbank: $T_NAME"
  echo "${C_R}┃${C_0} Wird fortgefahren, werden dieser Shop und seine Datenbank ÜBERSCHRIEBEN."
  echo "${C_R}┗━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━${C_0}"
  read -r -p "Nur wenn das sicher ein Testshop ist: ÜBERSCHREIBEN eintippen (sonst Abbruch): " s || eof
  [[ $s == "ÜBERSCHREIBEN" || $s == "UEBERSCHREIBEN" ]] || die "Abgebrochen – nichts wurde verändert."
fi

# ---------- 5. Optionen -----------------------------------------------------
head1 "5. Optionen"
DO_BACKUP=0
if (( OLD_TEST )) && yesno "Backup vom bisherigen Testshop anlegen (Dateien + DB)?" n; then
  DO_BACKUP=1
  ask BACKUP_DIR "Backup-Verzeichnis (außerhalb beider Shops)" "$HOME/testshop-backup-$(date +%Y%m%d-%H%M%S)"
fi
yesno "ALLE E-Mails im Testshop blockieren, auch manuell ausgelöste (empfohlen)?" j && MAIL_BLOCK=1 || MAIL_BLOCK=0
yesno "Testshop auf OFFLINE stellen (nur eingeloggte Admins sehen ihn)?" j && SET_OFFLINE=1 || SET_OFFLINE=0
echo "Der LIVE-Shop bleibt während der Kopie normal online – Kunden können weiter bestellen."
yesno "LIVE-Shop für die Dauer der Kopie trotzdem offline stellen?" n && LIVE_OFFLINE=1 || LIVE_OFFLINE=0
live_online_again() { # Live-Shop zurück auf den Zustand vor der Kopie
  [[ -n ${GUARD-} ]] && rm -f "$GUARD/aktiv"   # Wächter muss nichts mehr tun
  live_sql -e "UPDATE gx_configurations SET value=$(sql_str "$LIVE_OFF_ORIG") WHERE \`key\`='gm_configuration/GM_SHOP_OFFLINE'"
  LIVE_OFF_ACTIVE=0
  if [[ $LIVE_OFF_ORIG == checked ]]; then info "LIVE-Shop bleibt offline (war er vorher auch)."; else info "LIVE-Shop ist wieder online."; fi
}

# Verzeichnisschutz: vorhandenen übernehmen oder neu anlegen
HAS_AUTH=0
[[ -f $TEST_DIR/.htaccess ]] && grep -qiE '^[[:space:]]*AuthType' "$TEST_DIR/.htaccess" && HAS_AUTH=1
[[ -f $STATE/in-arbeit && -s $STATE/auth-block ]] && grep -q . "$STATE/auth-block" && HAS_AUTH=1
NEW_AUTH=0
if (( ! HAS_AUTH )); then
  if yesno "Verzeichnisschutz (Benutzer + Passwort) für den Testshop anlegen (empfohlen)?" j; then
    NEW_AUTH=1
    ask AUTH_USER "Benutzername" "test"
    ask AUTH_PASS "Passwort" "$(randpw 12)"
  fi
fi

# Webserver für neue Domain einrichten?
SETUP_VHOST=0; SETUP_SSL=0
if [[ $MODE == 1 ]] && (( ! WS_HAS_HOST )); then
  if [[ -n $PANEL ]]; then
    warn "$PANEL erkannt: Bitte die Domain $TEST_HOST im $PANEL anlegen,"
    warn "Dokumentenverzeichnis: $TEST_REAL  (gleiche PHP-Version wie der Live-Shop!)"
  elif (( IS_ROOT )) && [[ -n $WEBSERVER && -n $LIVE_VHOST_FILE ]]; then
    info "Webserver: $WEBSERVER, Live-Shop ist in $LIVE_VHOST_FILE eingerichtet."
    if yesno "$TEST_HOST im $WEBSERVER genauso wie den Live-Shop einrichten?" j; then
      SETUP_VHOST=1
      if command -v certbot >/dev/null && [[ $LIVE_SCHEME == https ]]; then
        yesno "SSL-Zertifikat für $TEST_HOST per Let's Encrypt (certbot) holen?" j && SETUP_SSL=1
      fi
    fi
  else
    warn "Die Domain $TEST_HOST ist auf diesem Server nicht eingerichtet."
    warn "Bitte im Kundenmenü des Hosters anlegen, Verzeichnis: $TEST_REAL, mit SSL-Zertifikat."
  fi
fi
[[ $MODE == 1 ]] && domain_check

LIVE_ROBOTS_LINE=0
if [[ $MODE == 2 ]]; then
  echo "Hinweis: Suchmaschinen lesen nur die robots.txt im Hauptverzeichnis (= Live-Shop)."
  if yesno "In die robots.txt des LIVE-Shops 'Disallow: /$TEST_SUB/' eintragen?" j; then LIVE_ROBOTS_LINE=1; fi
fi

# ---------- Speicherplatz prüfen (eine volle Platte würde auch den LIVE-Shop lahmlegen) --
exist_parent() { local p=$1; while [[ ! -e $p ]]; do p=$(dirname "$p"); done; echo "$p"; }
free_bytes() { echo $(( $(df -Pk "$(exist_parent "$1")" | awk 'NR==2 {print $4}') * 1024 )); }
RESERVE=$(( 1024 * 1024 * 1024 ))   # 1 GB muss danach frei bleiben
DU_EX=(--exclude="$LIVE_REAL/cache"); [[ $MODE == 2 ]] && DU_EX+=(--exclude="$LIVE_REAL/$TEST_SUB")
need_files=$(du -sb "${DU_EX[@]}" "$LIVE_REAL" 2>/dev/null | cut -f1)
old_files=0; (( OLD_TEST )) && old_files=$(du -sb "$TEST_REAL" 2>/dev/null | cut -f1)
need_files=$(( need_files - old_files )); (( need_files < 0 )) && need_files=0
need_db=$(live_sql -N -B -e "SELECT COALESCE(SUM(data_length+index_length),0) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()")
need_db=$(( need_db * 12 / 10 ))
if (( ! CREATE_DB )); then
  old_db=$(test_sql -N -B -e "SELECT COALESCE(SUM(data_length+index_length),0) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()" 2>/dev/null || echo 0)
  need_db=$(( need_db - old_db )); (( need_db < 0 )) && need_db=0
fi
# Datenbank-Verzeichnis nur prüfbar, wenn die DB auf diesem Server liegt
DB_DATADIR=$(live_sql -N -B -e "SELECT @@datadir" 2>/dev/null || true)
dev_files=$(stat -c %d "$(exist_parent "$TEST_REAL")")
SPACE_MSG=""
if [[ -n $DB_DATADIR && -d $DB_DATADIR ]] && [[ $(stat -c %d "$DB_DATADIR") == "$dev_files" ]]; then
  need=$(( need_files + need_db + RESERVE )); free=$(free_bytes "$TEST_REAL")
  (( free >= need )) || die "Zu wenig Speicherplatz: frei $(hsize $free), benötigt ca. $(hsize $need) (Dateien + Datenbank + 1 GB Reserve).
       Eine volle Platte würde auch den LIVE-Shop lahmlegen – bitte erst Platz schaffen. Es wurde nichts verändert."
  SPACE_MSG="Speicherplatz: benötigt ca. $(hsize $(( need - RESERVE ))), frei $(hsize $free)"
else
  need=$(( need_files + RESERVE )); free=$(free_bytes "$TEST_REAL")
  (( free >= need )) || die "Zu wenig Speicherplatz für die Dateien: frei $(hsize $free), benötigt ca. $(hsize $need) (inkl. 1 GB Reserve). Es wurde nichts verändert."
  if [[ -n $DB_DATADIR && -d $DB_DATADIR ]]; then
    fdb=$(free_bytes "$DB_DATADIR")
    (( fdb >= need_db + RESERVE )) || die "Zu wenig Speicherplatz für die Datenbank ($DB_DATADIR): frei $(hsize $fdb), benötigt ca. $(hsize $(( need_db + RESERVE )))."
  else
    warn "Die Datenbank liegt auf einem anderen Server – dort freien Platz bitte selbst prüfen (ca. $(hsize $need_db))."
  fi
  SPACE_MSG="Speicherplatz: Dateien ca. $(hsize $need_files) bei $(hsize $free) frei, Datenbank ca. $(hsize $need_db)"
fi

# ---------- Zusammenfassung + Bestätigung ----------------------------------
TEST_URL_PATH=""; [[ $MODE == 2 ]] && TEST_URL_PATH="/$TEST_SUB"
TEST_SCHEME=$LIVE_SCHEME
CONFIRM_TOKEN="$TEST_HOST$TEST_URL_PATH"
head1 "Zusammenfassung"
echo "  LIVE (nur lesen):  $LIVE_REAL   $LIVE_SCHEME://$LIVE_HOST   DB: $L_NAME"
if (( OLD_TEST )); then
  echo "  TEST (${C_R}wird ERSETZT${C_0}): $TEST_REAL   $TEST_SCHEME://$CONFIRM_TOKEN   DB: $T_NAME"
else
  echo "  TEST (neu):        $TEST_REAL   $TEST_SCHEME://$CONFIRM_TOKEN   DB: $T_NAME"
fi
(( CREATE_DB ))   && echo "  - Test-DB + Benutzer werden angelegt"
(( SETUP_VHOST )) && echo "  - $WEBSERVER: $TEST_HOST wird eingerichtet$( (( SETUP_SSL )) && echo ' (+ SSL via certbot)')"
(( NEW_AUTH ))    && echo "  - Verzeichnisschutz: Benutzer '$AUTH_USER'"
(( LIVE_ROBOTS_LINE )) && echo "  - LIVE robots.txt: + 'Disallow: /$TEST_SUB/'"
(( LIVE_OFFLINE )) && echo "  - ${C_Y}LIVE-Shop während der Kopie OFFLINE${C_0} (danach automatisch wieder wie vorher, auch bei Abbruch)"
echo "  - $SPACE_MSG"
if (( LIVE_OFFLINE )) && [[ -z ${STY-}${TMUX-} ]]; then
  echo "  ${C_D}Tipp: bricht die SSH-Verbindung ab, stellt ein Wächter-Prozess den Live-Shop trotzdem wieder online.${C_0}"
fi
echo
while :; do
  read -r -p "Zum Starten die Test-Adresse eintippen ($CONFIRM_TOKEN), leer = abbrechen: " CONFIRM || eof
  [[ -z $CONFIRM ]] && die "Abgebrochen – nichts wurde verändert."
  [[ ${CONFIRM,,} == "${CONFIRM_TOKEN,,}" ]] && break
  bad "Stimmt nicht überein. Bitte genau so eintippen: $CONFIRM_TOKEN"
done

LOG=$HOME/testshop-clone-$(date +%Y%m%d-%H%M%S).log
( umask 077; : > "$LOG" )
exec > >(tee -a "$LOG") 2>&1
info "Protokoll: $LOG"
mkdir -p "$TEST_DIR"
[[ $(cd "$TEST_DIR" && pwd -P) == "$TEST_REAL" ]] || die "Pfad $TEST_DIR löst anders auf als erwartet – abgebrochen."

# ---------- A. Test-DB anlegen ----------------------------------------------
if (( CREATE_DB )); then
  adm() { if [[ $ADMIN_CNF == none ]]; then "$MYSQL" "$@"; else "$MYSQL" --defaults-extra-file="$ADMIN_CNF" "$@"; fi; }
  read -r CS COLL < <(live_sql -N -B -e "SELECT DEFAULT_CHARACTER_SET_NAME, DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME=DATABASE()")
  hosts=("%"); [[ ${T_HOST%%:*} == localhost || ${T_HOST%%:*} == 127.0.0.1 ]] && hosts=(localhost 127.0.0.1)
  adm -e "CREATE DATABASE IF NOT EXISTS \`$T_NAME\` CHARACTER SET ${CS:-utf8mb4} COLLATE ${COLL:-utf8mb4_unicode_ci};"
  user_exists=$(adm -N -B -e "SELECT COUNT(*) FROM mysql.user WHERE User=$(sql_str "$T_USER")")
  for h in "${hosts[@]}"; do
    if [[ $user_exists == 0 ]]; then
      adm -e "CREATE USER $(sql_str "$T_USER")@$(sql_str "$h") IDENTIFIED BY $(sql_str "$T_PASS");"
    fi
    adm -e "GRANT ALL PRIVILEGES ON \`$T_NAME\`.* TO $(sql_str "$T_USER")@$(sql_str "$h"); FLUSH PRIVILEGES;" 2>/dev/null || true
  done
  try_test_conn || die "Test-DB angelegt, aber Login mit '$T_USER' klappt nicht (existiert der Benutzer schon mit anderem Passwort?)."
  info "Test-DB '$T_NAME' und Benutzer '$T_USER' angelegt."
fi
write_cnf "$TEST_CNF" "$T_HOST" "$T_USER" "$T_PASS"

# Sicherheitsnetz: dieselbe Datenbank auf demselben Server?
id_live=$(live_sql -N -B -e "SELECT CONCAT(@@hostname,':',@@port,'/',DATABASE())")
id_test=$(test_sql -N -B -e "SELECT CONCAT(@@hostname,':',@@port,'/',DATABASE())")
[[ $id_live != "$id_test" ]] || die "Test-DB ist identisch mit der Live-DB ($id_live)! Abgebrochen."
# Test-DB enthält Tabellen, aber keinen Gambio-Shop? (z.B. versehentlich WordPress-DB angegeben)
n_tables=$(test_sql -N -B -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()")
if (( n_tables > 0 )) && ! test_sql -N -B -e "SELECT 1 FROM gx_configurations LIMIT 1" >/dev/null 2>&1; then
  die "Die Test-DB '$T_NAME' enthält $n_tables Tabellen, aber keinen Gambio-Shop – falsche DB? Abgebrochen."
fi

# ---------- B. Backup alter Testshop ---------------------------------------
if (( DO_BACKUP )); then
  mkdir -p "$BACKUP_DIR"
  info "Sichere alten Testshop nach $BACKUP_DIR ..."
  tar -czf "$BACKUP_DIR/files.tar.gz" -C "$TEST_DIR" .
  "$MYSQLDUMP" --defaults-extra-file="$TEST_CNF" --single-transaction --quick --no-tablespaces "$T_NAME" | gzip > "$BACKUP_DIR/db.sql.gz"
fi

# Verzeichnisschutz merken (.htpasswd + Auth-Zeilen aus .htaccess)
# (im Merkzettel, damit er auch nach einem abgebrochenen Lauf noch da ist)
SAVE=$STATE/auth
shopt -s nullglob dotglob
if [[ -f $STATE/in-arbeit ]]; then   # abgebrochener Lauf: gemerkten Schutz weiterverwenden
  AUTH_BLOCK=$(cat "$STATE/auth-block" 2>/dev/null || true)
else
  rm -rf "$STATE"; mkdir -p "$SAVE"; chmod 700 "$STATE"
  for f in "$TEST_DIR"/.htpasswd* "$TEST_DIR"/.htuser*; do cp -a "$f" "$SAVE/"; done
  AUTH_BLOCK=""
  if [[ -f $TEST_DIR/.htaccess ]]; then
    AUTH_BLOCK=$(grep -Ei '^[[:space:]]*(AuthType|AuthName|AuthUserFile|AuthGroupFile|AuthBasicProvider|Require[[:space:]]+(valid-user|user|group))' "$TEST_DIR/.htaccess" || true)
  fi
  printf '%s\n' "$AUTH_BLOCK" > "$STATE/auth-block"
fi
mkdir -p "$SAVE"
# ab hier gilt der Testshop als "in Arbeit", bis der Lauf vollständig durch ist
( umask 077; printf '%s\n' "$T_HOST" "$T_USER" "$T_PASS" "$T_NAME" > "$STATE/in-arbeit" )

# ---------- C. Alten Testshop löschen ---------------------------------------
info "Leere Test-Verzeichnis $TEST_REAL ..."
items=("$TEST_REAL"/*)
(( ${#items[@]} )) && rm -rf -- "${items[@]}"
shopt -u dotglob nullglob

DROP_SQL=$(test_sql -N -B -e "
  SELECT CONCAT('DROP ', IF(TABLE_TYPE='VIEW','VIEW','TABLE'), ' IF EXISTS \`', TABLE_NAME, '\`;')
  FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE();")
if [[ -n $DROP_SQL ]]; then
  info "Lösche alle Tabellen der Test-DB $T_NAME ..."
  printf 'SET FOREIGN_KEY_CHECKS=0;\n%s\nSET FOREIGN_KEY_CHECKS=1;\n' "$DROP_SQL" | test_sql
fi

if (( LIVE_OFFLINE )); then
  LIVE_OFF_ORIG=$(live_sql -N -B -e "SELECT value FROM gx_configurations WHERE \`key\`='gm_configuration/GM_SHOP_OFFLINE'")
  start_live_guard
  live_sql -e "UPDATE gx_configurations SET value='checked' WHERE \`key\`='gm_configuration/GM_SHOP_OFFLINE'"
  LIVE_OFF_ACTIVE=1; info "LIVE-Shop für die Kopie offline gestellt (Wächter aktiv)."
fi

# ---------- D. Dateien kopieren ---------------------------------------------
info "Kopiere Dateien Live -> Test (kann dauern) ..."
EXCL=(); [[ $MODE == 2 ]] && EXCL=(--exclude="/$TEST_SUB/")
if (( HAVE_RSYNC )); then
  # Cache-Inhalte nicht mitkopieren, nur Struktur (.htaccess / index.html)
  rsync -a "${EXCL[@]}" \
    --include='/cache/**/' --include='/cache/**/.htaccess' --include='/cache/**/index.html' \
    --include='/cache/.htaccess' --include='/cache/index.html' --exclude='/cache/**' \
    "$LIVE_REAL"/ "$TEST_REAL"/
else
  TEX=(); [[ $MODE == 2 ]] && TEX=(--exclude="./$TEST_SUB")
  tar -C "$LIVE_REAL" "${TEX[@]}" -cf - . | tar -C "$TEST_REAL" -xpf -
fi
# GX-Toolbox im Testshop: eigene Daten statt Einstellungen/Backups/Zeitplan des Live-Shops
if [[ -d $TEST_REAL/GXModules/KeinFabi/GXToolbox ]]; then
  rm -f "$TEST_REAL/GXModules/KeinFabi/GXToolbox/datadir.php"
  find "$TEST_REAL/GXModules/KeinFabi/GXToolbox" -mindepth 1 -maxdepth 1 -type d -name 'data-*' -exec rm -rf {} +
fi

# ---------- E. Datenbank kopieren -------------------------------------------
info "Kopiere Datenbank $L_NAME -> $T_NAME ..."
"$MYSQLDUMP" --defaults-extra-file="$LIVE_CNF" --single-transaction --quick \
  --no-tablespaces --routines --triggers "$L_NAME" \
  | sed -E 's/DEFINER=`[^`]+`@`[^`]+`//g' \
  | test_sql
info "Datenbank kopiert ($(test_sql -N -B -e 'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()') Tabellen)."
(( LIVE_OFFLINE )) && live_online_again

# ---------- F. Test-DB entschärfen ------------------------------------------
cfg() { test_sql -N -B -e "$1"; }

# Shop-Key, Gambio Hub und Gambio Store komplett trennen. Der Hub legt Client-Key,
# PayPal-Token, Meco-Media-Shop-ID und eine "Remote-Config" (Einstellungen der
# Hub-Zahlarten) in gx_configurations ab. Zusätzlich alles mit HUB + KEY/TOKEN/
# SECRET/SHOP_ID im Namen, falls neuere Connector-Versionen weitere Werte speichern.
HUB_WHERE="(\`key\` IN ('configuration/GAMBIO_SHOP_KEY','gm_configuration/GAMBIO_HUB_CLIENT_KEY',
  'gm_configuration/GAMBIO_HUB_PAYPAL_HUB_ACCESS_TOKEN','gm_configuration/GAMBIO_HUB_MECO_MEDIA_SHOP_ID',
  'gm_configuration/GAMBIO_STORE_TOKEN')
  OR \`key\` LIKE 'gm\_configuration/GAMBIO\_HUB\_REMOTE\_CONFIG\_%'
  OR (\`key\` LIKE '%HUB%' AND \`key\` REGEXP 'KEY|TOKEN|SECRET|SHOP_ID|CLIENT_ID|PASSWORD'))
  AND \`value\` <> ''"
HUB_KEYS=$(cfg "SELECT \`key\` FROM gx_configurations WHERE $HUB_WHERE" | sed 's#^.*/##' | paste -sd ' ' -)
cfg "UPDATE gx_configurations SET \`value\`='' WHERE $HUB_WHERE"
cfg "UPDATE gx_configurations SET \`value\`='False' WHERE \`key\`='configuration/MODULE_PAYMENT_GAMBIO_HUB_STATUS'"
info "Shop-Key, Gambio Hub und Gambio Store getrennt. Geleert: ${HUB_KEYS:-(war schon leer)}"

# Google Services (Merchant Center / Google Shopping, Google Ads, Analytics): Die Verbindung
# ist ein OAuth-Token in google_configurations, Ads-Kundennummern in google_adwords_client_customers.
# Nur LOKAL leeren – im Testshop NICHT "Verbindung trennen" klicken: das widerruft das Token
# bei Google, und das gilt auch für den Live-Shop.
if [[ -n $(cfg "SHOW TABLES LIKE 'google_configurations'") ]]; then
  G_CONN=$(cfg "SELECT COUNT(*) FROM google_configurations WHERE scope='auth' AND \`option\`='refresh-token' AND \`value\` NOT IN ('','{\"value\": \"\"}','{\"value\":\"\"}')")
  cfg "UPDATE google_configurations SET \`value\`='{\"value\": \"\"}'
         WHERE scope='auth' OR (scope='adwords' AND \`option\` IN ('conversion-id','conversion-name','conversion-action-id'))
            OR (scope='analytics' AND \`option\`='ua-tracking-code');
       UPDATE google_configurations SET \`value\`='{\"value\": false}'
         WHERE (scope='general' AND \`option\`='connection-status') OR (scope='adwords' AND \`option\`='conversion-tracking-enabled')
            OR (scope='analytics' AND \`option\`='enabled');"
  [[ -n $(cfg "SHOW TABLES LIKE 'google_adwords_client_customers'") ]] && cfg "TRUNCATE TABLE google_adwords_client_customers"
  if [[ $G_CONN != 0 ]]; then info "Google Merchant Center / Google Ads / Analytics getrennt (nur im Testshop)."
  else info "Google Services: war nicht verbunden, Tracking/Conversion trotzdem aus."; fi
fi

# E-Mails: automatische Mails aus + optional ALLE blockieren (Transport sendmail -> /bin/true:
# Gambio meldet "gesendet", es verlässt aber keine Mail den Server).
cfg "UPDATE gx_configurations SET \`value\`='false' WHERE \`key\`='configuration/SEND_EMAILS'"
if (( MAIL_BLOCK )); then
  cfg "UPDATE gx_configurations SET \`value\`='sendmail' WHERE \`key\`='configuration/EMAIL_TRANSPORT';
       UPDATE gx_configurations SET \`value\`='/bin/true' WHERE \`key\`='configuration/SENDMAIL_PATH';"
  info "E-Mails: alle blockiert (auch manuelle)."
else
  info "E-Mails: automatische Mails aus (manuelle gehen weiterhin raus!)."
fi

# Sitzungen/Besucher des Live-Shops nicht übernehmen
cfg "TRUNCATE TABLE sessions" 2>/dev/null || true
cfg "TRUNCATE TABLE whos_online" 2>/dev/null || true

# Zahlungsarten: jedes Modul prüft configuration/MODULE_PAYMENT_<CODE>_STATUS
ACTIVE_PAY=$(cfg "SELECT REPLACE(REPLACE(\`key\`,'configuration/MODULE_PAYMENT_',''),'_STATUS','') FROM gx_configurations
  WHERE \`key\` LIKE 'configuration/MODULE\_PAYMENT\_%\_STATUS' AND LOWER(\`value\`) IN ('true','1')" | paste -sd ' ' -)
cfg "UPDATE gx_configurations SET \`value\`='False' WHERE \`key\` LIKE 'configuration/MODULE\_PAYMENT\_%\_STATUS' AND LOWER(\`value\`) IN ('true','1')"
info "Zahlungsarten deaktiviert: ${ACTIVE_PAY:-(keine aktiv)}"

# GX-Toolbox-Zusatzfunktion: Hinweis „Dein PayPal-Modul ist veraltet“ im Testshop ausblenden (Modul bleibt installiert)
if [[ -d $TEST_DIR/GXModules/KeinFabi/GXToolbox ]]; then
  cfg "DELETE FROM gx_configurations WHERE \`key\`='modules/KeinFabiGXToolbox/hidePaypal3Notice'"
  cfg "INSERT INTO gx_configurations (\`key\`,\`value\`) VALUES ('modules/KeinFabiGXToolbox/hidePaypal3Notice','1')"
fi

# Zeitgesteuerte Aufgaben: cronjobs/<Name>/active (ohne Eintrag gilt false)
ACTIVE_CRONS=$(cfg "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX(\`key\`,'/',2),'/',-1) FROM gx_configurations
  WHERE \`key\` LIKE 'cronjobs/%/active' AND LOWER(\`value\`) IN ('true','1')" | paste -sd ' ' -)
cfg "UPDATE gx_configurations SET \`value\`='false' WHERE \`key\` LIKE 'cronjobs/%/active' AND LOWER(\`value\`) IN ('true','1')"
info "Zeitgesteuerte Aufgaben deaktiviert: ${ACTIVE_CRONS:-(keine aktiv)}"

if (( SET_OFFLINE )); then
  cfg "UPDATE gx_configurations SET \`value\`='checked' WHERE \`key\`='gm_configuration/GM_SHOP_OFFLINE'"
  info "Testshop steht auf offline."
elif (( LIVE_OFFLINE )); then   # Kopie stammt aus der Offline-Phase -> Zustand des Live-Shops übernehmen
  cfg "UPDATE gx_configurations SET \`value\`=$(sql_str "$LIVE_OFF_ORIG") WHERE \`key\`='gm_configuration/GM_SHOP_OFFLINE'"
fi

# ---------- G. configure-Dateien anpassen -----------------------------------
CONFIGS=(includes/configure.php includes/configure.org.php admin/includes/configure.php admin/includes/configure.org.php)
export NH=$T_HOST NU=$T_USER NP=$T_PASS NN=$T_NAME MODE TEST_SUB
export OLD_HOST=$LIVE_HOST NEW_HOST=$TEST_HOST OLD_BARE=$LIVE_BARE NEW_BARE=$TEST_BARE
export OLD_PATH=$LIVE_DIR OLD_REAL=$LIVE_REAL NEW_PATH=$TEST_REAL

for c in "${CONFIGS[@]}"; do
  f=$TEST_DIR/$c
  [[ -f $f ]] || { warn "$c nicht vorhanden – übersprungen."; continue; }
  chmod 644 "$f"
  perl -0777 -i -pe '
    sub pq { my $v = shift; $v =~ s/\\/\\\\/g; $v =~ s/\x27/\\\x27/g; "\x27$v\x27" }
    my $S = qr{\s*,(?:[ \t]*//[^\n]*)?\s*};   # Komma, optional mit // Kommentar (GX v26)
    # DB-Zugang: define_database(host, user, pass, name, ...)
    my $n = s/^(\s*define_database\(\s*)(["\x27]).*?\2($S)(["\x27]).*?\4($S)(["\x27]).*?\6($S)(["\x27]).*?\8/$1.pq($ENV{NH}).$3.pq($ENV{NU}).$5.pq($ENV{NP}).$7.pq($ENV{NN})/mse;
    # ältere Versionen bzw. auskommentierte Zeilen: define("DB_...") / //define("DB_...")
    for my $p (["DB_SERVER","NH"],["DB_SERVER_USERNAME","NU"],["DB_SERVER_PASSWORD","NP"],["DB_DATABASE","NN"]) {
      my ($k, $e) = @$p;
      $n += s/^(\s*(?:\/\/\s*)?define\(\s*["\x27]$k["\x27]\s*,\s*)(["\x27]).*?\2/$1.pq($ENV{$e})/mge;
    }
    warn "WARNUNG: kein DB-Zugang in $ARGV gefunden/ersetzt!\n" unless $n;
    if ($ENV{MODE} eq "1") {
      # Variante 1: andere Domain, anderes Verzeichnis (= Document Root).
      # EIN Durchgang mit Wortgrenzen: die Test-Domain enthält oft die Live-Domain
      # (test.shop.de enthält shop.de) und darf nicht ein zweites Mal ersetzt werden.
      my ($oh, $ob, $nh, $nb) = map { lc } @ENV{qw(OLD_HOST OLD_BARE NEW_HOST NEW_BARE)};
      s{(?<![\w.-])((?:[\w-]+\.)*\Q$ob\E)(?![\w-])}{
        my $t = lc $1;
          $t eq $oh         ? $nh
        : $t eq $ob         ? $nb
        : $t eq "www.$ob"   ? "www.$nb"
        : $1               # andere Subdomains (z.B. cdn.) unverändert
      }gie;
      my %seen; my @p = sort { length $b <=> length $a } grep { length > 1 && !$seen{$_}++ } @ENV{qw(OLD_REAL OLD_PATH)};
      if (@p) { my $alt = join "|", map { quotemeta } @p; s{(?<![\w.-])(?:$alt)(?=[/\x27"\s;]|$)}{$ENV{NEW_PATH}}gm; }
    } else {
      # Variante 2: gleiche Domain + gleicher Document Root. Gambio 4/5/v26 berechnet
      # Shop-Pfad und Web-Pfad selbst; nur fest eingetragene Pfade älterer Versionen anpassen.
      my $sub = $ENV{TEST_SUB};
      for my $old ($ENV{OLD_REAL}, $ENV{OLD_PATH}) {
        next unless length $old > 1;
        s{^(\s*define\(\s*["\x27]DIR_FS_(?:CATALOG|ADMIN|DOCUMENT_ROOT|INC|DOWNLOAD\w*|UPLOAD\w*)["\x27]\s*,\s*["\x27])\Q$old\E/(?!\Q$sub\E/)}{$1$ENV{NEW_PATH}/}mg;
      }
      s{^(\s*define\(\s*["\x27]DIR_WS_(?:CATALOG|ADMIN)["\x27]\s*,\s*["\x27])/(?!\Q$sub\E/)}{$1/$sub/}mg;
    }
  ' "$f"
  # exakt die Live-Domain (nicht als Teil der Test-Domain), auskommentierte Zeilen ignorieren
  if [[ $MODE == 1 ]] && perl -ne 'BEGIN { $r = 1 }
       $r = 0 if !/^\s*\/\// && /(?<![\w.-])(?:www\.)?\Q$ENV{OLD_BARE}\E(?![\w-])/i; END { $? = $r }' "$f"; then
    warn "$c enthält noch die Live-Domain '$LIVE_BARE' – bitte prüfen."
  fi
  chmod 444 "$f"
done
info "configure-Dateien angepasst (DB-Zugang$( [[ $MODE == 1 ]] && echo ', Domain, Pfade'))."

# ---------- H. .htaccess ----------------------------------------------------
HT=$TEST_DIR/.htaccess
if [[ -f $HT ]]; then
  # Weiterleitungen zum Live-Shop entschärfen: Domain auch in Regex-Schreibweise
  # (shop\.de) finden; ein Block aus RewriteCond-Zeilen + RewriteRule wird komplett
  # auskommentiert, sonst greift eine übrige RewriteCond in die nächste Regel.
  n=$(perl -e '
    my $d = join("\\\\?\\.", map { quotemeta } split(/\./, $ENV{OLD_BARE}));
    my $re = qr/$d/i;
    my @l = <STDIN>; my @out; my @blk; my $n = 0;
    my $flush = sub {
      my $hit = grep { $_ =~ $re } @blk;
      for (@blk) { if ($hit) { $_ = "# [testshop] $_"; $n++ } push @out, $_ }
      @blk = ();
    };
    for my $x (@l) {
      if ($x =~ /^\s*#/) { if (@blk) { push @blk, $x } else { push @out, $x } next }
      if ($x =~ /^\s*RewriteCond\b/i) { push @blk, $x; next }
      if ($x =~ /^\s*RewriteRule\b/i) { push @blk, $x; $flush->(); next }
      $flush->();
      if ($x =~ $re) { $x = "# [testshop] $x"; $n++ }
      push @out, $x;
    }
    $flush->();
    open my $fh, ">", $ARGV[0] or die; print $fh @out; close $fh; print $n;
  ' "$HT" < "$HT")
  (( n > 0 )) && info ".htaccess: $n Zeile(n) mit Weiterleitung auf '$LIVE_BARE' auskommentiert."
fi

# Verzeichnisschutz: vorhandenen übernehmen, sonst neu anlegen
shopt -s nullglob
for f in "$SAVE"/.ht*; do cp -a "$f" "$TEST_DIR/"; done
shopt -u nullglob
if (( NEW_AUTH )); then
  HTPASSWD_FILE=$TEST_REAL/.htpasswd
  if command -v openssl >/dev/null; then hash=$(openssl passwd -apr1 "$AUTH_PASS")
  elif command -v htpasswd >/dev/null; then hash=$(htpasswd -nb "$AUTH_USER" "$AUTH_PASS" | cut -d: -f2-)
  else die "Weder openssl noch htpasswd vorhanden – Verzeichnisschutz nicht möglich."; fi
  printf '%s:%s\n' "$AUTH_USER" "$hash" > "$HTPASSWD_FILE"; chmod 644 "$HTPASSWD_FILE"
  AUTH_BLOCK=$(printf 'AuthType Basic\nAuthName "Testshop"\nAuthUserFile %s\nRequire valid-user' "$HTPASSWD_FILE")
fi
{ echo "# --- Testshop: nicht indexieren ---"
  echo "<IfModule mod_headers.c>"
  echo "  Header set X-Robots-Tag \"noindex, nofollow\""
  echo "</IfModule>"
  if [[ -n $AUTH_BLOCK ]]; then
    echo "# --- Verzeichnisschutz Testshop ---"
    echo "$AUTH_BLOCK"
    echo "<IfModule mod_authz_core.c>"
    echo "  <Files \".ht*\">"
    echo "    Require all denied"
    echo "  </Files>"
    echo "</IfModule>"
  fi
  echo "# --- Ende Testshop ---"
  echo
  [[ -f $HT ]] && cat "$HT"
} > "$HT.new" && mv "$HT.new" "$HT"
if [[ -n $AUTH_BLOCK ]]; then info "Verzeichnisschutz aktiv$( (( NEW_AUTH )) && echo " (neu: Benutzer '$AUTH_USER')")."
else warn "Kein Verzeichnisschutz – bitte im Hoster-Kundenmenü einrichten!"; fi

# ---------- I. robots.txt ---------------------------------------------------
printf 'User-agent: *\nDisallow: /\n' > "$TEST_DIR/robots.txt"
info "robots.txt im Testshop: alles gesperrt, zusätzlich X-Robots-Tag: noindex."
if (( LIVE_ROBOTS_LINE )); then
  LR=$LIVE_REAL/robots.txt
  if [[ -f $LR ]] && grep -qE "^Disallow:[[:space:]]*/$TEST_SUB/?[[:space:]]*$" "$LR"; then
    info "Live-robots.txt enthält 'Disallow: /$TEST_SUB/' bereits."
  elif [[ -f $LR ]] && grep -qiE '^User-agent:[[:space:]]*\*' "$LR"; then
    perl -i -pe 'if (!$d && /^User-agent:\s*\*\s*$/i) { $_ .= "Disallow: /$ENV{TEST_SUB}/\n"; $d = 1 }' "$LR"
    info "Live-robots.txt: 'Disallow: /$TEST_SUB/' ergänzt."
  else
    printf '\nUser-agent: *\nDisallow: /%s/\n' "$TEST_SUB" >> "$LR"
    info "Live-robots.txt: 'Disallow: /$TEST_SUB/' angehängt."
  fi
fi

# ---------- J. Cache leeren + Rechte ----------------------------------------
mkdir -p "$TEST_DIR"/cache/{cronjobs,sessions,smarty}
for d in "$TEST_DIR"/cache "$TEST_DIR"/cache/{cronjobs,sessions,smarty}; do
  [[ -f $d/index.html ]] || : > "$d/index.html"
done
find "$TEST_DIR/cache" -type f ! -name '.htaccess' ! -name 'index.html' -delete
find "$TEST_DIR/cache" -type d -exec chmod 777 {} +
# Als root ausgeführt: Alles dem Benutzer geben, unter dem PHP den Testshop ausführt – sonst kann
# Gambio Theme/CSS (public/theme), Cache, Bilder und Module nicht schreiben (style.css 404).
# Erkannt aus dem vhost (Test-Domain, sonst Live) -> php-fpm-Pool bzw. Apache-Benutzer.
if (( IS_ROOT )); then
  T_VH=""
  if [[ $MODE == 1 && -z $PANEL ]]; then
    if [[ $WEBSERVER == apache ]]; then T_VH=$(apache_vhost_file "$TEST_HOST" || true)
    elif [[ $WEBSERVER == nginx ]]; then T_VH=$(nginx_vhost_file "$TEST_HOST" || true); fi
  fi
  PHP_OWNER=""; [[ -z $PANEL ]] && PHP_OWNER=$(php_user "${T_VH:-$LIVE_VHOST_FILE}")
  T_OWN=$(stat -c %u "$TEST_REAL"); L_OWN=$(stat -c %u "$LIVE_REAL")
  if [[ -n $PHP_OWNER ]]; then
    chown -R "$PHP_OWNER" "$TEST_REAL"
    info "Besitzer: alles $PHP_OWNER (Benutzer, unter dem PHP den Shop ausführt)."
  elif [[ $MODE == 1 && $T_OWN != 0 && $T_OWN != "$L_OWN" ]]; then
    chown -R --reference="$TEST_REAL" "$TEST_REAL"
    info "Besitzer: alles $(stat -c %U:%G "$TEST_REAL") (Benutzer der Test-Domain)."
  else
    fix_owner "$TEST_REAL" "$LIVE_REAL"
    warn "PHP-Benutzer nicht sicher erkannt – Besitzer wie im Live-Shop übernommen."
  fi
  # Kontrolle: kann PHP in die Ordner schreiben, die Gambio braucht?
  W_USER=${PHP_OWNER%%:*}; [[ -z $W_USER ]] && W_USER=$(stat -c %U "$TEST_REAL/cache")
  if [[ $W_USER != root ]] && command -v runuser >/dev/null; then
    NOT_W=()
    for d in cache public/theme public/tmp images media export logfiles GXModules themes templates_c; do
      [[ -d $TEST_REAL/$d ]] || continue
      runuser -u "$W_USER" -- test -w "$TEST_REAL/$d" || NOT_W+=("$d")
    done
    if (( ${#NOT_W[@]} )); then
      warn "PHP ($W_USER) kann NICHT schreiben in: ${NOT_W[*]}"
      warn "Reparieren:  chown -R <PHP-Benutzer>:<Gruppe> $TEST_REAL"
    else
      info "Schreibrechte für PHP ($W_USER) geprüft: OK."
    fi
  fi
fi
info "Cache geleert, Rechte gesetzt."

# ---------- K. Webserver einrichten (Variante 1, neue Domain) ---------------
if (( SETUP_VHOST )); then
  export LIVE_HOST TEST_HOST TEST_REAL LIVE_REAL LIVE_DIR HTPASSWD_FILE="${HTPASSWD_FILE-}"
  if [[ $WEBSERVER == apache ]]; then
    if [[ -d /etc/apache2/sites-available ]]; then VH=/etc/apache2/sites-available/$TEST_HOST.conf
    else VH=/etc/httpd/conf.d/$TEST_HOST.conf; fi
    [[ -e $VH ]] && die "$VH existiert bereits – bitte prüfen."
    # vhost-Block des Live-Shops kopieren (Port 80 bevorzugt), SSL- und Redirect-Zeilen raus
    perl -e '
      local $/; my $c = <STDIN>; my $lh = $ENV{LIVE_HOST};
      my @b = $c =~ m{(<VirtualHost\b[^>]*>.*?</VirtualHost>)}gsi;
      my @mine = grep { /^\s*Server(?:Name|Alias)\b[^\n]*\b\Q$lh\E\b/mi } @b;
      my ($b) = (grep({ /<VirtualHost[^>]*:80\b/i && /^\s*DocumentRoot/mi } @mine), grep({ /^\s*DocumentRoot/mi } @mine));
      die "kein passender VirtualHost gefunden\n" unless $b;
      $b =~ s/(<VirtualHost[^>]*:)443\b/${1}80/gi;
      my @out;
      for (split /\n/, $b) {
        next if /^\s*(SSL\w+|Include\s+\S*letsencrypt\S*|ServerAlias|Redirect\w*\s)/i;
        next if /^\s*Rewrite(Cond|Rule)\b/i && /(https|\Q$lh\E|SERVER_NAME|HTTP_HOST)/i;
        s/^(\s*ServerName\s+)\S+/$1$ENV{TEST_HOST}/i;
        s/\Q$ENV{LIVE_REAL}\E/$ENV{TEST_REAL}/g; s/\Q$ENV{LIVE_DIR}\E/$ENV{TEST_REAL}/g;
        if (/^\s*(ErrorLog|CustomLog)\b/i) {   # eigene Logdateien für den Testshop
          if (/\Q$lh\E/) { s/\Q$lh\E/$ENV{TEST_HOST}/g } else { s{^(\s*\w+\s+"?(?:\S*/)?)([^/\s"]+)}{$1$ENV{TEST_HOST}-$2} }
        }
        push @out, $_;
      }
      print "# Testshop – erzeugt von gambio-testshop-clone.sh aus dem vhost von $lh\n", join("\n", @out), "\n";
    ' < "$LIVE_VHOST_FILE" > "$TMPDIR_SCRIPT/vhost" || die "Konnte den vhost des Live-Shops nicht übernehmen ($LIVE_VHOST_FILE)."
    cp "$TMPDIR_SCRIPT/vhost" "$VH"
    command -v a2ensite >/dev/null && a2ensite -q "$TEST_HOST" >/dev/null
    if "$APACHECTL" configtest >/dev/null 2>&1; then
      systemctl reload apache2 2>/dev/null || systemctl reload httpd 2>/dev/null || "$APACHECTL" graceful
      info "Apache: $TEST_HOST eingerichtet ($VH)."
    else
      command -v a2dissite >/dev/null && a2dissite -q "$TEST_HOST" >/dev/null || true
      mv "$VH" "$VH.fehlerhaft"
      warn "Apache-Konfiguration fehlerhaft – NICHT aktiviert. Entwurf: $VH.fehlerhaft"
      SETUP_SSL=0
    fi
  else
    if [[ -d /etc/nginx/sites-available ]]; then VH=/etc/nginx/sites-available/$TEST_HOST
    else VH=/etc/nginx/conf.d/$TEST_HOST.conf; fi
    [[ -e $VH ]] && die "$VH existiert bereits – bitte prüfen."
    perl -e '
      local $/; my $c = <STDIN>; my $lh = $ENV{LIVE_HOST};
      my @b; while ($c =~ /(server\s*\{)/g) {               # server-Blöcke per Klammerzählung
        my $s = $-[1]; my $i = pos($c); my $d = 1;
        while ($d && $i < length $c) { my $ch = substr($c,$i++,1); $d++ if $ch eq "{"; $d-- if $ch eq "}"; }
        push @b, substr($c, $s, $i - $s); pos($c) = $i;
      }
      my @mine = grep { /server_name[^;]*\b\Q$lh\E\b/ } @b;
      my ($b) = (grep({ /listen\s+(\[::\]:)?80\b/ && /^\s*root\s/m } @mine), grep({ /^\s*root\s/m } @mine));
      die "kein passender server-Block gefunden\n" unless $b;
      my @out;
      for (split /\n/, $b) {
        next if /^\s*(ssl_\w+|include\s+\S*letsencrypt\S*|http2\s+on|add_header\s+Strict-Transport)/i;
        next if /^\s*return\s+30[12]\b/ && /(https|\Q$lh\E|\$host|\$server_name)/;
        s/^(\s*listen\s+(?:\[::\]:)?)443\b[^;]*/${1}80/;
        s/^(\s*server_name\s+)[^;]+/$1$ENV{TEST_HOST}/;
        s/\Q$ENV{LIVE_REAL}\E/$ENV{TEST_REAL}/g; s/\Q$ENV{LIVE_DIR}\E/$ENV{TEST_REAL}/g;
        if (/^\s*(access_log|error_log)\b/ && !/\b(off|syslog:)/) {
          if (/\Q$lh\E/) { s/\Q$lh\E/$ENV{TEST_HOST}/g } else { s{^(\s*\w+\s+(?:\S*/)?)([^/\s;]+)}{$1$ENV{TEST_HOST}-$2} }
        }
        push @out, $_;
      }
      my $x = join("\n", @out);
      my $add = "\n    add_header X-Robots-Tag \"noindex, nofollow\" always;\n    location ~ /\\.ht { deny all; }\n";
      $add .= "    auth_basic \"Testshop\";\n    auth_basic_user_file $ENV{HTPASSWD_FILE};\n" if $ENV{HTPASSWD_FILE};
      $x =~ s/(server\s*\{)/$1$add/;
      print "# Testshop – erzeugt von gambio-testshop-clone.sh aus dem server-Block von $lh\n$x\n";
    ' < "$LIVE_VHOST_FILE" > "$TMPDIR_SCRIPT/vhost" || die "Konnte den server-Block des Live-Shops nicht übernehmen ($LIVE_VHOST_FILE)."
    cp "$TMPDIR_SCRIPT/vhost" "$VH"
    [[ -d /etc/nginx/sites-enabled && $VH == /etc/nginx/sites-available/* ]] && ln -s "$VH" "/etc/nginx/sites-enabled/$TEST_HOST"
    if "$NGINX" -t >/dev/null 2>&1; then
      systemctl reload nginx 2>/dev/null || "$NGINX" -s reload
      info "nginx: $TEST_HOST eingerichtet ($VH)."
      [[ -z ${HTPASSWD_FILE-} ]] && (( HAS_AUTH )) && warn "nginx liest keine .htaccess: Verzeichnisschutz bitte im server-Block eintragen."
    else
      rm -f "/etc/nginx/sites-enabled/$TEST_HOST"; mv "$VH" "$VH.fehlerhaft"
      warn "nginx-Konfiguration fehlerhaft – NICHT aktiviert. Entwurf: $VH.fehlerhaft"
      SETUP_SSL=0
    fi
  fi
  if (( SETUP_SSL )); then
    info "Hole SSL-Zertifikat mit certbot (die Domain muss schon auf diesen Server zeigen) ..."
    if certbot "--$( [[ $WEBSERVER == apache ]] && echo apache || echo nginx )" -d "$TEST_HOST"; then
      info "SSL-Zertifikat für $TEST_HOST eingerichtet."
    else
      warn "certbot fehlgeschlagen – später erneut: certbot --$WEBSERVER -d $TEST_HOST"
    fi
  fi
fi

# ---------- L. Schnelltest ---------------------------------------------------
if command -v curl >/dev/null; then
  read -r code loc < <(curl -s -o /dev/null -w '%{http_code} %{redirect_url}\n' --max-time 20 -k \
    --resolve "$TEST_HOST:80:127.0.0.1" --resolve "$TEST_HOST:443:127.0.0.1" \
    "$TEST_SCHEME://$TEST_HOST$TEST_URL_PATH/" || true)
  case $code in
    30[1278])
      if [[ ${loc,,} =~ ^https?://(www\.)?${LIVE_BARE,,}(/|:|$) && $MODE == 1 ]]; then
        warn "Schnelltest: Testshop leitet auf den LIVE-Shop um ($loc)! .htaccess / configure-Dateien prüfen."
      else
        info "Schnelltest: Weiterleitung (HTTP $code) nach $loc – bitte im Browser prüfen."
      fi ;;
    401) info "Schnelltest: Testshop antwortet, Verzeichnisschutz aktiv (HTTP 401)." ;;
    503) info "Schnelltest: Testshop antwortet, ist offline (HTTP 503)." ;;
    200) info "Schnelltest: Testshop antwortet (HTTP 200)." ;;
    000|"") warn "Schnelltest: keine Antwort von $TEST_SCHEME://$TEST_HOST$TEST_URL_PATH/ (Domain/Webserver/SSL prüfen)." ;;
    *) warn "Schnelltest: HTTP $code von $TEST_SCHEME://$TEST_HOST$TEST_URL_PATH/ – bitte im Browser prüfen." ;;
  esac
fi

# ---------- Fertig + Checkliste ---------------------------------------------
rm -rf "$STATE"   # Lauf vollständig -> Merkzettel nicht mehr nötig
TEST_URL="$TEST_SCHEME://$TEST_HOST$TEST_URL_PATH"
cat <<EOF

${C_G}${C_B}Fertig – Testshop: $TEST_URL${C_0}
EOF
(( NEW_AUTH )) && echo "  Verzeichnisschutz:  Benutzer '$AUTH_USER'  Passwort '$AUTH_PASS'  (bitte notieren)"
(( ${GENERATED_DB_PASS:-0} )) && echo "  Test-DB:            $T_NAME / $T_USER (Passwort steht in $TEST_REAL/includes/configure.php)"
if (( MAIL_BLOCK )); then
  MAIL_NOTE="  [ ] E-Mail Optionen: Transport \"sendmail\", Pfad \"/bin/true\" – NICHT ändern,
      sonst gehen wieder Mails an echte Kunden raus!"
else
  MAIL_NOTE="  [ ] E-Mail Optionen: \"Senden von E-Mails\" aus (prüfen)
      Achtung: manuelle Mails (Status ändern + \"Kunde benachrichtigen\") gehen trotzdem raus!"
fi
cat <<EOF

${C_B}Jetzt im TEST-Admin ($TEST_URL/login_admin.php, Login wie im Live-Shop):${C_0}
  [ ] Toolbox > Cache: alle Einträge von unten nach oben "Ausführen" – baut u.a. Theme/CSS neu
      (vorher fehlt oft style.css = Shop ohne Design; danach Shop mit Strg+F5 neu laden)
      (weiße Seite? -> cache/ leeren und neu laden; Login klappt nicht? -> Cookies löschen)
  [ ] Shop Key (Einstellungen > Mein Shop > System) ist LEER – nie den Live-Key eintragen
  [ ] Footer zeigt "HUB nicht verbunden" – NICHT verbinden, NICHT im Live-Shop trennen!
  [ ] Google Services im Testshop NICHT verbinden und NICHT "trennen" (widerruft den Zugang des Live-Shops)!
$MAIL_NOTE
  [ ] Zahlungsarten, Zeitgesteuerte Aufgaben, Offline-Modus: vom Skript erledigt (kontrollieren)
  [ ] Schnittstellen mit eigenen Zugangsdaten (Afterbuy, magnalister, JTL-Wawi, Trusted Shops,
      IT-Recht Kanzlei, Händlerbund, Preisportale) im Testshop deaktivieren –
      beim externen Dienst NICHTS abmelden!
  [ ] Optional: Gambio-Kundenportal > Shops > "Shop in Testumgebung" eintragen

${C_B}Updates / eigene Module testen:${C_0}
  Paket (Service Pack / Update-Paket) entpacken, Inhalt von Shopsystem/Dateien per FTP
  ins TEST-Verzeichnis ($TEST_REAL) kopieren, dann $TEST_URL/gambio_updater aufrufen.
  Vorher Release Notes (PHP-Version!) prüfen. Testshop wieder auf Live-Stand bringen:
  dieses Skript erneut ausführen.

${C_B}Testshop nicht mehr gebraucht?${C_0} Verzeichnis, Test-DB + Benutzer, Domain/Subdomain,
  Verzeichnisschutz und Kundenportal-Eintrag löschen (enthält echte Kundendaten!).

Protokoll: $LOG
EOF

exit 0
}
