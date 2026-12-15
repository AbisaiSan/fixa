#!/usr/bin/env bash
# Prepara o servidor do Fixa no Ubuntu 24.04 (homologação, ADR 0006; produção, ADR 0007).
# Roda no servidor como root, a partir de /tmp/fixa-hml (esta pasta mais o .env.example):
#   sudo APP_URL=https://fixa-hml.exemplo.com.br bash /tmp/fixa-hml/provision.sh
# A produção chama este script por deploy/prod/provision.sh, com FIXA_APP_ENV e FIXA_DB.
# Idempotente: rodar de novo só reaplica a configuração. Nunca imprime segredos.
set -euo pipefail

: "${APP_URL:?Informe APP_URL, por exemplo https://fixa-hml.exemplo.com.br}"

HERE="$(cd "$(dirname "$0")" && pwd)"
APP=/var/www/fixa
PHP=8.5
PG=18
FIXA_APP_ENV="${FIXA_APP_ENV:-staging}"
FIXA_DB="${FIXA_DB:-fixa_hml}"
export DEBIAN_FRONTEND=noninteractive

step() { printf '\n==> %s\n' "$1"; }

step "Sistema e pacotes base"
apt-get update -q
apt-get upgrade -yq
apt-get install -yq software-properties-common ca-certificates curl gnupg unzip git rsync \
    nginx redis-server poppler-utils clamav-daemon clamav-freshclam postgresql-common

step "Repositórios do PHP $PHP (Ondřej Surý) e do PostgreSQL $PG (PGDG)"
ls /etc/apt/sources.list.d/ | grep -q ondrej || add-apt-repository -y ppa:ondrej/php
ls /etc/apt/sources.list.d/ | grep -q pgdg || /usr/share/postgresql-common/pgdg/apt.postgresql.org.sh -y
apt-get update -q
apt-get install -yq "php$PHP-fpm" "php$PHP-cli" "php$PHP-pgsql" "php$PHP-mbstring" "php$PHP-xml" \
    "php$PHP-curl" "php$PHP-zip" "php$PHP-bcmath" "php$PHP-intl" "php$PHP-gd" "php$PHP-redis" \
    "php$PHP-igbinary" "php$PHP-msgpack" "postgresql-$PG"

step "PHP: limites do upload e mitigação do aviso de progresso de sessão"
install -m 644 "$HERE/php.ini" "/etc/php/$PHP/fpm/conf.d/99-fixa.ini"
install -m 644 "$HERE/php.ini" "/etc/php/$PHP/cli/conf.d/99-fixa.ini"
systemctl restart "php$PHP-fpm"

step "Composer (instalador oficial, com assinatura conferida)"
if ! command -v composer >/dev/null; then
    expected="$(curl -fsSL https://composer.github.io/installer.sig)"
    curl -fsSL https://getcomposer.org/installer -o /tmp/composer-setup.php
    actual="$(php -r "echo hash_file('sha384', '/tmp/composer-setup.php');")"
    [ "$expected" = "$actual" ] || { echo "Assinatura do instalador do Composer não confere"; exit 1; }
    php /tmp/composer-setup.php --quiet --install-dir=/usr/local/bin --filename=composer
    rm -f /tmp/composer-setup.php
fi

step "Pasta do app"
mkdir -p "$APP"
chown www-data:www-data "$APP"
sudo -u www-data mkdir -p "$APP"/storage/app/private/lessons "$APP"/storage/app/public \
    "$APP"/storage/framework/cache/data "$APP"/storage/framework/sessions \
    "$APP"/storage/framework/views "$APP"/storage/logs "$APP"/bootstrap/cache

step "PostgreSQL $PG: papel e banco do Fixa (só conexões locais)"
db_password=""
if ! sudo -u postgres psql -tAc "select 1 from pg_roles where rolname = 'fixa'" | grep -q 1; then
    db_password="$(openssl rand -hex 24)"
    sudo -u postgres psql -q -v ON_ERROR_STOP=1 -c "create role fixa login password '$db_password'"
    sudo -u postgres createdb -O fixa "$FIXA_DB"
fi

step ".env ($FIXA_APP_ENV)"
ENV="$APP/.env"
if [ ! -f "$ENV" ]; then
    install -o www-data -g www-data -m 600 "$HERE/.env.example" "$ENV"
fi
set_env() {
    if grep -q "^$1=" "$ENV"; then sed -i "s|^$1=.*|$1=$2|" "$ENV"; else echo "$1=$2" >> "$ENV"; fi
}
set_env APP_ENV "$FIXA_APP_ENV"
set_env APP_DEBUG false
set_env APP_URL "$APP_URL"
set_env LOG_LEVEL info
set_env DB_HOST 127.0.0.1
set_env DB_PORT 5432
set_env DB_DATABASE "$FIXA_DB"
set_env DB_USERNAME fixa
[ -n "$db_password" ] && set_env DB_PASSWORD "$db_password"
set_env REDIS_HOST 127.0.0.1
set_env CLAMAV_HOST 127.0.0.1
set_env TRUSTED_PROXIES ""
grep -q '^FIXA_AI_PROVIDER=' "$ENV" || set_env FIXA_AI_PROVIDER fake
unset db_password

step "ClamAV: base de vírus e clamd em 127.0.0.1:3310"
# A porta vai no clamd.conf: o gerador do systemd do pacote lê esse arquivo e zera
# qualquer ListenStream de drop-in, então um drop-in próprio não funciona.
rm -f /etc/systemd/system/clamav-daemon.socket.d/fixa.conf
for kv in "TCPSocket 3310" "TCPAddr 127.0.0.1"; do
    key="${kv%% *}"
    if grep -q "^$key " /etc/clamav/clamd.conf; then
        sed -i "s/^$key .*/$kv/" /etc/clamav/clamd.conf
    else
        echo "$kv" >> /etc/clamav/clamd.conf
    fi
done
systemctl daemon-reload
systemctl enable --now clamav-freshclam
for _ in $(seq 1 60); do ls /var/lib/clamav/daily.c[lv]d >/dev/null 2>&1 && break; sleep 5; done
systemctl restart clamav-daemon.socket clamav-daemon

step "Nginx (só em 127.0.0.1, o cloudflared entrega as visitas)"
install -m 644 "$HERE/nginx.conf" /etc/nginx/sites-available/fixa
ln -sf /etc/nginx/sites-available/fixa /etc/nginx/sites-enabled/fixa
rm -f /etc/nginx/sites-enabled/default
nginx -t
# restart, não reload: o reload não troca o 0.0.0.0:80 do site padrão por 127.0.0.1:80.
systemctl restart nginx

step "Fila e agendador como serviços"
install -m 644 "$HERE/fixa-queue.service" /etc/systemd/system/fixa-queue.service
install -m 644 "$HERE/fixa-scheduler.service" /etc/systemd/system/fixa-scheduler.service
systemctl daemon-reload
systemctl enable fixa-queue fixa-scheduler

step "Backup diário do banco (14 dias, em /var/backups/fixa)"
install -d -o postgres -g postgres -m 700 /var/backups/fixa
cat > /etc/cron.d/fixa-backup <<EOF
0 3 * * * postgres pg_dump -Fc $FIXA_DB -f /var/backups/fixa/$FIXA_DB-\$(date +\\%Y\\%m\\%d).dump && find /var/backups/fixa -name '$FIXA_DB-*.dump' -mtime +14 -delete
EOF

step "Versões"
php -v | head -1
sudo -u postgres psql -tAc 'select version()' | cut -d, -f1
nginx -v 2>&1
redis-server --version | cut -d' ' -f1-3
clamd --version
composer --version 2>/dev/null | head -1
echo "Pronto. Próximo passo: o deploy.sh do ambiente, no Mac."
