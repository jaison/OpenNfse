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
 * - NT 009 v1.02: pacote 20261208, mesma estrutura do 20261124 com versao
 *   1.02 (TVerNFSe só aceita 1.02). Desde 08/12/2026 a produção restrita
 *   recusa 1.00 e 1.01 com E1235 de TVerNFSe, então é o leiaute automático
 *   em homologação. Em produção a 1.02 só existe nos endpoints v2, que o
 *   addon não usa: lá o modo Automático segue a data e o leiaute aprendido.
 *
 * O pacote é sempre passado à SDK de forma explícita, para que a data de
 * virada daqui prevaleça sobre a tabela interna da biblioteca.
 *
 * No modo Automático, quando a SEFIN recusa a DPS com E1235 de leiaute, o
 * addon aprende o leiaute que ela espera (por ambiente e CNPJ do emissor, na
 * coluna dps_leiaute_detectado da configuração) e passa a usá-lo no lugar da
 * data fixa. A troca vale nos dois sentidos; o modo forçado nunca troca.
 */
final class DpsLayoutService
{
    public const MODE_AUTO = 'auto';
    public const MODE_PRE_NT009 = 'pre_nt009';
    public const MODE_NT009 = 'nt009';
    public const MODE_NT009_V102 = 'nt009_v102';

    public const LAYOUT_PRE_NT009 = 'pre_nt009';
    public const LAYOUT_NT009 = 'nt009';
    public const LAYOUT_NT009_V102 = 'nt009_v102';

    /**
     * Início da NT 009 em produção: 07/12/2026 00:00 em Brasília. O offset é
     * fixo para não depender do tzdata (ex.: se o horário de verão voltar).
     */
    public const NT009_PRODUCAO_INICIO = '2026-12-07T00:00:00-03:00';

    /** Coluna de mod_opennfse_config com os leiautes detectados (JSON, por ambiente e CNPJ). */
    public const CONFIG_DETECTED = 'dps_leiaute_detectado';

    /** Offset de Brasília para mostrar o horário da detecção. */
    private const BRASILIA_OFFSET = '-03:00';

    /** finNFSe = 0: NFS-e regular (único valor do TSRTCFinNFSe). */
    public const FIN_NFSE_REGULAR = '0';

    /** indDest = 0: o destinatário é o próprio tomador. */
    public const IND_DEST_TOMADOR = 0;

    /** Pacotes de esquemas da DPS conhecidos pela SDK (Nfse\Xml\SchemaDps). */
    public const SCHEMA_PRE_NT009 = '20260209';
    public const SCHEMA_NT009 = '20261124';
    public const SCHEMA_NT009_V102 = '20261208';

    private const SCHEMA_DPS = [
        self::LAYOUT_PRE_NT009 => self::SCHEMA_PRE_NT009,
        self::LAYOUT_NT009 => self::SCHEMA_NT009,
        self::LAYOUT_NT009_V102 => self::SCHEMA_NT009_V102,
    ];

    /**
     * versao da DPS por leiaute. O anterior à NT 009 mantém 1.00, que é o
     * que a produção aceita hoje. A NT 009 sai em 1.01 no pacote 20261124 e
     * em 1.02 no 20261208 (o TVerNFSe desse pacote só aceita 1.02).
     */
    private const VERSAO_DPS = [
        self::LAYOUT_PRE_NT009 => '1.00',
        self::LAYOUT_NT009 => '1.01',
        self::LAYOUT_NT009_V102 => '1.02',
    ];

    /** versao do pedido de evento (cancelamento) por leiaute. */
    private const VERSAO_EVENTO = [
        self::LAYOUT_PRE_NT009 => '1.01',
        self::LAYOUT_NT009 => '1.01',
        self::LAYOUT_NT009_V102 => '1.02',
    ];

    /** @return array<string, string> */
    public static function modeOptions(): array
    {
        return [
            self::MODE_AUTO => 'Automático (segue a SEFIN: troca de leiaute sozinho se ela recusar com E1235 de leiaute)',
            self::MODE_PRE_NT009 => 'Pré-NT 009 (força o leiaute anterior, pacote ' . self::SCHEMA_PRE_NT009 . ')',
            self::MODE_NT009 => 'NT 009 (força o leiaute novo, pacote ' . self::SCHEMA_NT009 . ')',
            self::MODE_NT009_V102 => 'NT 009 v1.02 (força a versão 1.02, pacote ' . self::SCHEMA_NT009_V102
                . '; em produção só nos endpoints v2)',
        ];
    }

    public static function layoutLabel(string $layout): string
    {
        return match ($layout) {
            self::LAYOUT_NT009 => 'NT 009',
            self::LAYOUT_NT009_V102 => 'NT 009 v1.02',
            default => 'Pré-NT 009',
        };
    }

    /**
     * Leiautes com a estrutura da NT 009 (finNFSe, indDest, vFatura, CNPJ
     * alfanumérico): o 1.01 (20261124) e o 1.02 (20261208).
     */
    public static function usaEstruturaNt009(string $layout): bool
    {
        return $layout === self::LAYOUT_NT009 || $layout === self::LAYOUT_NT009_V102;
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

    /**
     * $detected é o leiaute aprendido com a SEFIN (ver detectedEntry). Só vale
     * no modo Automático e, quando existe, prevalece sobre a data de virada.
     */
    public function resolve(string $mode, string $environment, \DateTimeInterface $now, ?string $detected = null): string
    {
        $mode = self::normalizeMode($mode);
        if ($mode === self::MODE_PRE_NT009) {
            return self::LAYOUT_PRE_NT009;
        }
        if ($mode === self::MODE_NT009) {
            return self::LAYOUT_NT009;
        }
        if ($mode === self::MODE_NT009_V102) {
            return self::LAYOUT_NT009_V102;
        }

        if ($detected !== null && self::isValidLayout($detected)) {
            return $detected;
        }

        if ($environment !== 'producao') {
            // Produção restrita: desde 08/12/2026 só aceita a versao 1.02.
            return self::LAYOUT_NT009_V102;
        }

        return $now >= self::productionStart() ? self::LAYOUT_NT009 : self::LAYOUT_PRE_NT009;
    }

    public function effectiveLayout(array $config, ?\DateTimeInterface $now = null): string
    {
        return $this->resolve(
            (string) ($config['dps_leiaute'] ?? self::MODE_AUTO),
            (string) ($config['environment'] ?? 'homologacao'),
            $now ?? new \DateTimeImmutable('now'),
            self::detectedEntry($config)['leiaute'] ?? null
        );
    }

    public static function isValidLayout(string $layout): bool
    {
        return isset(self::SCHEMA_DPS[$layout]);
    }

    /**
     * Leiaute do outro lado de uma recusa de ESTRUTURA (finNFSe/indDest): da
     * NT 009 (1.01 ou 1.02) volta para o anterior; do anterior vai para a NT
     * 009, que em homologação é a 1.02 e em produção a 1.01.
     */
    public static function otherLayout(string $layout, string $environment = 'producao'): string
    {
        if (self::usaEstruturaNt009($layout)) {
            return self::LAYOUT_PRE_NT009;
        }

        return $environment === 'producao' ? self::LAYOUT_NT009 : self::LAYOUT_NT009_V102;
    }

    public static function isAutomatic(array $config): bool
    {
        return self::normalizeMode((string) ($config['dps_leiaute'] ?? self::MODE_AUTO)) === self::MODE_AUTO;
    }

    /**
     * Chave do leiaute detectado: ambiente e CNPJ do emissor. Trocar o
     * ambiente ou o emissor não herda o que foi aprendido para o outro.
     */
    public static function detectedKey(array $config): string
    {
        $environment = (string) ($config['environment'] ?? 'homologacao') === 'producao' ? 'producao' : 'homologacao';

        return $environment . '|' . DocumentoFiscal::normalizar((string) ($config['cnpj_emissor'] ?? ''));
    }

    /**
     * @return array<string, array{leiaute: string, recusado: string, em: string}>
     */
    private static function detectedMap(array $config): array
    {
        $raw = trim((string) ($config[self::CONFIG_DETECTED] ?? ''));
        if ($raw === '') {
            return [];
        }
        $map = json_decode($raw, true);
        if (!is_array($map)) {
            return [];
        }

        $valid = [];
        foreach ($map as $key => $entry) {
            if (!is_string($key) || !is_array($entry)) {
                continue;
            }
            $leiaute = (string) ($entry['leiaute'] ?? '');
            if (!self::isValidLayout($leiaute)) {
                continue;
            }
            $valid[$key] = [
                'leiaute' => $leiaute,
                'recusado' => (string) ($entry['recusado'] ?? self::otherLayout($leiaute)),
                'em' => (string) ($entry['em'] ?? ''),
            ];
        }

        return $valid;
    }

    /**
     * Leiaute aprendido com a SEFIN para o ambiente e o emissor da
     * configuração, ou null. Fora do modo Automático é sempre null.
     *
     * @return array{leiaute: string, recusado: string, em: string}|null
     */
    public static function detectedEntry(array $config): ?array
    {
        if (!self::isAutomatic($config)) {
            return null;
        }

        return self::detectedMap($config)[self::detectedKey($config)] ?? null;
    }

    /**
     * Valor da coluna CONFIG_DETECTED com o leiaute $expected aprendido agora
     * para o ambiente e o emissor da configuração (as outras chaves ficam).
     */
    public static function detectedColumnWith(array $config, string $expected, string $refused, \DateTimeInterface $now): string
    {
        $map = self::detectedMap($config);
        $map[self::detectedKey($config)] = [
            'leiaute' => $expected,
            'recusado' => $refused,
            'em' => \DateTimeImmutable::createFromInterface($now)->format(\DateTimeInterface::ATOM),
        ];

        return (string) json_encode($map, JSON_UNESCAPED_SLASHES);
    }

    /**
     * Leiaute que a SEFIN espera, quando a rejeição é um E1235 de leiaute
     * (ver layoutRejectionHint); null para qualquer outro erro.
     *
     * Recusa da versao (TVerNFSe): da 1.02 volta para a 1.01; da 1.00/1.01
     * vai para a 1.02 só em homologação. Em produção os endpoints atuais não
     * recebem a 1.02, então ali não se aprende nada (fica só a mensagem).
     */
    public static function expectedLayoutFromRejection(
        string $errorMessage,
        string $layoutEnviado,
        string $environment = 'producao'
    ): ?string {
        if (stripos($errorMessage, 'E1235') === false) {
            return null;
        }
        if (self::isVersionError($errorMessage)) {
            if ($layoutEnviado === self::LAYOUT_NT009_V102) {
                return self::LAYOUT_NT009;
            }

            return $environment === 'producao' ? null : self::LAYOUT_NT009_V102;
        }
        if (!self::isLayoutStructureError($errorMessage)) {
            return null;
        }

        return self::otherLayout($layoutEnviado, $environment);
    }

    /**
     * Aviso do painel quando o modo Automático usa um leiaute aprendido, ex.:
     * "Leiaute detectado automaticamente: Pré-NT 009 (SEFIN recusou o NT 009
     * em 07/12 00:05)". Texto puro: escape com Ui::h ao mostrar.
     */
    public static function detectedNotice(array $config): ?string
    {
        $entry = self::detectedEntry($config);
        if ($entry === null) {
            return null;
        }

        $quando = self::formatDetectedAt($entry['em']);

        return 'Leiaute detectado automaticamente: ' . self::layoutLabel($entry['leiaute'])
            . ' (SEFIN recusou o ' . self::layoutLabel($entry['recusado'])
            . ($quando !== '' ? ' em ' . $quando : '') . ')';
    }

    /** Instante da detecção (ATOM) em horário de Brasília, "dd/mm hh:mm". */
    public static function formatDetectedAt(string $atom, string $format = 'd/m H:i'): string
    {
        $atom = trim($atom);
        if ($atom === '') {
            return '';
        }
        try {
            $dt = new \DateTimeImmutable($atom);
        } catch (\Throwable $e) {
            return '';
        }

        return $dt->setTimezone(new \DateTimeZone(self::BRASILIA_OFFSET))->format($format);
    }

    public function versaoDps(string $layout): string
    {
        return self::VERSAO_DPS[$layout] ?? self::VERSAO_DPS[self::LAYOUT_PRE_NT009];
    }

    /**
     * versao do pedido de evento. Fora do leiaute 1.02 fica 1.01, o valor
     * que o addon sempre enviou. No 1.02 é 1.02: o TVerNFSe do pacote
     * 20261208 só aceita 1.02, e a produção restrita recusa as outras.
     */
    public static function versaoEvento(string $layout): string
    {
        return self::VERSAO_EVENTO[$layout] ?? self::VERSAO_EVENTO[self::LAYOUT_PRE_NT009];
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
     * relógio) na hora de gerar o XML ou de enviar. Entre os dois da NT 009,
     * a versao da DPS separa o 1.01 (20261124) do 1.02 (20261208).
     */
    public static function layoutFromDps(object $dps): string
    {
        $infDps = property_exists($dps, 'infDps') ? $dps->infDps : null;
        if (!is_object($infDps)) {
            return self::LAYOUT_PRE_NT009;
        }

        $finNfse = property_exists($infDps, 'finalidadeNfse') ? $infDps->finalidadeNfse : null;
        $indDest = property_exists($infDps, 'indicadorDestinatario') ? $infDps->indicadorDestinatario : null;

        if (($finNfse === null || $finNfse === '') && $indDest === null) {
            return self::LAYOUT_PRE_NT009;
        }

        $versao = property_exists($dps, 'versao') ? trim((string) $dps->versao) : '';

        return $versao === self::VERSAO_DPS[self::LAYOUT_NT009_V102]
            ? self::LAYOUT_NT009_V102
            : self::LAYOUT_NT009;
    }

    /**
     * Pacote de esquemas de uma DPS já montada (ver layoutFromDps).
     */
    public static function schemaForDps(object $dps): string
    {
        return self::schemaPackage(self::layoutFromDps($dps));
    }

    /**
     * CNPJ alfanumérico só existe nos pacotes da NT 009 (20261124 e
     * 20261208): no 20260209 o TSCNPJ é
     * [0-9]{14} e o TSIdDPS é DPS[0-9]{42}, então a DPS sairia inválida.
     */
    public static function aceitaCnpjAlfanumerico(string $layout): bool
    {
        return self::usaEstruturaNt009($layout);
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

        $detected = self::detectedEntry($config);
        if ($detected !== null) {
            $quando = self::formatDetectedAt($detected['em'], 'd/m/Y H:i');

            return $label . ' (automático: detectado'
                . ($quando !== '' ? ' em ' . $quando : '')
                . ', a SEFIN recusou o ' . self::layoutLabel($detected['recusado']) . ')';
        }

        $environment = (string) ($config['environment'] ?? 'homologacao');
        if ($environment !== 'producao') {
            return $label . ' (automático: homologação)';
        }

        if (self::usaEstruturaNt009($layout)) {
            return $label . ' (automático: produção desde ' . self::productionStart()->format('d/m/Y H:i') . ')';
        }

        return $label . ' (automático: produção muda para NT 009 em '
            . self::productionStart()->format('d/m/Y H:i') . ')';
    }

    /**
     * Mensagem para rejeição E1235 causada por leiaute, ou null se a
     * rejeição não for desse tipo.
     */
    public static function layoutRejectionHint(
        string $errorMessage,
        string $layoutEnviado,
        string $environment = 'producao'
    ): ?string {
        if (stripos($errorMessage, 'E1235') === false) {
            return null;
        }
        if (self::isVersionError($errorMessage)) {
            $sugerido = $layoutEnviado === self::LAYOUT_NT009_V102 ? self::LAYOUT_NT009 : self::LAYOUT_NT009_V102;
            $texto = sprintf(
                'Rejeição da versão do leiaute da DPS (E1235, TVerNFSe): foi enviada a versão %s (%s) e a SEFIN '
                . 'espera o leiaute %s.',
                (new self())->versaoDps($layoutEnviado),
                self::layoutLabel($layoutEnviado),
                self::layoutLabel($sugerido)
            );
            if ($environment === 'producao' && $sugerido === self::LAYOUT_NT009_V102) {
                return $texto . ' Em produção a versão 1.02 só é aceita nos endpoints v2 da SEFIN, que o addon ainda não usa.';
            }

            return $texto . ' Ajuste "Leiaute da DPS" em Configurações > Ambiente e reenvie a nota.';
        }
        if (!self::isLayoutStructureError($errorMessage)) {
            return null;
        }

        $sugerido = self::otherLayout($layoutEnviado, $environment);

        return sprintf(
            'Rejeição de leiaute da DPS (E1235): foi enviado o leiaute %s e a SEFIN espera o leiaute %s. '
            . 'Ajuste "Leiaute da DPS" em Configurações > Ambiente e reenvie a nota.',
            self::layoutLabel($layoutEnviado),
            self::layoutLabel($sugerido)
        );
    }

    /**
     * Recusa da versao da DPS: o TVerNFSe do pacote vigente na SEFIN não
     * aceita a versao enviada (ex.: "TVerNFSe Pattern constraint failed", ou
     * o texto do libxml para o atributo versao).
     */
    private static function isVersionError(string $errorMessage): bool
    {
        if (stripos($errorMessage, 'TVerNFSe') !== false) {
            return true;
        }

        return preg_match("/attribute 'versao'[^.]*(?:pattern|not accepted|not a valid value)/i", $errorMessage) === 1;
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
