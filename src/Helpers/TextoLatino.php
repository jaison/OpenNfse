<?php

declare(strict_types=1);

namespace OpenNfse\Helpers;

/**
 * Romaniza texto para o charset dos campos TSString do leiaute (U+0020–U+00FF).
 *
 * A SDK remove o que está fora desse intervalo, e um nome todo em cirílico viraria vazio.
 * Só os trechos fora de Latin-1 são transliterados; acentos do português não mudam.
 * Cirílico e grego usam tabela própria (mesmo resultado com ou sem a extensão intl);
 * os demais alfabetos dependem da intl e, sem ela, o que não tiver mapeamento é removido.
 */
final class TextoLatino
{
    private const PONTUACAO = [
        "\u{2018}" => "'",
        "\u{2019}" => "'",
        "\u{201A}" => "'",
        "\u{201B}" => "'",
        "\u{02BC}" => "'",
        "\u{201C}" => '"',
        "\u{201D}" => '"',
        "\u{2013}" => '-',
        "\u{2014}" => '-',
        "\u{2026}" => '...',
        "\u{2116}" => 'Nº',
    ];

    /** Minúsculas; as maiúsculas são derivadas em tabela(). */
    private const CIRILICO_E_GREGO = [
        // Russo, ucraniano e bielorrusso.
        'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'ґ' => 'g', 'д' => 'd', 'е' => 'e', 'ё' => 'e',
        'є' => 'ye', 'ж' => 'zh', 'з' => 'z', 'и' => 'i', 'і' => 'i', 'ї' => 'yi', 'й' => 'y', 'к' => 'k',
        'л' => 'l', 'м' => 'm', 'н' => 'n', 'о' => 'o', 'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't',
        'у' => 'u', 'ў' => 'u', 'ф' => 'f', 'х' => 'kh', 'ц' => 'ts', 'ч' => 'ch', 'ш' => 'sh',
        'щ' => 'shch', 'ъ' => '', 'ы' => 'y', 'ь' => '', 'э' => 'e', 'ю' => 'yu', 'я' => 'ya',
        // Sérvio e macedônio.
        'ђ' => 'dj', 'ѓ' => 'gj', 'ѕ' => 'dz', 'ј' => 'j', 'љ' => 'lj', 'њ' => 'nj', 'ћ' => 'c',
        'ќ' => 'kj', 'џ' => 'dz',
        // Grego.
        'α' => 'a', 'ά' => 'a', 'β' => 'v', 'γ' => 'g', 'δ' => 'd', 'ε' => 'e', 'έ' => 'e', 'ζ' => 'z',
        'η' => 'i', 'ή' => 'i', 'θ' => 'th', 'ι' => 'i', 'ί' => 'i', 'ϊ' => 'i', 'ΐ' => 'i', 'κ' => 'k',
        'λ' => 'l', 'μ' => 'm', 'ν' => 'n', 'ξ' => 'x', 'ο' => 'o', 'ό' => 'o', 'π' => 'p', 'ρ' => 'r',
        'σ' => 's', 'ς' => 's', 'τ' => 't', 'υ' => 'y', 'ύ' => 'y', 'ϋ' => 'y', 'ΰ' => 'y', 'φ' => 'f',
        'χ' => 'ch', 'ψ' => 'ps', 'ω' => 'o', 'ώ' => 'o',
    ];

    /** Letras latinas fora de Latin-1 que não se decompõem em letra + acento. */
    private const LATINO_ESTENDIDO = [
        'ł' => 'l', 'Ł' => 'L', 'đ' => 'd', 'Đ' => 'D', 'ħ' => 'h', 'Ħ' => 'H', 'ı' => 'i',
        'œ' => 'oe', 'Œ' => 'OE', 'ŋ' => 'ng', 'Ŋ' => 'NG', 'ŧ' => 't', 'Ŧ' => 'T', 'ẞ' => 'SS',
    ];

    /**
     * @param bool|null $usarIntl null usa a extensão intl quando disponível; false força o caminho sem ela.
     * @return string Texto só com U+0020–U+00FF, sem espaços nas pontas; vazio se nada for aproveitável.
     */
    public static function converter(string $texto, ?bool $usarIntl = null): string
    {
        $texto = self::compor(Utf8::normalizar($texto));
        $texto = strtr($texto, self::PONTUACAO);
        $texto = preg_replace('/[\s\p{Z}]+/u', ' ', $texto) ?? $texto;
        $texto = preg_replace('/[\x00-\x1F\x7F-\x{9F}]+/u', '', $texto) ?? $texto;

        if (!preg_match('/[^\x{0020}-\x{00FF}]/u', $texto)) {
            return trim($texto);
        }

        $intl = ($usarIntl ?? true) && class_exists(\Transliterator::class)
            ? \Transliterator::create('Any-Latin')
            : null;
        $ascii = $intl !== null ? \Transliterator::create('Latin-ASCII') : null;
        $tabela = self::tabela();

        $texto = preg_replace_callback(
            '/[^\x{0000}-\x{00FF}]+/u',
            static fn (array $m): string => self::romanizar($m[0], $tabela, $intl, $ascii),
            $texto
        ) ?? $texto;

        $texto = trim(preg_replace('/ {2,}/', ' ', $texto) ?? $texto);

        // Sobrou só pontuação do que era outro alfabeto ou símbolo: não há o que enviar.
        return preg_match('/[\p{L}\p{N}]/u', $texto) ? $texto : '';
    }

    private static function romanizar(string $trecho, array $tabela, ?\Transliterator $intl, ?\Transliterator $ascii): string
    {
        $saida = strtr($trecho, $tabela);

        if (preg_match('/[^\x{0000}-\x{00FF}]/u', $saida)) {
            if ($intl !== null && $ascii !== null) {
                $latino = (string) $intl->transliterate($saida);
                // Sinais de abrandamento e afins (ʹ, ʺ, ʿ) que virariam aspas no Latin-ASCII.
                $latino = preg_replace('/[\x{02B0}-\x{02FF}]+/u', '', $latino) ?? $latino;
                $saida = (string) $ascii->transliterate($latino);
            } else {
                $saida = strtr($saida, self::LATINO_ESTENDIDO);
                if (class_exists(\Normalizer::class)) {
                    $decomposto = \Normalizer::normalize($saida, \Normalizer::FORM_D);
                    if ($decomposto !== false) {
                        $saida = self::compor(preg_replace('/[\x{0300}-\x{036F}]+/u', '', $decomposto) ?? $saida);
                    }
                }
            }
        }

        $saida = preg_replace('/[^\x{0020}-\x{00FF}]+/u', '', $saida) ?? '';

        // Palavra toda em maiúsculas continua toda em maiúsculas (Щ vira SHCH, não Shch).
        if (mb_strlen($trecho) > 1 && $trecho === mb_strtoupper($trecho) && $trecho !== mb_strtolower($trecho)) {
            $saida = mb_strtoupper($saida);
        }

        return $saida;
    }

    private static function compor(string $texto): string
    {
        if (class_exists(\Normalizer::class)) {
            $composto = \Normalizer::normalize($texto, \Normalizer::FORM_C);
            if ($composto !== false) {
                return $composto;
            }
        }

        return $texto;
    }

    /** @return array<string, string> */
    private static function tabela(): array
    {
        $tabela = self::CIRILICO_E_GREGO;
        foreach (self::CIRILICO_E_GREGO as $letra => $latino) {
            $maiuscula = mb_strtoupper($letra);
            // ΐ e ΰ não têm maiúscula precomposta (mb_strtoupper devolve três caracteres).
            if (mb_strlen($maiuscula) === 1) {
                $tabela[$maiuscula] = ucfirst($latino);
            }
        }

        return $tabela;
    }
}
