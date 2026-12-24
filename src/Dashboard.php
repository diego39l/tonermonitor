<?php
/**
 * Toner Monitor - cartões para o dashboard nativo do GLPI.
 * Autor: Diego Barros
 */

namespace GlpiPlugin\Tonermonitor;

use Printer;

class Dashboard
{
    private const LABELS = [
        'black' => 'Preto', 'cyan' => 'Ciano', 'magenta' => 'Magenta', 'yellow' => 'Amarelo',
    ];

    public static function cards(): array
    {
        return [
            'plugin_tonermonitor_low' => [
                'widgettype' => ['bigNumber'],
                'label'      => 'Toner baixo (impressoras)',
                'group'      => 'Impressoras',
                'provider'   => self::class . '::lowCount',
            ],
            'plugin_tonermonitor_levels' => [
                'widgettype' => ['hbar', 'bar'],
                'label'      => 'Níveis de toner (menores primeiro)',
                'group'      => 'Impressoras',
                'provider'   => self::class . '::levels',
            ],
            'plugin_tonermonitor_pages' => [
                'widgettype' => ['hbar', 'bar', 'multipleNumber'],
                'label'      => 'Contador de páginas por impressora',
                'group'      => 'Impressoras',
                'provider'   => self::class . '::pages',
            ],
            'plugin_tonermonitor_lowlist' => [
                'widgettype' => ['multipleNumber'],
                'label'      => 'Suprimentos abaixo do limite',
                'group'      => 'Impressoras',
                'provider'   => self::class . '::lowList',
            ],
        ];
    }

    /** Lê os níveis de toner/tinta/cilindro gravados nos cartuchos das impressoras. */
    private static function rows(): array
    {
        global $DB;

        $rows = [];
        $iterator = $DB->request([
            'SELECT'    => ['glpi_printers.id', 'glpi_printers.name', 'ci.property', 'ci.value'],
            'FROM'      => 'glpi_printers_cartridgeinfos AS ci',
            'INNER JOIN' => [
                'glpi_printers' => ['ON' => ['ci' => 'printers_id', 'glpi_printers' => 'id']],
            ],
            'WHERE'     => [
                'glpi_printers.is_deleted'  => 0,
                'glpi_printers.is_template' => 0,
            ] + getEntitiesRestrictCriteria('glpi_printers'),
        ]);
        foreach ($iterator as $r) {
            $prop = strtolower((string) $r['property']);
            if (!preg_match('/^(toner|cartridge|drum)(black|cyan|magenta|yellow)$/', $prop, $m)) {
                continue;
            }
            if (!is_numeric($r['value'])) {
                continue;
            }
            $kind = ['toner' => 'Toner', 'cartridge' => 'Tinta', 'drum' => 'Cilindro'][$m[1]];
            $rows[] = [
                'id'     => (int) $r['id'],
                'name'   => (string) $r['name'],
                'label'  => $kind . ' ' . self::LABELS[$m[2]],
                'number' => (int) $r['value'],
            ];
        }
        return $rows;
    }

    private static function threshold(): int
    {
        $cfg = \Config::getConfigurationValues('plugin:tonermonitor', ['threshold']);
        return max(1, min(99, (int) ($cfg['threshold'] ?? 15)));
    }

    public static function lowCount(array $params = []): array
    {
        $limit = self::threshold();
        $printers = [];
        foreach (self::rows() as $r) {
            if ($r['number'] <= $limit) {
                $printers[$r['id']] = true;
            }
        }
        return [
            'number' => count($printers),
            'url'    => Printer::getSearchURL(),
            'label'  => $params['label'] ?? 'Toner baixo (impressoras)',
            'icon'   => 'ti ti-printer',
        ];
    }

    public static function levels(array $params = []): array
    {
        $rows = self::rows();
        usort($rows, fn($a, $b) => $a['number'] <=> $b['number']);
        $data = [];
        foreach (array_slice($rows, 0, (int) ($params['limit'] ?? 15)) as $r) {
            $data[] = [
                'label'  => $r['name'] . ' · ' . $r['label'],
                'number' => $r['number'],
                'url'    => Printer::getFormURLWithID($r['id']) . '&forcetab=Cartridge$1',
            ];
        }
        return [
            'data'  => $data,
            'label' => $params['label'] ?? 'Níveis de toner (%)',
            'icon'  => 'ti ti-droplet-half-2',
        ];
    }

    public static function lowList(array $params = []): array
    {
        $limit = self::threshold();
        $rows = array_filter(self::rows(), fn($r) => $r['number'] <= $limit);
        usort($rows, fn($a, $b) => $a['number'] <=> $b['number']);
        $data = [];
        foreach ($rows as $r) {
            $data[] = [
                'label'  => $r['name'] . ' · ' . $r['label'] . ' (%)',
                'number' => $r['number'],
                'url'    => Printer::getFormURLWithID($r['id']) . '&forcetab=Cartridge$1',
            ];
        }
        return [
            'data'  => $data,
            'label' => $params['label'] ?? 'Suprimentos abaixo de ' . $limit . '%',
            'icon'  => 'ti ti-alert-triangle',
        ];
    }

    public static function pages(array $params = []): array
    {
        global $DB;

        $data = [];
        $iterator = $DB->request([
            'SELECT' => ['id', 'name', 'last_pages_counter'],
            'FROM'   => 'glpi_printers',
            'WHERE'  => [
                'is_deleted'           => 0,
                'is_template'          => 0,
                'last_pages_counter'   => ['>', 0],
            ] + getEntitiesRestrictCriteria('glpi_printers'),
            'ORDER'  => 'last_pages_counter DESC',
            'LIMIT'  => 20,
        ]);
        foreach ($iterator as $r) {
            $data[] = [
                'label'  => (string) $r['name'],
                'number' => (int) $r['last_pages_counter'],
                'url'    => Printer::getFormURLWithID((int) $r['id']) . '&forcetab=PrinterLog$0',
            ];
        }
        return [
            'data'  => $data,
            'label' => $params['label'] ?? 'Contador de páginas',
            'icon'  => 'ti ti-file-analytics',
        ];
    }
}
