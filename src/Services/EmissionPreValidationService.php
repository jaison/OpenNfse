<?php

declare(strict_types=1);

namespace OpenNfse\Services;

use OpenNfse\Exceptions\NfseValidationException;
use OpenNfse\Helpers\DocumentoFiscal;
use OpenNfse\Helpers\TextoLatino;
use OpenNfse\Repositories\WhmcsCustomerRepository;

final class EmissionPreValidationService
{
    /**
     * Regimes especiais que existiam no enum antigo da SDK e não fazem parte do
     * TSRegEspTrib. A SDK atual omite o regEspTrib nesses casos e a SEFIN rejeita.
     */
    private const REG_ESP_TRIB_REMOVIDOS = ['7', '8', '10'];

    public function validate(array $config, array $invoice, array $items, array $client): void
    {
        $regEspTrib = trim((string) ($config['prestador_reg_esp_trib'] ?? ''));
        if (in_array($regEspTrib, self::REG_ESP_TRIB_REMOVIDOS, true)) {
            throw new NfseValidationException(sprintf(
                'Regime especial de tributação %s não é mais aceito pela SEFIN; ajuste em Configurações > '
                . 'Tributação > Regime Especial (valores aceitos: 0 a 6 ou 9).',
                $regEspTrib
            ));
        }

        $errors = [];

        $certificatePath = trim((string) ($config['certificate_path'] ?? ''));
        if ($certificatePath === '') {
            $errors[] = 'caminho do certificado não configurado';
        } elseif (!is_file($certificatePath)) {
            $errors[] = 'arquivo do certificado não encontrado';
        }

        if (trim((string) ($config['certificate_password_enc'] ?? '')) === '') {
            $errors[] = 'senha do certificado não configurada';
        }

        $cnpjEmissor = DocumentoFiscal::normalizar((string) ($config['cnpj_emissor'] ?? ''));
        if (!DocumentoFiscal::ehCnpj($cnpjEmissor)) {
            $errors[] = 'CNPJ do emissor inválido';
        } elseif (DocumentoFiscal::ehCnpjAlfanumerico($cnpjEmissor) && !DocumentoFiscal::cnpjValido($cnpjEmissor)) {
            $errors[] = 'CNPJ alfanumérico do emissor inválido (dígito verificador não confere)';
        }
        $tomadorDocumento = '';

        $codigoIbge = trim((string) ($config['codigo_ibge'] ?? ''));
        if ($codigoIbge === '' || !ctype_digit($codigoIbge) || strlen($codigoIbge) !== 7) {
            $errors[] = 'código IBGE inválido';
        }

        if (trim((string) ($config['serie_dps'] ?? '')) === '') {
            $errors[] = 'série DPS não configurada';
        }

        if (trim((string) ($config['codigo_servico'] ?? '')) === '') {
            $errors[] = 'código do serviço padrão não configurado';
        }

        if ((string) ($config['prestador_informar_im'] ?? '1') === '1' && trim((string) ($config['inscricao_municipal'] ?? '')) === '') {
            $errors[] = 'inscrição municipal do emissor não informada';
        }

        if (trim((string) ($config['prestador_op_simp_nac'] ?? '')) === '') {
            $errors[] = 'opção do Simples Nacional do prestador não configurada';
        }

        $total = (new InvoiceFinancialsService())->getGatewayPaidAmount($invoice);
        if ($total <= 0) {
            $errors[] = 'valor total da fatura inválido';
        }

        if (empty($items)) {
            $errors[] = 'a fatura não possui itens para composição da NFS-e';
        }

        $tomadorNome = trim((string) ($client['companyname'] ?? ''));
        if ($tomadorNome === '') {
            $tomadorNome = trim((string) ($client['firstname'] ?? '') . ' ' . (string) ($client['lastname'] ?? ''));
        }
        if ($tomadorNome === '') {
            $errors[] = 'nome ou razão social do tomador não informado';
        } elseif (TextoLatino::converter($tomadorNome) === '') {
            $errors[] = 'nome do tomador sem caracteres aceitos pela NFS-e (use letras latinas no cadastro do cliente)';
        }

        if (trim((string) ($client['email'] ?? '')) === '') {
            $errors[] = 'e-mail do tomador não informado';
        }

        $country = strtoupper(trim((string) ($client['country'] ?? '')));
        if ($country === '') {
            $errors[] = 'país do tomador não informado';
        } elseif ($country === 'BR') {
            $customFieldId = (int) ($config['tomador_cpfcnpj_customfield_id'] ?? 0);
            if ($customFieldId <= 0) {
                $errors[] = 'custom field de CPF/CNPJ do tomador não configurado';
            } else {
                try {
                    $tomadorDocumento = (new WhmcsCustomerRepository())->getCpfCnpjFromCustomField((int) ($client['id'] ?? 0), $customFieldId);
                } catch (\Throwable $e) {
                    $errors[] = trim($e->getMessage()) !== '' ? trim($e->getMessage()) : 'CPF/CNPJ do tomador inválido';
                }
            }
        } else {
            $obrigatorios = [
                'address1' => ['logradouro do tomador', 'logradouro do tomador no exterior não informado'],
                'city' => ['cidade do tomador', 'cidade do tomador no exterior não informada'],
                'state' => ['estado ou província do tomador', 'estado ou província do tomador no exterior não informado'],
                'postcode' => ['código postal do tomador', 'código postal do tomador no exterior não informado'],
            ];
            foreach ($obrigatorios as $campo => [$rotulo, $naoInformado]) {
                $valor = trim((string) ($client[$campo] ?? ''));
                if ($valor === '') {
                    $errors[] = $naoInformado;
                } elseif (TextoLatino::converter($valor) === '') {
                    $errors[] = $rotulo . ' sem caracteres aceitos pela NFS-e (use letras latinas no cadastro do cliente)';
                }
            }
        }

        try {
            DpsLayoutService::assertCnpjAlfanumericoAceito(
                (new DpsLayoutService())->effectiveLayout($config),
                $cnpjEmissor,
                $tomadorDocumento
            );
        } catch (NfseValidationException $e) {
            $errors[] = rtrim($e->getMessage(), '.');
        }

        if (!empty($errors)) {
            throw new NfseValidationException('Validação preventiva falhou: ' . implode('; ', array_values(array_unique($errors))) . '.');
        }
    }
}
