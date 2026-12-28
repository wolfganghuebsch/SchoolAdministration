<?php

declare(strict_types=1);

namespace SchoolAdministration\Config\Gui;

use SchoolAdministration\Config\Requirements;
use SchoolAdministration\Config\UninstallGuard;
use SchoolAdministration\UI\Intro;

/**
 * "System": check of the server and the ILIAS settings the plugin needs
 * (found / missing, with an install command for missing packages), the
 * invented demo data set to download and the permission to uninstall.
 */
final class SystemTab extends ConfigTab
{
    /** Shipped with the plugin; rebuilt by testdata/make_demo_data.php. */
    private const DEMO_DIR = 'resources/demo';

    public function getId(): string
    {
        return 'system';
    }

    public function getIntroKey(): ?string
    {
        return null;
    }

    public function readActions(): array
    {
        return ['show', 'demo'];
    }

    public function execute(string $action): string
    {
        if ($action === 'demo') {
            $this->deliverDemo();
        }
        if ($action === 'allow' || $action === 'forbid') {
            $this->uninstall($action === 'allow');
        }
        return $this->requirements() . $this->demo() . $this->uninstallBox();
    }

    /** Uninstalling needs a permission first, while there are data. */
    private function uninstallBox(): string
    {
        $until = $this->guard()->allowedUntil();
        $html = '<h3>' . $this->e($this->txt('uninstall_heading')) . '</h3>' . Intro::html($this->plugin, 'uninstall_info');
        if ($until >= time()) {
            return $html . $this->render($this->ui->messageBox()->info(sprintf($this->txt('uninstall_until'), date('H:i', $until))))
                . '<form method="post" action="' . $this->e($this->formAction('forbid')) . '"><button type="submit" class="btn btn-default" name="cmd[' . $this->cmd('forbid') . ']">' . $this->e($this->txt('uninstall_forbid')) . '</button></form>';
        }
        return $html . '<form method="post" action="' . $this->e($this->formAction('allow')) . '"><p><label><input type="checkbox" name="sure" value="1"> ' . $this->e($this->txt('uninstall_sure')) . '</label></p>'
            . '<button type="submit" class="btn btn-default" name="cmd[' . $this->cmd('allow') . ']">' . $this->e($this->txt('uninstall_allow')) . '</button></form>';
    }

    private function uninstall(bool $allow): never
    {
        $body = $this->dic->http()->request()->getParsedBody();
        if (!$allow) {
            $this->guard()->forbid();
            $this->success('uninstall_forbidden');
        } elseif (is_array($body) && ($body['sure'] ?? '') === '1') {
            $this->guard()->allow(time());
            $this->success('uninstall_allowed');
        } else {
            $this->failure($this->txt('uninstall_not_ticked'), true);
        }
        $this->redirect('show');
    }

    private function guard(): UninstallGuard
    {
        return new UninstallGuard($this->dic->database());
    }

    private function requirements(): string
    {
        $rows = Requirements::check();
        $missingRequired = array_filter($rows, static fn(array $r): bool => $r['required'] && !$r['found']);
        $missingOptional = array_filter($rows, static fn(array $r): bool => !$r['required'] && !$r['found']);
        $html = '<h3>' . $this->e($this->txt('sys_check_heading')) . '</h3>' . Intro::html($this->plugin, 'sys_check_info');
        if ($missingRequired === [] && $missingOptional === []) {
            $html .= $this->render($this->ui->messageBox()->success($this->txt('sys_all_found')));
        } elseif ($missingRequired === []) {
            $html .= $this->info($this->txt('sys_optional_missing'));
        } else {
            $html .= $this->render($this->ui->messageBox()->failure($this->txt('sys_required_missing')));
        }
        $packages = Requirements::missingPackages($rows);
        if ($packages !== []) {
            $html .= '<p>' . $this->e($this->txt('sys_install_debian')) . '</p><pre style="white-space:pre-wrap">'
                . $this->e('sudo apt-get update && sudo apt-get install -y --no-install-recommends ' . implode(' ', $packages))
                . '</pre><p class="help-block">' . $this->e($this->txt('sys_install_docker')) . '</p>';
        }
        foreach (['server', 'ilias'] as $group) {
            $body = '';
            foreach ($rows as $row) {
                if ($row['group'] !== $group) {
                    continue;
                }
                $where = $group === 'ilias' ? $this->txt($row['where']) : $row['where'];
                $body .= '<tr><td>' . $this->mark($row['found'], $row['required']) . '</td><td><code>' . $this->e($row['name'])
                    . '</code></td><td>' . $this->e($where) . '</td><td>' . $this->e($this->txt($row['purpose']))
                    . ($row['required'] ? '' : ' <small>(' . $this->e($this->txt('sys_optional')) . ')</small>') . '</td></tr>';
            }
            $html .= '<h4>' . $this->e($this->txt('sys_group_' . $group)) . '</h4><table class="table table-condensed"><thead><tr><th></th><th>'
                . $this->e($this->txt('sys_col_name')) . '</th><th>' . $this->e($this->txt('sys_col_where_' . $group)) . '</th><th>'
                . $this->e($this->txt('sys_col_purpose')) . '</th></tr></thead><tbody>' . $body . '</tbody></table>';
        }
        return $html;
    }

    private function mark(bool $found, bool $required): string
    {
        $title = $this->e($this->txt($found ? 'sys_found' : 'sys_missing'));
        $color = $found ? '#2e7d32' : ($required ? '#c62828' : '#b26a00');
        return '<span style="color:' . $color . '" title="' . $title . '">' . ($found ? '✓' : '✗') . '</span>'
            . '<span class="sr-only">' . $title . '</span>';
    }

    private function demo(): string
    {
        $button = $this->render($this->ui->button()->standard($this->txt('sys_demo_download'), $this->link('demo')));
        return '<h3>' . $this->e($this->txt('sys_demo_heading')) . '</h3>' . Intro::html($this->plugin, 'sys_demo_info') . '<p>' . $button . '</p>';
    }

    /** All files of the demo data set as one ZIP. */
    private function deliverDemo(): never
    {
        $files = glob(dirname(__DIR__, 3) . '/' . self::DEMO_DIR . '/*.{xlsx,zip,md}', GLOB_BRACE) ?: [];
        $path = (string) tempnam(sys_get_temp_dir(), 'xsa_demo');
        $zip = new \ZipArchive();
        if ($files === [] || $zip->open($path, \ZipArchive::OVERWRITE) !== true) {
            $this->failure($this->txt('sys_demo_missing'), true);
            $this->redirect('show');
        }
        foreach ($files as $file) {
            $zip->addFile($file, basename($file));
        }
        $zip->close();
        \ilFileDelivery::deliverFileAttached($path, $this->txt('sys_demo_filename') . '.zip', 'application/zip', true);
        exit;
    }
}
