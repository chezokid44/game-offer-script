<?php

declare(strict_types=1);

namespace GameOffers\Component\Gameoffers\Administrator\Engine;

defined('_JEXEC') or die;

use Joomla\CMS\Application\SiteApplication;
use Joomla\CMS\Uri\Uri;

/** Receives the suggestion form for the system plugin, and for the module in case that plugin is off. */
final class SuggestionForm
{
    /** Save a suggestion sent with this request, and redirect to the page that shows the answer. */
    public static function receive(SiteApplication $app): void
    {
        if (!isset($_POST['go_suggest'])) {
            return;
        }
        $outcome = EngineFactory::get()->suggestions->submit($_POST, (string) ($_SERVER['REMOTE_ADDR'] ?? ''));
        if ($outcome !== null) {
            $page = clone Uri::getInstance();
            $page->setVar('go_suggested', $outcome);
            $app->redirect((string) $page, 303);
        }
    }
}
