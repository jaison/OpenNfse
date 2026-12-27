<?php

declare(strict_types=1);

namespace OpenNfse\Services;

use OpenNfse\Exceptions\NfseModuleException;
use OpenNfse\Exceptions\NfseValidationException;
use OpenNfse\Helpers\AddonVersion;
use OpenNfse\Helpers\BacenCurrency;
use OpenNfse\Helpers\BrasiliaTime;
use OpenNfse\Helpers\DocumentoFiscal;
use OpenNfse\Helpers\EnderecoParser;
use OpenNfse\Helpers\TextoLatino;
use WHMCS\Database\Capsule;

final class DpsBuilderService
{
    public function build(array $config, array $invoice, array $items, array $client, string $tomadorCpfCnpj, int $numeroDps, ?string $forcedIdDps = null, ?\DateTimeInterface $agora = null): object
    {
        $this->assertSdkAvailable();

        $tpAmb = ($config['environment'] ?? 'homologacao') === 'producao' ? 1 : 2;
        $tpEmit = 1;

        $cnpjEmissor = (string) ($config['cnpj_emissor'] ?? '');
        $codigoIbge = (string) ($config['codigo_ibge'] ?? '');
        $serieDps = (string) ($config['serie_dps'] ?? '1');
        $inscricaoMunicipal = (string) ($config['inscricao_municipal'] ?? '');
        $codigoServico = (string) ($config['codigo_servico'] ?? '');
        $nbsPadrao = (string) ($config['nbs_padrao'] ?? '');
        $aliquotaIss = (float) ($config['aliquota_iss'] ?? 0);

        $cnpjEmissorDigits = DocumentoFiscal::normalizar($cnpjEmissor);
        if (!DocumentoFiscal::ehCnpj($cnpjEmissorDigits)) {
            throw new NfseValidationException('CNPJ do emissor inválido.');
        }
        if (DocumentoFiscal::ehCnpjAlfanumerico($cnpjEmissorDigits) && !DocumentoFiscal::cnpjValido($cnpjEmissorDigits)) {
            throw new NfseValidationException('CNPJ alfanumérico do emissor inválido (dígito verificador não confere).');
        }

        if ($codigoIbge === '' || !ctype_digit($codigoIbge) || strlen($codigoIbge) !== 7) {
            throw new NfseValidationException('Código IBGE inválido (precisa ter 7 dígitos).');
        }

        $informarIm = (string) ($config['prestador_informar_im'] ?? '1');
        if ($informarIm === '1' && $inscricaoMunicipal === '') {
            throw new NfseValidationException('Inscrição municipal do emissor não informada.');
        }

        if ($codigoServico === '') {
            throw new NfseValidationException('Código do serviço não informado.');
        }
        $nbsDigits = preg_replace('/\D/', '', $nbsPadrao);
        if ($nbsDigits !== '' && strlen($nbsDigits) !== 9) {
            throw new NfseValidationException('NBS inválida (precisa ter 9 dígitos).');
        }

        $resolved = $this->resolveCodigoServicoAndNbs($invoice, $items, $codigoServico, $nbsDigits);
        $codigoServico = $resolved['codigo_servico'];
        $nbsDigits = $resolved['nbs'];

        $tomadorNome = $this->resolveTomadorNome($client);
        $tomadorEmail = (string) ($client['email'] ?? '');
        if ($tomadorEmail === '') {
            throw new NfseValidationException('E-mail do tomador não informado.');
        }

        $country = strtoupper(trim((string) ($client['country'] ?? '')));
        if ($country === '') {
            throw new NfseValidationException('País do tomador não informado.');
        }
        $isExterior = $country !== 'BR';

        // Valor e itens da nota pelo resolver único (fatura comum: igual à v0.1.24; agregadora de
        // Mass Pay: sem os itens das filhas que já têm nota).
        $nfseValue = (new NfseValueResolver())->resolve($invoice, $items);
        $descricao = $this->buildDescricao($invoice, $nfseValue['items']);

        $total = $nfseValue['value'];
        if ($total <= 0) {
            throw new NfseValidationException('Valor total da fatura inválido.');
        }

        $idDps = trim((string) $forcedIdDps);
        if ($idDps === '') {
            $idDps = \Nfse\Support\IdGenerator::generateDpsId($cnpjEmissorDigits, $codigoIbge, $serieDps, $numeroDps);
        }

        $prestadorNome = (string) ($config['prestador_nome'] ?? '');
        if ($tpEmit !== 1 && $prestadorNome === '') {
            throw new NfseValidationException('Razão social do prestador (xNome) não configurada.');
        }

        $prest = [
            'CNPJ' => $cnpjEmissorDigits,
        ];
        if ($tpEmit !== 1 && $prestadorNome !== '') {
            $prest['xNome'] = $prestadorNome;
        }
        if ($informarIm === '1' && $inscricaoMunicipal !== '') {
            $prest['IM'] = $inscricaoMunicipal;
        }

        $prestEmail = (string) ($config['prestador_email'] ?? '');
        if ($prestEmail !== '') {
            $prest['email'] = $prestEmail;
        }

        $prestFone = preg_replace('/\D/', '', (string) ($config['prestador_fone'] ?? ''));
        if ($prestFone) {
            $prest['fone'] = $prestFone;
        }

        $opSimpNac = (string) ($config['prestador_op_simp_nac'] ?? '');
        $regApTribSn = (string) ($config['prestador_reg_ap_trib_sn'] ?? '');
        $regEspTrib = (string) ($config['prestador_reg_esp_trib'] ?? '0');
        if ($opSimpNac === '') {
            throw new NfseValidationException('Opção Simples Nacional do prestador não configurada (opSimpNac).');
        }
        $isNaoOptanteSimples = $opSimpNac === '1';
        $prest['regTrib'] = [
            'opSimpNac' => $opSimpNac,
            'regApTribSN' => $regApTribSn !== '' ? $regApTribSn : null,
            'regEspTrib' => $regEspTrib !== '' ? $regEspTrib : '0',
        ];

        $prestCep = preg_replace('/\D/', '', (string) ($config['prestador_cep'] ?? ''));
        $prestLogradouro = (string) ($config['prestador_logradouro'] ?? '');
        $prestNumero = (string) ($config['prestador_numero'] ?? '');
        $prestComplemento = (string) ($config['prestador_complemento'] ?? '');
        $prestBairro = (string) ($config['prestador_bairro'] ?? '');

        if ($prestCep !== '' && $prestLogradouro !== '' && $prestNumero !== '' && $prestBairro !== '') {
            $prest['end'] = [
                'endNac' => [
                    'cMun' => $codigoIbge,
                    'CEP' => $prestCep,
                ],
                'xLgr' => $prestLogradouro,
                'nro' => $prestNumero,
                'xCpl' => $prestComplemento,
                'xBairro' => $prestBairro,
            ];
        }
        if ($tpEmit === 1) {
            unset($prest['end']);
        }

        $toma = [
            'xNome' => $tomadorNome,
            'email' => $tomadorEmail,
        ];

        $tomadorDigits = '';
        if (!$isExterior) {
            $tomadorDigits = DocumentoFiscal::normalizar($tomadorCpfCnpj);
            $tomadorTipo = DocumentoFiscal::tipo($tomadorDigits);
            if ($tomadorTipo === null) {
                throw new NfseValidationException('CPF/CNPJ do tomador inválido.');
            }
            if (DocumentoFiscal::ehCnpjAlfanumerico($tomadorDigits) && !DocumentoFiscal::cnpjValido($tomadorDigits)) {
                throw new NfseValidationException('CNPJ alfanumérico do tomador inválido (dígito verificador não confere).');
            }
            $tomadorIsCnpj = $tomadorTipo === DocumentoFiscal::CNPJ;
            $toma[$tomadorIsCnpj ? 'CNPJ' : 'CPF'] = $tomadorDigits;

            $cep = preg_replace('/\D/', '', (string) ($client['postcode'] ?? ''));
            if ($cep) {
                [$logradouro, $numero, $complemento, $bairro] = $this->montarEnderecoTomador($client, $config);
                if ($logradouro === '' && trim((string) ($client['address1'] ?? '')) !== '') {
                    throw new NfseValidationException(self::semCaracteresAceitos('Logradouro do tomador'));
                }
                $tomadorCodigoIbge = null;
                $cidade = (string) ($client['city'] ?? '');
                $uf = (string) ($client['state'] ?? '');
                $tomadorCodigoIbge = (new IbgeService())->getIbgeCode($cidade, $uf, $cep);
                if ($tomadorCodigoIbge === null) {
                    $tomadorCodigoIbge = (string) ($config['tomador_codigo_ibge_padrao'] ?? $codigoIbge);
                }

                $toma['end'] = [
                    'endNac' => [
                        'cMun' => $tomadorCodigoIbge,
                        'CEP' => $cep,
                    ],
                    'xLgr' => $logradouro,
                    'nro' => $numero,
                    'xCpl' => $complemento,
                    'xBairro' => $bairro,
                ];
            }
        } else {
            $toma['cNaoNIF'] = '2';

            [$logradouro, $numero, $complemento, $bairro] = $this->montarEnderecoTomador($client, $config);
            $cidade = TextoLatino::converter((string) ($client['city'] ?? ''));
            $estado = TextoLatino::converter((string) ($client['state'] ?? ''));
            $endPost = TextoLatino::converter((string) ($client['postcode'] ?? ''));

            // Campo vazio no cadastro e campo que não sobrou nada após a conversão têm mensagens diferentes.
            $obrigatorios = [
                'address1' => [$logradouro, 'Logradouro do tomador não informado.', 'Logradouro do tomador'],
                'city' => [$cidade, 'Cidade do tomador (exterior) não informada.', 'Cidade do tomador'],
                'state' => [$estado, 'Estado/Província do tomador (exterior) não informado.', 'Estado/Província do tomador'],
                'postcode' => [$endPost, 'Código postal do tomador (exterior) não informado.', 'Código postal do tomador'],
            ];
            foreach ($obrigatorios as $campo => [$valor, $naoInformado, $rotulo]) {
                if ($valor !== '') {
                    continue;
                }
                throw new NfseValidationException(
                    trim((string) ($client[$campo] ?? '')) === '' ? $naoInformado : self::semCaracteresAceitos($rotulo)
                );
            }

            $toma['end'] = [
                'endExt' => [
                    'cPais' => $country,
                    'cEndPost' => $endPost,
                    'xCidade' => $cidade,
                    'xEstProvReg' => $estado,
                ],
                'xLgr' => $logradouro,
                'nro' => $numero,
                'xCpl' => $complemento,
                'xBairro' => $bairro,
            ];
        }

        $tpRetIssqn = 1;
        $pAliq = $aliquotaIss;
        if ($opSimpNac === '2') {
            $pAliq = null;
        }
        if ($opSimpNac === '3' && $regApTribSn === '1' && $tpRetIssqn === 1) {
            $pAliq = null;
        }

        $trib = [
            'tribMun' => [
                'tribISSQN' => 1,
                'tpRetISSQN' => $tpRetIssqn,
                'pAliq' => $pAliq,
            ],
        ];
        if ($opSimpNac === '3') {
            $trib['totTrib'] = [
                'vTotTrib' => [
                    'vTotTribFed' => 0,
                    'vTotTribEst' => 0,
                    'vTotTribMun' => 0,
                ],
            ];
        } else {
            $trib['totTrib'] = [
                'indTotTrib' => 0,
            ];
        }

        $serv = [
            'locPrest' => [
                'cLocPrestacao' => $codigoIbge,
            ],
            'cServ' => [
                'cTribNac' => $codigoServico,
                'cNBS' => $nbsDigits !== '' ? $nbsDigits : null,
                'xDescServ' => $descricao,
            ],
        ];

        if ($isExterior) {
            if ($nbsDigits === '') {
                throw new NfseValidationException('Para tomador no exterior, é obrigatório informar NBS.');
            }

            // Código da tabela de moedas do Banco Central. Sem moeda no cliente, ou sem conseguir ler a moeda, vale o Real.
            $tpMoeda = BacenCurrency::REAL;
            $currencyId = (int) ($client['currency'] ?? 0);
            if ($currencyId > 0) {
                $currencyCode = '';
                try {
                    $cur = Capsule::table('tblcurrencies')->where('id', $currencyId)->first();
                    $currencyCode = strtoupper(trim((string) ($cur->code ?? '')));
                } catch (\Throwable $e) {
                    $currencyCode = '';
                }
                $bacenCode = BacenCurrency::fromIso($currencyCode);
                if ($bacenCode === null) {
                    throw new NfseValidationException(
                        'Moeda do cliente (' . $currencyCode . ') sem código na tabela de moedas do Banco Central. '
                        . 'Use uma moeda conhecida (BRL, USD, EUR…) ou informe o código numérico do Banco Central no código da moeda.'
                    );
                }
                $tpMoeda = $bacenCode;
            }

            // O valor na moeda vai em vServMoeda (pacote 20260209) ou em vFatura
            // (pacote 20261124); a chave certa é escolhida depois do leiaute.
            $comExt = [
                'mdPrestacao' => '1',
                'vincPrest' => '0',
                'tpMoeda' => $tpMoeda,
                'vServMoeda' => $this->formatDec15V2($total),
                'mecAFComexP' => '01',
                'mecAFComexT' => '01',
                'movTempBens' => '1',
                'mdic' => '0',
            ];

            $serv['comExt'] = $comExt;
        }

        // Um só instante para o dhEmi e para a escolha do leiaute. A Sefin
        // valida o XML pelo pacote vigente quando recebe a DPS, então a virada
        // segue o relógio do envio (o dhEmi só recua a folga da E0008).
        $agora = $agora !== null ? \DateTimeImmutable::createFromInterface($agora) : new \DateTimeImmutable('now');
        $layoutService = new DpsLayoutService();
        $layout = $layoutService->effectiveLayout($config, $agora);
        DpsLayoutService::assertCnpjAlfanumericoAceito(
            $layout,
            $cnpjEmissorDigits,
            $tomadorDigits
        );

        if (DpsLayoutService::usaEstruturaNt009($layout) && isset($serv['comExt']['vServMoeda'])) {
            // NT 009 Release 2: vServMoeda passou a se chamar vFatura (opcional).
            $serv['comExt']['vFatura'] = $serv['comExt']['vServMoeda'];
            unset($serv['comExt']['vServMoeda']);
        }

        // Fatura paga: o dhEmi não fica antes do pagamento.
        $emissao = BrasiliaTime::dpsEmissao($agora, BrasiliaTime::pisoPagamento($invoice));

        $infDps = [
            '@attributes' => ['Id' => $idDps],
            'tpAmb' => $tpAmb,
            'dhEmi' => $emissao['dhEmi'],
            'verAplic' => AddonVersion::verAplic(),
            'serie' => $serieDps,
            'nDPS' => (string) $numeroDps,
            'dCompet' => $emissao['dCompet'],
            'tpEmit' => $tpEmit,
        ];
        // finNFSe e indDest só existem no leiaute da NT 009 (pacotes 20261124 e 20261208),
        // e a presença deles é o que DpsLayoutService::layoutFromDps() lê para
        // escolher o pacote na hora de gerar o XML e de enviar.
        if (DpsLayoutService::usaEstruturaNt009($layout)) {
            $infDps['finNFSe'] = DpsLayoutService::FIN_NFSE_REGULAR;
        }
        $infDps += [
            'cLocEmi' => $codigoIbge,
            'prest' => $prest,
            'toma' => $toma,
        ];
        if (DpsLayoutService::usaEstruturaNt009($layout)) {
            // Obrigatório nos pacotes 20261124 e 20261208, logo depois de toma. O módulo não
            // informa destinatário diferente do tomador (sem grupo dest).
            $infDps['indDest'] = DpsLayoutService::IND_DEST_TOMADOR;
        }
        $infDps += [
            'serv' => $serv,
            'valores' => [
                'vServPrest' => [
                    'vServ' => $total,
                ],
                'trib' => $trib,
            ],
        ];

        $dps = new \Nfse\Dto\Nfse\DpsData([
            '@attributes' => ['versao' => $layoutService->versaoDps($layout)],
            'infDPS' => $infDps,
        ]);

        return $dps;
    }

    private function formatDec15V2(float $value): string
    {
        $v = round($value, 2);
        if (abs($v) < 0.00001) {
            return '0';
        }
        return number_format($v, 2, '.', '');
    }


    private function resolveCodigoServicoAndNbs(array $invoice, array $items, string $defaultCodigoServico, string $defaultNbsDigits): array
    {
        $invoiceId = (int) ($invoice['id'] ?? 0);
        if ($invoiceId <= 0) {
            return [
                'codigo_servico' => $defaultCodigoServico,
                'nbs' => $defaultNbsDigits,
            ];
        }

        $groupIds = $this->resolveGroupIdsFromInvoiceItems($items);
        if (empty($groupIds)) {
            return [
                'codigo_servico' => $defaultCodigoServico,
                'nbs' => $defaultNbsDigits,
            ];
        }

        $rows = Capsule::table('mod_opennfse_group_service_codes')
            ->whereIn('groupid', $groupIds)
            ->orderBy('updated_at', 'desc')
            ->orderBy('id', 'desc')
            ->get();

        $map = [];
        foreach ($rows as $r) {
            $gid = (int) ($r->groupid ?? 0);
            if ($gid <= 0) {
                continue;
            }
            if (isset($map[$gid])) {
                continue;
            }
            $map[$gid] = [
                'codigo_servico' => $r->codigo_servico !== null ? (string) $r->codigo_servico : '',
                'nbs' => $r->nbs !== null ? (string) $r->nbs : '',
            ];
        }

        $effectiveServicos = [];
        $effectiveNbsByServico = [];

        foreach ($groupIds as $gid) {
            $cfg = $map[$gid] ?? null;
            $serv = $cfg ? preg_replace('/\D/', '', (string) ($cfg['codigo_servico'] ?? '')) : '';
            $nbs = $cfg ? preg_replace('/\D/', '', (string) ($cfg['nbs'] ?? '')) : '';

            if ($serv === '') {
                $serv = preg_replace('/\D/', '', $defaultCodigoServico);
                $nbs = $defaultNbsDigits;
            } elseif ($nbs === '') {
                throw new NfseValidationException('NBS não configurada no mapeamento do grupo de produtos/serviços.');
            }

            if ($nbs !== '' && strlen($nbs) !== 9) {
                throw new NfseValidationException('NBS inválida no mapeamento de grupos (precisa ter 9 dígitos).');
            }

            if (!isset($effectiveNbsByServico[$serv])) {
                $effectiveNbsByServico[$serv] = [];
            }
            $effectiveNbsByServico[$serv][$nbs] = true;
            $effectiveServicos[$serv] = true;
        }

        $servicos = array_keys($effectiveServicos);
        if (count($servicos) !== 1) {
            throw new NfseValidationException('Invoice possui itens de grupos com códigos de serviço diferentes. Ajuste o mapeamento dos grupos para usar o mesmo código nesta invoice.');
        }

        $serv = (string) $servicos[0];
        $nbsSet = $effectiveNbsByServico[$serv] ?? [];
        $nbsList = array_keys($nbsSet);
        if (count($nbsList) !== 1) {
            throw new NfseValidationException('Invoice possui itens de grupos com NBS diferentes. Ajuste o mapeamento dos grupos para usar a mesma NBS nesta invoice.');
        }

        return [
            'codigo_servico' => $serv,
            'nbs' => (string) $nbsList[0],
        ];
    }

    private function resolveGroupIdsFromInvoiceItems(array $items): array
    {
        $hostingIds = [];
        foreach ($items as $it) {
            $type = (string) ($it['type'] ?? '');
            $relid = (int) ($it['relid'] ?? 0);
            if ($relid <= 0) {
                continue;
            }
            if ($type === 'Hosting') {
                $hostingIds[$relid] = true;
            }
        }

        if (empty($hostingIds)) {
            return [];
        }

        $hostingIdsList = array_keys($hostingIds);

        $rows = Capsule::table('tblhosting as h')
            ->join('tblproducts as p', 'p.id', '=', 'h.packageid')
            ->whereIn('h.id', $hostingIdsList)
            ->select(['p.gid'])
            ->get();

        $groupIds = [];
        foreach ($rows as $r) {
            $gid = (int) ($r->gid ?? 0);
            if ($gid > 0) {
                $groupIds[$gid] = true;
            }
        }

        return array_keys($groupIds);
    }

    private function resolveTomadorNome(array $client): string
    {
        $name = trim((string) ($client['companyname'] ?? ''));
        if ($name === '') {
            $first = trim((string) ($client['firstname'] ?? ''));
            $last = trim((string) ($client['lastname'] ?? ''));
            $name = trim($first . ' ' . $last);
        }
        if ($name === '') {
            throw new NfseValidationException('Nome do tomador não informado.');
        }

        $name = TextoLatino::converter($name);
        if ($name === '') {
            throw new NfseValidationException(self::semCaracteresAceitos('Nome do tomador'));
        }
        return $name;
    }

    private static function semCaracteresAceitos(string $campo): string
    {
        return $campo . ' sem caracteres aceitos pela NFS-e (use letras latinas no cadastro do cliente).';
    }

    private function buildDescricao(array $invoice, array $items): string
    {
        $invoiceId = (string) ($invoice['id'] ?? '');
        $parts = [];
        foreach ($items as $it) {
            $desc = $this->sanitizeTextForXmlContent((string) ($it['description'] ?? ''));
            if ($desc !== '') {
                $parts[] = $desc;
            }
        }
        $base = $this->sanitizeTextForXmlContent('Serviços referentes à fatura #' . $invoiceId);
        if (empty($parts)) {
            return $base;
        }

        $full = $this->sanitizeTextForXmlContent($base . ': ' . implode(' | ', $parts));
        return mb_substr($full, 0, 1900);
    }

    private function sanitizeTextForXmlContent(string $value): string
    {
        if ($value === '') {
            return '';
        }

        $value = str_replace(["\r\n", "\r", "\n", "\t"], ' ', $value);
        $value = preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $value) ?? $value;
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;

        return trim($value);
    }

    /**
     * Endereço 2 é o bairro (padrão) ou o complemento, quando o bairro vem de um custom field;
     * o texto depois do número no address1 vai sempre para o complemento.
     *
     * @return array{0: string, 1: string, 2: string, 3: string} [xLgr, nro, xCpl, xBairro]
     */
    private function montarEnderecoTomador(array $client, array $config): array
    {
        [$logradouro, $numero, $resto] = EnderecoParser::separarNumero(
            TextoLatino::converter((string) ($client['address1'] ?? ''))
        );
        $numero ??= TextoLatino::converter((string) ($config['tomador_numero_padrao'] ?? 'S/N'));
        $address2 = TextoLatino::converter((string) ($client['address2'] ?? ''));

        if (TomadorBairroService::origem($config) === TomadorBairroService::ORIGEM_CUSTOMFIELD) {
            $bairro = TextoLatino::converter((string) ($client[TomadorBairroService::CLIENT_KEY] ?? ''));
            $partesComplemento = [$resto, $address2];
        } else {
            $bairro = $address2;
            $partesComplemento = [$resto];
        }
        if ($bairro === '') {
            $bairro = TextoLatino::converter((string) ($config['tomador_bairro_padrao'] ?? ''));
        }

        $complemento = implode(' - ', array_filter($partesComplemento, static fn (string $parte): bool => $parte !== ''));

        return [
            mb_substr($logradouro, 0, 255),
            mb_substr($numero, 0, 60),
            trim(mb_substr($complemento, 0, 156)),
            trim(mb_substr($bairro, 0, 60)),
        ];
    }

    private function assertSdkAvailable(): void
    {
        if (!class_exists(\Nfse\Dto\Nfse\DpsData::class) || !class_exists(\Nfse\Support\IdGenerator::class)) {
            throw new NfseModuleException('SDK nfse-nacional/nfse-php não encontrada. Instale a pasta vendor do módulo.');
        }
    }
}
