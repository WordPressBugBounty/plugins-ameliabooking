<?php

namespace AmeliaBooking\Infrastructure\Repository\Booking\Appointment;

use AmeliaBooking\Domain\Collection\Collection;
use AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException;
use AmeliaBooking\Domain\Entity\Bookable\Service\Service;
use AmeliaBooking\Domain\Entity\Booking\Appointment\Appointment;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Domain\Factory\Booking\Appointment\AppointmentFactory;
use AmeliaBooking\Domain\Factory\Booking\Appointment\CustomerBookingFactory;
use AmeliaBooking\Domain\Repository\Booking\Appointment\AppointmentRepositoryInterface;
use AmeliaBooking\Domain\Services\DateTime\DateTimeService;
use AmeliaBooking\Infrastructure\Common\LikeSearchHelper;
use AmeliaBooking\Infrastructure\Common\Exceptions\QueryExecutionException;
use AmeliaBooking\Infrastructure\Connection;
use AmeliaBooking\Infrastructure\DB\WPDB\Statement;
use AmeliaBooking\Infrastructure\Repository\AbstractRepository;
use AmeliaBooking\Infrastructure\WP\InstallActions\DB\Location\LocationsTable;
use AmeliaBooking\Infrastructure\WP\InstallActions\DB\Tag\TagsToEntitiesTable;
use AmeliaBooking\Domain\ValueObjects\String\BookingStatus;

/**
 * Class AppointmentRepository
 *
 * @package AmeliaBooking\Infrastructure\Repository\Booking\Appointment
 */
class AppointmentRepository extends AbstractRepository implements AppointmentRepositoryInterface
{
    public const FACTORY = AppointmentFactory::class;

    /** @var string */
    protected $servicesTable;

    /** @var string */
    protected $bookingsTable;

    /** @var string */
    protected $customerBookingsExtrasTable;

    /** @var string */
    protected $extrasTable;

    /** @var string */
    protected $usersTable;

    /** @var string */
    protected $paymentsTable;

    /** @var string */
    protected $couponsTable;

    /** @var string */
    protected $providersLocationTable;

    /** @var string */
    protected $providerServicesTable;

    /** @var string */
    protected $packagesCustomersTable;

    /** @var string */
    protected $packagesCustomersServicesTable;

    /**
     * @param Connection $connection
     * @param string     $table
     * @param string     $servicesTable
     * @param string     $bookingsTable
     * @param string     $customerBookingsExtrasTable
     * @param string     $extrasTable
     * @param string     $usersTable
     * @param string     $paymentsTable
     * @param string     $couponsTable
     * @param string     $providersLocationTable
     * @param string     $providerServicesTable
     * @param string     $packagesCustomersTable
     * @param string     $packagesCustomersServicesTable
     */
    public function __construct(
        Connection $connection,
        $table,
        $servicesTable,
        $bookingsTable,
        $customerBookingsExtrasTable,
        $extrasTable,
        $usersTable,
        $paymentsTable,
        $couponsTable,
        $providersLocationTable,
        $providerServicesTable,
        $packagesCustomersTable,
        $packagesCustomersServicesTable
    ) {
        parent::__construct($connection, $table);

        $this->servicesTable = $servicesTable;
        $this->bookingsTable = $bookingsTable;
        $this->customerBookingsExtrasTable = $customerBookingsExtrasTable;
        $this->extrasTable   = $extrasTable;
        $this->usersTable    = $usersTable;
        $this->paymentsTable = $paymentsTable;
        $this->couponsTable  = $couponsTable;
        $this->providersLocationTable         = $providersLocationTable;
        $this->providerServicesTable          = $providerServicesTable;
        $this->packagesCustomersTable         = $packagesCustomersTable;
        $this->packagesCustomersServicesTable = $packagesCustomersServicesTable;
    }

    /**
     * @param int   $id
     * @param array $criteria
     *
     * @return Appointment
     * @throws QueryExecutionException
     */
    public function getById($id, $criteria = []): Appointment
    {
        $locationsTable = LocationsTable::getTableName();

        $servicesFields = ',
                    s.id AS service_id,
                    s.name AS service_name,
                    s.color AS service_color,
                    s.price AS service_price,
                    s.timeBefore AS service_timeBefore,
                    s.timeAfter AS service_timeAfter,
                    s.aggregatedPrice AS service_aggregatedPrice,
                    s.pictureFullPath AS service_pictureFullPath,
                    s.pictureThumbPath AS service_pictureThumbPath,
                    s.categoryId AS service_categoryId';

        $servicesJoin = "LEFT JOIN {$this->servicesTable} s ON s.id = a.serviceId";

        if (!empty($criteria['skipServices'])) {
            $servicesFields = '';

            $servicesJoin = '';
        }

        $providersFields = ',
                    pu.id AS provider_id,
                    pu.firstname AS provider_firstName,
                    pu.lastname AS provider_lastName,
                    pu.email AS provider_email,
                    pu.pictureFullPath AS provider_pictureFullPath,
                    pu.pictureThumbPath AS provider_pictureThumbPath,
                    pu.zoomUserId AS provider_zoomUserId';

        $providersJoin = "LEFT JOIN {$this->usersTable} pu ON pu.id = a.providerId";

        if (!empty($criteria['skipProviders'])) {
            $providersFields = '';

            $providersJoin = '';
        }

        $customersFields = ',
                    cu.id AS customer_id,
                    cu.firstname AS customer_firstName,
                    cu.lastname AS customer_lastName,
                    cu.email AS customer_email,
                    cu.note AS customer_note,
                    cu.phone AS customer_phone,
                    cu.countryPhoneIso AS customer_countryPhoneIso,
                    cu.gender AS customer_gender,
                    cu.status AS customer_status,
                    cu.birthday AS customer_birthday,
                    bu.id AS bookedBy_id,
                    bu.firstName AS bookedBy_firstName,
                    bu.lastName AS bookedBy_lastName,
                    bu.email AS bookedBy_email,
                    bu.phone AS bookedBy_phone';

        $customersJoin = "LEFT JOIN {$this->usersTable} cu ON cu.id = cb.customerId
                LEFT JOIN {$this->usersTable} bu ON bu.id = cb.bookedById";

        if (!empty($criteria['skipCustomers'])) {
            $customersFields = '';

            $customersJoin = '';
        }

        $locationsFields = ',
                    l.id AS location_id,
                    l.name AS location_name';

        $locationsJoin = "LEFT JOIN {$locationsTable} l ON l.id = a.locationId";

        if (!empty($criteria['skipLocations'])) {
            $locationsFields = '';

            $locationsJoin = '';
        }

        try {
            $statement = $this->connection->prepare(
                "SELECT
                    a.id AS appointment_id,
                    a.bookingStart AS appointment_bookingStart,
                    a.bookingEnd AS appointment_bookingEnd,
                    a.notifyParticipants AS appointment_notifyParticipants,
                    a.createPaymentLinks AS appointment_createPaymentLinks,
                    a.internalNotes AS appointment_internalNotes,
                    a.status AS appointment_status,
                    a.serviceId AS appointment_serviceId,
                    a.providerId AS appointment_providerId,
                    a.locationId AS appointment_locationId,
                    a.googleCalendarEventId AS appointment_google_calendar_event_id,
                    a.googleMeetUrl AS appointment_google_meet_url,
                    a.outlookCalendarEventId AS appointment_outlook_calendar_event_id,
                    a.microsoftTeamsUrl AS appointment_microsoft_teams_url,
                    a.appleCalendarEventId AS appointment_apple_calendar_event_id,
                    a.zoomMeeting AS appointment_zoom_meeting,
                    a.lessonSpace AS appointment_lesson_space,
                    a.parentId AS appointment_parentId,
                    
                    cb.id AS booking_id,
                    cb.customerId AS booking_customerId,
                    cb.bookedById AS booking_bookedById,
                    cb.status AS booking_status,
                    cb.price AS booking_price,
                    cb.persons AS booking_persons,
                    cb.customFields AS booking_customFields,
                    cb.info AS booking_info,
                    cb.aggregatedPrice AS booking_aggregatedPrice,
                    cb.utcOffset AS booking_utcOffset,
                    cb.packageCustomerServiceId AS booking_packageCustomerServiceId,
                    cb.duration AS booking_duration,
                    cb.created AS booking_created,
                    cb.tax AS booking_tax,
                    cb.ivyEntryId AS booking_ivyEntryId,
                    
                    cbe.id AS bookingExtra_id,
                    cbe.extraId AS bookingExtra_extraId,
                    cbe.customerBookingId AS bookingExtra_customerBookingId,
                    cbe.quantity AS bookingExtra_quantity,
                    cbe.price AS bookingExtra_price,
                    cbe.aggregatedPrice AS bookingExtra_aggregatedPrice,
                    cbe.tax AS bookingExtra_tax,
                    
                    p.id AS payment_id,
                    p.packageCustomerId AS payment_packageCustomerId,
                    p.amount AS payment_amount,
                    p.created AS payment_created,
                    p.invoiceNumber AS payment_invoiceNumber,
                    p.dateTime AS payment_dateTime,
                    p.status AS payment_status,
                    p.parentId AS payment_parentId,
                    p.gateway AS payment_gateway,
                    p.gatewayTitle AS payment_gatewayTitle,
                    p.transactionId AS payment_transactionId,
                    p.data AS payment_data,
                    p.wcOrderId AS payment_wcOrderId,
                    p.wcOrderItemId AS payment_wcOrderItemId,
                    
                    c.id AS coupon_id,
                    c.code AS coupon_code,
                    c.discount AS coupon_discount,
                    c.deduction AS coupon_deduction,
                    c.expirationDate AS coupon_expirationDate,
                    c.startDate AS coupon_startDate,
                    c.limit AS coupon_limit,
                    c.customerLimit AS coupon_customerLimit,
                    c.status AS coupon_status,

                    pc.id AS package_customer_id,
                    pc.packageId AS package_customer_packageId,
                    pc.tax AS package_customer_tax,
                    pc.price AS package_customer_price,
                    pc.couponId AS package_customer_couponId
                    {$servicesFields}
                    {$providersFields}
                    {$customersFields}
                    {$locationsFields}

                FROM {$this->table} a
                INNER JOIN {$this->bookingsTable} cb ON cb.appointmentId = a.id
                LEFT JOIN {$this->packagesCustomersServicesTable} pcs ON pcs.id = cb.packageCustomerServiceId
                LEFT JOIN {$this->packagesCustomersTable} pc ON pcs.packageCustomerId = pc.id
                LEFT JOIN {$this->paymentsTable} p ON (
                    (p.customerBookingId = cb.id AND cb.packageCustomerServiceId IS NULL) OR 
                    (p.packageCustomerId = pc.id AND cb.packageCustomerServiceId IS NOT NULL AND cb.packageCustomerServiceId = pcs.id)
                    )
                LEFT JOIN {$this->customerBookingsExtrasTable} cbe ON cbe.customerBookingId = cb.id
                LEFT JOIN {$this->couponsTable} c ON (pc.couponId IS NOT NULL AND c.id = pc.couponId) OR (c.id = cb.couponId)
                {$servicesJoin}
                {$providersJoin}
                {$customersJoin}
                {$locationsJoin}
                WHERE a.id = :appointmentId
                ORDER BY cb.id, p.id"
            );

            $statement->bindParam(':appointmentId', $id);

            $statement->execute();

            $rows = $statement->fetchAll();
        } catch (\Exception $e) {
            throw new QueryExecutionException('Unable to find appointment by id in ' . __CLASS__ . '. ' . $e->getMessage(), $e->getCode(), $e);
        }

        return call_user_func([static::FACTORY, 'createCollection'], $rows)->getItem($id);
    }

    /**
     * Same hydration as getById() but LEFT JOINs customer bookings so appointments with zero
     * booking rows still load (e.g. calendar push sync). Prefer getById() everywhere else.
     *
     * @param int $id
     *
     * @return Appointment|null null when no appointment row exists
     *
     * @throws QueryExecutionException
     * @throws \AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException
     */
    public function getByIdWithoutBookings($id): ?Appointment
    {
        $locationsTable = LocationsTable::getTableName();

        try {
            $statement = $this->connection->prepare(
                "SELECT
                    a.id AS appointment_id,
                    a.bookingStart AS appointment_bookingStart,
                    a.bookingEnd AS appointment_bookingEnd,
                    a.notifyParticipants AS appointment_notifyParticipants,
                    a.createPaymentLinks AS appointment_createPaymentLinks,
                    a.internalNotes AS appointment_internalNotes,
                    a.status AS appointment_status,
                    a.serviceId AS appointment_serviceId,
                    a.providerId AS appointment_providerId,
                    a.locationId AS appointment_locationId,
                    a.googleCalendarEventId AS appointment_google_calendar_event_id,
                    a.googleMeetUrl AS appointment_google_meet_url,
                    a.outlookCalendarEventId AS appointment_outlook_calendar_event_id,
                    a.microsoftTeamsUrl AS appointment_microsoft_teams_url,
                    a.appleCalendarEventId AS appointment_apple_calendar_event_id,
                    a.zoomMeeting AS appointment_zoom_meeting,
                    a.lessonSpace AS appointment_lesson_space,
                    a.parentId AS appointment_parentId,
                    
                    cb.id AS booking_id,
                    cb.customerId AS booking_customerId,
                    cb.bookedById AS booking_bookedById,
                    cb.status AS booking_status,
                    cb.price AS booking_price,
                    cb.persons AS booking_persons,
                    cb.customFields AS booking_customFields,
                    cb.info AS booking_info,
                    cb.aggregatedPrice AS booking_aggregatedPrice,
                    cb.utcOffset AS booking_utcOffset,
                    cb.packageCustomerServiceId AS booking_packageCustomerServiceId,
                    cb.duration AS booking_duration,
                    cb.created AS booking_created,
                    cb.tax AS booking_tax,
                    
                    cbe.id AS bookingExtra_id,
                    cbe.extraId AS bookingExtra_extraId,
                    cbe.customerBookingId AS bookingExtra_customerBookingId,
                    cbe.quantity AS bookingExtra_quantity,
                    cbe.price AS bookingExtra_price,
                    cbe.aggregatedPrice AS bookingExtra_aggregatedPrice,
                    cbe.tax AS bookingExtra_tax,
                    
                    p.id AS payment_id,
                    p.packageCustomerId AS payment_packageCustomerId,
                    p.amount AS payment_amount,
                    p.created AS payment_created,
                    p.invoiceNumber AS payment_invoiceNumber,
                    p.dateTime AS payment_dateTime,
                    p.status AS payment_status,
                    p.parentId AS payment_parentId,
                    p.gateway AS payment_gateway,
                    p.gatewayTitle AS payment_gatewayTitle,
                    p.transactionId AS payment_transactionId,
                    p.data AS payment_data,
                    p.wcOrderId AS payment_wcOrderId,
                    p.wcOrderItemId AS payment_wcOrderItemId,
                    
                    c.id AS coupon_id,
                    c.code AS coupon_code,
                    c.discount AS coupon_discount,
                    c.deduction AS coupon_deduction,
                    c.expirationDate AS coupon_expirationDate,
                    c.startDate AS coupon_startDate,
                    c.limit AS coupon_limit,
                    c.customerLimit AS coupon_customerLimit,
                    c.status AS coupon_status,

                    pc.id AS package_customer_id,
                    pc.packageId AS package_customer_packageId,
                    pc.tax AS package_customer_tax,
                    pc.price AS package_customer_price,
                    pc.couponId AS package_customer_couponId,
                    
                    s.id AS service_id,
                    s.name AS service_name,
                    s.color AS service_color,
                    s.price AS service_price,
                    s.timeBefore AS service_timeBefore,
                    s.timeAfter AS service_timeAfter,
                    s.aggregatedPrice AS service_aggregatedPrice,
                    s.pictureFullPath AS service_pictureFullPath,
                    s.pictureThumbPath AS service_pictureThumbPath,
                    s.categoryId AS service_categoryId,
                    
                    pu.id AS provider_id,
                    pu.firstname AS provider_firstName,
                    pu.lastname AS provider_lastName,
                    pu.email AS provider_email,
                    pu.pictureFullPath AS provider_pictureFullPath,
                    pu.pictureThumbPath AS provider_pictureThumbPath,
                    pu.zoomUserId AS provider_zoomUserId,
                    
                    cu.id AS customer_id,
                    cu.firstname AS customer_firstName,
                    cu.lastname AS customer_lastName,
                    cu.email AS customer_email,
                    cu.note AS customer_note,
                    cu.phone AS customer_phone,
                    cu.countryPhoneIso AS customer_countryPhoneIso,
                    cu.gender AS customer_gender,
                    cu.status AS customer_status,
                    cu.birthday AS customer_birthday,
                    bu.id AS bookedBy_id,
                    bu.firstName AS bookedBy_firstName,
                    bu.lastName AS bookedBy_lastName,
                    bu.email AS bookedBy_email,
                    bu.phone AS bookedBy_phone,
                    
                    l.id AS location_id,
                    l.name AS location_name

                FROM {$this->table} a
                LEFT JOIN {$this->bookingsTable} cb ON cb.appointmentId = a.id
                LEFT JOIN {$this->packagesCustomersServicesTable} pcs ON pcs.id = cb.packageCustomerServiceId
                LEFT JOIN {$this->packagesCustomersTable} pc ON pcs.packageCustomerId = pc.id
                LEFT JOIN {$this->paymentsTable} p ON (
                    (p.customerBookingId = cb.id AND cb.packageCustomerServiceId IS NULL) OR 
                    (p.packageCustomerId = pc.id AND cb.packageCustomerServiceId IS NOT NULL AND cb.packageCustomerServiceId = pcs.id)
                    )
                LEFT JOIN {$this->customerBookingsExtrasTable} cbe ON cbe.customerBookingId = cb.id
                LEFT JOIN {$this->couponsTable} c ON (pc.couponId IS NOT NULL AND c.id = pc.couponId) OR (c.id = cb.couponId)
                LEFT JOIN {$this->servicesTable} s ON s.id = a.serviceId
                LEFT JOIN {$this->usersTable} pu ON pu.id = a.providerId
                LEFT JOIN {$this->usersTable} cu ON cu.id = cb.customerId
                LEFT JOIN {$this->usersTable} bu ON bu.id = cb.bookedById
                LEFT JOIN {$locationsTable} l ON l.id = a.locationId
                WHERE a.id = :appointmentId
                ORDER BY cb.id, p.id"
            );

            $statement->bindParam(':appointmentId', $id);

            $statement->execute();

            $rows = $statement->fetchAll();
        } catch (\Exception $e) {
            throw new QueryExecutionException(
                'Unable to find appointment by id (without bookings join) in ' . __CLASS__ . '. ' . $e->getMessage(),
                $e->getCode(),
                $e
            );
        }

        if (!$rows) {
            return null;
        }

        return call_user_func([static::FACTORY, 'createCollection'], $rows)->getItem($id);
    }

    /**
     * @param int $id
     *
     * @return Appointment
     * @throws QueryExecutionException
     * @throws \AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException
     */
    public function getByBookingId($id): ?Appointment
    {
        try {
            $statement = $this->connection->prepare(
                "SELECT
                    a.id AS appointment_id,
                    a.bookingStart AS appointment_bookingStart,
                    a.bookingEnd AS appointment_bookingEnd,
                    a.notifyParticipants AS appointment_notifyParticipants,
                    a.internalNotes AS appointment_internalNotes,
                    a.status AS appointment_status,
                    a.serviceId AS appointment_serviceId,
                    a.providerId AS appointment_providerId,
                    a.locationId AS appointment_locationId,
                    a.googleCalendarEventId AS appointment_google_calendar_event_id,
                    a.googleMeetUrl AS appointment_google_meet_url,
                    a.outlookCalendarEventId AS appointment_outlook_calendar_event_id,
                    a.microsoftTeamsUrl AS appointment_microsoft_teams_url,
                    a.appleCalendarEventId AS appointment_apple_calendar_event_id,
                    a.zoomMeeting AS appointment_zoom_meeting,
                    a.lessonSpace AS appointment_lesson_space,
                    
                    cb.id AS booking_id,
                    cb.customerId AS booking_customerId,
                    cb.bookedById AS booking_bookedById,
                    cb.status AS booking_status,
                    cb.price AS booking_price,
                    cb.persons AS booking_persons,
                    cb.customFields AS booking_customFields,
                    cb.info AS booking_info,
                    cb.utcOffset AS booking_utcOffset,
                    cb.aggregatedPrice AS booking_aggregatedPrice,
                    cb.couponId AS booking_couponId,
                    cb.duration AS booking_duration,
                    cb.created AS booking_created,
                    cb.tax AS booking_tax,
                    
                    cbe.id AS bookingExtra_id,
                    cbe.extraId AS bookingExtra_extraId,
                    cbe.customerBookingId AS bookingExtra_customerBookingId,
                    cbe.quantity AS bookingExtra_quantity,
                    cbe.price AS bookingExtra_price,
                    cbe.aggregatedPrice AS bookingExtra_aggregatedPrice,
                    cbe.tax AS bookingExtra_tax,
                    
                    p.id AS payment_id,
                    p.packageCustomerId AS payment_packageCustomerId,
                    p.amount AS payment_amount,
                    p.dateTime AS payment_dateTime,
                    p.status AS payment_status,
                    p.gateway AS payment_gateway,
                    p.parentId AS payment_parentId,
                    p.gatewayTitle AS payment_gatewayTitle, 
                    p.transactionId AS payment_transactionId,
                    p.data AS payment_data,
                    p.wcOrderId AS payment_wcOrderId,
                    p.wcOrderItemId AS payment_wcOrderItemId,
                    
                    c.id AS coupon_id,
                    c.code AS coupon_code,
                    c.discount AS coupon_discount,
                    c.deduction AS coupon_deduction,
                    c.expirationDate AS coupon_expirationDate,
                    c.startDate AS coupon_startDate,
                    c.limit AS coupon_limit,
                    c.customerLimit AS coupon_customerLimit,
                    c.status AS coupon_status        
                FROM {$this->table} a
                INNER JOIN {$this->bookingsTable} cb ON cb.appointmentId = a.id
                LEFT JOIN {$this->packagesCustomersServicesTable} pcs ON pcs.id = cb.packageCustomerServiceId
                LEFT JOIN {$this->packagesCustomersTable} pc ON pc.id = pcs.packageCustomerId
                LEFT JOIN {$this->paymentsTable} p ON (
                    (p.customerBookingId = cb.id AND cb.packageCustomerServiceId IS NULL) OR
                    (p.packageCustomerId = pc.id AND cb.packageCustomerServiceId IS NOT NULL AND cb.packageCustomerServiceId = pcs.id)
                    )
                LEFT JOIN {$this->customerBookingsExtrasTable} cbe ON cbe.customerBookingId = cb.id
                LEFT JOIN {$this->couponsTable} c ON c.id = cb.couponId
                WHERE a.id = (
                  SELECT cb2.appointmentId FROM {$this->bookingsTable} cb2 WHERE cb2.id = :customerBookingId
                )
                ORDER BY a.bookingStart, cb.id"
            );

            $statement->bindParam(':customerBookingId', $id);

            $statement->execute();

            $rows = $statement->fetchAll();
        } catch (\Exception $e) {
            throw new QueryExecutionException('Unable to find appointment by id in ' . __CLASS__ . '. ' . $e->getMessage(), $e->getCode(), $e);
        }

        /** @var Collection $appointments */
        $appointments = call_user_func([static::FACTORY, 'createCollection'], $rows);

        return $appointments->length() ? $appointments->getItem($appointments->keys()[0]) : null;
    }

    /**
     * @param int $id
     *
     * @return Appointment
     * @throws QueryExecutionException
     * @throws \AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException
     */
    public function getByPaymentId($id): ?Appointment
    {
        try {
            $statement = $this->connection->prepare(
                "SELECT
                    a.id AS appointment_id,
                    a.bookingStart AS appointment_bookingStart,
                    a.bookingEnd AS appointment_bookingEnd,
                    a.notifyParticipants AS appointment_notifyParticipants,
                    a.internalNotes AS appointment_internalNotes,
                    a.status AS appointment_status,
                    a.serviceId AS appointment_serviceId,
                    a.providerId AS appointment_providerId,
                    a.locationId AS appointment_locationId,
                    a.googleCalendarEventId AS appointment_google_calendar_event_id,
                    a.googleMeetUrl AS appointment_google_meet_url,
                    a.outlookCalendarEventId AS appointment_outlook_calendar_event_id,
                    a.microsoftTeamsUrl AS appointment_microsoft_teams_url,
                    a.appleCalendarEventId AS appointment_apple_calendar_event_id,
                    a.zoomMeeting AS appointment_zoom_meeting,
                    a.lessonSpace AS appointment_lesson_space,
                    
                    cb.id AS booking_id,
                    cb.customerId AS booking_customerId,
                    cb.bookedById AS booking_bookedById,
                    cb.status AS booking_status,
                    cb.price AS booking_price,
                    cb.persons AS booking_persons,
                    cb.customFields AS booking_customFields,
                    cb.info AS booking_info,
                    cb.utcOffset AS booking_utcOffset,
                    cb.aggregatedPrice AS booking_aggregatedPrice,
                    cb.couponId AS booking_couponId,
                    cb.duration AS booking_duration,
                    cb.created AS booking_created,
                    cb.tax AS booking_tax,
                    
                    cbe.id AS bookingExtra_id,
                    cbe.extraId AS bookingExtra_extraId,
                    cbe.customerBookingId AS bookingExtra_customerBookingId,
                    cbe.quantity AS bookingExtra_quantity,
                    cbe.price AS bookingExtra_price,
                    cbe.aggregatedPrice AS bookingExtra_aggregatedPrice,
                    cbe.tax AS bookingExtra_tax,
                    
                    p.id AS payment_id,
                    p.packageCustomerId AS payment_packageCustomerId,
                    p.amount AS payment_amount,
                    p.dateTime AS payment_dateTime,
                    p.status AS payment_status,
                    p.parentId AS payment_parentId,
                    p.gateway AS payment_gateway,
                    p.gatewayTitle AS payment_gatewayTitle,
                    p.transactionId AS payment_transactionId,
                    p.data AS payment_data,
                    p.invoiceNumber AS payment_invoiceNumber,
                    p.created AS payment_created,
                    
                    c.id AS coupon_id,
                    c.code AS coupon_code,
                    c.discount AS coupon_discount,
                    c.deduction AS coupon_deduction,
                    c.expirationDate AS coupon_expirationDate,
                    c.startDate AS coupon_startDate,
                    c.limit AS coupon_limit,
                    c.customerLimit AS coupon_customerLimit,
                    c.status AS coupon_status
                FROM {$this->table} a
                INNER JOIN {$this->bookingsTable} cb ON cb.appointmentId = a.id
                LEFT JOIN {$this->packagesCustomersTable} pc ON pc.customerId = cb.customerId
                LEFT JOIN {$this->packagesCustomersServicesTable} pcs ON pcs.id = cb.packageCustomerServiceId
                LEFT JOIN {$this->paymentsTable} p ON (
                    (p.customerBookingId = cb.id AND cb.packageCustomerServiceId IS NULL) OR
                    (p.packageCustomerId = pc.id AND cb.packageCustomerServiceId IS NOT NULL AND cb.packageCustomerServiceId = pcs.id)
                    )
                LEFT JOIN {$this->customerBookingsExtrasTable} cbe ON cbe.customerBookingId = cb.id
                LEFT JOIN {$this->couponsTable} c ON c.id = cb.couponId
                WHERE a.id IN (
                  SELECT cb2.appointmentId
                  FROM {$this->paymentsTable} p2
                  INNER JOIN {$this->bookingsTable} cb2 ON cb2.id = p2.customerBookingId
                  WHERE p2.id = :paymentId
                )
                ORDER BY a.bookingStart"
            );

            $statement->bindParam(':paymentId', $id);

            $statement->execute();

            $rows = $statement->fetchAll();
        } catch (\Exception $e) {
            throw new QueryExecutionException('Unable to find appointment by id in ' . __CLASS__ . '. ' . $e->getMessage(), $e->getCode(), $e);
        }

        /** @var Collection $appointments */
        $appointments = call_user_func([static::FACTORY, 'createCollection'], $rows);

        return $appointments->length() ? $appointments->getItem($appointments->keys()[0]) : null;
    }

    /**
     * @param Appointment $entity
     *
     * @return int
     * @throws QueryExecutionException
     */
    public function add($entity)
    {
        $data = $entity->toArray();

        $params = [
            ':bookingStart'       => DateTimeService::getCustomDateTimeInUtc($data['bookingStart']),
            ':bookingEnd'         => DateTimeService::getCustomDateTimeInUtc($data['bookingEnd']),
            ':notifyParticipants' => $data['notifyParticipants'],
            ':createPaymentLinks' => $data['createPaymentLinks'],
            ':internalNotes'      => $data['internalNotes'] ?: '',
            ':status'             => $data['status'],
            ':serviceId'          => $data['serviceId'],
            ':providerId'         => $data['providerId'],
            ':locationId'         => $data['locationId'],
            ':parentId'           => $data['parentId'],
            ':lessonSpace'        => !empty($data['lessonSpace']) ? $data['lessonSpace'] : null,
            ':error'              => '',
        ];

        try {
            $statement = $this->connection->prepare(
                "INSERT INTO {$this->table} 
                (
                `bookingStart`,
                `bookingEnd`,
                `notifyParticipants`,
                `createPaymentLinks`,
                `internalNotes`,
                `status`,
                `locationId`,
                `serviceId`,
                `providerId`,
                `parentId`,
                `lessonSpace`,
                `error`
                )
                VALUES (
                :bookingStart,
                :bookingEnd,
                :notifyParticipants,
                :createPaymentLinks,
                :internalNotes,
                :status,
                :locationId,
                :serviceId,
                :providerId,
                :parentId,
                :lessonSpace,
                :error
                )"
            );

            $statement->execute($params);

            return $this->connection->lastInsertId();
        } catch (\Exception $e) {
            throw new QueryExecutionException('Unable to add data in ' . __CLASS__ . '. ' . $e->getMessage(), $e->getCode(), $e);
        }
    }

    /**
     * @param int         $id
     * @param Appointment $entity
     *
     * @return mixed
     * @throws QueryExecutionException
     */
    public function update($id, $entity)
    {
        $data = $entity->toArray();

        $params = [
            ':id'                     => $id,
            ':bookingStart'           => DateTimeService::getCustomDateTimeInUtc($data['bookingStart']),
            ':bookingEnd'             => DateTimeService::getCustomDateTimeInUtc($data['bookingEnd']),
            ':notifyParticipants'     => $data['notifyParticipants'],
            ':createPaymentLinks'     => $data['createPaymentLinks'],
            ':internalNotes'          => $data['internalNotes'],
            ':status'                 => $data['status'],
            ':locationId'             => $data['locationId'],
            ':serviceId'              => $data['serviceId'],
            ':providerId'             => $data['providerId'],
            ':googleCalendarEventId'  => $data['googleCalendarEventId'],
            ':googleMeetUrl'          => $data['googleMeetUrl'],
            ':outlookCalendarEventId' => $data['outlookCalendarEventId'],
            ':microsoftTeamsUrl'      => $data['microsoftTeamsUrl'],
            ':appleCalendarEventId'   => $data['appleCalendarEventId'],
            ':lessonSpace'            => $data['lessonSpace'],
        ];

        try {
            $statement = $this->connection->prepare(
                "UPDATE {$this->table}
                SET
                `bookingStart` = :bookingStart,
                `bookingEnd` = :bookingEnd, 
                `notifyParticipants` = :notifyParticipants,
                `createPaymentLinks` = :createPaymentLinks,
                `internalNotes` = :internalNotes,
                `status` = :status,
                `locationId` = :locationId,
                `serviceId` = :serviceId,
                `providerId` = :providerId,
                `googleCalendarEventId` = :googleCalendarEventId,                    
                `googleMeetUrl` = :googleMeetUrl,
                `outlookCalendarEventId` = :outlookCalendarEventId,
                `microsoftTeamsUrl` = :microsoftTeamsUrl,
                `appleCalendarEventId` = :appleCalendarEventId,
                `lessonSpace` = :lessonSpace
                WHERE id = :id"
            );

            $statement->execute($params);

            return true;
        } catch (\Exception $e) {
            throw new QueryExecutionException('Unable to save data in ' . __CLASS__ . '. ' . $e->getMessage(), $e->getCode(), $e);
        }
    }

    /**
     * Also removes the appointment's custom tag links. Done here because appointments are deleted from
     * several places (appointment service, booking reassign, user deletion). The links are removed only
     * after the appointment row is deleted, so a failed delete can't leave the appointment without its tag.
     *
     * @param int $id
     *
     * @return bool
     * @throws QueryExecutionException
     */
    public function delete($id): bool
    {
        $deleted = parent::delete($id);

        if (!$deleted) {
            return false;
        }

        $tagsToEntitiesTable = TagsToEntitiesTable::getTableName();

        try {
            $statement = $this->connection->prepare(
                "DELETE FROM {$tagsToEntitiesTable} WHERE entityId = :entityId AND entityType = :entityType"
            );

            $statement->execute([':entityId' => (int)$id, ':entityType' => Entities::APPOINTMENT]);
        } catch (\Exception $e) {
            throw new QueryExecutionException('Unable to delete data from ' . __CLASS__ . '. ' . $e->getMessage(), $e->getCode(), $e);
        }

        return true;
    }

    /**
     * Returns array of current appointments where keys are Provider ID's
     * and array values are Appointments Data (modified by service padding time)
     *
     * @return array
     * @throws QueryExecutionException
     */
    public function getCurrentAppointments()
    {
        try {
            $currentDateTime = "STR_TO_DATE('" . DateTimeService::getNowDateTimeInUtc() . "', '%Y-%m-%d %H:%i:%s')";

            $statement = $this->connection->query(
                "SELECT
                a.bookingStart AS bookingStart,
                a.bookingEnd AS bookingEnd,
                a.providerId AS providerId,
                a.serviceId AS serviceId,
                s.timeBefore AS timeBefore,
                s.timeAfter AS timeAfter
                FROM {$this->table} a
                INNER JOIN {$this->servicesTable} s ON s.id = a.serviceId
                WHERE {$currentDateTime} >= a.bookingStart
                AND {$currentDateTime} <= a.bookingEnd
                ORDER BY a.bookingStart"
            );

            $rows = $statement->fetchAll();
        } catch (\Exception $e) {
            throw new QueryExecutionException('Unable to find appointments in ' . __CLASS__ . '. ' . $e->getMessage(), $e->getCode(), $e);
        }

        $result = [];

        foreach ($rows as $row) {
            $row['bookingStart'] = DateTimeService::getCustomDateTimeObjectFromUtc($row['bookingStart'])
                ->modify('-' . ($row['timeBefore'] ?: '0') . ' seconds')
                ->format('Y-m-d H:i:s');

            $row['bookingEnd'] = DateTimeService::getCustomDateTimeObjectFromUtc($row['bookingEnd'])
                ->modify('+' . ($row['timeAfter'] ?: '0') . ' seconds')
                ->format('Y-m-d H:i:s');

            $result[$row['providerId']] = $row;
        }

        return $result;
    }

    /**
     * @param Collection $collection
     * @param array      $providerIds
     * @param string     $startDateTime
     * @param string     $endDateTime
     * @return void
     * @throws QueryExecutionException
     */
    public function getFutureAppointments($collection, $providerIds, $startDateTime, $endDateTime)
    {
        $params = [];

        $where = [
            "a.status IN ('approved', 'pending', 'waiting')",
            "cb.status IN ('approved', 'pending', 'waiting')",
            "a.bookingStart >= STR_TO_DATE('{$startDateTime}', '%Y-%m-%d %H:%i:%s')",
        ];

        if ($endDateTime) {
            $where[] = "a.bookingStart <= STR_TO_DATE('{$endDateTime}', '%Y-%m-%d %H:%i:%s')";
        }

        if (!empty($providerIds)) {
            $queryProviders = [];

            foreach ($providerIds as $index => $value) {
                $param = ':provider' . $index;

                $queryProviders[] = $param;

                $params[$param] = $value;
            }

            $where[] = 'a.providerId IN (' . implode(', ', $queryProviders) . ')';
        }

        $where = $where ? 'WHERE ' . implode(' AND ', $where) : '';

        try {
            $statement = $this->connection->prepare(
                "SELECT
                a.id AS id,
                a.bookingStart AS bookingStart,
                a.bookingEnd AS bookingEnd,
                a.providerId AS providerId,
                a.serviceId AS serviceId,
                a.locationId AS locationId,
                a.status AS status,
                                
                cb.id AS bookingId,
                cb.customerId AS customerId,
                cb.status AS bookingStatus,
                cb.persons AS persons
                
                FROM {$this->table} a
                INNER JOIN {$this->bookingsTable} cb ON cb.appointmentId = a.id
                {$where}
                ORDER BY a.bookingStart
                "
            );

            $statement->execute($params);

            while ($row = $statement->fetch()) {
                $id = (int)$row['id'];

                $bookingId = (int)$row['bookingId'];

                if (!$collection->keyExists($id)) {
                    $collection->addItem(
                        AppointmentFactory::create(
                            [
                                'id'                 => $id,
                                'bookingStart'       => DateTimeService::getCustomDateTimeFromUtc(
                                    $row['bookingStart']
                                ),
                                'bookingEnd'         => DateTimeService::getCustomDateTimeFromUtc(
                                    $row['bookingEnd']
                                ),
                                'providerId'         => $row['providerId'],
                                'serviceId'          => $row['serviceId'],
                                'locationId'         => $row['locationId'],
                                'status'             => $row['status'],
                                'bookings'           => [],
                                'notifyParticipants' => false
                            ]
                        ),
                        $id
                    );
                }

                if (!$collection->getItem($id)->getBookings()->keyExists($bookingId)) {
                    $collection->getItem($id)->getBookings()->addItem(
                        CustomerBookingFactory::create(
                            [
                                'id'         => $bookingId,
                                'customerId' => $row['customerId'],
                                'status'     => $row['bookingStatus'],
                                'persons'    => $row['persons'],
                            ]
                        ),
                        $bookingId
                    );
                }
            }
        } catch (\Exception $e) {
            throw new QueryExecutionException('Unable to find appointments in ' . __CLASS__ . '. ' . $e->getMessage(), $e->getCode(), $e);
        }
    }

    /**
     * @param int[]    $providerIds
     * @param string   $startDateTimeUtc
     * @param string   $endDateTimeUtc
     * @param string[] $statuses
     *
     * @return array<int, array<string, mixed>>
     * @throws QueryExecutionException
     */
    public function getUpcomingForPushReminders(
        array $providerIds,
        string $startDateTimeUtc,
        string $endDateTimeUtc,
        array $statuses
    ): array {
        if (empty($providerIds) || empty($statuses)) {
            return [];
        }

        $allowedStatuses = [
            BookingStatus::APPROVED,
            BookingStatus::PENDING,
        ];

        $statusList = [];

        foreach ($statuses as $status) {
            if (in_array($status, $allowedStatuses, true)) {
                $statusList[] = "'" . $status . "'";
            }
        }

        if (empty($statusList)) {
            return [];
        }

        $params = [
            ':startDateTime' => $startDateTimeUtc,
            ':endDateTime'   => $endDateTimeUtc,
        ];
        $providerPlaceholders = [];

        foreach (array_values($providerIds) as $index => $providerId) {
            $param = ':providerId' . $index;
            $providerPlaceholders[] = $param;
            $params[$param] = (int) $providerId;
        }

        $statusSql = implode(', ', $statusList);

        try {
            $statement = $this->connection->prepare(
                "SELECT
                    a.id AS appointment_id,
                    a.bookingStart AS appointment_bookingStart,
                    a.providerId AS appointment_providerId,
                    a.status AS appointment_status,
                    s.name AS service_name,
                    cb.id AS booking_id,
                    cb.status AS booking_status,
                    cb.created AS booking_created,
                    cu.firstName AS customer_firstName,
                    cu.lastName AS customer_lastName
                FROM {$this->table} a
                INNER JOIN {$this->servicesTable} s ON s.id = a.serviceId
                INNER JOIN {$this->bookingsTable} cb ON cb.appointmentId = a.id
                INNER JOIN {$this->usersTable} cu ON cu.id = cb.customerId
                WHERE a.providerId IN (" . implode(', ', $providerPlaceholders) . ")
                AND a.status IN ({$statusSql})
                AND cb.status IN ({$statusSql})
                AND a.bookingStart >= STR_TO_DATE(:startDateTime, '%Y-%m-%d %H:%i:%s')
                AND a.bookingStart <= STR_TO_DATE(:endDateTime, '%Y-%m-%d %H:%i:%s')
                ORDER BY a.bookingStart, cb.id"
            );

            $statement->execute($params);

            $rows = $statement->fetchAll();
        } catch (\Exception $e) {
            throw new QueryExecutionException(
                'Unable to find upcoming appointments for push reminders in ' . __CLASS__ . '. ' . $e->getMessage(),
                $e->getCode(),
                $e
            );
        }

        $appointments = [];

        foreach ($rows as $row) {
            $appointmentId = (int) $row['appointment_id'];

            if (!isset($appointments[$appointmentId])) {
                $appointments[$appointmentId] = [
                    'id'           => $appointmentId,
                    'type'         => Entities::APPOINTMENT,
                    'bookingStart' => DateTimeService::getCustomDateTimeFromUtc($row['appointment_bookingStart']),
                    'providerId'   => (int) $row['appointment_providerId'],
                    'status'       => $row['appointment_status'],
                    'service'      => [
                        'name' => $row['service_name'],
                    ],
                    'bookings'     => [],
                ];
            }

            $appointments[$appointmentId]['bookings'][] = [
                'id'       => (int) $row['booking_id'],
                'status'   => $row['booking_status'],
                'created'  => $row['booking_created'],
                'customer' => [
                    'firstName' => $row['customer_firstName'],
                    'lastName'  => $row['customer_lastName'],
                ],
            ];
        }

        return array_values($appointments);
    }

    /**
     * @param array  $providerIds
     * @param string $startDateTime
     * @param string $endDateTime
     * @return array
     * @throws QueryExecutionException
     */
    public function getFutureAppointmentsServicesIds($providerIds, $startDateTime, $endDateTime)
    {
        $params = [];

        $where = [];

        if ($startDateTime) {
            $where = ["bookingStart >= STR_TO_DATE('{$startDateTime}', '%Y-%m-%d %H:%i:%s')"];
        }

        if ($endDateTime) {
            $where = ["bookingStart <= STR_TO_DATE('{$endDateTime}', '%Y-%m-%d %H:%i:%s')"];
        }

        if (!empty($providerIds)) {
            $queryProviders = [];

            foreach ($providerIds as $index => $value) {
                $param = ':provider' . $index;

                $queryProviders[] = $param;

                $params[$param] = $value;
            }

            $where[] = 'providerId IN (' . implode(', ', $queryProviders) . ')';
        }

        $where = $where ? 'WHERE ' . implode(' AND ', $where) : '';

        try {
            $statement = $this->connection->prepare("SELECT DISTINCT(serviceId) FROM {$this->table} {$where}");

            $statement->execute($params);

            $rows = $statement->fetchAll();
        } catch (\Exception $e) {
            throw new QueryExecutionException('Unable to find appointments in ' . __CLASS__ . '. ' . $e->getMessage(), $e->getCode(), $e);
        }

        return $rows ? array_column($rows, 'serviceId') : [];
    }

    /**
     * @param array  $serviceIds
     * @param string $startDateTime
     * @param string $endDateTime
     * @return array
     * @throws QueryExecutionException
     */
    public function getFutureAppointmentsProvidersIds($serviceIds, $startDateTime, $endDateTime)
    {
        $params = [];

        $where = [];

        if ($startDateTime) {
            $where = ["bookingStart >= STR_TO_DATE('{$startDateTime}', '%Y-%m-%d %H:%i:%s')"];
        }

        if ($endDateTime) {
            $where = ["bookingStart <= STR_TO_DATE('{$endDateTime}', '%Y-%m-%d %H:%i:%s')"];
        }

        if (!empty($serviceIds)) {
            $queryServices = [];

            foreach ($serviceIds as $index => $value) {
                $param = ':service' . $index;

                $queryServices[] = $param;

                $params[$param] = $value;
            }

            $where[] = 'serviceId IN (' . implode(', ', $queryServices) . ')';
        }

        $where = $where ? 'WHERE ' . implode(' AND ', $where) : '';

        try {
            $statement = $this->connection->prepare("SELECT DISTINCT(providerId) FROM {$this->table} {$where}");

            $statement->execute($params);

            $rows = $statement->fetchAll();
        } catch (\Exception $e) {
            throw new QueryExecutionException('Unable to find appointments in ' . __CLASS__ . '. ' . $e->getMessage(), $e->getCode(), $e);
        }

        return $rows ? array_column($rows, 'providerId') : [];
    }

    /**
     * @param array $criteria
     *
     * @return Collection
     * @throws QueryExecutionException
     */
    public function getFiltered($criteria): Collection
    {
        try {
            $params = [];

            $where = [];

            if (!empty($criteria['dates'])) {
                if (isset($criteria['dates'][0], $criteria['dates'][1])) {
                    $whereStart = "(a.bookingStart BETWEEN :bookingFrom AND :bookingTo)";

                    $params[':bookingFrom'] = DateTimeService::getCustomDateTimeInUtc($criteria['dates'][0]);

                    $params[':bookingTo'] = DateTimeService::getCustomDateTimeInUtc($criteria['dates'][1]);

                    $whereEnd = '';
                    if (!empty($criteria['endsInDateRange'])) {
                        $whereEnd = "OR (a.bookingEnd BETWEEN :bookingFrom2 AND :bookingTo2)";
                        $params[':bookingFrom2'] = $params[':bookingFrom'];
                        $params[':bookingTo2']   = $params[':bookingTo'];
                    }

                    $where[] = "({$whereStart} {$whereEnd})";
                } elseif (isset($criteria['dates'][0])) {
                    $where[] = "(a.bookingStart >= :bookingFrom)";

                    $params[':bookingFrom'] = DateTimeService::getCustomDateTimeInUtc($criteria['dates'][0]);
                } elseif (isset($criteria['dates'][1])) {
                    $where[] = "(a.bookingStart <= :bookingTo)";

                    $params[':bookingTo'] = DateTimeService::getCustomDateTimeInUtc($criteria['dates'][1]);
                } else {
                    $where[] = "(a.bookingStart > :bookingFrom)";

                    $params[':bookingFrom'] = DateTimeService::getNowDateTimeInUtc();
                }
            }

            if (!empty($criteria['ids'])) {
                $queryAppointments = [];

                foreach ((array)$criteria['ids'] as $index => $value) {
                    $param = ':id' . $index;

                    $queryAppointments[] = $param;

                    $params[$param] = $value;
                }

                $where[] = 'a.id IN (' . implode(', ', $queryAppointments) . ')';
            }

            if (!empty($criteria['services'])) {
                $queryServices = [];

                foreach ((array)$criteria['services'] as $index => $value) {
                    $param = ':service' . $index;

                    $queryServices[] = $param;

                    $params[$param] = $value;
                }

                $where[] = 'a.serviceId IN (' . implode(', ', $queryServices) . ')';
            }

            if (!empty($criteria['providers'])) {
                $queryProviders = [];

                foreach ((array)$criteria['providers'] as $index => $value) {
                    $param = ':provider' . $index;

                    $queryProviders[] = $param;

                    $params[$param] = $value;
                }

                $where[] = 'a.providerId IN (' . implode(', ', $queryProviders) . ')';
            }

            if (!empty($criteria['customers'])) {
                $queryCustomers = [];

                foreach ((array)$criteria['customers'] as $index => $value) {
                    $param = ':customer' . $index;

                    $queryCustomers[] = $param;

                    $params[$param] = $value;
                }

                $where[] = 'cb.customerId IN (' . implode(', ', $queryCustomers) . ')';
            }

            if (isset($criteria['customerId'])) {
                $where[] = 'cb.customerId = :customerId';
                $params[':customerId'] = $criteria['customerId'];
            }

            if (!empty($criteria['customersOrBookers'])) {
                $where[] = $this->getCustomersOrBookersWhere('cb', $criteria['customersOrBookers'], $params);
            }

            if (!empty($criteria['payers'])) {
                $where[] = $this->getPayersWhere('cb', $criteria['payers'], $params);
            }

            if (isset($criteria['providerId'])) {
                $where[] = 'a.providerId = :providerId';
                $params[':providerId'] = $criteria['providerId'];
            }

            if (!empty($criteria['status'])) {
                if (!is_array($criteria['status'])) {
                    $criteria['status'] = [$criteria['status']];
                }
                $queryStatuses = [];

                foreach ((array)$criteria['status'] as $index => $value) {
                    $param = ':status' . $index;

                    $queryStatuses[] = $param;

                    $params[$param] = $value;
                }

                $where[] = 'a.status IN (' . implode(', ', $queryStatuses) . ')';
            }

            if (!empty($criteria['statuses'])) {
                $queryStatuses = [];

                foreach ($criteria['statuses'] as $index => $value) {
                    $param = ':statuses' . $index;

                    $queryStatuses[] = $param;

                    $params[$param] = $value;
                }

                $where[] = 'a.status IN (' . implode(', ', $queryStatuses) . ')';
            }

            if (array_key_exists('bookingStatus', $criteria)) {
                $where[] = 'cb.status = :bookingStatus';
                $params[':bookingStatus'] = $criteria['bookingStatus'];
            }

            if (array_key_exists('bookingStatuses', $criteria)) {
                $queryStatuses = [];

                foreach ($criteria['bookingStatuses'] as $index => $value) {
                    $param = ':bookingStatuses' . $index;

                    $queryStatuses[] = $param;

                    $params[$param] = $value;
                }

                $where[] = 'cb.status IN (' . implode(', ', $queryStatuses) . ')';
            }

            if (!empty($criteria['locations'])) {
                $queryLocations = [];

                foreach ((array)$criteria['locations'] as $index => $value) {
                    $param = ':location' . $index;

                    $queryLocations[] = $param;

                    $params[$param] = $value;
                }

                $where[] = 'a.locationId IN (' . implode(', ', $queryLocations) . ')';
            }

            if (!empty($criteria['appointmentTags'])) {
                $where[] = $this->getTagsWhere((array)$criteria['appointmentTags'], $params);
            }

            if (isset($criteria['bookingId'])) {
                $where[] = 'cb.id = :bookingId';
                $params[':bookingId'] = $criteria['bookingId'];
            }

            if (isset($criteria['bookingIds'])) {
                $queryBookings = [];

                foreach ((array)$criteria['bookingIds'] as $index => $value) {
                    $param = ':bookingId' . $index;

                    $queryBookings[] = $param;

                    $params[$param] = $value;
                }

                $where[] = 'cb.id IN (' . implode(', ', $queryBookings) . ')';
            }

            if (isset($criteria['bookingCouponId'])) {
                $where[] = 'cb.couponId = :bookingCouponId';
                $params[':bookingCouponId'] = $criteria['bookingCouponId'];
            }

            if (isset($criteria['parentId'])) {
                $where[] = 'a.parentId = :parentId';
                $params[':parentId'] = $criteria['parentId'];
            }

            if (!empty($criteria['packageCustomerServices'])) {
                $queryPackageCustomerService = [];

                foreach ($criteria['packageCustomerServices'] as $index => $value) {
                    $param = ':packageCustomerServices' . $index;

                    $queryPackageCustomerService[] = $param;

                    $params[$param] = $value;
                }

                $where[] = 'cb.packageCustomerServiceId IN (' . implode(', ', $queryPackageCustomerService) . ')';
            }

            $packagesJoin = '';
            if (!empty($criteria['packageId'])) {
                $where[] = 'pc.packageId = :packageId';
                $params[':packageId'] = $criteria['packageId'];

                $packagesJoin = "LEFT JOIN {$this->packagesCustomersServicesTable} pcs ON pcs.id = cb.packageCustomerServiceId
                                 LEFT JOIN {$this->packagesCustomersTable} pc ON pcs.packageCustomerId = pc.id";
            } elseif (!empty($criteria['packageCustomerId'])) {
                $where[] = 'pc.id = :packageCustomerId';
                $params[':packageCustomerId'] = $criteria['packageCustomerId'];

                $packagesJoin = "LEFT JOIN {$this->packagesCustomersServicesTable} pcs ON pcs.id = cb.packageCustomerServiceId
                                 LEFT JOIN {$this->packagesCustomersTable} pc ON pcs.packageCustomerId = pc.id";
            } elseif (!empty($criteria['joinPackages'])) {
                $packagesJoin = "LEFT JOIN {$this->packagesCustomersServicesTable} pcs ON pcs.id = cb.packageCustomerServiceId
                                 LEFT JOIN {$this->packagesCustomersTable} pc ON pcs.packageCustomerId = pc.id";
            }

            $packageCustomersJoin = '';
            if (!empty($criteria['packageCustomers'])) {
                $queryPackageCustomers = [];

                foreach ($criteria['packageCustomers'] as $index => $value) {
                    $param = ':packageCustomer' . $index;

                    $queryPackageCustomers[] = $param;

                    $params[$param] = $value;
                }

                $where[] = 'pcs.packageCustomerId IN (' . implode(', ', $queryPackageCustomers) . ')';

                $packageCustomersJoin = "LEFT JOIN {$this->packagesCustomersServicesTable} pcs ON pcs.id = cb.packageCustomerServiceId";
            }


            $servicesFields = '
                s.id AS service_id,
                s.name AS service_name,
                s.description AS service_description,
                s.color AS service_color,
                s.price AS service_price,
                s.status AS service_status,
                s.categoryId AS service_categoryId,
                s.minCapacity AS service_minCapacity,
                s.maxCapacity AS service_maxCapacity,
                s.timeAfter AS service_timeAfter,
                s.timeBefore AS service_timeBefore,
                s.duration AS service_duration,
                s.settings AS service_settings,
            ';

            $servicesJoin = "INNER JOIN {$this->servicesTable} s ON s.id = a.serviceId";

            if (!empty($criteria['skipServices'])) {
                $servicesFields = '';

                $servicesJoin = '';
            }

            $providersFields = '
                pu.id AS provider_id,
                pu.firstName AS provider_firstName,
                pu.lastName AS provider_lastName,
                pu.email AS provider_email,
                pu.note AS provider_note,
                pu.description AS provider_description,
                pu.phone AS provider_phone,
                pu.countryPhoneIso AS provider_countryPhoneIso,
                pu.gender AS provider_gender,
                pu.translations AS provider_translations,
                pu.timeZone AS provider_timeZone,
                pu.badgeId AS provider_badgeId,
                pu.pictureFullPath AS provider_pictureFullPath,
                pu.pictureThumbPath AS provider_pictureThumbPath,
                pu.zoomUserId AS provider_zoomUserId,
            ';

            $providersJoin = "INNER JOIN {$this->usersTable} pu ON pu.id = a.providerId";

            if (!empty($criteria['skipProviders'])) {
                $providersFields = '';

                $providersJoin = '';
            }

            $locationsTable = LocationsTable::getTableName();

            $locationsFields = '';

            $locationsJoin = '';

            if (!empty($criteria['withLocations'])) {
                $locationsFields = '
                    l.id AS location_id,
                    l.name AS location_name,
                    l.address AS location_address,
                ';

                $locationsJoin = "LEFT JOIN {$locationsTable} l ON l.id = a.locationId";
            }

            $customersFields = '
                cu.id AS customer_id,
                cu.firstName AS customer_firstName,
                cu.lastName AS customer_lastName,
                cu.email AS customer_email,
                cu.note AS customer_note,
                cu.phone AS customer_phone,
                cu.countryPhoneIso AS customer_countryPhoneIso,
                cu.gender AS customer_gender,
                cu.status AS customer_status,
                bu.id AS bookedBy_id,
                bu.firstName AS bookedBy_firstName,
                bu.lastName AS bookedBy_lastName,
                bu.email AS bookedBy_email,
                bu.phone AS bookedBy_phone,
            ';

            $customersJoin = "INNER JOIN {$this->usersTable} cu ON cu.id = cb.customerId
                LEFT JOIN {$this->usersTable} bu ON bu.id = cb.bookedById";

            if (!empty($criteria['skipCustomers'])) {
                $customersFields = '';

                $customersJoin = '';
            }

            $paymentsFields = '
                p.id AS payment_id,
                p.packageCustomerId AS payment_packageCustomerId,
                p.amount AS payment_amount,
                p.dateTime AS payment_dateTime,
                p.status AS payment_status,
                p.gateway AS payment_gateway,
                p.gatewayTitle AS payment_gatewayTitle,
                p.transactionId AS payment_transactionId,
                p.data AS payment_data,
                p.parentId AS payment_parentId,
                p.wcOrderId AS payment_wcOrderId,
                p.wcOrderItemId AS payment_wcOrderItemId,
                p.created AS payment_created,
            ';

            $paymentsJoin = "LEFT JOIN {$this->paymentsTable} p ON p.customerBookingId = cb.id";

            if (!empty($criteria['skipPayments'])) {
                $paymentsFields = '';

                $paymentsJoin = '';
            }

            if (!empty($criteria['joinPackages'])) {
                $paymentsJoin .= " || p.packageCustomerId = pc.id";
            }

            $bookingExtrasFields = '
                cbe.id AS bookingExtra_id,
                cbe.extraId AS bookingExtra_extraId,
                cbe.customerBookingId AS bookingExtra_customerBookingId,
                cbe.quantity AS bookingExtra_quantity,
                cbe.price AS bookingExtra_price,
                cbe.tax AS bookingExtra_tax,
                cbe.aggregatedPrice AS bookingExtra_aggregatedPrice,
            ';

            $bookingExtrasJoin = "LEFT JOIN {$this->customerBookingsExtrasTable} cbe ON cbe.customerBookingId = cb.id";

            if (!empty($criteria['skipExtras'])) {
                $bookingExtrasFields = '';

                $bookingExtrasJoin = '';
            }

            $couponsFields = '
                c.id AS coupon_id,
                c.code AS coupon_code,
                c.discount AS coupon_discount,
                c.deduction AS coupon_deduction,
                c.expirationDate AS coupon_expirationDate,
                c.startDate AS coupon_startDate,
                c.limit AS coupon_limit,
                c.customerLimit AS coupon_customerLimit,
                c.status AS coupon_status,
            ';

            $couponsJoin = "LEFT JOIN {$this->couponsTable} c ON c.id = cb.couponId";

            if (!empty($criteria['skipCoupons'])) {
                $couponsFields = '';

                $couponsJoin = '';
            }

            $bookingsFields = '
                cb.id AS booking_id,
                cb.customerId AS booking_customerId,
                cb.bookedById AS booking_bookedById,
                cb.status AS booking_status,
                cb.price AS booking_price,
                cb.tax AS booking_tax,
                cb.persons AS booking_persons,
                cb.customFields AS booking_customFields,
                cb.info AS booking_info,
                cb.aggregatedPrice AS booking_aggregatedPrice,
                cb.packageCustomerServiceId AS booking_packageCustomerServiceId,
                cb.duration AS booking_duration,
                cb.created AS booking_created,
                cb.tax AS booking_tax,
            ';

            $bookingsJoin = "INNER JOIN {$this->bookingsTable} cb ON cb.appointmentId = a.id";

            if (!empty($criteria['skipBookings'])) {
                $bookingsFields = '';

                $bookingsJoin = '';
            }

            $where = $where ? 'WHERE ' . implode(' AND ', $where) : '';

            $order = "ORDER BY a.bookingStart";
            if (!empty($criteria['sort'])) {
                $column = $criteria['sort'][0] === '-' ? substr($criteria['sort'], 1) : $criteria['sort'];
                $orderColumn = 'a.bookingStart';
                switch ($column) {
                    case 'id':
                        $orderColumn = 'a.id';
                        break;
                    case 'customer':
                        $orderColumn = 'CONCAT(cu.firstName, \' \', cu.lastName), a.bookingStart';
                        break;
                    case 'service':
                        $orderColumn = 's.name, a.bookingStart';
                        break;
                    case 'created':
                        $orderColumn = 'cb.created';
                        break;
                }
                $orderDirection = $criteria['sort'][0] === '-' ? 'DESC' : 'ASC';
                $order = "ORDER BY {$orderColumn} {$orderDirection}, a.id";
            }

            $statement = $this->connection->prepare(
                "SELECT
                    {$customersFields}
                    {$bookingExtrasFields}
                    {$providersFields}
                    {$locationsFields}
                    {$servicesFields}
                    {$paymentsFields}
                    {$couponsFields}
                    {$bookingsFields}
                    a.id AS appointment_id,
                    a.bookingStart AS appointment_bookingStart,
                    a.bookingEnd AS appointment_bookingEnd,
                    a.notifyParticipants AS appointment_notifyParticipants,
                    a.internalNotes AS appointment_internalNotes,
                    a.status AS appointment_status,
                    a.serviceId AS appointment_serviceId,
                    a.providerId AS appointment_providerId,
                    a.locationId AS appointment_locationId,
                    a.googleCalendarEventId AS appointment_google_calendar_event_id,
                    a.googleMeetUrl AS appointment_google_meet_url,
                    a.outlookCalendarEventId AS appointment_outlook_calendar_event_id,
                    a.microsoftTeamsUrl AS appointment_microsoft_teams_url,
                    a.appleCalendarEventId AS appointment_apple_calendar_event_id,
                    a.zoomMeeting AS appointment_zoom_meeting,
                    a.lessonSpace AS appointment_lesson_space,
                    a.parentId AS appointment_parentId
                FROM {$this->table} a
                {$bookingsJoin}
                {$packagesJoin}
                {$packageCustomersJoin}
                {$customersJoin}
                {$providersJoin}
                {$locationsJoin}
                {$servicesJoin}
                {$paymentsJoin}
                {$bookingExtrasJoin}
                {$couponsJoin}
                {$where}
                {$order}"
            );

            $statement->execute($params);

            $rows = $statement->fetchAll();
        } catch (\Exception $e) {
            throw new QueryExecutionException('Unable to find by id in ' . __CLASS__ . '. ' . $e->getMessage(), $e->getCode(), $e);
        }

        return call_user_func([static::FACTORY, 'createCollection'], $rows);
    }

    /**
     * @return Collection $criteria
     * @throws QueryExecutionException
     */
    public function getAppointmentsWithoutBookings()
    {
        try {
            $statement = $this->connection->query(
                "SELECT
                a.id AS appointment_id,
                a.bookingStart AS appointment_bookingStart,
                a.bookingEnd AS appointment_bookingEnd,
                a.providerId AS appointment_providerId,
                a.serviceId AS appointment_serviceId,
                a.status AS appointment_status,
                a.googleCalendarEventId as appointment_google_calendar_event_id,
                a.googleMeetUrl AS appointment_google_meet_url,
                a.outlookCalendarEventId AS appointment_outlook_calendar_event_id,
                a.microsoftTeamsUrl AS appointment_microsoft_teams_url,
                a.appleCalendarEventId AS appointment_apple_calendar_event_id,
                a.notifyParticipants AS appointment_notifyParticipants
                FROM {$this->table} a WHERE NOT EXISTS (
                  SELECT 1
                  FROM {$this->bookingsTable} cb
                  WHERE cb.appointmentId = a.id
                )"
            );

            $rows = $statement->fetchAll();
        } catch (\Exception $e) {
            throw new QueryExecutionException('Unable to find data from ' . __CLASS__ . '. ' . $e->getMessage(), $e->getCode(), $e);
        }

        return call_user_func([static::FACTORY, 'createCollection'], $rows);
    }

    /**
     * @param array $criteria
     * @param null $itemsPerPage
     * @return Collection
     * @throws QueryExecutionException
     */
    public function getPeriodAppointments($criteria, $itemsPerPage = null): Collection
    {
        $params = [];

        $where = [];

        if (!empty($criteria['appointments'])) {
            $queryAppointments = [];

            foreach ((array)$criteria['appointments'] as $index => $value) {
                $param = ':id' . $index;

                $queryAppointments[] = $param;

                $params[$param] = $value;
            }

            $where[] = 'a.id IN (' . implode(', ', $queryAppointments) . ')';
        }

        if (!empty($criteria['dates'])) {
            if (isset($criteria['dates'][0], $criteria['dates'][1])) {
                $whereStart = "(a.bookingStart BETWEEN :bookingFrom AND :bookingTo)";

                $params[':bookingFrom'] = DateTimeService::getCustomDateTimeInUtc($criteria['dates'][0]);

                $params[':bookingTo'] = DateTimeService::getCustomDateTimeInUtc($criteria['dates'][1]);

                $whereEnd = '';
                if (!empty($criteria['endsInDateRange'])) {
                    $whereEnd = "OR (a.bookingEnd BETWEEN :bookingFrom2 AND :bookingTo2)";
                    $params[':bookingFrom2'] = $params[':bookingFrom'];
                    $params[':bookingTo2']   = $params[':bookingTo'];
                }

                $where[] = "({$whereStart} {$whereEnd})";
            } elseif (isset($criteria['dates'][0])) {
                $where[] = "(a.bookingStart >= :bookingFrom)";

                $params[':bookingFrom'] = DateTimeService::getCustomDateTimeInUtc($criteria['dates'][0]);
            } elseif (isset($criteria['dates'][1])) {
                $where[] = "(a.bookingStart <= :bookingTo)";

                $params[':bookingTo'] = DateTimeService::getCustomDateTimeInUtc($criteria['dates'][1]);
            } else {
                $where[] = "(a.bookingStart > :bookingFrom)";

                $params[':bookingFrom'] = DateTimeService::getNowDateTimeInUtc();
            }
        }

        $whereOr = [];
        if (!empty($criteria['search'])) {
            if (!empty($criteria['search']['services'])) {
                $queryServices = [];

                foreach ((array)$criteria['search']['services'] as $index => $value) {
                    $param = ':service' . $index;

                    $queryServices[] = $param;

                    $params[$param] = $value;
                }

                $whereOr[] = 'a.serviceId IN (' . implode(', ', $queryServices) . ')';
            }

            if (!empty($criteria['search']['providers'])) {
                $queryProviders = [];

                foreach ((array)$criteria['search']['providers'] as $index => $value) {
                    $param = ':provider' . $index;

                    $queryProviders[] = $param;

                    $params[$param] = $value;
                }

                $whereOr[] = 'a.providerId IN (' . implode(', ', $queryProviders) . ')';
            }
            if (empty($criteria['skipBookings']) && !empty($criteria['search']['customers'])) {
                $whereOr[] = $this->getCustomersOrBookersWhere(
                    'cb',
                    (array)$criteria['search']['customers'],
                    $params,
                    ':customer'
                );
            }
        }

        if (!empty($criteria['searchTerm'])) {
            $params[':search'] = LikeSearchHelper::contains($criteria['searchTerm']);

            $whereOr[] = 'a.id LIKE :search';
        }

        if (!empty($criteria['services'])) {
            $queryServices = [];

            foreach ((array)$criteria['services'] as $index => $value) {
                $param = ':service' . $index;

                $queryServices[] = $param;

                $params[$param] = $value;
            }

            $where[] = 'a.serviceId IN (' . implode(', ', $queryServices) . ')';
        }

        if (!empty($criteria['providers'])) {
            $queryProviders = [];

            foreach ((array)$criteria['providers'] as $index => $value) {
                $param = ':provider' . $index;

                $queryProviders[] = $param;

                $params[$param] = $value;
            }

            $where[] = 'a.providerId IN (' . implode(', ', $queryProviders) . ')';
        }

        if (!empty($criteria['locations'])) {
            $queryLocations = [];

            foreach ((array)$criteria['locations'] as $index => $value) {
                $param = ':location' . $index;

                $queryLocations[] = $param;

                $params[$param] = $value;
            }

            $where[] = 'a.locationId IN (' . implode(', ', $queryLocations) . ')';
        }

        if (!empty($criteria['appointmentTags'])) {
            $where[] = $this->getTagsWhere((array)$criteria['appointmentTags'], $params);
        }

        $bookingsJoin = "INNER JOIN {$this->bookingsTable} cb ON cb.appointmentId = a.id";

        if (!empty($criteria['skipBookings']) && empty($criteria['customersOrBookers'])) {
            $bookingsJoin = '';
        }

        if (empty($criteria['skipBookings']) && !empty($criteria['customers'])) {
            $queryCustomers = [];

            foreach ((array)$criteria['customers'] as $index => $value) {
                $param = ':customer' . $index;

                $queryCustomers[] = $param;

                $params[$param] = $value;
            }

            $where[] = 'cb.customerId IN (' . implode(', ', $queryCustomers) . ')';
        }

        if (!empty($criteria['customersOrBookers'])) {
            $where[] = $this->getCustomersOrBookersWhere('cb', $criteria['customersOrBookers'], $params);
        }

        // TODO: Redesign - replace 'customerId' parameter with 'customers' on all /appointments calls and remove this part
        if (empty($criteria['skipBookings']) && isset($criteria['customerId'])) {
            $where[] = 'cb.customerId = :customerId';
            $params[':customerId'] = $criteria['customerId'];
        }

        if (isset($criteria['providerId'])) {
            $where[] = 'a.providerId = :providerId';
            $params[':providerId'] = $criteria['providerId'];
        }

        if (array_key_exists('status', $criteria)) {
            if (!is_array($criteria['status'])) {
                $criteria['status'] = [$criteria['status']];
            }
            $queryStatuses = [];

            foreach ((array)$criteria['status'] as $index => $value) {
                $param = ':status' . $index;

                $queryStatuses[] = $param;

                $params[$param] = $value;
            }

            $where[] = 'a.status IN (' . implode(', ', $queryStatuses) . ')';
        }

        $limit = $this->getLimit(
            !empty($criteria['page']) ? (int)$criteria['page'] : 0,
            (int)$itemsPerPage
        );

        if (!empty($whereOr)) {
            $where[] = '(' . implode(' OR ', $whereOr) . ')';
        }

        $where = $where ? 'WHERE ' . implode(' AND ', $where) : '';

        $order = "ORDER BY a.bookingStart";
        $orderJoins = '';
        if (!empty($criteria['sort'])) {
            $column = $criteria['sort'][0] === '-' ? substr($criteria['sort'], 1) : $criteria['sort'];
            $orderColumn = 'a.bookingStart';
            switch ($column) {
                case 'id':
                    $orderColumn = 'a.id';
                    break;
                case 'customer':
                    $orderColumn = 'CONCAT(u.firstName, \' \', u.lastName), a.bookingStart';
                    $bookingsJoin = "INNER JOIN {$this->bookingsTable} cb ON cb.appointmentId = a.id";
                    $orderJoins = "INNER JOIN {$this->usersTable} u ON u.id = cb.customerId";
                    break;
                case 'service':
                    $orderColumn = 's.name, a.bookingStart';
                    $orderJoins = "INNER JOIN {$this->servicesTable} s ON s.id = a.serviceId";
                    break;
            }
            $orderDirection = $criteria['sort'][0] === '-' ? 'DESC' : 'ASC';
            $order = "ORDER BY {$orderColumn} {$orderDirection}";
        }

        try {
            $statement = $this->connection->prepare(
                "SELECT
                    a.id AS appointment_id,
                    a.bookingStart AS appointment_bookingStart,
                    a.bookingEnd AS appointment_bookingEnd,
                    a.notifyParticipants AS appointment_notifyParticipants,
                    a.internalNotes AS appointment_internalNotes,
                    a.status AS appointment_status,
                    a.serviceId AS appointment_serviceId,
                    a.providerId AS appointment_providerId,
                    a.locationId AS appointment_locationId,
                    a.googleCalendarEventId AS appointment_google_calendar_event_id,
                    a.googleMeetUrl AS appointment_google_meet_url,
                    a.outlookCalendarEventId AS appointment_outlook_calendar_event_id,
                    a.microsoftTeamsUrl AS appointment_microsoft_teams_url,
                    a.appleCalendarEventId AS appointment_apple_calendar_event_id,
                    a.zoomMeeting AS appointment_zoom_meeting,
                    a.lessonSpace AS appointment_lesson_space,
                    a.parentId AS appointment_parentId
                FROM {$this->table} a
                {$bookingsJoin}
                {$orderJoins}
                {$where}
                GROUP BY a.id
                {$order}
                {$limit}
                "
            );

            $statement->execute($params);

            $rows = $statement->fetchAll();
        } catch (\Exception $e) {
            throw new QueryExecutionException('Unable to find by id in ' . __CLASS__ . '. ' . $e->getMessage(), $e->getCode(), $e);
        }

        return call_user_func([static::FACTORY, 'createCollection'], $rows);
    }

    /**
     * @param array $criteria
     * @return int
     * @throws QueryExecutionException
     */
    public function getPeriodAppointmentsCount($criteria): int
    {
        $params = [];

        $where = [];

        if (!empty($criteria['dates'])) {
            if (isset($criteria['dates'][0], $criteria['dates'][1])) {
                $where[] = "(a.bookingStart BETWEEN :bookingFrom AND :bookingTo)";

                $params[':bookingFrom'] = DateTimeService::getCustomDateTimeInUtc($criteria['dates'][0]);

                $params[':bookingTo'] = DateTimeService::getCustomDateTimeInUtc($criteria['dates'][1]);
            } elseif (isset($criteria['dates'][0])) {
                $where[] = "(a.bookingStart >= :bookingFrom)";

                $params[':bookingFrom'] = DateTimeService::getCustomDateTimeInUtc($criteria['dates'][0]);
            } elseif (isset($criteria['dates'][1])) {
                $where[] = "(a.bookingStart <= :bookingTo)";

                $params[':bookingTo'] = DateTimeService::getCustomDateTimeInUtc($criteria['dates'][1]);
            } else {
                $where[] = "(a.bookingStart > :bookingFrom)";

                $params[':bookingFrom'] = DateTimeService::getNowDateTimeInUtc();
            }
        }

        if (!empty($criteria['services'])) {
            $queryServices = [];

            foreach ((array)$criteria['services'] as $index => $value) {
                $param = ':service' . $index;

                $queryServices[] = $param;

                $params[$param] = $value;
            }

            $where[] = 'a.serviceId IN (' . implode(', ', $queryServices) . ')';
        }

        if (!empty($criteria['providers'])) {
            $queryProviders = [];

            foreach ((array)$criteria['providers'] as $index => $value) {
                $param = ':provider' . $index;

                $queryProviders[] = $param;

                $params[$param] = $value;
            }

            $where[] = 'a.providerId IN (' . implode(', ', $queryProviders) . ')';
        }

        $whereOr = [];
        if (!empty($criteria['search'])) {
            if (!empty($criteria['search']['services'])) {
                $queryServices = [];

                foreach ((array)$criteria['search']['services'] as $index => $value) {
                    $param = ':service' . $index;

                    $queryServices[] = $param;

                    $params[$param] = $value;
                }

                $whereOr[] = 'a.serviceId IN (' . implode(', ', $queryServices) . ')';
            }

            if (!empty($criteria['search']['providers'])) {
                $queryProviders = [];

                foreach ((array)$criteria['search']['providers'] as $index => $value) {
                    $param = ':provider' . $index;

                    $queryProviders[] = $param;

                    $params[$param] = $value;
                }

                $whereOr[] = 'a.providerId IN (' . implode(', ', $queryProviders) . ')';
            }
            if (empty($criteria['skipBookings']) && !empty($criteria['search']['customers'])) {
                $whereOr[] = $this->getCustomersOrBookersWhere(
                    'cb',
                    (array)$criteria['search']['customers'],
                    $params,
                    ':customer'
                );
            }
        }

        if (!empty($criteria['searchTerm'])) {
            $params[':search'] = LikeSearchHelper::contains($criteria['searchTerm']);

            $whereOr[] = 'a.id LIKE :search';
        }

        if (!empty($criteria['customers'])) {
            $queryCustomers = [];

            foreach ((array)$criteria['customers'] as $index => $value) {
                $param = ':customer' . $index;

                $queryCustomers[] = $param;

                $params[$param] = $value;
            }

            $where[] = 'cb.customerId IN (' . implode(', ', $queryCustomers) . ')';
        }

        if (!empty($criteria['customersOrBookers'])) {
            $where[] = $this->getCustomersOrBookersWhere('cb', $criteria['customersOrBookers'], $params);
        }

        if (isset($criteria['customerId'])) {
            $where[] = 'cb.customerId = :customerId';
            $params[':customerId'] = $criteria['customerId'];
        }

        if (isset($criteria['providerId'])) {
            $where[] = 'a.providerId = :providerId';
            $params[':providerId'] = $criteria['providerId'];
        }

        if (array_key_exists('status', $criteria)) {
            if (!is_array($criteria['status'])) {
                $criteria['status'] = [$criteria['status']];
            }
            $queryStatuses = [];

            foreach ((array)$criteria['status'] as $index => $value) {
                $param = ':status' . $index;

                $queryStatuses[] = $param;

                $params[$param] = $value;
            }

            $where[] = 'a.status IN (' . implode(', ', $queryStatuses) . ')';
        }

        $customerBookingJoin =
            !empty($criteria['customers']) || !empty($criteria['customersOrBookers']) || isset($criteria['customerId']) ?
            "INNER JOIN {$this->bookingsTable} cb ON cb.appointmentId = a.id" : '';

        if (!empty($whereOr)) {
            $where[] = '(' . implode(' OR ', $whereOr) . ')';
        }

        $where = $where ? 'WHERE ' . implode(' AND ', $where) : '';

        try {
            $statement = $this->connection->prepare(
                "SELECT
                    COUNT(DISTINCT a.id) AS count
                FROM {$this->table} a
                {$customerBookingJoin}
                {$where}
                ORDER BY a.bookingStart
                "
            );

            $statement->execute($params);

            $rows = (int)$statement->fetch()['count'];
        } catch (\Exception $e) {
            throw new QueryExecutionException('Unable to find by id in ' . __CLASS__ . '. ' . $e->getMessage(), $e->getCode(), $e);
        }

        return $rows;
    }

    /**
     * @return int
     * @throws QueryExecutionException
     */
    public function getAppointmentsCount(): int
    {
        return $this->countAppointments();
    }

    /**
     * @return int
     * @throws QueryExecutionException
     */
    public function getApprovedAppointmentsCount(): int
    {
        return $this->countAppointments(BookingStatus::APPROVED);
    }

    /**
     * @param string|null $status
     *
     * @return int
     * @throws QueryExecutionException
     */
    private function countAppointments(?string $status = null): int
    {
        $sql = "SELECT COUNT(*) AS count FROM {$this->table}";

        $params = [];

        if ($status !== null) {
            $sql .= ' WHERE status = :status';
            $params[':status'] = $status;
        }

        try {
            $statement = $this->connection->prepare($sql);
            $statement->execute($params);

            return (int) $statement->fetch()['count'];
        } catch (\Exception $e) {
            throw new QueryExecutionException(
                'Unable to count appointments in ' . __CLASS__ . '. ' . $e->getMessage(),
                $e->getCode(),
                $e
            );
        }
    }

    /**
     * @param Service $service
     * @param int $customerId
     * @param \DateTime $appointmentStart
     * @param int $bookingId
     * @return Collection
     * @throws QueryExecutionException
     */
    public function getRelevantAppointmentsCount($service, $customerId, $appointmentStart, $limitPerCustomer, $serviceSpecific, $bookingId = null)
    {
        $params = [
            ':customerId' => $customerId
        ];

        $paymentTableJoin = '';
        $compareToDate    = 'a.bookingStart';

        if ($limitPerCustomer['from'] === 'bookingDate') {
            $appointmentStart = DateTimeService::getCustomDateTimeObject(
                $appointmentStart->format('Y-m-d H:i')
            )->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i');
        } else {
            $paymentTableJoin = 'INNER JOIN ' . $this->paymentsTable . ' p ON p.customerBookingId = cb.id';
            $appointmentStart = DateTimeService::getNowDateTimeObject()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i');
            $compareToDate    = 'p.created';
        }

        $intervalString = "interval " . $limitPerCustomer['period'] . " " . $limitPerCustomer['timeFrame'];

        $where = "(STR_TO_DATE('" . $appointmentStart . "', '%Y-%m-%d %H:%i:%s') BETWEEN " .
            "(" . $compareToDate . " - " . $intervalString . " + interval 1 second)"
            . " AND (" .
            $compareToDate . " + " . $intervalString . " - interval 1 second))";  //+ interval 2 day

        if ($serviceSpecific) {
            $where .= " AND a.serviceId = :serviceId";
            $params[':serviceId'] = $service->getId()->getValue();
        }

        if ($bookingId) {
            $where .= " AND cb.id <> :bookingId";
            $params[':bookingId'] = $bookingId;
        }

        try {
            $statement = $this->connection->prepare(
                "SELECT COUNT(DISTINCT a.id) AS count
                    FROM {$this->table} a 
                    INNER JOIN {$this->bookingsTable} cb 
                    ON cb.appointmentId = a.id 
                    {$paymentTableJoin}
                    WHERE 
                        cb.customerId = :customerId 
                        AND {$where} 
                        AND (a.status = 'approved' OR a.status = 'pending') 
                        AND (cb.status = 'approved' OR cb.status = 'pending')
                "
            );

            $statement->execute($params);

            $rows = $statement->fetch()['count'];
        } catch (\Exception $e) {
            throw new QueryExecutionException('Unable to find by id in ' . __CLASS__ . '. ' . $e->getMessage(), $e->getCode(), $e);
        }

        return $rows;
    }

    /**
     * @param $providerIds
     *
     * @return array
     * @throws QueryExecutionException
     */
    public function getLastBookedEmployee($providerIds)
    {
        try {
            $params = [];

            $queryProviders = [];

            $where = '';

            if (!empty($providerIds)) {
                foreach ($providerIds as $index => $value) {
                    $param = ':provider' . $index;

                    $queryProviders[] = $param;

                    $params[$param] = $value;
                }

                $where = ' AND a.providerId IN (' . implode(', ', $queryProviders) . ')';
            }

            $statement = $this->connection->prepare(
                "SELECT a.providerId
                    FROM {$this->table} a 
                    JOIN {$this->bookingsTable} cb ON cb.appointmentId = a.id
                     WHERE (a.status = 'approved' OR a.status = 'pending') AND (cb.status = 'approved' OR cb.status = 'pending')
                     {$where}
                    ORDER BY cb.created DESC, a.id DESC LIMIT 1;
                "
            );

            $statement->execute($params);

            $rows = $statement->fetchAll(Statement::FETCH_COLUMN);
        } catch (\Exception $e) {
            throw new QueryExecutionException('Unable to find by id in ' . __CLASS__ . '. ' . $e->getMessage(), $e->getCode(), $e);
        }

        return !empty($rows) ? $rows[0] : $providerIds[0];
    }

    /**
     * @param string $field
     * @param mixed  $value
     *
     * @return Collection
     * @throws QueryExecutionException
     */
    public function getByFieldValue($field, $value): Collection
    {
        if (
            !in_array(
                $field,
                [
                    'googleCalendarEventId',
                    'outlookCalendarEventId',
                ],
                true
            )
        ) {
            throw new QueryExecutionException("Invalid field $field for " . __CLASS__);
        }

        try {
            $statement = $this->connection->prepare(
                "SELECT
                    a.id AS appointment_id,
                    a.bookingStart AS appointment_bookingStart,
                    a.bookingEnd AS appointment_bookingEnd,
                    a.notifyParticipants AS appointment_notifyParticipants,
                    a.createPaymentLinks AS appointment_createPaymentLinks,
                    a.internalNotes AS appointment_internalNotes,
                    a.status AS appointment_status,
                    a.serviceId AS appointment_serviceId,
                    a.providerId AS appointment_providerId,
                    a.locationId AS appointment_locationId,
                    a.googleCalendarEventId AS appointment_google_calendar_event_id,
                    a.googleMeetUrl AS appointment_google_meet_url,
                    a.outlookCalendarEventId AS appointment_outlook_calendar_event_id,
                    a.microsoftTeamsUrl AS appointment_microsoft_teams_url,
                    a.appleCalendarEventId AS appointment_apple_calendar_event_id,
                    a.zoomMeeting AS appointment_zoom_meeting,
                    a.lessonSpace AS appointment_lesson_space,
                    a.parentId AS appointment_parentId,
                    
                    cb.id AS booking_id,
                    cb.customerId AS booking_customerId,
                    cb.bookedById AS booking_bookedById,
                    cb.status AS booking_status,
                    cb.price AS booking_price,
                    cb.persons AS booking_persons,
                    cb.customFields AS booking_customFields,
                    cb.info AS booking_info,
                    cb.aggregatedPrice AS booking_aggregatedPrice,
                    cb.utcOffset AS booking_utcOffset,
                    cb.packageCustomerServiceId AS booking_packageCustomerServiceId,
                    cb.duration AS booking_duration,
                    cb.created AS booking_created,
                    cb.tax AS booking_tax,
                    
                    cbe.id AS bookingExtra_id,
                    cbe.extraId AS bookingExtra_extraId,
                    cbe.customerBookingId AS bookingExtra_customerBookingId,
                    cbe.quantity AS bookingExtra_quantity,
                    cbe.price AS bookingExtra_price,
                    cbe.aggregatedPrice AS bookingExtra_aggregatedPrice,
                    cbe.tax AS bookingExtra_tax,
                    
                    p.id AS payment_id,
                    p.packageCustomerId AS payment_packageCustomerId,
                    p.amount AS payment_amount,
                    p.created AS payment_created,
                    p.invoiceNumber AS payment_invoiceNumber,
                    p.dateTime AS payment_dateTime,
                    p.status AS payment_status,
                    p.parentId AS payment_parentId,
                    p.gateway AS payment_gateway,
                    p.gatewayTitle AS payment_gatewayTitle,
                    p.transactionId AS payment_transactionId,
                    p.data AS payment_data,
                    p.wcOrderId AS payment_wcOrderId,
                    p.wcOrderItemId AS payment_wcOrderItemId
                FROM {$this->table} a
                INNER JOIN {$this->bookingsTable} cb ON cb.appointmentId = a.id
                LEFT JOIN {$this->paymentsTable} p ON p.customerBookingId = cb.id
                LEFT JOIN {$this->customerBookingsExtrasTable} cbe ON cbe.customerBookingId = cb.id
                WHERE a.{$field} = :id
                ORDER BY cb.id, p.id"
            );

            $statement->bindParam(':id', $value);

            $statement->execute();

            $rows = $statement->fetchAll();
        } catch (\Exception $e) {
            throw new QueryExecutionException("Unable to find appointments by $field in " . __CLASS__, $e->getCode(), $e);
        }

        // The factory already converts appointment_bookingStart/End out of UTC, so converting here as well
        // shifted every row by the site offset and made calendar pushes look like a reschedule.
        return call_user_func([static::FACTORY, 'createCollection'], $rows);
    }

    /**
     * Load appointment by Google event id without requiring booking rows (used for calendar push sync).
     *
     * @param string $googleEventId
     *
     * @return Appointment|null
     *
     * @throws QueryExecutionException
     * @throws \AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException
     */
    public function getByGoogleCalendarEventId($googleEventId)
    {
        try {
            $statement = $this->connection->prepare(
                "SELECT id FROM {$this->table} WHERE googleCalendarEventId = :eid LIMIT 1"
            );
            $statement->bindParam(':eid', $googleEventId);
            $statement->execute();
            $row = $statement->fetch();
        } catch (\Exception $e) {
            throw new QueryExecutionException('Unable to find by googleCalendarEventId in ' . __CLASS__, $e->getCode(), $e);
        }

        if (!$row || empty($row['id'])) {
            return null;
        }

        return $this->getByIdWithoutBookings((int)$row['id']);
    }

    /**
     * @param array<mixed>         $tagIds
     * @param array<string, mixed> $params
     *
     * @return string
     */
    private function getTagsWhere(array $tagIds, array &$params): string
    {
        $queryTags = [];

        foreach (array_values($tagIds) as $index => $value) {
            $param = ':tag' . $index;

            $queryTags[] = $param;

            $params[$param] = $value;
        }

        $params[':tagEntityType'] = Entities::APPOINTMENT;

        $tagsToEntitiesTable = TagsToEntitiesTable::getTableName();

        return "EXISTS (SELECT 1 FROM {$tagsToEntitiesTable} tte
            WHERE tte.entityId = a.id AND tte.entityType = :tagEntityType
            AND tte.tagId IN (" . implode(', ', $queryTags) . '))';
    }
}
