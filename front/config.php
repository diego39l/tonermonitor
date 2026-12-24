<?php
/**
 * Toner Monitor - configuração. Autor: Diego Barros
 */

if (!defined('GLPI_ROOT')) {
    include('../../../inc/includes.php');
}
include_once(__DIR__ . '/../inc.php');

Session::checkRight('config', UPDATE);

$preview = null;

// ---------- Zabbix ----------
if (isset($_POST['save']) || isset($_POST['test'])) {
    $values = [
        'zabbix_url' => trim((string) ($_POST['zabbix_url'] ?? '')),
        'tag_value'  => trim((string) ($_POST['tag_value'] ?? 'toner')) ?: 'toner',
        'verify_ssl' => !empty($_POST['verify_ssl']) ? '1' : '0',
        'threshold'  => (string) max(1, min(99, (int) ($_POST['threshold'] ?? 15))),
        'manual_map' => trim((string) ($_POST['manual_map'] ?? '')),
    ];
    if (!preg_match('#^https?://#i', $values['zabbix_url'])) {
        Session::addMessageAfterRedirect('URL do Zabbix inválida.', false, ERROR);
    } else {
        $token = trim((string) ($_POST['zabbix_token'] ?? ''));
        if ($token !== '') {
            $values['zabbix_token'] = (new GLPIKey())->encrypt($token);
        }
        Config::setConfigurationValues('plugin:tonermonitor', $values);
        unset($_SESSION['plugin_tonermonitor_cache']);

        if (isset($_POST['test'])) {
            $r = plugin_tonermonitor_fetch_problems();
            if ($r['ok']) {
                Session::addMessageAfterRedirect('Conexão OK. Toner Monitor abertos agora: ' . count($r['problems']) . '.', false, INFO);
            } else {
                Session::addMessageAfterRedirect(htmlspecialchars($r['error']), false, ERROR);
            }
        } else {
            Session::addMessageAfterRedirect('Configuração salva.', false, INFO);
        }
    }
    Html::back();
}

if (isset($_POST['sync'])) {
    $r = plugin_tonermonitor_sync_levels();
    if ($r['ok']) {
        $msg = 'Níveis sincronizados: ' . $r['printers'] . ' impressora(s), ' . $r['updated'] . ' suprimento(s).';
        $c = plugin_tonermonitor_fetch_counters();
        if ($c['ok']) {
            $msg .= ' Contadores gravados: ' . plugin_tonermonitor_store_counters($c['rows']) . '.';
        }
        if (!empty($r['unmatched'])) {
            $msg .= ' Sem correspondência pelo número de série: ' . implode(', ', $r['unmatched']) . '.';
        }
        Session::addMessageAfterRedirect(htmlspecialchars($msg), false, INFO);
    } else {
        Session::addMessageAfterRedirect(htmlspecialchars($r['error']), false, ERROR);
    }
    Html::back();
}

// ---------- Relatório de contadores ----------
if (isset($_POST['report_save']) || isset($_POST['report_send']) || isset($_POST['report_preview'])) {
    $defs = plugin_tonermonitor_counter_defs();
    $sel = array_values(array_intersect(array_keys($defs), (array) ($_POST['report_counters'] ?? [])));
    Config::setConfigurationValues('plugin:tonermonitor', [
        'company_name'    => trim((string) ($_POST['company_name'] ?? '')),
        'supplier_name'   => trim((string) ($_POST['supplier_name'] ?? '')),
        'supplier_emails' => implode(', ', plugin_tonermonitor_parse_emails((string) ($_POST['supplier_emails'] ?? ''))),
        'supplier_cc'     => implode(', ', plugin_tonermonitor_parse_emails((string) ($_POST['supplier_cc'] ?? ''))),
        'report_day'      => (string) max(1, min(28, (int) ($_POST['report_day'] ?? 25))),
        'report_counters' => implode(',', $sel ?: ['total', 'pb', 'cor']),
    ]);

    if (isset($_POST['report_send'])) {
        $r = plugin_tonermonitor_send_report();
        if ($r['ok']) {
            Session::addMessageAfterRedirect(htmlspecialchars('Relatório enviado (' . $r['rows'] . ' impressora(s)) para: ' . implode(', ', $r['sent_to'])), false, INFO);
        } else {
            Session::addMessageAfterRedirect(htmlspecialchars($r['error']), false, ERROR);
        }
        Html::back();
    } elseif (isset($_POST['report_save'])) {
        Session::addMessageAfterRedirect('Relatório de contadores salvo.', false, INFO);
        Html::back();
    } else {
        $data = plugin_tonermonitor_fetch_counters();
        $preview = $data['ok']
            ? plugin_tonermonitor_build_report($data['rows'], plugin_tonermonitor_report_config())
            : ['error' => $data['error']];
    }
}

$cfg = plugin_tonermonitor_get_config();
$rcfg = plugin_tonermonitor_report_config();
$hasToken = $cfg['zabbix_token'] !== '';
$h = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$action = $h($_SERVER['REQUEST_URI'] ?? '');

Html::header('Toner Monitor', '', 'config', 'plugin');

echo '<div class="container-fluid">';

// Card 1 - Zabbix
echo '<div class="card mb-3"><div class="card-header"><h3 class="card-title"><i class="ti ti-printer me-2"></i>Toner Monitor for Zabbix</h3></div><div class="card-body">';
echo '<div class="alert alert-info">Os níveis, contadores e alertas são coletados pelo Zabbix. O plugin lê esses dados pela API do Zabbix e não consulta as impressoras diretamente.</div>';
echo '<form method="post" action="' . $action . '">';
echo '<div class="row"><div class="col-md-6 mb-3"><label class="form-label">URL do Zabbix (interna)</label>';
echo '<input class="form-control" type="url" name="zabbix_url" required value="' . $h($cfg['zabbix_url']) . '" placeholder="https://zabbix.exemplo.com/zabbix"></div>';
echo '<div class="col-md-6 mb-3"><label class="form-label">Token de API do Zabbix (somente leitura)</label>';
echo '<input class="form-control" type="password" name="zabbix_token" autocomplete="off" value="" placeholder="' . ($hasToken ? 'Token salvo (criptografado). Deixe vazio para manter.' : 'Cole o token gerado no Zabbix') . '"></div></div>';
echo '<div class="row"><div class="col-md-4 mb-3"><label class="form-label">Valor da tag scope</label>';
echo '<input class="form-control" type="text" name="tag_value" value="' . $h($cfg['tag_value']) . '"></div>';
echo '<div class="col-md-4 mb-3"><label class="form-label">Limite de toner baixo no dashboard (%)</label>';
echo '<input class="form-control" type="number" min="1" max="99" name="threshold" value="' . (int) $cfg['threshold'] . '"></div>';
echo '<div class="col-md-4 mb-3 d-flex align-items-end"><div class="form-check"><input class="form-check-input" type="checkbox" id="tm_verify" name="verify_ssl" value="1"' . ($cfg['verify_ssl'] ? ' checked' : '') . '>';
echo '<label class="form-check-label" for="tm_verify">Validar certificado SSL (URL https)</label></div></div></div>';
$mm = Config::getConfigurationValues('plugin:tonermonitor', ['manual_map']);
echo '<div class="mb-3"><label class="form-label">Vínculo manual: nº de série lido pelo Zabbix = ID da impressora no GLPI (um por linha)</label>';
echo '<textarea class="form-control font-monospace" name="manual_map" rows="3" placeholder="NUMERODESERIE=32">' . $h($mm['manual_map'] ?? '') . '</textarea>';
echo '<div class="form-text">Use quando o número de série no cadastro do GLPI estiver vazio ou diferente do que a impressora informa.</div></div>';
echo '<button class="btn btn-primary me-2" type="submit" name="save" value="1">Salvar</button>';
echo '<button class="btn btn-outline-secondary me-2" type="submit" name="test" value="1">Salvar e testar conexão</button>';
echo '<button class="btn btn-outline-success" type="submit" name="sync" value="1">Sincronizar níveis e contadores agora</button>';
echo '<p class="text-muted mt-3 mb-0">Níveis e contadores são copiados do Zabbix para as impressoras a cada 5 minutos (Configurar &gt; Ações automáticas &gt; syncLevels). Última sincronização: '
    . ($cfg['last_sync'] !== '' ? $h(Html::convDateTime($cfg['last_sync'])) : 'ainda não executada') . '.</p>';
Html::closeForm();
echo '</div></div>';

// Card 2 - Relatório de contadores
echo '<div class="card mb-3"><div class="card-header"><h3 class="card-title"><i class="ti ti-file-spreadsheet me-2"></i>Relatório mensal de contadores para o fornecedor</h3></div><div class="card-body">';
echo '<form method="post" action="' . $action . '">';
echo '<div class="row"><div class="col-md-4 mb-3"><label class="form-label">Nome do fornecedor</label>';
echo '<input class="form-control" type="text" name="supplier_name" value="' . $h($rcfg['supplier_name']) . '" placeholder="Ex.: Locadora de impressoras"></div>';
echo '<div class="col-md-5 mb-3"><label class="form-label">E-mail(s) do fornecedor</label>';
echo '<input class="form-control" type="text" name="supplier_emails" value="' . $h($rcfg['emails']) . '" placeholder="contadores@fornecedor.com.br, outro@fornecedor.com.br"></div>';
echo '<div class="col-md-3 mb-3"><label class="form-label">Dia do envio (todo mês)</label>';
echo '<input class="form-control" type="number" min="1" max="28" name="report_day" value="' . (int) $rcfg['day'] . '"></div></div>';
echo '<div class="mb-3"><label class="form-label">Nome da sua empresa no relatório</label>';
echo '<input class="form-control" type="text" name="company_name" value="' . $h($rcfg['company_raw']) . '" placeholder="Vazio usa o nome da entidade raiz: ' . $h($rcfg['company_name']) . '"></div>';
echo '<div class="mb-3"><label class="form-label">Cópia para (opcional)</label>';
echo '<input class="form-control" type="text" name="supplier_cc" value="' . $h($rcfg['cc']) . '" placeholder="ti@exemplo.com.br"></div>';
echo '<div class="mb-3"><label class="form-label d-block">Contadores no relatório</label>';
foreach (plugin_tonermonitor_counter_defs() as $k => $d) {
    $id = 'tm_c_' . $k;
    echo '<div class="form-check form-check-inline"><input class="form-check-input" type="checkbox" id="' . $id . '" name="report_counters[]" value="' . $h($k) . '"'
        . (in_array($k, $rcfg['counters'], true) ? ' checked' : '') . '><label class="form-check-label" for="' . $id . '">' . $h($d[1]) . '</label></div>';
}
echo '</div>';
echo '<button class="btn btn-primary me-2" type="submit" name="report_save" value="1">Salvar</button>';
echo '<button class="btn btn-outline-secondary me-2" type="submit" name="report_preview" value="1">Salvar e pré-visualizar</button>';
echo '<button class="btn btn-outline-danger" type="submit" name="report_send" value="1" onclick="return confirm(\'Enviar agora o relatório de contadores para o fornecedor?\');">Enviar agora</button>';
echo '<p class="text-muted mt-3 mb-0">O envio automático usa o e-mail configurado em Configurar &gt; Notificações e acontece uma vez por mês, a partir do dia escolhido (Ações automáticas &gt; sendCounters). Último envio: '
    . ($rcfg['last_sent'] !== '' ? $h($rcfg['last_sent']) : 'nenhum') . '.</p>';
Html::closeForm();

if ($preview !== null) {
    echo '<hr>';
    if (isset($preview['error'])) {
        echo '<div class="alert alert-danger">' . $h($preview['error']) . '</div>';
    } else {
        echo '<p><strong>Assunto:</strong> ' . $h($preview['subject']) . '</p>';
        echo '<div class="border rounded p-3 bg-white">' . $preview['html'] . '</div>';
    }
}
echo '</div></div>';

echo '</div>';

Html::footer();
