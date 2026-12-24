<?php

declare(strict_types=1);

namespace GameOffers\Component\Gameoffers\Administrator\Dispatcher;

defined('_JEXEC') or die;

use GameOffers\Component\Gameoffers\Administrator\Engine\EngineFactory;
use GameOffers\Component\Gameoffers\Administrator\Engine\JoomlaAdminHost;
use GameOffers\Engine\Admin\AdminApp;
use Joomla\CMS\Dispatcher\ComponentDispatcher;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Toolbar\ToolbarHelper;

/** Hands each request to the admin section shared by every version of the script. */
class Dispatcher extends ComponentDispatcher
{
    protected $option = 'com_gameoffers';

    public function dispatch(): void
    {
        $this->checkAccess();
        $engine = EngineFactory::get();
        $host = new JoomlaAdminHost();
        $admin = new AdminApp($engine, $host);

        if ($this->input->getMethod() === 'POST') {
            if (!Session::checkToken('post')) {
                $this->app->enqueueMessage($this->app->getLanguage()->_('JINVALID_TOKEN'), 'error');
                $this->app->redirect($host->url());
            }
            $response = $admin->submit($_POST, $_FILES);
            $response->sendFile();
            if ($response->message !== '') {
                $this->app->enqueueMessage(htmlspecialchars($response->message), $response->ok ? 'success' : 'error');
            }
            $this->app->redirect($host->url($response->params));
        }

        ToolbarHelper::title($this->app->getLanguage()->_('COM_GAMEOFFERS'), 'star');
        if ($this->app->getIdentity()->authorise('core.admin', 'com_gameoffers')) {
            ToolbarHelper::preferences('com_gameoffers');
        }
        EngineFactory::addStyle('admin');
        echo $admin->page($_GET);
    }
}
