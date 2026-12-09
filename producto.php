<?php
/**
 * producto.php?id=ID — ficha de producto con opciones (variantes) y formulario de compra.
 * Envía a checkout-create-preference.php.
 */
require_once __DIR__ . '/delivery-engine.php';
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/catalog-lib.php';
require_once __DIR__ . '/soldout-lib.php';
require_once __DIR__ . '/cart-lib.php';

$pdo = get_pdo();
$id = (int) ($_GET['id'] ?? 0);
// Sin id ni handle (producto.php a secas): no hay nada que mostrar -> catálogo
if (!$id && empty($_GET['handle'])) { header('Location: ' . SITE_URL . '/catalogo.php', true, 301); exit; }
// Enlaces antiguos de Shopify (/products/<handle>) -> ficha actual con redirección permanente
if (!$id && !empty($_GET['handle'])) {
    $hs = $pdo->prepare("SELECT id FROM products WHERE handle = :h AND status = 'activo' LIMIT 1");
    $hs->execute([':h' => (string) $_GET['handle']]);
    $hid = (int) $hs->fetchColumn();
    if ($hid) { header('Location: ' . SITE_URL . '/producto.php?id=' . $hid, true, 301); exit; }
    // Enlace antiguo con nombre algo distinto (ofertas, "copia"…): buscamos el producto más parecido
    $hid = product_handle_guess($pdo, (string) $_GET['handle']);
    if ($hid) { header('Location: ' . SITE_URL . '/producto.php?id=' . $hid, true, 301); exit; }
    $id = 0;
}

$st = $pdo->prepare("SELECT * FROM products WHERE id = :id AND status = 'activo'");
$st->execute([':id' => $id]);
$p = $st->fetch();

if (!$p) {
    http_response_code(404);
    seo_set(['noindex' => true]);
    site_header('Producto no encontrado');
    echo '<div class="wrap page"><div class="panel"><h1>Producto no encontrado</h1><p class="lead">Es posible que ya no esté disponible.</p><p><a class="btn-gold" href="catalogo.php">Ver el catálogo</a></p></div></div>';
    site_footer();
    exit;
}

$vs = $pdo->prepare("SELECT id, title, price, compare_at_price FROM product_variants WHERE product_id = :id ORDER BY price ASC, id ASC");
$vs->execute([':id' => $id]);
$variants = $vs->fetchAll();
if (!old_prices_on()) { foreach ($variants as &$_v) { $_v['compare_at_price'] = null; } unset($_v); }
$vstock = variant_stock_map();
$firstOk = null; foreach ($variants as $i => $v) { if (!isset($vstock[(int) $v['id']]) || $vstock[(int) $v['id']] > 0) { $firstOk = $i; break; } }

// Descripción de Shopify: dejamos solo etiquetas básicas
$descHtml = desc_clean(strip_tags((string) $p['description_html'], '<p><br><ul><ol><li><strong><b><em><i><h2><h3><h4>'));

$img = $p['image_url'] ?: null;
$revs = []; $rAvg = 0.0;
try {
    $rs = $pdo->prepare("SELECT author, rating, content, review_date FROM reviews WHERE product_id = :id AND published = 1 ORDER BY featured DESC, review_date DESC LIMIT 200");
    $rs->execute([':id' => $id]);
    $revs = $rs->fetchAll();
    if ($revs) $rAvg = array_sum(array_column($revs, 'rating')) / count($revs);
    $rst = reviews_stats()[$id] ?? null;
    if ($rst) $rAvg = $rst['avg'];
} catch (Throwable $e) { }
$rCount = (reviews_stats()[$id]['n'] ?? count($revs));
$err = (string) ($_GET['error'] ?? '');
$fac = product_facets((string) $p['title']);
$cleanTitle = display_title((string) $p['title']);
$shownTitle = $cleanTitle !== '' ? $cleanTitle : (string) $p['title'];

// SEO: canonical, imagen y datos estructurados de producto (precio y disponibilidad iguales a los de la ficha)
$_okVars = array_values(array_filter($variants, function ($v) use ($vstock) { return !isset($vstock[(int) $v['id']]) || $vstock[(int) $v['id']] > 0; }));
$_offerVar = $_okVars ? $_okVars[0] : ($variants[0] ?? null);
$_plainDesc = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(desc_clean((string) $p['description_html'])), ENT_QUOTES, 'UTF-8')));
$_metaDesc = 'Licencia ' . $shownTitle . ($_offerVar ? ' desde $' . number_format((float) $_offerVar['price'], 0, ',', '.') . ' CLP' : '') . '. Entrega digital por correo, pago con Mercado Pago, transferencia o Binance Pay.';
$_canon = SITE_URL . '/producto.php?id=' . (int) $p['id'];
seo_set(['canonical' => $_canon, 'type' => 'product', 'image' => $img ?: 'images/logo.jpg']);
if ($_offerVar) {
    $_isSold = !$_okVars || !empty(soldout_ids()[(int) $p['id']]);
    $_ld = ['@context' => 'https://schema.org', '@type' => 'Product', 'name' => $shownTitle, 'url' => $_canon,
        'description' => mb_substr($_plainDesc !== '' ? $_plainDesc : $_metaDesc, 0, 500),
        'brand' => ['@type' => 'Brand', 'name' => (function ($p) { $b = product_facets((string) $p['title'])['brand']; if ($b === 'Otros' || $b === '') { $v = trim((string) $p['vendor']); $b = (strlen($v) > 2 && strcasecmp($v, 'Alquimia Digital') !== 0) ? $v : SITE_NAME; } return $b; })($p)],
        'sku' => 'P' . (int) $p['id'],
        'offers' => ['@type' => 'Offer', 'url' => $_canon, 'priceCurrency' => 'CLP', 'price' => (string) (int) round((float) $_offerVar['price']),
            'itemCondition' => 'https://schema.org/NewCondition',
            'availability' => $_isSold ? 'https://schema.org/OutOfStock' : 'https://schema.org/InStock',
            'seller' => ['@type' => 'Organization', 'name' => SITE_NAME],
            'shippingDetails' => ['@type' => 'OfferShippingDetails', 'shippingRate' => ['@type' => 'MonetaryAmount', 'value' => '0', 'currency' => 'CLP'], 'shippingDestination' => ['@type' => 'DefinedRegion', 'addressCountry' => 'CL'], 'deliveryTime' => ['@type' => 'ShippingDeliveryTime', 'handlingTime' => ['@type' => 'QuantitativeValue', 'minValue' => 0, 'maxValue' => 1, 'unitCode' => 'DAY'], 'transitTime' => ['@type' => 'QuantitativeValue', 'minValue' => 0, 'maxValue' => 0, 'unitCode' => 'DAY']]]]];
    if ($img) $_ld['image'] = [seo_abs((string) $img)];
    if ($rCount > 0 && $rAvg > 0) $_ld['aggregateRating'] = ['@type' => 'AggregateRating', 'ratingValue' => number_format($rAvg, 1, '.', ''), 'reviewCount' => (int) $rCount];
    seo_ld_add($_ld);
    seo_ld_add(['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => [
        ['@type' => 'ListItem', 'position' => 1, 'name' => 'Inicio', 'item' => SITE_URL . '/'],
        ['@type' => 'ListItem', 'position' => 2, 'name' => 'Catálogo', 'item' => SITE_URL . '/catalogo.php'],
        ['@type' => 'ListItem', 'position' => 3, 'name' => $shownTitle, 'item' => $_canon]]]);
}
site_header($shownTitle, $_metaDesc);
?>
<div class="wrap page">
  <nav class="crumbs" aria-label="Ruta"><a href="catalogo.php">Catálogo</a> <span>/</span> <a href="catalogo.php?categoria%5B%5D=<?= h(urlencode($fac['category'])) ?>"><?= h($fac['category']) ?></a> <span>/</span> <b><?= h($cleanTitle) ?></b></nav>
  <div class="product-grid">
    <div class="pg-main">
    <div class="panel buybox">
      <h1 class="pt-title"><?= h($shownTitle) ?></h1>
      <?php if ($rCount): ?><p class="rating-line"><?= stars_html($rAvg) ?> <b><?= h(number_format($rAvg, 1, ',', '')) ?></b> · <a href="#opiniones"><?= (int) $rCount ?> opinión<?= $rCount === 1 ? '' : 'es' ?></a></p><?php endif; ?>
      <?php if (!empty($_GET['added'])): ?><p class="added-note">✓ Agregado al carrito. <a href="carrito.php">Ver carrito</a></p><?php endif; ?>
      <?php if (!$variants): ?>
        <p class="lead">Este producto no está disponible por ahora. Escríbenos por WhatsApp.</p>
      <?php else: ?>
      <form method="post" action="carrito.php"><input type="hidden" name="action" value="add"><input type="hidden" name="product_ref" value="<?= (int) $id ?>">
        <div class="field">
          <label>Elige tu opción</label>
          <div class="opt-grid<?= count($variants) > 8 ? ' many' : '' ?>" role="radiogroup">
            <?php foreach ($variants as $i => $v):
              $label = ($v['title'] === 'Default Title' || trim((string) $v['title']) === '') ? 'Licencia' : $v['title'];
              $off = ($v['compare_at_price'] && $v['compare_at_price'] > $v['price']) ? (int) round((1 - $v['price'] / $v['compare_at_price']) * 100) : 0; ?>
              <label class="opt">
                <input type="radio" name="variant_id" value="<?= (int) $v['id'] ?>" <?= $i === $firstOk ? 'checked' : '' ?> <?= (isset($vstock[(int) $v['id']]) && $vstock[(int) $v['id']] <= 0) ? 'disabled' : '' ?> required
                  data-acc="<?= variant_needs_account((string) $v['title']) ? '1' : '0' ?>"
                  data-price="<?= (int) round((float) $v['price']) ?>"
                  data-old="<?= $v['compare_at_price'] ? (int) round((float) $v['compare_at_price']) : 0 ?>">
                <span class="opt-name"><?= h($label) ?><?php if ($off > 0): ?> <em>-<?= $off ?>%</em><?php endif; ?></span>
                <span class="opt-price"><?= (isset($vstock[(int) $v['id']]) && $vstock[(int) $v['id']] <= 0) ? 'Agotado' : money($v['price']) ?></span>
              </label>
            <?php endforeach; ?>
          </div>
        </div>

        <div class="field" id="acc-box" hidden>
          <label for="acc-email">Correo donde quieres recibir la invitación</label>
          <input id="acc-email" type="email" name="account_email" maxlength="120" inputmode="email" autocomplete="email" placeholder="tucorreo@gmail.com" style="font-size:16px;">
          <p style="font-size:.82rem;color:var(--ash);margin:6px 0 0;">Escribe el correo de tu cuenta de Google: ahí te enviaremos la invitación para unirte a la suscripción. No es necesario que sea el mismo correo que usarás en la compra. Revísalo bien antes de comprar.</p>
        </div>
        <div class="buy-row">
          <div class="buy-price"><span class="price-big" id="price"></span><span class="price-old" id="old"></span></div>
          <label class="buy-qty" for="qty">Cantidad <input id="qty" type="number" name="quantity" value="1" min="1" max="10"></label>
        </div>
        <?php if (is_soldout((int) $id) || $firstOk === null): ?>
        <button class="btn-block" type="button" disabled style="opacity:.55;cursor:not-allowed;">Agotado por ahora</button>
        <p style="font-size:.85rem;color:var(--ash);margin:10px 0 0;text-align:center;">Este producto está agotado temporalmente. <a href="catalogo.php">Ver otros productos</a></p>
        <?php else: ?>
        <div class="buy-btns">
          <button class="btn-block" type="submit">Comprar ahora · <span id="total"></span></button>
          <button class="btn-alt" type="submit" name="stay" value="1" title="Agregar al carrito">🛒 Al carrito</button>
        </div>
        <?php endif; ?>
        <p class="buy-note">Tus datos y el medio de pago los eliges en el carrito. Recibirás tu clave por correo.</p>
      </form>
      <script>
        (function () {
          var qty = document.getElementById('qty');
          var price = document.getElementById('price'), old = document.getElementById('old'), total = document.getElementById('total');
          function fmt(n) { return '$' + Math.round(n).toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.'); }
          function upd() {
            var o = document.querySelector('input[name=variant_id]:checked'), p = +o.dataset.price, od = +o.dataset.old;
            var q = Math.max(1, Math.min(10, +qty.value || 1));
            price.textContent = fmt(p);
            old.textContent = od > p ? fmt(od) : '';
            total.textContent = fmt(p * q);
            var need = o.dataset.acc === '1', box = document.getElementById('acc-box'), ai = document.getElementById('acc-email');
            if (box) { box.hidden = !need; ai.required = need; }
          }
          document.querySelectorAll('input[name=variant_id]').forEach(function (r) { r.addEventListener('change', upd); }); qty.addEventListener('input', upd); upd();
        })();
      </script>
      <?php endif; ?>
    </div>
      <?php
        $ptW = trim((string) ($p['trust_warranty'] ?? '')) ?: setting('pt_warranty');
        $ptD = trim((string) ($p['trust_delivery'] ?? '')) ?: setting('pt_delivery');
        $ptP = trim((string) ($p['trust_payment'] ?? '')) ?: setting('pt_payment');
        $waMsg = 'https://api.whatsapp.com/send?phone=' . urlencode((string) SUPPORT_WHATSAPP) . '&text=' . rawurlencode('Hola, tengo una consulta sobre: ' . $cleanTitle);
      ?>
      <div class="trust-card">
        <div class="tc-btns"><a class="tc-b1" href="#proceso">✓ Cómo funciona</a><a class="tc-b2" href="<?= h($waMsg) ?>" target="_blank" rel="noopener">💬 Consultar por WhatsApp</a></div>
        <a class="tc-guide" href="#proceso"><span><b>La compra paso a paso</b> · desde el pedido hasta tu clave</span><span>→</span></a>
        <div class="tc-list">
          <details><summary><span>🛡️ Garantía de funcionamiento</span><i></i></summary><p><?= h($ptW) ?> <a href="legal.php?p=reembolso">Ver Política de reembolso</a></p></details>
          <details><summary><span>⚡ Cómo y cuándo se entrega</span><i></i></summary><p><?= h($ptD) ?> <a href="legal.php?p=envios">Ver Política de envío</a></p></details>
          <details><summary><span>🧾 Pago y envío automatizado</span><i></i></summary><p><?= h($ptP) ?></p></details>
        </div>
        <div class="tc-icons"><span>🛡️<br>Garantía</span><span>✉️<br>Entrega digital vía correo electrónico</span><span>💬<br>Soporte por correo</span><span>🔒<br>Pago seguro</span></div>
      </div>
      <?php if (trim($descHtml) !== ''): ?><div class="desc" id="descripcion"><?= $descHtml ?><p style="font-size:.85rem;">Condiciones de cambios, garantías y devoluciones: <a href="legal.php?p=reembolso">Política de reembolso</a>.</p></div><?php endif; ?>
    </div>

    <aside class="pg-side">
      <div class="product-img">
        <?php if ($img): ?><img src="<?= h($img) ?>" width="840" height="840" fetchpriority="high" alt="<?= h($shownTitle) ?>"><?php else: ?><span style="color:var(--ash)">Sin imagen</span><?php endif; ?>
      </div>
      <?php $qf = []; foreach (preg_split('/\R/', (string) ($p['quick_facts'] ?? '')) as $ln) { if (strpos($ln, ':') !== false) { [$a1, $b1] = array_map('trim', explode(':', $ln, 2)); if ($a1 !== '' && $b1 !== '') $qf[] = [$a1, $b1]; } } ?>
      <ul class="quick-facts">
        <?php if ($qf): foreach ($qf as $row): ?><li><span><?= h($row[0]) ?></span><b><?= h($row[1]) ?></b></li><?php endforeach; else: ?>
        <li><span>Marca</span><b><?= h($fac['brand']) ?></b></li>
        <?php if ($fac['platforms']): ?><li><span>Compatible</span><b><?= h(implode(', ', $fac['platforms'])) ?></b></li><?php endif; ?>
        <?php if ($fac['duration'] !== ''): ?><li><span>Vigencia</span><b><?= h($fac['duration']) ?></b></li><?php endif; ?>
        <li><span>Entrega</span><b>Por correo</b></li>
        <li><span>Pago</span><b>Mercado Pago</b></li>
        <?php endif; ?>
      </ul>
    </aside>
  </div>


  <nav class="sec-nav" aria-label="Secciones"><a href="#descripcion">Descripción</a><a href="#proceso">Cómo funciona</a><a href="#preguntas">Preguntas frecuentes</a><?php if ($revs): ?><a href="#opiniones">Opiniones</a><?php endif; ?></nav>

  <section id="proceso" class="pg-sec">
    <h2>Cómo funciona</h2>
    <div class="steps3">
      <div><b>1</b><h3>Haz tu pedido</h3><p>Elige tu opción, completa tus datos y escoge el medio de pago: Mercado Pago, transferencia o Binance Pay.</p></div>
      <div><b>2</b><h3>Paga y confirma</h3><p>Con Mercado Pago el pago se confirma solo. Si pagas por transferencia o Binance Pay, sube tu comprobante y lo verificamos.</p></div>
      <div><b>3</b><h3>Recibe tu producto</h3><p>Te enviamos el acceso por correo. En «Consultar mi pedido» revelas tu clave y sigues la guía de instalación. Entrega máxima: 24 horas hábiles.</p></div>
    </div>
  </section>

  <section id="preguntas" class="pg-sec">
    <h2>Preguntas frecuentes</h2>
    <div class="faq">
      <details><summary>¿Cómo recibo mi licencia?</summary><p>Por correo electrónico, al correo que indiques en la compra. Además puedes verla en «Consultar mi pedido» con tu número de pedido y correo. La clave aparece oculta hasta que confirmas que verificaste la compatibilidad.</p></details>
      <details><summary>¿De dónde provienen las licencias?</summary><p>Son licencias de software de terceros que se activan y validan en los servidores del fabricante. Alquimia Digital es un revendedor independiente: no somos el fabricante ni su distribuidor oficial. Más información en los <a href="legal.php?p=terminos">Términos del servicio</a>.</p></details>
      <details><summary>¿Qué pasa si la licencia no funciona?</summary><p>Escríbenos con tu número de pedido y una captura del error. Según el caso, hacemos reposición o devolución, de acuerdo con nuestra <a href="legal.php?p=reembolso">Política de reembolso</a>.</p></details>
      <details><summary>¿Puedo devolver mi compra?</summary><p>Antes de que se te entregue o revele la clave puedes desistirte dentro de 10 días corridos. Una vez revelada no procede el retracto, sin perjuicio de las garantías que se detallan en la <a href="legal.php?p=reembolso">Política de reembolso</a>.</p></details>
      <details><summary>¿Qué medios de pago aceptan?</summary><p>Mercado Pago, transferencia bancaria y Binance Pay (USDT). Los cupones de descuento no se pueden usar con pagos en USDT.</p></details>
      <details><summary>¿Emiten boleta o factura?</summary><p>Emitimos boleta electrónica a personas naturales. Para empresas emitimos factura; la cotización se solicita por correo a <a href="mailto:<?= h(NOTIFY_EMAIL) ?>"><?= h(NOTIFY_EMAIL) ?></a>.</p></details>
    </div>
  </section>

  <?php
    $rel = [];
    try {
        $rq = $pdo->prepare("SELECT p.id, p.title, p.image_url, MIN(pv.price) AS mp FROM products p JOIN product_variants pv ON pv.product_id = p.id WHERE p.status = 'activo' AND p.id <> :id GROUP BY p.id, p.title, p.image_url ORDER BY p.title ASC");
        $rq->execute([':id' => $id]);
        $sameBrand = []; $sameCat = [];
        foreach ($rq->fetchAll() as $r) {
            $f2 = product_facets((string) $r['title']);
            if ($f2['brand'] === $fac['brand']) $sameBrand[] = $r; elseif ($f2['category'] === $fac['category']) $sameCat[] = $r;
        }
        $rel = array_slice(array_merge($sameBrand, $sameCat), 0, 4);
    } catch (Throwable $e) { $rel = []; }
  ?>
  <?php if ($rel): ?>
  <section class="pg-sec">
    <h2>Productos relacionados</h2>
    <div class="rel-grid">
      <?php foreach ($rel as $r): ?>
      <a class="rel-card" href="producto.php?id=<?= (int) $r['id'] ?>">
        <?php if ($r['image_url']): ?><img src="<?= h($r['image_url']) ?>" alt="<?= h(display_title((string) $r['title'])) ?>" loading="lazy" width="200" height="200"><?php endif; ?>
        <span><?= h(display_title((string) $r['title'])) ?></span><b>Desde <?= h(money($r['mp'])) ?></b>
      </a>
      <?php endforeach; ?>
    </div>
  </section>
  <?php endif; ?>

  <?php if ($revs): ?>
  <section id="opiniones" class="reviews-block">
    <h2>Opiniones de clientes</h2>
    <p class="rating-line"><?= stars_html($rAvg) ?> <b><?= h(number_format($rAvg, 1, ',', '')) ?></b> de 5 · <?= (int) $rCount ?> opinión<?= $rCount === 1 ? '' : 'es' ?></p>
    <div class="reviews-wrap"><button type="button" class="rv-arrow prev" aria-label="Anterior">‹</button><button type="button" class="rv-arrow next" aria-label="Siguiente">›</button><div class="reviews-grid">
      <?php foreach ($revs as $r): if (trim($r['content']) === '') continue; ?>
      <div class="review-card">
        <div class="rv-top"><?= stars_html((float) $r['rating']) ?><?= verified_badge() ?></div>
        <?php if (trim($r['content']) !== ''): ?><p><?= h($r['content']) ?></p><?php endif; ?>
        <span class="rv-by"><?= h($r['author']) ?> · <?= h(date('d/m/Y', strtotime($r['review_date']))) ?></span>
      </div>
      <?php endforeach; ?>
    </div></div>
    <p style="text-align:center;margin:6px 0 0;"><a href="resenas.php?p=<?= (int) $id ?>" style="color:var(--gold);font-weight:600;text-decoration:none;">Ver todas las opiniones de este producto →</a></p>
  </section>
  <?php reviews_scroll_js(); ?>
  <?php endif; ?>
</div>
<?php site_footer();
