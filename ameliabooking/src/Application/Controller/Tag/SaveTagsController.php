<?php

namespace AmeliaBooking\Application\Controller\Tag;

use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Commands\Tag\SaveTagsCommand;
use AmeliaBooking\Application\Controller\Controller;
use AmeliaBooking\Domain\Events\DomainEventBus;
use RuntimeException;
use AmeliaVendor\Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Class SaveTagsController
 *
 * @package AmeliaBooking\Application\Controller\Tag
 */
class SaveTagsController extends Controller
{
    /**
     * Fields allowed from the request body.
     *
     * @var string[]
     */
    protected $allowedFields = ['entityType', 'tags'];

    /**
     * @param Request              $request
     * @param array<string, mixed> $args
     *
     * @return SaveTagsCommand
     * @throws RuntimeException
     */
    protected function instantiateCommand(Request $request, $args): SaveTagsCommand
    {
        $command = new SaveTagsCommand($args);

        $this->setCommandFields($command, $request->getParsedBody());

        $command->setToken($request);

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
        $eventBus->emit('tags.saved', $result);
    }
}
