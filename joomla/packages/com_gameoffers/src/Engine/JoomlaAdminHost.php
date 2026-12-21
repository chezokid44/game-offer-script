<?php

declare(strict_types=1);

namespace GameOffers\Component\Gameoffers\Administrator\Engine;

defined('_JEXEC') or die;

use GameOffers\Engine\Admin\AdminHost;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Uri\Uri;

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
}
