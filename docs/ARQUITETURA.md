# Arquitetura do OpenNfse

## Objetivo

Addon para WHMCS que emite NFS-e pela API Nacional usando a SDK oficial `nfse-nacional/nfse-php`. Hooks e telas nunca chamam a SDK diretamente: toda chamada passa por um service e pelo adapter da SDK.

```text
Hook / tela admin / área do cliente → Controller → Service → Adapter → SDK → API Nacional
```

Os fluxos (emissão, fila, cron, cancelamento etc.) estão em [FLUXOS.md](FLUXOS.md).

## Entry points

Todos ficam em `modules/addons/OpenNfse/`:

- [`OpenNfse.php`](../OpenNfse.php): registro do addon (`opennfse_config`), ativação (roda as migrations), saída do admin (`opennfse_output` → `AdminController`) e área do cliente (`opennfse_clientarea` → `ClientController`; durante a pausa do atualizador, só um aviso de manutenção).
- [`hooks.php`](../hooks.php): registra os hooks do WHMCS:
  - `AdminInvoicesControlsOutput`: botões e status da NFS-e na fatura do admin (`InvoiceHook`).
  - `InvoicePaid`: enfileira a emissão automática no pagamento (`InvoicePaidHook`, prioridade 1) e, num hook separado de prioridade 2, confere o alerta de crédito após a emissão (`InvoiceAlertHook::onPaid()`).
  - `InvoiceCreated` e `InvoiceCreationPreEmail`: enfileiram a emissão automática quando a fatura `Unpaid` é publicada (`InvoiceCreatedHook::handle()`). No WHMCS 9 (ambiente de testes), o admin não chama `InvoiceCreated`: o **Publish and Send Email** chama `InvoiceCreationPreEmail`. A geração automática, o Mass Pay da área do cliente e a API chamam `InvoiceCreated`.
  - `InvoiceCreation`: registra a conferência de criação (`InvoiceCreatedHook::registerCreation()` → `GenerationCheckService`), que o cron trata depois. Cobre o **Publish** sem e-mail, que não chama outro hook útil.
  - `InvoiceCancelled`, `InvoiceRefunded`, `InvoiceUnpaid` e `AddTransaction`: abrem alertas de NFS-e quando a fatura já tem nota emitida (`InvoiceAlertHook`). O `AddTransaction` só age em transação de saída (estorno total ou parcial, reversão de pagamento).
  - `UpdateInvoiceTotal`, `AddInvoiceLateFee` e `InvoiceSplit`: só registram o pedido de conferência do total, que o cron faz depois (`InvoiceAlertHook::onTotalChanged()` e `onTotalChangedBy()` → `AlertCheckService`).
  - Os hooks de alerta só observam: não cancelam nota nem bloqueiam o fluxo do WHMCS.
  - Os 12 hooks de fatura acima passam por `Updater\HookGate`: fora da pausa do atualizador, chamam o handler na hora; durante a pausa, guardam o evento para depois. Os hooks de tela e o `AfterCronJob` não fazem nada durante a pausa (ver [Atualizador embutido em FLUXOS.md](FLUXOS.md#atualizador-embutido)).
  - `AfterCronJob`: roda o cron do módulo junto com o cron do WHMCS (`CronService::runFromWhmcsCron()`).
  - `ClientAreaPageViewInvoice`: resumo da NFS-e emitida na fatura da área do cliente (`ClientInvoiceHook`).
  - `ClientAreaPrimaryNavbar`: item "Notas Fiscais" no menu Billing.
  - `AdminAreaHeadOutput` e `ClientAreaHeadOutput`: incluem `assets/nfse-ui.css`.
- [`cron.php`](../cron.php): execução avulsa do cron pela CLI (`CronService::run()`). Recusa acesso que não seja CLI e sai sem fazer nada durante a pausa do atualizador.
- [`bootstrap.php`](../bootstrap.php): carrega `vendor-scoped/autoload.php`; se não existir, `vendor/autoload.php`; se também não existir, o autoload interno `src/Autoload.php`. Depois carrega `functions.php`.
- [`functions.php`](../functions.php): funções globais auxiliares (`normalizarNome`, `getIbgeCode`).
- [`src/Module.php`](../src/Module.php): fábrica simples dos controllers, hooks, migrator e cron.

## Camadas

### Controllers (`src/Controllers/`)

- `AdminController`: roteador do admin. Cada action declara o método HTTP (`GET`/`POST`) e se exige token CSRF. Delega às classes abaixo. Durante a pausa do atualizador, só as actions de `UpdaterController::ACTIONS` abrem; as demais mostram a tela do atualizador. Na Dashboard, só lê os dados (`ReportRepository`, atualização, certificado, auditoria, alertas) e imprime o HTML de `Views/Dashboard/DashboardView`.
- `ConfigController`: configuração geral (inclusive a política de emissão automática, com a lista de `tblclientgroups` e dos custom fields de cliente em `tblcustomfields`, e o aviso quando o campo configurado foi apagado), certificado (validação e teste de conexão), DANFS-e, catálogo Serviço/NBS, mapeamento por grupo de produto, sincronização IBGE, verificação de atualização e canal de atualização (`saveUpdateChannel`).
- `UpdaterController`: tela do atualizador embutido (`updater`) e suas ações: pausa, retomada, backup, download do backup, instalação, checagem final, volta ao estado anterior e confirmação.
- `QueueController`: tela da fila e ações `filaCheckNow`, `filaRetry` e `filaProcessNow`.
- `NotasController`: emissão, reemissão, consulta de status, cancelamento, downloads e envio por e-mail a partir da fatura.
- `ReportsController`: relatórios, auditorias, logs, exportações CSV/ZIP e cancelamento de XML órfão.
- `NfseNaoPagasReportController`: aba "NFS-e de faturas não pagas" dos relatórios (`nfse_nao_pagas`) e o CSV dela.
- `AlertasController`: lista de alertas de NFS-e (action `alertas`), ação "Marcar como resolvido" (`alertaResolver`) e contagem de alertas abertos para o dashboard.
- `SequenciaisController`: consulta e ajuste manual dos sequenciais de DPS.
- `ClientController`: área do cliente (lista de notas emitidas, download de XML/PDF e envio por e-mail).
- `Support/AdminHelpersTrait`: utilitários compartilhados pelos controllers do admin, entre eles `renderTabs()`, que imprime a barra de navegação (`Views\AdminNav`) com o estado da fila e a versão.

### Hooks (`src/Hooks/`)

- `InvoiceHook`: monta o bloco da NFS-e na fatura do admin.
- `InvoicePaidHook`: aplica a política de emissão no evento de pagamento e enfileira a fatura paga.
- `InvoiceCreatedHook`: aplica a política de emissão no evento de geração e enfileira a fatura `Unpaid` publicada (`processGenerated()`, comum aos hooks e ao cron). Uma falha é logada em `QUEUE_AUTO_CREATED_ERROR` e não interrompe a geração da fatura.
- `GenerationCheckService`: conferências de criação de fatura. O `InvoiceCreation` registra (primeira conferência em 5 minutos), o caminho imediato apaga, e o cron trata as vencidas antes de processar a fila: `Unpaid` passa pela emissão na geração, `Draft` é conferido de novo a cada 5 minutos até 30 dias, outros status são descartados, e uma falha é tentada de novo com intervalo crescente (5 min, 15 min, 1 h, 6 h, 1 dia), com log na primeira falha e no máximo 1 por dia. O `InvoiceCreationPreEmail` só age na fatura com conferência registrada.
- `InvoiceAlertHook`: observa cancelamento, estorno, transações de saída (estorno parcial e reversão de pagamento), reabertura e pagamento da fatura e abre alertas quando ela tem nota `EMITIDA`. Na alteração de total, `onTotalChanged()` só registra o pedido de conferência, e `checkTotalNow()`, chamado pelo cron, compara o total gravado com o `vServ` da nota. Erros vão só para o log (`NFSE_ALERTA_ERRO`).
- `ClientInvoiceHook`: monta o resumo da NFS-e na fatura da área do cliente, só com a nota `EMITIDA`.

### Services (`src/Services/`)

Emissão e fila:

- `NfseService`: orquestra emissão, consulta de status e cancelamento (inclusive de XML órfão). Também reenvia a DPS após indisponibilidade da API e faz a reemissão controlada após E2404.
- `DpsBuilderService`: monta o `DpsData` da SDK a partir da fatura, do cliente e da configuração. O valor do serviço e os itens da descrição vêm do `NfseValueResolver`.
- `NfseValueResolver`: ponto único do valor da NFS-e (vServ) e dos itens descritos. Fatura comum: total pago pelo gateway. Agregadora de Mass Pay: desconta os itens das faturas originais que já têm nota `EMITIDA` ou `PROCESSANDO`.
- `DpsLayoutService`: escolhe o leiaute da DPS (Pré-NT 009, NT 009 ou NT 009 v1.02) conforme a configuração **Leiaute da DPS**, o ambiente e a data, e gera a orientação para a rejeição E1235 por leiaute.
- `QueueService`: enfileira e processa a fila (emissão sequencial e consultas `WAIT_STATUS`) e reavalia a política no item da geração da fatura antes de emitir.
- `QueueErrorClassifierService`: identifica indisponibilidade transitória da API e decide se um erro admite nova tentativa.
- `EmissionPolicyService`: política de emissão automática. Decide, para os eventos de geração, pagamento e manual, se a fatura entra na fila, com a precedência custom field do cliente > grupo de clientes > regra global, e diz se o processamento da fila aceita a fatura `Unpaid` de um item. O valor do custom field é comparado sem diferenciar maiúsculas, acentos e espaços extras. Não acessa o banco e devolve um `EmissionDecision` (`src/Dto/`).
- `EmissionPolicyContextLoader`: lê fatura (inclusive os tipos dos itens, para identificar Mass Pay e Add Funds, e o valor da NFS-e pelo `NfseValueResolver`), grupo e custom field do cliente, ajustes do gateway e nota atual para a política, e grava o aviso de valor não reconhecido no custom field (`POLICY_CUSTOMFIELD_WARNING`). Se o campo configurado não existe mais em `tblcustomfields`, trata o cliente como "Não configurado".
- `EmissionEligibilityService`: elegibilidade da fatura (status `Paid`, pagamento só com crédito, valor zero sem crédito aplicado, gateway habilitado).
- `EmissionPreValidationService`: validação preventiva de configuração, fatura e tomador antes de montar a DPS.
- `InvoiceFinancialsService`: total, crédito aplicado e detecção de pagamento só com crédito.
- `CronService`: ciclo do cron (conferências de criação de fatura antes da fila, fila, consulta de notas `PROCESSANDO`, recuperação de chave, novas tentativas do e-mail automático, conferência diferida dos alertas, verificação de atualização e limpeza por retenção).
- `CronLockService`: lock nomeado no MySQL (`GET_LOCK`/`RELEASE_LOCK`) que impede duas execuções simultâneas do cron.

Arquivos, PDF e e-mail:

- `StorageService`: grava e localiza XMLs em `attachments/nfse/xml/...`, valida caminhos antes de servir arquivos e, quando o `xml_path` salvo não resolve, localiza o XML da própria fatura conferindo o conteúdo com a nota.
- `DanfsePdfService`: gera o PDF do DANFS-e sob demanda a partir do XML salvo, com a personalização configurada.
- `LocalNfsePdfGenerator`: desenha o layout do DANFS-e (TCPDF).
- `InvoiceEmailService`: monta os anexos (XML salvo e PDF gerado) e envia ao cliente pelo módulo de e-mail do WHMCS (`whmcs_provider`) ou, sem ele, pelo `sendmessage()`.
- `EmailTemplateService`: monta assunto e corpo do e-mail da NFS-e.
- `AutoEmailService`: envio automático do e-mail da NFS-e, uma vez por chave de acesso, disparado quando a nota passa a `EMITIDA`, e novas tentativas depois de falha (pelo cron). Lê o custom field do cliente que sobrepõe a configuração global.
- `AutoEmailTrigger`: avalia o disparo do e-mail automático ao fim da emissão e da consulta do `NfseService`, inclusive quando elas terminam com exceção, sem disparo duplo quando a consulta reenvia a DPS por `emitir()`.
- `AutomaticEmailPolicy`: regras puras do envio automático (valor do custom field do cliente e configuração global, transição para `EMITIDA`, motivos para não enviar e agenda das novas tentativas).
- `InvoiceHistoryService`: acrescenta às observações da fatura (`tblinvoices.notes`), que o cliente vê, só as linhas de emissão (`appendEmission()`) e de cancelamento (`appendCancellation()`). Os demais eventos vão para o log do addon.

Alertas:

- `AlertService`: abre alertas de NFS-e (idempotente enquanto o alerta está aberto) e os marca como resolvidos, com log (`NFSE_ALERTA_CRIADO`, `NFSE_ALERTA_RESOLVIDO`). Não escreve nas observações da fatura.
- `InvoiceAlertPolicy`: decide, sem acesso ao banco, se um evento da fatura gera alerta e de qual tipo, inclusive se uma transação é de saída (`isOutgoingTransaction()`).
- `AlertCheckService`: conferência diferida do total da fatura. Registra o pedido no `UpdateInvoiceTotal` e, no cron, processa os pedidos com 30 s ou mais (até 200 por ciclo), chamando `InvoiceAlertHook::checkTotalNow()`.

Auditoria e apoio:

- `FiscalDocumentReportService`: monta, sem acesso ao banco, os documentos fiscais dos relatórios a partir do histórico fiscal e da tabela atual, um por chave de acesso: pastas e arquivos do ZIP por competência e a lista de cancelamentos (aba Cancelamentos e painel).
- `ApiAuditService`: sincroniza a distribuição de documentos da API por NSU (tela `auditoria_api` do `ReportsController`, que hoje não está na lista de abas do relatório).
- `DpsApiAuditService`: confere as DPS de uma competência diretamente na API e procura lacunas na sequência (relatório "Auditoria DPS > API").
- `IbgeService`: catálogo local de municípios IBGE (sincronização a partir da fonte primária, com aprovação de hash) e resolução do código IBGE por nome/UF, com ViaCEP como apoio pelo CEP.
- `UpdateCheckService`: informa se há versão nova. No canal Estável lê o manifesto `update.json` da `main`; no canal Testes lê a API de releases do GitHub, pré-releases incluídas. Aceita o pacote (`package_url` e `package_sha256`) só no endereço do release da versão anunciada. A checagem é manual ou automática, pelo cron, a cada 24 h.

### Atualizador (`src/Updater/`)

- `PreflightCheck`: etapa 1, checagem do ambiente sem alterar nada.
- `MaintenanceMode`: pausa da operação (marca em `mod_opennfse_updater`), espera do processamento em andamento e gravação dos eventos guardados.
- `HookGate`: porta de entrada dos hooks de fatura; guarda os eventos durante a pausa e os processa depois (`replayPending()`).
- `TableBackup`, `BackupDatabase` e `PdoBackupDatabase`: backup e restauração das tabelas `mod_opennfse_*` sem trocar o charset da conexão.
- `PackageDownloader`: download do pacote só do GitHub, por HTTPS, com os redirecionamentos conferidos.
- `PackageInstaller`: conferência e extração do pacote, checagem de sintaxe, troca das pastas, volta e remoção da versão anterior.
- `UpdaterStore` e `CapsuleUpdaterStore`: estado do atualizador e eventos guardados (`mod_opennfse_updater` e `mod_opennfse_updater_events`).
- `UpdaterEnvironment` e `WhmcsUpdaterEnvironment`: pasta do módulo, `UpdateTempPath`, versão do WHMCS e raízes web, separados para os testes.
- `CryptoService`: criptografa e descriptografa a senha do certificado com `encrypt`/`decrypt` do WHMCS.
- `TokenService`: token CSRF das actions.
- `UiService`: cabeçalho, rodapé e mensagens das telas do admin.

### Adapter da SDK (`src/Api/`)

- `SdkAdapterInterface` e `NfsePhpSdkAdapter` são os únicos pontos que instanciam a SDK. Convertem retornos e exceções nos DTOs de `src/Dto/`: `EmitirResult`, `ConsultarNfseResult`, `ConsultarDpsResult` e `CancelarResult`. O mesmo diretório guarda o `EmissionDecision`, resultado da política de emissão. Detalhes em [LEVANTAMENTO_SDK.md](LEVANTAMENTO_SDK.md).

### Repositories (`src/Repositories/`)

| Repository | Tabela(s) |
|---|---|
| `ConfigRepository` | `mod_opennfse_config` |
| `NotaRepository` | `mod_opennfse_notas` |
| `FiscalHistoryRepository` | `mod_opennfse_notas_history` |
| `QueueRepository` | `mod_opennfse_queue` |
| `LogRepository` | `mod_opennfse_logs` |
| `SequenceRepository` | `mod_opennfse_sequences` |
| `GroupServiceCodeRepository` | `mod_opennfse_group_service_codes` |
| `ServiceNbsCatalogRepository` | `mod_opennfse_service_nbs_catalog` |
| `PaymentGatewaySettingsRepository` | `mod_opennfse_payment_gateway_settings` |
| `IbgeMunicipioRepository` | `mod_opennfse_ibge_municipios` |
| `ApiAuditRepository` | `mod_opennfse_nsu_sync`, `mod_opennfse_distribuicao_dfe` |
| `DpsApiAuditRepository` | `mod_opennfse_dps_audit_runs`, `mod_opennfse_dps_audit_results` |
| `AlertRepository` (`AlertRepositoryInterface`) | `mod_opennfse_alertas` |
| `AlertCheckRepository` (`AlertCheckRepositoryInterface`) | `mod_opennfse_alerta_checks` (pedidos de conferência diferida do total, uma linha por fatura) |
| `GenerationCheckRepository` (`GenerationCheckRepositoryInterface`) | `mod_opennfse_geracao_checks` (conferências de criação de fatura para a emissão na geração, uma linha por fatura, com `proxima_em`, `tentativas` e `erro_logado_em`; migration 046) |
| `ReportRepository` | consultas dos relatórios e do dashboard |
| `UnpaidNfseReportRepository` | consultas do relatório "NFS-e de faturas não pagas" |
| `WhmcsInvoiceRepository` | `tblinvoices`, `tblinvoiceitems`, `tblaccounts` (soma dos pagamentos da fatura) |
| `WhmcsCustomerRepository` | `tblclients`, `tblcustomfieldsvalues` |
| `WhmcsPaymentGatewayRepository` | `tblpaymentgateways` |

O uso dos campos do WHMCS está em [MAPEAMENTO_DADOS_WHMCS.md](MAPEAMENTO_DADOS_WHMCS.md).

### Helpers (`src/Helpers/`)

- `NfseXmlExtractor`: extrai número, competência, data de emissão, chave e valor do serviço (`vServ`, por `extractValorServico()`) do XML da NFS-e.
- `BrasiliaTime`: converte o horário de Brasília do `emitida_em` (vindo do `dhEmi`, UTC-03:00) para o fuso do PHP do servidor, usado pelo relatório "NFS-e de faturas não pagas" para comparar com o `datepaid`.
- `CsvSanitizer`: neutraliza fórmulas nas células do CSV (valor que começa com `=`, `+`, `-`, `@`, TAB ou CR recebe um apóstrofo na frente). Números simples ficam como estão.
- `CorrelationIdGenerator`: gera o `correlation_id` que liga fila e logs de uma mesma operação.
- `ActionFormRenderer`: formulários `POST` com token para as ações das telas.
- `NameNormalizer` e `UfNormalizer`: normalização de nomes de município e UF.
- `WebRoot`: diz se um caminho fica dentro do webroot (`DOCUMENT_ROOT` ou a raiz do WHMCS). Usado na validação do certificado A1 e na decisão de guardar a cópia do backup do atualizador no servidor.
- `BacenCurrency`: código da moeda na tabela do Banco Central para o `tpMoeda` do comércio exterior.

### Componentes de tela (`src/Views/Ui.php`)

Funções puras, testadas em `tests/Views/UiTest.php`, que montam o HTML dos componentes de tela do admin (cabeçalho de seção, submenu, barra de filtros, indicadores, tabela com rodapé e paginação, avisos, linhas de formulário, barra de salvar, chips e badges de status) com as classes da seção "Componentes de tela" de `assets/nfse-ui.css`. Uso e exemplos em [UI.md](UI.md). `UiService::renderError()`/`renderSuccess()` usam o aviso (`Ui::callout`).

### Navegação do admin (`src/Views/AdminNav.php`)

Classe pura, testada em `tests/Views/AdminNavTest.php`: barra de navegação das telas do addon (logo, título da tela, abas, estado da fila e versão) e o estilo que esconde o título "OpenNfse" do WHMCS só nas telas do addon (hook `AdminAreaHeadOutput`).

### Views da Dashboard (`src/Views/Dashboard/`)

Classes puras, sem acesso ao banco, testadas em `tests/Views/Dashboard/`. O HTML usa as classes `nfse-` do OpenNfse UI em `assets/nfse-ui.css`.

- `DashboardPeriod`: lê `periodo`, `data_inicial` e `data_final`, limita o período personalizado (anos 2000–2100, até 366 dias), monta o rótulo ("Outubro 2026", "05/11/2026" ou o intervalo), as setas de mês e valida o dia escolhido (`dia`).
- `DashboardCalendar`: grade do calendário de calor (semanas de domingo a sábado que cobrem o período), faixas fixas de calor, resumo (total, média por dia corrido e pico) e média por dia da semana.
- `DashboardStrips`: linha do tempo num gráfico só, com emitidas, canceladas e erros (incl. resolvidos) na mesma escala (`sharedScale`), os rótulos do eixo de datas e a marca de hoje e dos dias futuros.
- `DashboardHealth`: contadores sem dupla contagem e itens da barra de saúde (operação em dia, erros/rejeitadas/pendentes/aguardando status com link próprio, faturas pagas sem nota, certificado, custom field, alertas) e a linha "Certificado válido até".
- `DashboardQueue`: card "Fila agora" (contagem por status, idade do pendente mais antigo, última execução do cron) e o item "Cron parado" da barra de saúde.
- `DashboardFeed`: junta emissões, cancelamentos e erros recentes numa lista (um erro por fatura, o mais recente), com o filtro `feed` e o resumo das mensagens de erro da API.
- `DashboardView`: monta o HTML da tela com os itens acima.

### Migrations

- [`src/Migrations/Migrator.php`](../src/Migrations/Migrator.php) executa em ordem todos os arquivos de [`migrations/`](../migrations/). Erros de coluna, tabela ou índice já existentes são ignorados, então rodar de novo é seguro.
- O migrator é chamado na ativação do addon e também no início do cron, da fila, da emissão, do hook `InvoicePaid`, de cada enfileiramento (`QueueService::enqueueEmit()`), das telas do admin e da área do cliente. Por isso, ao atualizar os arquivos do addon, as migrations novas são aplicadas sozinhas. Durante a pausa do atualizador, o migrator não roda, exceto quando o próprio atualizador pede (`up(true)`, na checagem final). O `AlertService` também roda o migrator quando a tabela `mod_opennfse_alertas` ainda não existe na hora de abrir um alerta, e o `AlertCheckService` faz o mesmo com `mod_opennfse_alerta_checks` na hora de registrar um pedido de conferência. O `GenerationCheckService` faz o mesmo com `mod_opennfse_geracao_checks`.
- Uma guarda estática faz o migrator rodar no máximo uma vez por processo PHP: as chamadas seguintes no mesmo processo (por exemplo, um enfileiramento por fatura na geração em lote) não repetem as migrations.

## Status internos

Status da nota (`mod_opennfse_notas.status`):

| Status | Significado |
|---|---|
| `PROCESSANDO` | DPS enviada e sem resultado final, ou API indisponível com reenvio pendente. |
| `EMITIDA` | NFS-e autorizada. A chave de acesso pode chegar depois, pela consulta. |
| `REJEITADA` | A API recusou a DPS (erro de validação ou de regra). |
| `ERRO` | Falha técnica na emissão ou erro na consulta de status. |
| `CANCELADA` | Evento de cancelamento 101101 registrado na API. |

Status da fila (`mod_opennfse_queue.status`): `PENDING`, `RUNNING`, `WAIT_STATUS`, `DONE`, `ERROR` e `RESOLVIDO`. As transições estão em [FLUXOS.md](FLUXOS.md#estados-da-fila).

## Armazenamento

- XML de emissão e de cancelamento: `attachments/nfse/xml/{ambiente}/{serie}/{ano}/{mes}/`, com nomes `nfse_{numero}_{invoiceid}_{mmyyyy}.xml` e `cancelamento_nfse_{numero}_{invoiceid}_{yyyymmdd_hhmmss}.xml`. Os caminhos relativos ficam em `mod_opennfse_notas.xml_path` e `cancel_xml_path`.
- `attachments` é o diretório configurado no WHMCS (`$attachments_dir`) ou, sem essa configuração, `<whmcs>/attachments`.
- Fallback do XML: se o `xml_path` salvo não resolver na geração do PDF, `StorageService::findLatestXmlAbsolutePath()` só considera arquivos cujo nome contém o ID exato da fatura e só aceita o XML cuja chave de acesso e/ou número da NFS-e confere com a nota. Encontrado o arquivo, o `xml_path` é regravado. Sem chave nem número na nota, não há fallback.
- PDF do DANFS-e: gerado a cada download ou envio, sem cópia em disco.
- Logs técnicos: `mod_opennfse_logs` (tipo, request, response e `correlation_id`).
- Histórico fiscal: `mod_opennfse_notas_history` guarda cada emissão, cancelamento e snapshot. Já `mod_opennfse_notas` tem uma única linha por fatura, sobrescrita numa reemissão; a reemissão também limpa da linha os campos de cancelamento da nota anterior. A migration 047 corrige as linhas e os registros de emissão do histórico que herdaram o cancelamento de outra chave da mesma fatura.

## Controles de segurança

- Actions que alteram dados e downloads sensíveis exigem `POST` e token CSRF.
- Arquivos persistidos só são servidos depois de o caminho ser validado pelo `StorageService`.
- O caminho do certificado A1 precisa ficar fora do webroot.
- Os anexos de e-mail são montados pelo serviço de e-mail a partir dos arquivos do módulo.
- O XML da NFS-e é lido com `LIBXML_NONET` para gerar o DANFS-e.
- Os `.htaccess` da raiz e de `assets/` bloqueiam o acesso web direto aos arquivos do addon.
- O atualizador só baixa pacotes do GitHub por HTTPS, confere o SHA-256 publicado antes de extrair e recusa pacotes com caminhos fora da pasta do módulo ou links simbólicos.

Regras operacionais e checklist de produção em [SEGURANCA.md](SEGURANCA.md).
