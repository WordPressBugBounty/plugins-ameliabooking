<?php

namespace AmeliaBooking\Application\Commands\Review;

use AmeliaBooking\Application\Commands\CommandHandler;
use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Services\Review\ReviewApplicationService;
use AmeliaBooking\Infrastructure\Common\Exceptions\QueryExecutionException;

/**
 * Class GetPublicReviewCommandHandler
 *
 * @package AmeliaBooking\Application\Commands\Review
 */
class GetPublicReviewCommandHandler extends CommandHandler
{
    /**
     * @param GetPublicReviewCommand $command
     *
     * @return CommandResult
     *
     * @throws QueryExecutionException
     */
    public function handle(GetPublicReviewCommand $command): CommandResult
    {
        $result = new CommandResult();

        $token = (string)$command->getArg('token');

        /** @var ReviewApplicationService $reviewApplicationService */
        $reviewApplicationService = $this->container->get('application.review.service');

        $context = $reviewApplicationService->getPublicReviewContext($token);

        if (!$context) {
            $result->setResult(CommandResult::RESULT_ERROR);
            $result->setMessage('Review link is invalid.');

            return $result;
        }

        // status "unavailable" is a successful page load: the form shows a final message and
        // does not offer retry. The token itself is still valid.
        $result->setResult(CommandResult::RESULT_SUCCESS);
        $result->setData($context);

        return $result;
    }
}
