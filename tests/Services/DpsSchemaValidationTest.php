<?php

declare(strict_types=1);

namespace OpenNfse\Tests\Services;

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

        return $destino . '/DPS_v1.01.xsd';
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
        if ($pacote === DpsLayoutService::SCHEMA_NT009) {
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

    public function testHomologationUsesRelease2Now(): void
    {
        [$cliente, $doc] = self::tomadores()['PF sem endereço'];
        $dps = $this->build($this->config(DpsLayoutService::MODE_AUTO), $cliente, $doc, self::at('2026-11-30T10:00:00-03:00'));

        self::assertSame(DpsLayoutService::SCHEMA_NT009, DpsLayoutService::schemaForDps($dps));
        $xml = self::xmlFor($dps);
        self::assertStringContainsString('<tpAmb>2</tpAmb>', $xml);
        self::assertValidAgainst($xml, DpsLayoutService::SCHEMA_NT009);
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

    private function configIbscbs(string $modo, array $extra = []): array
    {
        return $this->config($modo, $extra + [
            'ibscbs_enabled' => '1',
            'ibscbs_cindop' => '100301',
            'ibscbs_cst' => '000',
            'ibscbs_cclasstrib' => '000001',
        ]);
    }

    /**
     * Grupos do IBS/CBS montados pelo módulo, gerados nos dois pacotes da SDK.
     *
     * @return array<string, array{0: ?string, 1: string}> ente público e tpOper
     */
    public static function gruposIbscbs(): array
    {
        return [
            'IBSCBS mínimo' => [null, '5'],
            'compra gov ente 3 tpOper 5' => ['3', '5'],
            'compra gov ente 4 tpOper 5' => ['4', '5'],
            'compra gov ente 4 tpOper 1' => ['4', '1'],
        ];
    }

    /**
     * @return iterable<string, array{0: ?string, 1: string, 2: string}>
     */
    public static function gruposIbscbsPorPacote(): iterable
    {
        foreach (self::gruposIbscbs() as $nome => [$ente, $tpOper]) {
            foreach ([DpsLayoutService::SCHEMA_PRE_NT009, DpsLayoutService::SCHEMA_NT009] as $pacote) {
                yield "$nome, $pacote" => [$ente, $tpOper, $pacote];
            }
        }
    }

    private function buildIbscbs(?string $ente, string $tpOper): object
    {
        [$cliente] = self::tomadores()['PJ com endereço'];
        if ($ente !== null) {
            $cliente[\OpenNfse\Services\CompraGovernamental::CLIENT_KEY] = $ente;
        }

        return $this->build(
            $this->configIbscbs(DpsLayoutService::MODE_NT009, ['compra_gov_tpoper' => $tpOper]),
            $cliente,
            '11222333000181'
        );
    }

    /**
     * @dataProvider gruposIbscbsPorPacote
     */
    public function testIbscbsGroupIsValidInBothPackages(?string $ente, string $tpOper, string $pacote): void
    {
        $dps = $this->buildIbscbs($ente, $tpOper);
        self::assertSame(DpsLayoutService::SCHEMA_NT009, DpsLayoutService::schemaForDps($dps));

        $xml = (new \Nfse\Xml\DpsXmlBuilder($pacote))->build($dps);
        self::assertValidAgainst($xml, $pacote);

        self::assertMatchesRegularExpression('#<IBSCBS>.*<cIndOp>100301</cIndOp>#', $xml);
        if ($ente !== null) {
            self::assertStringContainsString('<tpOper>' . $tpOper . '</tpOper><tpEnteGov>' . $ente . '</tpEnteGov>', $xml);
        } else {
            self::assertStringNotContainsString('tpEnteGov', $xml);
        }

        if ($pacote === DpsLayoutService::SCHEMA_PRE_NT009) {
            // 20260209: finNFSe e indDest só dentro do IBSCBS; CST e cClassTrib em gIBSCBS.
            self::assertMatchesRegularExpression('#<tpEmit>1</tpEmit><cLocEmi>#', $xml);
            self::assertMatchesRegularExpression('#</toma><serv>#', $xml);
            self::assertStringContainsString('<IBSCBS><finNFSe>0</finNFSe>', $xml);
            self::assertMatchesRegularExpression('#<IBSCBS>.*<indDest>0</indDest>.*</IBSCBS>#', $xml);
            self::assertStringContainsString('<gIBSCBS><CST>000</CST><cClassTrib>000001</cClassTrib>', $xml);
        } else {
            // 20261124: finNFSe e indDest em infDPS; CST e cClassTrib direto em trib.
            self::assertMatchesRegularExpression('#<tpEmit>1</tpEmit><finNFSe>0</finNFSe><cLocEmi>#', $xml);
            self::assertMatchesRegularExpression('#</toma><indDest>0</indDest><serv>#', $xml);
            self::assertMatchesRegularExpression('#<IBSCBS>((?!indDest|finNFSe).)*</IBSCBS>#', $xml);
            self::assertStringContainsString('<trib><CST>000</CST><cClassTrib>000001</cClassTrib></trib>', $xml);
            self::assertStringNotContainsString('gIBSCBS', $xml);
        }
    }

    public function testIbscbsIsOnlySentInTheNt009Layout(): void
    {
        [$cliente, $doc] = self::tomadores()['PJ com endereço'];
        $dps = $this->build($this->configIbscbs(DpsLayoutService::MODE_PRE_NT009), $cliente, $doc);

        self::assertSame(DpsLayoutService::SCHEMA_PRE_NT009, DpsLayoutService::schemaForDps($dps));
        $xml = self::xmlFor($dps);
        self::assertStringNotContainsString('IBSCBS', $xml);
        self::assertValidAgainst($xml, DpsLayoutService::SCHEMA_PRE_NT009);
    }
}

