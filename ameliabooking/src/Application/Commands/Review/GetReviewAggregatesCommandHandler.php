<?php

namespace AmeliaBooking\Application\Commands\Review;

use AmeliaBooking\Application\Commands\CommandHandler;
use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Common\Exceptions\AccessDeniedException;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Domain\Repository\Review\ReviewRepositoryInterface;

/**
 * Class GetReviewAggregatesCommandHandler
 *
 * @package AmeliaBooking\Application\Commands\Review
 */
class GetReviewAggregatesCommandHandler extends CommandHandler
{
    /**
     * @param GetReviewAggregatesCommand $command
     *
     * @return CommandResult
     * @throws AccessDeniedException
     */
    public function handle(GetReviewAggregatesCommand $command): CommandResult
    {
        if (!$command->getPermissionService()->currentUserCanRead(Entities::REVIEWS)) {
            throw new AccessDeniedException('You are not allowed to read reviews.');
        }

        $result = new CommandResult();

        $params = $command->getField('params');

        $entityType = !empty($params['entity']) ? $params['entity'] : 'employee';

        /** @var ReviewRepositoryInterface $reviewRepository */
        $reviewRepository = $this->container->get('domain.review.repository');

        $limit = isset($params['limit']) ? (int)$params['limit'] : 10;
        $limit = max(1, min(100, $limit));

        $aggregates = $reviewRepository->getAggregates($entityType, $params, $limit);
        $filteredCount = $reviewRepository->getAggregatesCount($entityType, $params);

        $result->setResult(CommandResult::RESULT_SUCCESS);
        $result->setMessage('Successfully retrieved review aggregates.');
        $result->setData(
            [
                'aggregates'    => $aggregates,
                'filteredCount' => $filteredCount,
            ]
        );

        return $result;
    }
}
