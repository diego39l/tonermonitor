<?php
/**
 * Toner Monitor - devolve os alertas abertos para o pop-up. Autor: Diego Barros
 */

if (!defined('GLPI_ROOT')) {
    include('../../../inc/includes.php');
}
include_once(__DIR__ . '/../inc.php');

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

Session::checkLoginUser();
if (Session::getCurrentInterface() !== 'central') {
    http_response_code(403);
    echo json_encode(['ok' => false]);
    return;
}

// Cache de 60s por sessão para não consultar o Zabbix a cada página
$now = time();
$cache = $_SESSION['plugin_tonermonitor_cache'] ?? null;
if (!is_array($cache) || ($now - ($cache['at'] ?? 0)) > 60) {
    $result = plugin_tonermonitor_fetch_problems();
    $cache  = ['at' => $now, 'result' => $result];
    $_SESSION['plugin_tonermonitor_cache'] = $cache;
}

$result = $cache['result'];
// Não expõe detalhes de erro para quem não administra o GLPI
if (!$result['ok'] && !Session::haveRight('config', UPDATE)) {
    $result = ['ok' => false, 'problems' => []];
}
// Chave da sessão (hash) para o pop-up aparecer uma vez por login
$result['session_key'] = substr(hash('sha256', session_id()), 0, 16);

echo json_encode($result);
