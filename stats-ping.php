<?php
/**
 * stats-ping.php — aviso mínimo que envía el navegador (con JavaScript) una vez por pestaña.
 * Sirve para distinguir visitas reales de robots simples, que no ejecutan JavaScript.
 */
require_once __DIR__ . '/delivery-engine.php';
require_once __DIR__ . '/stats-lib.php';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') track_event('ping');
http_response_code(204);
