<?php
/**
 * admin/renovaciones.php — licencias por tiempo (1 año, 12 meses…) con su fecha de vencimiento y avisos de renovación.
 * El vencimiento = fecha del pedido + duración que indica el título del producto.
 */
require_once __DIR__ . '/_auth.php';
require_once __DIR__ . '/../renewals-lib.php';
require_once __DIR__ . '/../payment-reminder-lib.php';
$pdo = get_pdo();
renew_ensure($pdo);

$brands = array_keys(renew_brand_keywords());
$F = [
    'marca'    => in_array((string) ($_GET['marca'] ?? ''), $brands, true) ? (string) $_GET['marca'] : '',
    'q'        => trim((string) ($_GET['q'] ?? '')),
    'exp_from' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['exp_from'] ?? '')) ? (string) $_GET['exp_from'] : '',
    'exp_to'   => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['exp_to'] ?? '')) ? (string) $_GET['exp_to'] : '',
    'orden'    => in_array((string) ($_GET['orden'] ?? ''), ['compra_desc', 'compra_asc', 'vence_asc', 'vence_desc'], true) ? (string) $_GET['orden'] : 'compra_desc',
    'estado'   => in_array((string) ($_GET['estado'] ?? ''), ['sin_aviso', 'avisado', 'vencido', 'vigente'], true) ? (string) $_GET['estado'] : '',
];
$back = 'renovaciones.php?' . http_build_query(array_filter($F, function ($v) { return $v !== ''; }));
$sortLink = function (string $a, string $b) use ($F) { // alterna entre dos órdenes al pulsar el encabezado
    $n = $F; $n['orden'] = ($F['orden'] === $a) ? $b : $a;
    return 'renovaciones.php?' . http_build_query(array_filter($n, function ($v) { return $v !== ''; }));
};

// Atajos de fecha
if (!empty($_GET['rango'])) {
    $r = (string) $_GET['rango']; $t = time();
    $map = ['15' => [0, 15], '30' => [0, 30], '60' => [0, 60], 'mes' => [0, 31]];
    if ($r === 'vencidas') { $F['exp_from'] = ''; $F['exp_to'] = date('Y-m-d', $t - 86400); $F['estado'] = ''; }
    elseif (isset($map[$r])) { $F['exp_from'] = date('Y-m-d', $t); $F['exp_to'] = date('Y-m-d', $t + $map[$r][1] * 86400); $F['estado'] = ''; }
    header('Location: renovaciones.php?' . http_build_query(array_filter($F, function ($v) { return $v !== ''; }))); exit;
}

// Wa: registra y abre el chat
if (!empty($_GET['wa'])) {
    $id = (int) $_GET['wa'];
    $row = null;
    $st = $pdo->prepare("SELECT order_id FROM order_items WHERE id = :i"); $st->execute([':i' => $id]); $oid = (int) $st->fetchColumn();
    foreach (renew_list($pdo, ['order_id' => $oid]) as $r) if ((int) $r['item_id'] === $id) { $row = $r; break; }
    $url = $row ? renew_wa_url($pdo, $row) : '';
    if ($url === '') { flash_set('Este pedido no tiene un teléfono válido para WhatsApp.', true); header('Location: ' . $back); exit; }
    renew_mark($pdo, $row, 'whatsapp');
    header('Location: ' . $url); exit;
}

// CSV
if (!empty($_GET['csv'])) {
    $rows = renew_list($pdo, $F);
    header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="renovaciones-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w'); fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Vence', 'Días', 'Cliente', 'Correo', 'Teléfono', 'Producto', 'Pedido', 'Fecha de compra', 'Avisos enviados']);
    foreach ($rows as $r) fputcsv($out, [$r['expires_on'], $r['days_left'], trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? '')), $r['email'], $r['phone'], ($r['label'] ?? cat_clean($r['title'])), $r['order_number'], substr($r['created_at'], 0, 10), $r['n_notices']]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $act = (string) ($_POST['act'] ?? '');
    if ($act === 'config') {
        settings_save($pdo, [
            'renew_auto'        => !empty($_POST['renew_auto']) ? '1' : '0',
            'renew_days_before' => (string) max(1, min(120, (int) ($_POST['renew_days_before'] ?? 15))),
        ]);
        flash_set('Configuración de avisos guardada.');
    } elseif ($act === 'enviar') {
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['ids'] ?? [])))));
        if (!$ids) flash_set('Selecciona al menos una licencia.', true);
        else {
            $set = array_flip($ids); $ok = 0; $seen = [];
            foreach (renew_list($pdo, []) as $r) { // todos; se filtran por id
                if (!isset($set[(int) $r['item_id']])) continue;
                if (renew_send_email($pdo, $r)) $ok++;
            }
            flash_set("Aviso de renovación enviado por correo a $ok de " . count($ids) . " licencia(s)." . (count($ids) > $ok ? ' Las demás no tienen un correo válido o fallaron.' : ''), $ok === 0);
        }
    } elseif ($act === 'marcar') {
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['ids'] ?? [])))));
        $set = array_flip($ids); $n = 0;
        foreach (renew_list($pdo, []) as $r) if (isset($set[(int) $r['item_id']])) { renew_mark($pdo, $r, 'manual'); $n++; }
        flash_set("$n licencia(s) marcadas como avisadas (sin enviar nada).");
    }
    header('Location: ' . $back); exit;
}

$rows = renew_list($pdo, $F);
$cronUrl = SITE_URL . '/cron-renovaciones.php?k=' . renew_cron_key();
$in = 'padding:9px 10px;border:1px solid var(--line);border-radius:8px;';
admin_header('Renovaciones');
flash_show();
$total = count($rows);
?>
<p class="tag">Licencias <b>por tiempo</b> (1 año, 12 meses…) de pedidos pagados. El vencimiento se calcula con la <b>fecha del pedido + la duración del título</b>. Los productos permanentes no aparecen.</p>

<div class="box">
  <form method="get" style="display:flex;gap:10px;flex-wrap:wrap;align-items:end;">
    <label class="tag">Marca<br><select name="marca" style="<?= $in ?>"><option value="">Todas</option><?php foreach ($brands as $b): ?><option <?= $F['marca'] === $b ? 'selected' : '' ?>><?= h($b) ?></option><?php endforeach; ?></select></label>
    <label class="tag">Producto, cliente o correo<br><input name="q" value="<?= h($F['q']) ?>" style="<?= $in ?>min-width:200px;"></label>
    <label class="tag">Vence desde<br><input type="date" name="exp_from" value="<?= h($F['exp_from']) ?>" style="<?= $in ?>"></label>
    <label class="tag">Vence hasta<br><input type="date" name="exp_to" value="<?= h($F['exp_to']) ?>" style="<?= $in ?>"></label>
    <label class="tag">Ordenar por<br><select name="orden" style="<?= $in ?>">
      <?php foreach (['compra_desc' => 'Compra: más reciente primero', 'compra_asc' => 'Compra: más antigua primero', 'vence_asc' => 'Vence: más próximo primero', 'vence_desc' => 'Vence: más lejano primero'] as $k => $l): ?><option value="<?= h($k) ?>" <?= $F['orden'] === $k ? 'selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></label>
    <label class="tag">Aviso<br><select name="estado" style="<?= $in ?>">
      <?php foreach (['' => 'Todos', 'sin_aviso' => 'Sin avisar', 'avisado' => 'Ya avisados', 'vigente' => 'Vigentes', 'vencido' => 'Vencidas'] as $k => $l): ?><option value="<?= h($k) ?>" <?= $F['estado'] === $k ? 'selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></label>
    <button class="btn-a" type="submit">Filtrar</button>
    <a class="btn-a ghost" href="renovaciones.php">Limpiar</a>
    <a class="btn-a ghost" href="<?= h($back . (strpos($back, '?') === false ? '?' : '&') . 'csv=1') ?>">Descargar CSV</a>
  </form>
  <p style="margin:12px 0 0;" class="tag">Atajos:
    <a href="?rango=15">vencen en 15 días</a> · <a href="?rango=30">en 30 días</a> · <a href="?rango=60">en 60 días</a> · <a href="?rango=vencidas">ya vencidas</a></p>
</div>

<form method="post" action="<?= h($back) ?>">
  <?= csrf_field() ?>
  <div style="display:flex;gap:10px;flex-wrap:wrap;margin:0 0 12px;align-items:center;">
    <span class="tag"><b><?= $total ?></b> licencia(s) · con las seleccionadas:</span>
    <button class="btn-a" type="submit" name="act" value="enviar" onclick="return alguno() && confirm('¿Enviar el aviso de renovación por correo a los clientes seleccionados?')">✉ Avisar por correo</button>
    <button class="btn-a ghost" type="submit" name="act" value="marcar" onclick="return alguno() && confirm('¿Marcarlas como avisadas SIN enviar nada? (por ejemplo, si ya los contactaste)')">Marcar como avisadas</button>
  </div>
  <table class="t">
    <tr><th style="width:34px;"><input type="checkbox" id="todos"></th><th><a href="<?= h($sortLink('vence_asc', 'vence_desc')) ?>" style="color:inherit;">Vence <?= $F['orden'] === 'vence_asc' ? '▲' : ($F['orden'] === 'vence_desc' ? '▼' : '↕') ?></a></th><th>Cliente</th><th>Producto</th><th><a href="<?= h($sortLink('compra_desc', 'compra_asc')) ?>" style="color:inherit;">Compra <?= $F['orden'] === 'compra_desc' ? '▼' : ($F['orden'] === 'compra_asc' ? '▲' : '↕') ?></a></th><th>Aviso</th><th>Acciones</th></tr>
    <?php foreach ($rows as $r):
      $cn = trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? ''));
      $d = (int) $r['days_left'];
      $col = $d < 0 ? '#a33' : ($d <= 15 ? '#b8892e' : 'inherit'); ?>
      <tr>
        <td><input type="checkbox" class="sel" name="ids[]" value="<?= (int) $r['item_id'] ?>"></td>
        <td><b style="color:<?= $col ?>;"><?= h(date('d/m/Y', strtotime($r['expires_on']))) ?></b><br><span class="tag"><?= $d < 0 ? 'venció hace ' . abs($d) . ' d' : ($d === 0 ? 'hoy' : 'en ' . $d . ' d') ?></span></td>
        <td><b><?= h($cn !== '' ? $cn : '(sin nombre)') ?></b><br><span class="tag"><?= h($r['email']) ?></span></td>
        <td class="tag"><?= h(mb_substr((string) ($r['label'] ?? $r['title']), 0, 100)) ?></td>
        <td class="tag"><a href="pedido.php?id=<?= (int) $r['order_id'] ?>"><?= h($r['order_number']) ?></a><br><?= h(date('d/m/Y', strtotime($r['created_at']))) ?></td>
        <td class="tag"><?= (int) $r['n_notices'] > 0 ? 'Avisado ' . (int) $r['n_notices'] . '× · ' . h(date('d/m/Y', strtotime($r['last_notice']))) : '—' ?></td>
        <td style="white-space:nowrap;">
          <?php if (pay_reminder_phone((string) $r['phone'])): ?><a class="btn-a ghost" style="padding:6px 12px;font-size:.8rem;" href="renovaciones.php?wa=<?= (int) $r['item_id'] ?>" target="_blank" rel="noopener">WhatsApp</a><?php else: ?><span class="tag">sin tel.</span><?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$rows): ?><tr><td colspan="7" class="tag">No hay licencias por tiempo con esos filtros.</td></tr><?php endif; ?>
  </table>
</form>

<div class="box" style="margin-top:22px;">
  <strong>Aviso automático de renovación</strong>
  <form method="post" action="<?= h($back) ?>" style="margin-top:8px;"><?= csrf_field() ?><input type="hidden" name="act" value="config">
    <label class="tag" style="display:block;margin-bottom:8px;"><input type="checkbox" name="renew_auto" value="1" <?= setting('renew_auto') === '1' ? 'checked' : '' ?>> Enviar solo, por correo, el aviso a quien tenga una licencia por vencer</label>
    <label class="tag" style="display:block;margin-bottom:10px;">Avisar con <input type="number" name="renew_days_before" min="1" max="120" value="<?= h(setting('renew_days_before')) ?>" style="<?= $in ?>width:80px;"> días de anticipación</label>
    <button class="btn-a" type="submit">Guardar</button>
  </form>
  <p class="tag" style="margin:12px 0 4px;">Para que se envíe solo cada día necesitas una tarea programada en cPanel (Cron Jobs, una vez al día), con este comando:</p>
  <p style="margin:0;"><code style="word-break:break-all;">curl -s "<?= h($cronUrl) ?>" &gt; /dev/null</code></p>
  <p class="tag" style="margin:8px 0 0;">Cada licencia se avisa una sola vez. El texto del correo lo editas en <a href="correos.php#t-renovacion">Correos</a>.</p>
</div>
<script>
  (function () {
    var all = document.getElementById('todos');
    if (all) all.addEventListener('change', function () { document.querySelectorAll('.sel').forEach(function (c) { c.checked = all.checked; }); });
    window.alguno = function () { if (document.querySelector('.sel:checked')) return true; alert('Selecciona al menos una licencia.'); return false; };
  })();
</script>
<?php admin_footer();
