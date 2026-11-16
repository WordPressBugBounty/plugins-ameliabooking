<?php

namespace AmeliaBooking\Application\Commands\Review;

use AmeliaBooking\Application\Commands\CommandHandler;
use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Common\Exceptions\AccessDeniedException;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Domain\Repository\Review\ReviewRepositoryInterface;

/**
 * Class GetReviewStatsCommandHandler
 *
 * @package AmeliaBooking\Application\Commands\Review
 */
class GetReviewStatsCommandHandler extends CommandHandler
{
    /**
     * @param GetReviewStatsCommand $command
     *
     * @return CommandResult
     * @throws AccessDeniedException
     */
    public function handle(GetReviewStatsCommand $command): CommandResult
    {
        if (!$command->getPermissionService()->currentUserCanRead(Entities::REVIEWS)) {
            throw new AccessDeniedException('You are not allowed to read reviews.');
        }

        $result = new CommandResult();

        /** @var ReviewRepositoryInterface $reviewRepository */
        $reviewRepository = $this->container->get('domain.review.repository');

        $result->setResult(CommandResult::RESULT_SUCCESS);
        $result->setMessage('Successfully retrieved review stats.');
        $result->setData($reviewRepository->getStats());

        return $result;
    }
}
