<?php

namespace AmeliaBooking\Application\Commands\Mobile\Appointments;

use AmeliaBooking\Application\Commands\CommandHandler;
use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Services\Location\AbstractLocationApplicationService;
use AmeliaBooking\Application\Services\User\ProviderApplicationService;
use AmeliaBooking\Application\Services\WaitingList\WaitingListService;
use AmeliaBooking\Domain\Collection\Collection;
use AmeliaBooking\Domain\Entity\Bookable\Service\Category;
use AmeliaBooking\Domain\Entity\Bookable\Service\Service;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Domain\Entity\Location\Location;
use AmeliaBooking\Domain\Entity\User\AbstractUser;
use AmeliaBooking\Domain\Entity\User\Provider;
use AmeliaBooking\Domain\Services\DateTime\DateTimeService;
use AmeliaBooking\Domain\Services\Settings\SettingsService;
use AmeliaBooking\Domain\Services\User\ProviderService;
use AmeliaBooking\Domain\ValueObjects\String\Status;
use AmeliaBooking\Infrastructure\Repository\Bookable\Service\CategoryRepository;
use AmeliaBooking\Infrastructure\Repository\Bookable\Service\ServiceRepository;
use AmeliaBooking\Infrastructure\Repository\User\ProviderRepository;

class GetAppointmentOptionsCommandHandler extends CommandHandler
{
    private const FIELDS = [
        Entities::CATEGORIES,
        Entities::SERVICES,
        Entities::EMPLOYEES,
        Entities::LOCATIONS,
    ];

    public function handle(GetAppointmentOptionsCommand $command): CommandResult
    {
        /** @var AbstractUser $user */
        $user = $command->authorize();

        $result = new CommandResult();

        $params = (array)$command->getField('params');

        $field      = isset($params['field']) ? (string)$params['field'] : '';
        $categoryId = !empty($params['categoryId']) ? (int)$params['categoryId'] : null;
        $serviceId  = !empty($params['serviceId']) ? (int)$params['serviceId'] : null;
        $employeeId = !empty($params['employeeId']) ? (int)$params['employeeId'] : null;

        if (
            !in_array($field, self::FIELDS, true) ||
            ($field === Entities::EMPLOYEES && !$serviceId) ||
            ($field === Entities::LOCATIONS && (!$serviceId || !$employeeId))
        ) {
            return $this->getInvalidParametersResult('Invalid appointment options request');
        }

        /** @var ServiceRepository $serviceRepository */
        $serviceRepository = $this->container->get('domain.bookable.service.repository');

        /** @var AbstractLocationApplicationService $locationAS */
        $locationAS = $this->container->get('application.location.service');

        /** @var Collection $services */
        $services = $serviceRepository->getAllArrayIndexedById();

        /** @var Collection $locations */
        $locations = $locationAS->getAllOrderedByName();

        $providerCriteria = [
            Entities::EMPLOYEES => ['services' => [$serviceId]],
            Entities::LOCATIONS => ['providers' => [$employeeId]],
        ][$field] ?? [];

        if ($user->getType() === AbstractUser::USER_ROLE_PROVIDER) {
            $providerCriteria['providers'] = [$user->getId()->getValue()];
        }

        /** @var Collection $providers */
        $providers = $this->getProviders($services, $providerCriteria);

        $relations = $this->getRelations($providers, $locations, $services);

        switch ($field) {
            case Entities::CATEGORIES:
                $data = $this->getCategories($services, $relations);

                break;
            case Entities::SERVICES:
                $data = $this->getServices($services, $relations, $categoryId);

                break;
            case Entities::EMPLOYEES:
                $data = $this->getEmployees($providers, $relations, $serviceId);

                break;
            default:
                $data = $this->getLocations($locations, $relations, $serviceId, $employeeId);
        }

        $result->setResult(CommandResult::RESULT_SUCCESS);
        $result->setMessage('Successfully retrieved appointment options');
        $result->setData([$field => $data]);

        return $result;
    }

    /**
     * @param array<string, int[]> $criteria
     */
    private function getProviders(Collection $services, array $criteria): Collection
    {
        /** @var ProviderRepository $providerRepository */
        $providerRepository = $this->container->get('domain.users.providers.repository');

        /** @var ProviderService $providerService */
        $providerService = $this->container->get('domain.user.provider.service');

        /** @var Collection $providers */
        $providers = $providerRepository->getWithSchedule(
            array_merge(
                [
                    'dates'          => [
                        DateTimeService::getNowDateTimeObject()->modify('-1 days')->format('Y-m-d H:i:s')
                    ],
                    'providerStatus' => Status::VISIBLE,
                ],
                $criteria
            )
        );

        /** @var Provider $provider */
        foreach ($providers->getItems() as $provider) {
            $providerService->setProviderServices($provider, $services, false);
        }

        return $providers;
    }

    /**
     * @return array<int, mixed>
     */
    private function getRelations(Collection $providers, Collection $locations, Collection $services): array
    {
        /** @var ProviderApplicationService $providerAS */
        $providerAS = $this->container->get('application.user.provider.service');

        $relations = [];

        /** @var Provider $provider */
        foreach ($providers->getItems() as $providerId => $provider) {
            if ($data = $providerAS->getProviderServiceLocations($provider, $locations, $services)) {
                $relations[$providerId] = $data;
            }
        }

        return $relations;
    }

    /**
     * @param array<int, mixed> $relations
     *
     * @return array<int, array<string, mixed>>
     */
    private function getCategories(Collection $services, array $relations): array
    {
        /** @var CategoryRepository $categoryRepository */
        $categoryRepository = $this->container->get('domain.bookable.category.repository');

        /** @var Collection $categories */
        $categories = $categoryRepository->getAllIndexedById();

        $categoryIds = array_map(
            function (array $service) {
                return $service['categoryId'];
            },
            $this->getServices($services, $relations, null)
        );

        $data = [];

        /** @var Category $category */
        foreach ($categories->getItems() as $id => $category) {
            if (in_array($id, $categoryIds, true)) {
                $categoryData = $category->toArray();

                $data[] = [
                    'id'    => $categoryData['id'],
                    'name'  => $categoryData['name'],
                    'color' => $categoryData['color'],
                ];
            }
        }

        return $data;
    }

    /**
     * @param array<int, mixed> $relations
     *
     * @return array<int, array<string, mixed>>
     */
    private function getServices(Collection $services, array $relations, ?int $categoryId): array
    {
        $data = [];

        /** @var Service $service */
        foreach ($services->getItems() as $id => $service) {
            if (
                $service->getStatus()->getValue() !== Status::VISIBLE ||
                ($categoryId && $service->getCategoryId()->getValue() !== $categoryId)
            ) {
                continue;
            }

            foreach ($relations as $providerRelations) {
                if (array_key_exists($id, $providerRelations)) {
                    $data[] = $this->getServiceData($service);

                    break;
                }
            }
        }

        return $data;
    }

    /**
     * @param array<int, mixed> $relations
     *
     * @return array<int, array<string, mixed>>
     */
    private function getEmployees(Collection $providers, array $relations, int $serviceId): array
    {
        $data = [];

        /** @var Provider $provider */
        foreach ($providers->getItems() as $providerId => $provider) {
            if (
                empty($relations[$providerId][$serviceId]) ||
                !$provider->getServiceList()->keyExists($serviceId)
            ) {
                continue;
            }

            $providerData = $provider->toArray();

            $data[] = [
                'id'               => $providerData['id'],
                'firstName'        => $providerData['firstName'],
                'lastName'         => $providerData['lastName'],
                'pictureThumbPath' => $providerData['pictureThumbPath'],
                'serviceList'      => [
                    $this->getServiceData($provider->getServiceList()->getItem($serviceId)),
                ],
            ];
        }

        return $data;
    }

    /**
     * @param array<int, mixed> $relations
     *
     * @return array<int, array<string, mixed>>
     */
    private function getLocations(Collection $locations, array $relations, int $serviceId, int $employeeId): array
    {
        $locationIds = !empty($relations[$employeeId][$serviceId])
            ? array_filter($relations[$employeeId][$serviceId])
            : [];

        $data = [];

        /** @var Location $location */
        foreach ($locations->getItems() as $id => $location) {
            if (
                in_array($id, $locationIds, true) &&
                $location->getStatus()->getValue() === Status::VISIBLE
            ) {
                $locationData = $location->toArray();

                $data[] = [
                    'id'      => $locationData['id'],
                    'name'    => $locationData['name'],
                    'address' => $locationData['address'],
                ];
            }
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function getServiceData(Service $service): array
    {
        /** @var WaitingListService $waitingListService */
        $waitingListService = $this->container->get('application.waitingList.service');

        $serviceData = $service->toArray();

        return [
            'id'                  => $serviceData['id'],
            'name'                => $serviceData['name'],
            'categoryId'          => $serviceData['categoryId'],
            'color'               => $serviceData['color'],
            'pictureThumbPath'    => $serviceData['pictureThumbPath'],
            'duration'            => $serviceData['duration'],
            'price'               => $serviceData['price'],
            'minCapacity'         => $serviceData['minCapacity'],
            'maxCapacity'         => $serviceData['maxCapacity'],
            'waitingListCapacity' => $waitingListService->getAppointmentWaitingListCapacity($service),
            'extras'              => $this->getExtrasData($serviceData),
        ];
    }

    /**
     * @param array<string, mixed> $serviceData
     *
     * @return array<int, array<string, mixed>>
     */
    private function getExtrasData(array $serviceData): array
    {
        /** @var SettingsService $settingsDS */
        $settingsDS = $this->container->get('domain.settings.service');

        if (!$settingsDS->isFeatureEnabled('extras')) {
            return [];
        }

        $data = [];

        foreach ($serviceData['extras'] as $extraData) {
            $data[] = [
                'id'              => $extraData['id'],
                'name'            => $extraData['name'],
                'price'           => $extraData['price'],
                'duration'        => $extraData['duration'] ?: 0,
                'maxQuantity'     => $extraData['maxQuantity'] ?: 1,
                'aggregatedPrice' => $extraData['aggregatedPrice'] ?? $serviceData['aggregatedPrice'],
            ];
        }

        return $data;
    }
}
