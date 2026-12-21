<?php

declare(strict_types=1);

defined('_JEXEC') or die;

use GameOffers\Component\Gameoffers\Administrator\Engine\JoomlaDatabase;
use GameOffers\Engine\Schema;
use Joomla\CMS\Factory;
use Joomla\CMS\Installer\InstallerAdapter;
use Joomla\Database\DatabaseInterface;

class com_gameoffersInstallerScript
{
    /** Runs after every install and update, so new versions can add tables. */
    public function postflight(string $type, InstallerAdapter $parent): void
    {
        if ($type === 'uninstall') {
            return;
        }
        $root = JPATH_ADMINISTRATOR . '/components/com_gameoffers';
        require_once "$root/engine/autoload.php";
        // Joomla does not know the component's namespace until the next page load.
        require_once "$root/src/Engine/JoomlaDatabase.php";
        Schema::install(new JoomlaDatabase(Factory::getContainer()->get(DatabaseInterface::class)));
    }
}
