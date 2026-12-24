<?php

declare(strict_types=1);

namespace GameOffers\Component\Gameoffers\Administrator\Engine;

defined('_JEXEC') or die;

use GameOffers\Engine\Engine;
use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;

/** The way in to the engine for the component, module and task plugin. */
final class EngineFactory
{
    public const PATH = JPATH_ADMINISTRATOR . '/components/com_gameoffers/engine';

    private static ?Engine $engine = null;

    public static function get(): Engine
    {
        require_once self::PATH . '/autoload.php';

        return self::$engine ??= new Engine(
            new JoomlaDatabase(Factory::getContainer()->get(DatabaseInterface::class)),
            new JoomlaMailer(),
        );
    }

    public static function timezone(): \DateTimeZone
    {
        return new \DateTimeZone(Factory::getApplication()->get('offset', 'UTC'));
    }

    /** Joomla does not serve files from a component's admin folder on every host, so put the CSS in the page. */
    public static function addStyle(string $name): void
    {
        Factory::getApplication()->getDocument()->getWebAssetManager()->addInlineStyle(
            (string) file_get_contents(self::PATH . "/assets/$name.css"),
            ['name' => "gameoffers.$name"],
        );
    }
}
