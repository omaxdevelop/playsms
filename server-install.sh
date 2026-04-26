#!/usr/bin/env bash
#
# server-install.sh
#
# One-shot installer for the omaxdevelop/playsms fork on Ubuntu 22.04 LTS.
#
# What it does:
#   - Installs Apache2, MariaDB, PHP 8.1 + extensions, Composer, git
#   - Clones (or updates) the omaxdevelop/playsms repo into a known location
#   - Deploys the web app to /var/www/playsms
#   - Creates the database and imports the schema
#   - Installs the playsmsd daemon as a systemd service + cron watchdog
#   - Opens HTTP/HTTPS in UFW (only if UFW is already active)
#
# Two ways to use it on a fresh Ubuntu 22.04 server:
#
# A) Upload the whole playSMS source folder (the one that contains web/,
#    db/, daemon/, composer.json and this script) to the server and run:
#
#        cd /path/to/playsms-source
#        sudo bash server-install.sh
#
#    The script auto-detects that it's sitting inside a valid playSMS
#    source tree and installs from those files directly - no GitHub
#    access is needed.
#
# B) Pull the source from a git repo automatically:
#
#        sudo PLAYSMS_REPO=https://github.com/omaxdevelop/playsms.git \
#             PLAYSMS_FORCE_CLONE=1 bash server-install.sh
#
#    The repo must contain the playSMS tree at its root (web/, db/,
#    daemon/, composer.json).
#
# Configuration via environment variables (all optional):
#
#     PLAYSMS_REPO          git URL to clone from
#                           (default: https://github.com/omaxdevelop/playsms.git)
#     PLAYSMS_BRANCH        branch / tag to check out (default: repo HEAD)
#     PLAYSMS_SRC_DIR       where to clone the source (default: /opt/playsms-src)
#     PLAYSMS_USE_LOCAL=1   force "use this script's folder as source"
#     PLAYSMS_FORCE_CLONE=1 force the git clone path even if the script
#                           is sitting inside a valid source tree
#     PLAYSMS_DBPASS        override the auto-generated DB password
#     PLAYSMS_AUTO=1        skip the interactive confirmation prompt
#
# After it finishes, open  http://<server-ip>/  in a browser and log in
# with the default playSMS admin credentials: admin / admin
#

set -euo pipefail

# ------------------------------------------------------------------
# Configuration
# ------------------------------------------------------------------

# Where this script itself lives
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

# Git source (used only when we have to clone)
GIT_REPO="${PLAYSMS_REPO:-https://github.com/omaxdevelop/playsms.git}"
GIT_BRANCH="${PLAYSMS_BRANCH:-}"
USE_LOCAL="${PLAYSMS_USE_LOCAL:-0}"

# Auto-detect: if this script is sitting inside a valid playSMS source
# tree (e.g. you uploaded the whole folder via scp/rsync), use it
# directly instead of cloning. The user can force the git path by
# explicitly setting PLAYSMS_REPO and PLAYSMS_USE_LOCAL=0.
if [[ "$USE_LOCAL" != "1" ]] \
   && [[ -z "${PLAYSMS_FORCE_CLONE:-}" ]] \
   && [[ -f "$SCRIPT_DIR/web/index.php" ]] \
   && [[ -f "$SCRIPT_DIR/web/config-dist.php" ]] \
   && [[ -f "$SCRIPT_DIR/db/playsms.sql" ]] \
   && [[ -f "$SCRIPT_DIR/composer.json" ]] \
   && [[ -f "$SCRIPT_DIR/daemon/linux/bin/playsmsd.php" ]]; then
    USE_LOCAL=1
fi

# Where the source ends up on disk (clone target).
SRC_DIR="${PLAYSMS_SRC_DIR:-/opt/playsms-src}"
if [[ "$USE_LOCAL" == "1" ]]; then
    SRC_DIR="$SCRIPT_DIR"
fi

# System layout
WEBROOT="/var/www/playsms"
LIBPATH="/var/lib/playsms"
LOGPATH="/var/log/playsms"
BINPATH="/usr/local/playsms/bin"
CONFPATH="/etc/playsms"

WEBUSER="www-data"
WEBGROUP="www-data"

# Database
DBHOST="127.0.0.1"
DBPORT="3306"
DBNAME="playsms"
DBUSER="playsms"
# Password is auto-generated unless the env var PLAYSMS_DBPASS is set
DBPASS="${PLAYSMS_DBPASS:-}"

# Where the generated credentials get stored for the operator
CREDENTIALS_FILE="/root/playsms-credentials.txt"

# Non-interactive flag: set PLAYSMS_AUTO=1 to skip the confirmation prompt
AUTO="${PLAYSMS_AUTO:-0}"

# ------------------------------------------------------------------
# Helpers
# ------------------------------------------------------------------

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

step() {
    printf "\n${C_BOLD}${C_CYAN}==> %s${C_RESET}\n" "$*"
}

require_root() {
    if [[ "$(id -u)" -ne 0 ]]; then
        die "This script must be run as root. Try: sudo bash $0"
    fi
}

verify_source() {
    local missing=0
    for f in \
        "$SRC_DIR/web/index.php" \
        "$SRC_DIR/web/config-dist.php" \
        "$SRC_DIR/db/playsms.sql" \
        "$SRC_DIR/daemon/linux/bin/playsmsd.php" \
        "$SRC_DIR/composer.json"
    do
        if [[ ! -e "$f" ]]; then
            err "Missing required file in source tree: $f"
            missing=1
        fi
    done
    if [[ $missing -ne 0 ]]; then
        die "Source tree at '$SRC_DIR' looks incomplete. Make sure the repo cloned correctly."
    fi
}

clone_or_update_source() {
    if [[ "$USE_LOCAL" == "1" ]]; then
        log "PLAYSMS_USE_LOCAL=1 set - using local source: $SRC_DIR"
        return 0
    fi

    if [[ -d "$SRC_DIR/.git" ]]; then
        log "Existing clone found at $SRC_DIR - updating from $GIT_REPO"
        git -C "$SRC_DIR" remote set-url origin "$GIT_REPO"
        git -C "$SRC_DIR" fetch --prune origin
        if [[ -n "$GIT_BRANCH" ]]; then
            git -C "$SRC_DIR" checkout -B "$GIT_BRANCH" "origin/$GIT_BRANCH"
            git -C "$SRC_DIR" reset --hard "origin/$GIT_BRANCH"
        else
            # Fast-forward to whatever HEAD is on origin
            local default_branch
            default_branch=$(git -C "$SRC_DIR" symbolic-ref --quiet --short HEAD 2>/dev/null || echo "")
            if [[ -n "$default_branch" ]] && git -C "$SRC_DIR" show-ref --verify --quiet "refs/remotes/origin/$default_branch"; then
                git -C "$SRC_DIR" reset --hard "origin/$default_branch"
            else
                git -C "$SRC_DIR" reset --hard FETCH_HEAD
            fi
        fi
    elif [[ -d "$SRC_DIR" ]] && [[ -n "$(ls -A "$SRC_DIR" 2>/dev/null || true)" ]]; then
        die "Directory '$SRC_DIR' already exists and is not a git clone. Remove it or set PLAYSMS_SRC_DIR to a different path."
    else
        log "Cloning $GIT_REPO into $SRC_DIR"
        mkdir -p "$(dirname "$SRC_DIR")"
        if [[ -n "$GIT_BRANCH" ]]; then
            git clone --depth 1 --branch "$GIT_BRANCH" "$GIT_REPO" "$SRC_DIR"
        else
            git clone --depth 1 "$GIT_REPO" "$SRC_DIR"
        fi
    fi

    ok "Source ready at $SRC_DIR ($(git -C "$SRC_DIR" rev-parse --short HEAD 2>/dev/null || echo "unknown"))"
}

detect_primary_ip() {
    # Best-effort detection of the primary outbound IPv4 address
    local ip
    ip=$(ip -4 route get 1.1.1.1 2>/dev/null | awk '/src/ {for (i=1;i<=NF;i++) if ($i=="src") print $(i+1)}' | head -n1 || true)
    if [[ -z "$ip" ]]; then
        ip=$(hostname -I 2>/dev/null | awk '{print $1}' || true)
    fi
    if [[ -z "$ip" ]]; then
        ip="<server-ip>"
    fi
    echo "$ip"
}

generate_password() {
    # 24 chars, alphanumeric only (avoids any quoting issues in conf files)
    tr -dc 'A-Za-z0-9' < /dev/urandom | head -c 24
}

# ------------------------------------------------------------------
# Sanity checks
# ------------------------------------------------------------------

require_root

if [[ -z "$DBPASS" ]]; then
    DBPASS="$(generate_password)"
fi

# Try to detect Ubuntu version (soft warning only)
OS_ID=""; OS_VER=""
if [[ -r /etc/os-release ]]; then
    # shellcheck disable=SC1091
    . /etc/os-release
    OS_ID="${ID:-}"
    OS_VER="${VERSION_ID:-}"
fi
if [[ "$OS_ID" != "ubuntu" || "$OS_VER" != "22.04" ]]; then
    warn "Detected OS: ${OS_ID:-unknown} ${OS_VER:-?}. This installer targets Ubuntu 22.04."
    warn "It may still work on other Debian-based releases, but it's not guaranteed."
fi

clear || true

if [[ "$USE_LOCAL" == "1" ]]; then
    SOURCE_LINE="Source       : (local) ${SRC_DIR}"
else
    SOURCE_LINE="Source       : ${GIT_REPO}${GIT_BRANCH:+ (branch: ${GIT_BRANCH})}
  Cloned to    : ${SRC_DIR}"
fi

cat <<BANNER
${C_BOLD}playSMS - server-install.sh${C_RESET}
==============================================================
This will install and configure the following on this server:

  - Apache2 (HTTP on port 80)
  - MariaDB (database server)
  - PHP 8.1 + extensions
  - Composer + playSMS PHP dependencies
  - playSMS web app at:        ${WEBROOT}
  - playsmsd daemon at:        ${BINPATH}/playsmsd
  - playsmsd config at:        ${CONFPATH}/playsmsd.conf
  - systemd service:           playsmsd.service
  - cron watchdog:             /etc/cron.d/playsmsd
  - log directory:             ${LOGPATH}
  - lib directory:             ${LIBPATH}

  ${SOURCE_LINE}

Database settings:
  Host : ${DBHOST}:${DBPORT}
  Name : ${DBNAME}
  User : ${DBUSER}
  Pass : (auto-generated, will be saved to ${CREDENTIALS_FILE})

Default playSMS login: admin / admin (change it after first login!)

==============================================================
BANNER

if [[ "$AUTO" != "1" ]]; then
    read -r -p "Proceed with installation? [y/N] " confirm
    case "$confirm" in
        y|Y|yes|YES) ;;
        *) die "Aborted by user." ;;
    esac
fi

# ------------------------------------------------------------------
# 1. System packages
# ------------------------------------------------------------------

step "Updating apt and installing system packages"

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
    pwgen >/dev/null

ok "System packages installed"

# ------------------------------------------------------------------
# 2. Fetch playSMS source from git
# ------------------------------------------------------------------

step "Fetching playSMS source"

clone_or_update_source
verify_source

# ------------------------------------------------------------------
# 3. Apache modules + base config
# ------------------------------------------------------------------

step "Configuring Apache"

a2enmod rewrite headers >/dev/null
a2dissite 000-default.conf >/dev/null 2>&1 || true

VHOST_FILE="/etc/apache2/sites-available/000-playsms.conf"
cat > "$VHOST_FILE" <<APACHECONF
# playSMS virtual host (auto-generated by server-install.sh)
<VirtualHost *:80>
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

# Hide the default Ubuntu landing page
rm -f /var/www/html/index.html >/dev/null 2>&1 || true

ok "Apache vhost written to $VHOST_FILE"

# ------------------------------------------------------------------
# 4. MariaDB: ensure running, create DB and user
# ------------------------------------------------------------------

step "Configuring MariaDB and creating database"

systemctl enable --now mariadb >/dev/null 2>&1 || systemctl start mariadb

# Wait briefly for MariaDB to accept connections
for i in 1 2 3 4 5 6 7 8 9 10; do
    if mysql -uroot -e "SELECT 1" >/dev/null 2>&1; then
        break
    fi
    sleep 1
done

if ! mysql -uroot -e "SELECT 1" >/dev/null 2>&1; then
    die "Cannot connect to MariaDB as root. Aborting."
fi

# (Re)create the database and user. Drops the database if it already exists.
mysql -uroot <<SQL
DROP DATABASE IF EXISTS \`${DBNAME}\`;
CREATE DATABASE \`${DBNAME}\` CHARACTER SET utf8 COLLATE utf8_general_ci;
CREATE USER IF NOT EXISTS '${DBUSER}'@'localhost' IDENTIFIED BY '${DBPASS}';
ALTER USER '${DBUSER}'@'localhost' IDENTIFIED BY '${DBPASS}';
GRANT ALL PRIVILEGES ON \`${DBNAME}\`.* TO '${DBUSER}'@'localhost';
FLUSH PRIVILEGES;
SQL

ok "Database '${DBNAME}' and user '${DBUSER}' ready"

# ------------------------------------------------------------------
# 5. Composer / PHP dependencies (in source tree)
# ------------------------------------------------------------------

step "Installing PHP dependencies via Composer"

cd "$SRC_DIR"

# Composer needs a writable HOME; running as root that's fine.
export COMPOSER_ALLOW_SUPERUSER=1

if [[ -f "$SRC_DIR/composer.lock" ]]; then
    composer install --no-interaction --no-progress --prefer-dist
else
    composer update --no-interaction --no-progress --prefer-dist
fi

ok "Composer dependencies installed in $SRC_DIR/web/lib/composer/vendor"

# ------------------------------------------------------------------
# 6. Lay down playSMS files
# ------------------------------------------------------------------

step "Installing playSMS web files to $WEBROOT"

mkdir -p "$WEBROOT" "$LIBPATH" "$LOGPATH" "$BINPATH" "$CONFPATH"

# Copy/refresh web tree (vendor included via composer step above)
cp -rf "$SRC_DIR/web/." "$WEBROOT/"

# Render config.php from config-dist.php with proper substitutions
CONFIG_SRC="$WEBROOT/config-dist.php"
CONFIG_DST="$WEBROOT/config.php"

cp -f "$CONFIG_SRC" "$CONFIG_DST"

# sed-friendly placeholders use # delimiters; use | for paths
sed -i "s/#DBHOST#/${DBHOST}/g"   "$CONFIG_DST"
sed -i "s/#DBPORT#/${DBPORT}/g"   "$CONFIG_DST"
sed -i "s/#DBNAME#/${DBNAME}/g"   "$CONFIG_DST"
sed -i "s/#DBUSER#/${DBUSER}/g"   "$CONFIG_DST"
sed -i "s/#DBPASS#/${DBPASS}/g"   "$CONFIG_DST"
sed -i "s|#PATHLOG#|${LOGPATH}|g" "$CONFIG_DST"

# Default install is HTTP only; flip ishttps from true to false so
# generated URLs don't force https://
sed -i "s/\$core_config\['ishttps'\] = true;/\$core_config['ishttps'] = false;/" "$CONFIG_DST"

chown -R "$WEBUSER:$WEBGROUP" "$WEBROOT" "$LIBPATH" "$LOGPATH"
find "$WEBROOT" -type d -exec chmod 755 {} \;
find "$WEBROOT" -type f -exec chmod 644 {} \;
chmod 640 "$CONFIG_DST"

ok "Web files installed and config.php generated"

# ------------------------------------------------------------------
# 7. Import database schema
# ------------------------------------------------------------------

step "Importing playSMS database schema"

mysql -u"$DBUSER" -p"$DBPASS" -h"$DBHOST" -P"$DBPORT" "$DBNAME" < "$SRC_DIR/db/playsms.sql"

if [[ -f "$SRC_DIR/db/playsms-1.4.7-indexes.sql" ]]; then
    # Indexes file may fail silently if indexes already exist - that's fine
    mysql -u"$DBUSER" -p"$DBPASS" -h"$DBHOST" -P"$DBPORT" "$DBNAME" < "$SRC_DIR/db/playsms-1.4.7-indexes.sql" 2>/dev/null || true
fi

ok "Schema imported into '${DBNAME}'"

# ------------------------------------------------------------------
# 8. Daemon: binary, config, systemd unit, cron watchdog
# ------------------------------------------------------------------

step "Installing playsmsd daemon"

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

# cron-based watchdog: 'playsmsd start' is a no-op if processes are alive
cat > /etc/cron.d/playsmsd <<CRON
# Auto-restart playsmsd if any of its sub-processes die.
# (The 'start' command checks for running PIDs and only spawns missing ones.)
* * * * * ${WEBUSER} ${BINPATH}/playsmsd ${CONFPATH}/playsmsd.conf start >/dev/null 2>&1
CRON
chmod 644 /etc/cron.d/playsmsd

ok "playsmsd installed (systemd + cron watchdog)"

# ------------------------------------------------------------------
# 9. Logrotate
# ------------------------------------------------------------------

step "Configuring logrotate for playSMS"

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

ok "Logrotate configured"

# ------------------------------------------------------------------
# 10. Firewall (only if UFW is active)
# ------------------------------------------------------------------

if command -v ufw >/dev/null 2>&1 && ufw status 2>/dev/null | grep -q "Status: active"; then
    step "UFW is active - opening HTTP, HTTPS and SSH"
    ufw allow OpenSSH    >/dev/null 2>&1 || true
    ufw allow 80/tcp     >/dev/null 2>&1 || true
    ufw allow 443/tcp    >/dev/null 2>&1 || true
    ok "UFW rules updated"
else
    log "UFW is not active - skipping firewall configuration"
fi

# ------------------------------------------------------------------
# 11. Start everything up
# ------------------------------------------------------------------

step "Starting services"

systemctl restart apache2
systemctl restart mariadb

# Start the daemon (also via systemd so it's tracked)
systemctl start playsmsd.service || \
    sudo -u "$WEBUSER" "$BINPATH/playsmsd" "$CONFPATH/playsmsd.conf" start || true

sleep 2

ok "Services started"

# Quick health check
log "playsmsd status:"
sudo -u "$WEBUSER" "$BINPATH/playsmsd" "$CONFPATH/playsmsd.conf" status || true

# ------------------------------------------------------------------
# 12. Save credentials and print final summary
# ------------------------------------------------------------------

PRIMARY_IP="$(detect_primary_ip)"

GIT_COMMIT="$(git -C "$SRC_DIR" rev-parse HEAD 2>/dev/null || echo "unknown")"
GIT_DESC="$(git -C "$SRC_DIR" describe --always --dirty 2>/dev/null || echo "unknown")"

cat > "$CREDENTIALS_FILE" <<CREDS
playSMS installation credentials
================================
Generated: $(date -Is)

Web URL                : http://${PRIMARY_IP}/
Default admin username : admin
Default admin password : admin
(Change the admin password immediately after first login!)

Database
--------
Host                   : ${DBHOST}
Port                   : ${DBPORT}
Database name          : ${DBNAME}
Database user          : ${DBUSER}
Database password      : ${DBPASS}

Source
------
Repo                   : ${GIT_REPO}
Branch                 : ${GIT_BRANCH:-<default>}
Commit                 : ${GIT_COMMIT}
Describe               : ${GIT_DESC}

Filesystem layout
-----------------
Source dir             : ${SRC_DIR}
Web root               : ${WEBROOT}
Lib dir                : ${LIBPATH}
Log dir                : ${LOGPATH}
Binary dir             : ${BINPATH}
Config dir             : ${CONFPATH}

Daemon controls
---------------
systemctl status playsmsd
systemctl restart playsmsd
${BINPATH}/playsmsd ${CONFPATH}/playsmsd.conf check
${BINPATH}/playsmsd ${CONFPATH}/playsmsd.conf status
${BINPATH}/playsmsd ${CONFPATH}/playsmsd.conf start
${BINPATH}/playsmsd ${CONFPATH}/playsmsd.conf stop
CREDS
chmod 600 "$CREDENTIALS_FILE"

cat <<DONE

${C_BOLD}${C_GREEN}==============================================================
 playSMS installation completed successfully!
==============================================================${C_RESET}

  Open this URL in your browser:

      ${C_BOLD}http://${PRIMARY_IP}/${C_RESET}

  Default login:

      Username: ${C_BOLD}admin${C_RESET}
      Password: ${C_BOLD}admin${C_RESET}

  ${C_YELLOW}IMPORTANT:${C_RESET} change the admin password right after the
  first login (Preferences -> Change password).

  Full credentials and DB password were saved to:
      ${CREDENTIALS_FILE}

  Useful commands:
      systemctl status apache2
      systemctl status mariadb
      systemctl status playsmsd
      tail -f ${LOGPATH}/playsms.log
      tail -f /var/log/apache2/playsms-error.log

DONE

exit 0
