<?php

namespace AmeliaBooking\Application\Commands\Review;

use AmeliaBooking\Application\Commands\CommandHandler;
use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Services\Review\ReviewApplicationService;
use AmeliaBooking\Infrastructure\Common\Exceptions\QueryExecutionException;
use AmeliaBooking\Infrastructure\WP\Translations\FrontendStrings;

/**
 * Class SubmitPublicReviewCommandHandler
 *
 * @package AmeliaBooking\Application\Commands\Review
 */
class SubmitPublicReviewCommandHandler extends CommandHandler
{
    /**
     * @var array
     */
    public $mandatoryFields = [
        'rating',
    ];

    /**
     * @param SubmitPublicReviewCommand $command
     *
     * @return CommandResult
     *
     * @throws QueryExecutionException
     */
    public function handle(SubmitPublicReviewCommand $command): CommandResult
    {
        $this->checkMandatoryFields($command);

        $result = new CommandResult();

        $labels = FrontendStrings::getReviewFormStrings();

        $token  = (string)$command->getArg('token');
        $rating = (int)$command->getField('rating');
        $review = $command->getField('review');

        if ($review !== null && !is_string($review)) {
            $result->setResult(CommandResult::RESULT_ERROR);
            $result->setMessage($labels['review_form_review_invalid']);

            return $result;
        }

        $reviewText = is_string($review) ? $review : null;

        /** @var ReviewApplicationService $reviewApplicationService */
        $reviewApplicationService = $this->container->get('application.review.service');

        $submitResult = $reviewApplicationService->submitPublicReview($token, $rating, $reviewText);

        if (empty($submitResult['success'])) {
            $result->setResult(CommandResult::RESULT_ERROR);

            switch ($submitResult['error'] ?? 'invalid') {
                case 'review_required':
                    $result->setMessage($labels['review_form_review_required']);
                    break;
                case 'review_too_long':
                    $result->setMessage($labels['review_form_review_too_long']);
                    break;
                case 'invalid_rating':
                    $result->setMessage($labels['review_form_invalid_rating']);
                    break;
                case 'used':
                    $result->setMessage($labels['review_form_already_used']);
                    break;
                case 'unavailable':
                    $result->setMessage($labels['review_form_unavailable']);
                    $result->setData(['status' => 'unavailable']);
                    break;
                default:
                    $result->setMessage($labels['review_form_invalid_link']);
            }

            return $result;
        }

        $result->setResult(CommandResult::RESULT_SUCCESS);
        $result->setMessage($labels['review_form_thank_you_title']);
        $result->setData([
            'rating' => $submitResult['rating'],
            'review' => $submitResult['review'],
        ]);

        return $result;
    }
}
