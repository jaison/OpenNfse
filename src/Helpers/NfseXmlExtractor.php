<?php

declare(strict_types=1);

namespace OpenNfse\Helpers;

final class NfseXmlExtractor
{
    public static function extractNumeroNfse(string $xml): ?string
    {
        return self::withDocument($xml, static function (\DOMXPath $xp): ?string {
            $nodes = $xp->query('//*[local-name()="nNFSe"]');
            if ($nodes && $nodes->length > 0) {
                $value = trim((string) $nodes->item(0)?->textContent);
                if ($value !== '') {
                    return $value;
                }
            }

            $nodes = $xp->query('//*[local-name()="nNFSeMun"]');
            if ($nodes && $nodes->length > 0) {
                $value = trim((string) $nodes->item(0)?->textContent);
                if ($value !== '') {
                    return $value;
                }
            }

            return null;
        });
    }

    public static function extractCompetencia(string $xml): ?string
    {
        return self::withDocument($xml, static function (\DOMXPath $xp): ?string {
            $nodes = $xp->query('//*[local-name()="dCompet"]');
            if (!$nodes || $nodes->length <= 0) {
                return null;
            }

            $value = trim((string) $nodes->item(0)?->textContent);
            if ($value === '') {
                return null;
            }

            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
                return $value;
            }

            if (preg_match('/^\d{4}-\d{2}$/', $value) === 1) {
                return $value . '-01';
            }

            if (preg_match('/^\d{4}-\d{2}-\d{2}T/', $value) === 1) {
                $date = substr($value, 0, 10);
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1) {
                    return $date;
                }
            }

            return null;
        });
    }

    public static function extractEmitidaEm(string $xml): ?string
    {
        return self::withDocument($xml, static function (\DOMXPath $xp): ?string {
            $nodes = $xp->query('//*[local-name()="dhEmi"]');
            if ($nodes && $nodes->length > 0) {
                $raw = trim((string) $nodes->item(0)?->textContent);
                if ($raw !== '') {
                    try {
                        $dt = new \DateTimeImmutable($raw);
                        return $dt->format('Y-m-d H:i:s');
                    } catch (\Throwable $e) {
                    }
                }
            }

            $nodes = $xp->query('//*[local-name()="dEmi"]');
            if ($nodes && $nodes->length > 0) {
                $raw = trim((string) $nodes->item(0)?->textContent);
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) === 1) {
                    return $raw . ' 00:00:00';
                }
            }

            return null;
        });
    }

    public static function extractChaveAcesso(string $xml): ?string
    {
        return self::withDocument($xml, static function (\DOMXPath $xp): ?string {
            foreach (['chNFSe', 'chAcesso', 'chaveAcesso', 'ChaveAcesso'] as $nodeName) {
                $nodes = $xp->query('//*[local-name()="' . $nodeName . '"]');
                if ($nodes && $nodes->length > 0) {
                    $value = trim((string) $nodes->item(0)?->textContent);
                    if ($value !== '') {
                        return $value;
                    }
                }
            }

            return null;
        });
    }

    /**
     * Chave de acesso a partir do atributo Id de infNFSe (formato "NFS" + chave).
     */
    public static function extractChaveAcessoFromInfNfseId(string $xml): ?string
    {
        return self::withDocument($xml, static function (\DOMXPath $xp): ?string {
            $nodes = $xp->query('//*[local-name()="infNFSe"]/@Id');
            if ($nodes && $nodes->length > 0) {
                $value = trim((string) $nodes->item(0)?->textContent);
                $value = (string) preg_replace('/^NFS/i', '', $value);
                if ($value !== '') {
                    return $value;
                }
            }

            return null;
        });
    }

    /**
     * Chave de 50 posições a partir de "NFS" + chave, ou da chave já sem
     * prefixo. Com CNPJ alfanumérico a inscrição federal dentro da chave tem
     * letras (TSIdNFSe/TSChaveNFSe do pacote 20261124: [0-9A-Z]).
     */
    public static function chaveDeInfNfseId(?string $id): ?string
    {
        $id = trim((string) $id);
        if ($id === '') {
            return null;
        }
        $id = (string) preg_replace('/^NFS/i', '', $id);

        return preg_match('/^[0-9A-Z]{50}$/', $id) === 1 ? $id : null;
    }

    /**
     * Elemento de chave, quando existir; senão o Id de infNFSe. Só devolve 50 posições [0-9A-Z].
     */
    public static function resolveChaveAcesso(string $xml): ?string
    {
        $porElemento = self::chaveDeInfNfseId(self::extractChaveAcesso($xml));
        if ($porElemento !== null) {
            return $porElemento;
        }

        return self::chaveDeInfNfseId(self::extractChaveAcessoFromInfNfseId($xml));
    }

    public static function extractIdDps(string $xml): ?string
    {
        return self::withDocument($xml, static function (\DOMXPath $xp): ?string {
            $attributeNodes = $xp->query('//*[local-name()="infDPS" or local-name()="infDps"]/@Id');
            if ($attributeNodes && $attributeNodes->length > 0) {
                $value = trim((string) $attributeNodes->item(0)?->textContent);
                if ($value !== '') {
                    return $value;
                }
            }

            foreach (['idDPS', 'idDps', 'IdDPS', 'IdDps'] as $nodeName) {
                $nodes = $xp->query('//*[local-name()="' . $nodeName . '"]');
                if ($nodes && $nodes->length > 0) {
                    $value = trim((string) $nodes->item(0)?->textContent);
                    if ($value !== '') {
                        return $value;
                    }
                }
            }

            return null;
        });
    }

    public static function extractEventType(string $xml): ?string
    {
        return self::withDocument($xml, static function (\DOMXPath $xp): ?string {
            foreach (['tpEvento', 'tipoEvento', 'TipoEvento'] as $nodeName) {
                $nodes = $xp->query('//*[local-name()="' . $nodeName . '"]');
                if ($nodes && $nodes->length > 0) {
                    $value = preg_replace('/\D+/', '', trim((string) $nodes->item(0)?->textContent));
                    if ($value !== '') {
                        return $value;
                    }
                }
            }

            return null;
        });
    }

    public static function extractEventDate(string $xml): ?string
    {
        return self::withDocument($xml, static function (\DOMXPath $xp): ?string {
            foreach (['dhEvento', 'dataHoraEvento', 'DataHoraEvento'] as $nodeName) {
                $nodes = $xp->query('//*[local-name()="' . $nodeName . '"]');
                if ($nodes && $nodes->length > 0) {
                    $raw = trim((string) $nodes->item(0)?->textContent);
                    if ($raw === '') {
                        continue;
                    }

                    try {
                        return (new \DateTimeImmutable($raw))->format('Y-m-d H:i:s');
                    } catch (\Throwable $e) {
                    }
                }
            }

            return null;
        });
    }

    /**
     * Valor do serviço (vServ) da DPS contida na NFS-e.
     */
    public static function extractValorServico(string $xml): ?float
    {
        $value = self::withDocument($xml, static function (\DOMXPath $xp): ?string {
            foreach (['//*[local-name()="vServPrest"]/*[local-name()="vServ"]', '//*[local-name()="vServ"]'] as $query) {
                $nodes = $xp->query($query);
                if ($nodes && $nodes->length > 0) {
                    $raw = trim((string) $nodes->item(0)?->textContent);
                    if (preg_match('/^-?\d+(\.\d+)?$/', $raw) === 1) {
                        return $raw;
                    }
                }
            }

            return null;
        });

        return $value === null ? null : (float) $value;
    }

    /**
     * CPF, CNPJ ou NIF do tomador (grupo toma da DPS). Null quando o tomador não é identificado.
     */
    public static function extractTomadorDocumento(string $xml): ?string
    {
        return self::withDocument($xml, static function (\DOMXPath $xp): ?string {
            $nodes = $xp->query('//*[local-name()="toma"]/*[local-name()="CNPJ" or local-name()="CPF" or local-name()="NIF"]');
            if ($nodes && $nodes->length > 0) {
                $value = trim((string) $nodes->item(0)?->textContent);
                if ($value !== '') {
                    return $nodes->item(0)?->localName . ':' . $value;
                }
            }

            return null;
        });
    }

    /**
     * @param callable(\DOMXPath): ?string $callback
     */
    private static function withDocument(string $xml, callable $callback): ?string
    {
        $xml = trim($xml);
        if ($xml === '') {
            return null;
        }

        $prev = libxml_use_internal_errors(true);
        try {
            $doc = new \DOMDocument();
            $ok = $doc->loadXML($xml, LIBXML_NONET);
            if (!$ok) {
                return null;
            }

            return $callback(new \DOMXPath($doc));
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
        }
    }
}
