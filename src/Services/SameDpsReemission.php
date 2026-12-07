<?php

declare(strict_types=1);

namespace OpenNfse\Services;

use OpenNfse\Helpers\DocumentoFiscal;

/**
 * Reemissão de nota recusada: decide se a DPS nova reaproveita o número (id_dps) da DPS
 * anterior, como o reenvio após E2404 já faz, para não deixar lacuna na sequência.
 *
 * Reaproveita só quando é certo que a DPS anterior não virou NFS-e e que o id continua válido:
 * - a nota não tem chave de acesso;
 * - o status é REJEITADA ou ERRO com recusa certa (PreviousDpsCheck::isUncertainRejection
 *   falso: código de negócio ou de validação, como E1235);
 * - o id_dps segue o padrão e é exatamente o id que a configuração atual geraria para o mesmo
 *   número (mesmo município, CNPJ do emissor e série);
 * - o ambiente da DPS anterior, lido do XML gravado no log EMISSAO_REQUEST, é o ambiente
 *   atual. Sem esse log não há como saber, e o número não é reaproveitado.
 *
 * Nos outros casos (CANCELADA, com chave, configuração mudada, id fora do padrão, recusa
 * incerta) a emissão segue como antes: PreviousDpsCheck quando cabe e número novo.
 */
final class SameDpsReemission
{
    public const LOG_REUSED = 'REEMISSAO_MESMA_DPS';

    private const REUSABLE_STATUSES = ['REJEITADA', 'ERRO'];

    /**
     * Pré-condições que dependem só da nota e da configuração. Retorna o id_dps candidato
     * ou null; falta conferir o ambiente (ver idToReuse).
     */
    public static function candidate(?array $nota, array $config): ?string
    {
        if ($nota === null || trim((string) ($nota['chave_acesso'] ?? '')) !== '') {
            return null;
        }

        $status = strtoupper(trim((string) ($nota['status'] ?? '')));
        if (!in_array($status, self::REUSABLE_STATUSES, true)) {
            return null;
        }
        if (PreviousDpsCheck::isUncertainRejection((string) ($nota['erro_api'] ?? ''))) {
            return null;
        }

        $idDps = trim((string) ($nota['id_dps'] ?? ''));
        if (preg_match('/^DPS' . DocumentoFiscal::ID_DPS_CORPO_REGEX . '$/', $idDps) !== 1) {
            return null;
        }
        $numero = self::sequenceNumber($idDps);
        if ($numero === null || $numero <= 0) {
            return null;
        }

        $cnpj = DocumentoFiscal::normalizar((string) ($config['cnpj_emissor'] ?? ''));
        $codigoIbge = (string) ($config['codigo_ibge'] ?? '');
        $serie = (string) ($config['serie_dps'] ?? '1');
        if ($cnpj === '' || $codigoIbge === '' || !class_exists(\Nfse\Support\IdGenerator::class)) {
            return null;
        }
        if (\Nfse\Support\IdGenerator::generateDpsId($cnpj, $codigoIbge, $serie, $numero) !== $idDps) {
            return null;
        }

        return $idDps;
    }

    /**
     * id_dps a reaproveitar, ou null. $requestLog é o request do último log EMISSAO_REQUEST
     * da nota com esse id_dps (null se não houver).
     */
    public static function idToReuse(?array $nota, array $config, ?string $requestLog): ?string
    {
        $idDps = self::candidate($nota, $config);
        if ($idDps === null) {
            return null;
        }

        $ambienteAtual = (string) ($config['environment'] ?? 'homologacao') === 'producao' ? 'producao' : 'homologacao';

        return self::environmentFromRequestLog($requestLog, $idDps) === $ambienteAtual ? $idDps : null;
    }

    /**
     * Ambiente ("producao" ou "homologacao") da DPS $idDps no request de um log EMISSAO_REQUEST:
     * o tpAmb do XML enviado (_dpsXml), conferindo que o XML é dessa DPS. Sem XML, usa o
     * tipoAmbiente da DPS serializada, também conferindo o id. Null se não der para saber.
     */
    public static function environmentFromRequestLog(?string $requestLog, string $idDps): ?string
    {
        $request = json_decode((string) $requestLog, true);
        if (!is_array($request) || $idDps === '') {
            return null;
        }

        $xml = is_string($request['_dpsXml'] ?? null) ? $request['_dpsXml'] : '';
        if ($xml !== '') {
            if (strpos($xml, 'Id="' . $idDps . '"') === false) {
                return null;
            }
            if (preg_match_all('/<(?:\w+:)?tpAmb>\s*([12])\s*<\//', $xml, $m) < 1 || count(array_unique($m[1])) !== 1) {
                return null;
            }

            return self::environmentFromTpAmb($m[1][0]);
        }

        $infDps = $request['infDps'] ?? null;
        if (!is_array($infDps) || (string) ($infDps['id'] ?? '') !== $idDps) {
            return null;
        }

        return self::environmentFromTpAmb((string) ($infDps['tipoAmbiente'] ?? ''));
    }

    private static function environmentFromTpAmb(string $tpAmb): ?string
    {
        return match (trim($tpAmb)) {
            '1' => 'producao',
            '2' => 'homologacao',
            default => null,
        };
    }

    public static function sequenceNumber(string $idDps): ?int
    {
        $digits = substr(trim($idDps), -15);
        if (preg_match('/^\d{15}$/', $digits) !== 1) {
            return null;
        }

        return (int) ltrim($digits, '0') ?: 0;
    }
}
