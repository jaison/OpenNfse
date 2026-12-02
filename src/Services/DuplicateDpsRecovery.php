<?php

declare(strict_types=1);

namespace OpenNfse\Services;

use OpenNfse\Api\SdkAdapterInterface;
use OpenNfse\Dto\ConsultarDpsResult;
use OpenNfse\Helpers\NfseXmlExtractor;

/**
 * Regras do E0014: a SEFIN recusa a DPS porque já existe uma NFS-e com a mesma série, número,
 * município e emissor. Acontece quando o primeiro envio foi autorizado mas a resposta não chegou
 * e a mesma DPS foi enviada de novo. A nota existente só é vinculada à fatura se for desta DPS
 * e tiver o mesmo tomador e o mesmo valor do serviço.
 */
final class DuplicateDpsRecovery
{
    public const LOG_TYPE = 'E0014_RECUPERACAO';

    public static function isDuplicateDpsError(?string $message): bool
    {
        return $message !== null && preg_match('/\bE0014\b/', $message) === 1;
    }

    /**
     * Procura na SEFIN a NFS-e da DPS (consulta da DPS e, com a chave, da NFS-e) e confere
     * com a DPS informada. Sem a chave e o XML, devolve o motivo e, quando a consulta da DPS
     * não trouxe a chave, o resultado dela em 'dps'.
     *
     * @return array{chave: string, nfseXml: string}|array{reason: string, dps?: ConsultarDpsResult}
     */
    public static function lookup(SdkAdapterInterface $adapter, array $sdkConfig, string $idDps, ?string $dpsXml): array
    {
        if ($dpsXml === null || trim($dpsXml) === '') {
            return ['reason' => 'não foi possível montar o XML da DPS para comparar'];
        }

        $dpsResp = $adapter->consultarDps($sdkConfig, $idDps);
        $chave = trim((string) ($dpsResp->chaveAcesso ?? ''));
        if (!$dpsResp->found || $chave === '') {
            return [
                'reason' => 'a consulta da DPS na SEFIN não retornou a chave de acesso'
                    . ($dpsResp->errorMessage ? ' (' . $dpsResp->errorMessage . ')' : ''),
                'dps' => $dpsResp,
            ];
        }

        $nfseResp = $adapter->consultarNfse($sdkConfig, $chave);
        $nfseXml = (string) ($nfseResp->nfseXml ?? '');
        if (!$nfseResp->found || trim($nfseXml) === '') {
            return ['reason' => 'a consulta da NFS-e na SEFIN não retornou o XML'
                . ($nfseResp->errorMessage ? ' (' . $nfseResp->errorMessage . ')' : '')];
        }

        $mismatch = self::mismatchReason($nfseXml, $idDps, $dpsXml);
        if ($mismatch !== null) {
            return ['reason' => $mismatch];
        }

        return ['chave' => $chave, 'nfseXml' => $nfseXml];
    }

    /**
     * Confere a NFS-e encontrada contra a DPS enviada.
     *
     * @return string|null null quando confere; senão, o que não confere
     */
    public static function mismatchReason(string $nfseXml, string $idDps, string $dpsXml): ?string
    {
        $idNaNota = NfseXmlExtractor::extractIdDps($nfseXml);
        if ($idNaNota === null || $idNaNota !== $idDps) {
            return 'a NFS-e encontrada é de outra DPS';
        }

        $tomadorNota = NfseXmlExtractor::extractTomadorDocumento($nfseXml);
        $tomadorDps = NfseXmlExtractor::extractTomadorDocumento($dpsXml);
        if ($tomadorNota !== $tomadorDps) {
            return 'o tomador da NFS-e encontrada é outro';
        }

        $valorNota = NfseXmlExtractor::extractValorServico($nfseXml);
        $valorDps = NfseXmlExtractor::extractValorServico($dpsXml);
        if ($valorNota === null || $valorDps === null || abs($valorNota - $valorDps) >= 0.005) {
            return 'o valor do serviço da NFS-e encontrada é outro';
        }

        return null;
    }

    /**
     * A NFS-e foi encontrada, mas não é desta DPS, deste tomador ou deste valor.
     */
    public static function isBindingMismatch(string $reason): bool
    {
        return in_array($reason, [
            'a NFS-e encontrada é de outra DPS',
            'o tomador da NFS-e encontrada é outro',
            'o valor do serviço da NFS-e encontrada é outro',
        ], true);
    }

    /**
     * Mensagem da nota quando a recuperação automática não pôde confirmar a NFS-e existente.
     */
    public static function unresolvedMessage(string $idDps, string $reason, string $apiError): string
    {
        $serie = '';
        $numero = '';
        // idDPS: "DPS" + município (7) + tipo de inscrição (1) + inscrição (14) + série (5) + número (15).
        if (preg_match('/^DPS\d{7}\d[0-9A-Z]{14}(\d{5})(\d{15})$/', $idDps, $m) === 1) {
            $serie = (string) (int) $m[1];
            $numero = (string) (int) $m[2];
        }
        $dps = $serie !== '' ? sprintf(' (série %s, DPS nº %s)', $serie, $numero) : '';

        return sprintf(
            'A SEFIN já tem uma NFS-e para esta DPS%s, mas não foi possível vinculá-la a esta fatura: %s. '
            . 'Confira a nota no Emissor Nacional. Se for desta fatura, use Consultar Status. Não reemita, para não gerar outra nota. Detalhe: %s',
            $dps,
            $reason,
            $apiError
        );
    }
}
