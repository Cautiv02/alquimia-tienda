<?php
/** cron-renovaciones.php?k=CLAVE — tarea programada diaria: avisa por correo de las licencias que están por vencer (si está activado en Renovaciones). */
require_once __DIR__ . '/renewals-lib.php';
header('Content-Type: text/plain; charset=utf-8');
if (!hash_equals(renew_cron_key(), (string) ($_GET['k'] ?? ''))) { http_response_code(403); echo 'no'; exit; }
echo 'ok ' . renew_auto_run(get_pdo());
