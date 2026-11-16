<?php

namespace AmeliaBooking\Application\Commands\Review;

use AmeliaBooking\Application\Commands\CommandHandler;
use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Common\Exceptions\AccessDeniedException;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Domain\Entity\Review\Review;
use AmeliaBooking\Domain\Repository\Review\ReviewRepositoryInterface;

/**
 * Class UpdateReviewStatusCommandHandler
 *
 * @package AmeliaBooking\Application\Commands\Review
 */
class UpdateReviewStatusCommandHandler extends CommandHandler
{
    /**
     * @var array
     */
    public $mandatoryFields = [
        'status',
    ];

    /**
     * @param UpdateReviewStatusCommand $command
     *
     * @return CommandResult
     * @throws AccessDeniedException
     */
    public function handle(UpdateReviewStatusCommand $command): CommandResult
    {
        if (!$command->getPermissionService()->currentUserCanWrite(Entities::REVIEWS)) {
            throw new AccessDeniedException('You are not allowed to update reviews.');
        }

        $result = new CommandResult();

        $this->checkMandatoryFields($command);

        $status = $command->getField('status');

        if (!in_array($status, ['pending', 'approved', 'rejected'], true)) {
            $result->setResult(CommandResult::RESULT_ERROR);
            $result->setMessage('Invalid review status.');

            return $result;
        }

        /** @var ReviewRepositoryInterface $reviewRepository */
        $reviewRepository = $this->getContainer()->get('domain.review.repository');

        $id = (int)$command->getArg('id');

        $review = $reviewRepository->getById($id);

        if (!$review instanceof Review) {
            $result->setResult(CommandResult::RESULT_ERROR);
            $result->setMessage('Review not found.');

            return $result;
        }

        $currentStatus = $review->getStatus() ? $review->getStatus()->getValue() : null;

        if ($currentStatus !== $status && !$reviewRepository->updateStatus($id, $status)) {
            $result->setResult(CommandResult::RESULT_ERROR);
            $result->setMessage('Unable to update review status.');

            return $result;
        }

        $result->setResult(CommandResult::RESULT_SUCCESS);
        $result->setMessage('Successfully updated review status.');
        $result->setData(true);

        return $result;
    }
}
