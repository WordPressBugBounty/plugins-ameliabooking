<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace AmeliaBooking\Domain\Repository\Review;

use AmeliaBooking\Domain\Entity\Review\Review;

/**
 * Interface ReviewRepositoryInterface
 *
 * @package AmeliaBooking\Domain\Repository\Review
 */
interface ReviewRepositoryInterface
{
    /**
     * @param int $id
     */
    public function getById($id): ?Review;

    public function getFiltered(array $criteria, int $limit): array;

    public function getCount(array $criteria): int;

    public function getStats(): array;

    public function getAggregates(string $entityType, array $criteria, int $limit): array;

    public function getAggregatesCount(string $entityType, array $criteria): int;

    /**
     * @return array<int, array{id: int, averageRating: float, reviewCount: int}>
     */
    public function getApprovedRatingSummaries(string $entityType): array;

    public function updateStatus(int $id, string $status): bool;

    public function delete($id): bool;

    public function deleteByCustomerBookingId(int $customerBookingId): bool;

    public function addPendingReviewToken(array $data): int;

    public function existsForCustomerBookingId(int $customerBookingId): bool;

    /**
     * @param int[] $customerBookingIds
     *
     * @return int[]
     */
    public function getExistingCustomerBookingIds(array $customerBookingIds): array;

    public function getTokenByCustomerBookingId(int $customerBookingId): ?string;

    public function getContextByToken(string $token): ?array;

    public function submitReviewByToken(string $token, int $rating, ?string $review): bool;
}
