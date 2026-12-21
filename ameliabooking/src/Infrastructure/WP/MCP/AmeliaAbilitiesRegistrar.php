<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP;

use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AmeliaAbilityInterface;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Appointment\CancelBookingAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Appointment\CheckAvailabilityAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Appointment\CreateAppointmentAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Appointment\GetAppointmentAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Appointment\ListAppointmentsAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Appointment\RescheduleAppointmentAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Appointment\UpdateAppointmentStatusAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Category\AddCategoryAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Category\ListCategoriesAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Category\UpdateCategoryAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Coupon\AddCouponAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Coupon\ListCouponsAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Coupon\UpdateCouponStatusAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Customer\AddCustomerAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Customer\GetCustomerAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Customer\ListCustomersAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Customer\UpdateCustomerAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Employee\AddEmployeeAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Employee\GetEmployeeAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Employee\ListEmployeesAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Employee\UpdateEmployeeAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Employee\UpdateEmployeeScheduleAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Employee\UpdateEmployeeStatusAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Event\BookEventAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Event\CreateEventAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Event\GetEventAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Event\ListEventBookingsAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Event\ListEventsAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Event\UpdateEventAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Event\UpdateEventStatusAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Extra\AddExtraAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Extra\ListExtrasAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Extra\UpdateExtraAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Location\AddLocationAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Location\ListLocationsAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Location\UpdateLocationAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Schedule\DeleteBlockTimeAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Schedule\ListBlockTimesAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Schedule\ManageBlockTimeAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Schedule\ManageDayOffAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Schedule\ManageSpecialDayAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Service\AddServiceAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Service\ListServicesAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Service\UpdateServiceAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Service\UpdateServiceStatusAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Settings\GetSettingsAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Settings\ManageCompanyDayOffAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Settings\UpdateCompanySettingsAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Settings\UpdatePaymentSettingsAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Stats\GetDashboardStatsAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Prompts\DailyBriefingPrompt;
use AmeliaBooking\Infrastructure\WP\MCP\Prompts\GuidedBookingPrompt;
use AmeliaBooking\Infrastructure\WP\MCP\Prompts\OnboardBusinessPrompt;
use AmeliaBooking\Infrastructure\WP\MCP\Resources\AppointmentCardAppResource;
use AmeliaBooking\Infrastructure\WP\MCP\Resources\AppointmentsAgendaAppResource;
use AmeliaBooking\Infrastructure\WP\MCP\Resources\AvailabilityPickerAppResource;
use AmeliaBooking\Infrastructure\WP\MCP\Resources\BookingRulesResource;
use AmeliaBooking\Infrastructure\WP\MCP\Resources\CatalogOverviewResource;
use AmeliaBooking\Infrastructure\WP\MCP\Resources\CustomerPreviewAppResource;
use AmeliaBooking\Infrastructure\WP\MCP\Resources\DashboardStatsAppResource;

class AmeliaAbilitiesRegistrar
{
    /**
     * Return all registered Amelia MCP ability instances.
     *
     * @return array<int, AmeliaAbilityInterface>
     */
    public static function getAbilities(): array
    {
        $abilities = array(
            new ListCategoriesAbility(),
            new ListServicesAbility(),
            new ListExtrasAbility(),
            new ListLocationsAbility(),
            new ListEmployeesAbility(),
            new GetEmployeeAbility(),
            new ListCustomersAbility(),
            new GetCustomerAbility(),
            new ListEventsAbility(),
            new GetEventAbility(),
            new ListEventBookingsAbility(),
            new ListAppointmentsAbility(),
            new GetAppointmentAbility(),
            new ListBlockTimesAbility(),
            new ListCouponsAbility(),
            new GetSettingsAbility(),
            new GetDashboardStatsAbility(),
            new CheckAvailabilityAbility(),
            new AddCategoryAbility(),
            new UpdateCategoryAbility(),
            new AddLocationAbility(),
            new UpdateLocationAbility(),
            new AddEmployeeAbility(),
            new UpdateEmployeeAbility(),
            new UpdateEmployeeStatusAbility(),
            new UpdateEmployeeScheduleAbility(),
            new AddServiceAbility(),
            new UpdateServiceAbility(),
            new UpdateServiceStatusAbility(),
            new AddExtraAbility(),
            new UpdateExtraAbility(),
            new AddCustomerAbility(),
            new UpdateCustomerAbility(),
            new AddCouponAbility(),
            new UpdateCouponStatusAbility(),
            new CreateAppointmentAbility(),
            new RescheduleAppointmentAbility(),
            new UpdateAppointmentStatusAbility(),
            new ManageBlockTimeAbility(),
            new DeleteBlockTimeAbility(),
            new ManageDayOffAbility(),
            new ManageSpecialDayAbility(),
            new UpdateCompanySettingsAbility(),
            new UpdatePaymentSettingsAbility(),
            new ManageCompanyDayOffAbility(),
            new CreateEventAbility(),
            new UpdateEventAbility(),
            new UpdateEventStatusAbility(),
            new BookEventAbility(),
            new CancelBookingAbility(),
        );

        $filtered = apply_filters('amelia_mcp_abilities', $abilities);
        if (!is_array($filtered)) {
            return $abilities;
        }

        return array_values(array_filter($filtered, static function ($ability) {
            return $ability instanceof AmeliaAbilityInterface;
        }));
    }

    /**
     * Return ability names exposed as tools on the Amelia MCP server.
     *
     * @return array<int, string>
     */
    public static function getAbilityNames(): array
    {
        $names = array_map(static function (AmeliaAbilityInterface $ability) {
            return $ability->getName();
        }, static::getAbilities());

        $filtered = apply_filters('amelia_mcp_tools', $names);
        if (!is_array($filtered)) {
            return $names;
        }

        return array_values(array_filter($filtered, 'is_string'));
    }

    /**
     * Return all registered Amelia MCP prompt ability instances.
     *
     * @return array<int, AmeliaAbilityInterface>
     */
    public static function getPrompts(): array
    {
        $prompts = array(
            new DailyBriefingPrompt(),
            new GuidedBookingPrompt(),
            new OnboardBusinessPrompt(),
        );

        $filtered = apply_filters('amelia_mcp_prompt_abilities', $prompts);
        if (!is_array($filtered)) {
            return $prompts;
        }

        return array_values(array_filter($filtered, static function ($prompt) {
            return $prompt instanceof AmeliaAbilityInterface;
        }));
    }

    /**
     * Return ability names exposed as prompts on the Amelia MCP server.
     *
     * @return array<int, string>
     */
    public static function getPromptNames(): array
    {
        $names = array_map(static function (AmeliaAbilityInterface $prompt) {
            return $prompt->getName();
        }, static::getPrompts());

        $filtered = apply_filters('amelia_mcp_prompts', $names);
        if (!is_array($filtered)) {
            return $names;
        }

        return array_values(array_filter($filtered, 'is_string'));
    }

    /**
     * Return all registered Amelia MCP resource ability instances.
     *
     * @return array<int, AmeliaAbilityInterface>
     */
    public static function getResources(): array
    {
        $resources = array(
            new BookingRulesResource(),
            new CatalogOverviewResource(),
            new AppointmentsAgendaAppResource(),
            new AppointmentCardAppResource(),
            new AvailabilityPickerAppResource(),
            new CustomerPreviewAppResource(),
            new DashboardStatsAppResource(),
        );

        $filtered = apply_filters('amelia_mcp_resource_abilities', $resources);
        if (!is_array($filtered)) {
            return $resources;
        }

        return array_values(array_filter($filtered, static function ($resource) {
            return $resource instanceof AmeliaAbilityInterface;
        }));
    }

    /**
     * Return ability names exposed as resources on the Amelia MCP server.
     *
     * @return array<int, string>
     */
    public static function getResourceNames(): array
    {
        $names = array_map(static function (AmeliaAbilityInterface $resource) {
            return $resource->getName();
        }, static::getResources());

        $filtered = apply_filters('amelia_mcp_resources', $names);
        if (!is_array($filtered)) {
            return $names;
        }

        return array_values(array_filter($filtered, 'is_string'));
    }

    /**
     * Register Amelia ability categories.
     */
    public static function registerCategories(): void
    {
        if (!class_exists('WP_Ability')) {
            return;
        }

        wp_register_ability_category(AbstractAmeliaAbility::CATEGORY_READ, array(
            'label'       => __('Amelia – Read', 'ameliabooking'),
            'description' => __(
                'Read-only abilities for the Amelia booking system. Canonical workflow: ' .
                '1) amelia/list-categories & amelia/list-services — get category/service IDs and prices; ' .
                '2) amelia/list-locations & amelia/list-employees — get location and provider IDs; ' .
                '3) amelia/check-availability & amelia/list-block-times — inspect open timeslots and blocked windows; ' .
                '4) amelia/list-appointments & amelia/get-appointment (or amelia/list-events & amelia/get-event) — inspect bookings and payments; ' .
                '5) amelia/list-customers & amelia/get-customer (or amelia/add-customer) — resolve customer details; ' .
                'then hand off to an amelia-write ability to complete the action.',
                'ameliabooking'
            ),
        ));

        wp_register_ability_category(AbstractAmeliaAbility::CATEGORY_WRITE, array(
            'label'       => __('Amelia – Write', 'ameliabooking'),
            'description' => __(
                'Write abilities for the Amelia booking system. Always gather required IDs from amelia-read abilities first, ' .
                'then confirm all details with the user before calling a write ability. ' .
                'Available actions: amelia/create-appointment, amelia/reschedule-appointment, ' .
                'amelia/update-appointment-status, amelia/manage-block-time, amelia/delete-block-time, ' .
                'amelia/book-event, amelia/add-category, amelia/add-location, amelia/add-employee, ' .
                'amelia/update-employee-status, amelia/add-service, amelia/add-customer, amelia/update-customer, ' .
                'amelia/add-coupon, amelia/update-coupon-status, amelia/create-event, amelia/update-event-status, amelia/cancel-booking.',
                'ameliabooking'
            ),
        ));
    }

    /**
     * Register all Amelia abilities (tools, resources, and prompts).
     */
    public static function registerAbilities(): void
    {
        if (!class_exists('WP_Ability')) {
            return;
        }

        $all = array_merge(static::getAbilities(), static::getResources(), static::getPrompts());
        foreach ($all as $ability) {
            wp_register_ability($ability->getName(), $ability->getDefinition());
        }
    }
}
