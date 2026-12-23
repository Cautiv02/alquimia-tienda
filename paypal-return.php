<?php
/**
 * paypal-return.php — a donde vuelve el cliente desde PayPal (?codigo=AD-XXXX-XXXX&estado=ok|fallido&token=<orden PayPal>).
 * Captura el pago y envía al cliente a la página de resultado.
 */
require_once __DIR__ . '/paypal-lib.php';
$pdo = get_pdo();
$code = strtoupper(trim((string) ($_GET['codigo'] ?? '')));
$estado = (string) ($_GET['estado'] ?? '');
$tokenId = preg_replace('/[^A-Za-z0-9]/', '', (string) ($_GET['token'] ?? ''));
$res = '';
if ($estado === 'ok' && $code !== '' && $tokenId !== '') {
    try { $res = process_paypal_return($pdo, $code, $tokenId); } catch (Throwable $e) { error_log('[paypal-return] ' . $e->getMessage()); $res = 'error'; }
}
error_log('[paypal-return] codigo=' . $code . ' estado=' . $estado . ' orden=' . $tokenId . ' -> ' . ($res !== '' ? $res : 'sin_captura'));
$ok = in_array($res, ['processed', 'already_processed'], true);
$to = SITE_URL . '/pedido-resultado.php?codigo=' . urlencode($code) . '&estado=' . ($ok ? 'ok' : ($estado === 'ok' ? 'pendiente' : 'fallido'));
header('Location: ' . $to);
exit;
