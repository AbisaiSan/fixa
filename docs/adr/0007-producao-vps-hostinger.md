# ADR 0007: Produção numa VPS KVM 1 da Hostinger

- Data: 15/12/2026
- Situação: aceita

## Contexto

O cadastro na Oracle Always Free (ADR 0006) não passou, e o Fixa precisa de um servidor para uso real, só pelo aluno. A hospedagem compartilhada da Hostinger não serve (sem PostgreSQL, Redis, processos contínuos nem ClamAV). O Laravel Cloud não roda o clamd nem instala o poppler, e cobra em dólar por uso.

## Decisão

- VPS KVM 1 da Hostinger no Brasil (1 vCPU, 4 GB de RAM, 50 GB NVMe), Ubuntu 24.04 x86_64 puro, sem painel, sem Docker e sem o scanner Monarx. Contrato de 24 meses.
- Mesma pilha da homologação, instalada direto no sistema: `deploy/prod/provision.sh` endurece o acesso e chama o `deploy/hml/provision.sh` com `FIXA_APP_ENV=production` e `FIXA_DB=fixa`. `deploy/prod/deploy.sh` publica o commit atual pelo atalho `ssh fixa-prod`.
- Acesso: SSH só com chave (senha desligada, root só por chave), ufw liberando só a porta 22 e a 41641/udp do Tailscale. Nginx, PostgreSQL, Redis e clamd escutam só em 127.0.0.1.
- A web chega só pelo Tailscale: `tailscale serve` publica `https://fixa-prod.tailb0e11f.ts.net` (certificado da Tailscale) apenas para os aparelhos da conta do aluno, e repassa para o Nginx. Como o uso é de uma pessoa, isso dispensa domínio, Cloudflare Tunnel e Access, e fecha mais do que eles: o endereço nem existe fora da tailnet. O Nginx lê o IP do aparelho em `X-Forwarded-For`, confiando só em 127.0.0.1. Abrir para outras pessoas exige outra decisão (domínio e Cloudflare, como no ADR 0006).
- Memória: swap de 2 GB com `vm.swappiness=10` e `ConcurrentDatabaseReload no` no clamd, para a atualização da base de vírus não dobrar o uso de RAM.
- Backup diário às 3h, 14 dias no servidor: `pg_dump` do banco em `/var/backups/fixa` e os arquivos de `storage/app` em `/var/backups/fixa-files`, além do backup semanal da VM pela Hostinger.
- Produção guarda dados reais do aluno, então vale tudo de DAD e IAS: segredos só no `.env` do servidor (DAD-04), `APP_DEBUG=false` (OPE-02).

## Consequências

- Custo fixo em reais (R$ 719,76 por 24 meses); a renovação sobe para R$ 59,99 por mês.
- Atualizar o PHP é `apt upgrade` no servidor, registrado no `docs/versoes.md` (SEG-03).
- O backup ainda fica no mesmo servidor. Copiar para fora (um bucket) é a próxima melhoria.
- O celular e o notebook precisam do Tailscale conectado para abrir o Fixa. O Cloudflare WARP no Mac atrapalha o SSH para a VPS; desligue-o para fazer deploy.
- Pendências: SMTP do Resend e chave do Gemini no `.env` do servidor.
- Ao provisionar, defeitos dos scripts da homologação apareceram e foram corrigidos: o `reload` do Nginx não trocava a escuta do site padrão (agora é `restart`), e o gerador do systemd do ClamAV ignorava o drop-in da porta 3310 (agora a porta vai no `clamd.conf`). O `deploy.sh` perdeu o `--chmod`, que o rsync do macOS não aceita. E o Nginx ganhou buffers de 32 KB no FastCGI, porque os cabeçalhos do Laravel (CSP, cookies e `Link` do Vite) passavam dos 4 KB padrão e davam 502.
