#!/usr/bin/env bash
# =============================================================================
#  install-playsms-ubuntu22.sh
# -----------------------------------------------------------------------------
#  Automatska instalacija playSMS-a (omaxdevelop/playsms fork) na Ubuntu 22.04.
#
#  Pokrece se kao root:
#      sudo bash install-playsms-ubuntu22.sh
#
#  Opcionalne env varijable:
#      PLAYSMS_REPO       Git URL (default: https://github.com/omaxdevelop/playsms.git)
#      PLAYSMS_BRANCH     Grana (default: main)
#      PLAYSMS_DBPASS     Lozinka za MySQL korisnika playsms (default: auto-generisana)
#      PLAYSMS_DOMAIN     FQDN za Apache vhost (default: _) - ako je postavljen, mozes
#                         kasnije rucno pokrenuti certbot za HTTPS
#      PLAYSMS_AUTO=1     Bez interaktivne potvrde
#
#  Sta radi:
#    1. Provjerava da je Ubuntu 22.04 i da je pokrenuto kao root
#    2. apt update + instalira Apache2, MariaDB, PHP 8.1 i ekstenzije, Composer, git
#    3. Klonira omaxdevelop/playsms u /opt/playsms-src
#    4. Pokrece composer install
#    5. Kopira web/* u /var/www/playsms
#    6. Kreira MariaDB bazu i korisnika
#    7. Importuje db/playsms.sql
#    8. Generise config.php iz config-dist.php
#    9. Instalira playsmsd kao systemd servis + cron watchdog
#   10. Konfigurise logrotate
#   11. Otvara port 80/443 ako je UFW aktivan
#   12. Snima sve credentijale u /root/playsms-credentials.txt
# =============================================================================

set -euo pipefail

# ---------------------------------------------------------------------------
# Boje za izlaz
# ---------------------------------------------------------------------------
C_RESET="\033[0m"
C_BOLD="\033[1m"
C_GREEN="\033[32m"
C_YELLOW="\033[33m"
C_RED="\033[31m"
C_CYAN="\033[36m"

log()  { printf "${C_CYAN}[*]${C_RESET} %s\n" "$*"; }
ok()   { printf "${C_GREEN}[OK]${C_RESET} %s\n" "$*"; }
warn() { printf "${C_YELLOW}[!]${C_RESET} %s\n" "$*" >&2; }
err()  { printf "${C_RED}[ERROR]${C_RESET} %s\n" "$*" >&2; }
die()  { err "$*"; exit 1; }
step() { printf "\n${C_BOLD}${C_CYAN}==> %s${C_RESET}\n" "$*"; }

# ---------------------------------------------------------------------------
# Konfiguracija
# ---------------------------------------------------------------------------
GIT_REPO="${PLAYSMS_REPO:-https://github.com/omaxdevelop/playsms.git}"
GIT_BRANCH="${PLAYSMS_BRANCH:-main}"
SRC_DIR="/opt/playsms-src"

WEBROOT="/var/www/playsms"
LIBPATH="/var/lib/playsms"
LOGPATH="/var/log/playsms"
BINPATH="/usr/local/playsms/bin"
CONFPATH="/etc/playsms"
WEBUSER="www-data"
WEBGROUP="www-data"

DBHOST="127.0.0.1"
DBPORT="3306"
DBNAME="playsms"
DBUSER="playsms"
DBPASS="${PLAYSMS_DBPASS:-}"

DOMAIN="${PLAYSMS_DOMAIN:-_}"
CREDENTIALS_FILE="/root/playsms-credentials.txt"
AUTO="${PLAYSMS_AUTO:-0}"

# ---------------------------------------------------------------------------
# Helper funkcije
# ---------------------------------------------------------------------------
require_root() {
    if [[ "$(id -u)" -ne 0 ]]; then
        die "Skripta mora biti pokrenuta kao root. Pokreni sa: sudo bash $0"
    fi
}

generate_password() {
    # 24 alfanumericka karaktera - nema specijalnih znakova zbog conf fajlova
    tr -dc 'A-Za-z0-9' < /dev/urandom | head -c 24
}

detect_primary_ip() {
    local ip
    ip=$(ip -4 route get 1.1.1.1 2>/dev/null | awk '/src/ {for (i=1;i<=NF;i++) if ($i=="src") print $(i+1)}' | head -n1 || true)
    [[ -z "$ip" ]] && ip=$(hostname -I 2>/dev/null | awk '{print $1}' || true)
    [[ -z "$ip" ]] && ip="<server-ip>"
    echo "$ip"
}

verify_source() {
    local missing=0
    local files=(
        "$SRC_DIR/web/index.php"
        "$SRC_DIR/web/config-dist.php"
        "$SRC_DIR/db/playsms.sql"
        "$SRC_DIR/daemon/linux/bin/playsmsd.php"
        "$SRC_DIR/composer.json"
    )
    for f in "${files[@]}"; do
        if [[ ! -e "$f" ]]; then
            err "Nedostaje fajl u source stablu: $f"
            missing=1
        fi
    done
    [[ $missing -ne 0 ]] && die "Source stablo na '$SRC_DIR' je nepotpuno."
    return 0
}

# ---------------------------------------------------------------------------
# Pocetne provjere
# ---------------------------------------------------------------------------
require_root

# Ucitaj OS info
OS_ID=""; OS_VER=""
if [[ -r /etc/os-release ]]; then
    # shellcheck disable=SC1091
    . /etc/os-release
    OS_ID="${ID:-}"
    OS_VER="${VERSION_ID:-}"
fi

if [[ "$OS_ID" != "ubuntu" || "$OS_VER" != "22.04" ]]; then
    warn "Detektovan OS: ${OS_ID:-nepoznato} ${OS_VER:-?}. Skripta je pravljena za Ubuntu 22.04."
    warn "Moze raditi i na drugim Debian-baziranim distribucijama, ali nije garantovano."
    if [[ "$AUTO" != "1" ]]; then
        read -r -p "Nastaviti svejedno? [y/N] " confirm
        case "$confirm" in
            y|Y|yes|YES) ;;
            *) die "Prekinuto od strane korisnika." ;;
        esac
    fi
fi

[[ -z "$DBPASS" ]] && DBPASS="$(generate_password)"

# ---------------------------------------------------------------------------
# Banner i potvrda
# ---------------------------------------------------------------------------
clear || true
cat <<BANNER
${C_BOLD}playSMS - automatska instalacija na Ubuntu 22.04${C_RESET}
==============================================================

Bice instalirano i konfigurisano:

  - Apache2 (HTTP port 80)
  - MariaDB (database server)
  - PHP 8.1 + ekstenzije
  - Composer + playSMS PHP dependencije
  - playSMS web aplikacija na: ${WEBROOT}
  - playsmsd daemon na: ${BINPATH}/playsmsd
  - playsmsd konfiguracija: ${CONFPATH}/playsmsd.conf
  - systemd servis: playsmsd.service
  - cron watchdog: /etc/cron.d/playsmsd
  - log direktorijum: ${LOGPATH}
  - lib direktorijum: ${LIBPATH}

Source:
  Repo:   ${GIT_REPO}
  Grana:  ${GIT_BRANCH}
  Klon:   ${SRC_DIR}

Database:
  Host:   ${DBHOST}:${DBPORT}
  Ime:    ${DBNAME}
  User:   ${DBUSER}
  Pass:   (auto-generisano, snima se u ${CREDENTIALS_FILE})

Default playSMS login: admin / admin (OBAVEZNO promijeni nakon prve prijave!)

==============================================================
BANNER

if [[ "$AUTO" != "1" ]]; then
    read -r -p "Pokrenuti instalaciju? [y/N] " confirm
    case "$confirm" in
        y|Y|yes|YES) ;;
        *) die "Prekinuto od strane korisnika." ;;
    esac
fi

# ---------------------------------------------------------------------------
# 1. Sistemski paketi
# ---------------------------------------------------------------------------
step "1/12  Update apt i instalacija sistemskih paketa"

export DEBIAN_FRONTEND=noninteractive
apt-get update -y

apt-get install -y \
    apache2 \
    mariadb-server \
    mariadb-client \
    php \
    php-cli \
    php-common \
    php-mysql \
    php-curl \
    php-gd \
    php-mbstring \
    php-xml \
    php-zip \
    php-bcmath \
    php-intl \
    php-imap \
    libapache2-mod-php \
    composer \
    curl \
    wget \
    git \
    unzip \
    cron \
    ca-certificates \
    pwgen

ok "Sistemski paketi instalirani"

# ---------------------------------------------------------------------------
# 2. Klon ili update playSMS source koda
# ---------------------------------------------------------------------------
step "2/12  Skidanje playSMS source koda iz git repoa"

if [[ -d "$SRC_DIR/.git" ]]; then
    log "Postojeci klon na $SRC_DIR - update sa $GIT_REPO"
    git -C "$SRC_DIR" remote set-url origin "$GIT_REPO"
    git -C "$SRC_DIR" fetch --prune origin
    git -C "$SRC_DIR" checkout -B "$GIT_BRANCH" "origin/$GIT_BRANCH"
    git -C "$SRC_DIR" reset --hard "origin/$GIT_BRANCH"
elif [[ -d "$SRC_DIR" ]] && [[ -n "$(ls -A "$SRC_DIR" 2>/dev/null || true)" ]]; then
    die "Direktorijum '$SRC_DIR' postoji ali nije git klon. Obrisi ga ili promijeni PLAYSMS_SRC_DIR."
else
    log "Kloniranje $GIT_REPO u $SRC_DIR"
    mkdir -p "$(dirname "$SRC_DIR")"
    git clone --depth 1 --branch "$GIT_BRANCH" "$GIT_REPO" "$SRC_DIR"
fi

verify_source

GIT_COMMIT=$(git -C "$SRC_DIR" rev-parse --short HEAD 2>/dev/null || echo "unknown")
ok "Source je spreman na $SRC_DIR (commit: $GIT_COMMIT)"

# ---------------------------------------------------------------------------
# 3. Composer / PHP dependencije
# ---------------------------------------------------------------------------
step "3/12  Instalacija PHP dependencija preko Composer-a"

cd "$SRC_DIR"
export COMPOSER_ALLOW_SUPERUSER=1

if [[ -f "$SRC_DIR/composer.lock" ]]; then
    composer install --no-interaction --no-progress --prefer-dist
else
    composer update --no-interaction --no-progress --prefer-dist
fi

ok "Composer dependencije instalirane"

# ---------------------------------------------------------------------------
# 4. Apache - moduli i virtual host
# ---------------------------------------------------------------------------
step "4/12  Konfigurisanje Apache web servera"

a2enmod rewrite headers >/dev/null
a2dissite 000-default.conf >/dev/null 2>&1 || true

VHOST_FILE="/etc/apache2/sites-available/000-playsms.conf"

cat > "$VHOST_FILE" <<APACHECONF
# playSMS virtual host (auto-generisano od install-playsms-ubuntu22.sh)
<VirtualHost *:80>
    ServerName ${DOMAIN}
    ServerAdmin webmaster@localhost
    DocumentRoot ${WEBROOT}

    <Directory ${WEBROOT}>
        Options -Indexes +FollowSymLinks
        AllowOverride All
        Require all granted
    </Directory>

    ErrorLog \${APACHE_LOG_DIR}/playsms-error.log
    CustomLog \${APACHE_LOG_DIR}/playsms-access.log combined
</VirtualHost>
APACHECONF

a2ensite 000-playsms.conf >/dev/null

# Sakrij default Ubuntu landing stranicu
rm -f /var/www/html/index.html >/dev/null 2>&1 || true

ok "Apache vhost upisan u $VHOST_FILE"

# ---------------------------------------------------------------------------
# 5. MariaDB - servis, baza, korisnik
# ---------------------------------------------------------------------------
step "5/12  Konfigurisanje MariaDB i kreiranje baze"

systemctl enable --now mariadb >/dev/null 2>&1 || systemctl start mariadb

# Sacekaj da MariaDB prihvata konekcije
for i in 1 2 3 4 5 6 7 8 9 10; do
    if mysql -uroot -e "SELECT 1" >/dev/null 2>&1; then
        break
    fi
    sleep 1
done

if ! mysql -uroot -e "SELECT 1" >/dev/null 2>&1; then
    die "Ne mogu se povezati na MariaDB kao root. Prekidam."
fi

# (Re)kreiraj bazu i korisnika - drop ako vec postoji
mysql -uroot <<SQL
DROP DATABASE IF EXISTS \`${DBNAME}\`;
CREATE DATABASE \`${DBNAME}\` CHARACTER SET utf8 COLLATE utf8_general_ci;
CREATE USER IF NOT EXISTS '${DBUSER}'@'localhost' IDENTIFIED BY '${DBPASS}';
ALTER USER '${DBUSER}'@'localhost' IDENTIFIED BY '${DBPASS}';
GRANT ALL PRIVILEGES ON \`${DBNAME}\`.* TO '${DBUSER}'@'localhost';
FLUSH PRIVILEGES;
SQL

ok "Baza '${DBNAME}' i korisnik '${DBUSER}' su spremni"

# ---------------------------------------------------------------------------
# 6. Postavljanje playSMS web fajlova
# ---------------------------------------------------------------------------
step "6/12  Postavljanje playSMS web fajlova u $WEBROOT"

mkdir -p "$WEBROOT" "$LIBPATH" "$LOGPATH" "$BINPATH" "$CONFPATH"

# Kopiraj cijelo web stablo (vendor je vec ubacen kroz composer)
cp -rf "$SRC_DIR/web/." "$WEBROOT/"

# Generisi config.php iz config-dist.php
CONFIG_SRC="$WEBROOT/config-dist.php"
CONFIG_DST="$WEBROOT/config.php"
cp -f "$CONFIG_SRC" "$CONFIG_DST"

# Zamjena placeholdera - koristim # delimiter za jednostavne stringove,
# | delimiter za putanje
sed -i "s/#DBHOST#/${DBHOST}/g" "$CONFIG_DST"
sed -i "s/#DBPORT#/${DBPORT}/g" "$CONFIG_DST"
sed -i "s/#DBNAME#/${DBNAME}/g" "$CONFIG_DST"
sed -i "s/#DBUSER#/${DBUSER}/g" "$CONFIG_DST"
sed -i "s/#DBPASS#/${DBPASS}/g" "$CONFIG_DST"
sed -i "s|#PATHLOG#|${LOGPATH}|g" "$CONFIG_DST"

# Default je HTTP-only, prebaci ishttps na false da generisani URL-ovi
# ne forsiraju https://
sed -i "s/\$core_config\['ishttps'\] = true;/\$core_config['ishttps'] = false;/" "$CONFIG_DST"

# Permissions
chown -R "$WEBUSER:$WEBGROUP" "$WEBROOT" "$LIBPATH" "$LOGPATH"
find "$WEBROOT" -type d -exec chmod 755 {} \;
find "$WEBROOT" -type f -exec chmod 644 {} \;
chmod 640 "$CONFIG_DST"

ok "Web fajlovi instalirani i config.php generisan"

# ---------------------------------------------------------------------------
# 7. Import baze podataka
# ---------------------------------------------------------------------------
step "7/12  Import playSMS schema u bazu"

mysql -u"$DBUSER" -p"$DBPASS" -h"$DBHOST" -P"$DBPORT" "$DBNAME" < "$SRC_DIR/db/playsms.sql"

# Indexi - moze tihio failovati ako vec postoje
if [[ -f "$SRC_DIR/db/playsms-1.4.7-indexes.sql" ]]; then
    mysql -u"$DBUSER" -p"$DBPASS" -h"$DBHOST" -P"$DBPORT" "$DBNAME" \
        < "$SRC_DIR/db/playsms-1.4.7-indexes.sql" 2>/dev/null || true
fi

ok "Schema importovana u '${DBNAME}'"

# ---------------------------------------------------------------------------
# 8. playsmsd daemon - binar, config, systemd unit, cron watchdog
# ---------------------------------------------------------------------------
step "8/12  Instalacija playsmsd daemon-a"

install -m 0755 "$SRC_DIR/daemon/linux/bin/playsmsd.php" "$BINPATH/playsmsd"

cat > "$CONFPATH/playsmsd.conf" <<DAEMONCONF
PLAYSMS_PATH="${WEBROOT}"
PLAYSMS_LIB="${LIBPATH}"
PLAYSMS_BIN="${BINPATH}"
PLAYSMS_LOG="${LOGPATH}"
DAEMON_SLEEP="1"
ERROR_REPORTING="E_ALL ^ (E_NOTICE | E_WARNING)"
DAEMONCONF

chmod 644 "$CONFPATH/playsmsd.conf"

# systemd unit
cat > /etc/systemd/system/playsmsd.service <<UNIT
[Unit]
Description=playSMS daemon (playsmsd)
After=network-online.target mariadb.service apache2.service
Wants=network-online.target

[Service]
Type=oneshot
RemainAfterExit=yes
User=${WEBUSER}
Group=${WEBGROUP}
ExecStart=${BINPATH}/playsmsd ${CONFPATH}/playsmsd.conf start
ExecStop=${BINPATH}/playsmsd ${CONFPATH}/playsmsd.conf stop
ExecReload=${BINPATH}/playsmsd ${CONFPATH}/playsmsd.conf restart

[Install]
WantedBy=multi-user.target
UNIT

systemctl daemon-reload
systemctl enable playsmsd.service >/dev/null 2>&1 || true

# cron watchdog - 'playsmsd start' je no-op ako su procesi vec aktivni
cat > /etc/cron.d/playsmsd <<CRON
# Auto-restart playsmsd ako neki sub-procesi padnu.
# 'start' provjerava postojece PID-ove i pokrece samo ono sto fali.
* * * * * ${WEBUSER} ${BINPATH}/playsmsd ${CONFPATH}/playsmsd.conf start >/dev/null 2>&1
CRON

chmod 644 /etc/cron.d/playsmsd

ok "playsmsd instaliran (systemd + cron watchdog)"

# ---------------------------------------------------------------------------
# 9. Logrotate
# ---------------------------------------------------------------------------
step "9/12  Konfigurisanje logrotate-a za playSMS"

cat > /etc/logrotate.d/playsms <<LOGROTATE
${LOGPATH}/*.log {
    weekly
    rotate 8
    missingok
    notifempty
    compress
    delaycompress
    copytruncate
    su ${WEBUSER} ${WEBGROUP}
}
LOGROTATE

ok "Logrotate konfigurisan"

# ---------------------------------------------------------------------------
# 10. Firewall (samo ako je UFW aktivan)
# ---------------------------------------------------------------------------
step "10/12  Provjera UFW firewall-a"

if command -v ufw >/dev/null 2>&1 && ufw status 2>/dev/null | grep -q "Status: active"; then
    log "UFW je aktivan - otvaram HTTP, HTTPS i SSH"
    ufw allow OpenSSH >/dev/null 2>&1 || true
    ufw allow 80/tcp >/dev/null 2>&1 || true
    ufw allow 443/tcp >/dev/null 2>&1 || true
    ok "UFW pravila azurirana"
else
    log "UFW nije aktivan - preskacem firewall konfiguraciju"
fi

# ---------------------------------------------------------------------------
# 11. Pokretanje servisa
# ---------------------------------------------------------------------------
step "11/12  Pokretanje servisa"

systemctl restart apache2
systemctl restart mariadb

# Startuj daemon kroz systemd
systemctl start playsmsd.service || \
    sudo -u "$WEBUSER" "$BINPATH/playsmsd" "$CONFPATH/playsmsd.conf" start || true

sleep 2

ok "Servisi pokrenuti"

log "Status playsmsd-a:"
sudo -u "$WEBUSER" "$BINPATH/playsmsd" "$CONFPATH/playsmsd.conf" status || true

# ---------------------------------------------------------------------------
# 12. Snimanje credentijala i finalni izvjestaj
# ---------------------------------------------------------------------------
step "12/12  Snimanje credentijala i zavrsni izvjestaj"

PRIMARY_IP="$(detect_primary_ip)"
GIT_COMMIT_FULL="$(git -C "$SRC_DIR" rev-parse HEAD 2>/dev/null || echo "unknown")"

cat > "$CREDENTIALS_FILE" <<CREDS
playSMS - credentijali instalacije
==================================
Generisano: $(date -Is)

Web URL                : http://${PRIMARY_IP}/
Default admin username : admin
Default admin password : admin
(OBAVEZNO promijeni admin lozinku odmah nakon prve prijave!)

Database
--------
Host           : ${DBHOST}
Port           : ${DBPORT}
Ime baze       : ${DBNAME}
Korisnik       : ${DBUSER}
Lozinka        : ${DBPASS}

Source
------
Repo           : ${GIT_REPO}
Grana          : ${GIT_BRANCH}
Commit         : ${GIT_COMMIT_FULL}

Filesystem layout
-----------------
Source dir     : ${SRC_DIR}
Web root       : ${WEBROOT}
Lib dir        : ${LIBPATH}
Log dir        : ${LOGPATH}
Binary dir     : ${BINPATH}
Config dir     : ${CONFPATH}

Daemon kontrole
---------------
systemctl status playsmsd
systemctl restart playsmsd
${BINPATH}/playsmsd ${CONFPATH}/playsmsd.conf check
${BINPATH}/playsmsd ${CONFPATH}/playsmsd.conf status
${BINPATH}/playsmsd ${CONFPATH}/playsmsd.conf start
${BINPATH}/playsmsd ${CONFPATH}/playsmsd.conf stop

Logovi
------
tail -f ${LOGPATH}/playsms.log
tail -f /var/log/apache2/playsms-error.log
CREDS

chmod 600 "$CREDENTIALS_FILE"

cat <<DONE

${C_BOLD}${C_GREEN}==============================================================
playSMS instalacija uspjesno zavrsena!
==============================================================${C_RESET}

Otvori u browseru:

    ${C_BOLD}http://${PRIMARY_IP}/${C_RESET}

Default login:

    Username: ${C_BOLD}admin${C_RESET}
    Password: ${C_BOLD}admin${C_RESET}

${C_YELLOW}VAZNO:${C_RESET} Promijeni admin lozinku odmah nakon prve prijave
       (Preferences -> Change password).

Svi credentijali snimljeni u:

    ${CREDENTIALS_FILE}

Korisne komande:

    systemctl status apache2
    systemctl status mariadb
    systemctl status playsmsd
    tail -f ${LOGPATH}/playsms.log
    tail -f /var/log/apache2/playsms-error.log

Za HTTPS preko Let's Encrypt-a (preporuceno na produkciji):

    sudo apt install -y certbot python3-certbot-apache
    sudo certbot --apache -d tvoj-domen.com

DONE

exit 0