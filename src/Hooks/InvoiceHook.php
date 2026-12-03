<?php

declare(strict_types=1);

namespace OpenNfse\Hooks;

use OpenNfse\Helpers\ActionFormRenderer;
use OpenNfse\Repositories\ConfigRepository;
use OpenNfse\Repositories\NotaRepository;
use OpenNfse\Repositories\PaymentGatewaySettingsRepository;
use OpenNfse\Repositories\QueueRepository;
use OpenNfse\Repositories\WhmcsInvoiceRepository;
use OpenNfse\Services\ClosedInvoiceQueuePolicy;
use OpenNfse\Services\InvoiceQueueStatusView;
use OpenNfse\Services\ManualQueueResolveService;
use OpenNfse\Services\NfseService;
use OpenNfse\Services\TokenService;

final class InvoiceHook
{
    public function renderControls(array $vars): string
    {
        if (isset($vars['filename']) && !in_array((string) $vars['filename'], ['invoices', 'invoices.php'], true)) {
            return '';
        }

        $invoiceId = (int) ($vars['invoiceid'] ?? $vars['id'] ?? ($_REQUEST['id'] ?? 0));
        if ($invoiceId <= 0) {
            return '';
        }

        $base = 'addonmodules.php?module=OpenNfse';
        $emitUrl = $base . '&action=emit';
        $statusUrl = $base . '&action=status';
        $downloadXmlUrl = $base . '&action=downloadXml';
        $downloadPdfUrl = $base . '&action=downloadPdf';
        $sendEmailUrl = $base . '&action=sendEmail';
        $cancelFormUrl = $base . '&action=cancelForm&invoiceid=' . $invoiceId;
        $token = (new TokenService())->token();
        $tokenInput = $token !== '' ? '<input type="hidden" name="token" value="' . htmlspecialchars($token, ENT_QUOTES, 'UTF-8') . '" />' : '';

        $nota = null;
        try {
            $nota = (new NotaRepository())->findByInvoiceId($invoiceId);
        } catch (\Throwable $e) {
            $nota = null;
        }
        $nota = $this->refreshAfterAutomaticStatusCheck($invoiceId, $nota);

        $gatewayEnabled = true;
$allowManualUnpaid = false;
$paymentMethod = '';
        $invoiceStatus = '';
        $invoiceTotal = 0.0;
        $isPaid = false;
$isUnpaid = false;
$isCreditPayment = false;
        try {
            $invoice = (new WhmcsInvoiceRepository())->getInvoice($invoiceId);
$config = (new ConfigRepository())->get();
$allowManualUnpaid = (string) ($config['allow_manual_unpaid'] ?? '0') === '1';
$financials = new \OpenNfse\Services\InvoiceFinancialsService();
            $paymentMethod = strtolower(trim((string) ($invoice['paymentmethod'] ?? '')));
            $invoiceStatus = (string) ($invoice['status'] ?? '');
            $normalizedInvoiceStatus = strtolower(trim($invoiceStatus));
$isPaid = $normalizedInvoiceStatus === 'paid';
$isUnpaid = $normalizedInvoiceStatus === 'unpaid';
$invoiceTotal = $financials->getGatewayPaidAmount($invoice);
            $isCreditPayment = $financials->isCreditOnlyPayment($invoice);
            if ($paymentMethod !== '' && !(new PaymentGatewaySettingsRepository())->isEnabled($paymentMethod)) {
                $gatewayEnabled = false;
            }
        } catch (\Throwable $e) {
            $gatewayEnabled = true;
        }

        $queueStatus = null;
        $queueNextCheckAt = null;
        $queueLastError = null;
        try {
            $activeQueueItem = (new QueueRepository())->activeItem($invoiceId);
            $queueStatus = $activeQueueItem !== null ? (string) $activeQueueItem['status'] : null;
            $queueNextCheckAt = $activeQueueItem !== null ? ($activeQueueItem['next_check_at'] ?? null) : null;
            $queueLastError = $activeQueueItem !== null ? ($activeQueueItem['last_error'] ?? null) : null;
        } catch (\Throwable $e) {
            $queueStatus = null;
        }
        $queueActive = $queueStatus !== null;

        $errorItems = [];
        try {
            $errorItems = (new QueueRepository())->listErrorItemsByInvoice($invoiceId);
        } catch (\Throwable $e) {
            $errorItems = [];
        }

        $statusAtual = $nota ? (string) ($nota['status'] ?? '') : '';
        $idDpsAtual = trim((string) ($nota['id_dps'] ?? ''));
        $chaveAtual = trim((string) ($nota['chave_acesso'] ?? ''));
        $hasTrackedNota = $nota !== null
            && $statusAtual !== 'CANCELADA'
            && (
                $idDpsAtual !== ''
                || $chaveAtual !== ''
                || in_array($statusAtual, ['PROCESSANDO', 'EMITIDA', 'ERRO', 'REJEITADA'], true)
            );
        $emitDisabled = $queueActive || $hasTrackedNota;
        $canReemit = $nota !== null && !$queueActive && in_array($statusAtual, ['ERRO', 'REJEITADA'], true);
        $emitText = 'Emitir NFS-e';
        if ($queueActive) {
            $emitText = 'Emitir NFS-e (enfileirado)';
        } elseif ($statusAtual === 'PROCESSANDO') {
            $emitText = 'Emitir NFS-e (processando)';
        } elseif ($statusAtual === 'EMITIDA') {
            $emitText = 'Emitir NFS-e (emitida)';
        } elseif ($canReemit) {
            $emitText = 'Emitir NFS-e (use reemitir)';
        } elseif ($statusAtual === 'CANCELADA') {
            $emitText = 'Emitir NFS-e (nova emissão)';
        }
        $actionRowStyle = 'display:flex;flex-wrap:wrap;align-items:stretch;justify-content:center;margin:0 -5px;';
        $actionItemStyle = 'display:flex;align-items:stretch;margin:5px;';
        $actionFormStyle = 'display:block;margin:0;';
        $buttonStyle = 'display:flex;align-items:center;justify-content:center;margin:0;line-height:1.2;box-sizing:border-box;text-align:center;white-space:nowrap;padding:4px 12px;';
        $primaryButtonStyle = $buttonStyle . 'min-height:38px;padding:6px 16px;';
        $actionsDividerHtml = '<hr style="margin:10px 0;" />';
        $wrapAction = static function (string $content) use ($actionItemStyle): string {
            return '<div style="' . $actionItemStyle . '">' . $content . '</div>';
        };

        $html = '';
        $html .= '<div class="nfse-mt-10">';
        $emitMsg = (string) ($_REQUEST['nfse_emit'] ?? '');
        if ($emitMsg === 'enqueued') {
            $html .= '<div class="successbox">Emissão enfileirada. O status abaixo muda quando a fila processar.</div>';
        } elseif ($emitMsg === 'already_queued') {
            $html .= '<div class="successbox">Emissão já está enfileirada. Aguarde o cron.</div>';
        } elseif ($emitMsg === 'requested') {
            $html .= '<div class="successbox">Emissão solicitada. Verifique o status e o XML na fatura.</div>';
        } elseif ($emitMsg === 'not_paid') {
            $html .= '<div class="errorbox">A emissão só pode ser solicitada quando a fatura estiver como Paid.</div>';
        } elseif ($emitMsg === 'credit_payment') {
            $html .= '<div class="errorbox">A emissão está desativada quando a fatura é paga com crédito.</div>';
        } elseif ($emitMsg === 'gateway_disabled') {
            $msg = 'Emissão desativada para o gateway de pagamento desta fatura.';
            if ($paymentMethod !== '') {
                $msg .= ' Gateway: ' . $paymentMethod . '.';
            }
            $html .= '<div class="errorbox">' . htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') . '</div>';
        } elseif ($emitMsg === 'zero_value') {
            $html .= '<div class="errorbox">' . htmlspecialchars(\OpenNfse\Services\EmissionPolicyService::MSG_ZERO_VALUE, ENT_QUOTES, 'UTF-8') . '</div>';
        } elseif ($emitMsg === 'mass_pay_child_issued') {
            $html .= '<div class="errorbox">' . htmlspecialchars(\OpenNfse\Services\EmissionPolicyService::MSG_MASS_PAY_CHILD_ISSUED
                . ' Para emitir mesmo assim, cancele antes as NFS-e das faturas originais.', ENT_QUOTES, 'UTF-8') . '</div>';
        } elseif ($emitMsg === 'mass_pay_no_remaining_value') {
            $html .= '<div class="errorbox">' . htmlspecialchars(\OpenNfse\Services\EmissionPolicyService::MSG_MASS_PAY_NO_REMAINING_VALUE, ENT_QUOTES, 'UTF-8') . '</div>';
        } elseif ($emitMsg === 'already_linked') {
            $html .= '<div class="errorbox">Esta invoice já possui nota vinculada ou DPS registrada. Use Consultar Status, a fila ou a ação de reemitir para evitar duplicidade.</div>';
        } elseif ($emitMsg === 'error') {
            $detail = trim((string) ($_REQUEST['nfse_emit_detail'] ?? ''));
            $html .= '<div class="errorbox">Erro ao solicitar emissão.' . ($detail !== '' ? ' ' . htmlspecialchars($detail, ENT_QUOTES, 'UTF-8') : ' Verifique os logs do módulo.') . '</div>';
        }

        $statusMsg = (string) ($_REQUEST['nfse_status'] ?? '');
        if ($statusMsg === 'done') {
            $html .= '<div class="successbox">Consulta de status executada.</div>';
        } elseif ($statusMsg === 'temporary') {
            $html .= '<div class="infobox">' . htmlspecialchars(\OpenNfse\Services\QueueStatePolicy::MANUAL_LOOKUP_TEMPORARY_MESSAGE, ENT_QUOTES, 'UTF-8') . '</div>';
        } elseif ($statusMsg === 'error') {
            $html .= '<div class="errorbox">Erro ao consultar status. Verifique os logs do módulo.</div>';
        }

        $cancelMsg = (string) ($_REQUEST['nfse_cancel'] ?? '');
        if ($cancelMsg === 'done') {
            $html .= '<div class="successbox">Cancelamento solicitado com sucesso.</div>';
        } elseif ($cancelMsg === 'error') {
            $html .= '<div class="errorbox">Erro ao cancelar NFS-e. Verifique os logs do módulo.</div>';
        }
        $emailMsg = (string) ($_REQUEST['nfse_email'] ?? '');
        if ($emailMsg === 'done') {
            $html .= '<div class="successbox">E-mail enviado ao cliente com XML e PDF anexados.</div>';
        } elseif ($emailMsg === 'error') {
            $html .= '<div class="errorbox">Erro ao enviar e-mail da NFS-e. Verifique os logs do módulo.</div>';
        }
        $resolveMsg = (string) ($_REQUEST['nfse_resolve'] ?? '');
        if ($resolveMsg === 'done') {
            $html .= '<div class="successbox">O erro saiu da lista de pendências. Nenhuma NFS-e foi emitida ou cancelada.</div>';
        } elseif ($resolveMsg === 'none') {
            $html .= '<div class="errorbox">Não há item em ERROR nesta fatura.</div>';
        }
        $reemitMsg = (string) ($_REQUEST['nfse_reemit'] ?? '');
        if ($reemitMsg === 'enqueued') {
            $html .= '<div class="successbox">Reemissão manual enfileirada e registrada no histórico da invoice. O status abaixo muda quando a fila processar.</div>';
        } elseif ($reemitMsg === 'requested') {
            $html .= '<div class="successbox">Reemissão manual solicitada. A ação foi registrada no histórico da invoice.</div>';
        } elseif ($reemitMsg === 'gateway_disabled') {
            $html .= '<div class="errorbox">Reemissão manual desativada para o gateway de pagamento desta fatura.</div>';
        } elseif ($reemitMsg === 'queue_active') {
            $html .= '<div class="errorbox">Já existe um item ativo na fila para esta invoice. Use a fila para acompanhar ou reprocessar o item atual.</div>';
        } elseif ($reemitMsg === 'error') {
            $reemitDetail = trim((string) ($_REQUEST['nfse_reemit_detail'] ?? ''));
            $html .= '<div class="errorbox">' . ($reemitDetail !== ''
                ? htmlspecialchars($reemitDetail, ENT_QUOTES, 'UTF-8')
                : 'Erro ao solicitar reemissão. Verifique os logs do módulo e o histórico da invoice.') . '</div>';
        }
        $primaryActions = '';
        if ($gatewayEnabled && ($isPaid || ($isUnpaid && $allowManualUnpaid && (string) ($config['queue_enabled'] ?? '0') === '1')) && !$isCreditPayment) {
            $disabled = $emitDisabled ? ' disabled="disabled"' : '';
            $primaryActions .= $wrapAction(ActionFormRenderer::render(
                $emitUrl,
                $actionFormStyle,
                [$tokenInput, ActionFormRenderer::invoiceIdInput($invoiceId)],
                '<button type="submit" class="btn btn-primary" style="' . $primaryButtonStyle . '"' . $disabled . '>' . htmlspecialchars($emitText, ENT_QUOTES, 'UTF-8') . '</button>'
            ));
        }
        if ($canReemit) {
            $primaryActions .= $wrapAction(ActionFormRenderer::render(
                $base . '&action=reemitir',
                $actionFormStyle,
                [$tokenInput, ActionFormRenderer::invoiceIdInput($invoiceId), '<input type="hidden" name="confirm" value="1" />'],
                '<button type="submit" class="btn btn-warning" style="' . $primaryButtonStyle . '" onclick="return confirm(\'Reemitir a NFS-e desta invoice?\');">Reemitir NFS-e</button>'
            ));
        }
        if ($nota || $queueActive) {
            $primaryActions .= $wrapAction(ActionFormRenderer::render(
                $statusUrl,
                $actionFormStyle,
                [$tokenInput, ActionFormRenderer::invoiceIdInput($invoiceId)],
                '<button type="submit" class="btn btn-success" style="' . $primaryButtonStyle . '">Consultar Status</button>'
            ));
        }
        // Com nova tentativa na fila, não há falha a marcar como resolvida.
        if (!$queueActive && ($errorItems !== [] || ClosedInvoiceQueuePolicy::isUnresolvedFailure($nota))) {
            $primaryActions .= $wrapAction(ActionFormRenderer::render(
                $base . '&action=filaResolveInvoice',
                $actionFormStyle,
                [$tokenInput, ActionFormRenderer::invoiceIdInput($invoiceId)],
                '<button type="submit" class="btn btn-default" style="' . $primaryButtonStyle . '"'
                    . ' onclick="return confirm(\'' . ManualQueueResolveService::CONFIRM_MESSAGE . '\');">'
                    . 'Marcar como resolvido</button>'
            ));
        }
        if ($nota && $statusAtual === 'EMITIDA' && (string) ($nota['chave_acesso'] ?? '') !== '') {
            $primaryActions .= $wrapAction('<a class="btn btn-danger" href="' . htmlspecialchars($cancelFormUrl, ENT_QUOTES, 'UTF-8') . '" style="' . $primaryButtonStyle . '">Cancelar NFS-e</a>');
        }
        if ($primaryActions !== '') {
            $html .= $actionsDividerHtml;
            $html .= '<div class="nfse-action-row" style="' . $actionRowStyle . '">' . $primaryActions . '</div>';
        }
        $html .= '</div>';

        $queuedView = InvoiceQueueStatusView::forQueue(
            $queueStatus,
            $statusAtual,
            $queueNextCheckAt !== null ? (string) $queueNextCheckAt : null,
            null,
            $queueLastError !== null ? (string) $queueLastError : null
        );
        if ($queuedView !== null) {
            $html .= '<div class="nfse-mt-10"><div><strong>NFS-e:</strong> <strong class="nfse-status-queued">'
                . htmlspecialchars($queuedView['label'], ENT_QUOTES, 'UTF-8') . '</strong> <span>('
                . htmlspecialchars($queuedView['hint'], ENT_QUOTES, 'UTF-8') . ')</span></div></div>';
        }

        if ($nota) {
            $html .= '<div class="nfse-mt-10">';
            // Com nova tentativa na fila, o resultado anterior fica recolhido para não parecer o atual.
            if ($queuedView !== null && $statusAtual !== '') {
                $html .= '<details class="nfse-previous-attempt"><summary>Ver tentativa anterior (' . htmlspecialchars($statusAtual, ENT_QUOTES, 'UTF-8') . ')</summary>';
            }
            $emitidaEmRaw = trim((string) ($nota['emitida_em'] ?? ''));
            $emitidaEmFmt = '-';
            if ($emitidaEmRaw !== '') {
                try {
                    $dt = new \DateTimeImmutable($emitidaEmRaw);
                    $emitidaEmFmt = $dt->format('d/m/Y H:i');
                } catch (\Throwable $e) {
                    $emitidaEmFmt = $emitidaEmRaw;
                }
            }

            $valorFmt = 'R$ ' . number_format($invoiceTotal, 2, ',', '.');
            $idDps = trim((string) ($nota['id_dps'] ?? ''));
            $chave = trim((string) ($nota['chave_acesso'] ?? ''));

            $failureResolvedAt = trim((string) ($nota['falha_resolvida_em'] ?? ''));
            $failureResolved = in_array($statusAtual, ['REJEITADA', 'ERRO'], true) && $failureResolvedAt !== '';
            $failureResolvedFmt = $failureResolvedAt;
            if ($failureResolved) {
                try {
                    $failureResolvedFmt = (new \DateTimeImmutable($failureResolvedAt))->format('d/m/Y H:i');
                } catch (\Throwable $e) {
                    $failureResolvedFmt = $failureResolvedAt;
                }
            }

            $statusLabel = $statusAtual !== '' ? $statusAtual : '-';
            $statusHtml = '<strong>' . htmlspecialchars($statusLabel, ENT_QUOTES, 'UTF-8') . '</strong>';
            if ($failureResolved) {
                $statusHtml = '<strong class="nfse-status-ok">'
                    . htmlspecialchars('não emitida — erro marcado como resolvido em ' . $failureResolvedFmt, ENT_QUOTES, 'UTF-8')
                    . '</strong>';
            } elseif ($statusAtual === 'EMITIDA') {
                $statusHtml = '<strong class="nfse-status-ok">' . htmlspecialchars($statusLabel, ENT_QUOTES, 'UTF-8') . '</strong>';
            } elseif ($statusAtual === 'CANCELADA') {
                $statusHtml = '<strong class="nfse-status-error">' . htmlspecialchars($statusLabel, ENT_QUOTES, 'UTF-8') . '</strong>';
            } elseif (in_array($statusAtual, ['REJEITADA', 'ERRO'], true)) {
                $statusHtml = '<strong class="nfse-status-error">' . htmlspecialchars($statusLabel, ENT_QUOTES, 'UTF-8') . '</strong>';
            }

            $showEmissao = !in_array($statusAtual, ['REJEITADA', 'ERRO'], true);
            $html .= '<div><strong>NFS-e:</strong> ' . $statusHtml;
            if ($showEmissao) {
                $html .= ' <strong>Valor:</strong> ' . htmlspecialchars($valorFmt, ENT_QUOTES, 'UTF-8');
            }
            if ($showEmissao) {
                $html .= ' <strong>Emitida em:</strong> ' . htmlspecialchars($emitidaEmFmt, ENT_QUOTES, 'UTF-8');
            }
            $html .= '</div>';
            $html .= '<div><strong>DPS:</strong> ' . htmlspecialchars($idDps !== '' ? $idDps : '-', ENT_QUOTES, 'UTF-8') . '</div>';
            if ($showEmissao) {
                $html .= '<div><strong>Chave:</strong> ' . htmlspecialchars($chave !== '' ? $chave : '-', ENT_QUOTES, 'UTF-8') . '</div>';
            }

            if (in_array($statusAtual, ['ERRO', 'REJEITADA'], true) && !empty($nota['erro_api'])) {
                $err = htmlspecialchars((string) $nota['erro_api'], ENT_QUOTES, 'UTF-8');
                if ($failureResolved && $queuedView === null) {
                    $html .= '<details class="nfse-mt-6"><summary>Ver erro original</summary>';
                    $html .= '<div class="nfse-mt-6"><textarea readonly class="nfse-error-textarea">' . $err . '</textarea></div>';
                    $html .= '</details>';
                } else {
                    $html .= '<div class="nfse-mt-6">';
                    $html .= '<textarea readonly class="nfse-error-textarea">' . $err . '</textarea>';
                    $html .= '</div>';
                }
            }
            if ($queuedView !== null && $statusAtual !== '') {
                $html .= '</details>';
            }
            $hasXml = !empty($nota['xml_path']);
            $canUsePdf = $statusAtual === 'EMITIDA' && !empty($nota['xml_path']);
            if ($hasXml || $canUsePdf) {
                if ($primaryActions === '') {
                    $html .= $actionsDividerHtml;
                }
                $html .= '<div class="nfse-mt-8 nfse-action-row" style="' . $actionRowStyle . '">';
                if ($hasXml) {
                    $html .= $wrapAction(ActionFormRenderer::render(
                        $downloadXmlUrl,
                        $actionFormStyle,
                        [$tokenInput, ActionFormRenderer::invoiceIdInput($invoiceId)],
                        '<button type="submit" class="btn btn-xs btn-default nfse-btn-xs" style="' . $buttonStyle . '">Baixar XML</button>'
                    ));
                }
                if ($canUsePdf) {
                    $html .= $wrapAction(ActionFormRenderer::render(
                        $downloadPdfUrl,
                        $actionFormStyle,
                        [$tokenInput, ActionFormRenderer::invoiceIdInput($invoiceId)],
                        '<button type="submit" class="btn btn-xs btn-default nfse-btn-xs" style="' . $buttonStyle . '">Baixar PDF</button>'
                    ));

                    $html .= $wrapAction(ActionFormRenderer::render(
                        $sendEmailUrl,
                        $actionFormStyle,
                        [$tokenInput, ActionFormRenderer::invoiceIdInput($invoiceId)],
                        '<button type="submit" class="btn btn-xs btn-primary nfse-btn-xs" style="' . $buttonStyle . '">Enviar por e-mail</button>'
                    ));
                }
                $html .= '</div>';
            }
            $html .= '</div>';
        }

        return $html;
    }

    private function refreshAfterAutomaticStatusCheck(int $invoiceId, ?array $nota): ?array
    {
        static $processedInvoices = [];

        if (!$nota) {
            return $nota;
        }

        if (isset($processedInvoices[$invoiceId])) {
            return $nota;
        }

        $status = trim((string) ($nota['status'] ?? ''));
        $chave = trim((string) ($nota['chave_acesso'] ?? ''));
        if ($status !== 'EMITIDA' || $chave !== '') {
            return $nota;
        }

        $processedInvoices[$invoiceId] = true;

        try {
            (new NfseService())->consultarStatus($invoiceId);
        } catch (\Throwable $e) {
            return $nota;
        }

        try {
            return (new NotaRepository())->findByInvoiceId($invoiceId) ?: $nota;
        } catch (\Throwable $e) {
            return $nota;
        }
    }
}
