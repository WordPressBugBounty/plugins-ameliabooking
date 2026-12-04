<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace AmeliaBooking\Application\Services\Placeholder;

use Interop\Container\Exception\ContainerException;

/**
 * Class BasicPackagePlaceholderService
 *
 * @package AmeliaBooking\Application\Services\Placeholder
 */
class BasicPackagePlaceholderService extends AbstractPackagePlaceholderService
{
    /**
     * @return array
     *
     * @throws ContainerException
     */
    public function getEntityPlaceholdersDummyData($type): array
    {
        return [];
    }

    /**
     * @param array $entity
     *
     * @param string $subject
     * @param string $body
     * @param int    $userId
     * @return array
     */
    public function reParseContentForProvider($entity, $subject, $body, $userId): array
    {
        return [
            'body'    => '',
            'subject' => '',
        ];
    }
}
