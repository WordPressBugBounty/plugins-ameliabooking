<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Resources;

use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpAppLocales;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use WP_Error;

abstract class AbstractAmeliaAppResource extends AbstractAmeliaAbility
{
    public const URI = '';

    public const HTML_FILE = '';

    public const INVOKING_STATUS = '';

    public const INVOKED_STATUS = '';

    public const MIME_TYPE = 'text/html;profile=mcp-app';

    /** @var array<string, string> */
    private static $bundleHashCache = array();

    protected function getUri(): string
    {
        return static::resolvedUri();
    }

    abstract protected function getHtmlFileName(): string;

    /**
     * Resolve the cache-busted `ui://` resource URI using a short content hash of the HTML bundle
     * combined with the active user's injected permission flags so MCP hosts refresh cached views
     * whenever the plugin bundle or the user's effective role capabilities change.
     */
    public static function resolvedUri(?string $baseUri = null): string
    {
        if ($baseUri !== null) {
            return $baseUri;
        }

        $uri      = static::URI;
        $htmlFile = static::HTML_FILE;
        if ($uri === '' || $htmlFile === '') {
            return $uri;
        }

        if (!isset(self::$bundleHashCache[$htmlFile])) {
            $path = dirname(__DIR__) . '/Apps/' . $htmlFile;
            $md5  = is_readable($path) ? md5_file($path) : false;
            self::$bundleHashCache[$htmlFile] = is_string($md5)
                ? substr($md5, 0, 8)
                : '';
        }

        $hash = self::$bundleHashCache[$htmlFile];
        if ($hash === '') {
            return $uri;
        }

        $permBits = '';
        foreach (static::buildAppPermissions() as $allowed) {
            $permBits .= $allowed ? '1' : '0';
        }

        $version = substr(md5($hash . '|' . $permBits), 0, 8);

        return $uri . '?v=' . $version;
    }

    /**
     * Build standard SEP-1865 MCP App + ChatGPT Apps SDK `_meta` payload for tools pointing to a `ui://` resource.
     *
     * @return array<string, mixed>
     */
    public static function toolMeta(
        ?string $resourceUri = null,
        ?string $invoking = null,
        ?string $invoked = null
    ): array {
        $uri          = static::resolvedUri($resourceUri);
        $invokingText = $invoking !== null ? $invoking : static::INVOKING_STATUS;
        $invokedText  = $invoked !== null ? $invoked : static::INVOKED_STATUS;

        $meta = array(
            'ui'                      => array(
                'resourceUri' => $uri,
            ),
            'ui/resourceUri'          => $uri,
            'openai/outputTemplate'   => $uri,
            'openai/widgetAccessible' => true,
        );

        if ($invokingText !== '') {
            $meta['openai/toolInvocation/invoking'] = $invokingText;
        }
        if ($invokedText !== '') {
            $meta['openai/toolInvocation/invoked'] = $invokedText;
        }

        return array(
            'public' => true,
            '_meta'  => $meta,
        );
    }

    /**
     * Optional `language` input schema property for MCP-App-backed abilities so the model
     * can match the interactive view's labels and date formatting to the user's chat language.
     *
     * @return array<string, string>
     */
    public static function languageSchemaProperty(): array
    {
        return array(
            'type'        => 'string',
            'pattern'     => '^[A-Za-z]{2,3}([-_][A-Za-z0-9]{2,8})*$',
            'description' => 'Language the user is writing in, as a BCP 47 tag (e.g. "sr", "de", "es", "fr", "en").'
                . ' Sets the language of the interactive Amelia view only; pass it whenever the user writes in a language other than English.',
        );
    }

    protected function getCategory(): string
    {
        return self::CATEGORY_READ;
    }

    /**
     * @return array<string, mixed>
     */
    protected function getAnnotations(): array
    {
        return array(
            'audience' => array('user'),
            'priority' => 0.5,
        );
    }

    /**
     * @return array<string, mixed>
     */
    protected function getMcpMeta(): array
    {
        $mimeType      = self::MIME_TYPE;
        $validatorCall = array('WP\\MCP\\Domain\\Utils\\McpValidator', 'validate_mime_type');
        // Older wordpress/mcp-adapter versions (< 0.7) reject MIME parameters in validate_mime_type().
        if (is_callable($validatorCall) && !call_user_func($validatorCall, self::MIME_TYPE)) {
            $mimeType = 'text/html';
        }

        return array(
            'public'   => true,
            'type'     => 'resource',
            'uri'      => $this->getUri(),
            'mimeType' => $mimeType,
            '_meta'    => $this->getResourceContentMeta(),
        );
    }

    /**
     * Resource-level `_meta` emitted on both `resources/list` and `resources/read` items.
     *
     * @return array<string, mixed>
     */
    protected function getResourceContentMeta(): array
    {
        return array(
            'ui'                         => array(
                'prefersBorder' => false,
            ),
            'openai/widgetPrefersBorder' => false,
            'openai/widgetDescription'   => $this->getDescription(),
        );
    }

    /**
     * @return array<string, mixed>
     */
    protected function getInputSchema(): array
    {
        return array();
    }

    /**
     * @return array<string, mixed>
     */
    protected function getOutputSchema(): array
    {
        return array(
            'type'  => 'array',
            'items' => array(
                'type'       => 'object',
                'properties' => array(
                    'uri'      => array('type' => 'string'),
                    'mimeType' => array('type' => 'string'),
                    'text'     => array('type' => 'string'),
                    '_meta'    => array('type' => 'object'),
                ),
            ),
        );
    }

    /**
     * @param array<string, mixed> $input
     * @return array<int, array{uri: string, mimeType: string, text: string, _meta: array<string, mixed>}>|WP_Error
     */
    public function execute(array $input)
    {
        $htmlPath = dirname(__DIR__) . '/Apps/' . $this->getHtmlFileName();
        if (!is_readable($htmlPath)) {
            return new WP_Error(
                'amelia_mcp_app_missing',
                sprintf(
                    /* translators: %s: MCP App label */
                    __('%s bundle could not be loaded.', 'ameliabooking'),
                    $this->getLabel()
                ),
                array('status' => 500)
            );
        }

        $html = file_get_contents($htmlPath);
        if (!is_string($html) || $html === '') {
            return new WP_Error(
                'amelia_mcp_app_empty',
                sprintf(
                    /* translators: %s: MCP App label */
                    __('%s bundle is empty.', 'ameliabooking'),
                    $this->getLabel()
                ),
                array('status' => 500)
            );
        }

        $jsonFlags   = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
        $encodedI18n = wp_json_encode($this->getTranslations(), $jsonFlags);
        if (is_string($encodedI18n)) {
            $html = str_replace('/*__AMELIA_I18N__*/{}', $encodedI18n, $html);
        }

        $encodedLocales = wp_json_encode(
            McpAppLocales::getDictionaries(
                function (): array {
                    return $this->getTranslations();
                }
            ),
            $jsonFlags
        );
        if (is_string($encodedLocales)) {
            $html = str_replace('/*__AMELIA_LOCALES__*/{}', $encodedLocales, $html);
        }

        $encodedCurrency = wp_json_encode(McpDataHelper::getCurrencyConfig(), $jsonFlags);
        if (is_string($encodedCurrency)) {
            $html = str_replace('/*__AMELIA_CURRENCY__*/{}', $encodedCurrency, $html);
        }

        $encodedPerms = wp_json_encode($this->getAppPermissions(), $jsonFlags);
        if (is_string($encodedPerms)) {
            $html = str_replace('/*__AMELIA_PERMISSIONS__*/{}', $encodedPerms, $html);
        }

        return array(
            array(
                'uri'      => $this->getUri(),
                'mimeType' => self::MIME_TYPE,
                'text'     => $html,
                '_meta'    => $this->getResourceContentMeta(),
            ),
        );
    }

    /**
     * Current user capability flags injected into MCP App HTML bundles so views hide
     * mutation buttons and detail requests that the user's role is not allowed to invoke.
     *
     * @return array<string, bool>
     */
    public static function buildAppPermissions(): array
    {
        return array(
            'canReadAppointments'        => McpPermissions::canReadAppointments(),
            'canWriteAppointments'       => McpPermissions::canWriteAppointments(),
            'canRescheduleAppointments'  => McpPermissions::canRescheduleAppointments(),
            'canUpdateAppointmentStatus' => McpPermissions::canUpdateAppointmentStatus(),
            'canCancelBookings'          => McpPermissions::canCancelBookings(),
            'canCheckAvailability'       => McpPermissions::canCheckAvailability(),
            'canListCustomers'           => McpPermissions::canListCustomers(),
            'canReadCustomerDetails'     => McpPermissions::canReadCustomerDetails(),
            'canWriteCustomers'          => McpPermissions::canWriteCustomers(),
            'canReadLocations'           => McpPermissions::canReadLocations(),
        );
    }

    /**
     * @return array<string, bool>
     */
    protected function getAppPermissions(): array
    {
        return static::buildAppPermissions();
    }

    /**
     * Resolve the active WordPress locale as a BCP 47 tag (e.g. "de_DE_formal" -> "de-DE").
     */
    public static function resolveBcp47Locale(?string $rawLocale = null): string
    {
        if ($rawLocale === null) {
            if (function_exists('determine_locale')) {
                $rawLocale = (string) determine_locale();
            } elseif (function_exists('get_locale')) {
                $rawLocale = (string) get_locale();
            } else {
                $rawLocale = '';
            }
        }

        if (preg_match('/^([a-z]{2,3})(?:[_-]([A-Za-z0-9]{2,4}))?/i', trim($rawLocale), $matches)) {
            $lang = strtolower($matches[1]);
            if (!empty($matches[2])) {
                $subtag = strlen($matches[2]) === 4
                    ? ucfirst(strtolower($matches[2]))
                    : strtoupper($matches[2]);
                return $lang . '-' . $subtag;
            }

            return $lang;
        }

        return '';
    }

    /**
     * Translatable UI strings injected into Amelia MCP App HTML bundles.
     *
     * @return array<string, string>
     */
    protected function getTranslations(): array
    {
        return array(
            '__locale'                => self::resolveBcp47Locale(),
            'loadingAppointments'     => __('Loading appointments…', 'ameliabooking'),
            'loadingAppointment'      => __('Loading appointment…', 'ameliabooking'),
            'checkingSlots'           => __('Checking available slots…', 'ameliabooking'),
            'loadingCustomers'        => __('Loading customers…', 'ameliabooking'),
            'appointmentsTitle'       => __('Amelia Appointments', 'ameliabooking'),
            'shown'                   => __('shown', 'ameliabooking'),
            'list'                    => __('List', 'ameliabooking'),
            'day'                     => __('Day', 'ameliabooking'),
            'time'                    => __('Time', 'ameliabooking'),
            'all'                     => __('All', 'ameliabooking'),
            'approved'                => __('Approved', 'ameliabooking'),
            'pending'                 => __('Pending', 'ameliabooking'),
            'canceled'                => __('Canceled', 'ameliabooking'),
            'rejected'                => __('Rejected', 'ameliabooking'),
            'noShow'                  => __('No-show', 'ameliabooking'),
            'waiting'                 => __('Waiting', 'ameliabooking'),
            'filterAppointments'      => __('Filter by #ID, service, notes…', 'ameliabooking'),
            'noMatchingAppointments'  => __('No appointments match the current filter.', 'ameliabooking'),
            'noAppointmentsPeriod'    => __('No appointments found for this period.', 'ameliabooking'),
            'noAppointmentDetails'    => __('No appointment details returned.', 'ameliabooking'),
            'approve'                 => __('Approve', 'ameliabooking'),
            'reschedule'              => __('Reschedule', 'ameliabooking'),
            'cancel'                  => __('Cancel', 'ameliabooking'),
            'confirmCancel'           => __('Confirm cancel?', 'ameliabooking'),
            'saving'                  => __('Saving…', 'ameliabooking'),
            'working'                 => __('Working…', 'ameliabooking'),
            'sending'                 => __('Sending…', 'ameliabooking'),
            'back'                    => __('Back', 'ameliabooking'),
            'close'                   => __('Close', 'ameliabooking'),
            'employee'                => __('Employee', 'ameliabooking'),
            'pickEmployee'            => __('Pick employee', 'ameliabooking'),
            'availableEmployees'      => __('Available employees', 'ameliabooking'),
            'customer'                => __('Customer', 'ameliabooking'),
            'findCustomer'            => __('Customer', 'ameliabooking'),
            'searchCustomer'          => __('Search customer by name or email…', 'ameliabooking'),
            'location'                => __('Location', 'ameliabooking'),
            'price'                   => __('Price', 'ameliabooking'),
            'payment'                 => __('Payment', 'ameliabooking'),
            'allPayments'             => __('All payments', 'ameliabooking'),
            'paid'                    => __('Paid', 'ameliabooking'),
            'unpaid'                  => __('Unpaid', 'ameliabooking'),
            'partiallyPaid'           => __('Partially paid', 'ameliabooking'),
            'refunded'                => __('Refunded', 'ameliabooking'),
            'dueAmountLabel'          => __('{amount} due', 'ameliabooking'),
            'note'                    => __('Note', 'ameliabooking'),
            'service'                 => __('Service', 'ameliabooking'),
            'provider'                => __('Provider', 'ameliabooking'),
            'appointment'             => __('Appointment', 'ameliabooking'),
            'event'                   => __('Event', 'ameliabooking'),
            'guests'                  => __('guest(s)', 'ameliabooking'),
            'statusUpdated'           => __('Appointment #{id} marked as {status}.', 'ameliabooking'),
            'statusUpdateFailed'      => __('Failed to update status.', 'ameliabooking'),
            'messageSendFailed'       => __('Unable to send message.', 'ameliabooking'),
            'availableTimeSlots'      => __('Available Time Slots', 'ameliabooking'),
            'pickNewTime'             => __('Pick a new time', 'ameliabooking'),
            'prevDays'                => __('Earlier', 'ameliabooking'),
            'nextDays'                => __('Next days', 'ameliabooking'),
            'slots'                   => __('slots', 'ameliabooking'),
            'min'                     => __('min', 'ameliabooking'),
            'open'                    => __('open', 'ameliabooking'),
            'staff'                   => __('staff', 'ameliabooking'),
            'reschedulingId'          => __('Rescheduling #{id}', 'ameliabooking'),
            'noOpenSlots'             => __('No open slots found for the selected service and date range.', 'ameliabooking'),
            'readyToBook'             => __('Ready to book', 'ameliabooking'),
            'at'                      => __('at', 'ameliabooking'),
            'bookThisSlot'            => __('Book this slot', 'ameliabooking'),
            'askAssistant'            => __('Finish in chat', 'ameliabooking'),
            'confirmBooking'          => __('Confirm booking', 'ameliabooking'),
            'confirmBookingPrompt'    => __('Confirm booking on {date} at {time}?', 'ameliabooking'),
            'rescheduleToSlot'        => __('Reschedule to this slot', 'ameliabooking'),
            'moveToTime'              => __('Move to {datetime}', 'ameliabooking'),
            'confirmReschedule'       => __('Confirm reschedule', 'ameliabooking'),
            'confirmReschedulePrompt' => __('Move appointment #{id} to {date} at {time}?', 'ameliabooking'),
            'copySlotDetails'         => __('Copy slot details', 'ameliabooking'),
            'sentSlotToChat'          => __('Sent slot selection to chat.', 'ameliabooking'),
            'copiedSlotDetails'       => __('Slot details copied to clipboard.', 'ameliabooking'),
            'rescheduledToast'        => __('Appointment #{id} rescheduled to {datetime}.', 'ameliabooking'),
            'bookedToast'             => __('Booked appointment{id} for {datetime}.', 'ameliabooking'),
            'actionFailed'            => __('Action failed.', 'ameliabooking'),
            'requestCancelled'        => __('Request was cancelled.', 'ameliabooking'),
            'requestTimedOut'         => __('Request timed out. Status may have changed — refreshing.', 'ameliabooking'),
            'customersTitle'          => __('Amelia Customers', 'ameliabooking'),
            'filterCustomers'         => __('Filter customers…', 'ameliabooking'),
            'noMatchingCustomers'     => __('No customers match your filter.', 'ameliabooking'),
            'noCustomersFound'        => __('No customers found.', 'ameliabooking'),
            'select'                  => __('Select', 'ameliabooking'),
            'appointments'            => __('Appointments', 'ameliabooking'),
            'bookAppointment'         => __('Book appointment', 'ameliabooking'),
            'totalBookings'           => __('Total bookings', 'ameliabooking'),
            'lastBooking'             => __('Last booking', 'ameliabooking'),
            'dob'                     => __('DOB', 'ameliabooking'),
            'selectedCustomerToast'   => __('Selected {name}.', 'ameliabooking'),
            'selectedForBookingToast' => __('Selected {name} for booking.', 'ameliabooking'),
            'requestedApptsToast'     => __('Requested appointments for {name}.', 'ameliabooking'),
            'inactive30'              => __('Inactive 30d+', 'ameliabooking'),
            'inactive60'              => __('Inactive 60d+', 'ameliabooking'),
            'inactive90'              => __('Inactive 90d+', 'ameliabooking'),
            'noShows1'                => __('No-shows 1+', 'ameliabooking'),
            'noShows2'                => __('No-shows 2+', 'ameliabooking'),
            'daysAgo'                 => __('{days}d ago', 'ameliabooking'),
            'today'                   => __('Today', 'ameliabooking'),
            'upcomingVisit'           => __('Upcoming visit', 'ameliabooking'),
            'neverBooked'             => __('No visits yet', 'ameliabooking'),
            'bookingsCount'           => __('{count} bookings', 'ameliabooking'),
            'noShowBadge'             => __('No-show ×{count}', 'ameliabooking'),
            'loadingStats'            => __('Loading performance report…', 'ameliabooking'),
            'dashboardTitle'          => __('Amelia Performance', 'ameliabooking'),
            'last7Days'               => __('7d', 'ameliabooking'),
            'last30Days'              => __('30d', 'ameliabooking'),
            'last90Days'              => __('90d', 'ameliabooking'),
            'totalRevenue'            => __('Total revenue', 'ameliabooking'),
            'approvedBookings'        => __('Approved bookings', 'ameliabooking'),
            'occupancyRate'           => __('Occupancy', 'ameliabooking'),
            'customersMix'            => __('New / Returning', 'ameliabooking'),
            'vsPrevPeriod'            => __('vs prev. period', 'ameliabooking'),
            'topServices'             => __('Top Services', 'ameliabooking'),
            'topEmployees'            => __('Top Employees', 'ameliabooking'),
            'topEvents'               => __('Top Events', 'ameliabooking'),
            'noStatsActivity'         => __('No bookings or revenue recorded in this period.', 'ameliabooking'),
            'attendees'               => __('attendees', 'ameliabooking'),
            'hoursOccupied'           => __('{hours}h occupied', 'ameliabooking'),
            'newCustomer'             => __('+ New customer', 'ameliabooking'),
            'createCustomer'          => __('Create customer', 'ameliabooking'),
            'firstName'               => __('First name', 'ameliabooking'),
            'lastName'                => __('Last name', 'ameliabooking'),
            'email'                   => __('Email', 'ameliabooking'),
            'phone'                   => __('Phone (optional)', 'ameliabooking'),
            'customerRequiredFields'  => __('First name, last name, and a valid email are required.', 'ameliabooking'),
            'customerCreatedToast'    => __('Created customer {name}.', 'ameliabooking'),
            'allLocations'            => __('All locations', 'ameliabooking'),
            'guestsCount'             => __('Guests', 'ameliabooking'),
            'maxGuestsHint'           => __('max {max}', 'ameliabooking'),
            'dailyTrend'              => __('Daily trend', 'ameliabooking'),
            'revenueShort'            => __('Revenue', 'ameliabooking'),
            'bookingsShort'           => __('Bookings', 'ameliabooking'),
            'details'                 => __('Details', 'ameliabooking'),
            'loadingDetails'          => __('Loading details…', 'ameliabooking'),
        );
    }
}
