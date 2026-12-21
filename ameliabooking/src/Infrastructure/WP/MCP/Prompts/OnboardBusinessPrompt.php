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

class OnboardBusinessPrompt extends AbstractAmeliaAbility
{
    public function getName(): string
    {
        return 'amelia/onboard-business';
    }

    protected function getLabel(): string
    {
        return __('Onboard Business Catalog & Team', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Guided setup wizard for configuring an Amelia business from scratch or expanding an existing catalog' .
            ' in dependency-safe order using the features available in your active Amelia plan.',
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
                'businessType'        => array(
                    'type'        => 'string',
                    'description' => 'Type of business (e.g. "barbershop", "dental clinic", "yoga studio", "consulting").',
                ),
                'businessDescription' => array(
                    'type'        => 'string',
                    'description' => 'Optional description of locations, staff members, working hours, and services/prices.',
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
     * @return array<string, mixed>
     */
    public function execute(array $input): array
    {
        $businessType        = isset($input['businessType']) ? sanitize_text_field(trim(McpDataHelper::toString($input['businessType']))) : '';
        $businessDescription = isset($input['businessDescription'])
            ? sanitize_textarea_field(trim(McpDataHelper::toString($input['businessDescription'])))
            : '';

        $contextLines = array();
        if ($businessType !== '') {
            $contextLines[] = "Business type: {$businessType}";
        }
        if ($businessDescription !== '') {
            $contextLines[] = "Business details provided: {$businessDescription}";
        }
        $contextBlock = $contextLines !== array() ? implode("\n", $contextLines) . "\n\n" : '';

        $isAuthorized      = McpPermissions::isAuthorizedAmeliaUser();
        $canWriteLocations = McpPermissions::canWriteLocations();
        $canAddEmployee    = McpPermissions::canAddEmployee();
        $canReadEmployees  = !$isAuthorized || McpPermissions::canReadEmployees();
        $canWriteExtras    = McpPermissions::canWriteExtras();
        $canWriteCoupons   = McpPermissions::canWriteCoupons();

        $planItems   = array('   - Categories (names & colors)');
        $execSteps   = array('   - `amelia/add-category` -> capture `categoryId`s');

        if ($canWriteLocations) {
            $planItems[] = '   - Locations (names, addresses, phones)';
            $execSteps[] = '   - `amelia/add-location` -> capture `locationId`s';
        }

        if ($canAddEmployee) {
            $planItems[] = $canWriteLocations
                ? '   - Employees (firstName, lastName, email, assigned location, and working hours — inheriting company schedule unless specified)'
                : '   - Employee(s) (firstName, lastName, email, and working hours — inheriting company schedule unless specified)';
            $execSteps[] = $canWriteLocations
                ? '   - `amelia/add-employee` (passing `locationId` and optional `workSchedule`) -> capture `employeeId`s'
                : '   - `amelia/add-employee` (passing optional `workSchedule`) -> capture `employeeId`s';
        } else {
            $empLookupHint = $canReadEmployees
                ? '`amelia://catalog/overview` or `amelia/list-employees`'
                : '`amelia://catalog/overview`';
            $planItems[]   = "   - Existing Employee (use the active employee ID from {$empLookupHint})";
        }

        $planItems[] = McpPermissions::isStarterAvailable()
            ? '   - Services (name, category, duration in seconds, price, maxCapacity, and assigned employee(s))'
            : '   - Services (name, category, duration in seconds, price, and assigned employee)';
        $execSteps[] = '   - `amelia/add-service` (passing `categoryId` and `providers: [employeeIds]`' .
            ' — remember `add-service` requires at least one provider ID!)';

        if ($canWriteExtras) {
            $planItems[] = '   - Optional service extras (name, price, duration, maxQuantity, serviceId)';
            $execSteps[] = '   - Optional `amelia/add-extra`';
        }

        if ($canWriteCoupons) {
            $planItems[] = '   - Optional launch coupon (code, percentage/fixed discount, limit)';
            $execSteps[] = '   - Optional `amelia/add-coupon`';
        }

        $text = implode("\n", array_merge(
            array(
                'Help me configure our Amelia booking catalog and staff setup cleanly without duplicates.',
                '',
                $contextBlock . 'Follow this strict dependency-safe onboarding sequence:',
                '1. **Inspect Current Setup First**: Read `amelia://catalog/overview` and `amelia://settings/booking-rules`' .
                    ' to see existing catalog entities, currency, and company working hours.',
                '2. **Draft & Confirm Plan**: Propose a clear setup table covering:',
            ),
            $planItems,
            array(
                '   Wait for explicit user approval before creating anything!',
                '3. **Execute in Dependency Order (only after confirmation)**:',
            ),
            $execSteps,
            array(
                '4. **Verify**: Call `amelia/check-availability` on one newly created service to verify bookable slots are live.',
            )
        ));

        return array(
            'description' => 'Guided Amelia business onboarding workflow',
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
        return McpPermissions::canOnboardBusiness();
    }
}
