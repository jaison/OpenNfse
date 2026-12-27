# Mapeamento de dados do WHMCS

Tabelas e campos do WHMCS lidos pelo OpenNfse e como cada um entra na emissão, consulta e cancelamento da NFS-e. Os campos da DPS citados estão em [LEVANTAMENTO_API_NACIONAL.md](LEVANTAMENTO_API_NACIONAL.md#campos-da-dps-preenchidos-pelo-módulo).

## Origem dos dados

| Dado | Tabelas |
|---|---|
| Configuração do emissor e do módulo | `mod_opennfse_config` |
| Tomador | `tblclients` + `tblcustomfieldsvalues` (CPF/CNPJ) |
| Fatura e itens | `tblinvoices`, `tblinvoiceitems` |
| Código de serviço e NBS por grupo de produto | `tblhosting` → `tblproducts.gid` → `mod_opennfse_group_service_codes` |
| Moeda do tomador no exterior | `tblcurrencies` |
| Gateways habilitados | `tblpaymentgateways` + `mod_opennfse_payment_gateway_settings` |
| Política de emissão automática | `tblclients.groupid` + `tblclientgroups`, `tblcustomfields` + `tblcustomfieldsvalues`, `tblinvoiceitems.type` |
| Pasta temporária e versão do WHMCS (atualizador) | `tblconfiguration` (`UpdateTempPath` e `Version`, lidos por `\WHMCS\Config\Setting`) |

## Tomador (`tblclients`)

Código: [`WhmcsCustomerRepository`](../src/Repositories/WhmcsCustomerRepository.php) e [`DpsBuilderService`](../src/Services/DpsBuilderService.php).

| Campo | Uso |
|---|---|
| `id` | Gravado em `mod_opennfse_notas.userid`. |
| `companyname`, `firstname`, `lastname` | `toma/xNome`: usa `companyname` quando preenchido, senão `firstname lastname`. Sem nenhum dos dois, a emissão é bloqueada. |
| `email` | `toma/email` (obrigatório). |
| `country` | Obrigatório. `BR` exige CPF/CNPJ. Outro país é tratado como exterior: `toma/cNaoNIF = 2` e `toma/end/endExt`. |
| `address1`, `address2`, `city`, `state`, `postcode` | Endereço do tomador (ver regras abaixo). |
| `groupid` | Escopo por grupo da emissão automática (`auto_emit_scope = grupos`): o cliente precisa estar num dos grupos de `auto_emit_group_ids` (IDs de `tblclientgroups`). Sem grupo (`0`), fica fora. |
| `currency` | Só para tomador no exterior: `tblcurrencies.code` é convertido para o código da tabela de moedas do Banco Central em `serv/comExt/tpMoeda` (`BacenCurrency`: BRL `790`, USD `220`, EUR `978`…; não é o código ISO numérico). Sem moeda, usa `790` (Real). Código de três dígitos é enviado como está. Moeda fora da tabela bloqueia a emissão com mensagem própria. O valor não é convertido: o módulo parte de faturas em reais. |

Tomador no Brasil:

- Com CEP (`postcode`), monta `toma/end/endNac` com o `cMun` resolvido pelo catálogo IBGE (cidade/UF, com ViaCEP como apoio). Se não encontrar, usa `tomador_codigo_ibge_padrao` da configuração.
- Sem CEP, o endereço não é enviado.

Endereço do tomador (Brasil e exterior), código em `DpsBuilderService` e [`EnderecoParser`](../src/Helpers/EnderecoParser.php):

- `address1` é separado em logradouro, número e resto. O número só é tirado da linha quando vem depois do nome da rua: depois de vírgula, de ` - ` ou de `nº`/`n°`/`no`/`número` (`RUA X, 541`, `RUA X Nº 541`), ou no fim da linha (`AV PAULISTA 1000`). Aceita sufixo de letra (`12A`) e `S/N`. Número que faz parte do nome não é usado (`RUA 7 DE SETEMBRO, 100` dá `100`).
- No fim da linha sem vírgula, hífen ou `nº`, o número não é usado quando o logradouro teria uma palavra só (`RUA 7`), quando vem depois de complemento (`QD 5, LT 3`, `KM 5`) ou de prefixo de rodovia (`RODOVIA BR 101`, `ROD SP 280`).
- `xLgr` = logradouro sem o número; `nro` = número ou `tomador_numero_padrao` (ou `S/N`); o texto depois do número (`AV. BRASIL, 1500, SALA 3` dá `SALA 3`) vai para `xCpl`.
- Bairro, conforme `tomador_bairro_origem`:
  - `address2` (padrão, "Endereço 2 é o Bairro"): `xBairro` = `address2`; `xCpl` recebe só o resto do `address1`.
  - `customfield` ("Campo personalizado"): `xBairro` = valor do custom field `tomador_bairro_customfield_id` (lido de `tblcustomfieldsvalues` em `TomadorBairroService`, antes de montar a DPS); `xCpl` = resto do `address1` + ` - ` + `address2`.
  - Com a origem vazia, usa `tomador_bairro_padrao`.
- Tamanhos máximos do leiaute: `xLgr` 255, `nro` 60, `xCpl` 156, `xBairro` 60 (o excesso é cortado).

Nome e endereço do tomador em outro alfabeto: o leiaute só aceita Latin-1, então `TextoLatino` romaniza cirílico e grego (e, com a extensão `intl`, os demais alfabetos) antes de montar a DPS, sem mexer nos acentos do português. Se não sobrar nada no nome, no logradouro ou, no exterior, na cidade, no estado ou no código postal, a emissão é bloqueada.

Tomador no exterior:

- `address1`, `city`, `state` e `postcode` são obrigatórios e vão para `endExt` (`cPais`, `xCidade`, `xEstProvReg`, `cEndPost`).
- A NBS é obrigatória, porque o módulo monta o grupo `serv/comExt`.

### CPF/CNPJ (custom field)

Código: `WhmcsCustomerRepository::getCpfCnpjFromCustomField()`.

- Lido de `tblcustomfieldsvalues` com `relid = tblclients.id` e `fieldid = mod_opennfse_config.tomador_cpfcnpj_customfield_id`.
- A máscara é removida. O valor precisa ter 11 (CPF) ou 14 (CNPJ) dígitos.
- Obrigatório só para `country = 'BR'`.

### Política de emissão (custom field)

Código: `WhmcsCustomerRepository::getCustomFieldValue()` e [`EmissionPolicyService`](../src/Services/EmissionPolicyService.php).

- Lido de `tblcustomfieldsvalues` com `relid = tblclients.id` e `fieldid = mod_opennfse_config.auto_emit_customfield_id` (`0` desliga).
- Campo de cliente do tipo Drop Down, marcado como Admin Only. A tela de configuração lista os custom fields de cliente de `tblcustomfields` (`type = 'client'`).
- Se o campo configurado não existe mais em `tblcustomfields` (`type = 'client'`), a regra por cliente é ignorada, e a configuração e o dashboard mostram um aviso.
- O valor é comparado com as opções sem diferenciar maiúsculas de minúsculas e ignorando acentos e espaços extras. Valor vazio, ou cliente sem linha em `tblcustomfieldsvalues`, vale como "Não configurado".
- O valor define o gatilho da emissão automática do cliente e vale antes do grupo e da regra global. Opções, como criar o campo e avisos em [FLUXOS.md](FLUXOS.md#custom-field-por-cliente).

### E-mail automático (custom field)

Código: `WhmcsCustomerRepository::getCustomFieldValue()` e [`AutomaticEmailPolicy`](../src/Services/AutomaticEmailPolicy.php).

- Lido de `tblcustomfieldsvalues` com `relid = tblclients.id` e `fieldid = mod_opennfse_config.auto_email_customfield_id` (`0` desliga).
- Define se o cliente recebe o e-mail automático da NFS-e e vale antes de `auto_send_nfse_email`. Opções em [FLUXOS.md](FLUXOS.md#e-mail-automático-por-cliente).

## Fatura (`tblinvoices`)

Código: [`WhmcsInvoiceRepository`](../src/Repositories/WhmcsInvoiceRepository.php), [`EmissionEligibilityService`](../src/Services/EmissionEligibilityService.php) e [`InvoiceFinancialsService`](../src/Services/InvoiceFinancialsService.php).

| Campo | Uso |
|---|---|
| `id` | Chave de integração (botões, fila, nota) e referência na descrição do serviço ("Serviços referentes à fatura #id"). O módulo não usa `invoicenum`. |
| `userid` | Liga a fatura ao cliente e confere a posse da fatura na área do cliente. |
| `status` | Emissão só com `Paid`. Exceções: `Unpaid` enfileirada manualmente com `allow_manual_unpaid` ligado e `Unpaid` enfileirada na geração da fatura pela política de emissão (ver [FLUXOS.md](FLUXOS.md#enfileiramento-manual-de-fatura-unpaid)). |
| `total` | `valores/vServPrest/vServ`. Precisa ser maior que zero: sem crédito aplicado, total zero é descartado na elegibilidade (`ZERO_VALUE`). |
| `paymentmethod` | Regra de gateway e detecção de pagamento com crédito. |
| `credit` | Detecção de pagamento só com crédito. |
| `datepaid` | Data de pagamento exibida (e usada na ordenação) na auditoria de emissão. |
| `notes` | Visível ao cliente. O módulo acrescenta só as linhas de emissão e de cancelamento da NFS-e (`InvoiceHistoryService`); os demais eventos vão para `mod_opennfse_logs`. |

Pagamento só com crédito (`InvoiceFinancialsService::isCreditOnlyPayment()`): `paymentmethod = 'credit'`, ou `credit > 0` com `total` igual a zero. Nesses casos a emissão é bloqueada.

### Itens (`tblinvoiceitems`)

| Campo | Uso |
|---|---|
| `invoiceid` | Liga o item à fatura. |
| `description` | Compõe `serv/cServ/xDescServ` (itens separados por ` \| `, texto limitado a 1900 caracteres). |
| `type`, `relid` | Itens `Hosting` identificam o grupo do produto (`relid` = `tblhosting.id`). Na emissão ao gerar a fatura, item `Invoice` (pagamento em massa, Mass Pay) ou `AddFunds` (adição de crédito) impede o enfileiramento (motivos `MASS_PAY` e `ADD_FUNDS`). Essas faturas seguem só pela regra do pagamento. O `relid` do item `Invoice` aponta a fatura original da Mass Pay: o `NfseValueResolver` desconta da nota da agregadora os itens das faturas originais com nota `EMITIDA` ou `PROCESSANDO` em `mod_opennfse_notas`; se todas têm nota, a agregadora não emite (`MASS_PAY_CHILD_ALREADY_ISSUED`). |

A fatura precisa ter pelo menos um item.

## Código de serviço e NBS por grupo de produto

Código: `DpsBuilderService::resolveCodigoServicoAndNbs()`.

1. Para os itens `Hosting`, busca o grupo: `tblinvoiceitems.relid` → `tblhosting.id` → `tblhosting.packageid` → `tblproducts.id` → `tblproducts.gid`.
2. Para cada grupo, procura `mod_opennfse_group_service_codes` (`groupid`, `codigo_servico`, `nbs`).
3. Grupo sem mapeamento, ou com `codigo_servico` vazio, usa os padrões `mod_opennfse_config.codigo_servico` e `nbs_padrao`.
4. Grupo com código e sem NBS bloqueia a emissão. A NBS precisa ter 9 dígitos.
5. Se os itens resultarem em mais de um `cTribNac` ou mais de uma NBS, a emissão é bloqueada: uma nota não mistura códigos.
6. Fatura sem itens `Hosting` usa os padrões da configuração.

O catálogo `mod_opennfse_service_nbs_catalog` guarda os pares Serviço/NBS cadastrados na configuração. O padrão da configuração e o mapeamento por grupo só aceitam pares desse catálogo.

## Gateways de pagamento

- `tblpaymentgateways`: lista os gateways e o nome de exibição (`setting = 'name'` e `'visible'`). Código: [`WhmcsPaymentGatewayRepository`](../src/Repositories/WhmcsPaymentGatewayRepository.php).
- `mod_opennfse_payment_gateway_settings`: marca se o gateway pode gerar NFS-e. Código: [`PaymentGatewaySettingsRepository`](../src/Repositories/PaymentGatewaySettingsRepository.php).

Regra (`PaymentGatewaySettingsRepository::isEnabled()`): sem nenhuma linha salva, todos os gateways são aceitos. Com linhas salvas, só os gateways marcados são aceitos, e um gateway ausente da lista fica bloqueado. Vale para a emissão manual, a reemissão, a fila e a emissão automática na geração e no pagamento.

Regra da geração (`PaymentGatewaySettingsRepository::isEmitOnCreate()`): só emite na geração da fatura o gateway com `emit_on_create = 1` (coluna **Emitir ao gerar a fatura**). Gateway sem linha salva não emite na geração.

## Tabelas do módulo

Criadas e atualizadas pelos arquivos de [`migrations/`](../migrations/):

| Tabela | Conteúdo |
|---|---|
| `mod_opennfse_config` | Ambiente, leiaute da DPS (`dps_leiaute`: `auto`, `pre_nt009` ou `nt009`), certificado, prestador, tributação, padrões do tomador, fila, política de emissão automática (`auto_emit_trigger`, `auto_emit_scope`, `auto_emit_group_ids`, `auto_emit_customfield_id`), e-mail (`auto_send_nfse_email`, `auto_email_customfield_id`), DANFS-e, aviso da área do cliente, retenção e metadados de cron, IBGE e atualização (`update_*`, inclusive `update_package_url`, `update_package_sha256` e `update_channel`). |
| `mod_opennfse_notas` | Uma linha por fatura: status, `id_dps`, chave, número, competência, `xml_path`, dados de cancelamento, erro, contador de E2404 e controle do e-mail automático. |
| `mod_opennfse_notas_history` | Histórico fiscal: cada emissão, cancelamento e snapshot. |
| `mod_opennfse_queue` | Fila: status, tentativas, consultas, `next_check_at`, `last_error`, `correlation_id`, `allow_unpaid` e `origem` (`gerada`, `paga` ou `manual`). |
| `mod_opennfse_logs` | Logs técnicos (tipo, request, response, `correlation_id`). |
| `mod_opennfse_sequences` | Último `nDPS` por ambiente, CNPJ e série. |
| `mod_opennfse_group_service_codes` | Código de serviço e NBS por grupo de produto. |
| `mod_opennfse_service_nbs_catalog` | Catálogo de pares Serviço/NBS. |
| `mod_opennfse_payment_gateway_settings` | Gateways habilitados para emissão (`enabled`) e marcados para emitir na geração da fatura (`emit_on_create`). |
| `mod_opennfse_ibge_municipios` | Catálogo local de municípios IBGE. |
| `mod_opennfse_nsu_sync`, `mod_opennfse_distribuicao_dfe` | Estado e documentos da sincronização por NSU (Auditoria API). |
| `mod_opennfse_dps_audit_runs`, `mod_opennfse_dps_audit_results` | Execuções e resultados da Auditoria DPS > API. |
| `mod_opennfse_alertas`, `mod_opennfse_alerta_checks` | Alertas de NFS-e e pedidos de conferência diferida do total. |
| `mod_opennfse_geracao_checks` | Conferências de criação de fatura, tratadas pelo cron. |
| `mod_opennfse_updater` | Estado do atualizador embutido (uma linha): pausa, etapa, versões de origem e destino e dados da etapa em JSON (backup, checagem final). Fica fora do backup das tabelas. |
| `mod_opennfse_updater_events` | Eventos de hook de fatura guardados durante a pausa, processados na volta. Fica fora do backup das tabelas. |
