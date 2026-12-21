<?php

namespace AmeliaBooking\Application\Commands\Tag;

use AmeliaBooking\Application\Commands\CommandHandler;
use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Common\Exceptions\AccessDeniedException;
use AmeliaBooking\Application\Services\User\UserApplicationService;
use AmeliaBooking\Domain\Collection\Collection;
use AmeliaBooking\Domain\Common\Exceptions\AuthorizationException;
use AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Domain\Entity\Tag\Tag;
use AmeliaBooking\Domain\Entity\User\AbstractUser;
use AmeliaBooking\Infrastructure\Common\Exceptions\QueryExecutionException;
use AmeliaBooking\Infrastructure\Repository\Tag\TagRepository;

/**
 * Class GetTagsCommandHandler
 *
 * @package AmeliaBooking\Application\Commands\Tag
 */
class GetTagsCommandHandler extends CommandHandler
{
    /**
     * @param GetTagsCommand $command
     *
     * @return CommandResult
     * @throws AccessDeniedException
     * @throws QueryExecutionException
     * @throws InvalidArgumentException
     */
    public function handle(GetTagsCommand $command): CommandResult
    {
        $result = new CommandResult();

        $entityType = $command->getField('entityType');

        if (!Tag::isSupportedEntityType($entityType)) {
            $result->setResult(CommandResult::RESULT_ERROR);
            $result->setMessage('Tags are not supported for this entity type.');

            return $result;
        }

        $this->checkReadAccess($command, $entityType);

        /** @var TagRepository $tagRepository */
        $tagRepository = $this->container->get('domain.tag.repository');

        /** @var Collection $tags */
        $tags = $tagRepository->getByEntityType($entityType);

        $result->setResult(CommandResult::RESULT_SUCCESS);
        $result->setMessage('Successfully retrieved tags.');
        $result->setData(
            [
                Entities::TAGS => $tags->toArray(),
            ]
        );

        return $result;
    }

    /**
     * @param GetTagsCommand $command
     * @param string         $entityType
     *
     * @return void
     * @throws AccessDeniedException
     */
    private function checkReadAccess(GetTagsCommand $command, string $entityType): void
    {
        if ($entityType === Entities::APPOINTMENT) {
            try {
                /** @var AbstractUser $user */
                $user = $command->authorize();
            } catch (AuthorizationException $e) {
                $user = null;
            }

            /** @var UserApplicationService $userAS */
            $userAS = $this->container->get('application.user.service');

            // customers also have amelia_read_appointments, the tag list is for staff only
            if (!$userAS->isCustomer($user) && $command->getPermissionService()->currentUserCanRead(Entities::APPOINTMENTS)) {
                return;
            }
        }

        throw new AccessDeniedException('You are not allowed to read tags.');
    }
}
