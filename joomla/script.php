<?php

declare(strict_types=1);

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Installer\InstallerAdapter;
use Joomla\CMS\Installer\InstallerScript;
use Joomla\Database\DatabaseInterface;

class pkg_gameoffersInstallerScript extends InstallerScript
{
    protected $minimumPhp = '8.3';
    protected $minimumJoomla = '5.0';

    /** @var list<string> groups of our plugins that this install or update adds */
    private array $newPlugins = [];

    public function preflight($type, $parent)
    {
        if ($type !== 'uninstall' && Factory::getContainer()->get(DatabaseInterface::class)->getServerType() !== 'mysql') {
            Factory::getApplication()->enqueueMessage('Game Offers needs a MySQL or MariaDB database.', 'error');

            return false;
        }

        if ($type !== 'uninstall') {
            // Joomla adds plugins turned off. Turn on the new ones only, so an update keeps the admin's choice.
            $this->newPlugins = array_values(array_diff(['task', 'system'], $this->installedPlugins()));
        }

        return parent::preflight($type, $parent);
    }

    public function postflight(string $type, InstallerAdapter $parent): void
    {
        if ($type === 'uninstall') {
            return;
        }
        foreach ($this->newPlugins as $group) {
            $this->enablePlugin($group);
        }
        if ($type !== 'install' && $type !== 'discover_install') {
            return;
        }
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $existing = $db->setQuery('SELECT COUNT(*) FROM #__scheduler_tasks WHERE type = ' . $db->quote('gameoffers.check'))->loadResult();
        if ($existing) {
            return;
        }
        // The task can only be saved once the plugin that offers it is loaded.
        \Joomla\CMS\Plugin\PluginHelper::importPlugin('task');
        $model = Factory::getApplication()->bootComponent('com_scheduler')->getMVCFactory()
            ->createModel('Task', 'Administrator', ['ignore_request' => true]);
        $saved = $model->save([
            'id' => 0,
            'title' => 'Game Offers: check prices',
            'type' => 'gameoffers.check',
            'execution_rules' => [
                'rule-type' => 'interval-minutes',
                'interval-minutes' => 15,
                'exec-day' => gmdate('d'),
                'exec-time' => gmdate('H:i'),
            ],
            'state' => 1,
            'params' => [],
        ]);
        if (!$saved) {
            Factory::getApplication()->enqueueMessage(
                'Automatic price checks could not be set up. Add a "Game Offers: check prices" task under System, Scheduled Tasks.',
                'warning'
            );
        }
    }

    /** @return list<string> groups */
    private function installedPlugins(): array
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);

        return $db->setQuery(
            'SELECT folder FROM #__extensions WHERE type = ' . $db->quote('plugin') . ' AND element = ' . $db->quote('gameoffers')
        )->loadColumn();
    }

    private function enablePlugin(string $group): void
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $db->setQuery(
            'UPDATE #__extensions SET enabled = 1 WHERE type = ' . $db->quote('plugin')
            . ' AND folder = ' . $db->quote($group) . ' AND element = ' . $db->quote('gameoffers')
        )->execute();
    }
}
