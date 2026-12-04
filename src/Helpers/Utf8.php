<?php

declare(strict_types=1);

namespace OpenNfse\Helpers;

/**
 * Texto lido do banco pode chegar em latin1 quando a conexão do WHMCS usa charset latin1,
 * mesmo com as tabelas do addon em utf8mb4. Estas funções deixam esse texto em UTF-8 válido
 * antes de ir para HTML ou JSON, sem mexer no charset da conexão.
 */
final class Utf8
{
    private const JSON_SCRIPT_FLAGS = JSON_UNESCAPED_UNICODE
        | JSON_UNESCAPED_SLASHES
        | JSON_HEX_TAG
        | JSON_HEX_AMP
        | JSON_INVALID_UTF8_SUBSTITUTE;

    /**
     * Devolve o texto como está se já for UTF-8 válido; senão converte de Windows-1252 (superconjunto
     * prático do ISO-8859-1) para UTF-8.
     */
    public static function normalizar(string $texto): string
    {
        if ($texto === '' || mb_check_encoding($texto, 'UTF-8')) {
            return $texto;
        }

        // Windows-1252 cobre aspas e travessões "curvos"; bytes que ele não define caem no ISO-8859-1.
        $convertido = @mb_convert_encoding($texto, 'UTF-8', 'Windows-1252');
        if (is_string($convertido) && $convertido !== '' && mb_check_encoding($convertido, 'UTF-8')) {
            return $convertido;
        }

        return (string) mb_convert_encoding($texto, 'UTF-8', 'ISO-8859-1');
    }

    /**
     * Aplica normalizar() em strings, inclusive chaves e valores de arrays (recursivo).
     */
    public static function normalizarValor(mixed $valor): mixed
    {
        if (is_string($valor)) {
            return self::normalizar($valor);
        }
        if (!is_array($valor)) {
            return $valor;
        }

        $out = [];
        foreach ($valor as $chave => $item) {
            $out[is_string($chave) ? self::normalizar($chave) : $chave] = self::normalizarValor($item);
        }

        return $out;
    }

    /**
     * JSON pronto para ser concatenado dentro de <script>. Normaliza o texto, troca bytes inválidos
     * restantes por U+FFFD e escapa < > & para não fechar a tag. Se ainda assim falhar, devolve
     * $fallback ('{}' por padrão; use '""' para escalares), para o script nunca quebrar.
     */
    public static function jsonParaScript(mixed $valor, string $fallback = '{}'): string
    {
        $json = json_encode(self::normalizarValor($valor), self::JSON_SCRIPT_FLAGS);

        return is_string($json) ? $json : $fallback;
    }
}
