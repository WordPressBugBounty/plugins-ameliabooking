<?php

namespace AmeliaBooking\Application\Commands\Review;

use AmeliaBooking\Application\Commands\CommandHandler;
use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Common\Exceptions\AccessDeniedException;
use AmeliaBooking\Application\Services\Review\ReviewApplicationService;
use AmeliaBooking\Domain\Entity\Booking\Appointment\CustomerBooking;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Infrastructure\Repository\Booking\Appointment\CustomerBookingRepository;

/**
 * Class SendReviewRequestCommandHandler
 *
 * @package AmeliaBooking\Application\Commands\Review
 */
class SendReviewRequestCommandHandler extends CommandHandler
{
    /**
     * @param SendReviewRequestCommand $command
     *
     * @return CommandResult
     * @throws AccessDeniedException
     */
    public function handle(SendReviewRequestCommand $command): CommandResult
    {
        if (!$command->getPermissionService()->currentUserCanWrite(Entities::REVIEWS)) {
            throw new AccessDeniedException('You are not allowed to send review requests.');
        }

        $result = new CommandResult();

        $bookingId = (int)$command->getArg('bookingId');

        /** @var CustomerBookingRepository $customerBookingRepository */
        $customerBookingRepository = $this->container->get('domain.booking.customerBooking.repository');

        /** @var CustomerBooking|null $booking */
        $booking = $customerBookingRepository->getById($bookingId);

        if (!$booking instanceof CustomerBooking) {
            $result->setResult(CommandResult::RESULT_ERROR);
            $result->setMessage('Booking not found.');

            return $result;
        }

        /** @var ReviewApplicationService $reviewApplicationService */
        $reviewApplicationService = $this->container->get('application.review.service');

        if (!$reviewApplicationService->isFeatureAvailable()) {
            $result->setResult(CommandResult::RESULT_ERROR);
            $result->setMessage('Ratings & Reviews feature is not available.');

            return $result;
        }

        $sent = $reviewApplicationService->sendReviewRequestForBooking($bookingId);

        if (!$sent) {
            $result->setResult(CommandResult::RESULT_ERROR);
            $result->setMessage('Unable to send review request for this booking.');

            return $result;
        }

        $result->setResult(CommandResult::RESULT_SUCCESS);
        $result->setMessage('Successfully sent review request.');
        $result->setData(true);

        return $result;
    }
}
