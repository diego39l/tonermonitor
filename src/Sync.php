<?php
/**
 * Toner Monitor - ação automática que copia os níveis do Zabbix para o GLPI.
 * Autor: Diego Barros
 */

namespace GlpiPlugin\Tonermonitor;

use CommonDBTM;
use CronTask;

class Sync extends CommonDBTM
{
    public static function getTypeName($nb = 0)
    {
        return 'Toner Monitor';
    }

    public static function cronInfo($name)
    {
        if ($name === 'syncLevels') {
            return ['description' => 'Copia níveis de toner e contadores do Zabbix para as impressoras'];
        }
        if ($name === 'sendCounters') {
            return ['description' => 'Envia a leitura mensal de contadores para o fornecedor'];
        }
        return [];
    }

    public static function cronSyncLevels(CronTask $task)
    {
        include_once(__DIR__ . '/../inc.php');
        $r = plugin_tonermonitor_sync_levels();
        if (!$r['ok']) {
            $task->log($r['error']);
            return -1;
        }
        $task->addVolume($r['updated']);
        $msg = $r['printers'] . ' impressora(s), ' . $r['updated'] . ' suprimento(s) atualizado(s).';
        $c = plugin_tonermonitor_fetch_counters();
        if ($c['ok']) {
            $msg .= ' Contadores gravados: ' . plugin_tonermonitor_store_counters($c['rows']) . '.';
        }
        if (!empty($r['unmatched'])) {
            $msg .= ' Sem correspondência no GLPI (série): ' . implode(', ', $r['unmatched']);
        }
        $task->log($msg);
        return 1;
    }

    public static function cronSendCounters(CronTask $task)
    {
        include_once(__DIR__ . '/../inc.php');
        $rcfg = plugin_tonermonitor_report_config();
        if ((int) date('j') < $rcfg['day'] || $rcfg['last_sent'] === date('Y-m')) {
            return 0; // ainda não é o dia, ou já enviou neste mês
        }
        $r = plugin_tonermonitor_send_report();
        if (!$r['ok']) {
            $task->log($r['error']);
            return -1;
        }
        $task->addVolume($r['rows']);
        $task->log('Contadores de ' . $r['rows'] . ' impressora(s) enviados para ' . implode(', ', $r['sent_to']));
        return 1;
    }
}
