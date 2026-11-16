<?php

namespace AmeliaBooking\Infrastructure\WP\UserService;

/**
 * Class UserAvatar
 *
 * @package AmeliaBooking\Infrastructure\WP\UserService
 */
class UserAvatar
{
    /**
     * @param int $wpUserId
     *
     * @return mixed
     */
    public function getAvatar($wpUserId)
    {
        return get_avatar_url($wpUserId);
    }

    /**
     * Prime the WordPress user cache for a batch of IDs.
     *
     * get_avatar_url() resolves a user ID through get_user_by(), which is one query per
     * call when the cache is cold. Priming up front turns a list of N avatars into a
     * single query instead of N.
     *
     * @param array $wpUserIds
     *
     * @return void
     */
    public function primeCache(array $wpUserIds): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $wpUserIds))));

        if ($ids) {
            cache_users($ids);
        }
    }
}
