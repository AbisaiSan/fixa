#!/usr/bin/env bash
# Prepara o servidor de produção do Fixa: VPS KVM 1 da Hostinger, Ubuntu 24.04 x86_64 (ADR 0007).
# Endurece o acesso, roda o provision comum (deploy/hml/provision.sh) em modo produção
# e acrescenta o que a VPS precisa e a VM da Oracle não precisava.
# Roda no servidor como root, a partir de /tmp/fixa-deploy (pastas hml e prod mais o .env.example):
#   APP_URL=https://fixa-prod.SEU-TAILNET.ts.net bash /tmp/fixa-deploy/prod/provision.sh
# O acesso web é só pelo Tailscale (tailscale serve). Na primeira vez, autorize a máquina
# com `tailscale up --hostname=fixa-prod` e rode o script de novo.
# Idempotente. Nunca imprime segredos.
set -euo pipefail

: "${APP_URL:?Informe APP_URL, por exemplo https://fixa-prod.SEU-TAILNET.ts.net}"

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

step "Firewall: só a porta 22 entra (a web chega pelo Tailscale, criptografado e só para os seus aparelhos)"
apt-get update -q
apt-get install -yq ufw
ufw default deny incoming
ufw default allow outgoing
ufw allow 22/tcp
# Conexão direta do Tailscale (WireGuard, só aceita aparelhos da sua conta); sem ela o tráfego passa por relay.
ufw allow 41641/udp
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

step "Tailscale (repositório oficial) e HTTPS pelo tailscale serve"
if ! command -v tailscale >/dev/null; then
    curl -fsSL https://pkgs.tailscale.com/stable/ubuntu/noble.noarmor.gpg -o /usr/share/keyrings/tailscale-archive-keyring.gpg
    curl -fsSL https://pkgs.tailscale.com/stable/ubuntu/noble.tailscale-keyring.list -o /etc/apt/sources.list.d/tailscale.list
    apt-get update -q
    apt-get install -yq tailscale
fi
# O cloudflared da primeira versão deste script não é mais usado.
if dpkg -s cloudflared >/dev/null 2>&1; then
    apt-get purge -yq cloudflared
    rm -f /etc/apt/sources.list.d/cloudflared.list /usr/share/keyrings/cloudflare-main.gpg
fi
# Quem chega ao Nginx é o tailscale serve, em 127.0.0.1, com o IP do aparelho no X-Forwarded-For.
sed -i 's/real_ip_header CF-Connecting-IP;/real_ip_header X-Forwarded-For;/' /etc/nginx/sites-available/fixa
nginx -t
systemctl reload nginx
if tailscale status >/dev/null 2>&1; then
    tailscale serve --bg --https=443 http://127.0.0.1:80
else
    echo "Tailscale sem login: rode tailscale up --hostname=fixa-prod, autorize e rode este script de novo."
fi

step "Backup diário dos arquivos das aulas (14 dias, em /var/backups/fixa-files)"
install -d -o root -g root -m 700 /var/backups/fixa-files
cat > /etc/cron.d/fixa-backup-files <<EOF
15 3 * * * root tar -czf /var/backups/fixa-files/storage-\$(date +\\%Y\\%m\\%d).tar.gz -C $APP/storage app && find /var/backups/fixa-files -name 'storage-*.tar.gz' -mtime +14 -delete
EOF

step "Resumo"
free -h | head -2
swapon --show
ufw status | head -6
tailscale serve status 2>/dev/null || true
echo "Pronto. Próximo passo: deploy/prod/deploy.sh no Mac."
