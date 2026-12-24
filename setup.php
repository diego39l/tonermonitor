<?php
/**
 * Toner Monitor (tonermonitor) - pop-up no GLPI com os alertas de toner do Zabbix.
 * Autor: Diego Barros
 * Licença: GPLv3+
 */

use Glpi\Plugin\Hooks;

define('PLUGIN_TONERMONITOR_VERSION', '1.3.0');
define('PLUGIN_TONERMONITOR_MIN_GLPI', '11.0.0');
define('PLUGIN_TONERMONITOR_MAX_GLPI', '12.99.99');

function plugin_version_tonermonitor()
{
    return [
        'name'         => 'Toner Monitor for Zabbix',
        'version'      => PLUGIN_TONERMONITOR_VERSION,
        'author'       => 'Diego Barros',
        'license'      => 'GPLv3+',
        'homepage'     => 'https://github.com/diego39l/tonermonitor',
        'requirements' => [
            'glpi' => [
                'min' => PLUGIN_TONERMONITOR_MIN_GLPI,
                'max' => PLUGIN_TONERMONITOR_MAX_GLPI,
            ],
            'php'  => [
                'exts' => ['curl' => ['required' => true]],
            ],
        ],
    ];
}

function plugin_init_tonermonitor()
{
    global $PLUGIN_HOOKS;

    $PLUGIN_HOOKS['csrf_compliant']['tonermonitor'] = true;

    if (!Plugin::isPluginActive('tonermonitor')) {
        return;
    }

    $PLUGIN_HOOKS['config_page']['tonermonitor'] = 'front/config.php';

    // Cartões no dashboard nativo do GLPI
    $PLUGIN_HOOKS[Hooks::DASHBOARD_CARDS]['tonermonitor'] = [\GlpiPlugin\Tonermonitor\Dashboard::class, 'cards'];

    // Só carrega o script para quem usa a interface padrão (analistas/técnicos)
    if (Session::getLoginUserID() && Session::getCurrentInterface() === 'central') {
        $PLUGIN_HOOKS[Hooks::ADD_JAVASCRIPT]['tonermonitor'][] = 'js/tonermonitor.js';
    }
}

function plugin_tonermonitor_check_prerequisites()
{
    return true;
}

function plugin_tonermonitor_check_config($verbose = false)
{
    return true;
}
