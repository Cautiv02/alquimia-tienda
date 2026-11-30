<?php
/**
 * renewals-lib.php — vencimiento de licencias por tiempo y avisos de renovación.
 * El vencimiento se calcula desde la fecha del pedido y la duración que dice el título del producto
 * (p. ej. «1 Año», «12 Meses», «3 Años», «30 días»). Los productos permanentes o sin duración no aparecen.
 */
require_once __DIR__ . '/catalog-lib.php';
require_once __DIR__ . '/settings-lib.php';
require_once __DIR__ . '/mail-templates-lib.php';
require_once __DIR__ . '/delivery-engine.php';

function renew_ensure(PDO $pdo): void {
    static $done = false; if ($done) return; $done = true;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS renewal_notices (
            id INT AUTO_INCREMENT PRIMARY KEY,
            order_item_id INT NOT NULL,
            order_id INT NOT NULL,
            expires_on DATE NOT NULL,
            channel VARCHAR(12) NOT NULL DEFAULT 'correo',
            sent_at DATETIME NOT NULL,
            KEY k_item (order_item_id), KEY k_order (order_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Throwable $e) { error_log('[renovaciones] ' . $e->getMessage()); }
}

function renew_cron_key(): string { return substr(hash_hmac('sha256', 'renovar', (defined('DB_PASS') ? DB_PASS : 'alq') . '|cron'), 0, 24); }

/** Duración en días según el título, o null si es permanente / no se puede saber. */
function renew_duration_days(string $title): ?int {
    $t = mb_strtolower(cat_clean($title));
    if (preg_match('/permanente|vitalicia|lifetime|de por vida/u', $t)) return null;
    if (preg_match('/(\d+)\s*a[ñn]os?/u', $t, $m) && (int) $m[1] >= 1 && (int) $m[1] <= 10) return (int) $m[1] * 365;
    if (preg_match('/(\d+)\s*mes(es)?/u', $t, $m) && (int) $m[1] >= 1 && (int) $m[1] <= 60) return (int) round((int) $m[1] * 30.4375);
    if (preg_match('/(\d+)\s*d[ií]as?/u', $t, $m) && (int) $m[1] >= 7 && (int) $m[1] <= 730) return (int) $m[1];
    if (preg_match('/\ba[ñn]o\b|anual/u', $t)) return 365;
    return null;
}

/** Palabras clave por marca para filtrar por título. */
function renew_brand_keywords(): array {
    return [
        'Autodesk'  => ['autodesk', 'autocad', 'civil 3d', 'revit', '3ds max', 'maya', 'inventor', 'fusion'],
        'Adobe'     => ['adobe', 'acrobat', 'photoshop', 'illustrator', 'creative cloud', 'premiere'],
        'Microsoft Office' => ['office', '365', 'visio', 'project', 'word', 'excel'],
        'Windows'   => ['windows'],
        'Antivirus' => ['mcafee', 'kaspersky', 'eset', 'norton', 'avast', 'panda', 'malwarebytes', 'avg', 'bitdefender'],
        'Suscripciones (ChatGPT, Spotify…)' => ['chatgpt', 'chat gpt', 'gemini', 'perplexity', 'spotify', 'hbo', 'prime video', 'netflix', 'duolingo', 'canva'],
    ];
}

/**
 * Pedidos pagados con productos por tiempo y su vencimiento.
 * $o: marca (clave de renew_brand_keywords), q (texto), exp_from / exp_to (YYYY-MM-DD sobre el vencimiento),
 *     estado ('' | 'sin_aviso' | 'avisado' | 'vencido' | 'vigente'), order_id.
 * Devuelve filas ordenadas por vencimiento.
 */
function renew_list(PDO $pdo, array $o = []): array {
    renew_ensure($pdo);
    $where = ["o.financial_status = 'pagado'"]; $args = [];
    if (!empty($o['order_id'])) { $where[] = 'o.id = :oid'; $args[':oid'] = (int) $o['order_id']; }
    else $where[] = "o.created_at >= DATE_SUB(CURDATE(), INTERVAL 11 YEAR)";
    $kw = !empty($o['marca']) ? (renew_brand_keywords()[$o['marca']] ?? []) : [];
    $full = "CONCAT_WS(' ', oi.title, pv.title, p.title)";
    if ($kw) { $or = []; foreach ($kw as $i => $w) { $or[] = "$full LIKE :b$i"; $args[":b$i"] = '%' . $w . '%'; } $where[] = '(' . implode(' OR ', $or) . ')'; }
    $q = trim((string) ($o['q'] ?? ''));
    if ($q !== '') { $where[] = "($full LIKE :q OR o.email LIKE :q OR o.order_number LIKE :q OR CONCAT_WS(' ', c.first_name, c.last_name) LIKE :q)"; $args[':q'] = '%' . $q . '%'; }
    $where[] = "($full LIKE '%año%' OR $full LIKE '%ano%' OR $full LIKE '%mes%' OR $full LIKE '%anual%' OR $full LIKE '%día%' OR $full LIKE '%dia%')";
    $sql = "SELECT oi.id AS item_id, oi.title, pv.title AS variant_title, p.title AS product_title, o.id AS order_id, o.order_number, o.email, o.phone, o.created_at, c.first_name, c.last_name,
                   (SELECT MAX(rn.sent_at) FROM renewal_notices rn WHERE rn.order_item_id = oi.id) AS last_notice,
                   (SELECT COUNT(*) FROM renewal_notices rn WHERE rn.order_item_id = oi.id) AS n_notices
            FROM order_items oi JOIN orders o ON o.id = oi.order_id
            LEFT JOIN product_variants pv ON pv.id = oi.variant_id LEFT JOIN products p ON p.id = oi.product_id LEFT JOIN customers c ON c.id = o.customer_id
            WHERE " . implode(' AND ', $where) . " ORDER BY o.created_at ASC, oi.id ASC LIMIT 5000";
    $st = $pdo->prepare($sql); $st->execute($args);
    $today = new DateTimeImmutable('today');
    $from = !empty($o['exp_from']) ? $o['exp_from'] : null; $to = !empty($o['exp_to']) ? $o['exp_to'] : null;
    $estado = (string) ($o['estado'] ?? '');
    $out = [];
    foreach ($st->fetchAll() as $r) {
        // La duración manda en la variante («1 Año», «3 Años»); si no la trae, se mira el título del pedido y luego el del producto
        $days = renew_duration_days((string) ($r['variant_title'] ?? ''));
        if ($days === null && !preg_match('/permanente|vitalicia|lifetime|de por vida/iu', (string) ($r['variant_title'] ?? ''))) {
            $days = renew_duration_days((string) $r['title']);
            if ($days === null) $days = renew_duration_days((string) ($r['product_title'] ?? ''));
        }
        if ($days === null) continue;
        $r['label'] = renew_item_label($r);
        $exp = (new DateTimeImmutable(substr((string) $r['created_at'], 0, 10)))->modify('+' . $days . ' days');
        $e = $exp->format('Y-m-d');
        if ($from && $e < $from) continue;
        if ($to && $e > $to) continue;
        $left = (int) $today->diff($exp)->format('%r%a');
        $r['expires_on'] = $e; $r['days_left'] = $left; $r['dur_days'] = $days;
        $notified = (int) $r['n_notices'] > 0;
        if ($estado === 'sin_aviso' && $notified) continue;
        if ($estado === 'avisado' && !$notified) continue;
        if ($estado === 'vencido' && $left >= 0) continue;
        if ($estado === 'vigente' && $left < 0) continue;
        $out[] = $r;
    }
    $ord = (string) ($o['orden'] ?? 'compra_desc');
    usort($out, function ($a, $b) use ($ord) {
        switch ($ord) {
            case 'vence_asc':   $c = strcmp($a['expires_on'], $b['expires_on']); break;
            case 'vence_desc':  $c = strcmp($b['expires_on'], $a['expires_on']); break;
            case 'compra_asc':  $c = strcmp((string) $a['created_at'], (string) $b['created_at']); break;
            default:            $c = strcmp((string) $b['created_at'], (string) $a['created_at']); break; // compra_desc
        }
        return $c ?: ($b['item_id'] <=> $a['item_id']);
    });
    return $out;
}

/** Nombre para mostrar: título del pedido y, si no lo incluye, la variante («Office 365 — 3 Años»). */
function renew_item_label(array $r): string {
    $t = trim(preg_replace('/\s+/', ' ', display_title((string) $r['title'])));
    $v = trim(preg_replace('/\s+/', ' ', cat_clean((string) ($r['variant_title'] ?? ''))));
    if ($t === '') $t = trim(cat_clean((string) ($r['product_title'] ?? '')));
    if ($v !== '' && mb_stripos($t, $v) === false) $t .= ' — ' . $v;
    return $t;
}

function renew_vars(PDO $pdo, array $row): array {
    $v = mail_order_vars($pdo, (int) $row['order_id']);
    $v['producto'] = (string) ($row['label'] ?? $row['title']);
    $v['vence'] = date('d/m/Y', strtotime($row['expires_on']));
    $d = (int) $row['days_left'];
    $v['dias'] = $d >= 0 ? (string) $d : '0';
    $v['estado_vence'] = $d > 0 ? "vence en $d día" . ($d === 1 ? '' : 's') : ($d === 0 ? 'vence hoy' : 'venció el ' . $v['vence']);
    $v['enlace_tienda'] = SITE_URL . '/catalogo.php';
    return $v;
}

function renew_mark(PDO $pdo, array $row, string $channel): void {
    renew_ensure($pdo);
    $pdo->prepare("INSERT INTO renewal_notices (order_item_id, order_id, expires_on, channel, sent_at) VALUES (:i, :o, :e, :c, NOW())")
        ->execute([':i' => (int) $row['item_id'], ':o' => (int) $row['order_id'], ':e' => $row['expires_on'], ':c' => $channel]);
}

function renew_send_email(PDO $pdo, array $row): bool {
    if (!filter_var((string) $row['email'], FILTER_VALIDATE_EMAIL)) return false;
    [$subject, $html] = mail_render('renovacion', renew_vars($pdo, $row));
    $ok = smtp_send((string) $row['email'], $subject, $html, '', defined('NOTIFY_EMAIL') ? NOTIFY_EMAIL : null);
    if ($ok) renew_mark($pdo, $row, 'correo');
    return $ok;
}

function renew_wa_url(PDO $pdo, array $row): string {
    require_once __DIR__ . '/payment-reminder-lib.php';
    $ph = pay_reminder_phone((string) $row['phone']);
    if ($ph === '') return '';
    return 'https://wa.me/' . $ph . '?text=' . rawurlencode(mail_plain('renovacion', renew_vars($pdo, $row)));
}

/** Envío automático (cron): licencias que vencen dentro de los próximos N días y aún sin aviso. Devuelve cuántos correos envió. */
function renew_auto_run(PDO $pdo, int $limit = 40): int {
    if (setting('renew_auto') !== '1') return 0;
    $n = max(1, min(120, (int) setting('renew_days_before') ?: 15));
    $today = date('Y-m-d'); $to = date('Y-m-d', strtotime("+$n days"));
    $sent = 0;
    foreach (renew_list($pdo, ['exp_from' => $today, 'exp_to' => $to, 'estado' => 'sin_aviso']) as $r) {
        if ($sent >= $limit) break;
        if (renew_send_email($pdo, $r)) $sent++;
    }
    return $sent;
}
