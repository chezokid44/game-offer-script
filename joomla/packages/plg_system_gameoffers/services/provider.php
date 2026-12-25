<?php

declare(strict_types=1);

defined('_JEXEC') or die;

use GameOffers\Plugin\System\Gameoffers\Extension\Gameoffers;
use Joomla\CMS\Extension\PluginInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\DI\Container;
use Joomla\DI\ServiceProviderInterface;
use Joomla\Event\DispatcherInterface;

return new class () implements ServiceProviderInterface {
    public function register(Container $container): void
    {
        $container->set(PluginInterface::class, static function (Container $container): Gameoffers {
            $config = (array) PluginHelper::getPlugin('system', 'gameoffers');
            // Joomla 5 needs the dispatcher here; Joomla 6 has deprecated passing it.
            $plugin = version_compare(JVERSION, '6.0', '<')
                ? new Gameoffers($container->get(DispatcherInterface::class), $config)
                : new Gameoffers($config);
            $plugin->setApplication(Factory::getApplication());

            return $plugin;
        });
    }
};
