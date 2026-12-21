<?php
/**
 * carrito.php — carrito de compra. Acciones (POST): add, set, remove, clear. Luego checkout con Mercado Pago.
 */
require_once __DIR__ . '/delivery-engine.php';
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/catalog-lib.php';
require_once __DIR__ . '/cart-lib.php';
require_once __DIR__ . '/coupon-lib.php';
require_once __DIR__ . '/soldout-lib.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $cart = cart_get();
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'add') {
        $vid = (int) ($_POST['variant_id'] ?? 0);
        $qty = max(1, min(CART_MAX_QTY, (int) ($_POST['quantity'] ?? 1)));
        if ($vid > 0) {
            $pidAdd = 0;
            try { $pq = get_pdo()->prepare("SELECT product_id FROM product_variants WHERE id = :v"); $pq->execute([':v' => $vid]); $pidAdd = (int) $pq->fetchColumn(); } catch (Throwable $e) {}
            $vsm = variant_stock_map();
            if (isset($vsm[$vid]) && $vsm[$vid] <= 0) { header('Location: producto.php?id=' . $pidAdd); exit; }
            if ($pidAdd && is_soldout($pidAdd)) { header('Location: ' . ($pidAdd ? 'producto.php?id=' . $pidAdd : 'catalogo.php')); exit; }
            $cart[$vid] = min(CART_MAX_QTY, ($cart[$vid] ?? 0) + $qty);
            $ae = strtolower(trim((string) ($_POST['account_email'] ?? '')));
            if ($ae !== '' && filter_var($ae, FILTER_VALIDATE_EMAIL) && strlen($ae) <= 120) { $accs = cart_acc_get(); $accs[$vid] = $ae; cart_acc_save($accs); }
            try { track_event('cart_add', $pidAdd ?: null); } catch (Throwable $e) {}
        }
    } elseif ($action === 'set') {
        foreach ((array) ($_POST['qty'] ?? []) as $vid => $qty) {
            $vid = (int) $vid; $qty = (int) $qty;
            if ($qty <= 0) unset($cart[$vid]); elseif (isset($cart[$vid])) $cart[$vid] = min(CART_MAX_QTY, $qty);
        }
        $accs = cart_acc_get();
        foreach ((array) ($_POST['acc'] ?? []) as $vid => $e) {
            $e = strtolower(trim((string) $e)); $vid = (int) $vid;
            if ($e === '') unset($accs[$vid]); elseif (filter_var($e, FILTER_VALIDATE_EMAIL) && strlen($e) <= 120) $accs[$vid] = $e;
        }
        cart_acc_save($accs);
    } elseif ($action === 'remove') {
        unset($cart[(int) ($_POST['variant_id'] ?? 0)]);
        $accs = cart_acc_get(); unset($accs[(int) ($_POST['variant_id'] ?? 0)]); cart_acc_save($accs);
    } elseif ($action === 'clear') {
        $cart = [];
    }
    cart_save($cart);
    if ($action === 'add' && !empty($_POST['stay']) && (int) ($_POST['product_ref'] ?? 0) > 0) { header('Location: producto.php?id=' . (int) $_POST['product_ref'] . '&added=1'); exit; }
    header('Location: carrito.php');
    exit;
}

$pdo = get_pdo();
$cart = cart_get();
$lines = []; $total = 0; $clean = [];
foreach ($cart as $vid => $qty) {
    $st = $pdo->prepare("SELECT pv.id, pv.title AS vt, pv.price, p.id AS pid, p.title AS pt, p.image_url
        FROM product_variants pv JOIN products p ON p.id = pv.product_id WHERE pv.id = :id AND p.status = 'activo'");
    $st->execute([':id' => $vid]);
    $r = $st->fetch();
    if (!$r || (int) round((float) $r['price']) <= 0) continue; // producto retirado: se omite
    $unit = (int) round((float) $r['price']);
    $title = $r['pt'] . ((trim((string) $r['vt']) !== '' && $r['vt'] !== 'Default Title') ? ' — ' . $r['vt'] : '');
    $lines[] = ['vid' => $vid, 'qty' => $qty, 'unit' => $unit, 'title' => $title, 'pid' => $r['pid'], 'img' => $r['image_url'], 'needacc' => variant_needs_account((string) $r['vt']), 'sold' => is_soldout((int) $r['pid']) || (isset(variant_stock_map()[(int) $vid]) && variant_stock_map()[(int) $vid] < (int) $qty)];
    $total += $unit * $qty; $clean[$vid] = $qty;
}
$accs = cart_acc_get(); $missingAcc = false;
foreach ($lines as $l) if (!empty($l['needacc']) && empty($accs[(int) $l['vid']])) $missingAcc = true;
$soldLines = []; foreach ($lines as $l) if (!empty($l['sold'])) $soldLines[] = $l['title'];
if ($clean !== $cart) cart_save($clean); // quita productos que ya no existen

require_once __DIR__ . '/seo-lib.php'; seo_set(['noindex' => true]);
site_header('Carrito', 'Tu carrito de compra');
?>
<style>
  .cart-grid { display:grid; grid-template-columns: minmax(0,1.4fr) minmax(0,.8fr); gap: 28px; align-items:start; }
  .cart-grid > * { min-width:0; }
  .cart-line { display:grid; grid-template-columns: 72px minmax(0,1fr) auto 100px 44px; gap:14px; align-items:center; padding:16px 0; border-bottom:1px solid var(--line); }
  .cart-item { border-bottom:1px solid var(--line); }
  .cart-item:last-of-type { border-bottom:0; }
  .cart-item .cart-line { border-bottom:0; }
  .cart-acc { padding:0 0 16px; }
  .cart-acc label { display:block; font-size:.85rem; font-weight:600; margin-bottom:6px; }
  .cart-acc input { width:100%; padding:12px 14px; font-size:16px; border:1px solid var(--line); border-radius:10px; font-family:var(--sans); box-sizing:border-box; }
  .cart-acc.need input { border-color:#d9a441; background:#fff9ec; }
  .cart-thumb { width:72px; height:72px; border-radius:10px; background:var(--surface-tint); overflow:hidden; }
  .cart-thumb img { width:100%; height:100%; object-fit:cover; display:block; }
  .cart-info { min-width:0; }
  .cart-info a { color:var(--text); text-decoration:none; font-weight:600; line-height:1.3; display:block; overflow-wrap:anywhere; }
  .cart-unit { color:var(--ash); font-size:.88rem; margin-top:4px; }
  .cart-sub { text-align:right; font-weight:700; }
  .stepper { display:inline-flex; align-items:stretch; border:1px solid var(--line); border-radius:10px; overflow:hidden; background:#fff; height:44px; }
  .stepper input { width:46px; border:0; text-align:center; font-size:1rem; font-weight:600; font-family:var(--sans); background:transparent; -moz-appearance:textfield; padding:0; }
  .stepper input::-webkit-outer-spin-button, .stepper input::-webkit-inner-spin-button { -webkit-appearance:none; margin:0; }
  .stepper input:focus { outline:none; background:var(--surface-tint); }
  .st-btns { display:flex; flex-direction:column; border-left:1px solid var(--line); }
  .st-btns button { flex:1; width:36px; border:0; background:var(--surface-tint); color:var(--text); cursor:pointer; font-size:.7rem; line-height:1; padding:0; }
  .st-btns button + button { border-top:1px solid var(--line); }
  .st-btns button:hover, .st-btns button:active { background:var(--gold); color:#fff; }
  .trash { width:44px; height:44px; display:flex; align-items:center; justify-content:center; border:1px solid var(--line); border-radius:10px; background:#fff; color:#8a1f1f; cursor:pointer; padding:0; }
  .trash:hover, .trash:active { background:#fdeaea; border-color:#e3b3b3; }
  .trash svg { width:20px; height:20px; }
  .cart-actions { display:flex; flex-wrap:wrap; gap:8px 18px; align-items:center; margin:16px 0 0; }
  .cart-actions form { display:inline; margin:0; }
  .link-btn { background:none; border:none; color:var(--ash); cursor:pointer; font-size:.9rem; text-decoration:underline; padding:8px 0; font-family:var(--sans); }
  @media (max-width: 800px) { .cart-grid { grid-template-columns: 1fr; gap: 18px; } }
  @media (max-width: 600px) {
    .page { padding-top: 22px; }
    .cart-grid .panel { padding: 16px; border-radius: 14px; }
    .cart-line { grid-template-columns: 48px minmax(0,1fr) auto; grid-template-areas: "th info rm" "th qty sub"; gap:10px 12px; padding:14px 0; align-items:center; }
    .cart-thumb { grid-area: th; width:48px; height:48px; border-radius:8px; align-self:start; }
    .cart-info { grid-area: info; }
    .cart-line .trash { grid-area: rm; align-self:start; }
    .cart-line .stepper { grid-area: qty; justify-self:start; }
    .cart-line .cart-sub { grid-area: sub; align-self:center; justify-self:end; white-space:nowrap; }
    .cart-info a { font-size:.95rem; }
    .cart-grid .field input, .cart-grid .field select { font-size:16px; padding:13px 14px; } /* 16px evita el zoom automático en iPhone */
    .cart-grid .btn-block { padding:16px 20px; }
    .pay-choice label { display:block; padding:12px 0; line-height:1.35; }
  }
</style>
<div class="wrap page">
  <h1>Tu carrito</h1>
  <?php if (!$lines): ?>
    <div class="panel"><p class="lead">Tu carrito está vacío.</p><p><a class="btn-gold" href="catalogo.php">Ver el catálogo</a></p></div>
  <?php else: ?>
  <div class="cart-grid">
    <div class="panel">
      <form method="post" id="cartform"><input type="hidden" name="action" value="set">
        <?php foreach ($lines as $l): ?>
        <div class="cart-item">
        <div class="cart-line">
          <div class="cart-thumb"><?php if ($l['img']): ?><img src="<?= h($l['img']) ?>" alt=""><?php endif; ?></div>
          <div class="cart-info">
            <a href="producto.php?id=<?= (int) $l['pid'] ?>"><?= h(display_title((string) $l['title'])) ?></a>
            <div class="cart-unit"><?= money($l['unit']) ?> c/u</div>
          </div>
          <div class="stepper">
            <input type="number" inputmode="numeric" min="1" max="<?= CART_MAX_QTY ?>" name="qty[<?= (int) $l['vid'] ?>]" value="<?= (int) $l['qty'] ?>" aria-label="Cantidad" onchange="this.form.submit()">
            <span class="st-btns"><button type="button" data-step="1" aria-label="Aumentar cantidad">▲</button><button type="button" data-step="-1" aria-label="Disminuir cantidad">▼</button></span>
          </div>
          <div class="cart-sub"><?= money($l['unit'] * $l['qty']) ?></div>
          <button class="trash" type="submit" form="rm<?= (int) $l['vid'] ?>" aria-label="Quitar del carrito" title="Quitar del carrito"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 6h18M8 6V4a1 1 0 011-1h6a1 1 0 011 1v2M6 6l1 14a2 2 0 002 2h6a2 2 0 002-2l1-14M10 11v6M14 11v6"/></svg></button>
        </div>
        <?php if (!empty($l['needacc'])): $ev = $accs[(int) $l['vid']] ?? ''; ?>
        <div class="cart-acc<?= $ev === '' ? ' need' : '' ?>">
          <label for="acc<?= (int) $l['vid'] ?>">Correo para recibir la invitación a la suscripción <span style="font-weight:400;color:var(--ash);">(puede ser distinto al de la compra)</span></label>
          <input id="acc<?= (int) $l['vid'] ?>" type="email" name="acc[<?= (int) $l['vid'] ?>]" value="<?= h($ev) ?>" maxlength="120" inputmode="email" placeholder="tucorreo@gmail.com" onchange="this.form.submit()">
        </div>
        <?php endif; ?>
        </div>
        <?php endforeach; ?>
      </form>
      <?php foreach ($lines as $l): ?>
        <form method="post" id="rm<?= (int) $l['vid'] ?>"><input type="hidden" name="action" value="remove"><input type="hidden" name="variant_id" value="<?= (int) $l['vid'] ?>"></form>
      <?php endforeach; ?>
      <div class="cart-actions"><a href="catalogo.php" style="font-size:.95rem;padding:8px 0;">← Seguir comprando</a>
        <form method="post"><input type="hidden" name="action" value="clear"><button class="link-btn" type="submit" onclick="return confirm('¿Vaciar todo el carrito?')">Vaciar carrito</button></form></div>
      <script>
      document.querySelectorAll('.st-btns button').forEach(function (b) {
        b.addEventListener('click', function () {
          var i = b.closest('.stepper').querySelector('input'), max = parseInt(i.max, 10) || 10;
          var v = (parseInt(i.value, 10) || 1) + parseInt(b.dataset.step, 10);
          if (v < 1 || v > max) return;
          i.value = v; i.form.submit();
        });
      });
      </script>
    </div>

    <div class="panel">
      <h2 style="font-family:var(--serif);margin:0 0 14px;font-size:1.2rem;">Finalizar compra</h2>
      <p style="margin:0 0 18px;display:flex;justify-content:space-between;"><span>Total</span><span class="price-big"><?= money($total) ?></span></p>
      <form method="post" action="checkout-create-preference.php">
        <input type="hidden" name="cart" value="1">
        <div class="field"><label for="name">Nombre</label><input id="name" type="text" name="name" autocomplete="name" required></div>
        <div class="field"><label for="email">Correo (aquí te enviamos tus claves)</label><input id="email" type="email" name="email" autocomplete="email" required></div>
        <div class="field"><label for="phone">WhatsApp (opcional)</label><input id="phone" type="tel" name="phone" autocomplete="tel" placeholder="+56 9 ..."></div>
        <div class="hp"><input type="text" name="website" tabindex="-1" autocomplete="off"></div>
        <?php $cp = coupon_config(); if (coupon_field_visible()): ?>
        <div class="field"><label for="coupon">¿Tienes un código de descuento? (opcional)</label>
          <input id="coupon" type="text" name="coupon" autocomplete="off" style="text-transform:uppercase;" maxlength="30">
          <p id="cdisc" style="display:none;margin:6px 0 0;font-size:.85rem;color:#1b5e33;"></p>
          <p style="margin:4px 0 0;font-size:.76rem;color:var(--ash);">Lo verificamos con tu correo. El código de primer pedido vale solo en tu primera compra.</p>
        </div>
        <script>
        (function () {
          var code = <?= json_encode($cp['code']) ?>, pct = <?= (int) $cp['percent'] ?>, total = <?= (int) $total ?>;
          var i = document.getElementById('coupon'), d = document.getElementById('cdisc');
          function fmt(n) { return '$' + Math.round(n).toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.'); }
          i.addEventListener('input', function () {
            var ok = code !== '' && i.value.replace(/\s+/g, '').toUpperCase() === code;
            d.style.display = ok ? 'block' : 'none';
            if (ok) d.textContent = '✓ ' + pct + '% de descuento: pagarías aprox. ' + fmt(total * (100 - pct) / 100);
          });
        })();
        </script>
        <?php endif; ?>
        <?php if (transfer_enabled() || binance_enabled() || paypal_enabled()): ?>
        <div class="pay-choice" role="radiogroup" aria-label="Medio de pago">
          <label><input type="radio" name="payment_method" value="mercadopago" checked> Mercado Pago (tarjeta, débito, saldo)</label>
          <?php if (paypal_enabled()): ?><label><input type="radio" name="payment_method" value="paypal"> PayPal <span class="tag">≈ US$ <?= h(paypal_usd($total)) ?> · se paga en dólares</span></label><?php endif; ?>
          <?php if (transfer_enabled()): ?><label><input type="radio" name="payment_method" value="transferencia"> Transferencia bancaria</label><?php endif; ?>
          <?php if (binance_enabled()): ?><label><input type="radio" name="payment_method" value="binance"> Binance Pay (USDT) <span class="tag">≈ <?= h(binance_usdt($total)) ?> USDT · sin cupones de descuento</span></label><?php endif; ?>
        </div>
        <?php endif; ?>
        <?php if (binance_enabled() && coupon_field_visible()): ?>
        <script>
        (function () {
          var c = document.getElementById('coupon'), d = document.getElementById('cdisc'), f = c.closest('.field');
          var note = document.createElement('p'); note.style.cssText = 'display:none;margin:6px 0 0;font-size:.82rem;color:#8a1f1f;';
          note.textContent = 'Los códigos de descuento no aplican al pagar en USDT.'; f.appendChild(note);
          function upd() {
            var bn = document.querySelector('input[name=payment_method][value=binance]').checked;
            c.disabled = bn; if (bn) { c.value = ''; d.style.display = 'none'; } note.style.display = bn ? 'block' : 'none'; f.style.opacity = bn ? .6 : 1;
          }
          document.querySelectorAll('input[name=payment_method]').forEach(function (r) { r.addEventListener('change', upd); });
          upd();
        })();
        </script>
        <?php endif; ?>
        <?php if ($soldLines): ?><p class="added-note" style="background:#fdeaea;color:#8a1f1f;">Hay productos agotados en tu carrito (<?= h(implode(', ', $soldLines)) ?>). Quítalos para continuar.</p>
        <button class="btn-block" type="button" disabled style="opacity:.55;cursor:not-allowed;">No disponible</button>
        <?php elseif ($missingAcc): ?><p class="added-note" style="background:#fff4dc;color:#7a5200;">Falta el correo para recibir la invitación a tu suscripción. Escríbelo en el producto de arriba para continuar.</p>
        <button class="btn-block" type="button" disabled style="opacity:.55;cursor:not-allowed;">Completa el correo de tu cuenta</button>
        <?php else: ?>
        <button class="btn-block" type="submit"><?= (transfer_enabled() || binance_enabled() || paypal_enabled()) ? 'Continuar' : 'Pagar con Mercado Pago' ?> · <?= money($total) ?></button>
        <p style="font-size:.78rem;color:var(--ash);margin:12px 0 0;text-align:center;">Pago seguro con Mercado Pago. Recibirás tus claves por correo.</p>
        <?php endif; ?>
      </form>
    </div>
  </div>
  <?php endif; ?>
</div>
<?php site_footer();
