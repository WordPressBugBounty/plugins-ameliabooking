<?php

namespace AmeliaBooking\Application\Commands\Review;

use AmeliaBooking\Application\Commands\CommandHandler;
use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Common\Exceptions\AccessDeniedException;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Domain\Entity\Review\Review;
use AmeliaBooking\Domain\Repository\Review\ReviewRepositoryInterface;

/**
 * Class DeleteReviewCommandHandler
 *
 * @package AmeliaBooking\Application\Commands\Review
 */
class DeleteReviewCommandHandler extends CommandHandler
{
    /**
     * @param DeleteReviewCommand $command
     *
     * @return CommandResult
     * @throws AccessDeniedException
     */
    public function handle(DeleteReviewCommand $command): CommandResult
    {
        if (!$command->getPermissionService()->currentUserCanDelete(Entities::REVIEWS)) {
            throw new AccessDeniedException('You are not allowed to delete reviews.');
        }

        $result = new CommandResult();

        /** @var ReviewRepositoryInterface $reviewRepository */
        $reviewRepository = $this->getContainer()->get('domain.review.repository');

        $id = (int)$command->getArg('id');

        $review = $reviewRepository->getById($id);

        if (!$review instanceof Review) {
            $result->setResult(CommandResult::RESULT_ERROR);
            $result->setMessage('Review not found.');

            return $result;
        }

        if (!$reviewRepository->delete($id)) {
            $result->setResult(CommandResult::RESULT_ERROR);
            $result->setMessage('Unable to delete review.');

            return $result;
        }

        $result->setResult(CommandResult::RESULT_SUCCESS);
        $result->setMessage('Successfully deleted review.');
        $result->setData(true);

        return $result;
    }
}
