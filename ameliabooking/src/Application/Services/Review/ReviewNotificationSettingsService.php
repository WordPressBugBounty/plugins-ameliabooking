<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace AmeliaBooking\Application\Services\Review;

use AmeliaBooking\Domain\Collection\Collection;
use AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException;
use AmeliaBooking\Domain\ValueObjects\String\NotificationStatus;
use AmeliaBooking\Infrastructure\Common\Container;
use AmeliaBooking\Infrastructure\Common\Exceptions\QueryExecutionException;
use AmeliaBooking\Infrastructure\Repository\Notification\NotificationRepository;

/**
 * Class ReviewNotificationSettingsService
 *
 * @package AmeliaBooking\Application\Services\Review
 */
class ReviewNotificationSettingsService
{
    public const NOTIFICATION_NAME = 'customer_appointment_review_request';

    /**
     * Defaults of the "reviews" settings category - seeded on activation, merged under the saved values
     * for the admin and served in place of them while the feature is unavailable. settingsStore.ts in
     * redesign mirrors this shape.
     */
    public const DEFAULT_SETTINGS = [
        'rateWhat'              => 'none',
        'scope'                 => [
            'employees'    => true,
            'appointments' => true,
            'events'       => false,
        ],
        'writtenReviewRequired' => false,
        'notifications'         => [
            'autoSendRatingLink'  => true,
            'notificationTrigger' => '24hours',
            'customDelay'         => [
                'amount' => 1,
                'unit'   => 'days',
            ],
        ],
    ];

    private Container $container;

    public function __construct(Container $container)
    {
        $this->container = $container;
    }

    /**
     * @param array $reviewsSettings
     *
     * @throws InvalidArgumentException
     * @throws QueryExecutionException
     */
    public function syncFromSettings(array $reviewsSettings): void
    {
        if (empty($reviewsSettings['notifications'])) {
            return;
        }

        /** @var NotificationRepository $notificationRepository */
        $notificationRepository = $this->container->get('domain.notification.repository');

        /** @var Collection $notifications */
        $notifications = $notificationRepository->getByNameAndType(self::NOTIFICATION_NAME, 'email');

        if (!$notifications->length()) {
            return;
        }

        $notification = $notifications->getItem($notifications->keys()[0]);

        $timeAfter = $this->getTimeAfterFromSettings($reviewsSettings['notifications']);

        $status = !empty($reviewsSettings['notifications']['autoSendRatingLink'])
            ? NotificationStatus::ENABLED
            : NotificationStatus::DISABLED;

        $notificationRepository->beginTransaction();

        try {
            $notificationRepository->updateFieldById(
                $notification->getId()->getValue(),
                $timeAfter,
                'timeAfter'
            );

            $notificationRepository->updateFieldById(
                $notification->getId()->getValue(),
                $status,
                'status'
            );

            $notificationRepository->commit();
        } catch (\Throwable $e) {
            $notificationRepository->rollback();
            throw $e;
        }
    }

    /**
     * Every full settings save posts the whole "reviews" category back, so syncing on each save would overwrite
     * a status or delay the admin set in the notification editor. Sync only when what syncFromSettings() writes
     * - the enabled status and the delay - differs from the stored settings.
     *
     * @param array|null $previousReviewsSettings
     * @param array      $reviewsSettings
     *
     * @return bool
     */
    public function hasNotificationSettingsChanged(?array $previousReviewsSettings, array $reviewsSettings): bool
    {
        if (empty($reviewsSettings['notifications'])) {
            return false;
        }

        if (empty($previousReviewsSettings['notifications'])) {
            return true;
        }

        $previous = $previousReviewsSettings['notifications'];
        $current  = $reviewsSettings['notifications'];

        return !empty($previous['autoSendRatingLink']) !== !empty($current['autoSendRatingLink'])
            || $this->getTimeAfterFromSettings($previous) !== $this->getTimeAfterFromSettings($current);
    }

    /**
     * @param array $notificationsSettings
     *
     * @return int
     */
    public function getTimeAfterFromSettings(array $notificationsSettings): int
    {
        $trigger = $notificationsSettings['notificationTrigger'] ?? '24hours';

        switch ($trigger) {
            case 'completed':
                return 0;
            case '1hour':
                return 3600;
            case '24hours':
                return 86400;
            case 'custom':
                $amount = max(1, (int)($notificationsSettings['customDelay']['amount'] ?? 1));
                $unit   = $notificationsSettings['customDelay']['unit'] ?? 'days';

                return $amount * ($unit === 'hours' ? 3600 : 86400);
            default:
                return 86400;
        }
    }
}
