<?php

declare(strict_types=1);

namespace OpenNfse\Tests\Services;

use OpenNfse\Exceptions\NfseValidationException;
use OpenNfse\Helpers\BrasiliaTime;
use OpenNfse\Services\DpsBuilderService;
use OpenNfse\Services\DpsLayoutService;
use PHPUnit\Framework\TestCase;
use WHMCS\Database\Capsule;

/**
 * Monta a DPS com a SDK real (vendor/) e valida o XML contra os XSD oficiais
 * que vêm na nfse-php: 20260209 (produção até 06/12/2026) e 20261124 (NT 009
 * Release 2: homologação desde 24/11/2026 e produção a partir de 07/12/2026).
 * Dados fictícios.
 */
final class DpsSchemaValidationTest extends TestCase
{
    private const SCHEMAS_DIR = __DIR__ . '/../../vendor/nfse-nacional/nfse-php/references/schemas';

    private static ?string $tmpDir = null;

    public static function tearDownAfterClass(): void
    {
        if (self::$tmpDir !== null) {
            foreach (glob(self::$tmpDir . '/*/*') ?: [] as $file) {
                @unlink($file);
            }
            foreach (glob(self::$tmpDir . '/*') ?: [] as $dir) {
                @rmdir($dir);
            }
            @rmdir(self::$tmpDir);
            self::$tmpDir = null;
        }
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        Capsule::reset();
    }

    protected function tearDown(): void
    {
        Capsule::reset();
        parent::tearDown();
    }

    /**
     * Caminho do DPS_v1.01.xsd do pacote. No 20260209 o padrão de TSSerieDPS
     * vem com ^ e $, que na sintaxe de regex do XML Schema são caracteres
     * literais (o padrão já é ancorado). O libxml os leva ao pé da letra e
     * recusaria a série "1"; a cópia temporária tira só essas âncoras.
     */
    private static function xsd(string $pacote): string
    {
        $origem = self::SCHEMAS_DIR . '/' . $pacote;
        self::assertDirectoryExists($origem, 'Pacote de esquemas ausente na SDK: ' . $pacote);

        if (self::$tmpDir === null) {
            self::$tmpDir = sys_get_temp_dir() . '/opennfse-xsd-' . bin2hex(random_bytes(4));
            mkdir(self::$tmpDir, 0700, true);
        }
        $destino = self::$tmpDir . '/' . $pacote;
        if (!is_dir($destino)) {
            mkdir($destino, 0700, true);
            foreach (glob($origem . '/*.xsd') ?: [] as $arquivo) {
                $conteudo = (string) file_get_contents($arquivo);
                $conteudo = (string) preg_replace('/(<xs:pattern value=")\^([^"]*)\$(")/', '$1$2$3', $conteudo);
                file_put_contents($destino . '/' . basename($arquivo), $conteudo);
            }
        }

        $dps = glob($destino . '/DPS_v*.xsd') ?: [];
        self::assertCount(1, $dps, 'DPS_v*.xsd ausente ou repetido no pacote ' . $pacote);

        return $dps[0];
    }

    /** @return string[] erros do libxml (vazio = válido) */
    private static function schemaErrors(string $xml, string $pacote): array
    {
        $prev = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $dom = new \DOMDocument();
            self::assertTrue($dom->loadXML($xml), 'XML mal formado');
            $ok = $dom->schemaValidate(self::xsd($pacote));
            $erros = array_map(static fn (\LibXMLError $e): string => trim($e->message), libxml_get_errors());

            return $ok ? [] : ($erros !== [] ? $erros : ['inválido']);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
        }
    }

    private static function assertValidAgainst(string $xml, string $pacote): void
    {
        $erros = self::schemaErrors($xml, $pacote);
        self::assertSame([], $erros, "DPS inválida no pacote $pacote:\n" . implode("\n", $erros) . "\n" . $xml);
    }

    private function config(string $leiaute, array $extra = []): array
    {
        return $extra + [
            'environment' => 'homologacao',
            'dps_leiaute' => $leiaute,
            'cnpj_emissor' => '12345678000195',
            'codigo_ibge' => '3550308',
            'serie_dps' => '1',
            'inscricao_municipal' => '1234567',
            'codigo_servico' => '010701',
            'nbs_padrao' => '115031000',
            'aliquota_iss' => '2.55',
            'prestador_informar_im' => '1',
            'prestador_op_simp_nac' => '3',
            'prestador_reg_ap_trib_sn' => '1',
            'prestador_reg_esp_trib' => '0',
            'tomador_numero_padrao' => 'S/N',
            'tomador_bairro_padrao' => 'CENTRO',
            'tomador_codigo_ibge_padrao' => '3550308',
        ];
    }

    private function build(array $config, array $client, string $doc, ?\DateTimeInterface $agora = null): object
    {
        return (new DpsBuilderService())->build(
            $config,
            ['id' => 10, 'total' => '149.90'],
            [['type' => 'Other', 'relid' => 0, 'description' => 'Hospedagem']],
            $client,
            $doc,
            7,
            null,
            $agora
        );
    }

    private static function xmlFor(object $dps): string
    {
        return (new \Nfse\Xml\DpsXmlBuilder(DpsLayoutService::schemaForDps($dps)))->build($dps);
    }

    private static function at(string $dateTime): \DateTimeImmutable
    {
        return new \DateTimeImmutable($dateTime);
    }

    /** @return array<string, array{0: array, 1: string}> cliente e CPF/CNPJ */
    public static function tomadores(): array
    {
        return [
            'PF sem endereço' => [
                ['firstname' => 'Maria', 'lastname' => 'Silva', 'email' => 'maria@example.com', 'country' => 'BR'],
                '12345678909',
            ],
            'PF com endereço' => [
                [
                    'firstname' => 'Maria', 'lastname' => 'Silva', 'email' => 'maria@example.com', 'country' => 'BR',
                    'address1' => 'Rua Exemplo, 100', 'address2' => 'Centro',
                    'city' => 'São Paulo', 'state' => 'SP', 'postcode' => '01310-100',
                ],
                '12345678909',
            ],
            'PJ com endereço' => [
                [
                    'companyname' => 'Empresa Exemplo Ltda', 'firstname' => 'João', 'lastname' => 'Souza',
                    'email' => 'financeiro@example.com', 'country' => 'BR',
                    'address1' => 'Av. Exemplo, 1500, Sala 3', 'address2' => 'Bela Vista',
                    'city' => 'São Paulo', 'state' => 'SP', 'postcode' => '01310-100',
                ],
                '11222333000181',
            ],
        ];
    }

    /** @return array<string, array{0: string, 1: string}> modo e pacote esperado */
    public static function leiautes(): array
    {
        return [
            'pré-NT 009' => [DpsLayoutService::MODE_PRE_NT009, DpsLayoutService::SCHEMA_PRE_NT009],
            'NT 009 Release 2' => [DpsLayoutService::MODE_NT009, DpsLayoutService::SCHEMA_NT009],
            'NT 009 v1.02' => [DpsLayoutService::MODE_NT009_V102, DpsLayoutService::SCHEMA_NT009_V102],
        ];
    }

    /** @return iterable<string, array{0: array, 1: string, 2: string, 3: string}> */
    public static function tomadorPorLeiaute(): iterable
    {
        foreach (self::tomadores() as $nomeTomador => [$cliente, $doc]) {
            foreach (self::leiautes() as $nomeLeiaute => [$modo, $pacote]) {
                yield "$nomeTomador, $nomeLeiaute" => [$cliente, $doc, $modo, $pacote];
            }
        }
    }

    /**
     * @dataProvider tomadorPorLeiaute
     */
    public function testDpsIsValidAgainstTheChosenPackage(array $cliente, string $doc, string $modo, string $pacote): void
    {
        $dps = $this->build($this->config($modo), $cliente, $doc);

        self::assertSame($pacote, DpsLayoutService::schemaForDps($dps));
        $xml = self::xmlFor($dps);
        self::assertStringContainsString(strlen($doc) === 14 ? "<CNPJ>$doc</CNPJ><xNome>" : "<CPF>$doc</CPF>", $xml);
        if (isset($cliente['postcode'])) {
            self::assertStringContainsString('<toma>', $xml);
            self::assertMatchesRegularExpression('#<toma>.*<end><endNac><cMun>\d{7}</cMun><CEP>01310100</CEP>#', $xml);
        }
        self::assertValidAgainst($xml, $pacote);
    }

    /**
     * @dataProvider leiautes
     */
    public function testNaoOptanteWithAliquotaIsValid(string $modo, string $pacote): void
    {
        $config = $this->config($modo, ['prestador_op_simp_nac' => '1', 'prestador_reg_ap_trib_sn' => '']);
        [$cliente, $doc] = self::tomadores()['PJ com endereço'];

        self::assertValidAgainst(self::xmlFor($this->build($config, $cliente, $doc)), $pacote);
    }

    /**
     * @dataProvider leiautes
     */
    public function testTomadorNoExteriorIsValid(string $modo, string $pacote): void
    {
        Capsule::$rows['tblcurrencies'] = [(object) ['code' => 'USD']];
        $cliente = [
            'companyname' => 'Acme Inc', 'email' => 'billing@acme.example', 'country' => 'US', 'currency' => 2,
            'address1' => 'Market Street, 500', 'city' => 'San Francisco', 'state' => 'CA', 'postcode' => '94105',
        ];

        $xml = self::xmlFor($this->build($this->config($modo), $cliente, ''));

        self::assertValidAgainst($xml, $pacote);
        if ($pacote !== DpsLayoutService::SCHEMA_PRE_NT009) {
            self::assertStringContainsString('<vFatura>149.90</vFatura>', $xml);
            self::assertStringNotContainsString('vServMoeda', $xml);
        } else {
            self::assertStringContainsString('<vServMoeda>149.90</vServMoeda>', $xml);
            self::assertStringNotContainsString('vFatura', $xml);
        }
    }

    public function testRelease2ShapeHasIndDestInInfDpsAndNoDestGroup(): void
    {
        [$cliente, $doc] = self::tomadores()['PF com endereço'];
        $xml = self::xmlFor($this->build($this->config(DpsLayoutService::MODE_NT009), $cliente, $doc));

        self::assertStringContainsString('versao="1.01"', $xml);
        self::assertMatchesRegularExpression('#<tpEmit>1</tpEmit><finNFSe>0</finNFSe><cLocEmi>#', $xml);
        self::assertMatchesRegularExpression('#</toma><indDest>0</indDest><serv>#', $xml);
        self::assertMatchesRegularExpression('#<cNBS>115031000</cNBS><xDescServ>#', $xml);
        self::assertStringNotContainsString('<dest>', $xml);
        self::assertStringNotContainsString('IBSCBS', $xml);
    }

    public function testPreviousShapeHasNoNt009Fields(): void
    {
        [$cliente, $doc] = self::tomadores()['PF com endereço'];
        $xml = self::xmlFor($this->build($this->config(DpsLayoutService::MODE_PRE_NT009), $cliente, $doc));

        self::assertStringContainsString('versao="1.00"', $xml);
        self::assertStringNotContainsString('finNFSe', $xml);
        self::assertStringNotContainsString('indDest', $xml);
        self::assertMatchesRegularExpression('#</xDescServ><cNBS>115031000</cNBS>#', $xml);
    }

    public function testEachShapeIsRejectedByTheOtherPackage(): void
    {
        [$cliente, $doc] = self::tomadores()['PF sem endereço'];
        $antes = self::xmlFor($this->build($this->config(DpsLayoutService::MODE_PRE_NT009), $cliente, $doc));
        $depois = self::xmlFor($this->build($this->config(DpsLayoutService::MODE_NT009), $cliente, $doc));

        self::assertNotSame([], self::schemaErrors($antes, DpsLayoutService::SCHEMA_NT009));
        self::assertNotSame([], self::schemaErrors($depois, DpsLayoutService::SCHEMA_PRE_NT009));
    }

    public function testProductionCutoverAtMidnightBrasilia(): void
    {
        [$cliente, $doc] = self::tomadores()['PJ com endereço'];
        $config = $this->config(DpsLayoutService::MODE_AUTO, ['environment' => 'producao']);

        $antes = $this->build($config, $cliente, $doc, self::at('2026-12-06T23:59:59-03:00'));
        self::assertSame(DpsLayoutService::SCHEMA_PRE_NT009, DpsLayoutService::schemaForDps($antes));
        $xmlAntes = self::xmlFor($antes);
        self::assertStringContainsString('<tpAmb>1</tpAmb>', $xmlAntes);
        self::assertStringNotContainsString('indDest', $xmlAntes);
        self::assertValidAgainst($xmlAntes, DpsLayoutService::SCHEMA_PRE_NT009);

        $depois = $this->build($config, $cliente, $doc, self::at('2026-12-07T00:00:00-03:00'));
        self::assertSame(DpsLayoutService::SCHEMA_NT009, DpsLayoutService::schemaForDps($depois));
        $xmlDepois = self::xmlFor($depois);
        self::assertStringContainsString('<indDest>0</indDest>', $xmlDepois);
        self::assertValidAgainst($xmlDepois, DpsLayoutService::SCHEMA_NT009);
    }

    public function testCutoverUsesTheSameInstantAsDhEmi(): void
    {
        [$cliente, $doc] = self::tomadores()['PF sem endereço'];
        $config = $this->config(DpsLayoutService::MODE_AUTO, ['environment' => 'producao']);

        // O envio às 00:00:30 de 07/12 já usa o pacote novo, mesmo com o dhEmi
        // recuado pela folga ainda em 06/12.
        $dps = $this->build($config, $cliente, $doc, self::at('2026-12-07T00:00:30-03:00'));
        self::assertSame(DpsLayoutService::SCHEMA_NT009, DpsLayoutService::schemaForDps($dps));
        self::assertSame(BrasiliaTime::dpsEmissao(self::at('2026-12-07T00:00:30-03:00'))['dhEmi'], $dps->infDps->dataEmissao);
        self::assertStringStartsWith('2026-12-06T23:58:30', (string) $dps->infDps->dataEmissao);
    }

    public function testHomologationUsesV102Now(): void
    {
        [$cliente, $doc] = self::tomadores()['PF sem endereço'];
        $dps = $this->build($this->config(DpsLayoutService::MODE_AUTO), $cliente, $doc, self::at('2026-12-10T10:00:00-03:00'));

        self::assertSame('1.02', $dps->versao);
        self::assertSame(DpsLayoutService::LAYOUT_NT009_V102, DpsLayoutService::layoutFromDps($dps));
        self::assertSame(DpsLayoutService::SCHEMA_NT009_V102, DpsLayoutService::schemaForDps($dps));
        $xml = self::xmlFor($dps);
        self::assertStringStartsWith('<DPS xmlns="http://www.sped.fazenda.gov.br/nfse" versao="1.02">', $xml);
        self::assertStringContainsString('<tpAmb>2</tpAmb>', $xml);
        self::assertValidAgainst($xml, DpsLayoutService::SCHEMA_NT009_V102);
        // A 1.02 não passa no pacote 20261124 (TVerNFSe 1.00|1.01) e vice-versa.
        self::assertNotSame([], self::schemaErrors($xml, DpsLayoutService::SCHEMA_NT009));
    }

    public function testV101IsRejectedByPackage20261208(): void
    {
        [$cliente, $doc] = self::tomadores()['PF sem endereço'];
        $xml = self::xmlFor($this->build($this->config(DpsLayoutService::MODE_NT009), $cliente, $doc));

        $erros = implode("\n", self::schemaErrors($xml, DpsLayoutService::SCHEMA_NT009_V102));
        self::assertStringContainsString('versao', $erros);
    }

    public function testProductionAutoStaysOnV101AfterDecemberEighth(): void
    {
        [$cliente, $doc] = self::tomadores()['PF sem endereço'];
        $config = $this->config(DpsLayoutService::MODE_AUTO, ['environment' => 'producao']);
        $dps = $this->build($config, $cliente, $doc, self::at('2026-12-10T10:00:00-03:00'));

        self::assertSame('1.01', $dps->versao);
        self::assertSame(DpsLayoutService::SCHEMA_NT009, DpsLayoutService::schemaForDps($dps));
    }

    public function testManualOverrideStillWins(): void
    {
        [$cliente, $doc] = self::tomadores()['PF sem endereço'];
        $producaoForcada = $this->config(DpsLayoutService::MODE_NT009, ['environment' => 'producao']);
        $dps = $this->build($producaoForcada, $cliente, $doc, self::at('2026-12-01T10:00:00-03:00'));
        self::assertSame(DpsLayoutService::SCHEMA_NT009, DpsLayoutService::schemaForDps($dps));

        $homologacaoForcada = $this->config(DpsLayoutService::MODE_PRE_NT009);
        $dps = $this->build($homologacaoForcada, $cliente, $doc, self::at('2026-12-10T10:00:00-03:00'));
        self::assertSame(DpsLayoutService::SCHEMA_PRE_NT009, DpsLayoutService::schemaForDps($dps));
    }

    /**
     * Com o pacote 20260209, a SDK 1.27 monta cServ na ordem antiga mesmo sem
     * finNFSe e com cNBS (combinação que ficou inválida em versões de
     * desenvolvimento da #84), e descarta o finNFSe de infDPS.
     */
    public function testSdkPreviousPackageKeepsOldCServOrderWithNbs(): void
    {
        [$cliente, $doc] = self::tomadores()['PF sem endereço'];
        $semFin = $this->build($this->config(DpsLayoutService::MODE_PRE_NT009), $cliente, $doc);
        self::assertNull($semFin->infDps->finalidadeNfse);
        $xml = (new \Nfse\Xml\DpsXmlBuilder(DpsLayoutService::SCHEMA_PRE_NT009))->build($semFin);
        self::assertMatchesRegularExpression('#<xDescServ>[^<]*</xDescServ><cNBS>115031000</cNBS>#', $xml);
        self::assertValidAgainst($xml, DpsLayoutService::SCHEMA_PRE_NT009);
    }

    // CNPJ alfanumérico (IN RFB 2.229/2024). Documentos fictícios: o exemplo
    // oficial da Receita e um com DV calculado.
    private const CNPJ_ALFA_TOMADOR = '12ABC34501DE35';
    private const CNPJ_ALFA_EMISSOR = 'AB1CD2EF000170';

    public function testTomadorComCnpjAlfanumericoValidaNoPacoteNt009(): void
    {
        [$cliente] = self::tomadores()['PJ com endereço'];
        $dps = $this->build($this->config(DpsLayoutService::MODE_NT009), $cliente, '12.abc.345/01de-35');

        self::assertSame(DpsLayoutService::SCHEMA_NT009, DpsLayoutService::schemaForDps($dps));
        $xml = self::xmlFor($dps);
        self::assertStringContainsString('<toma><CNPJ>' . self::CNPJ_ALFA_TOMADOR . '</CNPJ>', $xml);
        self::assertValidAgainst($xml, DpsLayoutService::SCHEMA_NT009);
    }

    public function testEmissorComCnpjAlfanumericoGeraIdDpsEValidaNoPacoteNt009(): void
    {
        [$cliente, $doc] = self::tomadores()['PJ com endereço'];
        $config = $this->config(DpsLayoutService::MODE_NT009, ['cnpj_emissor' => 'ab.1cd.2ef/0001-70']);
        $dps = $this->build($config, $cliente, $doc);

        $idEsperado = 'DPS3550308' . '2' . self::CNPJ_ALFA_EMISSOR . '00001' . '000000000000007';
        self::assertSame($idEsperado, $dps->infDps->id);
        self::assertSame(45, strlen($idEsperado));
        $xml = self::xmlFor($dps);
        self::assertStringContainsString('Id="' . $idEsperado . '"', $xml);
        self::assertStringContainsString('<prest><CNPJ>' . self::CNPJ_ALFA_EMISSOR . '</CNPJ>', $xml);
        self::assertValidAgainst($xml, DpsLayoutService::SCHEMA_NT009);
    }

    /**
     * O pacote 20260209 tem TSCNPJ = [0-9]{14} e TSIdDPS = DPS[0-9]{42}; o
     * 20261124 aceita [0-9A-Z]{14} e 2[0-9A-Z]{14} na inscrição do Id.
     */
    public function testPacoteAnteriorRecusaCnpjAlfanumerico(): void
    {
        [$cliente, $doc] = self::tomadores()['PJ com endereço'];
        $xml = self::xmlFor($this->build($this->config(DpsLayoutService::MODE_PRE_NT009), $cliente, $doc));
        self::assertValidAgainst($xml, DpsLayoutService::SCHEMA_PRE_NT009);

        $comTomadorAlfa = str_replace('<CNPJ>' . $doc . '</CNPJ>', '<CNPJ>' . self::CNPJ_ALFA_TOMADOR . '</CNPJ>', $xml);
        self::assertNotSame($xml, $comTomadorAlfa);
        self::assertNotSame([], self::schemaErrors($comTomadorAlfa, DpsLayoutService::SCHEMA_PRE_NT009));

        $comIdAlfa = (string) preg_replace('/Id="DPS(\d{7})2\d{14}/', 'Id="DPS${1}2' . self::CNPJ_ALFA_EMISSOR, $xml);
        self::assertNotSame($xml, $comIdAlfa);
        self::assertNotSame([], self::schemaErrors($comIdAlfa, DpsLayoutService::SCHEMA_PRE_NT009));
    }

    /** @return array<string, array{0: array, 1: string, 2: string}> config extra, documento do tomador, quem */
    public static function cnpjAlfanumericoNoLeiauteAnterior(): array
    {
        return [
            'tomador' => [[], '12.ABC.345/01DE-35', 'do tomador'],
            'emissor' => [['cnpj_emissor' => 'AB1CD2EF000170'], '11222333000181', 'do emissor'],
        ];
    }

    /**
     * @dataProvider cnpjAlfanumericoNoLeiauteAnterior
     */
    public function testLeiauteAnteriorBloqueiaCnpjAlfanumerico(array $extra, string $doc, string $quem): void
    {
        [$cliente] = self::tomadores()['PJ com endereço'];

        try {
            $this->build($this->config(DpsLayoutService::MODE_PRE_NT009, $extra), $cliente, $doc);
            self::fail('Esperava o bloqueio do CNPJ alfanumérico no pacote 20260209.');
        } catch (NfseValidationException $e) {
            self::assertStringContainsString('O CNPJ alfanumérico ' . $quem . ' só é aceito no leiaute da NT 009', $e->getMessage());
            self::assertStringContainsString('07/12/2026', $e->getMessage());
        }
    }

    public function testCnpjAlfanumericoEmProducaoSoDepoisDaVirada(): void
    {
        [$cliente] = self::tomadores()['PJ com endereço'];
        $config = $this->config(DpsLayoutService::MODE_AUTO, ['environment' => 'producao']);

        try {
            $this->build($config, $cliente, self::CNPJ_ALFA_TOMADOR, self::at('2026-12-06T23:59:59-03:00'));
            self::fail('Esperava o bloqueio antes de 07/12/2026.');
        } catch (NfseValidationException $e) {
            self::assertStringContainsString('CNPJ alfanumérico do tomador', $e->getMessage());
        }

        $depois = $this->build($config, $cliente, self::CNPJ_ALFA_TOMADOR, self::at('2026-12-07T00:00:00-03:00'));
        self::assertValidAgainst(self::xmlFor($depois), DpsLayoutService::SCHEMA_NT009);
    }

    public function testCnpjAlfanumericoComDvErradoNaoVira(): void
    {
        [$cliente] = self::tomadores()['PJ com endereço'];

        $this->expectException(NfseValidationException::class);
        $this->expectExceptionMessage('CNPJ alfanumérico do tomador inválido (dígito verificador não confere).');
        $this->build($this->config(DpsLayoutService::MODE_NT009), $cliente, '12ABC34501DE36');
    }

    public function testEmissorComCnpjAlfanumericoComDvErradoNaoVira(): void
    {
        [$cliente, $doc] = self::tomadores()['PJ com endereço'];

        $this->expectException(NfseValidationException::class);
        $this->expectExceptionMessage('CNPJ alfanumérico do emissor inválido (dígito verificador não confere).');
        $this->build($this->config(DpsLayoutService::MODE_NT009, ['cnpj_emissor' => 'AB1CD2EF000171']), $cliente, $doc);
    }

    /**
     * CPF e CNPJ numérico com máscara saem como antes (só os números) e o Id
     * da DPS não muda.
     *
     * @dataProvider leiautes
     */
    public function testDocumentosNumericosComMascaraContinuamIguais(string $modo, string $pacote): void
    {
        [$cliente] = self::tomadores()['PJ com endereço'];
        $config = $this->config($modo, ['cnpj_emissor' => '12.345.678/0001-95']);
        $dps = $this->build($config, $cliente, '11.222.333/0001-81');

        self::assertSame('DPS3550308212345678000195' . '00001' . '000000000000007', $dps->infDps->id);
        $xml = self::xmlFor($dps);
        self::assertStringContainsString('<toma><CNPJ>11222333000181</CNPJ>', $xml);
        self::assertValidAgainst($xml, $pacote);

        $pf = $this->build($this->config($modo), self::tomadores()['PF sem endereço'][0], '123.456.789-09');
        self::assertStringContainsString('<toma><CPF>12345678909</CPF>', self::xmlFor($pf));
    }
}
