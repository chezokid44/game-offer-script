<?php

declare(strict_types=1);

namespace GameOffers\Module\Gameoffers\Site\Dispatcher;

defined('_JEXEC') or die;

use GameOffers\Component\Gameoffers\Administrator\Engine\EngineFactory;
use GameOffers\Component\Gameoffers\Administrator\Engine\SuggestionForm;
use GameOffers\Engine\OffersView;
use Joomla\CMS\Dispatcher\AbstractModuleDispatcher;

class Dispatcher extends AbstractModuleDispatcher
{
    private static bool $suggestForm = false;

    protected function getLayoutData()
    {
        $data = parent::getLayoutData();
        $params = $data['params'];
        SuggestionForm::receive($this->app);
        // Get the engine first: it is what makes OffersView loadable.
        $engine = EngineFactory::get();
        $view = new OffersView($engine, EngineFactory::timezone());
        EngineFactory::addStyle('offers');
        $data['offers'] = $view->render([
            'store' => $params->get('store', ''),
            'sort' => $params->get('sort', ''),
            'limit' => $params->get('limit', 0),
            'layout' => $params->get('layout_style', ''),
            'per_page' => $params->get('per_page', ''),
            'filters' => (bool) $params->get('filters', 1),
        ], $_GET);
        // A page with several modules still gets one button.
        if (!self::$suggestForm) {
            self::$suggestForm = true;
            $data['offers'] .= $view->suggestForm($_GET);
        }

        return $data;
    }
}
