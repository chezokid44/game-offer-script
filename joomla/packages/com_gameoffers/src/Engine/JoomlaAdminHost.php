<?php

declare(strict_types=1);

namespace GameOffers\Component\Gameoffers\Administrator\Engine;

defined('_JEXEC') or die;

use GameOffers\Engine\Admin\AdminHost;
use GameOffers\Engine\Release;
use Joomla\CMS\Factory;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Updater\Updater;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseInterface;

final class JoomlaAdminHost implements AdminHost
{
    public function url(array $params = []): string
    {
        return Uri::base() . 'index.php?' . http_build_query(['option' => 'com_gameoffers'] + $params);
    }

    public function tokenField(): string
    {
        return HTMLHelper::_('form.token');
    }

    public function timezone(): \DateTimeZone
    {
        return EngineFactory::timezone();
    }

    public function scheduleHelp(): string
    {
        $tasks = htmlspecialchars(Uri::base() . 'index.php?option=com_scheduler&view=tasks');
        $modules = htmlspecialchars(Uri::base() . 'index.php?option=com_modules&view=modules&client_id=0');
        $cli = htmlspecialchars(JPATH_ROOT . '/cli/joomla.php');

        return "<p>Joomla runs the <a href=\"$tasks\">Game Offers: check prices</a> scheduled task by itself, but only when someone visits the site. "
            . 'On a quiet site, add this cron job in your hosting control panel:</p>'
            . "<pre><code>*/15 * * * * php $cli scheduler:run --all</code></pre>"
            . "<h2>Show the offers</h2><p>Add a Game Offers module under <a href=\"$modules\">Site Modules</a>, then choose its position and pages.</p>";
    }

    public function fullUrl(): string
    {
        return $this->url();
    }

    public function mailFields(): string
    {
        return '<p>Joomla sends these with the mail settings under <strong>System, Global Configuration, Server</strong>.</p>';
    }

    public function saveMailFields(array $post, bool $needed): void
    {
    }

    /** Sends the same request as ticking Game Offers in Joomla's list of updates and choosing Update there. */
    public function updateButton(Release $release): string
    {
        if (!Factory::getApplication()->getIdentity()->authorise('core.manage', 'com_installer')) {
            return '<p>Someone who can install extensions on this site needs to install it.</p>';
        }

        $form = '<form method="post" action="' . htmlspecialchars(Uri::base() . 'index.php?option=com_installer') . '">' . $this->tokenField();
        $id = $this->joomlaUpdateId($release->version);
        if ($id === 0) {
            // Joomla could not read our list of releases. Its own page says why.
            return $form . '<button class="btn btn-primary" name="task" value="update.find">Open Joomla updates</button></form>'
                . '<p>There, tick Game Offers and choose Update.</p>';
        }

        return $form . "<input type=\"hidden\" name=\"cid[]\" value=\"$id\">"
            . '<button class="btn btn-primary" name="task" value="update.update">Update now</button></form>';
    }

    /** Joomla's own record of this update, which it needs to install it. Returns 0 if there is none. */
    private function joomlaUpdateId(string $version): int
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $extension = (int) $db->setQuery(
            'SELECT extension_id FROM #__extensions WHERE type = ' . $db->quote('package') . ' AND element = ' . $db->quote('pkg_gameoffers')
        )->loadResult();
        $query = "SELECT update_id FROM #__updates WHERE extension_id = $extension AND version = " . $db->quote($version);
        $id = (int) $db->setQuery($query)->loadResult();
        if ($id === 0 && $extension !== 0) {
            // Joomla looks by itself only now and then. The limit stops a failing check from slowing every page.
            Updater::getInstance()->findUpdates([$extension], 300);
            $id = (int) $db->setQuery($query)->loadResult();
        }

        return $id;
    }

    public function updateHelp(): string
    {
        $updates = htmlspecialchars(Uri::base() . 'index.php?option=com_installer&view=update');

        return "<p>New versions also appear under <a href=\"$updates\">System, Update, Extensions</a>. Joomla does not install them by itself: choose <strong>Update now</strong> here, or tick Game Offers there and choose Update.</p>";
    }
}
