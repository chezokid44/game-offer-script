<?php

declare(strict_types=1);

defined('_JEXEC') or die;

use GameOffers\Component\Gameoffers\Administrator\Engine\JoomlaDatabase;
use GameOffers\Engine\Schema;
use GameOffers\Engine\Settings;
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
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $offers = new JoomlaDatabase($db);
        if ($type === 'update' && (new Settings($offers))->get('schema_version') === '1') {
            // Modules saved "cards" even when nobody chose it. Let them follow the new setting, which starts as cards.
            $db->setQuery(
                'UPDATE #__modules SET params = REPLACE(params, ' . $db->quote('"layout_style":"cards"') . ', ' . $db->quote('"layout_style":""')
                . ') WHERE module = ' . $db->quote('mod_gameoffers')
            )->execute();
        }
        Schema::install($offers);
    }
}
