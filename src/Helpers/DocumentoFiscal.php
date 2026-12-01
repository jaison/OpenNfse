<?php

declare(strict_types=1);

namespace OpenNfse\Helpers;

/**
 * CPF e CNPJ (numérico ou alfanumérico) num lugar só.
 *
 * CNPJ alfanumérico (IN RFB 2.229/2024, emitido desde 07/2026): 12 posições
 * [0-9A-Z] e 2 dígitos verificadores numéricos. O DV usa os mesmos pesos do
 * módulo 11 de hoje, com o valor de cada caractere = código ASCII - 48
 * ('0'..'9' = 0..9, 'A' = 17, 'B' = 18, ...). Exemplo oficial da Receita:
 * 12.ABC.345/01DE-35.
 */
final class DocumentoFiscal
{
    public const CPF = 'CPF';
    public const CNPJ = 'CNPJ';

    /**
     * Corpo do Id da DPS (sem o "DPS"): Cód.Mun.(7) + Tipo de Inscrição (1) +
     * Inscrição (14) + Série (5) + Número (15). Com tipo 2 (CNPJ) a inscrição
     * pode ter letras (TSIdDPS do pacote 20261124). Os 42 números de sempre
     * continuam aceitos do mesmo jeito.
     */
    public const ID_DPS_CORPO_REGEX = '(?:\d{42}|\d{7}2[0-9A-Z]{14}\d{20})';

    private const PESOS_CNPJ_DV1 = [5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2];
    private const PESOS_CNPJ_DV2 = [6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2];

    /**
     * Tira a máscara e põe em maiúsculas. Entrada só com números (com ou sem
     * pontuação) sai só com os números, como antes do CNPJ alfanumérico. As
     * letras só ficam quando o resultado é um CNPJ alfanumérico: assim um
     * campo como "CPF 123.456.789-09" continua virando os 11 números.
     */
    public static function normalizar(string $valor): string
    {
        $digitos = (string) preg_replace('/\D/', '', $valor);
        $alfanumerico = (string) preg_replace('/[^0-9A-Z]/', '', strtoupper($valor));
        if ($alfanumerico === $digitos) {
            return $digitos;
        }

        $tamanhoDigitos = strlen($digitos);
        $digitosTemTamanho = $tamanhoDigitos === 11 || $tamanhoDigitos === 14;
        $digitosValidos = $tamanhoDigitos === 11 ? self::cpfDvConfere($digitos) : self::cnpjDvConfere($digitos);
        if ($digitosTemTamanho && $digitosValidos) {
            return $digitos;
        }

        if (self::cnpjDvConfere($alfanumerico) || (!$digitosTemTamanho && self::temFormatoCnpj($alfanumerico))) {
            return $alfanumerico;
        }

        return $digitos;
    }

    /**
     * CPF (11 números) ou CNPJ (14 posições, numérico ou alfanumérico) pelo
     * formato, sem conferir o DV. Null quando não é nenhum dos dois.
     */
    public static function tipo(string $valor): ?string
    {
        $doc = self::normalizar($valor);
        if (preg_match('/^\d{11}$/', $doc) === 1) {
            return self::CPF;
        }
        if (self::temFormatoCnpj($doc)) {
            return self::CNPJ;
        }

        return null;
    }

    public static function ehCpf(string $valor): bool
    {
        return self::tipo($valor) === self::CPF;
    }

    public static function ehCnpj(string $valor): bool
    {
        return self::tipo($valor) === self::CNPJ;
    }

    /**
     * CNPJ com pelo menos uma letra.
     */
    public static function ehCnpjAlfanumerico(string $valor): bool
    {
        $doc = self::normalizar($valor);

        return self::temFormatoCnpj($doc) && preg_match('/[A-Z]/', $doc) === 1;
    }

    public static function cpfValido(string $valor): bool
    {
        return self::cpfDvConfere(self::normalizar($valor));
    }

    /**
     * DV do CNPJ, numérico ou alfanumérico (o numérico é o caso particular
     * em que todo caractere é dígito).
     */
    public static function cnpjValido(string $valor): bool
    {
        return self::cnpjDvConfere(self::normalizar($valor));
    }

    private static function cpfDvConfere(string $cpf): bool
    {
        if (preg_match('/^\d{11}$/', $cpf) !== 1 || preg_match('/^(\d)\1{10}$/', $cpf) === 1) {
            return false;
        }

        for ($t = 9; $t < 11; $t++) {
            $soma = 0;
            for ($i = 0; $i < $t; $i++) {
                $soma += (int) $cpf[$i] * (($t + 1) - $i);
            }
            $dv = ((10 * $soma) % 11) % 10;
            if ((int) $cpf[$t] !== $dv) {
                return false;
            }
        }

        return true;
    }

    private static function cnpjDvConfere(string $cnpj): bool
    {
        if (!self::temFormatoCnpj($cnpj) || preg_match('/^(.)\1{13}$/', $cnpj) === 1) {
            return false;
        }

        $dv1 = self::dvCnpj(substr($cnpj, 0, 12), self::PESOS_CNPJ_DV1);
        $dv2 = self::dvCnpj(substr($cnpj, 0, 12) . $dv1, self::PESOS_CNPJ_DV2);

        return substr($cnpj, 12, 2) === $dv1 . $dv2;
    }

    /**
     * Os 2 dígitos verificadores de uma base de 12 posições de CNPJ. Null se a
     * base não tiver 12 posições [0-9A-Z].
     */
    public static function calcularDvCnpj(string $base): ?string
    {
        $base = strtoupper($base);
        if (preg_match('/^[0-9A-Z]{12}$/', $base) !== 1) {
            return null;
        }
        $dv1 = self::dvCnpj($base, self::PESOS_CNPJ_DV1);

        return $dv1 . self::dvCnpj($base . $dv1, self::PESOS_CNPJ_DV2);
    }

    /**
     * CPF ou CNPJ com DV correto.
     */
    public static function valido(string $valor): bool
    {
        return match (self::tipo($valor)) {
            self::CPF => self::cpfValido($valor),
            self::CNPJ => self::cnpjValido($valor),
            default => false,
        };
    }

    /**
     * Máscara para exibição: 000.000.000-00 ou 00.000.000/0000-00 (também
     * 12.ABC.345/01DE-35). Fora desses formatos devolve o valor como veio.
     */
    public static function formatar(string $valor): string
    {
        $doc = self::normalizar($valor);

        return match (self::tipo($doc)) {
            self::CPF => substr($doc, 0, 3) . '.' . substr($doc, 3, 3) . '.' . substr($doc, 6, 3) . '-' . substr($doc, 9, 2),
            self::CNPJ => substr($doc, 0, 2) . '.' . substr($doc, 2, 3) . '.' . substr($doc, 5, 3) . '/' . substr($doc, 8, 4) . '-' . substr($doc, 12, 2),
            default => $valor,
        };
    }

    private static function temFormatoCnpj(string $doc): bool
    {
        return preg_match('/^[0-9A-Z]{12}\d{2}$/', $doc) === 1;
    }

    /** @param int[] $pesos */
    private static function dvCnpj(string $base, array $pesos): string
    {
        $soma = 0;
        foreach ($pesos as $i => $peso) {
            $soma += (ord($base[$i]) - 48) * $peso;
        }
        $resto = $soma % 11;

        return (string) ($resto < 2 ? 0 : 11 - $resto);
    }
}
