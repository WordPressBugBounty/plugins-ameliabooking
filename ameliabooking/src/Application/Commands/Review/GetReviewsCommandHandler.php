<?php

namespace AmeliaBooking\Application\Commands\Review;

use AmeliaBooking\Application\Commands\CommandHandler;
use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Common\Exceptions\AccessDeniedException;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Domain\Repository\Review\ReviewRepositoryInterface;

/**
 * Class GetReviewsCommandHandler
 *
 * @package AmeliaBooking\Application\Commands\Review
 */
class GetReviewsCommandHandler extends CommandHandler
{
    /**
     * @param GetReviewsCommand $command
     *
     * @return CommandResult
     * @throws AccessDeniedException
     */
    public function handle(GetReviewsCommand $command): CommandResult
    {
        if (!$command->getPermissionService()->currentUserCanRead(Entities::REVIEWS)) {
            throw new AccessDeniedException('You are not allowed to read reviews.');
        }

        $result = new CommandResult();

        $params = (array)$command->getField('params');

        /** @var ReviewRepositoryInterface $reviewRepository */
        $reviewRepository = $this->container->get('domain.review.repository');

        $rawLimit = isset($params['limit']) ? (int)$params['limit'] : 10;
        $limit = max(1, min(100, $rawLimit));

        $reviews = $reviewRepository->getFiltered($params, $limit);

        $result->setResult(CommandResult::RESULT_SUCCESS);
        $result->setMessage('Successfully retrieved reviews.');
        $result->setData(
            [
                Entities::REVIEWS => $reviews,
                'filteredCount'   => $reviewRepository->getCount($params),
                'totalCount'      => $reviewRepository->getCount([]),
            ]
        );

        return $result;
    }
}
