<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Prompts;

use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use DateTimeImmutable;
use WP_Error;

class GuidedBookingPrompt extends AbstractAmeliaAbility
{
    public function getName(): string
    {
        return 'amelia/guided-booking';
    }

    protected function getLabel(): string
    {
        return __('Guided Appointment Booking', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Step-by-step guided appointment booking workflow: resolves service, employee, customer,' .
            ' and open timeslots, then asks for user confirmation before booking.',
            'ameliabooking'
        );
    }

    protected function getCategory(): string
    {
        return self::CATEGORY_READ;
    }

    /**
     * @return array<string, mixed>
     */
    protected function getMcpMeta(): array
    {
        return array(
            'public' => true,
            'type'   => 'prompt',
        );
    }

    /**
     * @return array<string, mixed>
     */
    protected function getInputSchema(): array
    {
        return array(
            'type'                 => 'object',
            'default'              => array(),
            'properties'           => array(
                'customerQuery' => array(
                    'type'        => 'string',
                    'description' => 'Optional customer name, email, or phone number.',
                ),
                'serviceQuery'  => array(
                    'type'        => 'string',
                    'description' => 'Optional service name or category requested by the customer.',
                ),
                'preferredDate' => array(
                    'type'        => 'string',
                    'description' => 'Optional preferred date in YYYY-MM-DD format.',
                ),
            ),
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
                'description' => array('type' => 'string'),
                'messages'    => array(
                    'type'  => 'array',
                    'items' => array(
                        'type'       => 'object',
                        'properties' => array(
                            'role'    => array('type' => 'string', 'enum' => array('user', 'assistant')),
                            'content' => array(
                                'type'       => 'object',
                                'properties' => array(
                                    'type' => array('type' => 'string', 'enum' => array('text')),
                                    'text' => array('type' => 'string'),
                                ),
                            ),
                        ),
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
        $tz  = wp_timezone();
        $now = new DateTimeImmutable('now', $tz);

        $customerQuery = isset($input['customerQuery']) ? sanitize_text_field(trim(McpDataHelper::toString($input['customerQuery']))) : '';
        $serviceQuery  = isset($input['serviceQuery']) ? sanitize_text_field(trim(McpDataHelper::toString($input['serviceQuery']))) : '';
        $preferredDate = isset($input['preferredDate']) ? sanitize_text_field(trim(McpDataHelper::toString($input['preferredDate']))) : '';

        if ($preferredDate !== '' && McpDataHelper::parseDateTime($preferredDate, 'Y-m-d', $tz) === null) {
            return new WP_Error(
                'amelia_invalid_date',
                __('preferredDate must be in YYYY-MM-DD format.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        $hints = array();
        if ($customerQuery !== '') {
            $hints[] = "- Requested customer: \"{$customerQuery}\"";
        }
        if ($serviceQuery !== '') {
            $hints[] = "- Requested service: \"{$serviceQuery}\"";
        }
        if ($preferredDate !== '') {
            $hints[] = "- Preferred date: {$preferredDate}";
        }
        $hintsBlock = $hints !== array() ? implode("\n", $hints) . "\n\n" : '';

        $isAuthorized = McpPermissions::isAuthorizedAmeliaUser();
        $hasLocations = $isAuthorized ? McpPermissions::canReadLocations() : McpPermissions::isLocationsAvailable();
        $hasExtras    = $isAuthorized ? McpPermissions::canReadExtras() : McpPermissions::isExtrasAvailable();
        $hasCoupons   = $isAuthorized ? McpPermissions::canReadCoupons() : McpPermissions::isCouponsAvailable();
        $canListSvcs  = !$isAuthorized || McpPermissions::canListServices();
        $canReadEmps  = !$isAuthorized || McpPermissions::canReadEmployees();
        $canListCust  = !$isAuthorized || McpPermissions::canListCustomers();
        $canAddCust   = McpPermissions::canWriteCustomers();

        $catalogRefs = array();
        if ($canListSvcs) {
            $catalogRefs[] = '`amelia/list-services`';
        }
        if ($canReadEmps) {
            $catalogRefs[] = '`amelia/list-employees`';
        }
        $catalogFallback = !empty($catalogRefs) ? ' (or call ' . implode(' & ', $catalogRefs) . ')' : '';

        $steps   = array();
        $steps[] = '1. **Resolve Catalog**: '
            . ($canListSvcs ? 'Read resource `amelia://catalog/overview`' . $catalogFallback : 'Identify the requested service')
            . ($hasLocations
                ? ' to identify the exact `serviceId`, price, duration, `locationId`, and eligible `providerId`s.'
                : ' to identify the exact `serviceId`, price, duration, and eligible `providerId`s.');
        $steps[] = '2. **Check Open Slots**: Call `amelia/check-availability` for `serviceId` around the preferred date' .
            ' and present 3-5 convenient open time slots with employee names.';

        if ($canListCust && $canAddCust) {
            $steps[] = '3. **Resolve Customer**: Search `amelia/list-customers` by name/email. If the customer is new,' .
                ' confirm their firstName, lastName, email, and phone before calling `amelia/add-customer`.';
        } elseif ($canListCust) {
            $steps[] = '3. **Resolve Customer**: Search `amelia/list-customers` by name/email to select an existing customer' .
                ' (`amelia/add-customer` is not permitted for this role).';
        } elseif ($canAddCust) {
            $steps[] = '3. **Resolve Customer**: Ask for an existing `customerId`, or confirm firstName, lastName, email,' .
                ' and phone before calling `amelia/add-customer` for a new customer.';
        } else {
            $steps[] = '3. **Resolve Customer**: Ask the user for an existing `customerId`' .
                ' (customer directory and creation tools are not permitted for this role).';
        }

        $stepNum = 4;
        if ($hasExtras || $hasCoupons) {
            if ($hasExtras && $hasCoupons) {
                $steps[] = "{$stepNum}. **Optional Extras & Coupon**: Mention any service extras or ask if a coupon code should be applied.";
            } elseif ($hasExtras) {
                $steps[] = "{$stepNum}. **Optional Extras**: Mention any available service extras.";
            } else {
                $steps[] = "{$stepNum}. **Optional Coupon**: Ask if a promotional coupon code should be applied.";
            }
            $stepNum++;
        }

        $summaryFields = array('Service', 'Employee');
        if ($hasLocations) {
            $summaryFields[] = 'Location';
        }
        $summaryFields[] = 'Customer';
        $summaryFields[] = 'Date & Time';
        $summaryFields[] = 'Price';
        if ($hasCoupons || $hasExtras) {
            $summaryFields[] = 'Coupon/Extras';
        }
        $summaryFields[] = 'Notification preference';

        $steps[] = "{$stepNum}. **Mandatory Final Confirmation**: Present a summary card (" . implode(', ', $summaryFields) . ')' .
            ' and WAIT for explicit user confirmation before calling `amelia/create-appointment`.';

        $text = implode("\n", array_merge(
            array(
                'Help me book an Amelia appointment safely and accurately.',
                'Current site date/time: ' . $now->format('Y-m-d H:i') . ' (' . $tz->getName() . ').',
                '',
                $hintsBlock . 'Follow this exact workflow:',
            ),
            $steps
        ));

        return array(
            'description' => 'Guided Amelia appointment booking workflow',
            'messages'    => array(
                array(
                    'role'    => 'user',
                    'content' => array(
                        'type' => 'text',
                        'text' => $text,
                    ),
                ),
            ),
        );
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canWriteAppointments();
    }
}
