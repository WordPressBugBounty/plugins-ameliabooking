<?php

namespace AmeliaBooking\Application\Commands\Tag;

use AmeliaBooking\Application\Commands\CommandHandler;
use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Common\Exceptions\AccessDeniedException;
use AmeliaBooking\Application\Services\Tag\TagApplicationService;
use AmeliaBooking\Domain\Collection\Collection;
use AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Domain\Entity\Tag\Tag;
use AmeliaBooking\Domain\Entity\User\AbstractUser;
use AmeliaBooking\Infrastructure\Common\Exceptions\QueryExecutionException;
use AmeliaBooking\Infrastructure\Repository\Tag\TagRepository;

/**
 * Class SaveTagsCommandHandler
 *
 * @package AmeliaBooking\Application\Commands\Tag
 */
class SaveTagsCommandHandler extends CommandHandler
{
    /**
     * @param SaveTagsCommand $command
     *
     * @return CommandResult
     * @throws AccessDeniedException
     * @throws QueryExecutionException
     * @throws InvalidArgumentException
     */
    public function handle(SaveTagsCommand $command): CommandResult
    {
        $result = new CommandResult();

        $entityType = $command->getField('entityType');

        if (!Tag::isSupportedEntityType($entityType)) {
            $result->setResult(CommandResult::RESULT_ERROR);
            $result->setMessage('Tags are not supported for this entity type.');

            return $result;
        }

        $this->checkWriteAccess($entityType);

        $incomingTags = $command->getField('tags');

        // tags missing from the list are deleted, so a malformed list must not get this far ([] deletes them all)
        if (!is_array($incomingTags) || count(array_filter($incomingTags, 'is_array')) !== count($incomingTags)) {
            $result->setResult(CommandResult::RESULT_ERROR);
            $result->setMessage('Tags must be a list of tags.');

            return $result;
        }

        /** @var TagApplicationService $tagAS */
        $tagAS = $this->container->get('application.tag.service');

        try {
            $tagAS->save($incomingTags, $entityType);
        } catch (InvalidArgumentException $e) {
            $result->setResult(CommandResult::RESULT_CONFLICT);
            $result->setMessage($e->getMessage());
            $result->setData(['invalidParameters' => true]);

            return $result;
        }

        /** @var TagRepository $tagRepository */
        $tagRepository = $this->container->get('domain.tag.repository');

        /** @var Collection $tags */
        $tags = $tagRepository->getByEntityType($entityType);

        $result->setResult(CommandResult::RESULT_SUCCESS);
        $result->setMessage('Tags successfully saved.');
        $result->setData(
            [
                Entities::TAGS => $tags->toArray(),
            ]
        );

        return $result;
    }

    /**
     * @param string $entityType
     *
     * @return void
     * @throws AccessDeniedException
     */
    private function checkWriteAccess(string $entityType): void
    {
        if ($entityType === Entities::APPOINTMENT) {
            if ($this->getContainer()->getPermissionsService()->currentUserCanWrite(Entities::SETTINGS)) {
                return;
            }

            /** @var AbstractUser|null $loggedInUser */
            $loggedInUser = $this->container->get('logged.in.user');

            if (
                $loggedInUser && (
                    $loggedInUser->getType() === AbstractUser::USER_ROLE_ADMIN ||
                    $loggedInUser->getType() === AbstractUser::USER_ROLE_MANAGER
                )
            ) {
                return;
            }
        }

        throw new AccessDeniedException('You are not allowed to save tags.');
    }
}
