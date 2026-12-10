<?php

/**
 * Roda em processo separado, só com o vendor-scoped/ (o autoload do runtime),
 * e imprime em JSON a DPS de homologação no modo Automático. Usado pelo
 * ScopedSdkLeiaute102Test. Dados fictícios.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit;
}

$root = dirname(__DIR__, 2);
require $root . '/vendor-scoped/autoload.php';
require $root . '/tests/Stubs/Capsule.php';

use OpenNfse\Services\DpsBuilderService;
use OpenNfse\Services\DpsLayoutService;

$config = [
    'environment' => 'homologacao',
    'dps_leiaute' => DpsLayoutService::MODE_AUTO,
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

$dps = (new DpsBuilderService())->build(
    $config,
    ['id' => 10, 'total' => '149.90'],
    [['type' => 'Other', 'relid' => 0, 'description' => 'Hospedagem']],
    ['firstname' => 'Maria', 'lastname' => 'Silva', 'email' => 'maria@example.com', 'country' => 'BR'],
    '12345678909',
    7,
    null,
    new DateTimeImmutable('2026-12-10T10:00:00-03:00')
);

$schema = DpsLayoutService::schemaForDps($dps);

echo json_encode([
    'sdk' => (new ReflectionClass(\Nfse\Xml\SchemaDps::class))->getFileName(),
    'guzzle' => class_exists(\OpenNfseVendor\GuzzleHttp\Client::class),
    'layout' => DpsLayoutService::layoutFromDps($dps),
    'schema' => $schema,
    'versoes' => \Nfse\Xml\SchemaDps::versoesDps($schema),
    'xml' => (new \Nfse\Xml\DpsXmlBuilder($schema))->build($dps),
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
