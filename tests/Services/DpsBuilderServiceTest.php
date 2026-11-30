<?php

declare(strict_types=1);

namespace OpenNfse\Tests\Services;

use OpenNfse\Helpers\AddonVersion;
use OpenNfse\Services\CompraGovernamental;
use OpenNfse\Services\DpsBuilderService;
use OpenNfse\Services\DpsLayoutService;
use OpenNfse\Services\IbscbsConfig;
use OpenNfse\Services\TomadorBairroService;
use PHPUnit\Framework\TestCase;
use WHMCS\Database\Capsule;

/**
 * Gera a DPS com a SDK real (vendor/) e confere o XML.
 */
final class DpsBuilderServiceTest extends TestCase
{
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

    private function config(string $leiaute): array
    {
        return [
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
        ];
    }

    private function buildXml(array $config, array $client, string $total, string $doc = '12345678909'): string
    {
        $dps = (new DpsBuilderService())->build(
            $config,
            ['id' => 10, 'total' => $total],
            [['type' => 'Other', 'relid' => 0, 'description' => 'Hospedagem']],
            $client,
            $doc,
            7
        );

        return self::xmlFor($dps);
    }

    /** XML com o pacote que o módulo escolheu para a DPS (o mesmo do envio). */
    private static function xmlFor(object $dps): string
    {
        return (new \Nfse\Xml\DpsXmlBuilder(DpsLayoutService::schemaForDps($dps)))->build($dps);
    }

    private function clientePfSemEndereco(): array
    {
        return ['firstname' => 'Maria', 'lastname' => 'Silva', 'email' => 'maria@example.com', 'country' => 'BR'];
    }

    public function testNt009LayoutSendsFinNfseVersao101AndDescriptionAfterNbs(): void
    {
        $xml = $this->buildXml($this->config(DpsLayoutService::MODE_NT009), $this->clientePfSemEndereco(), '100.00');

        $this->assertStringContainsString('versao="1.01"', $xml);
        $this->assertMatchesRegularExpression('#<tpEmit>1</tpEmit><finNFSe>0</finNFSe><cLocEmi>#', $xml);
        $this->assertMatchesRegularExpression('#<cNBS>115031000</cNBS><xDescServ>#', $xml);
    }

    public function testPreNt009LayoutKeepsCurrentXml(): void
    {
        $config = $this->config(DpsLayoutService::MODE_PRE_NT009);
        $xml = $this->buildXml($config, $this->clientePfSemEndereco(), '100.00');

        $this->assertStringContainsString('versao="1.00"', $xml);
        $this->assertStringNotContainsString('finNFSe', $xml);
        $this->assertMatchesRegularExpression('#<tpEmit>1</tpEmit><cLocEmi>#', $xml);
        $this->assertMatchesRegularExpression('#</xDescServ><cNBS>115031000</cNBS>#', $xml);
    }

    public function testVerAplicFollowsAddonVersionWithinTwentyCharacters(): void
    {
        $xml = $this->buildXml($this->config(DpsLayoutService::MODE_NT009), $this->clientePfSemEndereco(), '100.00');

        $this->assertSame(1, preg_match('#<verAplic>([^<]*)</verAplic>#', $xml, $m));
        $this->assertSame(AddonVersion::verAplic(), $m[1]);
        $this->assertStringStartsWith('whmcs-nfse/' . preg_replace('/-.*$/', '', (string) AddonVersion::current()), $m[1]);
        $this->assertLessThanOrEqual(20, strlen($m[1]));
    }

    public function testDhEmiTemFolgaEDCompetAcompanha(): void
    {
        $xml = $this->buildXml($this->config(DpsLayoutService::MODE_NT009), $this->clientePfSemEndereco(), '100.00');

        $this->assertSame(1, preg_match('#<dhEmi>([^<]*)</dhEmi>#', $xml, $dh));
        $this->assertSame(1, preg_match('#<dCompet>([^<]*)</dCompet>#', $xml, $dc));
        $this->assertStringEndsWith('-03:00', $dh[1]);
        $this->assertLessThanOrEqual(time() - \OpenNfse\Helpers\BrasiliaTime::FOLGA_DHEMI_SECONDS, (new \DateTimeImmutable($dh[1]))->getTimestamp());
        $this->assertSame(substr($dh[1], 0, 10), $dc[1]);
    }

    public function testVServMoedaAlwaysHasTwoDecimals(): void
    {
        Capsule::$rows['tblcurrencies'] = [(object) ['code' => 'USD']];
        $cliente = [
            'companyname' => 'Acme Inc', 'email' => 'billing@acme.example', 'country' => 'US', 'currency' => 2,
            'address1' => '500 Market Street', 'city' => 'San Francisco', 'state' => 'CA', 'postcode' => '94105',
        ];

        foreach (['99.90' => '99.90', '250.00' => '250.00', '10.05' => '10.05'] as $total => $esperado) {
            $xml = $this->buildXml($this->config(DpsLayoutService::MODE_PRE_NT009), $cliente, $total, '');
            $this->assertStringContainsString('<vServMoeda>' . $esperado . '</vServMoeda>', $xml, "total $total");
        }
    }

    private function clienteComEndereco(string $address1, string $address2 = '', array $extra = []): array
    {
        return $this->clientePfSemEndereco() + $extra + [
            'address1' => $address1, 'address2' => $address2,
            'city' => 'São Paulo', 'state' => 'SP', 'postcode' => '01310-100',
        ];
    }

    private function configComPadroes(string $origemBairro = ''): array
    {
        $config = $this->config(DpsLayoutService::MODE_NT009) + [
            'tomador_numero_padrao' => 'S/N',
            'tomador_bairro_padrao' => 'CENTRO',
            'tomador_codigo_ibge_padrao' => '3550308',
        ];
        if ($origemBairro !== '') {
            $config['tomador_bairro_origem'] = $origemBairro;
            $config['tomador_bairro_customfield_id'] = 9;
        }

        return $config;
    }

    private function enderecoNacional(string $address1, string $address2 = '', string $origemBairro = '', array $extra = []): string
    {
        $xml = $this->buildXml(
            $this->configComPadroes($origemBairro),
            $this->clienteComEndereco($address1, $address2, $extra),
            '100.00'
        );
        return $this->enderecoTomador($xml);
    }

    private function enderecoTomador(string $xml): string
    {
        $this->assertMatchesRegularExpression('#<toma>.*?<end>(.*?)</end>#s', $xml);
        preg_match('#<toma>.*?<end>(.*?)</end>#s', $xml, $m);
        return $m[1];
    }

    private function bairroCustomField(string $valor): array
    {
        return [TomadorBairroService::CLIENT_KEY => $valor];
    }

    public function testExemploDaIssueComEndereco2ComoBairro(): void
    {
        $end = $this->enderecoNacional('RUA ANTÔNIO MONTEIRO DE REZENDE, 541', 'limoeiro');

        $this->assertStringContainsString(
            '<xLgr>RUA ANTÔNIO MONTEIRO DE REZENDE</xLgr><nro>541</nro><xBairro>limoeiro</xBairro>',
            $end
        );
        $this->assertStringNotContainsString('<xCpl>', $end);
    }

    public function testOrigemPadraoEhEndereco2MesmoComValorDesconhecido(): void
    {
        $end = $this->enderecoNacional('RUA X, 10', 'Jardim América', 'qualquer');
        $this->assertStringContainsString('<xBairro>Jardim América</xBairro>', $end);
        $this->assertStringNotContainsString('<xCpl>', $end);
    }

    public function testEndereco2VazioUsaBairroPadrao(): void
    {
        $end = $this->enderecoNacional('RUA X, 10', '   ', TomadorBairroService::ORIGEM_ADDRESS2);
        $this->assertStringContainsString('<xBairro>CENTRO</xBairro>', $end);
    }

    public function testModoEndereco2RestoDaLinhaVaiSozinhoParaOComplemento(): void
    {
        $end = $this->enderecoNacional('AV. BRASIL, 1500, SALA 3', 'Bela Vista');
        $this->assertStringContainsString(
            '<xLgr>AV. BRASIL</xLgr><nro>1500</nro><xCpl>SALA 3</xCpl><xBairro>Bela Vista</xBairro>',
            $end
        );
    }

    public function testModoCustomFieldBairroDoCampoEEndereco2NoComplemento(): void
    {
        $end = $this->enderecoNacional(
            'AV. BRASIL, 1500, SALA 3',
            'Bloco B',
            TomadorBairroService::ORIGEM_CUSTOMFIELD,
            $this->bairroCustomField(' Bela Vista ')
        );
        $this->assertStringContainsString(
            '<xLgr>AV. BRASIL</xLgr><nro>1500</nro><xCpl>SALA 3 - Bloco B</xCpl><xBairro>Bela Vista</xBairro>',
            $end
        );

        $end = $this->enderecoNacional(
            'RUA ANTÔNIO MONTEIRO DE REZENDE, 541',
            'limoeiro',
            TomadorBairroService::ORIGEM_CUSTOMFIELD,
            $this->bairroCustomField('Vila Nova')
        );
        $this->assertStringContainsString('<nro>541</nro><xCpl>limoeiro</xCpl><xBairro>Vila Nova</xBairro>', $end);
    }

    public function testModoCustomFieldVazioUsaBairroPadrao(): void
    {
        $end = $this->enderecoNacional('RUA X, 10', 'Casa 2', TomadorBairroService::ORIGEM_CUSTOMFIELD, $this->bairroCustomField(''));
        $this->assertStringContainsString('<xCpl>Casa 2</xCpl><xBairro>CENTRO</xBairro>', $end);

        $end = $this->enderecoNacional('RUA X, 10', 'Casa 2', TomadorBairroService::ORIGEM_CUSTOMFIELD);
        $this->assertStringContainsString('<xCpl>Casa 2</xCpl><xBairro>CENTRO</xBairro>', $end);
    }

    public function testNumeroNoNomeDaRuaNaoViraNumeroDoImovel(): void
    {
        $end = $this->enderecoNacional('RUA 7 DE SETEMBRO, 100');
        $this->assertStringContainsString('<xLgr>RUA 7 DE SETEMBRO</xLgr><nro>100</nro>', $end);

        $end = $this->enderecoNacional('RUA 7 DE SETEMBRO');
        $this->assertStringContainsString('<xLgr>RUA 7 DE SETEMBRO</xLgr><nro>S/N</nro>', $end);
        $this->assertStringNotContainsString('<xCpl>', $end);
    }

    public function testBairroEComplementoRespeitamTamanhoMaximo(): void
    {
        $end = $this->enderecoNacional('AV. BRASIL, 1500, SALA 3', str_repeat('ç', 200));
        preg_match('#<xBairro>(.*?)</xBairro>#u', $end, $m);
        $this->assertSame(60, mb_strlen($m[1]));

        $end = $this->enderecoNacional(
            'AV. BRASIL, 1500, SALA 3',
            str_repeat('ç', 200),
            TomadorBairroService::ORIGEM_CUSTOMFIELD,
            $this->bairroCustomField('Centro')
        );
        preg_match('#<xCpl>(.*?)</xCpl>#u', $end, $m);
        $this->assertSame(156, mb_strlen($m[1]));
    }

    private function clienteExterior(array $extra = []): array
    {
        return $extra + [
            'companyname' => 'Acme Inc', 'email' => 'billing@acme.example', 'country' => 'US', 'currency' => 2,
            'address1' => 'Market Street, 500, Suite 12', 'address2' => 'SoMa',
            'city' => 'San Francisco', 'state' => 'CA', 'postcode' => '94105',
        ];
    }

    public function testTomadorExteriorRecebeOMesmoTratamento(): void
    {
        Capsule::$rows['tblcurrencies'] = [(object) ['code' => 'USD']];

        $end = $this->enderecoTomador($this->buildXml($this->configComPadroes(), $this->clienteExterior(), '100.00', ''));
        $this->assertStringContainsString(
            '<xLgr>Market Street</xLgr><nro>500</nro><xCpl>Suite 12</xCpl><xBairro>SoMa</xBairro>',
            $end
        );

        $config = $this->configComPadroes(TomadorBairroService::ORIGEM_CUSTOMFIELD);
        $end = $this->enderecoTomador($this->buildXml($config, $this->clienteExterior(['address2' => 'Floor 3']), '100.00', ''));
        $this->assertStringContainsString(
            '<xLgr>Market Street</xLgr><nro>500</nro><xCpl>Suite 12 - Floor 3</xCpl><xBairro>CENTRO</xBairro>',
            $end
        );
    }

    public function testIbscbsDesligadoMantemOXmlAtual(): void
    {
        $base = $this->config(DpsLayoutService::MODE_NT009);
        $desligado = $base + ['ibscbs_enabled' => '0'];
        $semChave = $this->xmlSemRelogio($this->buildXml($base, $this->clientePfSemEndereco(), '100.00'));
        $explicito = $this->xmlSemRelogio($this->buildXml($desligado, $this->clientePfSemEndereco(), '100.00'));

        $this->assertSame($semChave, $explicito);
        $this->assertStringNotContainsString('IBSCBS', $explicito);
        $this->assertStringNotContainsString('tpEnteGov', $explicito);
        $this->assertStringNotContainsString('tpOper', $explicito);
    }

    public function testIbscbsLigadoForaDaNt009NaoEntraNoXml(): void
    {
        $config = $this->config(DpsLayoutService::MODE_PRE_NT009) + ['ibscbs_enabled' => '1'];
        $xml = $this->buildXml($config, $this->clientePfSemEndereco(), '100.00');

        $this->assertStringNotContainsString('IBSCBS', $xml);
        $this->assertStringNotContainsString('finNFSe', $xml);
    }

    public function testIbscbsLigadoNaNt009EnviaOGrupoMinimoSemGoverno(): void
    {
        $config = $this->config(DpsLayoutService::MODE_NT009) + [
            'ibscbs_enabled' => '1',
            'ibscbs_cindop' => '100301',
            'ibscbs_cst' => '000',
            'ibscbs_cclasstrib' => '000001',
            'ibscbs_inddest' => '1',
        ];
        $xml = $this->buildXml($config, $this->clientePfSemEndereco(), '100.00');

        // Pacote 20261124: indDest em infDPS, logo depois do tomador; CST e cClassTrib em IBSCBS/valores/trib.
        $this->assertMatchesRegularExpression('#</toma><indDest>0</indDest><serv>#', $xml);
        $this->assertStringContainsString(
            '<IBSCBS><cIndOp>100301</cIndOp><valores><trib><CST>000</CST><cClassTrib>000001</cClassTrib></trib></valores></IBSCBS>',
            $xml
        );
        $this->assertStringNotContainsString('<tpOper>', $xml);
        $this->assertStringNotContainsString('<tpEnteGov>', $xml);
        $this->assertSame(IbscbsConfig::CIND_OP_PADRAO, '100301');
    }

    /**
     * @dataProvider entesEOperacoes
     */
    public function testCompraGovernamentalEnviaEnteETpOper(string $ente, string $tpOper): void
    {
        $config = $this->configIbscbs() + ['compra_gov_tpoper' => $tpOper];
        $client = $this->clientePfSemEndereco() + [CompraGovernamental::CLIENT_KEY => $ente];
        $xml = $this->buildXml($config, $client, '100.00', '12345678000195');

        $this->assertStringContainsString(
            '<cIndOp>100301</cIndOp><tpOper>' . $tpOper . '</tpOper><tpEnteGov>' . $ente . '</tpEnteGov><valores>',
            $xml
        );
        $this->assertMatchesRegularExpression('#</toma><indDest>0</indDest><serv>#', $xml);
        $this->assertStringContainsString('<CST>000</CST><cClassTrib>000001</cClassTrib>', $xml);
    }

    public function testTextoDoCampoViraEnteQuatro(): void
    {
        $config = $this->configIbscbs() + ['compra_gov_tpoper' => '5'];
        $client = $this->clientePfSemEndereco() + [CompraGovernamental::CLIENT_KEY => '4 - Município'];
        $xml = $this->buildXml($config, $client, '100.00', '12345678000195');

        $this->assertStringContainsString('<tpOper>5</tpOper><tpEnteGov>4</tpEnteGov>', $xml);
    }

    public function testCampoVazioNaoEnviaGoverno(): void
    {
        $config = $this->configIbscbs() + ['compra_gov_customfield_id' => 12, 'compra_gov_tpoper' => '5'];
        $client = $this->clientePfSemEndereco() + [CompraGovernamental::CLIENT_KEY => ''];
        $xml = $this->buildXml($config, $client, '100.00');

        $this->assertStringContainsString('<IBSCBS>', $xml);
        $this->assertStringNotContainsString('<tpOper>', $xml);
        $this->assertStringNotContainsString('<tpEnteGov>', $xml);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function entesEOperacoes(): array
    {
        $casos = [];
        foreach (['1', '2', '3', '4'] as $ente) {
            foreach (['1', '4', '5'] as $tpOper) {
                $casos['ente ' . $ente . ' tpOper ' . $tpOper] = [$ente, $tpOper];
            }
        }

        return $casos;
    }

    private function configIbscbs(): array
    {
        return $this->config(DpsLayoutService::MODE_NT009) + ['ibscbs_enabled' => '1'];
    }

    private function xmlSemRelogio(string $xml): string
    {
        return (string) preg_replace('#<dhEmi>[^<]*</dhEmi>#', '<dhEmi></dhEmi>', $xml);
    }
}
