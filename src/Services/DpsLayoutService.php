<?php

declare(strict_types=1);

namespace OpenNfse\Services;

use OpenNfse\Exceptions\NfseValidationException;
use OpenNfse\Helpers\DocumentoFiscal;

/**
 * Decide qual leiaute da DPS enviar e, com ele, o pacote de esquemas (XSD)
 * que a SDK usa para montar o XML. É o único lugar que faz essa escolha.
 *
 * - Pré-NT 009: pacote 20260209, o vigente em produção até 06/12/2026.
 * - NT 009 (Release 2): pacote 20261124. finNFSe e indDest em infDPS,
 *   xDescServ depois de cNBS. Vale em homologação (produção restrita) desde
 *   24/11/2026 e em produção a partir de NT009_PRODUCAO_INICIO.
 *
 * O pacote é sempre passado à SDK de forma explícita, para que a data de
 * virada daqui prevaleça sobre a tabela interna da biblioteca.
 */
final class DpsLayoutService
{
    public const MODE_AUTO = 'auto';
    public const MODE_PRE_NT009 = 'pre_nt009';
    public const MODE_NT009 = 'nt009';

    public const LAYOUT_PRE_NT009 = 'pre_nt009';
    public const LAYOUT_NT009 = 'nt009';

    /**
     * Início da NT 009 em produção: 07/12/2026 00:00 em Brasília. O offset é
     * fixo para não depender do tzdata (ex.: se o horário de verão voltar).
     */
    public const NT009_PRODUCAO_INICIO = '2026-12-07T00:00:00-03:00';

    /** finNFSe = 0: NFS-e regular (único valor do TSRTCFinNFSe). */
    public const FIN_NFSE_REGULAR = '0';

    /** indDest = 0: o destinatário é o próprio tomador. */
    public const IND_DEST_TOMADOR = 0;

    /** Pacotes de esquemas da DPS conhecidos pela SDK (Nfse\Xml\SchemaDps). */
    public const SCHEMA_PRE_NT009 = '20260209';
    public const SCHEMA_NT009 = '20261124';

    private const SCHEMA_DPS = [
        self::LAYOUT_PRE_NT009 => self::SCHEMA_PRE_NT009,
        self::LAYOUT_NT009 => self::SCHEMA_NT009,
    ];

    /**
     * versao da DPS por leiaute. O anterior à NT 009 mantém 1.00, que é o
     * que a produção aceita hoje. A NT 009 só existe no pacote 1.01.
     */
    private const VERSAO_DPS = [
        self::LAYOUT_PRE_NT009 => '1.00',
        self::LAYOUT_NT009 => '1.01',
    ];

    /** @return array<string, string> */
    public static function modeOptions(): array
    {
        return [
            self::MODE_AUTO => 'Automático (NT 009 em homologação; em produção a partir de 07/12/2026)',
            self::MODE_PRE_NT009 => 'Pré-NT 009 (força o leiaute anterior, pacote ' . self::SCHEMA_PRE_NT009 . ')',
            self::MODE_NT009 => 'NT 009 (força o leiaute novo, pacote ' . self::SCHEMA_NT009 . ')',
        ];
    }

    public static function layoutLabel(string $layout): string
    {
        return $layout === self::LAYOUT_NT009 ? 'NT 009' : 'Pré-NT 009';
    }

    public static function isValidMode(string $mode): bool
    {
        return array_key_exists($mode, self::modeOptions());
    }

    public static function normalizeMode(?string $mode): string
    {
        $mode = trim((string) $mode);

        return self::isValidMode($mode) ? $mode : self::MODE_AUTO;
    }

    public static function productionStart(): \DateTimeImmutable
    {
        return new \DateTimeImmutable(self::NT009_PRODUCAO_INICIO);
    }

    public function resolve(string $mode, string $environment, \DateTimeInterface $now): string
    {
        $mode = self::normalizeMode($mode);
        if ($mode === self::MODE_PRE_NT009) {
            return self::LAYOUT_PRE_NT009;
        }
        if ($mode === self::MODE_NT009) {
            return self::LAYOUT_NT009;
        }

        if ($environment !== 'producao') {
            return self::LAYOUT_NT009;
        }

        return $now >= self::productionStart() ? self::LAYOUT_NT009 : self::LAYOUT_PRE_NT009;
    }

    public function effectiveLayout(array $config, ?\DateTimeInterface $now = null): string
    {
        return $this->resolve(
            (string) ($config['dps_leiaute'] ?? self::MODE_AUTO),
            (string) ($config['environment'] ?? 'homologacao'),
            $now ?? new \DateTimeImmutable('now')
        );
    }

    public function versaoDps(string $layout): string
    {
        return self::VERSAO_DPS[$layout] ?? self::VERSAO_DPS[self::LAYOUT_PRE_NT009];
    }

    /**
     * Pacote de esquemas da SDK para o leiaute.
     */
    public static function schemaPackage(string $layout): string
    {
        return self::SCHEMA_DPS[$layout] ?? self::SCHEMA_DPS[self::LAYOUT_PRE_NT009];
    }

    /**
     * Leiaute de uma DPS já montada pelo DpsBuilderService. Só o leiaute da
     * NT 009 preenche finNFSe e indDest em infDPS, então a própria DPS diz
     * qual pacote usar e a decisão não precisa ser refeita (nem depender do
     * relógio) na hora de gerar o XML ou de enviar.
     */
    public static function layoutFromDps(object $dps): string
    {
        $infDps = property_exists($dps, 'infDps') ? $dps->infDps : null;
        if (!is_object($infDps)) {
            return self::LAYOUT_PRE_NT009;
        }

        $finNfse = property_exists($infDps, 'finalidadeNfse') ? $infDps->finalidadeNfse : null;
        $indDest = property_exists($infDps, 'indicadorDestinatario') ? $infDps->indicadorDestinatario : null;

        return ($finNfse !== null && $finNfse !== '') || $indDest !== null
            ? self::LAYOUT_NT009
            : self::LAYOUT_PRE_NT009;
    }

    /**
     * Pacote de esquemas de uma DPS já montada (ver layoutFromDps).
     */
    public static function schemaForDps(object $dps): string
    {
        return self::schemaPackage(self::layoutFromDps($dps));
    }

    /**
     * CNPJ alfanumérico só existe no pacote 20261124: no 20260209 o TSCNPJ é
     * [0-9]{14} e o TSIdDPS é DPS[0-9]{42}, então a DPS sairia inválida.
     */
    public static function aceitaCnpjAlfanumerico(string $layout): bool
    {
        return $layout === self::LAYOUT_NT009;
    }

    /**
     * Mensagem quando o leiaute da DPS não aceita CNPJ alfanumérico. $quem é
     * "do emissor" ou "do tomador".
     */
    public static function mensagemCnpjAlfanumericoNoLeiauteAnterior(string $quem): string
    {
        return sprintf(
            'O CNPJ alfanumérico %s só é aceito no leiaute da NT 009 (pacote %s). O leiaute em uso, %s (pacote %s), '
            . 'aceita só CNPJ numérico. Em produção o leiaute novo vale a partir de %s; se o leiaute estiver forçado '
            . 'em Configurações, volte para Automático.',
            $quem,
            self::SCHEMA_NT009,
            self::layoutLabel(self::LAYOUT_PRE_NT009),
            self::SCHEMA_PRE_NT009,
            self::productionStart()->format('d/m/Y')
        );
    }

    /**
     * Bloqueia a DPS com CNPJ alfanumérico (emissor ou tomador) no leiaute
     * que não o aceita, em vez de enviar um XML inválido à SEFIN.
     *
     * @throws NfseValidationException
     */
    public static function assertCnpjAlfanumericoAceito(string $layout, string $cnpjEmissor, string $tomadorDocumento = ''): void
    {
        if (self::aceitaCnpjAlfanumerico($layout)) {
            return;
        }
        if (DocumentoFiscal::ehCnpjAlfanumerico($cnpjEmissor)) {
            throw new NfseValidationException(self::mensagemCnpjAlfanumericoNoLeiauteAnterior('do emissor'));
        }
        if ($tomadorDocumento !== '' && DocumentoFiscal::ehCnpjAlfanumerico($tomadorDocumento)) {
            throw new NfseValidationException(self::mensagemCnpjAlfanumericoNoLeiauteAnterior('do tomador'));
        }
    }

    /**
     * Texto curto para a tela de configuração.
     */
    public function describe(array $config, ?\DateTimeInterface $now = null): string
    {
        $mode = self::normalizeMode((string) ($config['dps_leiaute'] ?? self::MODE_AUTO));
        $layout = $this->effectiveLayout($config, $now);
        $label = self::layoutLabel($layout) . ' (pacote ' . self::schemaPackage($layout) . ')';

        if ($mode !== self::MODE_AUTO) {
            return $label . ' (forçado na configuração)';
        }

        $environment = (string) ($config['environment'] ?? 'homologacao');
        if ($environment !== 'producao') {
            return $label . ' (automático: homologação)';
        }

        if ($layout === self::LAYOUT_NT009) {
            return $label . ' (automático: produção desde ' . self::productionStart()->format('d/m/Y H:i') . ')';
        }

        return $label . ' (automático: produção muda para NT 009 em '
            . self::productionStart()->format('d/m/Y H:i') . ')';
    }

    /**
     * Mensagem para rejeição E1235 causada por leiaute, ou null se a
     * rejeição não for desse tipo.
     */
    public static function layoutRejectionHint(string $errorMessage, string $layoutEnviado): ?string
    {
        if (stripos($errorMessage, 'E1235') === false) {
            return null;
        }
        if (!self::isLayoutStructureError($errorMessage)) {
            return null;
        }

        $sugerido = $layoutEnviado === self::LAYOUT_NT009 ? self::LAYOUT_PRE_NT009 : self::LAYOUT_NT009;

        return sprintf(
            'Rejeição de leiaute da DPS (E1235): foi enviado o leiaute %s e a SEFIN espera o leiaute %s. '
            . 'Ajuste "Leiaute da DPS" em Configurações > Ambiente e reenvie a nota.',
            self::layoutLabel($layoutEnviado),
            self::layoutLabel($sugerido)
        );
    }

    /**
     * Erro de ESTRUTURA do schema causado pelo leiaute: elemento cLocEmi,
     * finNFSe ou indDest fora do lugar, ou lista de esperados que pede finNFSe
     * ou indDest. Erros de VALOR (ex.: cLocEmi com código IBGE inválido) ficam
     * de fora.
     */
    private static function isLayoutStructureError(string $errorMessage): bool
    {
        $elemento = "'(?:[^']*:)?(?:cLocEmi|finNFSe|indDest)'";
        if (preg_match('/has invalid child element ' . $elemento . '/i', $errorMessage) === 1) {
            return true;
        }
        if (preg_match('/Element ' . $elemento . ': This element is not expected/i', $errorMessage) === 1) {
            return true;
        }

        return stripos($errorMessage, 'has invalid child element') !== false
            && preg_match('/expected:?[^.]*(?:finNFSe|indDest)/i', $errorMessage) === 1;
    }
}
