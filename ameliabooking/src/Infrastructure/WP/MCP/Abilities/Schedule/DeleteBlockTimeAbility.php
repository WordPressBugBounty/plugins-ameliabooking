<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Abilities\Schedule;

use AmeliaBooking\Application\Controller\Calendar\DeleteBlockTimeController;
use AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException;
use AmeliaBooking\Infrastructure\Common\Exceptions\NotFoundException;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use WP_Error;

class DeleteBlockTimeAbility extends AbstractAmeliaAbility
{
    public function getName(): string
    {
        return 'amelia/delete-block-time';
    }

    protected function getLabel(): string
    {
        return __('Delete Block Time', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Use when the user wants to remove or delete a blocked time window from the calendar.' .
            ' Use amelia/list-block-times first to find blockTimeId, and ALWAYS ask the user explicitly to confirm deletion before calling.',
            'ameliabooking'
        );
    }

    protected function getCategory(): string
    {
        return self::CATEGORY_WRITE;
    }

    protected function isDestructive(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    protected function getInputSchema(): array
    {
        return array(
            'type'                 => 'object',
            'properties'           => array(
                'blockTimeId' => array(
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'description' => 'BlockTime ID to delete (required). Confirm with the user before submitting.',
                ),
            ),
            'required'             => array('blockTimeId'),
            'additionalProperties' => false,
        );
    }

    /**
     * @return array<string, mixed>
     */
    protected function getOutputSchema(): array
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'deleted'   => array('type' => 'boolean'),
                'blockTime' => array(
                    'type'       => array('object', 'null'),
                    'properties' => array(
                        'id'            => array('type' => 'integer'),
                        'name'          => array('type' => 'string'),
                        'employeeId'    => array('type' => array('integer', 'null')),
                        'startDateTime' => array('type' => 'string'),
                        'endDateTime'   => array('type' => 'string'),
                    ),
                ),
            ),
        );
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|WP_Error
     */
    public function execute(array $input)
    {
        $blockTimeId = isset($input['blockTimeId']) ? McpDataHelper::toInt($input['blockTimeId']) : 0;
        if ($blockTimeId <= 0) {
            return new WP_Error(
                'amelia_invalid_request',
                __('Valid blockTimeId (>0) is required.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        try {
            McpApplicationInvoker::getContainer()
                ->get('domain.schedule.dayOff.repository')
                ->getBlockTimeById($blockTimeId);
        } catch (InvalidArgumentException | NotFoundException $e) {
            return new WP_Error(
                'amelia_not_found',
                sprintf(
                    /* translators: %d: block time ID */
                    __('Block time ID %d not found. Use amelia/list-block-times to find valid IDs.', 'ameliabooking'),
                    $blockTimeId
                ),
                array('status' => 404)
            );
        }

        $data = McpApplicationInvoker::invoke(
            DeleteBlockTimeController::class,
            array(),
            array('id' => $blockTimeId)
        );

        if ($data instanceof WP_Error) {
            return $data;
        }

        $data      = is_array($data) ? $data : array();
        $blockTime = null;
        if (isset($data['blockTime']) && is_array($data['blockTime'])) {
            $raw       = $data['blockTime'];
            $blockTime = array(
                'id'            => isset($raw['id']) ? McpDataHelper::toInt($raw['id'], $blockTimeId) : $blockTimeId,
                'name'          => isset($raw['name']) ? McpDataHelper::toString($raw['name']) : '',
                'employeeId'    => isset($raw['userId']) ? McpDataHelper::toNullableId($raw['userId']) : null,
                'startDateTime' => isset($raw['startDate']) ? McpDataHelper::toString($raw['startDate']) : '',
                'endDateTime'   => isset($raw['endDate']) ? McpDataHelper::toString($raw['endDate']) : '',
            );
        }

        return array(
            'deleted'   => true,
            'blockTime' => $blockTime,
        );
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canManageBlockTime();
    }
}
