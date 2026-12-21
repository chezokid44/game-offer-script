<?php

declare(strict_types=1);

namespace GameOffers\Plugin\Task\Gameoffers\Extension;

defined('_JEXEC') or die;

use GameOffers\Component\Gameoffers\Administrator\Engine\EngineFactory;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\Component\Scheduler\Administrator\Event\ExecuteTaskEvent;
use Joomla\Component\Scheduler\Administrator\Task\Status;
use Joomla\Component\Scheduler\Administrator\Traits\TaskPluginTrait;
use Joomla\Event\SubscriberInterface;

final class Gameoffers extends CMSPlugin implements SubscriberInterface
{
    use TaskPluginTrait;

    protected const TASKS_MAP = [
        'gameoffers.check' => [
            'langConstPrefix' => 'PLG_TASK_GAMEOFFERS_CHECK',
            'method' => 'checkPrices',
        ],
    ];

    protected $autoloadLanguage = true;

    public static function getSubscribedEvents(): array
    {
        return [
            'onTaskOptionsList' => 'advertiseRoutines',
            'onExecuteTask' => 'standardRoutineHandler',
            'onContentPrepareForm' => 'enhanceTaskItemForm',
        ];
    }

    private function checkPrices(ExecuteTaskEvent $event): int
    {
        $result = EngineFactory::get()->checker->checkDue(20);
        $this->logTask($result->summary(), $result->errors === [] ? 'info' : 'warning');

        // A store problem is retried and shown in the admin, so it does not fail the task.
        return Status::OK;
    }
}
