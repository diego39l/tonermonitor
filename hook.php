<?php
/**
 * Toner Monitor (tonermonitor) - instalação. Autor: Diego Barros
 */

function plugin_tonermonitor_install()
{
    global $DB;

    $current = Config::getConfigurationValues('plugin:tonermonitor');
    $legacy  = Config::getConfigurationValues('plugin:rzktoner');
    if (!$current && $legacy) {
        $current = plugin_tonermonitor_migrate_legacy($legacy);
    }
    $defaults = [
        'zabbix_url'   => '',
        'zabbix_token' => '',
        'tag_value'    => 'toner',
        'verify_ssl'   => '1',
        'threshold'    => '15',
        'last_sync'    => '',
        'company_name'     => '',
        'supplier_name'    => '',
        'supplier_emails'  => '',
        'supplier_cc'      => '',
        'report_day'       => '25',
        'report_counters'  => 'total,pb,cor',
        'report_last_sent' => '',
        'manual_map'       => '',
    ];
    Config::setConfigurationValues('plugin:tonermonitor', array_merge($defaults, $current));

    // Até a 1.3.0 os totais de impressões e cópias ficavam em zero: recalcula a partir das parcelas.
    if ($DB->tableExists('glpi_printerlogs')) {
        foreach (['prints', 'copies'] as $kind) {
            foreach ($DB->request([
                'SELECT' => ['id', 'bw_' . $kind, 'color_' . $kind],
                'FROM'   => 'glpi_printerlogs',
                'WHERE'  => [$kind => 0, 'OR' => [['bw_' . $kind => ['>', 0]], ['color_' . $kind => ['>', 0]]]],
            ]) as $log) {
                $DB->update('glpi_printerlogs', [$kind => $log['bw_' . $kind] + $log['color_' . $kind]], ['id' => $log['id']]);
            }
        }
    }

    // Ação automática: copia os níveis do Zabbix para os cartuchos a cada 5 minutos
    CronTask::register(
        'GlpiPlugin\\Tonermonitor\\Sync',
        'syncLevels',
        5 * MINUTE_TIMESTAMP,
        [
            'mode'    => CronTask::MODE_INTERNAL,
            'state'   => CronTask::STATE_WAITING,
            'comment' => 'Toner Monitor: níveis do Zabbix para o GLPI',
        ]
    );
    // Ação automática: envia os contadores ao fornecedor no dia configurado (verifica 1x por dia)
    CronTask::register(
        'GlpiPlugin\\Tonermonitor\\Sync',
        'sendCounters',
        DAY_TIMESTAMP,
        [
            'mode'    => CronTask::MODE_INTERNAL,
            'state'   => CronTask::STATE_WAITING,
            'hourmin' => 8,
            'hourmax' => 18,
            'comment' => 'Toner Monitor: leitura mensal de contadores para o fornecedor',
        ]
    );
    return true;
}

/**
 * Migra do plugin antigo "rzktoner": copia a configuração (o token já está criptografado
 * com a chave do GLPI) e aponta os cartões salvos nos dashboards para o nome novo.
 * A configuração antiga não é alterada.
 */
function plugin_tonermonitor_migrate_legacy(array $legacy): array
{
    global $DB;

    foreach ($DB->request(['FROM' => 'glpi_dashboards_items', 'WHERE' => ['card_id' => ['LIKE', '%plugin_rzktoner_%']]]) as $it) {
        $DB->update('glpi_dashboards_items', [
            'card_id'      => str_replace('plugin_rzktoner_', 'plugin_tonermonitor_', (string) $it['card_id']),
            'gridstack_id' => str_replace('plugin_rzktoner_', 'plugin_tonermonitor_', (string) $it['gridstack_id']),
        ], ['id' => $it['id']]);
    }
    unset($legacy['id'], $legacy['context']);
    return $legacy;
}

function plugin_tonermonitor_uninstall()
{
    $config = new Config();
    $config->deleteConfigurationValues('plugin:tonermonitor', ['zabbix_url', 'zabbix_token', 'tag_value', 'verify_ssl', 'threshold', 'last_sync', 'company_name', 'supplier_name', 'supplier_emails', 'supplier_cc', 'report_day', 'report_counters', 'report_last_sent', 'manual_map']);
    CronTask::unregister('tonermonitor');
    return true;
}
