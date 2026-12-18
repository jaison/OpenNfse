# Fluxos do OpenNfse

Como o addon emite, consulta, cancela e entrega as NFS-e. As classes citadas estão descritas em [ARQUITETURA.md](ARQUITETURA.md).

## Configurações que controlam os fluxos

Todas ficam em `mod_opennfse_config` e são editadas em **Addons > OpenNfse > Configuração**.

| Campo | Padrão | Efeito |
|---|---|---|
| `dps_leiaute` | `auto` | Leiaute da DPS (seção Ambiente): `auto` segue a NT 009 (homologação na versão 1.02, pacote 20261208; produção na NT 009 1.01 a partir de 07/12/2026 00:00, horário de Brasília), `pre_nt009`, `nt009` e `nt009_v102` forçam um leiaute. Ver [LEVANTAMENTO_API_NACIONAL.md](LEVANTAMENTO_API_NACIONAL.md#leiaute-da-dps-nt-009). |
| `queue_enabled` | `0` | Liga a fila. Com a fila desligada, o cron faz as novas tentativas do e-mail automático, a conferência diferida dos alertas, a limpeza e a checagem de atualização, e a emissão manual é síncrona. |
| `auto_emit_trigger` | `nunca` | **Enfileirar emissão automaticamente quando?** `nunca`, `paga` (quando a fatura é paga) ou `gerada` (quando a fatura `Unpaid` é publicada e, se ainda não houver NFS-e, também no pagamento). Exige `queue_enabled`. Ver [Política de emissão automática](#política-de-emissão-automática). |
| `auto_emit_scope` | `todos` | **Aplicar a regra a quais clientes?** `todos` ou `grupos` (só os clientes dos grupos de `auto_emit_group_ids`). |
| `auto_emit_group_ids` | vazio | IDs de `tblclientgroups` separados por vírgula. Com `auto_emit_scope = grupos` e gatilho diferente de `nunca`, é preciso marcar pelo menos um grupo. |
| `auto_emit_customfield_id` | `0` | Custom field de cliente que define a regra por cliente (`0` desliga). Exige `queue_enabled`. Ver [Custom field por cliente](#custom-field-por-cliente). |
| `auto_emit_on_payment` | `0` | Configuração anterior a `auto_emit_trigger`. Fica gravada como espelho (`1` quando o gatilho não é `nunca`) e só é lida quando `auto_emit_trigger` não tem valor válido: `1` vale como `paga`, `0` como `nunca`. Não aparece mais na tela. |
| `allow_manual_unpaid` | `0` | Permite enfileirar pelo botão **Emitir NFS-e** faturas `Unpaid` (exige `queue_enabled`). Vale independente do gatilho automático, do grupo e do custom field do cliente. |
| `auto_send_nfse_email` | `0` | Envia XML e PDF ao cliente uma vez por nota, quando ela passa a `EMITIDA` com chave de acesso, com ou sem fila. Vale para o cliente sem regra própria em `auto_email_customfield_id`. Ver [Envio automático](#envio-automático). |
| `auto_email_customfield_id` | `0` | Custom field de cliente que define, por cliente, o envio automático do e-mail (`0` desliga). Vale antes de `auto_send_nfse_email` e não exige a fila. Ver [E-mail automático por cliente](#e-mail-automático-por-cliente). |
| `queue_wait_status_interval_seconds` | `120` | Intervalo base entre consultas de itens em `WAIT_STATUS` (limitado entre 30 e 3600 s). |
| `logs_retention_days` | `90` | Dias de retenção de `mod_opennfse_logs` (`0` desativa a limpeza). |
| `queue_done_retention_days` | `30` | Dias de retenção dos itens `DONE` e `RESOLVIDO` da fila (`0` desativa a limpeza). |

A habilitação por gateway fica em `mod_opennfse_payment_gateway_settings`. Sem nenhuma linha salva, todos os gateways são aceitos. Com pelo menos uma linha, ela vira uma lista de permitidos: o gateway precisa estar marcado, e um gateway ausente da lista fica bloqueado. Faturas sem `paymentmethod` não são bloqueadas por essa regra.

A mesma tabela guarda `emit_on_create` (coluna **Emitir ao gerar a fatura** na aba **Integração com WHMCS**, padrão `0`). Só os gateways marcados ali emitem na geração da fatura, e o gateway também precisa estar com a emissão de NFS-e ativada. Gateway sem linha salva, ou fatura sem `paymentmethod`, não emite na geração. A coluna não altera a emissão no pagamento nem a manual.

## Estados

### Estados da nota

Uma linha por fatura em `mod_opennfse_notas` (`NfseService`):

```mermaid
stateDiagram-v2
    [*] --> PROCESSANDO: emitir() grava id_dps
    PROCESSANDO --> EMITIDA: API autoriza ou consulta traz o XML
    PROCESSANDO --> REJEITADA: API recusa a DPS
    PROCESSANDO --> ERRO: falha técnica ou erro na consulta
    PROCESSANDO --> PROCESSANDO: 503/timeout ou reemissão E2404
    EMITIDA --> CANCELADA: evento 101101 aceito
    REJEITADA --> PROCESSANDO: reemissão
    ERRO --> PROCESSANDO: reemissão ou consulta com API indisponível
    CANCELADA --> PROCESSANDO: nova emissão
```

- `PROCESSANDO`: DPS gravada com `id_dps` e enviada, sem resultado final. Também indica API indisponível com reenvio pendente (o motivo fica em `erro_api`).
- `EMITIDA`: NFS-e autorizada. Quando a API não devolve a chave na hora, a nota pode ficar `EMITIDA` sem `chave_acesso` até a consulta recuperá-la.
- `REJEITADA`: a API recusou a DPS (`NfseApiException`).
- `ERRO`: falha técnica na emissão ou erro na consulta de status.
- `CANCELADA`: cancelamento registrado.

Toda emissão e cancelamento também é gravado em `mod_opennfse_notas_history` (`FiscalHistoryRepository`), porque uma reemissão sobrescreve a linha da nota. Ao iniciar uma DPS nova, a emissão limpa da linha os campos de cancelamento (`cancelado_em`, `cancel_xml_path`, `cancel_codigo_motivo`, `cancel_motivo`, `cancel_descricao`, `cancel_erro`). Antes, se a linha estiver `CANCELADA`, grava o cancelamento no histórico caso a chave ainda não tenha um. A nota cancelada segue no histórico, e a nota nova não herda o cancelamento.

### Estados da fila

Itens de `mod_opennfse_queue` (`QueueService` e `QueueRepository`):

```mermaid
stateDiagram-v2
    [*] --> PENDING: enfileirar
    PENDING --> RUNNING: claim (tentativas + 1)
    RUNNING --> DONE: nota EMITIDA com chave, ou fatura inelegível
    RUNNING --> WAIT_STATUS: nota ainda em processamento
    RUNNING --> PENDING: erro transitório (até 5 novas tentativas)
    RUNNING --> ERROR: erro definitivo ou tentativas esgotadas
    RUNNING --> WAIT_STATUS: travado há mais de 15 min, com DPS enviada
    RUNNING --> PENDING: travado há mais de 15 min, sem DPS (ou reprocessar)
    WAIT_STATUS --> RUNNING: next_check_at vencido ou "consultar agora"
    ERROR --> PENDING: reprocessar (admin)
    PENDING --> PENDING: reprocessar (admin)
    ERROR --> RESOLVIDO: nota da fatura emitida depois
    DONE --> [*]
    RESOLVIDO --> [*]
```

- `PENDING`: aguardando processamento.
- `RUNNING`: em execução (emissão ou consulta).
- `WAIT_STATUS`: DPS enviada, aguardando a consulta. O próximo horário fica em `next_check_at`.
- `DONE`: concluído. Inclui faturas descartadas por elegibilidade, como não paga (inclusive a fatura cancelada depois de enfileirada na geração), paga só com crédito, de valor zero (`QUEUE_SKIP_ZERO_VALUE`) ou com gateway desabilitado, e itens da geração que a política deixou de autorizar no processamento. O motivo vai para o log (`QUEUE_SKIP_*`).
- `ERROR`: falha definitiva. A mensagem fica em `last_error`.
- `RESOLVIDO`: item `ERROR` de uma fatura cuja nota foi emitida depois, por outro caminho. A troca é feita na emissão bem-sucedida e no início de cada lote da fila.

Uma fatura só tem um item ativo (`PENDING`, `RUNNING` ou `WAIT_STATUS`) por vez: `QueueRepository::enqueue()` ignora o pedido se já houver um (log `QUEUE_ENQUEUE_SKIP_ACTIVE`). `QueueService::enqueueEmit()` faz essa checagem e a inclusão sob o lock da fatura (ver [Locks](#locks)).

A coluna `origem` guarda quem criou o item: `gerada` (geração da fatura), `paga` (pagamento) ou `manual` (botão **Emitir NFS-e**). Fica nula nos itens anteriores à coluna e na reemissão. Ela muda o processamento só para o item da geração: a fila roda de novo a política antes de emitir (ver [Processamento sequencial de DPS](#processamento-sequencial-de-dps)) e aceita a fatura `Unpaid` (ver [Enfileiramento manual de fatura Unpaid](#enfileiramento-manual-de-fatura-unpaid)).

### Item preso em `RUNNING`

No início de cada processamento da fila (`processBatch`, sempre sob o lock do cron), os itens em `RUNNING` há mais de 15 minutos, medidos pela `ultima_tentativa` gravada no claim, são devolvidos (log `QUEUE_RUNNING_RECOVERED`, regras em `QueueStatePolicy`):

- `WAIT_STATUS`, se a nota já está `PROCESSANDO` com `id_dps` (ou `EMITIDA` sem chave). A consulta resolve, sem gerar nova DPS, e o item continua contando como em voo para o processamento sequencial. Depois de 3 recuperações do mesmo item (contadas pelos logs `QUEUE_RUNNING_RECOVERED` do seu `correlation_id`, desde o último **Reprocessar**), ele vai para `ERROR`, com o motivo em `last_error`: a consulta derruba o processo sempre (erro fatal, `memory_limit` ou `max_execution_time`) e não pode travar a fila;
- `ERROR`, se as tentativas automáticas já se esgotaram;
- `PENDING`, nos demais casos. O claim seguinte reavalia a nota antes de emitir.

## Política de emissão automática

`EmissionPolicyService::decide()` decide se a fatura entra na fila em cada evento:

| Evento | Origem | Hook ou tela |
|---|---|---|
| `GERADA` | fatura `Unpaid` publicada | `InvoiceCreated` → `InvoiceCreatedHook` |
| `PAGA` | fatura paga | `InvoicePaid` → `InvoicePaidHook` |
| `MANUAL` | botão **Emitir NFS-e** | `NotasController::emit()` |

A classe não acessa o banco: `EmissionPolicyContextLoader` lê a fatura, o grupo e o custom field do cliente, os ajustes do gateway e a nota atual, e grava os avisos do custom field. A decisão volta como `EmissionDecision` (emite ou não, motivo, regra aplicada, gatilho efetivo e `allow_unpaid`).

Os eventos `GERADA` e `PAGA` passam pelo gatilho. O evento `MANUAL` não: segue `allow_manual_unpaid`, como antes (ver [Emissão manual pelo admin](#emissão-manual-pelo-admin)).

### Precedência

Nos eventos automáticos, com a fila ligada, o gatilho efetivo vem da primeira regra que decidir:

1. **Custom field do cliente**, quando `auto_emit_customfield_id` está configurado, o campo existe em `tblcustomfields` e o valor do cliente é uma opção diferente de "Não configurado" (regra `customfield`). Vale mesmo para cliente fora dos grupos selecionados.
2. **Grupo de clientes**, quando `auto_emit_scope = grupos` e o gatilho global não é `nunca` (regra `grupo`). Cliente sem grupo, ou fora dos grupos de `auto_emit_group_ids`, não emite automaticamente (motivo `GROUP_NOT_SELECTED`). Cliente de um grupo selecionado segue o gatilho global.
3. **Regra global**: `auto_emit_trigger` (regra `global`).

```mermaid
flowchart TD
    A[Evento GERADA ou PAGA] --> Q{queue_enabled = 1?}
    Q -- não --> X0[Não enfileira]
    Q -- sim --> CF{Custom field com opção<br/>diferente de Não configurado?}
    CF -- sim --> T[Gatilho efetivo]
    CF -- não --> G{Escopo grupos e<br/>gatilho global diferente de nunca?}
    G -- não --> T
    G -- sim --> GI{Cliente em grupo<br/>selecionado?}
    GI -- não --> X1[GROUP_NOT_SELECTED]
    GI -- sim --> T
    T --> N{Gatilho}
    N -- nunca --> X2[TRIGGER_NEVER]
    N -- paga, no evento GERADA --> X3[TRIGGER_ON_PAYMENT_ONLY]
    N -- demais casos --> E{NFS-e EMITIDA<br/>com chave?}
    E -- sim --> X4[ALREADY_ISSUED]
    E -- não --> F{Fatura e gateway passam<br/>nas regras do evento?}
    F -- não --> X5[Motivo do bloqueio]
    F -- sim --> OK[Enfileira]
```

### Evento × gatilho

| Gatilho efetivo | Geração da fatura | Pagamento da fatura |
|---|---|---|
| `nunca` | não enfileira | não enfileira |
| `paga` | não enfileira | enfileira |
| `gerada` | enfileira, se o gateway está marcado em **Emitir ao gerar a fatura** | enfileira, se ainda não há NFS-e `EMITIDA` com chave |

Nos dois eventos, a fatura que já tem NFS-e `EMITIDA` com chave não é enfileirada (motivo `ALREADY_ISSUED`). Nota em `PROCESSANDO`, ou `EMITIDA` sem chave, não conta como emitida: o item é criado, e a fila só consulta o status.

Regras da fatura em cada evento:

- **Geração**: fatura `Unpaid` (não vale para `Draft`, `Paid` ou `Cancelled`), total maior que zero, sem pagamento só com crédito, sem item de Mass Pay ou Add Funds, gateway com a emissão de NFS-e ativada e marcado em **Emitir ao gerar a fatura**.

  A fatura com item `type = 'Invoice'` em `tblinvoiceitems` é um pagamento em massa (Mass Pay): agrupa outras faturas, e emitir nela duplicaria a nota das faturas agrupadas (motivo `MASS_PAY`). A fatura com item `type = 'AddFunds'` é uma adição de crédito que ainda não foi recebida (motivo `ADD_FUNDS`). As duas não são enfileiradas na geração e seguem só pela regra do pagamento, sem mudança.
- **Pagamento**: fatura `Paid`, sem pagamento só com crédito, com valor maior que zero e gateway com a emissão de NFS-e ativada.
- **Pagamento e emissão manual**: na fatura de Mass Pay, a nota cobre só as faturas originais que ainda não têm nota (ver [Mass Pay](#mass-pay)). Se todas já têm nota, a agregadora não emite (motivo `MASS_PAY_CHILD_ALREADY_ISSUED`).

A fatura de valor zero (total menor ou igual a zero, sem crédito aplicado) é descartada na elegibilidade (`EmissionEligibilityService::SKIP_ZERO_VALUE`, motivo `ZERO_VALUE`) no pagamento, na emissão manual e no processamento da fila, porque não há serviço a declarar. Com crédito aplicado e total zero, continua valendo a regra do pagamento só com crédito. Na geração, o motivo é `INVOICE_ZERO_TOTAL`.

### Custom field por cliente

O custom field permite definir a regra de cada cliente. Para criar:

1. No WHMCS, abra **Setup > Custom Client Fields** (Configurações > Campos personalizados do cliente).
2. Crie o campo com **Field Type: Drop Down** e marque **Admin Only**, para o cliente não alterar o valor.
3. Em **Select Options**, informe exatamente estas opções, separadas por vírgula:

   ```text
   Não configurado,Não emitir automaticamente,Emitir apenas manualmente,Emitir apenas de faturas pagas,Emitir de todas as faturas
   ```

4. Em **Addons > OpenNfse > Configuração**, aba **Processamento Automático**, selecione o campo em **Enfileirar emissão de acordo com o custom field do cliente**.

| Opção | Gatilho efetivo |
|---|---|
| Não configurado | segue o grupo e a regra global |
| Não emitir automaticamente | `nunca`: sem emissão automática na geração e no pagamento |
| Emitir apenas manualmente | `nunca`: mesmo efeito da opção anterior |
| Emitir apenas de faturas pagas | `paga` |
| Emitir de todas as faturas | `gerada` (a geração ainda depende de **Emitir ao gerar a fatura** no gateway) |

O valor é comparado com as opções sem diferenciar maiúsculas de minúsculas e ignorando acentos e espaços extras, dos dois lados: "Nao emitir automaticamente" e "NÃO EMITIR AUTOMATICAMENTE" valem como "Não emitir automaticamente".

Valor vazio, ou cliente sem valor gravado, é tratado como "Não configurado", sem log: é o caso normal de quem não tem regra própria. Valor preenchido que não corresponde a nenhuma opção também é tratado como "Não configurado" e gera o aviso `CUSTOMFIELD_UNKNOWN_VALUE` no log `POLICY_CUSTOMFIELD_WARNING` (com fatura, evento e código do aviso) a cada evento avaliado.

Se o campo selecionado em `auto_emit_customfield_id` for apagado no WHMCS (não existe mais em `tblcustomfields` com `type = 'client'`), a regra por cliente é ignorada e todos os clientes seguem o grupo e a regra global, sem log por cliente nem por evento. A tela de configuração (seção **Emissão automática**) e o dashboard do addon mostram o aviso: "O custom field configurado para a emissão automática não existe mais; a regra por cliente está sendo ignorada."

"Não emitir automaticamente" e "Emitir apenas manualmente" ficam como opções separadas por compatibilidade com o dropdown proposto na issue #3. As duas bloqueiam toda emissão automática do cliente, e nenhuma delas bloqueia o botão **Emitir NFS-e**: a emissão manual não depende de gatilho, grupo nem custom field.

### Logs da política

Quando a política não enfileira, o hook grava um log com o motivo:

| Motivo | Evento | Quando | Log |
|---|---|---|---|
| `QUEUE_DISABLED` | ambos | fila desligada | nenhum |
| `TRIGGER_NEVER` | ambos | gatilho `nunca` | nenhum na regra global; `QUEUE_SKIP_POLICY` quando vem do custom field |
| `TRIGGER_ON_PAYMENT_ONLY` | geração | gatilho `paga` | nenhum, em qualquer regra: a decisão fica para o pagamento |
| `GROUP_NOT_SELECTED` | ambos | cliente fora dos grupos selecionados | `QUEUE_SKIP_POLICY` |
| `ALREADY_ISSUED` | ambos | NFS-e `EMITIDA` com chave | `QUEUE_SKIP_POLICY` |
| `INVOICE_NOT_UNPAID` | geração | fatura não está `Unpaid` | nenhum quando a fatura já está `Paid` (o pagamento é tratado pelo `InvoicePaid`); `QUEUE_SKIP_POLICY` nos demais status, como `Cancelled` |
| `INVOICE_ZERO_TOTAL` | geração | total zero | `QUEUE_SKIP_POLICY` |
| `CREDIT_PAYMENT` | geração | pagamento só com crédito | `QUEUE_SKIP_POLICY` |
| `GATEWAY_DISABLED` | geração | gateway com a emissão de NFS-e desativada | `QUEUE_SKIP_POLICY` |
| `GATEWAY_NOT_ON_CREATE` | geração | gateway não marcado em **Emitir ao gerar a fatura** | `QUEUE_SKIP_POLICY` |
| `MASS_PAY` | geração | fatura de pagamento em massa (item `type = 'Invoice'`) | `QUEUE_SKIP_POLICY` |
| `ADD_FUNDS` | geração | adição de crédito (item `type = 'AddFunds'`) | `QUEUE_SKIP_POLICY` |
| `NOT_PAID` | pagamento | fatura não está `Paid` | `QUEUE_SKIP_NOT_PAID` |
| `ZERO_VALUE` | pagamento | total menor ou igual a zero, sem crédito aplicado | `QUEUE_SKIP_ZERO_VALUE` |
| `MASS_PAY_CHILD_ALREADY_ISSUED` | pagamento | Mass Pay em que todas as faturas originais já têm nota `EMITIDA` ou `PROCESSANDO` | `QUEUE_SKIP_POLICY` |
| `MASS_PAY_NO_REMAINING_VALUE` | pagamento | Mass Pay em que o crédito aplicado zerou o valor que sobra depois de descontar as faturas originais com nota | `QUEUE_SKIP_POLICY` |
| `CREDIT_PAYMENT` | pagamento | pagamento só com crédito | `QUEUE_SKIP_CREDIT_PAYMENT` |
| `GATEWAY_DISABLED` | pagamento | gateway com a emissão de NFS-e desativada | `QUEUE_SKIP_GATEWAY_DISABLED` |

O `QUEUE_SKIP_POLICY` traz a fatura, o evento, o motivo, a regra aplicada (`customfield`, `grupo` ou `global`), o gatilho efetivo e `allow_unpaid`, com a explicação em texto. Quando a regra global desliga a automação, nada é logado, como antes.

A fila também grava `QUEUE_SKIP_POLICY` quando reavalia o item da geração e a política não autoriza mais a emissão. Nesse caso, o log traz `queue_id`, a fatura, o evento `GERADA`, o motivo, a regra aplicada e o gatilho efetivo, e o item vai para `DONE` (ver [Processamento sequencial de DPS](#processamento-sequencial-de-dps)).

### Atualização de versões anteriores

A migration `040` cria `auto_emit_trigger`, `auto_emit_scope`, `auto_emit_group_ids` e `auto_emit_customfield_id`, e preenche o gatilho a partir de `auto_emit_on_payment`: `paga` quando estava `1`, `nunca` nos demais casos. O `UPDATE ... WHERE auto_emit_trigger IS NULL` só preenche o que está vazio, então rodar de novo não muda nada. As migrations `039` (coluna `origem` da fila) e `041` (`emit_on_create` dos gateways) criam as colunas com o valor nulo ou `0`.

No upgrade, ninguém muda de comportamento: quem emitia no pagamento continua no pagamento, o escopo fica `todos`, o custom field fica desligado e nenhum gateway fica marcado para emitir na geração.

Ao salvar a configuração, `auto_emit_on_payment` é gravado como `1` sempre que o gatilho não é `nunca`. Gatilho diferente de `nunca`, ou custom field configurado, exige a fila ligada.

### Aviso fiscal

Ao escolher o gatilho `gerada`, ou com o custom field configurado, a tela mostra um aviso: a NFS-e é emitida antes do pagamento, o ISS é devido mesmo que a fatura nunca seja paga, a competência é a data de emissão e o prazo do município para cancelar a NFS-e é curto. Se a fatura for cancelada ou alterada depois da emissão, o cancelamento da NFS-e continua manual (ver [Cancelamento](#cancelamento)).

## Observações da fatura

O WHMCS mostra o campo `tblinvoices.notes` ao cliente, como "Observações" na fatura e no PDF. Por isso o addon (`InvoiceHistoryService`) acrescenta nele só duas linhas:

- emissão: "NFS-e emitida com sucesso. Número: … Chave: …", gravada pelo `emitir()` ou pela [consulta de status](#consulta-de-status) que leva a nota para `EMITIDA` (por exemplo, `PROCESSANDO` depois de um timeout);
- cancelamento: "NFS-e cancelada com sucesso. Motivo: …" ou, no [cancelamento de XML órfão](#cancelamento-de-xml-órfão), "NFS-e cancelada com sucesso. Chave: … Motivo: …" (com a chave da nota cancelada, que o cliente pode conferir no Portal Nacional).

Consultas de status, envios e falhas de e-mail, alertas e ações do admin (reemissão) ficam só no log do addon (`mod_opennfse_logs`). As linhas já gravadas nas observações por versões anteriores não são alteradas.

## Emissão

### Emissão manual pelo admin

Botão **Emitir NFS-e** na fatura (`InvoiceHook` → action `emit` → `NotasController::emit()`):

1. Bloqueia se a fatura já tem nota vinculada: `id_dps` ou chave preenchidos, ou status `PROCESSANDO`, `EMITIDA`, `ERRO` ou `REJEITADA`. Nesses casos, use **Consultar Status**, a fila ou **Reemitir**. Nota `CANCELADA` permite nova emissão.
2. Aplica a política com o evento `MANUAL`, que não depende do gatilho automático, do grupo nem do custom field do cliente. Exige fatura `Paid`. A exceção é a fatura `Unpaid` com `allow_manual_unpaid = 1` e `queue_enabled = 1` (ver [Enfileiramento manual de fatura Unpaid](#enfileiramento-manual-de-fatura-unpaid)).
3. Bloqueia pagamento só com crédito, gateway desabilitado e fatura de valor zero ("Fatura com valor zero: não há serviço a declarar na NFS-e."). Bloqueia também a fatura de Mass Pay em que todas as faturas originais já têm nota `EMITIDA` ou `PROCESSANDO` (motivo `MASS_PAY_CHILD_ALREADY_ISSUED`), com a mensagem "Todas as faturas agrupadas nesta fatura de pagamento em massa (Mass Pay) já têm NFS-e emitida ou em processamento. Emitir outra NFS-e aqui duplicaria a nota do mesmo serviço." Com parte delas coberta, a agregadora emite só com o restante (ver [Mass Pay](#mass-pay)).
4. Com a fila ligada, cria um item `PENDING` com origem `manual` (log `QUEUE_EMIT_MANUAL`), e a emissão acontece no próximo processamento. Com a fila desligada, chama `NfseService::emitir()` na hora.

### `NfseService::emitir()`

0. Obtém o lock da fatura (espera até 5 s; sem ele, aborta com "emissão desta fatura já em andamento", log `EMISSAO_LOCK_BUSY`) e, com o lock, relê a nota: bloqueia se ela já está `EMITIDA`, se há outra DPS em `PROCESSANDO` ou, no reenvio da mesma DPS, se o `id_dps` mudou (log `EMISSAO_BLOCKED_STATUS`). O lock é liberado no fim da emissão.
1. Revalida a elegibilidade (`EmissionEligibilityService`) e roda a validação preventiva (`EmissionPreValidationService`): regime especial de tributação (`7`, `8` e `10` bloqueiam a emissão com mensagem própria), certificado, CNPJ, código IBGE, série, código de serviço, IM, regime do Simples, total e itens da fatura, nome, e-mail, país e documento do tomador, e endereço do tomador no exterior. Os erros são reunidos numa mensagem única. A fatura de valor zero sem crédito aplicado é descartada antes, na elegibilidade: na emissão direta (fila desligada) grava `EMISSAO_SKIP_ZERO_VALUE`, e na fila o item vai para `DONE` com `QUEUE_SKIP_ZERO_VALUE`, em vez de cair como `ERRO` na validação preventiva.
2. Lê o CPF/CNPJ do tomador brasileiro no custom field configurado e, com a origem do bairro em "Campo personalizado", o bairro no custom field escolhido (`TomadorBairroService`). O mapeamento do endereço do tomador está em [MAPEAMENTO_DADOS_WHMCS.md](MAPEAMENTO_DADOS_WHMCS.md).
2a. Confere a DPS anterior (`PreviousDpsCheck`) antes de gerar uma DPS nova, quando a nota já tem `id_dps` e o resultado dela é incerto: status `ERRO`, `PROCESSANDO` ou vazio, e `REJEITADA` só quando o motivo não prova a recusa da SEFIN (E999/HTTP 500, E0014, indisponibilidade ou motivo vazio). Não vale para `EMITIDA`, `CANCELADA`, rejeição de negócio da SEFIN nem para o reenvio da mesma DPS. A DPS anterior é consultada na SEFIN (as duas formas do ID) e comparada, como no E0014, com a DPS remontada com os dados atuais (mesmo ID, tomador e valor):
   - **NFS-e encontrada e conferida**: é registrada na fatura como na emissão (origem `dps_anterior` no histórico fiscal, log `DPS_ANTERIOR_ENCONTRADA` com `idDps` e chave) e nenhuma DPS nova é enviada.
   - **DPS não encontrada** (404/E2404): segue para a DPS nova (log `DPS_ANTERIOR_CONSULTA`).
   - **Consulta inconclusiva** (rede, 5xx, erro desconhecido ou NFS-e sem XML): a DPS nova não é enviada, o `erro_api` recebe "Não foi possível confirmar na SEFIN se a DPS anterior desta fatura (...) gerou NFS-e..." e a fila tenta de novo.
   - **NFS-e encontrada que não confere** (outro tomador ou valor): a DPS nova não é enviada e o `erro_api` pede conferência no Emissor Nacional, como no E0014.
3. Obtém o número da DPS em `mod_opennfse_sequences` (transação com `lockForUpdate`, por ambiente, CNPJ e série). No reenvio da mesma DPS, o número é extraído do `id_dps` existente.
4. Monta a DPS (`DpsBuilderService`) no leiaute ativo, com o valor e os itens da descrição vindos do `NfseValueResolver` (ver [Mass Pay](#mass-pay)) (`DpsLayoutService`) e grava a nota como `PROCESSANDO` com `id_dps`, limpando chave, XML e erro anteriores.
5. Registra o log `EMISSAO_REQUEST` e envia pela SDK (`NfsePhpSdkAdapter::emitir()`).
6. Resultado:
   - **Sucesso**: salva o XML, extrai número, competência e data de emissão, marca `EMITIDA`, grava o histórico fiscal, passa os itens `ERROR` da fatura para `RESOLVIDO` e anota na fatura. Depois de liberar o lock da fatura, dispara o [envio automático](#envio-automático) do e-mail.
   - **Indisponibilidade transitória** (503, timeout, falha de conexão; ver [503 e timeout](#indisponibilidade-da-api-503-e-timeout)): mantém `PROCESSANDO` com o erro em `erro_api`.
   - **Erro da API**: `REJEITADA`. Se for um E1235 por leiaute (erro de estrutura do schema com `cLocEmi` ou `finNFSe` fora do lugar), o `erro_api` começa com: "Rejeição de leiaute da DPS (E1235): foi enviado o leiaute X e a SEFIN espera o leiaute Y. Ajuste "Leiaute da DPS" em Configurações > Ambiente e reenvie a nota.", seguido do detalhe da API.
   - **Erro técnico**: `ERRO`.

### Reemissão

Botão **Reemitir NFS-e** (`NotasController::reemitir()`), disponível quando a nota não está `EMITIDA` nem `PROCESSANDO`:

- Bloqueia se a fatura já tem item ativo na fila ou se o gateway está desabilitado.
- Com a fila ligada, enfileira (`QUEUE_REEMITIR_ADMIN`). Sem fila, chama `emitir()` na hora.
- Quando a fatura já tem item ativo, inclusive se outro pedido o criou no instante do enfileiramento, a reemissão não é registrada: grava o log `ADMIN_REEMITIR_BLOCKED` com motivo `active_queue` e mostra ao admin o aviso de item já ativo na fila.
- A reemissão gera uma DPS nova, com o próximo número da sequência, depois de conferir a DPS anterior quando o resultado dela é incerto (passo 2a de [`NfseService::emitir()`](#nfseserviceemitir)).
- O pedido fica no log (`ADMIN_REEMITIR_ENQUEUE` ou `ADMIN_REEMITIR_DIRECT`, com a origem), não nas observações da fatura.

### Emissão automática na geração da fatura

A fatura publicada chega ao addon por caminhos diferentes, conforme a origem. Observado no WHMCS 9 (ambiente de testes):

| Origem | Hooks chamados pelo WHMCS | Como o addon detecta |
|---|---|---|
| Geração automática (cron), Mass Pay da área do cliente (`source = autogen`) e API | `InvoiceCreation` (ainda `Draft`) e `InvoiceCreated` (já `Unpaid`) | `InvoiceCreated` → `InvoiceCreatedHook::handle()` |
| Admin, **Publish and Send Email** | `InvoiceCreation` (ainda `Draft`) e `InvoiceCreationPreEmail` (já `Unpaid`) | `InvoiceCreationPreEmail` → `InvoiceCreatedHook::handlePreEmail()`, só com a conferência registrada |
| Admin, **Publish** sem e-mail | só `InvoiceCreation` (ainda `Draft`) | conferência de criação, tratada pelo cron |

Conferência de criação: no `InvoiceCreation`, com `queue_enabled = 1` e alguma regra que possa emitir na geração, o addon grava a fatura em `mod_opennfse_geracao_checks` (`GenerationCheckService::register()`; registrar de novo não muda nada), com a primeira conferência marcada para 5 minutos depois (`proxima_em`). O caminho imediato (`InvoiceCreated` ou `InvoiceCreationPreEmail`) apaga o registro ao tratar a fatura. O `InvoiceCreationPreEmail` só age na fatura que tem esse registro: o mesmo hook roda quando o admin reenvia o e-mail "Invoice Created" de uma fatura antiga, que não deve ser reavaliada.

O cron trata as conferências vencidas (`proxima_em` até agora) antes de processar a fila, até 200 por execução, das mais antigas para as mais novas. Sem fila ligada ou sem regra de geração, ele não consulta nada:

- registro com mais de 30 dias, qualquer que seja o status: apagado sem ação (um rascunho antigo publicado depois não emite na geração e segue a regra do pagamento);
- fatura `Unpaid`: passa pelo mesmo tratamento da geração (política, enfileiramento ou `QUEUE_SKIP_POLICY`) e o registro é apagado;
- fatura `Draft`: confere de novo em 5 minutos;
- outro status (`Paid`, `Cancelled` etc.) ou fatura apagada: o registro é apagado sem ação (o pagamento cuida da fatura `Paid`);
- fatura já tratada, com item na fila em qualquer status ou nota `EMITIDA`/`PROCESSANDO`: o registro é apagado em silêncio, sem log;
- falha no tratamento: tenta de novo com intervalo crescente (5 min, 15 min, 1 h, 6 h e depois 1 vez por dia, contado em `tentativas`), até 30 dias. O log `QUEUE_AUTO_CREATED_ERROR` sai na primeira falha e depois no máximo 1 vez por dia por fatura (`erro_logado_em`).

O **Publish** do admin sem chamar o `InvoiceCreated` foi observado no WHMCS 9; o desenho (hooks imediatos mais a conferência pelo cron) cobre qualquer versão, chame ela o `InvoiceCreated` ou não. No **Publish** sem e-mail, a emissão na geração entra na fila em até cerca de 5 minutos depois da publicação. O caminho imediato e o cron usam o mesmo tratamento (`InvoiceCreatedHook::processGenerated()`) e, juntos, geram no máximo um item na fila e uma decisão logada por fatura.

O tratamento da geração:

1. Sai sem log quando o `status` informado pelo WHMCS no hook é `Draft`. A fatura que ainda está `Draft` no banco também não é tratada (a conferência continua pendente). Nos demais casos, a decisão usa o status relido no banco: com crédito automático, o `InvoicePaid` pode chegar antes do `InvoiceCreated`, e a fatura já estar `Paid`. Aí a política devolve `INVOICE_NOT_UNPAID` sem log, e o pagamento é tratado pelo `InvoicePaid`.
2. Só lê fatura e cliente com `queue_enabled = 1` e alguma regra que possa emitir na geração: gatilho global `gerada` ou custom field configurado. Nos demais casos, sai sem log.
3. Aplica a política com o evento `GERADA` (ver [Política de emissão automática](#política-de-emissão-automática)). Se a política não autorizar, grava `QUEUE_SKIP_POLICY` (salvo quando a regra global desliga a automação) e não enfileira.
4. Enfileira com `allow_unpaid = 1` e origem `gerada` (log `QUEUE_ENQUEUE_AUTO_CREATED`).

Qualquer falha é registrada em `QUEUE_AUTO_CREATED_ERROR` e não interrompe a geração da fatura no WHMCS. Na conferência pelo cron, a falha também é logada, e a fatura é tentada de novo no próximo cron (até 30 dias). A emissão acontece no próximo processamento da fila, com a fatura ainda `Unpaid` (ver [Enfileiramento manual de fatura Unpaid](#enfileiramento-manual-de-fatura-unpaid)).

No processamento, a fila roda de novo a política com o evento `GERADA` antes de emitir, com as mesmas regras do enfileiramento. Se algo mudou entre a geração e o processamento (o admin voltou o gatilho para `paga` ou `nunca`, desmarcou o gateway em **Emitir ao gerar a fatura**, o cliente trocou de gateway, mudou o custom field ou saiu do grupo), o item vai para `DONE` com `QUEUE_SKIP_POLICY` e a fatura segue a regra do pagamento.

Se a fatura for paga antes do processamento, o item segue o caminho normal da fatura `Paid`, sem reavaliar a política da geração. Se for cancelada, o item vira `DONE` com `QUEUE_SKIP_NOT_PAID`. A emissão na geração não muda o tratamento do pagamento pelo gateway.

Os caminhos de criação ainda não observados (fatura de Add Funds criada pelo admin, divisão ou duplicação de fatura com `InvoiceSplit`) também passam pelo `InvoiceCreation` e, portanto, pela conferência do cron. Se, mesmo assim, a nota não sair na geração, ela sai no pagamento, porque o gatilho `gerada` também enfileira quando a fatura é paga.

#### Valor da NFS-e e valor pago

A NFS-e emitida na geração usa o valor da fatura naquele momento. Se o valor da fatura mudar depois, por taxa, juros ou multa acrescentados no pagamento (ex.: o PagHiper inclui a taxa na fatura só depois do pagamento) ou por desconto de antecipação, ele fica diferente do valor da NFS-e, e o alerta "Fatura alterada com NFS-e" é aberto. Casos conhecidos:

- **PagHiper** (`paghiper` e `paghiper_pix`): no pagamento, acrescenta à fatura o item "PAGHIPER: Juros e multa por atraso", que pode incluir a taxa repassada ao cliente, ou um item negativo de desconto por pagamento antecipado.
- **MercadoPago**: não altera a fatura; desconta a taxa do valor recebido.
- **Boleto legado** (`boleto`): só altera o valor impresso no boleto; a fatura não muda.

Como não é possível saber de antemão qual gateway o cliente vai usar, e cada gateway pode ter uma taxa diferente, a recomendação é não repassar taxas ao cliente nos gateways usados com a emissão na geração. No modo de emissão ao pagar, a nota já sai com o total final da fatura.

### Emissão automática ao pagar

Hook `InvoicePaid` → `InvoicePaidHook::handle()`:

1. Só age com `queue_enabled = 1` e alguma regra que possa emitir automaticamente: gatilho global diferente de `nunca` ou custom field configurado. Nos demais casos, sai sem log.
2. Aplica a política com o evento `PAGA` (ver [Política de emissão automática](#política-de-emissão-automática)). A regra da fatura: fatura `Paid`, pagamento que não seja só com crédito, valor maior que zero e gateway habilitado. Se a fatura não passar, registra `QUEUE_SKIP_NOT_PAID`, `QUEUE_SKIP_CREDIT_PAYMENT`, `QUEUE_SKIP_ZERO_VALUE` ou `QUEUE_SKIP_GATEWAY_DISABLED` e não enfileira. Os bloqueios por grupo, custom field, NFS-e já emitida ou Mass Pay com todas as faturas originais já emitidas (`MASS_PAY_CHILD_ALREADY_ISSUED`) vão para `QUEUE_SKIP_POLICY`.
3. Enfileira com `allow_unpaid = 0` e origem `paga` (log `QUEUE_ENQUEUE_AUTO_PAID`).

Com o gatilho `gerada`, o pagamento também enfileira, se a fatura ainda não tem NFS-e `EMITIDA` com chave. Assim, a fatura que não foi emitida na geração (gateway não marcado em **Emitir ao gerar a fatura**, por exemplo) é emitida no pagamento. Já a fatura emitida na geração não é enfileirada de novo (`QUEUE_SKIP_POLICY` com motivo `ALREADY_ISSUED`). Se o item da geração ainda está ativo na fila, o pedido é ignorado com `QUEUE_ENQUEUE_SKIP_ACTIVE`. A fatura paga só com crédito continua sem emissão (`QUEUE_SKIP_CREDIT_PAYMENT`).

A emissão acontece no próximo processamento da fila (cron ou **Processar agora**).

O mesmo evento `InvoicePaid` tem um segundo hook, de prioridade 2, registrado à parte: `InvoiceAlertHook::onPaid()`, que só confere se cabe o alerta `CREDITO_APOS_EMISSAO` (ver [Alertas de NFS-e](#alertas-de-nfs-e)). Os dois hooks são independentes, e o de alerta não interfere no enfileiramento.

### Enfileiramento manual de fatura Unpaid

Com `allow_manual_unpaid = 1` e a fila ligada, o botão **Emitir NFS-e** aceita fatura `Unpaid` e cria o item com `allow_unpaid = 1`, independente do gatilho automático, do grupo e do custom field do cliente. Na hora de processar, a fila só ignora a exigência de `Paid` se as três condições continuarem verdadeiras: a configuração ainda ligada, a fatura ainda `Unpaid` e o item com `allow_unpaid` igual a `1` ou nulo. As demais regras (crédito e gateway) continuam valendo. A emissão automática ao pagar sempre grava `allow_unpaid = 0`.

O item da geração da fatura (origem `gerada`) tem regra própria (`EmissionPolicyService::queueAllowsUnpaid()`): com a fatura ainda `Unpaid`, a fila roda de novo a política com o evento `GERADA` (gatilho, grupo, custom field, gateway habilitado e marcado em **Emitir ao gerar a fatura**, total, crédito, Mass Pay e Add Funds). Se a política autorizar, basta o item ter `allow_unpaid = 1`, mesmo com `allow_manual_unpaid = 0`; se não autorizar, o item vai para `DONE` com `QUEUE_SKIP_POLICY`. Os demais itens seguem a regra acima.

### Mass Pay

A fatura de pagamento em massa (Mass Pay, a agregadora M) tem itens `type = 'Invoice'` em `tblinvoiceitems`, cada um com o `relid` de uma fatura original (filha). Quando M é paga, o WHMCS quita as filhas de um destes dois jeitos, e o addon trata os dois:

- **(a) cada filha como um pagamento normal**: confirmado no WHMCS 9 (ambiente de testes). O total da filha continua cheio, e o `InvoicePaid` de cada filha chega antes do de M. Cada filha recebe a própria NFS-e no pagamento (uma filha que já tinha nota cai em `ALREADY_ISSUED`), e M fica sem nota, porque o valor dela já está coberto: ao processar M, a fila vê as filhas cobertas e grava `QUEUE_SKIP_POLICY` com `MASS_PAY_CHILD_ALREADY_ISSUED` e as filhas descontadas. O que garante isso é a ordem da fila: os itens das filhas entram antes do item de M e são processados primeiro, sequencialmente. Na v0.1.24, sem regra de Mass Pay, esse caso gerava a nota das filhas e também a de M, em duplicidade.
- **(b) filhas quitadas com o crédito gerado pelo pagamento de M**: comportamento esperado em versões anteriores, não confirmado no WHMCS 8.13. No addon, crédito é valor coberto por outra nota, aqui a de M, então as filhas pagas só com crédito ficam sem nota própria (`CREDIT_PAYMENT`) e M emite. Uma filha com parte paga pelo gateway antes do Mass Pay emite essa parte, como antes.

O valor e a descrição da nota de M vêm de um ponto único, `NfseValueResolver::resolve()`, usado pelo `DpsBuilderService`, pela política (via `EmissionPolicyContextLoader`), pela fila e pela emissão direta:

- **Nenhuma filha com nota**: valor = total da fatura e descrição com todos os itens, como na v0.1.24. É o caso (b) quando nenhuma filha foi emitida antes.
- **Parte das filhas com nota**: valor = total de M menos a soma dos itens das filhas com nota `EMITIDA` ou `PROCESSANDO`, arredondado em centavos e nunca negativo. A descrição traz só os itens das filhas sem nota e os itens que não são de fatura, como uma multa. O código de serviço segue a regra de sempre. A emissão grava `MASS_PAY_PARTIAL` com a fatura, o valor e as filhas descontadas. Vale para quando alguma filha não emite no pagamento (por exemplo, gateway desabilitado para emissão, ou nota com falha) e para a quitação por crédito com filhas emitidas antes (na geração ou na emissão manual de fatura não paga).
- **Todas as filhas com nota**: valor zero, e M não emite (`MASS_PAY_CHILD_ALREADY_ISSUED`): no pagamento grava `QUEUE_SKIP_POLICY`, na emissão manual mostra a mensagem ao admin, e na fila o item vai para `DONE` com `QUEUE_SKIP_POLICY`. É o resultado normal do caso (a).

O valor é recalculado na hora de emitir (fila, emissão manual, reemissão), porque uma filha pode ter ganhado nota depois do enfileiramento de M. Na emissão direta (fila desligada), M sem valor a declarar grava `EMISSAO_SKIP_POLICY` e mostra a mesma mensagem.

Se as filhas com nota não cobrem todas as filhas, mas o crédito aplicado em M zerou o valor restante, M também não emite, com o motivo `MASS_PAY_NO_REMAINING_VALUE` e a mensagem "Não há valor a emitir nesta fatura de pagamento em massa (Mass Pay): descontadas as NFS-e das faturas agrupadas e o crédito aplicado, o valor restante é zero."

Uma filha com nota `PROCESSANDO` conta como coberta; item ativo na fila não conta. Se a nota da filha terminar `REJEITADA` ou em `ERRO` depois que M saiu com o valor reduzido (ou ficou sem nota), o serviço da filha fica sem nota. Para corrigir:

1. Cancele a NFS-e de M, se houver.
2. Reemita M. O valor é recalculado e passa a incluir a filha.

O alerta `CREDITO_APOS_EMISSAO` não abre para a filha quitada por um Mass Pay já pago (log `ALERT_SKIP_MASS_PAY_CHILD`). Essa exceção protege o caso (b), da quitação por crédito.

## Processamento da fila

`QueueService::processBatch()` roda pelo cron (lote de 20) e pelo botão **Processar agora** da tela da fila (lote de 10). Não faz nada com `queue_enabled = 0`. A ordem é:

1. Marca como `RESOLVIDO` os itens `ERROR` de faturas que já têm nota `EMITIDA` com chave.
2. **Consultas** (`processStatusBatch`): pega os itens `WAIT_STATUS` com `next_check_at` vencido, passa para `RUNNING` e chama `consultarStatus()`. Depois:
   - nota `EMITIDA` com chave → `DONE` (e envio automático de e-mail, se ligado, que também sai sem a fila; ver [Envio automático](#envio-automático));
   - nota ainda em processamento → volta para `WAIT_STATUS`, com intervalo `base × 2^min(consultas, 5)`, limitado a 3600 s;
   - outro status → `ERROR`;
   - exceção transitória → `WAIT_STATUS` com o mesmo backoff; exceção definitiva → `ERROR`.
3. **Emissões** (`processEmissaoBatch`), uma DPS por vez (ver abaixo).

### Processamento sequencial de DPS

A fila só envia uma nova DPS quando não há nenhum item em voo, ou seja, nenhum item `RUNNING` ou `WAIT_STATUS` (`QueueRepository::hasInFlightSequentialJob()`). Assim, a numeração da DPS segue em ordem e uma DPS pendente na API não é ultrapassada pela seguinte.

Para cada item `PENDING`, do mais antigo para o mais novo:

1. Passa para `RUNNING` e soma uma tentativa.
2. Se a nota já está `EMITIDA` com chave, marca `DONE` (`QUEUE_SKIP_ALREADY_EMITIDA`).
3. Se a nota ainda aguarda resultado, marca `WAIT_STATUS` e encerra o lote.
4. Se a fatura não é elegível, marca `DONE` com log `QUEUE_SKIP_*`. A fatura `Unpaid` só passa nos casos de [Enfileiramento manual de fatura Unpaid](#enfileiramento-manual-de-fatura-unpaid). Para os itens de origem `paga`, `manual` ou nula, a fila confere a elegibilidade (status, crédito, valor zero e gateway habilitado): gatilho, grupo e custom field foram avaliados no enfileiramento.

   O item de origem `gerada` com a fatura ainda `Unpaid` passa de novo pela política com o evento `GERADA`, com as mesmas regras do enfileiramento: gatilho, grupo, custom field, gateway habilitado e marcado em **Emitir ao gerar a fatura**, total, crédito, Mass Pay e Add Funds. Se a política negar, marca `DONE` com `QUEUE_SKIP_POLICY` (`queue_id`, fatura, evento `GERADA`, motivo, regra e gatilho). Se a fatura já está `Paid`, o item segue a regra da fatura paga, sem reavaliar a política da geração.
5. Chama `NfseService::emitir()` e decide:
   - `EMITIDA` com chave → `DONE` (`QUEUE_DONE`);
   - em processamento → `WAIT_STATUS` e encerra o lote;
   - `REJEITADA`/`ERRO` → `ERROR` (`QUEUE_ERROR`).
6. Exceção: se for definitiva (`QueueErrorClassifierService::isRetryable()` falso, por exemplo erro de validação ou E2404) ou se o item já tinha 5 tentativas antes desta → `ERROR`. Caso contrário → `PENDING` (`QUEUE_RETRY`). Nos dois casos o lote é encerrado.

### Ações manuais na tela da fila

- **Consultar agora** (`filaCheckNow`): só para itens `WAIT_STATUS`. Faz a consulta na hora e aplica as mesmas regras de `DONE`/`WAIT_STATUS`/`ERROR`. Ao concluir como `DONE`, dispara o envio automático de e-mail, como no lote. Fora dos itens da fila, o e-mail automático também sai pela emissão direta, pelas consultas do cron e pelo botão **Consultar Status**.
- **Reprocessar** (`filaRetry`, com confirmação): volta o item para `PENDING` com as tentativas zeradas e sem `last_error`, e ele roda no próximo ciclo com todas as tentativas automáticas de novo. Antes, grava o log `QUEUE_MANUAL_RETRY` com as tentativas e o erro anteriores e o admin. O contador de reemissão por E2404 da nota não é zerado. Permitido para `ERROR`, `PENDING` e `RUNNING` travado há mais de 15 minutos. No `RUNNING`, só com o lock do cron livre: se um lote estiver em andamento, responde "processamento em andamento, tente novamente em instantes". Em `WAIT_STATUS`, use **Consultar agora**. Bloqueado para `DONE` e `RESOLVIDO`, e para um `ERROR` cuja fatura já tem outro item ativo.
- **Processar agora** (`filaProcessNow`): roda `processBatch()` com o mesmo lock do cron. Se o cron estiver rodando, responde "processamento já em andamento".

A coluna de tentativas mostra "Tentativa X de 6": a primeira tentativa mais as 5 novas tentativas automáticas.

## Consulta de status

`NfseService::consultarStatus()` é chamada pelo botão **Consultar Status**, pela fila (`WAIT_STATUS`) e pelo cron:

```mermaid
flowchart TD
    A[consultarStatus] --> B{PROCESSANDO, sem chave<br/>e erro transitório?}
    B -- sim --> R[Reenvia a mesma DPS<br/>com o mesmo id_dps]
    B -- não --> C{tem chave_acesso?}
    C -- sim --> D[Consulta NFS-e pela chave]
    D --> D1[XML encontrado: salva XML<br/>e marca EMITIDA]
    C -- não --> E[Consulta DPS pelo id_dps]
    E --> E1[Chave encontrada: grava chave;<br/>XML vem na próxima consulta]
    E --> E2{E2404?}
    E2 -- sim, até 2 vezes --> R
    E2 -- não --> E3[ERRO]
```

- **Com chave**: consulta a NFS-e. Se vier o XML, salva, extrai número e competência e marca `EMITIDA` (ou mantém `CANCELADA`, se já estava).
- **Sem chave, com `id_dps`**: consulta a DPS. Se a API devolver a chave, ela é gravada. A nota fica `PROCESSANDO`, ou continua `EMITIDA` se já estava, e o XML vem na consulta seguinte, pela chave.
- **Erro transitório na consulta**: o status é preservado e o erro é limpo. Uma nota em `ERRO` volta para `PROCESSANDO`, para ser consultada de novo.
- **Outro erro**: `ERRO`. Se a nota já estava em `ERRO` com o mesmo código de erro da API, a mensagem anterior é mantida.
- As consultas que alteram a nota atualizam `last_status_checked_at`, usado pelo cron para priorizar as notas consultadas há mais tempo.
- A consulta grava `CONSULTA_NFSE` ou `CONSULTA_DPS`. Quando muda o status ou localiza a chave, grava também `CONSULTA_STATUS_ATUALIZADO`, com o status antes e depois. Isso não vai para as observações da fatura; a única exceção é a consulta que leva a nota para `EMITIDA`, que acrescenta lá a linha de emissão com o número e a chave salvos. Uma nota que já estava `EMITIDA` não ganha outra linha.

### Indisponibilidade da API (503 e timeout)

`QueueErrorClassifierService::isTransientApiOutage()` considera transitório o erro que contém `503`, `service unavailable`, `timeout`, `timed out`, `curl error 28`, `failed to connect`, `connection refused`, `connection reset`, `could not resolve host` ou `temporarily unavailable`.

1. Se o envio da DPS falha com um desses erros, a nota fica `PROCESSANDO` com o erro em `erro_api` (sem `REJEITADA`/`ERRO`), e o item da fila vai para `WAIT_STATUS`.
2. Na consulta seguinte, a nota `PROCESSANDO` sem chave e com erro transitório não é consultada na API: o módulo **reenvia a mesma emissão, com o mesmo `id_dps`** (log `RETRY_EMISSAO_TRANSIENT_OUTAGE`). Consultar a DPS nesse momento devolveria E2404, porque a API nunca a recebeu.
3. O reenvio repete o ciclo até a API responder.

### Reemissão controlada após E2404

O E2404 ("não foi gerada uma NFS-e com o identificador de DPS informado") aparece na consulta da DPS quando a API não tem aquela DPS. Nesse caso (`NfseService::attemptE2404SameDpsReemit()`):

- se a nota tem `id_dps` e `e2404_reemit_attempts` < 2, o módulo soma uma tentativa, mantém `PROCESSANDO` e reenvia a mesma DPS com o mesmo `id_dps` (logs `E2404_REEMIT_REQUEST` e `E2404_REEMIT_RESULT`);
- depois de 2 tentativas, o E2404 marca a nota como `ERRO`, e a fila trata o erro como definitivo;
- o contador volta a zero quando a nota é emitida, quando a chave é encontrada ou numa emissão nova.

## Cron

```mermaid
flowchart LR
    W[cron do WHMCS] -- AfterCronJob --> R[CronService::runFromWhmcsCron]
    C[php cron.php] --> S[CronService::run]
    R --> L{GET_LOCK<br/>banco.mod_opennfse_cron}
    S --> L
    L -- ocupado --> X[sai]
    L -- ok --> M{mesmo minuto da<br/>última execução?}
    M -- sim --> X
    M -- não --> P[processa]
```

A origem recomendada é o cron do WHMCS, pelo hook `AfterCronJob`. `cron.php` continua disponível para execução manual pela CLI. As duas origens passam pelos mesmos controles:

1. Com a [pausa do atualizador](#atualizador-embutido) ativa, sai sem fazer nada, nem as migrations. Fora da pausa, roda as migrations pendentes e sai se não houver configuração salva.
2. Tenta o lock MySQL `<banco>.mod_opennfse_cron` sem esperar (`CronLockService`). Se outro processo está com o lock, sai e grava o log `CRON_LOCK_BUSY`, no máximo um a cada 15 minutos (`cron_lock_busy_at` na configuração). Com o lock, processa primeiro os eventos de fatura guardados durante a pausa (`HookGate::replayPending()`, até 200 por ciclo), para que a emissão que eles enfileiram saia na mesma rodada. Grava `UPDATER_REPLAY` quando processa algum evento e `UPDATER_REPLAY_ERROR` se a etapa falhar, sem interromper o ciclo.
3. **Proteção por minuto**: compara `cron_last_minute_key` (formato `YmdHi`) com o minuto atual e sai se o cron já rodou neste minuto. Depois grava `cron_last_run_at`, `cron_last_source` (`whmcs_cron` ou `standalone`) e a chave do minuto.
4. Com `queue_enabled = 1`:
   - trata as conferências de criação pendentes (`GenerationCheckService::processPending()`, até 200; ver [Emissão automática na geração da fatura](#emissão-automática-na-geração-da-fatura)). Uma falha nessa etapa vai para o log `QUEUE_AUTO_CREATED_ERROR` e não interrompe o ciclo;
   - processa a fila (`processBatch(20)`);
   - consulta até 50 notas `PROCESSANDO` (as consultadas há mais tempo primeiro), pulando faturas com item ativo na fila para não haver consulta paralela da mesma nota. Exceção na consulta marca a nota como `ERRO` (log `CRON_ERROR`);
   - consulta até 50 notas `EMITIDA` sem chave para recuperar a chave, com a mesma exclusão.
5. Executa as novas tentativas vencidas do e-mail automático (`AutoEmailService::processRetries()`, até 20 por ciclo), com ou sem fila, para os clientes que recebem o e-mail automático (custom field do cliente ou, sem ele, `auto_send_nfse_email = 1`).
6. Faz a [conferência diferida do total](#conferência-diferida-do-total) dos alertas de NFS-e (`runAlertChecks()`), com a fila ligada ou não. Uma falha nessa etapa vai para o log `NFSE_ALERTA_ERRO` e não interrompe o ciclo.
7. Verifica atualização do módulo se a última checagem tiver mais de 24 h (`UpdateCheckService`, ver [Atualizador embutido](#atualizador-embutido)).
8. Limpa logs e itens `DONE`/`RESOLVIDO` da fila conforme a retenção configurada.
9. Libera o lock. Falhas são registradas como `CRON_ERROR` (ou `CRON_HOOK_ERROR`, quando vêm do hook).

### Locks

Todos são `GET_LOCK` do MySQL com o nome prefixado pelo banco atual (`DATABASE()`), para que duas instalações no mesmo servidor não disputem o mesmo lock. Se o nome passar de 64 caracteres, o banco é trocado por um hash curto.

| Lock | Quem usa | Espera |
|---|---|---|
| `<banco>.mod_opennfse_cron` | cron (`CronService`) e **Processar agora** | não espera |
| `<banco>.opennfse_inv_<fatura>` | `NfseService::emitir()`, `QueueService::enqueueEmit()` e **Reprocessar** | até 5 s |

O cron segura o lock do cron e, dentro do lote, cada emissão pega também o lock da fatura. Isso exige MySQL 5.7.5+ ou MariaDB 10.0.2+, que aceitam vários locks por sessão (`CronLockService::supportsMultipleLocks()`, pela `VERSION()`, lida uma vez por request). Em versões anteriores, um `GET_LOCK` novo soltaria o lock do cron. Por isso, quando o processo já tem um lock, o lock da fatura não é pedido, e o lock do cron segue garantindo a exclusão do lote.

## Envio de XML e PDF por e-mail

`InvoiceEmailService::sendToClient()` exige nota `EMITIDA` com XML. Gera o PDF do DANFS-e na hora, monta assunto e corpo (`EmailTemplateService`) e envia ao e-mail do cliente com o XML e o PDF anexados. O resultado, sucesso ou falha com o motivo, vai só para os logs (`EMAIL_NFSE_*`), não para as observações da fatura.

Os anexos são montados pelo próprio `InvoiceEmailService`, a partir do XML salvo da nota e do PDF gerado:

1. **`whmcs_provider`**: quando o WHMCS tem um módulo de e-mail configurado (`modules/mail/`), a mensagem é enviada por ele, com o XML e o PDF anexados em memória.
2. **`sendmessage`**: se o provedor não estiver disponível, o envio usa o `sendmessage()` do WHMCS com o template próprio do módulo e os anexos nativos (o arquivo XML da nota e um arquivo temporário com o PDF).

O transporte usado fica nos logs `EMAIL_NFSE_*`.

### Localização do XML para PDF e e-mail

O XML vem do `xml_path` da nota, resolvido por `StorageService::resolveAbsolutePath()` dentro de `attachments/nfse/`. Na geração do PDF (`DanfsePdfService`), se o `xml_path` salvo não resolver, `StorageService::findLatestXmlAbsolutePath()` procura o XML da própria fatura:

- só considera arquivos cujo nome contém o ID exato da fatura;
- só aceita o XML cujo conteúdo confere com a nota (chave de acesso e/ou número da NFS-e) e ignora os candidatos que não puderem ser conferidos;
- sem chave nem número na nota, não há fallback.

Quando encontra o arquivo, o `xml_path` da nota é regravado com o caminho correto.

Pontos de disparo:

- **Manual, pelo admin**: botão **Enviar por e-mail** na fatura (action `sendEmail`).
- **Manual, pelo cliente**: botão na fatura e na lista da área do cliente.
- **Automático**: com `auto_send_nfse_email = 1` ou com o custom field do cliente em "Enviar automaticamente", uma vez por nota. Ver [Envio automático](#envio-automático).

### Envio automático

O ponto único de disparo é `AutoEmailService::onNotaEmitida()`, chamado pelo `NfseService` sempre que a nota **passa** a `EMITIDA` com chave de acesso (`AutomaticEmailPolicy::isEmissionTransition()`):

- emissão pela fila ou direta, com a fila desligada (`emitir()`, depois de liberar o lock da fatura);
- consulta que conclui uma nota `PROCESSANDO` ou recupera a chave de uma nota `EMITIDA` sem chave (`consultarStatus()`), seja pela fila (`WAIT_STATUS` e **Consultar agora**), pelo cron fora da fila ou pelo botão **Consultar Status**.

Consultar de novo uma nota que já estava `EMITIDA` com a mesma chave não dispara nada.

O encadeamento fica em `AutoEmailTrigger`. A transição é avaliada ao fim da emissão ou da consulta, **também quando ela termina com exceção**: se a nota já foi gravada como `EMITIDA` e uma escrita seguinte falha (histórico fiscal, log, resolução de itens da fila), o e-mail sai mesmo assim e a exceção segue normalmente. Quando a consulta reenvia a DPS por `emitir()` (indisponibilidade da API ou E2404), quem dispara é a emissão, uma única vez.

Rede de segurança na fila: quando um item encontra a nota já `EMITIDA` com chave (`QUEUE_SKIP_ALREADY_EMITIDA`), a fila chama `onNotaEmitida()` de novo. Se o e-mail dessa chave ainda não saiu, ele sai agora. Se já saiu, o claim não tem efeito e nada é registrado, porque esse é o resultado esperado ali.

Itens enfileirados na **geração** da fatura são emitidos antes do pagamento, e o e-mail automático sai nesse momento, com a NFS-e acompanhando a cobrança. É o comportamento desejado para quem emite na geração.

O controle é por nota, pela chave de acesso. `NotaRepository::claimAutomaticEmail()` faz um `UPDATE` condicional que só tem efeito se a nota está `EMITIDA` com essa chave e se `email_automatico_chave` ainda não é essa chave. Só o processo que conseguir essa atualização envia, e ele grava a chave em `email_automatico_chave`. Com isso:

- a mesma chave nunca recebe dois e-mails automáticos;
- a reemissão depois de um cancelamento gera chave nova e, portanto, um e-mail novo.

O resultado fica em `email_automatico_status` (`PROCESSANDO`, `ENVIADO` ou `FALHOU`). Uma falha de e-mail nunca interrompe a emissão nem altera o status da fila.

#### E-mail automático por cliente

Com `auto_email_customfield_id` configurado, o custom field do cliente vale antes de `auto_send_nfse_email` (`AutomaticEmailPolicy::decide()`). O campo é do tipo Drop Down, marcado como Admin Only. O nome sugerido é "Enviar NFS-e por e-mail", mas pode ser outro: o addon identifica o campo pelo id. Só as opções precisam ser exatas:

```
Não configurado,Enviar automaticamente,Não enviar automaticamente
```

| Valor do cliente | Efeito |
|---|---|
| `Não configurado` ou vazio | Segue `auto_send_nfse_email`. |
| `Enviar automaticamente` | Envia, mesmo com `auto_send_nfse_email = 0`. |
| `Não enviar automaticamente` | Não envia, mesmo com `auto_send_nfse_email = 1`. |
| Outro valor | Segue `auto_send_nfse_email` e registra `EMAIL_NFSE_AUTO_WARNING`. |

- A comparação ignora maiúsculas, acentos e espaços extras, como na emissão automática.
- Campo apagado no WHMCS: todos seguem `auto_send_nfse_email`, sem log, e a seção **E-mail ao cliente** das Configurações mostra um aviso.
- Falha ao ler o campo do cliente: o e-mail **não** sai, porque o cliente pode estar em "Não enviar automaticamente". A falha conta como tentativa, vira `EMAIL_NFSE_AUTO_ERROR` e o cron decide de novo na próxima tentativa. A emissão não é afetada.
- O envio manual não depende deste campo. PDF e XML vão sempre juntos.

Logs:

| Log | Quando |
|---|---|
| `EMAIL_NFSE_AUTO_SENT` | E-mail enviado (com a chave e o número da tentativa). |
| `EMAIL_NFSE_AUTO_WARNING` | Valor desconhecido no custom field do cliente; vale a configuração global. O valor não é gravado no log. |
| `EMAIL_NFSE_AUTO_ERROR` | Falha no envio ou na leitura do custom field do cliente, com a próxima tentativa (`proxima_tentativa_at`) ou `null` quando as tentativas acabaram. A falha não vai para as observações da fatura. |
| `EMAIL_NFSE_AUTO_SKIPPED` | Disparo não enviado com o envio automático ligado, ou impedido pelo custom field do cliente. O campo `motivo` traz `ja_enviado_para_chave`, `nota_nao_emitida`, `nota_sem_chave` ou `cliente_nao_recebe`. Só é gravado quando a nota passa a `EMITIDA` (ou quando uma nova tentativa é cancelada pela regra do cliente), nunca a cada consulta, e não é gravado com `ja_enviado_para_chave` na rede de segurança da fila. Para quem segue a global com `auto_send_nfse_email = 0`, nada é enviado e nada é registrado. |

**Novas tentativas**: depois de uma falha, o módulo agenda até 3 novas tentativas, 15 minutos, 1 hora e 6 horas depois da falha anterior (`email_automatico_tentativas` e `email_automatico_proxima_tentativa_at`; regras em `AutomaticEmailPolicy`). Elas são executadas pelo cron, sob o lock do cron, com um claim próprio (`claimAutomaticEmailRetry()`) que exige a falha da chave atual e a tentativa vencida. Se a última tentativa falhar, a nota fica com `FALHOU` e as notas da fatura indicam o envio manual. Para quem segue a global com `auto_send_nfse_email = 0`, as tentativas pendentes ficam paradas. Com o cliente em "Não enviar automaticamente", a tentativa pendente é cancelada (`EMAIL_NFSE_AUTO_SKIPPED`). Nenhum dos dois casos conta no limite de 20 por ciclo: o cron segue para as próximas notas vencidas, e as de outros clientes não ficam travadas. A nota que deixa de estar `EMITIDA` ou ganha chave nova não recebe a tentativa pendente da chave anterior.

O envio manual (admin ou cliente) continua disponível a qualquer momento. Quando ele dá certo, a nova tentativa automática pendente da mesma chave é cancelada, para o cliente não receber o e-mail duas vezes.

**Atualização para a v0.1.25**: a migration `043` grava a chave atual em `email_automatico_chave` nas notas que já tinham passado pelo envio automático (`email_automatico_processado_at` preenchido). Assim, nenhum e-mail antigo é reenviado depois da atualização. O `UPDATE` só alcança linhas com `email_automatico_chave` `NULL`, por isso repeti-lo não altera nada. Nas notas antigas sem chave, a migration grava `''`, e a primeira chave real libera o e-mail.

## Cancelamento

Botão **Cancelar NFS-e** na fatura → formulário (`cancelForm`) → `cancel` (`POST`) → `NfseService::cancelarNfse()`:

1. Exige nota `EMITIDA` com chave de acesso e CNPJ do emissor válido.
2. Código do motivo (`cMotivo`): `1`, `2` ou `9` (o valor `3` é convertido para `9`).
3. `xMotivo` é composto como "motivo - descrição" e precisa ter de 15 a 255 caracteres. `xDesc` é fixo: "Cancelamento de NFS-e".
4. Monta o evento `101101` (`PedRegEventoData`), registra `CANCELAMENTO_REQUEST` e envia pela SDK.
5. **Sucesso**: salva o XML do evento como `cancelamento_nfse_...xml`, marca `CANCELADA`, grava `cancelado_em`, os dados do motivo e o histórico fiscal, e anota na fatura.
6. **Falha**: grava o erro em `cancel_erro` e mantém o status da nota.

### Cancelamento de XML órfão

No relatório **Auditoria XML**, um XML de NFS-e salvo em disco mas sem vínculo com a nota atual da fatura pode ser cancelado (`cancelOrphanXml` → `NfseService::cancelarNfseOrfaPorXmlPath()`). A chave vem do XML ou, se faltar, da consulta da DPS. O módulo recusa o cancelamento se o histórico fiscal já tiver cancelamento para aquela chave. O resultado vai para o histórico fiscal e para as observações da fatura, com a chave da nota órfã, sem alterar a nota atual.

## Alertas de NFS-e

Uma NFS-e pode ficar emitida para uma fatura que depois é cancelada, estornada (total ou parcialmente), revertida, reaberta ou alterada, ou que é quitada só com crédito. Nesses casos o módulo abre um **alerta** para revisão manual, em `mod_opennfse_alertas` (`AlertService`). O alerta não cancela a nota, não bloqueia emissão e não interrompe o fluxo do WHMCS. O cancelamento da NFS-e, quando cabível, continua manual, pelo [Cancelamento](#cancelamento), dentro do prazo do município.

### Quando um alerta é aberto

Os hooks ficam em `InvoiceAlertHook`, e as decisões em `InvoiceAlertPolicy`, sem acesso ao banco. Todos leem a nota atual da fatura em `mod_opennfse_notas` e só seguem se ela está `EMITIDA`. Nota `CANCELADA`, `PROCESSANDO`, `ERRO` ou `REJEITADA`, ou fatura sem nota, não geram alerta.

| Tipo | Hook do WHMCS | Condição |
|---|---|---|
| `FATURA_CANCELADA_COM_NFSE` | `InvoiceCancelled` | Fatura cancelada com a nota emitida. |
| `FATURA_ESTORNADA_COM_NFSE` | `InvoiceRefunded` | Fatura estornada com a nota emitida. |
| `FATURA_ESTORNADA_COM_NFSE` | `AddTransaction` | Transação de saída registrada na fatura com a nota emitida (`amountout` maior que zero ou `refundid` preenchido): estorno total ou parcial e reversão de pagamento. |
| `FATURA_REABERTA_COM_NFSE` | `InvoiceUnpaid` | Fatura voltou para `Unpaid` e tem pagamento registrado (soma de `amountin` menos `amountout` em `tblaccounts`, por `WhmcsInvoiceRepository::sumPayments()`) ou crédito aplicado. Fatura que nunca teve pagamento nem crédito não gera alerta. |
| `FATURA_ALTERADA_COM_NFSE` | `UpdateInvoiceTotal`, `AddInvoiceLateFee` e `InvoiceSplit`, conferido no cron | O valor cobrado da fatura (o mesmo usado no `vServ` da DPS) passa a diferir em 1 centavo ou mais do `vServ` da nota. Fatura quitada só com crédito não entra nessa conferência. Ver [Conferência diferida do total](#conferência-diferida-do-total). |
| `CREDITO_APOS_EMISSAO` | `InvoicePaid` (prioridade 2) | Fatura `Paid` quitada só com crédito que já tem a nota `EMITIDA` quando o hook roda. Não há comparação de datas: a emissão automática ao pagar só enfileira a nota (ver [Emissão automática ao pagar](#emissão-automática-ao-pagar)), então uma nota que já está `EMITIDA` no `InvoicePaid` foi emitida antes desse pagamento. Não abre quando a fatura foi quitada com crédito por uma fatura de Mass Pay já paga (item `type = 'Invoice'` com `relid` = fatura), porque a nota da agregadora exclui as faturas originais que já têm nota (ver [Mass Pay](#mass-pay)). É uma proteção para a quitação das filhas por crédito; no WHMCS 9 (ambiente de testes), as filhas são quitadas como pagamento normal. Esse caso grava o log `ALERT_SKIP_MASS_PAY_CHILD` com a fatura e a agregadora. A agregadora só é procurada quando a fatura tem nota emitida e foi paga só com crédito. |

O `AddTransaction` cobre o que o `InvoiceRefunded` não vê: o estorno parcial, em que a fatura não muda para `Refunded`, e a reversão de pagamento (chargeback de Stripe, PayPal ou GoCardless, ou reversão manual), que no WHMCS 8.13 leva a fatura para `Collections`. Não há hook próprio para a mudança de status para `Collections`, então o sinal é a transação de saída que o WHMCS registra na reversão. Transações de entrada (pagamentos comuns) saem antes de qualquer consulta. A fatura vem do parâmetro `invoiceid` ou da grafia `invocieid`, que aparece na documentação do WHMCS (`InvoiceAlertPolicy::transactionInvoiceId()`). Os detalhes do alerta trazem o valor da saída e, quando existem, o gateway e o ID da transação. O tipo é o mesmo do `InvoiceRefunded`, com o rótulo "Estorno ou reversão com NFS-e": num estorno total os dois hooks disparam, e a [idempotência](#idempotência) mantém um único alerta aberto. A fatura em `Collections` também aparece no relatório [NFS-e de faturas não pagas](#nfs-e-de-faturas-não-pagas).

O `InvoiceUnpaid` é o único hook do WHMCS para a volta de `Paid` a `Unpaid`, e ele pode disparar só pelos botões **Mark Unpaid** e **Mark Cancelled**, sem disparar quando o status é trocado pelo seletor de status da fatura. Nesse caso não há alerta, mas a nota aparece no relatório [NFS-e de faturas não pagas](#nfs-e-de-faturas-não-pagas), que lê o status atual da fatura.

Qualquer exceção nos hooks de alerta vai só para o log `NFSE_ALERTA_ERRO`, com a fatura e o hook.

### Conferência diferida do total

O total da fatura muda pelo `UpdateInvoiceTotal` e também pelo `AddInvoiceLateFee` (multa por atraso, parâmetro `invoiceid`) e pelo `InvoiceSplit` (divisão da fatura, parâmetros `originalinvoiceid` e `newinvoiceid`), que não passam necessariamente pelo `UpdateInvoiceTotal`. Os três pedem a mesma conferência: o `AddInvoiceLateFee` para a fatura da multa, e o `InvoiceSplit` para a original e para a nova (`InvoiceAlertPolicy::deferredCheckInvoiceIds()`).

Nenhum desses hooks compara valores na hora. Quando a fatura tem nota `EMITIDA`, o hook só registra um pedido de conferência em `mod_opennfse_alerta_checks` (`AlertCheckService::request()`): uma linha por fatura, e um pedido novo da mesma fatura só atualiza o `solicitado_em`. Fatura sem nota emitida não grava nada. Se a tabela ainda não existir, o serviço roda o migrator e tenta de novo.

A cada ciclo do [cron](#cron), sob o lock do cron e com a fila ligada ou não, `AlertCheckService::processDue()`:

1. lê até 200 pedidos com 30 s ou mais, dos mais antigos para os mais novos;
2. reivindica cada pedido apagando a linha com o mesmo `solicitado_em` que foi lido. Se a fatura foi alterada de novo nesse meio-tempo, o `solicitado_em` mudou, o pedido não é reivindicado e fica para o próximo ciclo. Se outro processo já apagou a linha, o pedido é pulado;
3. roda `InvoiceAlertHook::checkTotalNow()`, que relê a nota, confirma que ela continua `EMITIDA` e compara o total já gravado da fatura com o `vServ` da nota.

Como a comparação usa o total já gravado, o resultado não depende de o hook rodar antes ou depois de o WHMCS salvar o total novo.

Na fatura de Mass Pay, a comparação usa o valor que a nota deve ter (`NfseValueResolver::resolve()`): o total sem os itens das faturas originais que já têm NFS-e própria (`EMITIDA` ou `PROCESSANDO`). Assim, a nota parcial da agregadora não abre o alerta só por ser menor que o total, mas uma multa ou outro item novo abre. Na fatura comum, a comparação continua com o total cobrado.

O valor da nota vem do `vServ` do XML salvo (`NfseXmlExtractor::extractValorServico()`). O XML é localizado pelo `xml_path` da nota ou, se ele não resolver, por `StorageService::findLatestXmlAbsolutePath()` (ver [Localização do XML](#localização-do-xml-para-pdf-e-e-mail)), com limite de 5 MB. Sem o valor, não há alerta, e o log `NFSE_ALERTA_SEM_VALOR` registra que a alteração não foi conferida. Erros na conferência vão para o log `NFSE_ALERTA_ERRO`, com o hook `UpdateInvoiceTotal/cron` ou a origem `conferencia_diferida`.

### Idempotência

Cada alerta aberto guarda em `chave_aberto` o `sha1(invoiceid|tipo|chave_acesso)`, com índice único. `AlertService::raise()` não abre um segundo alerta igual enquanto o primeiro estiver aberto. Se outro pedido gravar o mesmo alerta no mesmo instante, o erro de chave duplicada é ignorado. Ao resolver, `chave_aberto` volta a `NULL`, e o mesmo evento pode abrir um alerta novo depois.

Se a tabela `mod_opennfse_alertas` ainda não existir na hora de gravar, o `AlertService` roda o migrator e tenta de novo uma vez.

### Onde o alerta aparece

- **Dashboard**: item **N alertas de NFS-e abertos** na barra de saúde, com o total de alertas abertos de qualquer período. O link "Ver alertas" leva à lista. Sem alerta aberto, o item não aparece.
- **Lista de alertas** (action `alertas`, `AlertasController`): filtros por situação (abertos, que é o padrão, resolvidos ou todos), tipo e fatura, com até 500 alertas, do mais novo para o mais antigo. Quando há mais alertas que isso, a lista avisa "Exibindo os 500 alertas mais recentes. Use os filtros para ver os demais.". Mostra data, fatura e status dela, cliente, número e chave da NFS-e, tipo, detalhes e, nos resolvidos, quando e por quem. Se a nota atual da fatura não é mais a do alerta, a linha avisa "A nota atual da fatura é outra.". Se é a mesma nota, mas fora de `EMITIDA`, mostra o status atual.
- **Log**: `NFSE_ALERTA_CRIADO` na abertura e `NFSE_ALERTA_RESOLVIDO` na resolução, com o admin. O alerta não vai para as observações da fatura, que o cliente vê.

### Como resolver

Na lista de alertas, cada alerta aberto tem duas ações:

- **Cancelar NFS-e**: atalho para o formulário de cancelamento existente (`cancelForm`), exibido quando a nota do alerta ainda é a nota atual da fatura e está `EMITIDA` com chave. O cancelamento segue o fluxo normal e não fecha o alerta.
- **Marcar como resolvido** (`alertaResolver`, `POST` com token CSRF e confirmação): grava `resolvido_em` e `resolvido_por` (o `adminid` da sessão), limpa `chave_aberto`, registra o log e volta à lista com os mesmos filtros. Um alerta já resolvido não é alterado de novo.

## Área do cliente

- **Menu**: item **Notas Fiscais** no menu Billing (`index.php?m=OpenNfse`). Lista até 50 notas `EMITIDA` com XML das faturas do cliente logado, com aviso configurável no topo (`client_area_notice_*`).
- **Fatura**: o hook `ClientAreaPageViewInvoice` mostra o resumo só quando a nota da fatura está `EMITIDA`, a mesma regra da lista: número, data de emissão, chave e, com XML, os botões de XML, PDF e e-mail. Com qualquer outro status (`PROCESSANDO`, `ERRO`, `REJEITADA`, `CANCELADA`), a fatura não mostra nada da NFS-e.
- **Ações** (`downloadXml`, `downloadPdf`, `sendEmail`): só por `POST`, com token CSRF e conferindo se a fatura pertence ao cliente logado. Download exige nota `EMITIDA`.

## Navegação do admin

Todas as telas do addon (Dashboard, Fila, Relatórios, Configurações e as telas internas, como alertas e cancelamento) começam com a mesma barra (`Views\AdminNav`, impressa por `AdminHelpersTrait::renderTabs()`):

- à esquerda, o logo e "OpenNfse" e, depois de um divisor, o título da tela (o `h1` da página) com o subtítulo na mesma linha: "Visão geral · Operação fiscal de Novembro 2026", "Fila · Itens de emissão e consulta", "Relatórios · Notas, cancelamentos e exportações", "Configurações · Certificado, prestador e processamento"; as telas internas (alertas, cancelamento, logs) têm título próprio. Em espaço curto, o texto termina em reticências, e o texto inteiro fica na dica (title);
- o estado da fila, com link para a Fila: "Fila: vazia", "Fila: 1 pendente", "Fila: 3 pendentes" ou, com erro em aberto, "Fila: 2 com erro · 3 pendentes". O ponto fica vermelho com erro em aberto (`ERROR`) ou com o cron parado ou nunca executado (mesmas regras do card Fila agora) e verde nos demais casos. Vem de `QueueRepository::currentSnapshot()`, uma consulta por tela; se ela falhar, o estado não aparece e a tela segue normal;
- a pílula da versão: com versão nova, "v1.0.0 → 1.0.1 disponível", com link para **Configurações > Atualizações**.
- por último, presas à direita, as abas **Dashboard**, **Fila**, **Relatórios** e **Configurações**, com ícone, separadas do estado da fila e da versão por um divisor; a aba da tela aberta fica destacada. Como vêm por último, ficam no mesmo lugar em todas as telas, qualquer que seja o tamanho do título.

Em tela estreita (barra com menos de 1100px), o subtítulo some primeiro; abaixo de 900px, as abas descem para a linha de baixo, alinhadas à direita, e marca, título e estado da fila ficam na primeira. Não há linha de título separada: depois da barra vem o conteúdo da tela. Nas telas do addon, o título "OpenNfse" que o WHMCS imprime acima do conteúdo fica escondido: o hook `AdminAreaHeadOutput` acrescenta `<style>#contentarea > div > h1:first-of-type{display:none}</style>` só em `addonmodules.php?module=OpenNfse` (`AdminNav::moduleTitleStyle`).

## Dashboard

Em **Addons > OpenNfse > Dashboard** (`AdminController::showDashboard()`, HTML em `src/Views/Dashboard/`). De cima para baixo:

- **Barra de saúde**: "Operação em dia" quando erros, pendentes, rejeitadas, aguardando status e faturas pagas sem nota estão em zero. Senão, um item lista só os contadores acima de zero (crítico quando há erro ou rejeitada), cada um com link próprio, sempre no período:
  - erros → **Relatórios > Falhas**;
  - rejeitadas → **Relatórios > Emitidas** com `status=REJEITADA`;
  - pendentes → **Fila**;
  - aguardando status → **Fila** com `status=WAIT_STATUS`.

  Os contadores não repetem a mesma nota: erros = `com_erro_periodo` − `rejeitadas` e pendentes = `pendentes` − `aguardando_status` (as métricas de `dashboardOverview` já incluem umas nas outras). Faturas pagas sem nota têm item próprio, com link para a auditoria. Também aparecem o certificado vencido ou com 30 dias ou menos, o certificado não configurado ou ilegível (aviso com link para **Configurações > Ambiente**), o custom field apagado, os alertas abertos e o cron parado: item crítico "Cron parado há X min" quando a última execução tem mais de 10 minutos (`DashboardQueue::CRON_STALE_MINUTES`), ou "Cron nunca executado", com link para **Configurações > Processamento Automático**.
- **Indicadores e Fila agora**, numa barra única: um card só, com os indicadores do período à esquerda (cerca de 3/4) e a **Fila agora** à direita (1/4, fundo cinza-claro), os dois com a mesma altura. As larguras contam a área da Dashboard, e não a janela (o menu lateral do WHMCS também conta).
  - no cabeçalho, "No período" e as ferramentas do período, compactas: seta para o mês anterior, o rótulo ("Novembro 2026", o mesmo do título na barra, ou o intervalo quando o período não é um mês inteiro), seta para o mês seguinte (desativada quando o mês ainda não começou) e os chips **Hoje**, **7 dias** e **Personalizado** (data inicial e final, num painel que abre sobre a página). O título da Dashboard fica na barra de navegação ("Visão geral · Operação fiscal de Novembro 2026"), e a validade do certificado vai só na dica do título. Abaixo, os 6 indicadores: emitidas, valor emitido, canceladas, taxa de sucesso, processadas e XMLs armazenados. Com a área a partir de 1840px, ficam lado a lado a 24px; de 1640px a 1839px, lado a lado a 22px; abaixo de 1640px, em 2 linhas de 3, a 24px, para caber um valor como R$ 1.258.700,87.
  - **Fila agora** (estado atual, fora do filtro de período; o título traz essa dica ao passar o mouse):
    - no cabeçalho, só um ponto verde (cron em dia) ou vermelho (cron parado ou nunca executado), o título e o botão **Processar agora**, que envia o mesmo POST da Fila (`filaProcessNow`, com o token) e volta para a Fila;
    - uma grade 2x2 com Pendentes (`PENDING`), Processando (`RUNNING`), Aguard. status (`WAIT_STATUS`) e Com erro (`ERROR`, o erro ainda não resolvido; o resolvido vira `RESOLVIDO`), com o número à direita. Cada linha abre a **Fila** filtrada pelo status, desde 01/01/2000, porque a Fila sem datas mostra só os últimos 7 dias. Zero aparece esmaecido; Com erro acima de zero aparece em vermelho;
    - no rodapé, preso à base do painel: à esquerda, "Cron há 1 min · mais antigo há 12 min" (só "Cron há 1 min" quando não há pendentes; o cron fica vermelho quando parado, e a frase completa, com a origem WHMCS ou CLI, aparece ao passar o mouse); à direita, o link **Abrir fila**. A última execução vem de `cron_last_run_at` e `cron_last_source`, gravados pelo `CronService`.

    Abaixo de 1000px de área, a Fila agora desce para baixo dos indicadores, dentro do mesmo card. Os dados vêm de uma consulta só (`QueueRepository::currentSnapshot`: `status`, `COUNT(*)` e `MIN(created_at)` agrupados por status).
- **Emissões por dia, Média por dia da semana e Linha do tempo**, numa linha de três cards compactos (cerca de 1,05 / 0,75 / 1,5 da largura, com a mesma altura). Com a área da Dashboard abaixo de 1100px, calendário e média ficam lado a lado e a linha do tempo desce, em largura total; abaixo de 700px, os três se empilham.
  - **Emissões por dia**: calendário de calor do período, em semanas de domingo a sábado (cabeçalho com as iniciais D S T Q Q S S), células baixas com o dia e o número de emitidas. Canceladas e erros do dia aparecem como pontos no canto da célula; os números exatos ficam na dica e no rótulo acessível ("05/11: 12 emitidas, 2 canceladas, 1 erro"). Faixas fixas: 0–7, 8–13, 14–18, 19–23 e 24 ou mais. Cada dia é um botão: clicar (ou Enter/Espaço) filtra a atividade recente (`dia=`).
  - **Média por dia da semana**: sete colunas verticais (valor, barra e nome), fim de semana em azul mais claro, "—" no dia da semana sem dias no período. A média e o resumo do calendário contam só os dias até hoje.
  - **Linha do tempo**: um gráfico só, com as três séries na mesma escala (o maior valor do período arredondado para cima em múltiplo de 5) e linhas de grade em 0, na metade e no máximo. Por dia, a barra larga é o total emitido (fim de semana mais claro) e, na frente dela, duas barras finas mostram canceladas e erros (incl. resolvidos). Qualquer valor acima de zero tem altura mínima, para não sumir. Hoje fica com contorno; os dias que ainda não chegaram têm só um marcador plano e a data esmaecida. A dica de cada dia mostra os três números; o cabeçalho traz os totais. Em período longo (mais de 62 dias), o gráfico ganha rolagem horizontal.
  - Abaixo da linha, uma legenda: faixas de calor, canceladas, erros (incl. resolvidos) e "Clique num dia para filtrar a atividade recente".
- **Atividade recente**: até 10 eventos (emissões, cancelamentos e erros), do mais novo para o mais antigo, com filtros Tudo, Emitidas, Canceladas e Erros e link para o relatório completo. Cada fatura aparece com um erro só, o mais recente (a mesma fatura pode vir da nota e da fila).

Parâmetros da URL (`action=dashboard`):

| Parâmetro | Valores | Uso |
|---|---|---|
| `periodo` | `hoje`, `7_dias`, `mes_atual` (padrão), `mes_anterior`, `personalizado` | Período da tela. |
| `data_inicial`, `data_final` | `AAAA-MM-DD` | Com `periodo=personalizado`. As setas de mês usam o primeiro e o último dia do mês. Data inválida ou fora dos anos 2000–2100 vira o mês atual; datas invertidas são trocadas. No máximo 366 dias: num intervalo maior, o início passa a ser a data final menos 365 dias. |
| `dia` | `AAAA-MM-DD` dentro do período | Clique num dia do calendário: a atividade recente mostra só esse dia. Clicar de novo no mesmo dia tira o filtro. Valor inválido ou fora do período é ignorado. |
| `feed` | `tudo` (padrão), `emitidas`, `canceladas`, `erros` | Filtro da atividade recente. |

A seta para trás vai ao mês anterior; a seta para frente, ao mês seguinte. Num período que não é um mês inteiro (Hoje, 7 dias, personalizado), a seta para trás vai ao mês antes do mês da data final, e a seta para frente, ao mês inteiro da data final. A seta para frente fica desativada quando o mês ainda não começou.

A tela não faz consulta por dia: usa `dashboardOverview`, `dashboardDailySeries`, as três listas recentes (`dashboardRecentEmitidas`, `dashboardRecentCancelamentos`, `dashboardRecentIssues`) e, para a Fila agora, `QueueRepository::currentSnapshot`. Com `dia`, as listas recentes rodam só nesse dia, e os contadores dos filtros vêm da série diária.

## Relatórios

Em **Addons > OpenNfse > Relatórios** (`ReportsController`), por abas:

- **NFS-e Emitidas**: notas emitidas e canceladas no período, com totais, ações por nota (consultar, reemitir, cancelar) e ZIP dos XMLs. A lista e os totais mostram a situação atual de cada fatura (`mod_opennfse_notas`); numa fatura reemitida, aparece só a nota nova. O ZIP por competência parte do histórico fiscal, com um documento por chave de acesso, na mesma janela de datas e com os mesmos filtros: chave com cancelamento (registro `CANCELAMENTO` com `cancelado_em`) vai para `Canceladas/` com o XML da nota e o do cancelamento; as demais vão para `Emitidas/` ou `Emitidas para Estrangeiros/` (país do cliente diferente de `BR`), só com o XML da nota. Linhas da tabela atual cuja chave não está no histórico em data nenhuma, e as sem chave, completam o ZIP. No histórico, a data de referência é `emitida_em`, depois `competencia`, depois a da linha atual da mesma chave e, por último, a data de gravação do registro.
- **Falhas**.
- **Cancelamentos**: cancelamentos do período pela data do cancelamento, a partir dos registros de cancelamento do histórico fiscal e das linhas atuais com `cancelado_em`, sem repetir a chave. A nota cancelada e depois substituída por reemissão continua na lista, no CSV e no ZIP. Os indicadores e a lista de cancelamentos recentes do painel somam os registros `CANCELAMENTO` do histórico com as linhas atuais com `cancelado_em` cuja chave não tem cancelamento no histórico.
- **Auditoria Emissão**: faturas pagas em gateways ativos que não geraram NFS-e nem entraram na fila.
- **NFS-e de faturas não pagas**: notas `EMITIDA` de faturas não pagas ou pagas depois da emissão (ver [abaixo](#nfs-e-de-faturas-não-pagas)).
- **Auditoria XML**: compara a pasta mensal de XMLs com o `xml_path` das notas para achar órfãos e referências inconsistentes.
- **Auditoria DPS > API**: confere na API as DPS da competência e procura lacunas na sequência (`DpsApiAuditService`, processada em lotes).
- **Auditoria API** (distribuição por NSU, `ApiAuditService`): a tela existe no `ReportsController`, mas a aba `auditoria_api` não está na lista de abas do relatório, e uma URL com `tab=auditoria_api` abre **NFS-e Emitidas**.
- **Histórico Fiscal**: emissões, cancelamentos e snapshots de cada fatura ao longo do tempo.
- **Logs**: logs técnicos com visualização detalhada (`logView`).

Exportação CSV disponível para as abas Emitidas, Falhas, Cancelamentos, Auditoria Emissão, NFS-e de faturas não pagas e Logs (`relatoriosExport`), e ZIP de XMLs pelas abas Emitidas e Cancelamentos (`relatoriosExportZip`).

### NFS-e de faturas não pagas

Aba `nfse_nao_pagas` (`NfseNaoPagasReportController`, com as consultas em `UnpaidNfseReportRepository`). Lista as notas `EMITIDA` em duas situações:

- **Fatura não paga**: a fatura está em qualquer status diferente de `Paid` (`Unpaid`, `Cancelled`, `Refunded`, `Collections` etc.);
- **Paga após a emissão**: a fatura está `Paid`, e o `datepaid` é posterior ao `emitida_em` da nota.

Na situação **Paga após a emissão**, as duas datas são levadas ao mesmo fuso antes de comparar. O `emitida_em` vem do `dhEmi` do XML, no horário de Brasília (UTC-03:00, sem horário de verão), e o `datepaid` fica no fuso do PHP do servidor. A consulta desloca o `emitida_em` para o fuso do servidor: `i.datepaid > DATE_ADD(n.emitida_em, INTERVAL <deslocamento> SECOND)`, em que o deslocamento é o offset atual do servidor em segundos mais 10.800 (`BrasiliaTime::shiftToServerSeconds()`). Num servidor em UTC, por exemplo, o deslocamento é de 3 h. O filtro de período continua sobre o `emitida_em`, sem deslocamento.

Filtros: período de emissão (**Emitida de** e **Emitida até**, sobre `emitida_em`), situação (todas, fatura não paga ou paga após a emissão) e cliente (ID ou parte do nome, do sobrenome ou da empresa). A tela mostra até 500 notas, da emissão mais recente para a mais antiga. Quando o total do filtro passa disso, ela avisa "Exibindo as N notas mais recentes de M. Use os filtros ou o CSV para ver as demais.". Cada linha traz data de emissão, fatura, cliente, número e chave da NFS-e, status da fatura, data de pagamento, valor e situação. Abaixo vêm os totais de notas, de cada situação e do valor das faturas. A tela também leva à lista de [alertas de NFS-e](#alertas-de-nfs-e).

**Exportar CSV** usa os mesmos filtros, com até 5.000 linhas separadas por `;` e as colunas `emitida_em`, `invoiceid`, `cliente`, `numero_nf`, `chave_acesso`, `status_fatura`, `data_pagamento`, `valor`, `credito_aplicado` e `situacao`. Cada célula passa pelo `CsvSanitizer`: um valor que começa com `=`, `+`, `-`, `@`, TAB ou CR recebe um apóstrofo na frente, para a planilha tratá-lo como texto e não como fórmula. Números simples, inclusive negativos, ficam como estão.

## Atualizador embutido

A tela **Configurações > Atualizações** mostra a versão instalada e a mais recente. Com versão nova, **Atualizar agora** abre `action=updater` (`UpdaterController`), que conduz as quatro etapas. Enquanto a pausa estiver ativa, é a única tela do módulo que abre no admin: qualquer outra `action` mostra o atualizador.

### Checagem de versão

`UpdateCheckService::checkNow()` roda pelo cron (no máximo a cada 24 h) ou pelo botão **Verificar agora**.

- **Canal Estável** (padrão, `update_channel` vazio ou `stable`): lê o `update.json` da `main` em `raw.githubusercontent.com`.
- **Canal Testes** (`update_channel = beta`): lê a API de releases do GitHub e escolhe a maior versão, pré-releases incluídas, que tenha os arquivos `OpenNfse-<versão>.zip` e `.sha256` anexados. O SHA-256 vem do arquivo `.sha256` do release.

O manifesto só é aceito com `package_url` igual a `https://github.com/jaison/OpenNfse/releases/download/v<versão>/OpenNfse-<versão>.zip` e `package_sha256` com 64 caracteres hexadecimais. Sem esses dois campos, a versão aparece, mas só pode ser instalada à mão. O resultado fica em `mod_opennfse_config` (`update_*`).

### Etapa 1: checagem

`PreflightCheck::run()` não altera nada. Cada item volta `ok`, `warn` ou `fail`, e qualquer `fail` bloqueia a pausa:

- pacote anunciado, com SHA-256, e mais novo que o instalado;
- PHP e WHMCS mínimos do manifesto e extensões `zip`, `curl`, `openssl` e `json`;
- instalação a partir do pacote: `build-info.json` com a mesma versão de `OpenNfse.php` e nenhum `.git` na pasta;
- `UpdateTempPath` do WHMCS preenchido, existente e gravável;
- criação, renomeação e remoção de pasta em `modules/addons` e escrita em todas as pastas do módulo;
- espaço livre na pasta temporária e em `modules/addons`: o maior entre 100 MB e três vezes o tamanho do módulo.

As provas de escrita criam e apagam arquivos de verdade. A localização da pasta temporária (dentro ou fora do webroot) só gera aviso e decide se a cópia do backup pode ficar no servidor.

### Etapa 2: pausa da operação

`MaintenanceMode::pause()` grava `paused = 1` em `mod_opennfse_updater`, que sobrevive à troca dos arquivos. Se a tabela não puder ser lida, a pausa conta como desligada. Com a pausa ativa:

- os 12 hooks de fatura passam por `HookGate::run()`, que grava o evento em `mod_opennfse_updater_events` (só valores simples das `vars`) em vez de chamar o handler. Se não conseguir gravar, chama o handler como se não houvesse pausa, porque perder o evento é pior;
- os hooks de tela (`AdminInvoicesControlsOutput`, `ClientAreaPageViewInvoice`, `ClientAreaHeadOutput`, `ClientAreaPrimaryNavbar`) não mostram nada e o `AfterCronJob` não roda;
- `cron.php` sai antes das migrations, e `Migrator::up()` não roda, exceto quando o atualizador pede (`up(true)`);
- `opennfse_clientarea()` mostra só um aviso de manutenção, inclusive para downloads;
- o admin só abre o atualizador.

A etapa seguinte só libera quando a pausa tem pelo menos 60 segundos (tempo para terminar requisições que começaram antes) e o lock do cron está livre (`MaintenanceMode::isSettled()`). Até a troca dos arquivos, **Retomar operação** cancela tudo: apaga a cópia do backup, roda as migrations e processa os eventos guardados (com o lock do cron; se o cron estiver rodando, ele mesmo processa).

### Etapa 3: backup das tabelas

`TableBackup::dump()` gera um SQL compactado (gzip) com `DROP TABLE`, `CREATE TABLE` e `INSERT` de todas as tabelas `mod_opennfse_*`, exceto `mod_opennfse_updater` e `mod_opennfse_updater_events`, para que restaurar o backup não apague a pausa nem os eventos guardados.

- Um comando por linha: os textos vêm escapados pelo banco. Os `INSERT` têm até 1 MB e as linhas são lidas sem buffer no cliente.
- O backup não troca o charset da conexão (sem `SET NAMES`). Assim, os bytes voltam exatamente como saíram, também nas instalações em que o WHMCS conversa com o banco em latin1. O cabeçalho registra o charset da conexão (`charset=`), e a restauração recusa o arquivo se a conexão atual estiver em outro.
- O SHA-256, o tamanho, a quantidade de tabelas e linhas e o caminho ficam em `mod_opennfse_updater.data`.
- O arquivo é gerado no `UpdateTempPath` quando ele fica fora do webroot (cópia no servidor até a confirmação). Senão, é gerado na pasta temporária do PHP e apagado logo depois do download.
- O download (`updaterBackupDownload`) é obrigatório para seguir. Se a geração falhar, o erro aparece na própria etapa, porque durante a pausa os relatórios não abrem.

### Etapa 4: troca dos arquivos

`UpdaterController::install()` roda ainda com o código atual:

1. Confere de novo o pacote anunciado e a checagem do ambiente.
2. `PackageDownloader` baixa o zip para o `UpdateTempPath`: só HTTPS, só `github.com` e os hosts de arquivos do GitHub, cada redirecionamento conferido antes de ser seguido, no máximo 60 MB.
3. `PackageInstaller::prepare()` confere o SHA-256, extrai entrada por entrada (recusa caminhos fora de `OpenNfse/`, `..`, links simbólicos e mais de 300 MB extraídos), exige os arquivos principais, a versão anunciada em `OpenNfse.php` e no `build-info.json`, e checa a sintaxe do código do módulo (raiz e `src/`) com o tokenizador do PHP, sem executá-lo.
4. `stage()` monta `modules/addons/OpenNfse.new`, por `rename` ou por cópia se a pasta temporária estiver em outro disco.
5. Carrega as classes que a requisição ainda vai usar e chama `swap()`: `OpenNfse` vira `OpenNfse.old` e `OpenNfse.new` vira `OpenNfse`. Se a segunda troca falhar, a primeira é desfeita. Depois limpa o opcache.

Qualquer falha antes da troca apaga o pacote, a extração e a `OpenNfse.new`, mostra o erro na etapa 4 e mantém os arquivos atuais.

A checagem final (`updaterVerify`) roda numa requisição nova, já com o código novo: versão em `OpenNfse.php`, arquivos principais, carregamento das classes principais e `Migrator::up(true)`. O resultado vai para `data.verify`, e a etapa fica `installed` ou `verify_failed`.

### Confirmar ou voltar

Depois da troca, **Retomar operação** só aparece se os arquivos já voltaram para a versão anterior. As saídas são:

- **Confirmar e retomar operação** (`updaterConfirm`, só com a checagem final aprovada): apaga `OpenNfse.old` e a cópia do backup, retoma a operação e processa os eventos guardados.
- **Voltar ao estado anterior** (`updaterRollback`): restaura as tabelas pelo backup do servidor, ou pelo arquivo enviado na tela, que precisa ter o SHA-256 registrado na etapa 3. Depois põe `OpenNfse.old` de volta no lugar e apaga a versão nova. A operação continua pausada até **Retomar operação**.

Como a restauração regrava `mod_opennfse_logs`, os logs gravados entre o backup e a volta se perdem. O `UPDATER_ROLLBACK` é gravado depois da restauração.

Logs do atualizador: `UPDATER_PAUSE`, `UPDATER_RESUME`, `UPDATER_BACKUP`, `UPDATER_BACKUP_ERROR`, `UPDATER_BACKUP_DOWNLOAD`, `UPDATER_INSTALL_ERROR`, `UPDATER_SWAP`, `UPDATER_VERIFY_OK`, `UPDATER_VERIFY_FAIL`, `UPDATER_ROLLBACK`, `UPDATER_ROLLBACK_ERROR`, `UPDATER_CONFIRM`, `UPDATER_REPLAY` e `UPDATER_REPLAY_ERROR`.

### Pacote do release

O workflow `.github/workflows/release-package.yml` roda quando um release é publicado. Ele confere se a versão de `OpenNfse.php` bate com a tag, gera `OpenNfse-<versão>.zip` com `git archive` (o `.gitattributes` tira testes, ferramentas e arquivos de desenvolvimento) e acrescenta o `build-info.json` (módulo, versão, commit e data). Depois anexa o zip e o `.sha256` ao release.
