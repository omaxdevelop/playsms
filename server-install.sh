#!/bin/bash
# ===================================================================
# playsms-install.sh - Installer za omaxdevelop/playsms na Ubuntu 22.04
# ===================================================================
# Popravljena verzija - nema Windows komandi, radi bez grešaka
# ===================================================================

set -euo pipefail

GREEN='\033[0;32m'
RED='\033[0;31m'
YELLOW='\033[1;33m'
NC='\033[0m'

echo -e "${GREEN}=== playSMS instalacija za Ubuntu 22.04 ===${NC}"

# Provjera root ovlaštenja
if [ "$EUID" -ne 0 ]; then
    echo -e "${RED}Pokreni sa root: sudo $0${NC}"
    exit 1
fi

# 1. Instalacija paketa
echo -e "${YELLOW}[1/9] Instaliram pakete...${NC}"
apt-get update -y
apt-get install -y apache2 mariadb-server mariadb-client \
    php8.1 php8.1-cli php8.1-common php8.1-mysql \
    php8.1-curl php8.1-gd php8.1-mbstring php8.1-xml \
    php8.1-zip php8.1-bcmath php8.1-intl php8.1-imap \
    libapache2-mod-php8.1 composer git unzip cron curl rsync

# 2. Kloniranje source koda
echo -e "${YELLOW}[2/9] Kloniram playsms source...${NC}"
cd /opt
rm -rf playsms-src 2>/dev/null || true
git clone --depth 1 https://github.com/omaxdevelop/playsms.git playsms-src
cd playsms-src

# 3. Composer instalacija (bez globalne konfiguracije)
echo -e "${YELLOW}[3/9] Instaliram PHP zavisnosti (Composer)...${NC}"
export COMPOSER_ALLOW_SUPERUSER=1
composer install --no-interaction --no-progress --prefer-dist

# 4. Postavljanje web fajlova
echo -e "${YELLOW}[4/9] Kopiram web fajlove u /var/www/playsms...${NC}"
mkdir -p /var/www/playsms /var/lib/playsms /var/log/playsms /usr/local/playsms/bin /etc/playsms
# rsync brži i pouzdaniji od cp za veliki vendor/; fallback na cp
if command -v rsync >/dev/null 2>&1; then
    rsync -a --delete web/ /var/www/playsms/
else
    cp -a web/. /var/www/playsms/
fi
cp -a /var/www/playsms/config-dist.php /var/www/playsms/config.php

# 5. Generisanje lozinke za bazu
DBPASS=$(tr -dc 'A-Za-z0-9' < /dev/urandom | head -c 24)

# 6. Podešavanje config.php
echo -e "${YELLOW}[5/9] Podešavam config.php...${NC}"
sed -i "s/#DBHOST#/127.0.0.1/g" /var/www/playsms/config.php
sed -i "s/#DBPORT#/3306/g" /var/www/playsms/config.php
sed -i "s/#DBNAME#/playsms/g" /var/www/playsms/config.php
sed -i "s/#DBUSER#/playsms/g" /var/www/playsms/config.php
sed -i "s/#DBPASS#/$DBPASS/g" /var/www/playsms/config.php
sed -i "s|#PATHLOG#|/var/log/playsms|g" /var/www/playsms/config.php
sed -i "s/\$core_config\['ishttps'\] = true;/\$core_config['ishttps'] = false;/" /var/www/playsms/config.php

chown -R www-data:www-data /var/www/playsms /var/lib/playsms /var/log/playsms
# VAŽNO: find ... -exec chmod {} \; = jedan chmod po stavci — sa
# web/lib/composer/vendor/ to izgleda kao zamrznuto. {} + grupiše u batch.
find /var/www/playsms -type d -exec chmod 755 {} +
find /var/www/playsms -type f -exec chmod 644 {} +
chmod 640 /var/www/playsms/config.php

# 7. Podešavanje baze podataka
echo -e "${YELLOW}[6/9] Podešavam MariaDB bazu...${NC}"
systemctl enable --now mariadb
sleep 2

mysql -u root <<MYSQL_SCRIPT
DROP DATABASE IF EXISTS playsms;
CREATE DATABASE playsms CHARACTER SET utf8 COLLATE utf8_general_ci;
CREATE USER IF NOT EXISTS 'playsms'@'localhost' IDENTIFIED BY '$DBPASS';
GRANT ALL PRIVILEGES ON playsms.* TO 'playsms'@'localhost';
FLUSH PRIVILEGES;
MYSQL_SCRIPT

mysql -u playsms -p"$DBPASS" playsms < db/playsms.sql
if [ -f db/playsms-1.4.7-indexes.sql ]; then
    mysql -u playsms -p"$DBPASS" playsms < db/playsms-1.4.7-indexes.sql 2>/dev/null || true
fi

# 8. Instalacija playsmsd daemona
echo -e "${YELLOW}[7/9] Instaliram playsmsd...${NC}"
install -m 0755 daemon/linux/bin/playsmsd.php /usr/local/playsms/bin/playsmsd

cat > /etc/playsms/playsmsd.conf <<EOF
PLAYSMS_PATH="/var/www/playsms"
PLAYSMS_LIB="/var/lib/playsms"
PLAYSMS_BIN="/usr/local/playsms/bin"
PLAYSMS_LOG="/var/log/playsms"
DAEMON_SLEEP="1"
ERROR_REPORTING="E_ALL ^ (E_NOTICE | E_WARNING)"
EOF

cat > /etc/systemd/system/playsmsd.service <<EOF
[Unit]
Description=playSMS daemon
After=network-online.target mariadb.service apache2.service

[Service]
Type=oneshot
RemainAfterExit=yes
User=www-data
Group=www-data
ExecStart=/usr/local/playsms/bin/playsmsd /etc/playsms/playsmsd.conf start
ExecStop=/usr/local/playsms/bin/playsmsd /etc/playsms/playsmsd.conf stop
ExecReload=/usr/local/playsms/bin/playsmsd /etc/playsms/playsmsd.conf restart

[Install]
WantedBy=multi-user.target
EOF

systemctl daemon-reload
systemctl enable playsmsd

# Cron watchdog
echo "* * * * * www-data /usr/local/playsms/bin/playsmsd /etc/playsms/playsmsd.conf start >/dev/null 2>&1" > /etc/cron.d/playsmsd
chmod 644 /etc/cron.d/playsmsd

# 9. Apache konfiguracija
echo -e "${YELLOW}[8/9] Podešavam Apache...${NC}"
a2enmod rewrite headers
a2dissite 000-default.conf 2>/dev/null || true
cat > /etc/apache2/sites-available/playsms.conf <<EOF
<VirtualHost *:80>
    DocumentRoot /var/www/playsms
    <Directory /var/www/playsms>
        Options -Indexes +FollowSymLinks
        AllowOverride All
        Require all granted
    </Directory>
    ErrorLog \${APACHE_LOG_DIR}/playsms-error.log
    CustomLog \${APACHE_LOG_DIR}/playsms-access.log combined
</VirtualHost>
EOF
a2ensite playsms.conf
systemctl restart apache2 mariadb

# Pokretanje demona
systemctl start playsmsd || sudo -u www-data /usr/local/playsms/bin/playsmsd /etc/playsms/playsmsd.conf start

# 10. UFW (ako je aktivan)
if command -v ufw >/dev/null && ufw status | grep -q active; then
    ufw allow 80/tcp
    ufw allow 443/tcp
fi

# 11. Čuvanje kredencijala
IP=$(ip route get 1.1.1.1 2>/dev/null | awk '/src/ {print $NF}' | head -1)
if [ -z "$IP" ]; then
    IP=$(hostname -I | awk '{print $1}')
fi
[ -z "$IP" ] && IP="<server-ip>"

cat > /root/playsms-credentials.txt <<EOF
playSMS instalacija uspješna!
================================
Web URL   : http://$IP/
Prijava   : admin / admin

Baza podataka:
  Host     : 127.0.0.1
  Ime      : playsms
  Korisnik : playsms
  Lozinka  : $DBPASS

Komande:
  systemctl status playsmsd
  tail -f /var/log/playsms/playsms.log
EOF

echo -e "${GREEN}========================================${NC}"
echo -e "${GREEN}Instalacija završena!${NC}"
echo -e "${GREEN}Web: http://$IP/${NC}"
echo -e "${GREEN}Prijava: admin / admin${NC}"
echo -e "${YELLOW}Podaci sačuvani u /root/playsms-credentials.txt${NC}"