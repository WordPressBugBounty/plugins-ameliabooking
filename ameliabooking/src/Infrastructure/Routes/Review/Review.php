<?php

namespace AmeliaBooking\Infrastructure\Routes\Review;

use AmeliaBooking\Application\Controller\Review\DeleteReviewController;
use AmeliaBooking\Application\Controller\Review\GetPublicRatingsController;
use AmeliaBooking\Application\Controller\Review\GetPublicReviewController;
use AmeliaBooking\Application\Controller\Review\GetReviewAggregatesController;
use AmeliaBooking\Application\Controller\Review\GetReviewStatsController;
use AmeliaBooking\Application\Controller\Review\GetReviewsController;
use AmeliaBooking\Application\Controller\Review\SendReviewRequestController;
use AmeliaBooking\Application\Controller\Review\SubmitPublicReviewController;
use AmeliaBooking\Application\Controller\Review\UpdateReviewStatusController;
use Slim\App;

/**
 * Class Review
 *
 * @package AmeliaBooking\Infrastructure\Routes\Review
 */
class Review
{
    public static function routes(App $app): void
    {
        $app->get('/reviews', GetReviewsController::class);

        $app->get('/reviews/stats', GetReviewStatsController::class);

        $app->get('/reviews/aggregates', GetReviewAggregatesController::class);

        $app->post('/reviews/status/{id:[0-9]+}', UpdateReviewStatusController::class);

        $app->post('/reviews/delete/{id:[0-9]+}', DeleteReviewController::class);

        $app->post('/reviews/request/{bookingId:[0-9]+}', SendReviewRequestController::class);

        $app->get('/reviews/public/{token}', GetPublicReviewController::class);

        $app->post('/reviews/public/{token}', SubmitPublicReviewController::class);

        $app->get('/reviews/ratings', GetPublicRatingsController::class);
    }
}
