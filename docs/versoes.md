# Versões

Registro das versões em uso por ambiente (SEG-01, SEG-02 e SEG-03). Atualize este arquivo sempre que trocar a versão do PHP, do Laravel ou de uma imagem, e anote a data.

Última atualização: 17/12/2026.

## Avisos de segurança conferidos em 17/12/2026

O `composer audit` acusou 35 avisos em 8 pacotes (8 altos, nenhum crítico): `symfony/serializer`, `http-foundation`, `http-kernel`, `mime`, `routing`, `mailer`, `error-handler` e `guzzlehttp/guzzle`, publicados depois da conferência de 15/12. Corrigidos com `composer update "symfony/*" guzzlehttp/guzzle` (Symfony 8.2.2, Guzzle 8.8.1, `guzzlehttp/psr7` 3.7.0, sem mudar o `composer.json`). O `npm audit` acusou 1 moderado em `semver` (ReDoS), corrigido com `npm audit fix`. Os dois audits ficaram sem vulnerabilidades, e Pest (757), Vitest (230), Larastan e gitleaks passaram.

## Avisos de segurança conferidos em 15/12/2026

O `composer audit` acusava 76 avisos em 14 pacotes (13 altos, nenhum crítico): `laravel/framework`, Symfony (`http-kernel`, `serializer`, `yaml`, `http-foundation`, `routing`, `mailer`), `guzzlehttp/guzzle`, as bibliotecas de WebAuthn das passkeys (`web-auth/webauthn-lib`, `spomky-labs/pki-framework`, `spomky-labs/cbor-php`), `league/commonmark`, `nesbot/carbon` e `laravel/pint`. Todos foram corrigidos com `composer update` dentro das restrições do `composer.json`.

O `npm audit` acusava 7 (2 altos): `vite-plus` (corrigido na 1.10.0) e `ws`. Os 5 moderados vinham de `minimatch` e `glob`, puxados por `@vue/test-utils` → `js-beautify`, que só aceita versões vulneráveis. Por isso há `overrides` no `package.json` (`minimatch` 11.0.13 e `glob` 14.0.9), usados só nos testes de componente. Remova os overrides quando o `js-beautify` aceitar as versões corrigidas.

Os dois audits ficaram sem vulnerabilidades.

## Avisos de segurança conferidos em 24/10/2026

| Componente | Aviso | Corrigido em | Situação |
| --- | --- | --- | --- |
| PHP | CVE-2026-109618 e CVE-2026-109619 ("PHP2Shell"), execução remota de código sem login, explorada ativamente (21/10/2026) | 8.5.12 e 8.4.27 | Corrigido no computador e no container (24/10/2026) |
| PHP | CVE-2026-115560, execução remota improvável pelo progresso de upload da sessão (aviso de 23/10/2026) | Próxima versão regular | Sem correção ainda. Mitigado com `session.upload_progress.enabled = 0` no `docker/8.5/php.ini`. O Fixa não troca o serializador de sessão, condição do ataque |
| Node | Correções de 21/10/2026 (Brotli com possível execução de código, resposta confundida em conexão reaproveitada, verificação de certificado por IP) | 26.12.1, 24.22.1 e 22.23.4 | Computador atualizado para 26.12.1; container já no 24.22.1 |
| Laravel | Auth bypass no guard de token (crítico, 19/10/2026) | 13.29.0 | Coberto pela 13.38.0 |
| Laravel | Destruição de dados não autorizada (médio, 19/10/2026) | 13.27.0 | Coberto |
| Laravel | XSS na página de depuração (baixo, 10/09/2026) | 13.30.0 | Coberto |
| Laravel | Confusão de caminho em URL assinada temporária (médio, 08/06/2026) | 13.12.0 | Coberto |
| Laravel | Injeção CRLF na regra de e-mail (alto, 01/06/2026) | 13.10.0 | Coberto |
| npm | Vite+ 0.3.0 do starter kit (Vite, Vitest, tinypool: 3 críticos e 4 moderados) | Vite+ 1.x | Atualizado para 1.3.0, `npm audit` sem vulnerabilidades |

Fontes: [php.net](https://www.php.net/releases/), [aviso de 23/10 do PHP](https://www.php.net/archive/2026.php), [avisos do Node](https://nodejs.org/en/blog/vulnerability/october-2026-security-releases), [avisos do Laravel no GitHub](https://github.com/laravel/framework/security/advisories), [releases do Laravel](https://github.com/laravel/framework/releases).

## Computador de desenvolvimento (macOS)

| Ferramenta | Versão |
| --- | --- |
| PHP (Herd) | 8.5.12 |
| Composer | 2.10.2 |
| Node (Homebrew) | 26.12.1 |
| npm | 11.20.0 |
| Docker | 29.8.2 |
| gitleaks | 8.30.1 |

O PHP 8.4 do Herd, que não é o padrão, também foi para o 8.4.27, corrigido.

## Container do Sail (ambiente local)

| Serviço | Imagem | Versão |
| --- | --- | --- |
| App | `sail-8.5/app` (Ubuntu 24.04, PHP do repositório sury) | PHP 8.5.12, Node 24.22.1 |
| Banco | `postgres:18-alpine` | PostgreSQL 18.6 |
| Cache e filas | `redis:alpine` | Redis 8.10.2 |
| E-mail | `axllent/mailpit:latest` | Mailpit 1.32.0 |
| Arquivos (S3) | `rustfs/rustfs:latest` | RustFS 1.0.3 |

Imagem reconstruída em 24/10/2026 com o PHP 8.5.12 e conferida em execução (`sail php -v`). O supervisord do container roda o servidor web, a fila e o agendador (`schedule:work`). Para reconstruir de novo depois de uma correção do PHP:

```bash
./vendor/bin/sail build --no-cache && ./vendor/bin/sail up -d
./vendor/bin/sail php -v
```

Para conferir se o pacote corrigido já saiu: `./vendor/bin/sail root-shell -c "apt-get update -qq && apt-cache policy php8.5-cli"`.

## Produção (VPS Hostinger, ADR 0007)

| Serviço | Origem | Versão |
| --- | --- | --- |
| Sistema | Ubuntu 24.04.5 LTS, x86_64 | |
| PHP | repositório do Ondřej Surý | 8.5.13 |
| PostgreSQL | PGDG | 18.7 |
| Redis | Ubuntu | 7.0.15 |
| Nginx | Ubuntu | 1.24.0 |
| ClamAV | Ubuntu | 1.5.5 |
| Composer | instalador oficial | 2.11.4 |
| Tailscale | repositório da Tailscale | 1.106.6 |

Instalado em 15/12/2026. Para atualizar: `ssh fixa-prod 'apt-get update && apt-get upgrade -y && systemctl restart php8.5-fpm fixa-queue fixa-scheduler'`. O servidor já está no PHP 8.5.13, à frente do container local (8.5.12).

## CI (GitHub Actions)

| Ferramenta | Versão |
| --- | --- |
| PHP | 8.5 (última corrigida, via setup-php) |
| Node | 24 |
| PostgreSQL | 18 (`postgres:18-alpine`) |

## Aplicação

| Pacote | Versão | Restrição |
| --- | --- | --- |
| laravel/framework | 13.47.0 | `^13.38` |
| PHP exigido pelo `composer.json` | | `^8.5` |
| inertiajs/inertia-laravel | 3.8.0 | |
| laravel/fortify | 1.45.0 | |
| laravel/sail | 1.72.0 | |
| laravel/wayfinder | 0.1.23 | |
| pestphp/pest | 5.4.0 | |
| larastan/larastan | 3.16.0 | |
| laravel/pint | 1.32.4 | |
| vue | 3.5.44 | |
| @inertiajs/vue3 | 3.9.1 | |
| tailwindcss | 4.3.3 | |
| typescript | 5.9.3 | |
| reka-ui (base do shadcn-vue) | 2.11.0 | |
| vite-plus (Vite, Vitest, Oxlint e Oxfmt) | 1.10.0 (núcleo 8.4.2000) | exata |
| vitest | 5.1.2 | |
| vue-tsc | 3.3.13 | `~3.3.0` |
| @fontsource/plus-jakarta-sans | 5.3.0 | exata |
| @fontsource/gloock | 5.3.0 | exata |
| @fontsource/source-serif-4 | 5.3.1 | exata |
| @fontsource-variable/material-symbols-rounded | 5.3.9 | exata |
| @vue/test-utils | 2.5.1 | exata |
| jsdom | 30.1.3 | exata |
| axe-core | 4.14.0 | exata |
