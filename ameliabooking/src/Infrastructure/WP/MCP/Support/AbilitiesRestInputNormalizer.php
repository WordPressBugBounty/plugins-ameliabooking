<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Support;

/**
 * Class AbilitiesRestInputNormalizer
 *
 * Angie's native WP Abilities client runs read-only abilities with GET and sends the input as one
 * JSON-encoded query parameter (`?input={"dates":[...]}`). WordPress core reads that as a string and
 * rejects it with `ability_invalid_input` ("input is not of type object"), so every filtered Amelia
 * read fails over the native bridge. This decodes a JSON object string into an array before core
 * validates the request, only for Amelia's own `/wp-abilities/v1/abilities/amelia/{name}/run` route.
 *
 * @package AmeliaBooking\Infrastructure\WP\MCP\Support
 */
class AbilitiesRestInputNormalizer
{
    private const RUN_ROUTE_PATTERN = '#^/wp-abilities/v1/abilities/amelia/[a-z0-9-]+/run/?$#i';

    /**
     * `rest_pre_dispatch` filter callback. Never short-circuits the request: it returns $result as given.
     *
     * @param mixed             $result
     * @param mixed             $server
     * @param mixed             $request A WP_REST_Request; typed loosely because other filters may pass anything.
     *
     * @return mixed
     */
    public static function normalize($result, $server, $request)
    {
        if (
            !is_object($request) ||
            !method_exists($request, 'get_route') ||
            !method_exists($request, 'get_param') ||
            !method_exists($request, 'set_param')
        ) {
            return $result;
        }

        if (!preg_match(self::RUN_ROUTE_PATTERN, (string)$request->get_route())) {
            return $result;
        }

        $input = $request->get_param('input');

        if (!is_string($input)) {
            return $result;
        }

        $trimmed = trim($input);

        if ($trimmed === '' || $trimmed[0] !== '{') {
            return $result;
        }

        $decoded = json_decode($trimmed, true);

        if (is_array($decoded)) {
            $request->set_param('input', $decoded);
        }

        return $result;
    }
}
