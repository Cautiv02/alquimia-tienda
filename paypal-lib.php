<?php
/**
 * paypal-lib.php — PayPal Checkout (Orders API v2). El cliente paga en USD en la página de PayPal;
 * al volver, la tienda captura el pago y marca el pedido como pagado. Las claves se guardan en Ajustes.
 */
require_once __DIR__ . '/mp-lib.php';

function pp_base(): string { return setting('paypal_mode') === 'sandbox' ? 'https://api-m.sandbox.paypal.com' : 'https://api-m.paypal.com'; }

function pp_request(string $method, string $path, ?array $body = null, ?string $token = null, array $extra = []): array {
    $ch = curl_init(pp_base() . $path);
    $headers = array_merge(['Content-Type: application/json', 'Accept: application/json'], $extra);
    if ($token) $headers[] = 'Authorization: Bearer ' . $token;
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
    $raw = curl_exec($ch); $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    $data = is_string($raw) ? json_decode($raw, true) : null;
    return ['code' => $code, 'data' => is_array($data) ? $data : [], 'raw' => (string) $raw];
}

function pp_token(): ?string {
    $ch = curl_init(pp_base() . '/v1/oauth2/token');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => 'grant_type=client_credentials', CURLOPT_USERPWD => trim(setting('paypal_client_id')) . ':' . trim(setting('paypal_secret')),
        CURLOPT_HTTPHEADER => ['Accept: application/json'], CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25]);
    $raw = curl_exec($ch); $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    $d = is_string($raw) ? json_decode($raw, true) : null;
    if ($code !== 200 || empty($d['access_token'])) { error_log('[paypal] token HTTP ' . $code . ': ' . substr((string) $raw, 0, 300)); return null; }
    return (string) $d['access_token'];
}

function pp_ensure_columns(PDO $pdo): void {
    foreach (["ALTER TABLE orders ADD COLUMN paypal_order_id VARCHAR(40) NULL", "ALTER TABLE orders ADD COLUMN paypal_usd DECIMAL(10,2) NULL"] as $q) {
        try { $pdo->exec($q); } catch (Throwable $e) { /* ya existe */ }
    }
}

/** Crea la orden en PayPal. Devuelve [paypalOrderId, urlDeAprobación] o null si falla. */
function pp_create_order(PDO $pdo, int $orderId, string $orderNumber, string $uniqueCode, string $usd): ?array {
    $tk = pp_token(); if (!$tk) return null;
    $resultBase = SITE_URL . '/paypal-return.php?codigo=' . urlencode($uniqueCode);
    $body = [
        'intent' => 'CAPTURE',
        'purchase_units' => [['reference_id' => $orderNumber, 'custom_id' => $orderNumber, 'description' => mb_substr('Pedido ' . $orderNumber . ' - ' . SITE_NAME, 0, 120),
            'amount' => ['currency_code' => 'USD', 'value' => $usd]]],
        'payment_source' => ['paypal' => ['experience_context' => [
            'brand_name' => SITE_NAME, 'locale' => 'es-CL', 'landing_page' => 'LOGIN', 'shipping_preference' => 'NO_SHIPPING', 'user_action' => 'PAY_NOW',
            'return_url' => $resultBase . '&estado=ok', 'cancel_url' => $resultBase . '&estado=fallido']]],
    ];
    $r = pp_request('POST', '/v2/checkout/orders', $body, $tk, ['PayPal-Request-Id: ' . $orderNumber . '-' . bin2hex(random_bytes(4))]);
    $id = (string) ($r['data']['id'] ?? ''); $url = '';
    foreach ((array) ($r['data']['links'] ?? []) as $l) if (in_array($l['rel'] ?? '', ['payer-action', 'approve'], true)) { $url = (string) $l['href']; break; }
    if (!in_array($r['code'], [200, 201], true) || $id === '' || $url === '') { error_log('[paypal] crear orden HTTP ' . $r['code'] . ': ' . substr($r['raw'], 0, 500)); return null; }
    pp_ensure_columns($pdo);
    $pdo->prepare("UPDATE orders SET paypal_order_id = :p, paypal_usd = :u WHERE id = :id")->execute([':p' => $id, ':u' => $usd, ':id' => $orderId]);
    return [$id, $url];
}

/** Al volver el cliente de PayPal: captura el cobro, verifica monto y moneda, y marca el pedido como pagado. Devuelve un código de resultado. */
function process_paypal_return(PDO $pdo, string $uniqueCode, string $ppOrderId): string {
    pp_ensure_columns($pdo);
    $st = $pdo->prepare("SELECT id, order_number, financial_status, paypal_order_id, paypal_usd FROM orders WHERE unique_code = :c LIMIT 1");
    $st->execute([':c' => $uniqueCode]); $o = $st->fetch();
    if (!$o || $ppOrderId === '' || (string) $o['paypal_order_id'] !== $ppOrderId) return 'order_mismatch';
    if ($o['financial_status'] === 'pagado') return 'already_processed';
    $tk = pp_token(); if (!$tk) return 'api_error_token';

    $cap = pp_request('POST', '/v2/checkout/orders/' . rawurlencode($ppOrderId) . '/capture', new stdClass(), $tk, ['PayPal-Request-Id: cap-' . $ppOrderId]);
    $d = $cap['data'];
    if (!in_array($cap['code'], [200, 201], true)) {
        $issue = (string) ($d['details'][0]['issue'] ?? '');
        if ($issue === 'ORDER_ALREADY_CAPTURED') { $g = pp_request('GET', '/v2/checkout/orders/' . rawurlencode($ppOrderId), null, $tk); $d = $g['data']; }
        else { error_log('[paypal] capturar HTTP ' . $cap['code'] . ': ' . substr($cap['raw'], 0, 500)); return 'capture_failed'; }
    }
    if (($d['status'] ?? '') !== 'COMPLETED') return 'not_completed:' . ($d['status'] ?? '');
    $c = $d['purchase_units'][0]['payments']['captures'][0] ?? [];
    if (($c['status'] ?? '') !== 'COMPLETED') return 'capture_status:' . ($c['status'] ?? '');
    $capId = (string) ($c['id'] ?? ''); $val = (string) ($c['amount']['value'] ?? ''); $cur = (string) ($c['amount']['currency_code'] ?? '');
    if ($capId === '' || $cur !== 'USD' || abs((float) $val - (float) $o['paypal_usd']) > 0.01) {
        safe_notify($pdo, 'alerta', "Pago PayPal {$capId} del pedido {$o['order_number']} NO coincide (PayPal: {$val} {$cur} / esperado: {$o['paypal_usd']} USD). Revísalo en PayPal.", 'order', (int) $o['id']);
        return 'amount_mismatch';
    }

    $orderId = (int) $o['id']; $firstTime = false;
    $pdo->beginTransaction();
    try {
        $ex = $pdo->prepare("SELECT id FROM payments WHERE gateway_ref = :r LIMIT 1 FOR UPDATE"); $ex->execute([':r' => $capId]);
        if ($ex->fetch()) { $pdo->commit(); return 'already_processed'; }
        $amt = (float) $pdo->query("SELECT total_amount FROM orders WHERE id = " . $orderId)->fetchColumn();
        $pdo->prepare("INSERT INTO payments (order_id, gateway, gateway_ref, status, amount, raw_response, created_at) VALUES (:oid, 'paypal', :ref, 'aprobado', :a, :raw, NOW())")
            ->execute([':oid' => $orderId, ':ref' => $capId, ':a' => $amt, ':raw' => $cap['raw']]);
        $up = $pdo->prepare("UPDATE orders SET financial_status = 'pagado', payment_method = 'paypal', updated_at = NOW() WHERE id = :id AND financial_status IN ('pendiente','anulado')");
        $up->execute([':id' => $orderId]); $firstTime = $up->rowCount() > 0;
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }

    if ($firstTime) {
        try { if (AUTO_DELIVERY) deliver_order($pdo, $orderId); else notify_paid_order($pdo, $orderId); }
        catch (Throwable $e) {
            error_log('Post-pago PayPal pedido ' . $orderId . ': ' . $e->getMessage());
            safe_notify($pdo, 'alerta', "Pedido {$o['order_number']} pagado por PayPal, pero falló el aviso/entrega: " . $e->getMessage(), 'order', $orderId);
        }
    }
    return 'processed';
}
