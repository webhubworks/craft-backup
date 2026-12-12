<?php

namespace webhubworks\backup\utilities;

use Craft;
use craft\helpers\Html;
use craft\helpers\UrlHelper;
use craft\utilities\DbBackup;
use webhubworks\backup\services\sanitize\CraftBackups;

class BackupUtility extends DbBackup
{
    public static function displayName(): string
    {
        return Craft::t('backup', 'Backups');
    }

    /**
     * Swaps Craft's "Backup" button for a menu that also runs the plugin's
     * backups, and adds the "Sanitized copy" button. backup.css hides Craft's
     * button and checkbox; Craft's script still needs both in the form.
     */
    public static function contentHtml(): string
    {
        $html = parent::contentHtml();
        $problem = (new CraftBackups())->scratchProblem();

        $option = fn(string $label, string $hint, string $action) => Html::tag('li', Html::a(
            Html::encode($label) . Html::tag('span', Html::encode($hint), ['class' => ['cb-menu-hint', 'light', 'smalltext']]),
            null,
            ['data-cb-backup-action' => $action],
        ));
        $menu = Html::button(Craft::t('app', 'Backup'), [
            'type' => 'button',
            'class' => ['btn', 'submit', 'menubtn'],
            'data' => [
                'cb-backup-menu' => true,
                'cb-action-url' => UrlHelper::actionUrl('backup/backup/run'),
                'cb-label-busy' => Craft::t('backup', 'Creating…'),
                'cb-label-done' => Craft::t('backup', 'Backup finished.'),
            ],
        ]) . Html::tag('div', Html::tag('ul',
            $option(Craft::t('backup', 'Craft DB backup'), Craft::t('backup', 'Saved on the server, then downloaded'), 'download')
            . $option(Craft::t('backup', 'DB backup'), Craft::t('backup', 'Saved to all targets'), 'db')
            . $option(Craft::t('backup', 'Full backup'), Craft::t('backup', 'DB and files, saved to all targets'), 'full')
        ), ['class' => 'menu']);

        // type="button", so a click never submits Craft's backup form around it.
        $controls = $menu . Html::button(Craft::t('backup', 'Sanitized copy'), [
            'type' => 'button',
            'class' => ['btn', 'cb-sanitize-button', $problem !== null ? 'disabled' : null],
            'disabled' => $problem !== null,
            'title' => Craft::t('backup', 'Database dump with personal data replaced and secrets removed, for developers and staging.'),
            'data' => [
                'cb-sanitize' => true,
                'cb-action-url' => UrlHelper::actionUrl('backup/backup/sanitize'),
                'cb-label-busy' => Craft::t('backup', 'Creating…'),
                'cb-label-too-large' => Craft::t('backup', 'Sanitized copy is ready, but too large to download here. See "Backups by target" for its path.'),
                'cb-label-no-download' => Craft::t('backup', 'Sanitized copy is ready, but can’t be downloaded here: it needs a local target and the permission to download backups.'),
            ],
        ]);

        // Craft turns span.info into a "?" icon that shows its content on click.
        if ($problem !== null) {
            $note = Html::tag('p', Html::encode($problem['reason']));
            if ($problem['fix'] !== null) {
                $note .= Html::tag('code', Html::encode($problem['fix']), ['class' => 'cb-sanitize-fix']);
            }
            $controls .= Html::tag('span', $note, ['class' => 'info']);
        }

        $marker = '<div class="utility-status">';
        $position = strpos($html, $marker);

        return $position === false
            ? $html . $controls
            : substr_replace($html, $controls . $marker, $position, strlen($marker));
    }
}
