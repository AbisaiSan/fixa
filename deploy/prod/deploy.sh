#!/usr/bin/env bash
# Publica o commit atual na produção (ADR 0007). Roda no Mac: deploy/prod/deploy.sh
# Mesmo processo da homologação, apontando para o atalho ssh fixa-prod.
set -euo pipefail

FIXA_DEPLOY_HOST="${FIXA_DEPLOY_HOST:-fixa-prod}" \
    exec "$(cd "$(dirname "$0")" && pwd)/../hml/deploy.sh"
