# Uso da SDK `nfse-nacional/nfse-php`

Como o OpenNfse usa a SDK oficial da NFS-e Nacional, no papel de **contribuinte (emissor)**. A versão exigida está em [`composer.json`](../composer.json).

## Versão

- O módulo usa a release oficial `v1.28.0-beta` da SDK (`"nfse-nacional/nfse-php": "1.28.0-beta"` no `composer.json`), sem patches locais.
- A `v1.28.0-beta` acrescenta o pacote `20261208` (leiaute 1.02 da NT 009: mesma estrutura do `20261124`, `versao` 1.02). Na tabela de datas da SDK ele entra só na homologação (08/12/2026); a produção fica no `20260209`. Como o módulo sempre informa o pacote, essa tabela não muda o que ele envia.
- Em relação à `v1.24.0-beta`, essa release inclui:
  - os pacotes de esquemas da DPS lado a lado (`Nfse\Xml\SchemaDps`: `20260209`, `20261020` e `20261124`), com o pacote informado em `ContribuinteService::emitir($dps, $pacote)` e no `DpsXmlBuilder`. O módulo sempre informa o pacote (ver [LEVANTAMENTO_API_NACIONAL.md](LEVANTAMENTO_API_NACIONAL.md#leiaute-da-dps-nt-009)); sem ele, a SDK escolheria pela própria tabela de datas;
  - o leiaute da NT 009 Release 2 (pacote `20261124`): `indDest` e `dest` em `infDPS`, `comExt` com `nFatura`/`vFatura`/`nDUIMP`/`nDUE`/`nContCambio`, `condominios` e `vAjusteBCIBSCBSComExt`;
  - `CST` e `cClassTrib` do IBS/CBS lidos de `valores.trib.CST`/`valores.trib.cClassTrib` (não usados pelo módulo, que não envia o grupo `IBSCBS`);
  - o `SefinEndpointResolver` sem endpoints municipais próprios (o de Catanduva saiu): todos os municípios usam a SEFIN Nacional.
- As correções que o módulo aplicava por patch até a v0.1.26 (PRs #68 a #71) seguem na SDK: `vServMoeda`/`vFatura` com duas casas decimais, como exige o tipo `TSDec15V2` do XSD; verificação TLS de cadeia e nome nos clients SEFIN, ADN e CNC; connect timeout de 10s.
- Para trocar de versão, altere o `composer.json`, rode `composer update nfse-nacional/nfse-php`, `composer test` e `composer run scope`.

## Rede, TLS e timeouts

- Os clients da SDK (SEFIN, ADN e CNC) usam Guzzle com cURL, apresentam o certificado A1 do emissor (opções `cert` e `cert_type` `P12` do Guzzle, a partir do caminho configurado no módulo) e verificam o certificado TLS do servidor (cadeia e nome) com o pacote de CAs do sistema ou o `curl.cainfo` do `php.ini`.
- Timeouts: connect de 10s e total de 60s por requisição. O total de 60s não corta um POST de emissão que ainda está em processamento.
- Retry da SDK: só em `GET`/`HEAD`, até 2 novas tentativas em falha de conexão ou HTTP 502, 503 ou 504. O `POST` de emissão não é repetido pela SDK. O reenvio da mesma DPS após indisponibilidade é feito pelo módulo (ver [FLUXOS.md](FLUXOS.md#indisponibilidade-da-api-503-e-timeout)).
- O botão **Testar conexão** da configuração faz uma consulta real à API e é a forma de conferir certificado, rede e CAs depois de instalar ou atualizar.

## Premissas

- O módulo não implementa HTTP, assinatura ou autenticação próprios para a API: tudo passa pela SDK.
- Só o adapter instancia a SDK. Hooks, controllers e services chamam o adapter:
  - [`src/Api/SdkAdapterInterface.php`](../src/Api/SdkAdapterInterface.php)
  - [`src/Api/NfsePhpSdkAdapter.php`](../src/Api/NfsePhpSdkAdapter.php)

## Empacotamento (`vendor-scoped/`)

O release traz as dependências em [`vendor-scoped/`](../vendor-scoped/), geradas pelo `php-scoper` ([`scoper.inc.php`](../scoper.inc.php) e [`tools/build-scoped-vendor.php`](../tools/build-scoped-vendor.php)). As bibliotecas de terceiros recebem o prefixo `OpenNfseVendor\`, para não conflitar com outros módulos do WHMCS. Ficam sem prefixo os namespaces da SDK (`Nfse\`), do gerador de PDF (`NfsePdf\`), do próprio módulo (`OpenNfse\`), as interfaces PSR (`Psr\`), a base dos DTOs da SDK (`Spatie\`) e as classes globais usadas pelo nome completo, como `\TCPDF`. Por isso o código do módulo usa a SDK com os nomes originais (`\Nfse\Nfse`, `\Nfse\Http\NfseContext` etc.).

As exclusões de `exclude-namespaces` são regex ancoradas (por exemplo, `~^Psr(\\|$)~`). Com um nome simples, o php-scoper compara por substring, e `Psr` deixava sem prefixo também o `GuzzleHttp\Psr7`. Como o nosso autoload é registrado por último, essa psr7 era atendida pela cópia do WHMCS ou de outro módulo, e uma versão antiga quebrava a Guzzle. O `tools/build-scoped-vendor.php` confere todo `namespace` declarado no resultado e interrompe o build se algum não começar com `OpenNfseVendor\` e não estiver na lista de globais (`Nfse\`, `NfsePdf\`, `Psr\` e `Spatie\`).

Só as dependências de produção entram no `vendor-scoped/`:

- O `scoper.inc.php` considera os pacotes do `vendor/composer/installed.json` que não estão em `dev-package-names`, e o build para se o resultado não bater com essa lista.
- Da SDK vai apenas `src/`. Ficam de fora `references/` (contratos, XSD, manuais e exemplos de XML e PDF com dados de terceiros), `examples/`, `scripts/`, `types/`, `tests/` e os scripts e configurações de desenvolvimento da raiz.
- Os `composer.json` e `composer.lock` dos pacotes são lidos em `build/scoped/` para gerar o `vendor-scoped/autoload.php` e depois removidos do resultado. O autoload não depende deles nem de `vendor-scoped/composer/`: usa a cópia do `ClassLoader` em `vendor-scoped/composer-classloader/`.
- O `autoload.php` faz `require_once` só dos arquivos de `autoload.files` dos pacotes de produção (funções do Guzzle, `getallheaders`, `deprecation-contracts` e os bootstraps dos polyfills `intl-normalizer` e `php80`).
- O `symfony/polyfill-intl-normalizer` está no `require` porque a SDK usa `\Normalizer` (quando existe) para normalizar textos em NFC antes de montar a DPS. Em servidores sem a extensão `intl`, a classe vem desse polyfill.

## Classes da SDK usadas pelo módulo

| Classe | Uso no módulo |
|---|---|
| `\Nfse\Nfse` | Ponto de entrada. O adapter chama `contribuinte()`. |
| `\Nfse\Http\NfseContext` | Ambiente, certificado e município. Criado em `NfsePhpSdkAdapter::makeSdk()`. |
| `\Nfse\Enums\TipoAmbiente` | `Producao` ou `Homologacao`, conforme `mod_opennfse_config.environment`. |
| `\Nfse\Dto\Nfse\DpsData` | DPS montada por `DpsBuilderService::build()`, no leiaute escolhido pelo `DpsLayoutService` (ver [LEVANTAMENTO_API_NACIONAL.md](LEVANTAMENTO_API_NACIONAL.md#leiaute-da-dps-nt-009)). |
| `\Nfse\Support\IdGenerator` | Gera o `Id` da DPS (`generateDpsId`). |
| `\Nfse\Dto\Nfse\PedRegEventoData` | Pedido de evento de cancelamento 101101, montado em `NfseService::cancelarNfse()`. |
| `\Nfse\Xml\DpsXmlBuilder` e `\Nfse\Xml\EventosXmlBuilder` | Só para registrar nos logs o XML enviado (`EMISSAO_REQUEST`, `CANCELAMENTO_REQUEST`). |
| `\Nfse\Http\Exceptions\NfseApiException` | Erro devolvido pela API, com `getRawResponse()`. |

O `MunicipioService` da SDK (voltado a prefeituras) não é usado.

## Contexto e certificado

`NfseService::buildSdkConfig()` monta a configuração, e `NfsePhpSdkAdapter::makeSdk()` cria o contexto:

```php
new \Nfse\Http\NfseContext(
    ambiente: $ambiente,               // TipoAmbiente::Producao ou ::Homologacao
    certificatePath: $certificatePath, // caminho do .pfx/.p12
    certificatePassword: $password,    // descriptografada só neste momento
    codigoMunicipio: $codigoIbge       // permite à SDK aplicar endpoint por município
);
```

- A senha do certificado fica criptografada em `mod_opennfse_config.certificate_password_enc` (`CryptoService`, com `encrypt`/`decrypt` do WHMCS).
- A resolução de endpoint (padrão nacional ou específico por município) é feita pela SDK.

## Métodos do adapter

| Adapter | Chamada na SDK | Retorno |
|---|---|---|
| `emitir($config, $dps, $pacote)` | `contribuinte()->emitir($dps, $pacote)` (pacote de esquemas do `DpsLayoutService`) | `EmitirResult`: `idDps`, `chaveAcesso`, `nfseXml` |
| `consultarNfse($config, $chave)` | `contribuinte()->consultar($chave)` | `ConsultarNfseResult`: `found`, `nfseXml` |
| `consultarDps($config, $idDps)` | `contribuinte()->consultarDps($idDps)` | `ConsultarDpsResult`: `found`, `chaveAcesso` |
| `cancelarNfse($config, $evento)` | `contribuinte()->cancelar($evento)` | `CancelarResult`: `eventoXmlGZipB64` |
| `baixarDfe($config, $nsu, $cnpj, $lote)` | `contribuinte()->baixarDfe(...)` | array com `ultimo_nsu`, `maior_nsu` e documentos (auditoria por NSU) |

Quem chama cada método:

- `emitir`: `NfseService::emitir()` (emissão, reemissão e reenvio da mesma DPS).
- `consultarNfse`: `NfseService::consultarStatus()`.
- `consultarDps`: `NfseService::consultarStatus()`, cancelamento de XML órfão sem chave no XML, `DpsApiAuditService` e o botão **Testar conexão** da configuração.
- `cancelarNfse`: `NfseService::cancelarNfse()` e `cancelarNfseOrfaPorXmlPath()`.
- `baixarDfe`: `ApiAuditService::syncByNsu()`.

## Tratamento de erros

Cada método do adapter captura as exceções e devolve um DTO (`src/Dto/`), sem deixar a exceção subir:

- `NfseApiException` → `errorType = 'api'`, com `errorMessage` e `rawResponse`.
- Qualquer outro `Throwable` → `errorType = 'tech'`, com `errorMessage`.

Na emissão, `NfseService` converte o resultado em status da nota: erro transitório (503, timeout, falha de conexão) → `PROCESSANDO`; `api` → `REJEITADA`; `tech` → `ERRO`. Ver [FLUXOS.md](FLUXOS.md#nfseserviceemitir).

Se a SDK não estiver carregada, o adapter lança `RuntimeException` com a orientação de instalar as dependências.

## Geração de PDF

O DANFS-e não usa a SDK de emissão. O PDF é gerado localmente a partir do XML salvo, por `DanfsePdfService` e `LocalNfsePdfGenerator` (TCPDF), no layout DANFSe v2.0 da NT 008 v1.02. O gerador é baseado no `paseto/nfse-nacional-pdf` v0.6 (MIT), com ajustes para ficar igual ao gerador oficial da Receita Federal. O cabeçalho segue a NT: logomarca da NFS-e, município do emitente e ambiente, sem brasão nem dados da prefeitura.

## Referências da SDK

- Repositório: <https://github.com/nfse-nacional/nfse-php>
- Contratos OpenAPI e schemas XSD: [`references/`](https://github.com/nfse-nacional/nfse-php/tree/main/references) no repositório da SDK (e em `vendor/nfse-nacional/nfse-php/references/` depois do `composer install`; não vão para o `vendor-scoped/`)
- Exemplos de uso: [`examples/`](https://github.com/nfse-nacional/nfse-php/tree/main/examples) no repositório da SDK (e em `vendor/nfse-nacional/nfse-php/examples/`)
