<?php

namespace AmeliaBooking\Application\Commands\Review;

use AmeliaBooking\Application\Commands\CommandHandler;
use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Services\Review\ReviewApplicationService;
use AmeliaBooking\Infrastructure\Common\Exceptions\QueryExecutionException;

/**
 * Class GetPublicRatingsCommandHandler
 *
 * @package AmeliaBooking\Application\Commands\Review
 */
class GetPublicRatingsCommandHandler extends CommandHandler
{
    /**
     * @param GetPublicRatingsCommand $command
     *
     * @return CommandResult
     *
     * @throws QueryExecutionException
     */
    public function handle(GetPublicRatingsCommand $command): CommandResult
    {
        $result = new CommandResult();

        /** @var ReviewApplicationService $reviewApplicationService */
        $reviewApplicationService = $this->container->get('application.review.service');

        $result->setResult(CommandResult::RESULT_SUCCESS);
        $result->setMessage('Successfully retrieved ratings.');
        $result->setData($reviewApplicationService->getPublicRatings());

        return $result;
    }
}
