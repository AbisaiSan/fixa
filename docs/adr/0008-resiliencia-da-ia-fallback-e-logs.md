# ADR 0008: Resiliência da IA, fallback de modelos e logs de falha

- Data: 17/12/2026
- Situação: aceita
- Tarefas: correção de produção (aula falhando com "A IA não respondeu agora")
- Complementa: ADR 0002

## Contexto

Subir uma aula falhava com `ai_unavailable`. A reprodução direta contra a API mostrou **HTTP 503 UNAVAILABLE ("high demand")** no `gemini-3.5-flash-lite`, de forma intermitente, e o `gemini-3.8-flash` sem responder em 90 s. Três fraquezas do código tornavam o pico do provedor fatal:

1. Um modelo só, sem repetição imediata: o job inteiro esperava 20 s para tentar de novo, e a cada tentativa refazia as quatro chamadas (revisão, cartões, atividades, leitura).
2. A causa se perdia: a exceção virava o código genérico `ai_unavailable` e nada era registrado, nem em log nem em `ai_calls` (modelo "unknown").
3. `retry_after` da fila Redis (90 s) menor que o `--timeout` do worker (300 s): um job lento era reentregue e terminava como "falhou".

## Decisão

- **Falha classificada.** `AiFailureReason` (limite, sobrecarga, erro do servidor, timeout, rede, JSON inválido, cortada, bloqueada, configuração, modelo inexistente, pedido inválido, teto de gasto) é a única fonte para decidir: repetir no mesmo modelo, trocar de modelo, deixar a fila repetir, e qual código a aula recebe. O `GeminiProvider` classifica pelo status HTTP, `error.status`, `finishReason` e `Retry-After`. O Google devolve 400 para chave inválida; a mensagem "API key" desempata.
- **Cadeia de modelos.** `FallbackProvider` envolve os provedores: duas tentativas por modelo (espera de 1,5 s que dobra, ou o `Retry-After` do provedor, no máximo 15 s) e depois o próximo. Timeout não repete no mesmo modelo. A cadeia vem de `GEMINI_FALLBACK_MODELS` (padrão `gemini-3.1-flash-lite`). Outro provedor (Groq, por exemplo) entra como mais um elo, sem mudar quem chama. Estouro do teto mensal nunca é engolido pela cadeia.
- **Falha final única.** Se a cadeia toda falha, a exceção lista cada tentativa (`trail`). Se alguma tentativa foi passageira, a falha é tratada como passageira (a fila tenta mais tarde); se todas foram de configuração, não é repetível.
- **Códigos novos na aula**, com mensagem própria em pt-BR: `ai_rate_limited`, `ai_timeout`, `ai_misconfigured` (repetível depois de corrigir a configuração) e `ai_blocked` (pede novo envio). `ai_unavailable` e `ai_invalid_output` continuam.
- **Logs.** Eventos JSON, só IDs e metadados escalares (IAS-04): `ai.attempt_failed`, `ai.recovered`, `ai.generation_failed`, `ai.output_invalid` (só nomes de campos), `lesson.rejected`, `lesson.ai_output_invalid`, `lesson.ai_budget_reached`, `lesson.ai_retry_scheduled`, `lesson.ai_failed`, `lesson.processing_error` (erro de programação ou infraestrutura, com classe e local), `lesson.failed_for_good`. Chaves de log não podem conter palavras que o `RedactSensitiveData` apaga (`prompt`, `text`, `content`, `token`...). A mensagem do provedor só é repetida em erros de configuração (chave, modelo), nunca em erros ligados ao conteúdo.
- **`ai_calls`** ganha `error_reason`, `http_status` e `duration_ms`. O provedor e o modelo gravados são os de quem respondeu (ou falhou por último), não os do principal.
- **Fila.** `retry_after` passa a 330 s, maior que o timeout de 300 s do worker. `GEMINI_TIMEOUT` cai de 120 s para 60 s por chamada, para que um modelo que trava ceda a vez ao próximo dentro do tempo do job.

## Consequências

- Um pico de 503 em um modelo deixa de falhar a aula: a segunda tentativa ou o modelo de reserva respondem em segundos.
- Consultar por que falhou: `grep '"ai\.\|"lesson\.' storage/logs/laravel-*.log` e `select error_reason, http_status, model, count(*) from ai_calls where outcome <> 'ok' group by 1,2,3`.
- Os modelos de `GEMINI_FALLBACK_MODELS` precisam existir na conta: confira com `GET /v1beta/models`. Um modelo inexistente aparece como `model_not_found` no log em vez de derrubar a aula.
- Reexecutar um job (fila) ainda refaz a revisão se um passo posterior falhou. Fica como melhoria futura, pois exige marcar o progresso por etapa na aula.
- Depois de publicar, reiniciar o worker (`queue:restart`, ou reconstruir o container), porque o `queue:work` guarda o código em memória.

## Atualização de 17/12/2026: modelo forte padrão

Sondagem da API com a chave da conta: `gemini-3.8-flash` e `gemini-3.5-flash` ficaram sem responder por 40 s ou deram 503; `gemini-3.6-flash` e `gemini-3.7-flash` responderam em 5 a 25 s num pedido JSON de 25 itens, e o `gemini-3.5-flash-lite` em 5 s. O padrão do modelo forte passou a `gemini-3.7-flash`. A lista de modelos da conta (`GET /v1beta/models`) entra na rotina semanal, porque os nomes mudam e o Google tira modelos do ar sem aviso. Quem define o modelo em cada ambiente é o `.env` (`GEMINI_MODEL_STRONG`), que vale mais que o padrão do código.

## Atualização de 18/12/2026: a revisão não se repete na fila

`lessons.review_generated_at` marca a revisão como feita, como já faziam `cards_`, `activities_` e `reading_generated_at`. Se uma etapa seguinte falha e a fila repete o `ProcessLesson`, a revisão não é paga de novo. "Regenerar" e "Tentar de novo" do aluno zeram a marca, porque aí a revisão deve ser refeita (REV-04).
