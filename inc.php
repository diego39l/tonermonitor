<?php
/**
 * Funções compartilhadas do plugin Toner Monitor. Autor: Diego Barros
 */

function plugin_tonermonitor_get_config(): array
{
    $cfg = Config::getConfigurationValues('plugin:tonermonitor');
    $token = '';
    if (!empty($cfg['zabbix_token'])) {
        $token = (string) (new GLPIKey())->decrypt($cfg['zabbix_token']);
    }
    return [
        'zabbix_url'   => rtrim($cfg['zabbix_url'] ?? '', '/'),
        'threshold'    => max(1, min(99, (int) ($cfg['threshold'] ?? 15))),
        'last_sync'    => (string) ($cfg['last_sync'] ?? ''),
        'zabbix_token' => $token,
        'tag_value'    => $cfg['tag_value'] ?? 'toner',
        'verify_ssl'   => ($cfg['verify_ssl'] ?? '1') === '1',
    ];
}

/**
 * Consulta os problemas abertos de toner no Zabbix (somente leitura, via problem.get).
 * @return array{ok:bool, error?:string, problems?:array}
 */
function plugin_tonermonitor_fetch_problems(?array $cfg = null): array
{
    $cfg ??= plugin_tonermonitor_get_config();
    if ($cfg['zabbix_url'] === '' || $cfg['zabbix_token'] === '') {
        return ['ok' => false, 'error' => 'Plugin não configurado (URL ou token do Zabbix vazio).'];
    }
    if (!preg_match('#^https?://#i', $cfg['zabbix_url'])) {
        return ['ok' => false, 'error' => 'URL do Zabbix inválida.'];
    }

    $params = [
        'output'    => ['eventid', 'name', 'severity', 'clock'],
        'tags'      => [['tag' => 'scope', 'value' => $cfg['tag_value'], 'operator' => 1]],
        'evaltype'  => 0,
        'recent'    => false,
        'sortfield' => ['eventid'],
        'sortorder' => 'DESC',
        'limit'     => 50,
    ];

    // 1ª tentativa: token no cabeçalho Authorization (padrão do Zabbix 7).
    // 2ª tentativa: token no campo "auth" do JSON, para servidores web que
    // descartam o cabeçalho Authorization antes de chegar ao PHP.
    $r = plugin_tonermonitor_api($cfg, 'problem.get', $params);
    if (!$r['ok']) {
        return $r;
    }
    $json = $r['data'];

    $problems = [];
    foreach ($json['result'] ?? [] as $p) {
        $problems[] = [
            'name'     => (string) $p['name'],
            'severity' => (int) $p['severity'],
            'since'    => date('d/m/Y H:i', (int) $p['clock']),
        ];
    }
    return ['ok' => true, 'problems' => $problems];
}

/**
 * Chamada JSON-RPC ao Zabbix.
 * @return array{ok:bool, error?:string, data?:array}
 */
function plugin_tonermonitor_call(array $cfg, array $params, bool $useHeader, string $method = 'problem.get'): array
{
    $payload = ['jsonrpc' => '2.0', 'method' => $method, 'params' => $params, 'id' => 1];
    $headers = ['Content-Type: application/json-rpc'];
    if ($useHeader) {
        $headers[] = 'Authorization: Bearer ' . $cfg['zabbix_token'];
    } else {
        $payload['auth'] = $cfg['zabbix_token'];
    }

    $ch = curl_init($cfg['zabbix_url'] . '/api_jsonrpc.php');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($payload),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT        => 6,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_SSL_VERIFYPEER => $cfg['verify_ssl'],
        CURLOPT_SSL_VERIFYHOST => $cfg['verify_ssl'] ? 2 : 0,
        CURLOPT_HTTPHEADER     => $headers,
    ]);
    $resp = curl_exec($ch);
    $err  = curl_error($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($resp === false) {
        return ['ok' => false, 'error' => 'Sem conexão com o Zabbix: ' . $err];
    }
    $json = json_decode($resp, true);
    if ($code !== 200 || !is_array($json)) {
        return ['ok' => false, 'error' => 'Resposta inválida do Zabbix (HTTP ' . $code . ').'];
    }
    return ['ok' => true, 'data' => $json];
}

/**
 * Chamada à API do Zabbix com fallback de autenticação.
 * @return array{ok:bool, error?:string, data?:array}
 */
function plugin_tonermonitor_api(array $cfg, string $method, array $params): array
{
    if ($cfg['zabbix_url'] === '' || $cfg['zabbix_token'] === '') {
        return ['ok' => false, 'error' => 'Plugin não configurado (URL ou token do Zabbix vazio).'];
    }
    $r = plugin_tonermonitor_call($cfg, $params, true, $method);
    if (!$r['ok']) {
        return $r;
    }
    $json = $r['data'];
    if (isset($json['error']) && stripos((string) ($json['error']['data'] ?? ''), 'Not authorized') !== false) {
        $r = plugin_tonermonitor_call($cfg, $params, false, $method);
        if (!$r['ok']) {
            return $r;
        }
        $json = $r['data'];
    }
    if (isset($json['error'])) {
        return ['ok' => false, 'error' => 'Zabbix: ' . ($json['error']['data'] ?? $json['error']['message'] ?? 'erro')];
    }
    return ['ok' => true, 'data' => $json];
}

/**
 * Lê no Zabbix o número de série e o % de cada suprimento das impressoras.
 * @return array{ok:bool, error?:string, printers?:array<string, array{host:string, supplies:array<string,int>}>}
 */
function plugin_tonermonitor_fetch_levels(?array $cfg = null): array
{
    $cfg ??= plugin_tonermonitor_get_config();
    $r = plugin_tonermonitor_api($cfg, 'item.get', [
        'output'                 => ['hostid', 'key_', 'name', 'lastvalue', 'lastclock'],
        'search'                 => ['key_' => ['printer.serial', 'printer.supply.pct']],
        'searchByAny'            => true,
        'startSearch'            => true,
        'selectHosts'            => ['name'],
        'monitored'              => true,
    ]);
    if (!$r['ok']) {
        return $r;
    }

    $byHost = [];
    foreach ($r['data']['result'] ?? [] as $it) {
        $hid = $it['hostid'];
        $byHost[$hid] ??= ['host' => $it['hosts'][0]['name'] ?? $hid, 'serial' => '', 'supplies' => []];
        if ($it['key_'] === 'printer.serial') {
            $byHost[$hid]['serial'] = trim((string) $it['lastvalue']);
        } elseif ((int) $it['lastclock'] > 0 && is_numeric($it['lastvalue'])) {
            $desc = preg_replace('/:\s*restante$/u', '', (string) $it['name']);
            $byHost[$hid]['supplies'][$desc] = (int) round((float) $it['lastvalue']);
        }
    }

    $printers = [];
    foreach ($byHost as $h) {
        if ($h['serial'] !== '') {
            $printers[mb_strtoupper($h['serial'])] = ['host' => $h['host'], 'supplies' => $h['supplies']];
        }
    }
    return ['ok' => true, 'printers' => $printers];
}

/**
 * Converte a descrição do suprimento (Zabbix) na propriedade de cartucho do GLPI.
 */
function plugin_tonermonitor_property(string $desc): ?string
{
    $d = mb_strtolower($desc);
    $color = null;
    foreach (['black' => '/pret|black|negro|\bk\b/u', 'cyan' => '/cian|cyan/u', 'magenta' => '/magenta/u', 'yellow' => '/amarel|yellow/u'] as $c => $re) {
        if (preg_match($re, $d)) {
            $color = $c;
            break;
        }
    }
    if (preg_match('/usad|res[ií]duo|waste|lixeira|recolh/u', $d)) {
        return 'wastetoner';
    }
    if (preg_match('/cilindro|drum|fotocondutor|opc/u', $d)) {
        return 'drum' . ($color ?? 'black');
    }
    if (preg_match('/tinta|ink|cartucho de tinta/u', $d)) {
        return $color ? 'cartridge' . $color : null;
    }
    if (preg_match('/toner/u', $d) || $color !== null) {
        return $color ? 'toner' . $color : null;
    }
    return null;
}


/** Vínculos manuais "SERIE=ID" (um por linha) para impressoras cujo nº de série no GLPI difere do lido por SNMP. */
function plugin_tonermonitor_manual_map(): array
{
    $cfg = Config::getConfigurationValues('plugin:tonermonitor', ['manual_map']);
    $map = [];
    foreach (preg_split('/\r?\n/', (string) ($cfg['manual_map'] ?? '')) as $line) {
        if (preg_match('/^\s*([^=\s]+)\s*=\s*(\d+)\s*$/', $line, $m)) {
            $map[mb_strtoupper($m[1])] = (int) $m[2];
        }
    }
    return $map;
}

/** Localiza a impressora do GLPI pelo número de série lido no Zabbix. */
function plugin_tonermonitor_find_printer(string $serial): ?array
{
    global $DB;

    $serial = mb_strtoupper(trim($serial));
    if ($serial === '') {
        return null;
    }
    $select = [
        'SELECT'    => ['glpi_printers.id', 'glpi_printers.name', 'glpi_printers.serial', 'glpi_locations.completename AS location'],
        'FROM'      => 'glpi_printers',
        'LEFT JOIN' => ['glpi_locations' => ['ON' => ['glpi_locations' => 'id', 'glpi_printers' => 'locations_id']]],
        'WHERE'     => ['glpi_printers.is_deleted' => 0, 'glpi_printers.is_template' => 0],
    ];

    $map = plugin_tonermonitor_manual_map();
    if (isset($map[$serial])) {
        $q = $select;
        $q['WHERE']['glpi_printers.id'] = $map[$serial];
        $row = $DB->request($q + ['LIMIT' => 1])->current();
        if ($row) {
            return $row;
        }
    }

    $q = $select;
    $q['WHERE']['glpi_printers.serial'] = $serial;
    $row = $DB->request($q + ['LIMIT' => 1])->current();
    if ($row) {
        return $row;
    }

    // Sem diferenciar maiúsculas/espaços e aceitando série gravada em hexadecimal pelo inventário
    foreach ($DB->request($select) as $cand) {
        $s = mb_strtoupper(trim((string) $cand['serial']));
        if ($s === '') {
            continue;
        }
        if ($s === $serial) {
            return $cand;
        }
        if (preg_match('/^([0-9A-F]{2})+$/', $s)) {
            $dec = mb_strtoupper(trim((string) @hex2bin($s), "\0 \t\n\r"));
            if ($dec !== '' && $dec === $serial) {
                return $cand;
            }
        }
    }
    return null;
}

/**
 * Copia os níveis do Zabbix para os cartuchos das impressoras no GLPI (casando pelo número de série).
 * @return array{ok:bool, error?:string, updated?:int, printers?:int, unmatched?:array}
 */
function plugin_tonermonitor_sync_levels(): array
{
    global $DB;

    $cfg = plugin_tonermonitor_get_config();
    $r = plugin_tonermonitor_fetch_levels($cfg);
    if (!$r['ok']) {
        return $r;
    }

    $updated = 0;
    $matched = 0;
    $unmatched = [];
    $now = date('Y-m-d H:i:s');

    foreach ($r['printers'] as $serial => $p) {
        $row = plugin_tonermonitor_find_printer($serial);
        if (!$row) {
            $unmatched[] = $p['host'] . ' (' . $serial . ')';
            continue;
        }
        $matched++;
        $pid = (int) $row['id'];

        $existing = [];
        foreach ($DB->request(['SELECT' => ['id', 'property'], 'FROM' => 'glpi_printers_cartridgeinfos', 'WHERE' => ['printers_id' => $pid]]) as $ci) {
            $existing[mb_strtolower($ci['property'])] = ['id' => (int) $ci['id'], 'property' => $ci['property']];
        }

        foreach ($p['supplies'] as $desc => $pct) {
            if ($pct < 0) {
                continue; // -2 desconhecido / -3 sem medição: mantém o que o GLPI já tem
            }
            $prop = plugin_tonermonitor_property($desc);
            if ($prop === null) {
                continue;
            }
            $value = (string) max(0, min(100, $pct));
            if (isset($existing[$prop])) {
                $DB->update('glpi_printers_cartridgeinfos', ['value' => $value, 'date_mod' => $now], ['id' => $existing[$prop]['id']]);
            } else {
                $DB->insert('glpi_printers_cartridgeinfos', [
                    'printers_id'   => $pid,
                    'property'      => $prop,
                    'value'         => $value,
                    'date_mod'      => $now,
                    'date_creation' => $now,
                ]);
                $existing[$prop] = ['id' => (int) $DB->insertId(), 'property' => $prop];
            }
            $updated++;
        }
    }

    Config::setConfigurationValues('plugin:tonermonitor', ['last_sync' => $now]);
    return ['ok' => true, 'updated' => $updated, 'printers' => $matched, 'unmatched' => $unmatched];
}

/* ------------------------------------------------------------------ */
/* Contadores de páginas (relatório para o fornecedor)                 */
/* ------------------------------------------------------------------ */

/** Contadores disponíveis: chave => [código Ricoh, rótulo, campo do glpi_printerlogs] */
function plugin_tonermonitor_counter_defs(): array
{
    return [
        'total'     => ['10',  'Total geral',               'total_pages'],
        'pb'        => ['609', 'Preto e branco',            'bw_pages'],
        'cor'       => ['608', 'Colorido',                  'color_pages'],
        'copia_pb'  => ['201', 'Cópias P&B',                'bw_copies'],
        'copia_cor' => ['203', 'Cópias coloridas',          'color_copies'],
        'impr_pb'   => ['401', 'Impressões P&B',            'bw_prints'],
        'impr_cor'  => ['403', 'Impressões coloridas',      'color_prints'],
    ];
}

/** Nome da entidade raiz do GLPI, usado quando o nome da empresa não foi preenchido. */
function plugin_tonermonitor_root_entity_name(): string
{
    $entity = new Entity();
    return $entity->getFromDB(0) ? trim((string) $entity->fields['name']) : '';
}

function plugin_tonermonitor_report_config(): array
{
    $cfg = Config::getConfigurationValues('plugin:tonermonitor');
    $sel = array_filter(explode(',', (string) ($cfg['report_counters'] ?? 'total,pb,cor')));
    $company = trim((string) ($cfg['company_name'] ?? ''));
    return [
        'company_raw'   => $company,
        'company_name'  => $company !== '' ? $company : plugin_tonermonitor_root_entity_name(),
        'supplier_name' => (string) ($cfg['supplier_name'] ?? ''),
        'emails'        => (string) ($cfg['supplier_emails'] ?? ''),
        'cc'            => (string) ($cfg['supplier_cc'] ?? ''),
        'day'           => max(1, min(28, (int) ($cfg['report_day'] ?? 25))),
        'counters'      => array_values(array_intersect(array_keys(plugin_tonermonitor_counter_defs()), $sel)) ?: ['total', 'pb', 'cor'],
        'last_sent'     => (string) ($cfg['report_last_sent'] ?? ''),
    ];
}

/** Lista de e-mails válidos a partir de um texto separado por vírgula/ponto e vírgula. */
function plugin_tonermonitor_parse_emails(string $txt): array
{
    $out = [];
    foreach (preg_split('/[,;\s]+/', $txt) as $e) {
        $e = trim($e);
        if ($e !== '' && filter_var($e, FILTER_VALIDATE_EMAIL)) {
            $out[] = $e;
        }
    }
    return array_values(array_unique($out));
}

/**
 * Lê os contadores de cada impressora no Zabbix e junta com os dados do GLPI.
 * @return array{ok:bool, error?:string, rows?:array}
 */
function plugin_tonermonitor_fetch_counters(): array
{
    global $DB;

    $cfg = plugin_tonermonitor_get_config();
    $r = plugin_tonermonitor_api($cfg, 'item.get', [
        'output'      => ['hostid', 'key_', 'lastvalue', 'lastclock'],
        'search'      => ['key_' => ['ricoh.counter[', 'printer.serial', 'printer.model', 'printer.pagecount']],
        'searchByAny' => true,
        'startSearch' => true,
        'selectHosts' => ['name'],
        'selectInterfaces' => ['ip'],
        'monitored'   => true,
    ]);
    if (!$r['ok']) {
        return $r;
    }

    $codeToKey = [];
    foreach (plugin_tonermonitor_counter_defs() as $k => $d) {
        $codeToKey[$d[0]] = $k;
    }

    $hosts = [];
    foreach ($r['data']['result'] ?? [] as $it) {
        $hid = $it['hostid'];
        $hosts[$hid] ??= ['host' => $it['hosts'][0]['name'] ?? $hid, 'ip' => $it['interfaces'][0]['ip'] ?? '', 'serial' => '', 'model' => '', 'counters' => [], 'clock' => 0, 'pagecount' => null];
        if ($it['key_'] === 'printer.serial') {
            $hosts[$hid]['serial'] = trim((string) $it['lastvalue']);
        } elseif ($it['key_'] === 'printer.model') {
            $hosts[$hid]['model'] = trim((string) $it['lastvalue']);
        } elseif ($it['key_'] === 'printer.pagecount' && (int) $it['lastclock'] > 0 && is_numeric($it['lastvalue'])) {
            $hosts[$hid]['pagecount'] = (int) $it['lastvalue'];
            $hosts[$hid]['pageclock'] = (int) $it['lastclock'];
        } elseif (preg_match('/^ricoh\.counter\[(\d+)\]$/', $it['key_'], $m) && isset($codeToKey[$m[1]]) && (int) $it['lastclock'] > 0) {
            $hosts[$hid]['counters'][$codeToKey[$m[1]]] = (int) $it['lastvalue'];
            $hosts[$hid]['clock'] = max($hosts[$hid]['clock'], (int) $it['lastclock']);
        }
    }

    $rows = [];
    foreach ($hosts as $h) {
        // Impressoras sem contadores Ricoh (ex.: Epson): usa o contador padrão da Printer-MIB como total
        if (!isset($h['counters']['total']) && $h['pagecount'] !== null) {
            $h['counters']['total'] = $h['pagecount'];
            $h['clock'] = max($h['clock'], $h['pageclock'] ?? 0);
        }
        if (empty($h['counters'])) {
            continue;
        }
        $glpi = plugin_tonermonitor_find_printer($h['serial']);
        $rows[] = [
            'printers_id' => $glpi ? (int) $glpi['id'] : 0,
            'name'        => $glpi['name'] ?? $h['host'],
            'location'    => (string) ($glpi['location'] ?? ''),
            'model'       => $h['model'],
            'serial'      => $h['serial'],
            'ip'          => $h['ip'],
            'counters'    => $h['counters'],
            'read_at'     => $h['clock'] ? date('d/m/Y H:i', $h['clock']) : '',
        ];
    }
    usort($rows, fn($a, $b) => strcmp($a['name'], $b['name']));
    return ['ok' => true, 'rows' => $rows];
}

/** Grava os contadores no GLPI (aba Contadores de página e campo "Contador de páginas"). */
function plugin_tonermonitor_store_counters(array $rows): int
{
    global $DB;

    if (!$DB->tableExists('glpi_printerlogs')) {
        return 0;
    }
    $today = date('Y-m-d');
    $now = date('Y-m-d H:i:s');
    $byItem = $DB->fieldExists('glpi_printerlogs', 'items_id');
    $defs = plugin_tonermonitor_counter_defs();
    $n = 0;

    foreach ($rows as $row) {
        if (!$row['printers_id']) {
            continue;
        }
        $fields = [];
        foreach ($row['counters'] as $k => $v) {
            $col = $defs[$k][2] ?? null;
            if ($col && $DB->fieldExists('glpi_printerlogs', $col)) {
                $fields[$col] = $v;
            }
        }
        if (!$fields) {
            continue;
        }
        // O GLPI também guarda o total de impressões e de cópias, que a impressora não informa pronto.
        foreach (['prints', 'copies'] as $kind) {
            if (
                (isset($fields['bw_' . $kind]) || isset($fields['color_' . $kind]))
                && $DB->fieldExists('glpi_printerlogs', $kind)
            ) {
                $fields[$kind] = ($fields['bw_' . $kind] ?? 0) + ($fields['color_' . $kind] ?? 0);
            }
        }
        $where = $byItem
            ? ['itemtype' => 'Printer', 'items_id' => $row['printers_id'], 'date' => $today]
            : ['printers_id' => $row['printers_id'], 'date' => $today];
        $existing = $DB->request(['SELECT' => ['id'], 'FROM' => 'glpi_printerlogs', 'WHERE' => $where, 'LIMIT' => 1])->current();
        if ($existing) {
            $DB->update('glpi_printerlogs', $fields + ['date_mod' => $now], ['id' => $existing['id']]);
        } else {
            $DB->insert('glpi_printerlogs', $fields + $where + ['date_creation' => $now, 'date_mod' => $now]);
        }
        if (isset($row['counters']['total']) && $DB->fieldExists('glpi_printers', 'last_pages_counter')) {
            $DB->update('glpi_printers', ['last_pages_counter' => $row['counters']['total']], ['id' => $row['printers_id']]);
        }
        $n++;
    }
    return $n;
}

/** Monta o relatório (HTML para o e-mail e CSV em anexo). */
function plugin_tonermonitor_build_report(array $rows, array $rcfg): array
{
    $defs = plugin_tonermonitor_counter_defs();
    $month = date('m/Y');
    $company = $rcfg['company_name'];
    $supplier = $rcfg['supplier_name'] !== '' ? $rcfg['supplier_name'] : 'Fornecedor';
    $h = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');

    $th = '';
    foreach ($rcfg['counters'] as $k) {
        $th .= '<th style="padding:6px 10px;border:1px solid #ccc;background:#f1f5f9;text-align:right">' . $h($defs[$k][1]) . '</th>';
    }
    $csv = "\xEF\xBB\xBF" . implode(';', array_merge(['Impressora', 'Modelo', 'Numero de serie', 'Local', 'IP'], array_map(fn($k) => $defs[$k][1], $rcfg['counters']), ['Leitura em'])) . "\r\n";
    $tr = '';
    foreach ($rows as $r) {
        $tds = '';
        $vals = [];
        foreach ($rcfg['counters'] as $k) {
            $v = $r['counters'][$k] ?? null;
            $vals[] = $v === null ? '' : (string) $v;
            $tds .= '<td style="padding:6px 10px;border:1px solid #ccc;text-align:right">' . ($v === null ? '—' : number_format($v, 0, ',', '.')) . '</td>';
        }
        $tr .= '<tr><td style="padding:6px 10px;border:1px solid #ccc">' . $h($r['name']) . '</td>'
            . '<td style="padding:6px 10px;border:1px solid #ccc">' . $h($r['model']) . '</td>'
            . '<td style="padding:6px 10px;border:1px solid #ccc">' . $h($r['serial']) . '</td>'
            . '<td style="padding:6px 10px;border:1px solid #ccc">' . $h($r['location']) . '</td>'
            . $tds
            . '<td style="padding:6px 10px;border:1px solid #ccc">' . $h($r['read_at']) . '</td></tr>';
        $csv .= implode(';', array_map(fn($c) => '"' . str_replace('"', '""', $c) . '"', array_merge([$r['name'], $r['model'], $r['serial'], $r['location'], $r['ip']], $vals, [$r['read_at']]))) . "\r\n";
    }

    $subject = 'Leitura de contadores ' . $month . ($company !== '' ? ' - ' . $company : '') . ($rcfg['supplier_name'] !== '' ? ' - ' . $rcfg['supplier_name'] : '');
    $html = '<div style="font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#111">'
        . '<p>Olá, ' . $h($supplier) . '.</p>'
        . '<p>Segue a leitura dos contadores das impressoras' . ($company !== '' ? ' (' . $h($company) . ')' : '') . ' referente a <strong>' . $h($month) . '</strong>, coletada automaticamente.</p>'
        . '<table style="border-collapse:collapse;font-size:13px"><thead><tr>'
        . '<th style="padding:6px 10px;border:1px solid #ccc;background:#f1f5f9;text-align:left">Impressora</th>'
        . '<th style="padding:6px 10px;border:1px solid #ccc;background:#f1f5f9;text-align:left">Modelo</th>'
        . '<th style="padding:6px 10px;border:1px solid #ccc;background:#f1f5f9;text-align:left">Nº de série</th>'
        . '<th style="padding:6px 10px;border:1px solid #ccc;background:#f1f5f9;text-align:left">Local</th>'
        . $th
        . '<th style="padding:6px 10px;border:1px solid #ccc;background:#f1f5f9;text-align:left">Leitura em</th>'
        . '</tr></thead><tbody>' . $tr . '</tbody></table>'
        . '<p>A planilha com os mesmos dados segue em anexo.</p>'
        . '<p>Atenciosamente,<br>TI' . ($company !== '' ? ' - ' . $h($company) : '') . '</p></div>';

    return ['subject' => $subject, 'html' => $html, 'csv' => $csv, 'filename' => 'contadores-' . date('Y-m') . '.csv'];
}

/**
 * Envia o relatório de contadores pelo e-mail configurado no GLPI.
 * @return array{ok:bool, error?:string, sent_to?:array, rows?:int}
 */
function plugin_tonermonitor_send_report(): array
{
    global $CFG_GLPI;

    $rcfg = plugin_tonermonitor_report_config();
    $to = plugin_tonermonitor_parse_emails($rcfg['emails']);
    $cc = plugin_tonermonitor_parse_emails($rcfg['cc']);
    if (!$to) {
        return ['ok' => false, 'error' => 'Nenhum e-mail de fornecedor válido configurado.'];
    }
    $data = plugin_tonermonitor_fetch_counters();
    if (!$data['ok']) {
        return $data;
    }
    if (!$data['rows']) {
        return ['ok' => false, 'error' => 'Nenhum contador lido no Zabbix.'];
    }
    plugin_tonermonitor_store_counters($data['rows']);
    $rep = plugin_tonermonitor_build_report($data['rows'], $rcfg);

    $from = $CFG_GLPI['from_email'] ?? ($CFG_GLPI['admin_email'] ?? '');
    $fromName = $CFG_GLPI['from_email_name'] ?? 'GLPI';
    if ($from === '') {
        return ['ok' => false, 'error' => 'O GLPI não tem e-mail remetente configurado (Configurar > Notificações).'];
    }

    try {
        $mailer = new GLPIMailer();
        if (method_exists($mailer, 'getEmail')) {
            // GLPI 10.0.x recente / 11 / 12 (Symfony Mailer)
            $email = $mailer->getEmail();
            $email->from(new \Symfony\Component\Mime\Address($from, $fromName));
            foreach ($to as $a) {
                $email->addTo($a);
            }
            foreach ($cc as $a) {
                $email->addCc($a);
            }
            $email->subject($rep['subject']);
            $email->html($rep['html']);
            $email->text(strip_tags(str_replace(['<br>', '</tr>', '</p>'], ["\n", "\n", "\n\n"], $rep['html'])));
            $email->attach($rep['csv'], $rep['filename'], 'text/csv');
            $ok = $mailer->send();
        } else {
            // Versões antigas (PHPMailer)
            $mailer->setFrom($from, $fromName);
            foreach ($to as $a) {
                $mailer->addAddress($a);
            }
            foreach ($cc as $a) {
                $mailer->addCC($a);
            }
            $mailer->isHTML(true);
            $mailer->CharSet = 'UTF-8';
            $mailer->Subject = $rep['subject'];
            $mailer->Body = $rep['html'];
            $mailer->addStringAttachment($rep['csv'], $rep['filename'], 'base64', 'text/csv');
            $ok = $mailer->send();
        }
    } catch (\Throwable $e) {
        return ['ok' => false, 'error' => 'Falha ao enviar o e-mail: ' . $e->getMessage()];
    }
    if (!$ok) {
        $err = method_exists($mailer, 'getError') ? (string) $mailer->getError() : '';
        return ['ok' => false, 'error' => 'Falha ao enviar o e-mail. ' . $err];
    }

    Config::setConfigurationValues('plugin:tonermonitor', ['report_last_sent' => date('Y-m')]);
    return ['ok' => true, 'sent_to' => array_merge($to, $cc), 'rows' => count($data['rows'])];
}
