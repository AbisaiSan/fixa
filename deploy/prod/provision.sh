#!/usr/bin/env bash
# Prepara o servidor de produção do Fixa: VPS KVM 1 da Hostinger, Ubuntu 24.04 x86_64 (ADR 0007).
# Endurece o acesso, roda o provision comum (deploy/hml/provision.sh) em modo produção
# e acrescenta o que a VPS precisa e a VM da Oracle não precisava.
# Roda no servidor como root, a partir de /tmp/fixa-deploy (pastas hml e prod mais o .env.example):
#   APP_URL=https://fixa.exemplo.com.br bash /tmp/fixa-deploy/prod/provision.sh
# Idempotente. Nunca imprime segredos.
set -euo pipefail

: "${APP_URL:?Informe APP_URL, por exemplo https://fixa.exemplo.com.br}"

HERE="$(cd "$(dirname "$0")" && pwd)"
APP=/var/www/fixa
export DEBIAN_FRONTEND=noninteractive

step() { printf '\n==> %s\n' "$1"; }

step "SSH só com chave (a senha de root deixa de funcionar)"
[ -s /root/.ssh/authorized_keys ] || { echo "Sem chave em /root/.ssh/authorized_keys, nada foi alterado"; exit 1; }
# 00 vem antes do 50-cloud-init.conf, e no sshd vale o primeiro valor lido.
cat > /etc/ssh/sshd_config.d/00-fixa.conf <<'EOF'
PasswordAuthentication no
KbdInteractiveAuthentication no
PermitRootLogin prohibit-password
EOF
sshd -t
systemctl reload ssh

step "Firewall: só a porta 22 entra (a web chega pelo túnel de saída da Cloudflare)"
apt-get update -q
apt-get install -yq ufw
ufw default deny incoming
ufw default allow outgoing
ufw allow 22/tcp
ufw --force enable

step "Swap de 2 GB (4 GB de RAM com PostgreSQL, Redis, PHP e ClamAV)"
if [ ! -f /swapfile ]; then
    fallocate -l 2G /swapfile
    chmod 600 /swapfile
    mkswap /swapfile
fi
swapon --show | grep -q /swapfile || swapon /swapfile
grep -q '^/swapfile ' /etc/fstab || echo '/swapfile none swap sw 0 0' >> /etc/fstab
echo 'vm.swappiness=10' > /etc/sysctl.d/99-fixa.conf
sysctl -q --system

step "Provision comum em modo produção"
cp "$HERE/../.env.example" "$HERE/../hml/.env.example"
FIXA_APP_ENV=production FIXA_DB=fixa APP_URL="$APP_URL" bash "$HERE/../hml/provision.sh"

step "ClamAV: recarregar a base sem duplicar a memória"
# Por padrão o clamd carrega a base nova ao lado da antiga, o que dobra o uso (cerca de 1 GB a mais).
sed -i 's/^ConcurrentDatabaseReload .*/ConcurrentDatabaseReload no/' /etc/clamav/clamd.conf
grep -q '^ConcurrentDatabaseReload ' /etc/clamav/clamd.conf || echo 'ConcurrentDatabaseReload no' >> /etc/clamav/clamd.conf
systemctl restart clamav-daemon

step "cloudflared (repositório oficial da Cloudflare)"
if ! command -v cloudflared >/dev/null; then
    install -d -m 755 /usr/share/keyrings
    curl -fsSL https://pkg.cloudflare.com/cloudflare-main.gpg -o /usr/share/keyrings/cloudflare-main.gpg
    echo 'deb [signed-by=/usr/share/keyrings/cloudflare-main.gpg] https://pkg.cloudflare.com/cloudflared any main' \
        > /etc/apt/sources.list.d/cloudflared.list
    apt-get update -q
    apt-get install -yq cloudflared
fi

step "Backup diário dos arquivos das aulas (14 dias, em /var/backups/fixa-files)"
install -d -o root -g root -m 700 /var/backups/fixa-files
cat > /etc/cron.d/fixa-backup-files <<EOF
15 3 * * * root tar -czf /var/backups/fixa-files/storage-\$(date +\\%Y\\%m\\%d).tar.gz -C $APP/storage app && find /var/backups/fixa-files -name 'storage-*.tar.gz' -mtime +14 -delete
EOF

step "Resumo"
free -h | head -2
swapon --show
ufw status | head -5
cloudflared --version
echo "Pronto. Próximo passo: deploy/prod/deploy.sh no Mac."
