<?php

declare(strict_types=1);

namespace GameOffers\Plugin\System\Gameoffers\Extension;

defined('_JEXEC') or die;

use GameOffers\Component\Gameoffers\Administrator\Engine\SuggestionForm;
use Joomla\CMS\Application\SiteApplication;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\Event\SubscriberInterface;

/**
 * Joomla can keep a copy of the module, or of an article that contains it, and show that without running
 * the module. So whatever a visitor sends to the module is dealt with here, before Joomla looks for a copy.
 */
final class Gameoffers extends CMSPlugin implements SubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return ['onAfterRoute' => 'prepareRequest'];
    }

    public function prepareRequest(): void
    {
        $app = $this->getApplication();
        if (!$app instanceof SiteApplication) {
            return;
        }
        if (isset($_POST['go_suggest'])) {
            SuggestionForm::receive($app);
        }
        // Filters, page numbers and the answer to a suggestion are in the address, which Joomla's copies ignore.
        foreach (array_keys($_GET) as $name) {
            if (str_starts_with((string) $name, 'go_')) {
                $app->set('caching', 0);
                return;
            }
        }
    }
}
