<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace AmeliaBooking\Application\Services\Review;

use AmeliaBooking\Application\Services\Notification\EmailNotificationService;
use AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException;
use AmeliaBooking\Domain\Entity\Booking\Appointment\Appointment;
use AmeliaBooking\Domain\Entity\Booking\Appointment\CustomerBooking;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Domain\Services\DateTime\DateTimeService;
use AmeliaBooking\Domain\Services\Settings\SettingsService;
use AmeliaBooking\Domain\ValueObjects\String\BookingStatus;
use AmeliaBooking\Infrastructure\Common\Container;
use AmeliaBooking\Infrastructure\Common\Exceptions\QueryExecutionException;
use AmeliaBooking\Infrastructure\Licence\Licence;
use AmeliaBooking\Infrastructure\Repository\Booking\Appointment\AppointmentRepository;
use AmeliaBooking\Infrastructure\Repository\Review\ReviewRepository;

/**
 * Class ReviewApplicationService
 *
 * @package AmeliaBooking\Application\Services\Review
 */
class ReviewApplicationService
{
    private Container $container;

    public function __construct(Container $container)
    {
        $this->container = $container;
    }

    /**
     * @param array $appointmentArray
     * @param int   $bookingKey
     *
     * @return string
     *
     * @throws InvalidArgumentException
     * @throws QueryExecutionException
     */
    public function getOrCreateReviewToken(array $appointmentArray, int $bookingKey): string
    {
        // appointmentId below is filled from $appointmentArray['id'], so a non-appointment entity would
        // write its own id into a column that is joined against the appointments table - an id-space
        // collision. Events are out of MVP scope (AMR-2157); refuse rather than store a mismatched row.
        if (($appointmentArray['type'] ?? Entities::APPOINTMENT) !== Entities::APPOINTMENT) {
            return '';
        }

        $booking = $appointmentArray['bookings'][$bookingKey];

        /** @var ReviewRepository $reviewRepository */
        $reviewRepository = $this->container->get('domain.review.repository');

        $existingToken = $reviewRepository->getTokenByCustomerBookingId((int)$booking['id']);

        if ($existingToken) {
            return $existingToken;
        }

        $token = wp_generate_password(32, false);

        $providerId = (int)($appointmentArray['providerId'] ?? 0);
        $serviceId  = (int)($appointmentArray['serviceId'] ?? 0);
        $categoryId = (int)($appointmentArray['categoryId'] ?? 0);

        if (!$categoryId && !empty($appointmentArray['serviceId'])) {
            /** @var \AmeliaBooking\Infrastructure\Repository\Bookable\Service\ServiceRepository $serviceRepository */
            $serviceRepository = $this->container->get('domain.bookable.service.repository');
            $service = $serviceRepository->getById((int)$appointmentArray['serviceId']);

            if ($service && $service->getCategoryId()) {
                $categoryId = $service->getCategoryId()->getValue();
            }
        }

        try {
            $reviewRepository->addPendingReviewToken([
                'rating'            => null,
                'review'            => null,
                'status'            => 'pending',
                'customerBookingId' => (int)$booking['id'],
                'appointmentId'     => (int)$appointmentArray['id'],
                'customerId'        => (int)$booking['customerId'],
                'providerId'        => $providerId,
                'serviceId'         => $serviceId,
                'categoryId'        => $categoryId,
                'token'             => $token,
                'tokenUsed'         => 0,
                'created'           => DateTimeService::getNowDateTimeInUtc(),
            ]);

            return $token;
        } catch (QueryExecutionException $e) {
            $existingToken = $reviewRepository->getTokenByCustomerBookingId((int)$booking['id']);

            if ($existingToken) {
                return $existingToken;
            }

            throw $e;
        }
    }

    /**
     * @param string $token
     *
     * @return string
     */
    public function getRatingLinkUrl(string $token): string
    {
        return add_query_arg('review', $token, home_url('/'));
    }

    /**
     * @param int $customerBookingId
     *
     * @return bool
     *
     * @throws InvalidArgumentException
     * @throws QueryExecutionException
     */
    public function sendReviewRequestForBooking(int $customerBookingId): bool
    {
        if (!$this->isFeatureAvailable()) {
            return false;
        }

        /** @var AppointmentRepository $appointmentRepository */
        $appointmentRepository = $this->container->get('domain.booking.appointment.repository');

        /** @var Appointment $appointment */
        $appointment = $appointmentRepository->getByBookingId($customerBookingId);

        if (!$appointment) {
            return false;
        }

        /** @var CustomerBooking $booking */
        $booking = $appointment->getBookings()->getItem($customerBookingId);

        if (!$booking || $booking->getStatus()->getValue() !== BookingStatus::APPROVED) {
            return false;
        }

        if ($appointment->getBookingEnd()->getValue()->getTimestamp() > time()) {
            return false;
        }

        /** @var ReviewRepository $reviewRepository */
        $reviewRepository = $this->container->get('domain.review.repository');

        if ($reviewRepository->existsForCustomerBookingId($customerBookingId)) {
            return false;
        }

        $appointmentArray = $appointment->toArray();
        $appointmentArray['type'] = Entities::APPOINTMENT;

        $bookingKey = array_search(
            $customerBookingId,
            array_column($appointmentArray['bookings'], 'id'),
            true
        );

        if ($bookingKey === false) {
            return false;
        }

        /** @var EmailNotificationService $emailNotificationService */
        $emailNotificationService = $this->container->get('application.emailNotification.service');

        $notifications = $emailNotificationService->getByNameAndType(
            ReviewNotificationSettingsService::NOTIFICATION_NAME,
            'email'
        );

        if (!$notifications->length()) {
            return false;
        }

        /** @var SettingsService $settingsService */
        $settingsService = $this->container->get('domain.settings.service');

        $notificationSettings = $settingsService->getCategorySettings('notifications');

        // sendNotification() silently skips the email without a sender - the token below is the review row
        // that blocks every later request for this booking, so it is created only once the email can go out
        if (empty($notificationSettings['senderEmail']) || empty($notificationSettings['senderName'])) {
            return false;
        }

        $this->getOrCreateReviewToken($appointmentArray, (int)$bookingKey);

        $notification = $notifications->getItem($notifications->keys()[0]);

        $emailNotificationService->sendNotification(
            $appointmentArray,
            $notification,
            true,
            (int)$bookingKey
        );

        return true;
    }

    /**
     * @return bool
     */
    public function isFeatureAvailable(): bool
    {
        /** @var SettingsService $settingsService */
        $settingsService = $this->container->get('domain.settings.service');

        return Licence::isFeatureEnabledWithLicense(
            'ratingsReviews',
            $settingsService->getSetting('featuresIntegrations', 'ratingsReviews')
        );
    }

    /**
     * @return bool
     */
    public function isAutoSendEnabled(): bool
    {
        /** @var SettingsService $settingsService */
        $settingsService = $this->container->get('domain.settings.service');

        $reviewsSettings = $settingsService->getCategorySettings('reviews');

        return !empty($reviewsSettings['notifications']['autoSendRatingLink']);
    }

    /**
     * @return array{employee: bool, service: bool}
     */
    public function getPublicRatingTargets(): array
    {
        $targets = ['employee' => false, 'service' => false];

        if (!$this->isFeatureAvailable()) {
            return $targets;
        }

        /** @var SettingsService $settingsService */
        $settingsService = $this->container->get('domain.settings.service');

        $reviewsSettings = $settingsService->getCategorySettings('reviews');

        switch ($reviewsSettings['rateWhat'] ?? 'none') {
            case 'employees':
                $targets['employee'] = true;
                break;
            case 'appointments':
                $targets['service'] = true;
                break;
            case 'all':
                $targets['employee'] = !empty($reviewsSettings['scope']['employees']);
                $targets['service']  = !empty($reviewsSettings['scope']['appointments']);
                break;
        }

        return $targets;
    }

    /**
     * @return array{employeeRatings: array<int, array<string, mixed>>, serviceRatings: array<int, array<string, mixed>>}
     *
     * @throws QueryExecutionException
     */
    public function getPublicRatings(): array
    {
        $targets = $this->getPublicRatingTargets();

        /** @var ReviewRepository $reviewRepository */
        $reviewRepository = $this->container->get('domain.review.repository');

        return [
            'employeeRatings' => $targets['employee'] ? $reviewRepository->getApprovedRatingSummaries('employee') : [],
            'serviceRatings'  => $targets['service'] ? $reviewRepository->getApprovedRatingSummaries('service') : [],
        ];
    }

    /**
     * @param CustomerBooking $booking
     *
     * @return bool
     *
     * @throws QueryExecutionException
     */
    public function shouldSendReviewRequestForBooking(CustomerBooking $booking): bool
    {
        // "Rate what?" only decides what the booking forms will show, so it does not gate the request
        if (!$this->isFeatureAvailable() || !$this->isAutoSendEnabled()) {
            return false;
        }

        // Same rule as the manual request in sendReviewRequestForBooking(): only an approved booking is rated.
        if ($booking->getStatus()->getValue() !== BookingStatus::APPROVED) {
            return false;
        }

        /** @var ReviewRepository $reviewRepository */
        $reviewRepository = $this->container->get('domain.review.repository');

        return !$reviewRepository->existsForCustomerBookingId($booking->getId()->getValue());
    }

    /**
     * @param array $appointmentArray
     * @param int   $bookingKey
     *
     * @return string
     *
     * @throws InvalidArgumentException
     * @throws QueryExecutionException
     */
    public function getRatingLinkPlaceholder(array $appointmentArray, int $bookingKey): string
    {
        if (!$this->isFeatureAvailable()) {
            return '';
        }

        $token = $this->getOrCreateReviewToken($appointmentArray, $bookingKey);

        // no token means no review row was created for this entity - emit nothing rather than a link
        // that carries an empty token
        if (!$token) {
            return '';
        }

        return $this->getRatingLinkUrl($token);
    }

    /**
     * @return string
     */
    public function getBookingPageUrl(): string
    {
        /** @var SettingsService $settingsService */
        $settingsService = $this->container->get('domain.settings.service');

        $bookingUrl = $settingsService->getSetting('general', 'redirectUrlAfterAppointment');

        if ($bookingUrl) {
            return $bookingUrl;
        }

        $shortcodes = [
            'ameliabooking',
            'ameliastepbooking',
            'ameliacatalogbooking',
            'ameliacatalog',
            'ameliasearch',
        ];

        $pages = get_pages(
            [
                'post_status'  => 'publish',
                'sort_column'  => 'post_date,ID',
                'sort_order'   => 'ASC',
                'hierarchical' => false,
            ]
        );

        // shortcodes are not registered on admin-ajax, so has_shortcode() can not be used - match the tag
        // the way WordPress ends a tag name, and skip the escaped [[shortcode]] that prints as plain text
        $shortcodePattern = '/(?<!\[)\[(?:' . implode('|', $shortcodes) . ')(?![\w-])/';

        // the first published page with any of the shortcodes wins - the shortcode kind does not rank pages,
        // otherwise a newer [ameliabooking] test page beats the site's older [ameliastepbooking] booking page
        foreach ($pages as $page) {
            if (preg_match($shortcodePattern, $page->post_content)) {
                $permalink = get_permalink($page);

                if ($permalink) {
                    return $permalink;
                }
            }
        }

        return home_url('/');
    }

    /**
     * A review row survives what it was issued for - there is no foreign key on the reviews table and
     * nothing cascades - so a token can outlive its subject. Individual fields are allowed to degrade
     * (a deleted provider just leaves the name blank), but a row that resolves to no appointment, no
     * employee and no service has nothing left to rate: the customer would get an entirely blank form
     * that still accepts a rating, and the result would land in moderation unattributable.
     *
     * @param array $context
     *
     * @return bool
     */
    private function isContextResolvable(array $context): bool
    {
        return !empty($context['resolvedAppointmentId'])
            || !empty($context['providerFirstName'])
            || !empty($context['providerLastName'])
            || !empty($context['serviceName']);
    }

    /**
     * Canceled or rejected booking or appointment cannot use an issued token.
     * An approved group appointment still accepts the other attendees.
     *
     * @param array $context
     *
     * @return bool
     */
    private function isSubjectEligible(array $context): bool
    {
        if (empty($context['resolvedCustomerBookingId'])) {
            return false;
        }

        $closed = [BookingStatus::CANCELED, BookingStatus::REJECTED];

        if (in_array($context['bookingStatus'] ?? null, $closed, true)) {
            return false;
        }

        return !in_array($context['appointmentStatus'] ?? null, $closed, true);
    }

    /**
     * @param string $token
     *
     * @return array|null
     *
     * @throws QueryExecutionException
     */
    public function getPublicReviewContext(string $token): ?array
    {
        // A disabled feature must not look like a bad token. The same link works again once
        // Ratings & Reviews is turned back on, so the row and its token are left untouched.
        if (!$this->isFeatureAvailable()) {
            return ['status' => 'unavailable'];
        }

        if (!$token) {
            return null;
        }

        /** @var ReviewRepository $reviewRepository */
        $reviewRepository = $this->container->get('domain.review.repository');

        $context = $reviewRepository->getContextByToken($token);

        if (!$context || !$this->isContextResolvable($context) || !$this->isSubjectEligible($context)) {
            return ['status' => 'invalid'];
        }

        /** @var SettingsService $settingsService */
        $settingsService = $this->container->get('domain.settings.service');

        $reviewsSettings = $settingsService->getCategorySettings('reviews');
        $dateFormat      = $settingsService->getSetting('wordpress', 'dateFormat');
        $timeFormat      = $settingsService->getSetting('wordpress', 'timeFormat');
        $bookingUrl      = $this->getBookingPageUrl();

        $employee = [
            'id'               => $context['providerId'],
            'firstName'        => $context['providerFirstName'] ?? '',
            'lastName'         => $context['providerLastName'] ?? '',
            'fullName'         => trim(($context['providerFirstName'] ?? '') . ' ' . ($context['providerLastName'] ?? '')),
            'pictureFullPath'  => $context['providerPictureFullPath'] ?? null,
            'pictureThumbPath' => $context['providerPictureThumbPath'] ?? null,
        ];

        $appointmentDate = '';

        if (!empty($context['appointmentBookingStart'])) {
            // bookingStart is stored in UTC, while date_i18n expects a timestamp that already carries the
            // site's offset - convert first, otherwise the customer sees the appointment in UTC.
            $appointmentDate = date_i18n(
                $dateFormat . ' ' . $timeFormat,
                strtotime(DateTimeService::getCustomDateTimeFromUtc($context['appointmentBookingStart']))
            );
        }

        $base = [
            'employee'              => $employee,
            'serviceName'           => $context['serviceName'],
            'appointmentDate'         => $appointmentDate,
            'writtenReviewRequired'   => !empty($reviewsSettings['writtenReviewRequired']),
            'bookingUrl'              => $bookingUrl,
        ];

        if (!empty($context['tokenUsed']) || (int)$context['rating'] > 0) {
            return array_merge($base, [
                'status' => 'used',
                'rating' => (int)$context['rating'],
                'review' => $context['review'],
            ]);
        }

        return array_merge($base, ['status' => 'available']);
    }

    /**
     * @param string      $token
     * @param int         $rating
     * @param string|null $review
     *
     * @return array
     *
     * @throws QueryExecutionException
     */
    public function submitPublicReview(string $token, int $rating, ?string $review): array
    {
        if (!$this->isFeatureAvailable()) {
            return ['success' => false, 'status' => 'unavailable', 'error' => 'unavailable'];
        }

        if (!$token) {
            return ['success' => false, 'error' => 'invalid'];
        }

        if ($rating < 1 || $rating > 5) {
            return ['success' => false, 'error' => 'invalid_rating'];
        }

        /** @var SettingsService $settingsService */
        $settingsService = $this->container->get('domain.settings.service');

        $reviewsSettings = $settingsService->getCategorySettings('reviews');

        if (!empty($reviewsSettings['writtenReviewRequired']) && !trim((string)$review)) {
            return ['success' => false, 'error' => 'review_required'];
        }

        if ($review !== null && strlen($review) > 65535) {
            return ['success' => false, 'error' => 'review_too_long'];
        }

        /** @var ReviewRepository $reviewRepository */
        $reviewRepository = $this->container->get('domain.review.repository');

        $context = $reviewRepository->getContextByToken($token);

        if (!$context || !$this->isContextResolvable($context) || !$this->isSubjectEligible($context)) {
            return ['success' => false, 'error' => 'invalid'];
        }

        if (!empty($context['tokenUsed']) || (int)$context['rating'] > 0) {
            return ['success' => false, 'error' => 'used'];
        }

        $submitted = $reviewRepository->submitReviewByToken($token, $rating, $review ? trim($review) : null);

        if (!$submitted) {
            $context = $reviewRepository->getContextByToken($token);

            if (!$context || !$this->isContextResolvable($context) || !$this->isSubjectEligible($context)) {
                return ['success' => false, 'error' => 'invalid'];
            }

            return ['success' => false, 'error' => 'used'];
        }

        return [
            'success' => true,
            'rating'  => $rating,
            'review'  => $review ? trim($review) : null,
        ];
    }
}
