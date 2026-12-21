<?php

namespace AmeliaBooking\Application\Controller\Tag;

use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Commands\Tag\GetTagsCommand;
use AmeliaBooking\Application\Controller\Controller;
use AmeliaBooking\Domain\Events\DomainEventBus;
use RuntimeException;
use AmeliaVendor\Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Class GetTagsController
 *
 * @package AmeliaBooking\Application\Controller\Tag
 */
class GetTagsController extends Controller
{
    /**
     * @var string[]
     */
    protected $allowedFields = ['entityType'];

    /**
     * @param Request              $request
     * @param array<string, mixed> $args
     *
     * @return GetTagsCommand
     * @throws RuntimeException
     */
    protected function instantiateCommand(Request $request, $args): GetTagsCommand
    {
        $command = new GetTagsCommand($args);

        $this->setCommandFields($command, $request->getQueryParams());

        return $command;
    }

    /**
     * @param DomainEventBus $eventBus
     * @param CommandResult  $result
     *
     * @return void
     */
    protected function emitSuccessEvent(DomainEventBus $eventBus, CommandResult $result): void
    {
        $eventBus->emit('tags.fetched', $result);
    }
}
