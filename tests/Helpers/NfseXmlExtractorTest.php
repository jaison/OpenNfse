<?php

declare(strict_types=1);

namespace OpenNfse\Tests\Helpers;

use OpenNfse\Helpers\NfseXmlExtractor;
use PHPUnit\Framework\TestCase;

final class NfseXmlExtractorTest extends TestCase
{
    private const XML_NFSE = <<<'XML'
<NFSe xmlns="http://www.sped.fazenda.gov.br/nfse">
    <infNFSe Id="NFS123">
        <nNFSe>00000123</nNFSe>
        <DPS>
            <infDPS>
                <dCompet>2024-05-01</dCompet>
            </infDPS>
        </DPS>
        <dhEmi>2024-05-10T14:30:00-03:00</dhEmi>
    </infNFSe>
</NFSe>
XML;

    public function testExtractNumeroNfseFromNNFSe(): void
    {
        $this->assertSame('00000123', NfseXmlExtractor::extractNumeroNfse(self::XML_NFSE));
    }

    public function testExtractNumeroNfseFallsBackToNNFSeMun(): void
    {
        $xml = <<<'XML'
<NFSe>
    <infNFSe>
        <nNFSeMun>987</nNFSeMun>
    </infNFSe>
</NFSe>
XML;
        $this->assertSame('987', NfseXmlExtractor::extractNumeroNfse($xml));
    }

    public function testExtractNumeroNfseReturnsNullWhenAbsent(): void
    {
        $xml = '<NFSe><infNFSe></infNFSe></NFSe>';
        $this->assertNull(NfseXmlExtractor::extractNumeroNfse($xml));
    }

    public function testExtractCompetenciaWithFullDate(): void
    {
        $this->assertSame('2024-05-01', NfseXmlExtractor::extractCompetencia(self::XML_NFSE));
    }

    public function testExtractCompetenciaWithYearMonthOnly(): void
    {
        $xml = '<DPS><infDPS><dCompet>2024-05</dCompet></infDPS></DPS>';
        $this->assertSame('2024-05-01', NfseXmlExtractor::extractCompetencia($xml));
    }

    public function testExtractCompetenciaWithDateTime(): void
    {
        $xml = '<DPS><infDPS><dCompet>2024-05-01T10:00:00-03:00</dCompet></infDPS></DPS>';
        $this->assertSame('2024-05-01', NfseXmlExtractor::extractCompetencia($xml));
    }

    public function testExtractCompetenciaReturnsNullForInvalidFormat(): void
    {
        $xml = '<DPS><infDPS><dCompet>maio/2024</dCompet></infDPS></DPS>';
        $this->assertNull(NfseXmlExtractor::extractCompetencia($xml));
    }

    public function testExtractEmitidaEmFromDhEmi(): void
    {
        $this->assertSame('2024-05-10 14:30:00', NfseXmlExtractor::extractEmitidaEm(self::XML_NFSE));
    }

    public function testExtractEmitidaEmFallsBackToDEmi(): void
    {
        $xml = '<NFSe><infNFSe><dEmi>2024-05-10</dEmi></infNFSe></NFSe>';
        $this->assertSame('2024-05-10 00:00:00', NfseXmlExtractor::extractEmitidaEm($xml));
    }

    public function testExtractEmitidaEmReturnsNullWhenAbsent(): void
    {
        $xml = '<NFSe><infNFSe></infNFSe></NFSe>';
        $this->assertNull(NfseXmlExtractor::extractEmitidaEm($xml));
    }

    public function testExtractChaveAcessoFromInfNfseId(): void
    {
        $this->assertSame('123', NfseXmlExtractor::extractChaveAcessoFromInfNfseId(self::XML_NFSE));
    }

    public function testExtractChaveAcessoFromInfNfseIdReturnsNullWhenAbsent(): void
    {
        $this->assertNull(NfseXmlExtractor::extractChaveAcessoFromInfNfseId('<NFSe><infNFSe /></NFSe>'));
        $this->assertNull(NfseXmlExtractor::extractChaveAcessoFromInfNfseId('<NFSe><infNFSe Id="NFS" /></NFSe>'));
    }

    public function testReturnsNullForEmptyXml(): void
    {
        $this->assertNull(NfseXmlExtractor::extractNumeroNfse(''));
        $this->assertNull(NfseXmlExtractor::extractCompetencia('   '));
        $this->assertNull(NfseXmlExtractor::extractEmitidaEm(''));
    }

    public function testReturnsNullForInvalidXml(): void
    {
        $this->assertNull(NfseXmlExtractor::extractNumeroNfse('<not><valid'));
    }

    public function testExtractValorServicoFromDpsInsideNfse(): void
    {
        $xml = <<<'XML'
<NFSe xmlns="http://www.sped.fazenda.gov.br/nfse">
    <infNFSe Id="NFS123">
        <valores><vLiq>95.00</vLiq></valores>
        <DPS>
            <infDPS>
                <valores><vServPrest><vServ>119.90</vServ></vServPrest></valores>
            </infDPS>
        </DPS>
    </infNFSe>
</NFSe>
XML;
        $this->assertSame(119.90, NfseXmlExtractor::extractValorServico($xml));
    }

    public function testExtractValorServicoReturnsNullWithoutValue(): void
    {
        $this->assertNull(NfseXmlExtractor::extractValorServico(self::XML_NFSE));
        $this->assertNull(NfseXmlExtractor::extractValorServico('<NFSe><vServ>abc</vServ></NFSe>'));
        $this->assertNull(NfseXmlExtractor::extractValorServico('não é xml'));
    }

    public function testResolveChaveAcessoUsaIdQuandoNaoHaElemento(): void
    {
        $chave = str_repeat('9', 50);
        $xml = '<NFSe><infNFSe Id="NFS' . $chave . '"><nNFSe>1</nNFSe></infNFSe></NFSe>';

        $this->assertSame($chave, NfseXmlExtractor::chaveDeInfNfseId('NFS' . $chave));
        $this->assertSame($chave, NfseXmlExtractor::resolveChaveAcesso($xml));
        $this->assertNull(NfseXmlExtractor::resolveChaveAcesso(self::XML_NFSE));
        $this->assertNull(NfseXmlExtractor::chaveDeInfNfseId('NFS' . str_repeat('1', 49)));
    }

    public function testResolveChaveAcessoPrefereElementoDe50Digitos(): void
    {
        $porElemento = str_repeat('1', 50);
        $porId = str_repeat('2', 50);
        $xml = '<NFSe><infNFSe Id="NFS' . $porId . '"><chNFSe>' . $porElemento . '</chNFSe></infNFSe></NFSe>';

        $this->assertSame($porElemento, NfseXmlExtractor::resolveChaveAcesso($xml));
    }

    public function testChaveComCnpjAlfanumerico(): void
    {
        // Cód.Mun.(7) + Amb.(1) + Tipo(1) + CNPJ 12ABC34501DE35 (exemplo da Receita) + resto numérico.
        $chave = '355030812' . '12ABC34501DE35' . str_repeat('0', 26) . '1';
        $this->assertSame(50, strlen($chave));
        $xml = '<NFSe><infNFSe Id="NFS' . $chave . '"><nNFSe>1</nNFSe></infNFSe></NFSe>';

        $this->assertSame($chave, NfseXmlExtractor::chaveDeInfNfseId('NFS' . $chave));
        $this->assertSame($chave, NfseXmlExtractor::resolveChaveAcesso($xml));
        $this->assertNull(NfseXmlExtractor::chaveDeInfNfseId('NFS' . substr($chave, 0, 49)));
        $this->assertNull(NfseXmlExtractor::chaveDeInfNfseId('NFS' . str_repeat('9', 49) . '-'));
    }

    public function testChaveDoLeiaute102ComCodigoAlfanumerico(): void
    {
        // Leiaute 1.02 (TSChaveNFSe do pacote 20261208): Cód.Mun.(7) + Amb.(1) + Tipo(1) +
        // inscrição (14) + nNFSe(13) + AAMM(4) + série(5) + código alfanumérico(4) + DV(1).
        $chave = '355030822' . '11222333000181' . '0000000000001' . '2612' . '00001' . 'A2B7' . '3';
        $this->assertSame(50, strlen($chave));
        $xml = '<NFSe versao="1.02"><infNFSe Id="NFS' . $chave . '"><nNFSe>1</nNFSe></infNFSe></NFSe>';

        $this->assertSame($chave, NfseXmlExtractor::chaveDeInfNfseId('NFS' . $chave));
        $this->assertSame($chave, NfseXmlExtractor::resolveChaveAcesso($xml));
    }
}
