<?php

declare(strict_types=1);

namespace OpenNfse\Tests\Services;

use OpenNfse\Services\DpsLayoutService;
use PHPUnit\Framework\TestCase;

/**
 * O runtime carrega a SDK do vendor-scoped/ (bootstrap.php), não do vendor/.
 * Este teste monta a DPS 1.02 num processo só com o vendor-scoped/autoload.php
 * e valida o XML contra o XSD do pacote 20261208 que vem no vendor/.
 */
final class ScopedSdkLeiaute102Test extends TestCase
{
    private const ROOT = __DIR__ . '/../..';

    public function testScopedSdkBuildsV102DpsInHomologation(): void
    {
        $scoped = self::ROOT . '/vendor-scoped/autoload.php';
        self::assertFileExists($scoped);

        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/scoped-sdk-leiaute-1-02.php') . ' 2>&1';
        $saida = (string) shell_exec($cmd);
        $dados = json_decode($saida, true);
        self::assertIsArray($dados, "Saída do processo com o vendor-scoped:\n" . $saida);

        self::assertStringContainsString('/vendor-scoped/nfse-nacional/nfse-php/', str_replace('\\', '/', $dados['sdk']));
        self::assertTrue($dados['guzzle'], 'Guzzle prefixado ausente no vendor-scoped.');
        self::assertSame(DpsLayoutService::LAYOUT_NT009_V102, $dados['layout']);
        self::assertSame(DpsLayoutService::SCHEMA_NT009_V102, $dados['schema']);
        self::assertSame(['1.02'], $dados['versoes']);
        self::assertStringStartsWith('<DPS xmlns="http://www.sped.fazenda.gov.br/nfse" versao="1.02">', $dados['xml']);
        self::assertStringContainsString('<finNFSe>0</finNFSe>', $dados['xml']);
        self::assertStringContainsString('<indDest>0</indDest>', $dados['xml']);

        $xsd = self::ROOT . '/vendor/nfse-nacional/nfse-php/references/schemas/20261208/DPS_v1.02.xsd';
        self::assertFileExists($xsd);
        $prev = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $dom = new \DOMDocument();
            self::assertTrue($dom->loadXML($dados['xml']));
            $ok = $dom->schemaValidate($xsd);
            $erros = array_map(static fn (\LibXMLError $e): string => trim($e->message), libxml_get_errors());
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
        }
        self::assertTrue($ok, "DPS do vendor-scoped inválida no 20261208:\n" . implode("\n", $erros));
    }
}
