<?php

namespace AmeliaBooking\Application\Commands\Entities;

use AmeliaBooking\Application\Commands\CommandHandler;
use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Common\Exceptions\AccessDeniedException;
use AmeliaBooking\Application\Services\Bookable\BookableApplicationService;
use AmeliaBooking\Application\Services\Bookable\AbstractPackageApplicationService;
use AmeliaBooking\Application\Services\Booking\EventApplicationService;
use AmeliaBooking\Application\Services\CustomField\AbstractCustomFieldApplicationService;
use AmeliaBooking\Application\Services\Helper\HelperService;
use AmeliaBooking\Application\Services\Location\AbstractLocationApplicationService;
use AmeliaBooking\Application\Services\Resource\AbstractResourceApplicationService;
use AmeliaBooking\Application\Services\Settings\SecretSettings;
use AmeliaBooking\Application\Services\Tax\TaxApplicationService;
use AmeliaBooking\Application\Services\TimeSlot\TimeSlotService as ApplicationTimeSlotService;
use AmeliaBooking\Application\Services\User\ProviderApplicationService;
use AmeliaBooking\Application\Services\User\UserApplicationService;
use AmeliaBooking\Domain\Collection\Collection;
use AmeliaBooking\Domain\Common\Exceptions\AuthorizationException;
use AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException;
use AmeliaBooking\Domain\Entity\Bookable\Service\Package;
use AmeliaBooking\Domain\Entity\Bookable\Service\Service;
use AmeliaBooking\Domain\Entity\Booking\Event\Event;
use AmeliaBooking\Domain\Entity\Coupon\Coupon;
use AmeliaBooking\Domain\Entity\CustomField\CustomField;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Domain\Entity\User\AbstractUser;
use AmeliaBooking\Domain\Entity\User\Customer;
use AmeliaBooking\Domain\Entity\User\Provider;
use AmeliaBooking\Domain\Services\Booking\EventDomainService;
use AmeliaBooking\Domain\Services\DateTime\DateTimeService;
use AmeliaBooking\Domain\Services\Settings\SettingsService;
use AmeliaBooking\Domain\Services\User\ProviderService;
use AmeliaBooking\Domain\ValueObjects\String\Status;
use AmeliaBooking\Infrastructure\Common\Exceptions\NotFoundException;
use AmeliaBooking\Infrastructure\Common\Exceptions\QueryExecutionException;
use AmeliaBooking\Infrastructure\Licence\Licence as Licence;
use AmeliaBooking\Infrastructure\Repository\Bookable\Service\CategoryRepository;
use AmeliaBooking\Infrastructure\Repository\Bookable\Service\PackageRepository;
use AmeliaBooking\Infrastructure\Repository\Bookable\Service\ServiceRepository;
use AmeliaBooking\Infrastructure\Repository\Booking\Appointment\AppointmentRepository;
use AmeliaBooking\Infrastructure\Repository\Booking\Appointment\CustomerBookingRepository;
use AmeliaBooking\Infrastructure\Repository\Booking\Event\EventRepository;
use AmeliaBooking\Infrastructure\Repository\Booking\Event\EventTagsRepository;
use AmeliaBooking\Infrastructure\Repository\Coupon\CouponRepository;
use AmeliaBooking\Infrastructure\Repository\Tag\TagRepository;
use AmeliaBooking\Infrastructure\Repository\User\ProviderRepository;
use AmeliaBooking\Infrastructure\Repository\User\UserRepository;
use AmeliaBooking\Infrastructure\Services\LessonSpace\AbstractLessonSpaceService;
use AmeliaBooking\Infrastructure\Services\Mailchimp\AbstractMailchimpService;
use AmeliaBooking\Infrastructure\Services\Payment\SquareService;
use AmeliaBooking\Infrastructure\WP\Integrations\IvyForms\IvyFormsService;
use AmeliaBooking\Infrastructure\WP\Translations\BackendStrings;

class GetEntitiesCommandHandler extends CommandHandler
{
    /**
     * @throws AccessDeniedException
     * @throws InvalidArgumentException
     * @throws NotFoundException
     * @throws QueryExecutionException
     */
    public function handle(GetEntitiesCommand $command): CommandResult
    {
        /** @var UserApplicationService $userAS */
        $userAS = $this->container->get('application.user.service');

        /** @var EventDomainService $eventDS */
        $eventDS = $this->container->get('domain.booking.event.service');

        /** @var ProviderApplicationService $providerAS */
        $providerAS = $this->container->get('application.user.provider.service');

        /** @var AbstractCustomFieldApplicationService $customFieldAS */
        $customFieldAS = $this->container->get('application.customField.service');

        /** @var AbstractLocationApplicationService $locationAS */
        $locationAS = $this->container->get('application.location.service');

        /** @var ProviderService $providerService */
        $providerService = $this->container->get('domain.user.provider.service');

        try {
            /** @var AbstractUser $currentUser */
            $currentUser = $command->authorize();
        } catch (AuthorizationException $e) {
            $currentUser =  null;
        }

        $params = $command->getField('params');

        $params['types'] = !empty($params['types']) ? $params['types'] : [];

        $result = new CommandResult();

        $this->checkMandatoryFields($command);

        $allServices = new Collection();
        $services = new Collection();
        $locations = new Collection();
        $categories = new Collection();
        $events = new Collection();

        $resultData = [];

        /** @var SettingsService $settingsDS */
        $settingsDS = $this->container->get('domain.settings.service');

        $rolesSettings = $settingsDS->getCategorySettings('roles');

        /** Events */
        if (in_array(Entities::EVENTS, $params['types'], true)) {
            /** @var EventApplicationService $eventAS */
            $eventAS = $this->container->get('application.booking.event.service');

            $events = $eventAS->getEventsByCriteria(
                [
                    'dates' => [DateTimeService::getNowDateTime()],
                    'page'  => 1,
                ],
                [
                    'fetchEventsPeriods' => true,
                ],
                $settingsDS->getSetting('general', 'eventsFilterLimit') ?: 1000
            );

            $resultData['events'] = $eventDS->getShortcodeForEventList($this->container, $events->toArray());
        }

        /** Event Tags */
        if (in_array(Entities::TAGS, $params['types'], true)) {
            /** @var EventTagsRepository $eventTagsRepository */
            $eventTagsRepository = $this->container->get('domain.booking.event.tag.repository');

            $eventsTags = $eventTagsRepository->getAllDistinctByCriteria(
                $events->length() ? ['eventIds' => array_column($events->toArray(), 'id')] : []
            );

            $resultData['tags'] = $eventsTags->toArray();
        }

        /** Appointment Custom Tags (staff only, this endpoint also serves the public booking forms) */
        if (
            in_array(Entities::APPOINTMENT_TAGS, $params['types'], true) &&
            $settingsDS->isFeatureEnabled('appointmentTags') &&
            !$userAS->isCustomer($currentUser)
        ) {
            /** @var TagRepository $tagRepository */
            $tagRepository = $this->container->get('domain.tag.repository');

            $resultData['appointmentTags'] = $tagRepository->getByEntityType(Entities::APPOINTMENT)->toArray();
        }

        if (
            in_array(Entities::LOCATIONS, $params['types'], true) ||
            in_array(Entities::EMPLOYEES, $params['types'], true)
        ) {
            $locations = $locationAS->getAllOrderedByName();
        }

        /** Locations */
        if (in_array(Entities::LOCATIONS, $params['types'], true)) {
            $resultData['locations'] = $locations->toArray();
        }

        if (
            in_array(Entities::CATEGORIES, $params['types'], true) ||
            in_array(Entities::EMPLOYEES, $params['types'], true) ||
            in_array(Entities::COUPONS, $params['types'], true)
        ) {
            /** @var ServiceRepository $serviceRepository */
            $serviceRepository = $this->container->get('domain.bookable.service.repository');
            /** @var CategoryRepository $categoryRepository */
            $categoryRepository = $this->container->get('domain.bookable.category.repository');
            /** @var BookableApplicationService $bookableAS */
            $bookableAS = $this->container->get('application.bookable.service');

            $allServices = $serviceRepository->getAllArrayIndexedById();

            /** @var Service $service */
            foreach ($allServices->getItems() as $service) {
                if ($settingsDS->isFeatureEnabled('customPricing') === false) {
                    $service->setCustomPricing(null);
                }

                if (
                    $service->getStatus()->getValue() === Status::VISIBLE ||
                    Licence::isPremium() ||
                    ($currentUser && $currentUser->getType() === AbstractUser::USER_ROLE_ADMIN)
                ) {
                    $services->addItem($service, $service->getId()->getValue());
                }
            }

            $categories = $categoryRepository->getAllIndexedById();

            $bookableAS->addServicesToCategories($categories, $services);
        }

        /** Categories */
        if (in_array(Entities::CATEGORIES, $params['types'], true)) {
            $resultData['categories'] = $categories->toArray();
        }


        $resultData['customers'] = [];

        /** Customers */
        if (in_array(Entities::CUSTOMERS, $params['types'], true)) {
            /** @var UserRepository $userRepo */
            $userRepo = $this->getContainer()->get('domain.users.repository');

            $resultData['customers'] = [];

            if ($currentUser) {
                switch ($currentUser->getType()) {
                    case (AbstractUser::USER_ROLE_CUSTOMER):
                        if ($currentUser->getId()) {
                            /** @var Customer $customer */
                            $customer = $userRepo->getById($currentUser->getId()->getValue());

                            $resultData['customers'] = [$customer->toArray()];
                        }

                        break;

                    case (AbstractUser::USER_ROLE_PROVIDER):
                        /** @var Collection $customers */
                        $customers = empty($rolesSettings['allowReadAllCustomers'])
                            ? $userRepo->getProviderAllowedCustomers(
                                $currentUser->getId()->getValue()
                            )
                            : $userRepo->getAllWithAllowedBooking();

                        $resultData['customers'] = $customers->toArray();

                        break;

                    default:
                        /** @var Collection $customers */
                        $customers = $userRepo->getAllWithAllowedBooking();

                        $resultData['customers'] = $customers->toArray();
                }
            }

            $noShowTagEnabled = $settingsDS->isFeatureEnabled('noShowTag');

            if ($noShowTagEnabled && $resultData['customers']) {
                /** @var CustomerBookingRepository $bookingRepository */
                $bookingRepository = $this->container->get('domain.booking.customerBooking.repository');

                $usersIds = array_map(
                    function ($user) {
                        return $user['id'];
                    },
                    $resultData['customers']
                );

                $customersNoShowCount =  $bookingRepository->countByNoShowStatus($usersIds);

                $customersNoShowCount = $customersNoShowCount ? array_values($customersNoShowCount) : [];

                foreach ($resultData['customers'] as $key => $customer) {
                    $resultData['customers'][$key]['noShowCount'] = $customersNoShowCount[$key]['count'];
                }
            }
        }

        /** Providers */
        if (in_array(Entities::EMPLOYEES, $params['types'], true)) {
            /** @var ProviderRepository $providerRepository */
            $providerRepository = $this->container->get('domain.users.providers.repository');

            /** @var ApplicationTimeSlotService $applicationTimeSlotService */
            $applicationTimeSlotService = $this->container->get('application.timeSlot.service');

            $hasAdminPage = array_key_exists('page', $params) &&
                in_array($params['page'], [Entities::CALENDAR, Entities::APPOINTMENTS]);

            $isAdminPanelRequest = $currentUser &&
                in_array($currentUser->getType(), [AbstractUser::USER_ROLE_ADMIN, AbstractUser::USER_ROLE_MANAGER], true) &&
                (!array_key_exists('page', $params) || $params['page'] !== Entities::BOOKING);

            $currentSpecialDaysFrom = DateTimeService::getNowDateTimeObject()->modify('-1 days');

            $includePastSpecialDays = $isAdminPanelRequest && empty($params['dates']);

            $specialDaysFrom = $includePastSpecialDays
                ? $applicationTimeSlotService->getMinimumDateTimeForBooking('', false, '0')->modify('-1 days')
                : $currentSpecialDaysFrom;

            $providers = $providerRepository->getWithSchedule(
                [
                    'dates' => !empty($params['dates']) ? $params['dates'] : [
                        $specialDaysFrom->format('Y-m-d H:i:s')
                    ],
                    'fetchCalendars' => $currentUser && $currentUser->getType() === AbstractUser::USER_ROLE_ADMIN,
                ]
            );

            /** @var Provider $provider */
            foreach ($providers->getItems() as $provider) {
                $providerService->setProviderServices($provider, $services, true);
            }

            $employees = null;

            if (($hasAdminPage || $isAdminPanelRequest) && $userAS->isAdminAndAllowedToBookAtAnyTime()) {
                if (!$hasAdminPage) {
                    $employees = $providers->toArray();
                }

                $providerService->setProvidersAlwaysAvailable($providers);
            }

            $resultData['entitiesRelations'] = [];

            /** @var Provider $provider */
            foreach ($providers->getItems() as $providerId => $provider) {
                if ($data = $providerAS->getProviderServiceLocations($provider, $locations, $services, $isAdminPanelRequest)) {
                    $resultData['entitiesRelations'][$providerId] = $data;
                }
            }

            $employees = $employees ?? $providers->toArray();

            if ($includePastSpecialDays) {
                $employees = $this->removeEndedScheduleItems($employees, $currentSpecialDaysFrom);
            }

            $resultData['employees'] = $providerAS->removeAllExceptUser(
                $employees,
                (array_key_exists('page', $params) && $params['page'] === Entities::BOOKING) ?
                    null : $currentUser
            );

            if (array_key_exists('page', $params) && $params['page'] === Entities::BOOKING) {
                $resultData['employees'] = $providerAS->filterEmployeesByEntitiesRelations(
                    $resultData['employees'],
                    $resultData['entitiesRelations']
                );
            }

            foreach ($resultData['employees'] as &$employee) {
                if (empty($employee['id'])) {
                    continue;
                }

                $employeeId = (int)$employee['id'];

                if ($settingsDS->isFeatureEnabled('googleCalendar')) {
                    /** @var ProviderRepository $providerRepository */
                    $googleAccounts = $providerRepository->getGoogleCalendarAccounts($employeeId);

                    if ($googleAccounts) {
                        $employeeGoogleCalendar = isset($employee['googleCalendar']) && is_array($employee['googleCalendar'])
                            ? $employee['googleCalendar']
                            : [];

                        $employeeGoogleCalendar['accounts'] = $googleAccounts;
                        $employeeGoogleCalendar['token'] = (string)($employeeGoogleCalendar['token'] ?? '');


                        $googleCalendarId = !empty($employeeGoogleCalendar['calendarId']) ? (string)$employeeGoogleCalendar['calendarId'] : '';

                        if ($googleCalendarId === '' && !empty($employee['googleCalendarId'])) {
                            $googleCalendarId = (string)$employee['googleCalendarId'];
                        }

                        $googleCalendarToken = !empty($employeeGoogleCalendar['token']) ? (string)$employeeGoogleCalendar['token'] : '';

                        if ($googleCalendarToken === '' || $googleCalendarId === '') {
                            [$googleCalendarToken, $googleCalendarId, $employeeGoogleCalendar] =
                                self::resolveCalendarCredentialsFromAccounts(
                                    $googleAccounts,
                                    $employeeGoogleCalendar,
                                    $googleCalendarToken,
                                    $googleCalendarId
                                );
                        }

                        if ($googleCalendarToken !== '' && $googleCalendarId !== '') {
                            $employeeGoogleCalendar['token'] = $googleCalendarToken;
                            $employeeGoogleCalendar['calendarId'] = $googleCalendarId;
                        }

                        $employee['googleCalendar'] = $employeeGoogleCalendar;
                    }
                }

                if ($settingsDS->isFeatureEnabled('outlookCalendar')) {
                    /** @var ProviderRepository $providerRepository */
                    $outlookAccounts = $providerRepository->getOutlookCalendarAccounts($employeeId);

                    if ($outlookAccounts) {
                        $employeeOutlookCalendar = isset($employee['outlookCalendar']) && is_array($employee['outlookCalendar'])
                            ? $employee['outlookCalendar']
                            : [];

                        $employeeOutlookCalendar['accounts'] = $outlookAccounts;
                        $employeeOutlookCalendar['token'] = (string)($employeeOutlookCalendar['token'] ?? '');

                        $outlookCalendarId = !empty($employeeOutlookCalendar['calendarId']) ? (string)$employeeOutlookCalendar['calendarId'] : '';

                        if ($outlookCalendarId === '' && !empty($employee['outlookCalendarId'])) {
                            $outlookCalendarId = (string)$employee['outlookCalendarId'];
                        }

                        $outlookCalendarToken = !empty($employeeOutlookCalendar['token']) ? (string)$employeeOutlookCalendar['token'] : '';

                        if ($outlookCalendarToken === '' || $outlookCalendarId === '') {
                            [$outlookCalendarToken, $outlookCalendarId, $employeeOutlookCalendar] =
                                self::resolveCalendarCredentialsFromAccounts(
                                    $outlookAccounts,
                                    $employeeOutlookCalendar,
                                    $outlookCalendarToken,
                                    $outlookCalendarId
                                );
                        }

                        if ($outlookCalendarToken !== '' && $outlookCalendarId !== '') {
                            $employeeOutlookCalendar['token'] = $outlookCalendarToken;
                            $employeeOutlookCalendar['calendarId'] = $outlookCalendarId;
                        }

                        $employee['outlookCalendar'] = $employeeOutlookCalendar;
                    }
                }
            }

            unset($employee);

            // Add calendar list to each provider's Google Calendar data
            $settingsDS->getSetting('general', 'googleCalendar');
            $googleCalendar = $settingsDS->getSetting('googleCalendar', 'accessToken');
            $calendarList = [];

            if ($googleCalendar) {
                try {
                    $googleCalendarMiddlewareService = $this->container->get('infrastructure.google.calendar.middleware.service');

                    $accessToken = json_decode($googleCalendar, true);
                    if (is_array($accessToken)) {
                        $calendarList = $googleCalendarMiddlewareService->getCalendarList($accessToken);
                    }
                } catch (\Throwable $e) {
                    $calendarList = [];
                }
            }

            foreach ($resultData['employees'] as &$employee) {
                if (
                    is_array($employee['googleCalendar'] ?? null) &&
                    ($employee['googleCalendar']['token'] ?? '') !== ''
                ) {
                    continue;
                }

                $employee['googleCalendarList'] = $calendarList;
            }

            $outlookCalendar = $settingsDS->getSetting('outlookCalendar', 'accessToken');
            $calendarList = [];

            if ($outlookCalendar) {
                try {
                    $outlookCalendarMiddlewareService = $this->container->get('infrastructure.outlook.calendar.middleware.service');

                    $accessToken = json_decode($outlookCalendar, true);
                    if (is_array($accessToken)) {
                        $calendarList = $outlookCalendarMiddlewareService->getCalendarList($accessToken);
                    }
                } catch (\Throwable $e) {
                    $calendarList = [];
                }
            }

            foreach ($resultData['employees'] as &$employee) {
                if (
                    is_array($employee['outlookCalendar'] ?? null) &&
                    ($employee['outlookCalendar']['token'] ?? '') !== ''
                ) {
                    continue;
                }

                $employee['outlookCalendarList'] = $calendarList;
            }

            unset($employee);

            $resultData['employees'] = array_map([SecretSettings::class, 'forProviderResponse'], $resultData['employees']);
        }

        $resultData[Entities::APPOINTMENTS] = [
            'futureAppointments' => [],
        ];

        if (in_array(Entities::APPOINTMENTS, $params['types'], true)) {
            $userParams = [
                'dates' => [null, null]
            ];

            if (
                $currentUser->getType() === AbstractUser::USER_ROLE_PROVIDER ||
                !$command->getPermissionService()->currentUserCanReadOthers(Entities::APPOINTMENTS)
            ) {
                if ($currentUser->getId() === null) {
                    $userParams[$currentUser->getType() . 'Id'] = 0;
                } else {
                    $userParams[$currentUser->getType() . 'Id'] =
                        $currentUser->getId()->getValue();
                }
            }

            /** @var AppointmentRepository $appointmentRepo */
            $appointmentRepo = $this->container->get('domain.booking.appointment.repository');

            $appointments = $appointmentRepo->getFiltered($userParams);

            $resultData[Entities::APPOINTMENTS] = [
                'futureAppointments' => $appointments->toArray(),
            ];
        }

        /** Custom Fields */
        if (
            in_array(Entities::CUSTOM_FIELDS, $params['types'], true) ||
            in_array('customFields', $params['types'], true)
        ) {
            $customFields = $customFieldAS->getAll();

            if (!empty($params['lite'])) {
                $resultData['customFields'] = [];

                /** @var CustomField $customField */
                foreach ($customFields->getItems() as $customField) {
                    $item = array_merge(
                        $customField->toArray(),
                        [
                            'services' => [],
                            'events'   => [],
                        ]
                    );

                    /** @var Service $service */
                    foreach ($customField->getServices()->getItems() as $service) {
                        $item['services'][] = [
                            'id' => $service->getId()->getValue()
                        ];
                    }

                    /** @var Event $event */
                    foreach ($customField->getEvents()->getItems() as $event) {
                        $item['events'][] = [
                            'id' => $event->getId()->getValue()
                        ];
                    }

                    $resultData['customFields'][] = $item;
                }
            } else {
                $resultData['customFields'] = $customFields->toArray();
            }
        }

        /** Coupons */
        // Deprecated for backend use; replaced by `/coupons` endpoint.
        // Retained for public `/entities` route and API access.
        if (
            in_array(Entities::COUPONS, $params['types'], true) &&
            $this->getContainer()->getPermissionsService()->currentUserCanRead(Entities::COUPONS)
        ) {
            /** @var CouponRepository $couponRepository */
            $couponRepository = $this->container->get('domain.coupon.repository');

            /** @var EventRepository $eventRepository */
            $eventRepository = $this->container->get('domain.booking.event.repository');

            /** @var PackageRepository $packageRepository */
            $packageRepository = $this->container->get('domain.bookable.package.repository');

            $coupons = $couponRepository->getFiltered(
                ['page' => 1],
                100
            );

            if ($coupons->length()) {
                foreach ($couponRepository->getCouponsServicesIds($coupons->keys()) as $ids) {
                    /** @var Coupon $coupon */
                    $coupon = $coupons->getItem($ids['couponId']);

                    if ($coupon->getAllServices() && $coupon->getAllServices()->getValue()) {
                        $coupon->setServiceList(new Collection($allServices->getItems()));
                        continue;
                    }

                    $coupon->getServiceList()->addItem(
                        $allServices->getItem($ids['serviceId']),
                        $ids['serviceId']
                    );
                }

                $allEvents = $eventRepository->getAllIndexedById();

                foreach ($couponRepository->getCouponsEventsIds($coupons->keys()) as $ids) {
                    /** @var Coupon $coupon */
                    $coupon = $coupons->getItem($ids['couponId']);

                    if ($coupon->getAllEvents() && $coupon->getAllEvents()->getValue()) {
                        $coupon->setEventList(new Collection($allEvents->getItems()));
                        continue;
                    }

                    if ($allEvents->keyExists($ids['eventId'])) {
                        $coupon->getEventList()->addItem(
                            $allEvents->getItem($ids['eventId']),
                            $ids['eventId']
                        );
                    }
                }

                $allPackages = $packageRepository->getAllIndexedById();

                foreach ($couponRepository->getCouponsPackagesIds($coupons->keys()) as $ids) {
                    /** @var Coupon $coupon */
                    $coupon = $coupons->getItem($ids['couponId']);

                    if ($coupon->getAllPackages() && $coupon->getAllPackages()->getValue()) {
                        $coupon->setPackageList(new Collection($allPackages->getItems()));
                        continue;
                    }

                    if ($allPackages->keyExists($ids['packageId'])) {
                        $coupon->getPackageList()->addItem(
                            $allPackages->getItem($ids['packageId']),
                            $ids['packageId']
                        );
                    }
                }
            }

            if (!empty($params['lite'])) {
                $resultData['coupons'] = [];

                /** @var Coupon $coupon */
                foreach ($coupons->getItems() as $coupon) {
                    $item = array_merge(
                        $coupon->toArray(),
                        [
                            'serviceList' => [],
                            'eventList'   => [],
                            'packageList' => [],
                        ]
                    );

                    /** @var Service $service */
                    foreach ($coupon->getServiceList()->getItems() as $service) {
                        $item['serviceList'][] = [
                            'id' => $service->getId()->getValue()
                        ];
                    }

                    /** @var Event $event */
                    foreach ($coupon->getEventList()->getItems() as $event) {
                        $item['eventList'][] = [
                            'id' => $event->getId()->getValue()
                        ];
                    }

                    /** @var Package $package */
                    foreach ($coupon->getPackageList()->getItems() as $package) {
                        $item['packageList'][] = [
                            'id' => $package->getId()->getValue()
                        ];
                    }

                    $resultData['coupons'][] = $item;
                }
            } else {
                $resultData['coupons'] = $coupons->toArray();
            }
        }

        /** Settings */
        if (in_array(Entities::SETTINGS, $params['types'], true)) {
            /** @var HelperService $helperService */
            $helperService = $this->container->get('application.helper.service');

            $languages = $helperService->getLanguages();

            usort(
                $languages,
                function ($x, $y) {
                    return strcasecmp($x['name'], $y['name']);
                }
            );

            $languagesSorted = [];

            foreach ($languages as $language) {
                $languagesSorted[$language['wp_locale']] = $language;
            }

            /** @var \AmeliaBooking\Application\Services\Settings\SettingsService $settingsAS*/
            $settingsAS = $this->container->get('application.settings.service');

            $daysOff = $settingsAS->getDaysOff();

            $squareLocations = [];
            if (
                !empty($settingsDS->getSetting('payments', 'square')['accessToken']['access_token'])
                && in_array('squareLocations', $params['types'])
            ) {
                /** @var SquareService $squareService */
                $squareService = $this->container->get('infrastructure.payment.square.service');

                try {
                    $squareLocations = $squareService->getLocations();
                } catch (\Exception $e) {
                }
            }

            $mailchimpLists = [];
            if (
                $settingsDS->isFeatureEnabled('mailchimp') &&
                !empty($settingsDS->getSetting('mailchimp', 'accessToken')) &&
                in_array('mailchimpLists', $params['types'])
            ) {
                /** @var AbstractMailchimpService $mailchimpService */
                $mailchimpService = $this->container->get('infrastructure.mailchimp.service');

                try {
                    $mailchimpLists = $mailchimpService->getLists();

                    $mailchimpSettings = $settingsDS->getCategorySettings('mailchimp');
                    if (!empty($mailchimpLists) && !$mailchimpSettings['list']) {
                        $mailchimpSettings['list'] = $mailchimpLists[0];
                        $settingsDS->setCategorySettings('mailchimp', $mailchimpSettings);
                    }
                } catch (\Exception $e) {
                }
            }

            $resultData['settings'] = [
                'general'   => [
                    'usedLanguages' => $settingsDS->getSetting('general', 'usedLanguages'),
                ],
                'languages' => $languagesSorted,
                'daysOff'   => $daysOff,
                'squareLocations' => $squareLocations,
                'mailchimpLists' => $mailchimpLists,
            ];
        }

        /** Packages */
        if (in_array(Entities::PACKAGES, $params['types'], true)) {
            /** @var AbstractPackageApplicationService $packageApplicationService */
            $packageApplicationService = $this->container->get('application.bookable.package');

            $resultData['packages'] = $packageApplicationService->getPackagesArray();
        }

        /** Resources */
        if (in_array(Entities::RESOURCES, $params['types'], true)) {
            /** @var AbstractResourceApplicationService $resourceApplicationService */
            $resourceApplicationService = $this->container->get('application.resource.service');

            $resources = $resourceApplicationService->getAll([]);

            $resultData['resources'] = $resources->toArray();
        }

        /** Taxes */
        if (in_array(Entities::TAXES, $params['types'], true)) {
            /** @var TaxApplicationService $taxApplicationService */
            $taxApplicationService = $this->container->get('application.tax.service');

            $taxes = $taxApplicationService->getAll();

            $resultData['taxes'] = $taxes->toArray();
        }

        /** Lesson Spaces */
        if (
            in_array('lessonSpace_spaces', $params['types'], true) ||
            in_array('spaces', $params['types'], true)
        ) {
            $lessonSpaceApiKey    = $settingsDS->getSetting('lessonSpace', 'apiKey');
            $lessonSpaceEnabled   = $settingsDS->getSetting('lessonSpace', 'enabled');
            $lessonSpaceCompanyId = $settingsDS->getSetting('lessonSpace', 'companyId');

            if ($lessonSpaceEnabled && $lessonSpaceApiKey) {
                /** @var AbstractLessonSpaceService $lessonSpaceService */
                $lessonSpaceService = $this->container->get('infrastructure.lesson.space.service');

                if (empty($lessonSpaceCompanyId)) {
                    $companyDetails       = $lessonSpaceService->getCompanyId($lessonSpaceApiKey);
                    $lessonSpaceCompanyId = !empty($companyDetails) && !empty($companyDetails['id']) ? $companyDetails['id'] : null;
                }

                $resultData['spaces'] = $lessonSpaceService->getAllSpaces(
                    $lessonSpaceApiKey,
                    $lessonSpaceCompanyId,
                    !empty($params['lessonSpaceSearch']) ? $params['lessonSpaceSearch'] : null
                );
            }
        }

        /** IvyForms */
        if (in_array('ivy', $params['types'], true)) {
            $forms = IvyFormsService::getForms();

            $resultData['ivy'] = $forms
                ? array_merge([['value' => '', 'label' => BackendStrings::get('ivy_select')]], $forms)
                : [];
        }

        if (!empty($params['ivyId'])) {
            $resultData['ivyFields'] = IvyFormsService::getFormFields((int)$params['ivyId']);
        }


        $resultData = apply_filters('amelia_get_entities_filter', $resultData);

        do_action('amelia_get_entities', $resultData);

        $result->setResult(CommandResult::RESULT_SUCCESS);
        $result->setMessage('Successfully retrieved entities');
        $result->setData($resultData);

        return $result;
    }

    /**
     * Prefer token and calendarId from the same linked account row; never merge token from one row
     * with calendarId from another. When one value is already known, only the matching row may supply the other.
     *
     * @param array<int, array<string, mixed>> $accounts
     * @param array<string, mixed>             $employeeCalendar
     *
     * @return array{0: string, 1: string, 2: array<string, mixed>}
     */
    private static function resolveCalendarCredentialsFromAccounts(
        array $accounts,
        array $employeeCalendar,
        string $token,
        string $calendarId
    ): array {
        if ($token !== '' && $calendarId !== '') {
            return [$token, $calendarId, $employeeCalendar];
        }

        if ($token !== '' && $calendarId === '') {
            foreach ($accounts as $account) {
                if (
                    !empty($account['calendarId']) &&
                    !empty($account['token']) &&
                    (string)$account['token'] === $token
                ) {
                    $calendarId = (string)$account['calendarId'];

                    if (!empty($account['id'])) {
                        $employeeCalendar['id'] = $account['id'];
                    }

                    break;
                }
            }

            return [$token, $calendarId, $employeeCalendar];
        }

        if ($calendarId !== '' && $token === '') {
            foreach ($accounts as $account) {
                if (
                    !empty($account['token']) &&
                    !empty($account['calendarId']) &&
                    (string)$account['calendarId'] === $calendarId
                ) {
                    $token = (string)$account['token'];

                    if (!empty($account['id'])) {
                        $employeeCalendar['id'] = $account['id'];
                    }

                    break;
                }
            }

            return [$token, $calendarId, $employeeCalendar];
        }

        $chosen = null;

        foreach ($accounts as $account) {
            if (!empty($account['token']) && !empty($account['calendarId'])) {
                $chosen = $account;

                break;
            }
        }

        if ($chosen === null) {
            foreach ($accounts as $account) {
                if (!empty($account['token'])) {
                    $chosen = $account;

                    break;
                }
            }
        }

        if ($chosen === null) {
            foreach ($accounts as $account) {
                if (!empty($account['calendarId'])) {
                    $chosen = $account;

                    break;
                }
            }
        }

        if ($chosen !== null) {
            if ($token === '' && !empty($chosen['token'])) {
                $token = (string)$chosen['token'];
            }

            if ($calendarId === '' && !empty($chosen['calendarId'])) {
                $calendarId = (string)$chosen['calendarId'];
            }

            if (!empty($chosen['id'])) {
                $employeeCalendar['id'] = $chosen['id'];
            }
        }

        return [$token, $calendarId, $employeeCalendar];
    }

    /**
     * @param array<int, array<string, mixed>> $employees
     * @param \DateTime                        $from
     *
     * @return array<int, array<string, mixed>>
     */
    private function removeEndedScheduleItems(array $employees, \DateTime $from): array
    {
        $fromDate = $from->format('Y-m-d');

        foreach ($employees as &$employee) {
            foreach (['specialDayList', 'dayOffList', 'blockTimeList'] as $list) {
                if (empty($employee[$list])) {
                    continue;
                }

                $employee[$list] = array_values(
                    array_filter(
                        $employee[$list],
                        function ($item) use ($fromDate) {
                            return !empty($item['repeat']) || substr($item['endDate'], 0, 10) >= $fromDate;
                        }
                    )
                );
            }
        }

        return $employees;
    }
}
