<?php

namespace AmeliaBooking\Application\Commands\Square;

use AmeliaBooking\Application\Commands\CommandHandler;
use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Common\Exceptions\AccessDeniedException;
use AmeliaBooking\Infrastructure\Services\Middleware\MiddlewareConnectService;
use AmeliaBooking\Infrastructure\Services\Payment\SquareService;
use AmeliaBooking\Infrastructure\WP\WPMenu\PageSlugService;

/**
 * Class FetchAccessTokenSquareCommandHandler
 *
 * @package AmeliaBooking\Application\Commands\Square
 */
class FetchAccessTokenSquareCommandHandler extends CommandHandler
{
    private const TOKEN_FIELDS = [
        'access_token',
        'refresh_token',
        'decrypted_access_token',
        'decrypted_refresh_token',
        'expires_at',
        'merchant_id',
    ];

    /**
     * @param FetchAccessTokenSquareCommand $command
     *
     * @return CommandResult
     * @throws \AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException
     * @throws \AmeliaBooking\Infrastructure\Common\Exceptions\QueryExecutionException
     * @throws AccessDeniedException
     */
    public function handle(FetchAccessTokenSquareCommand $command): CommandResult
    {
        $result = new CommandResult();

        /** @var MiddlewareConnectService $connectService */
        $connectService = $this->container->get('infrastructure.middleware.connect.service');

        if ($command->getField('signature') === null) {
            $connectService->cancelHandoff('square', $command->getField('handoff'));

            $result->setResult(CommandResult::RESULT_ERROR);
            $result->setMessage('There has been an error retrieving the access token');
            $result->setUrl(PageSlugService::url('wpamelia-settings', '/payment?square=1', ['square_error' => '1']));

            return $result;
        }

        $handoff = $connectService->receiveToken(
            'square',
            $command->getField('access_token'),
            $command->getField('handoff'),
            $command->getField('signature')
        );

        $this->checkMandatoryFields($command);

        $accessToken = json_decode($handoff['accessToken'], true);

        foreach (self::TOKEN_FIELDS as $field) {
            if (!is_array($accessToken) || empty($accessToken[$field]) || !is_string($accessToken[$field])) {
                $result->setResult(CommandResult::RESULT_ERROR);
                $result->setMessage('There has been an error retrieving the access token');
                $result->setUrl(PageSlugService::url('wpamelia-settings', '/payment?square=1', ['square_error' => '1']));

                return $result;
            }
        }

        /** @var SquareService $squareService */
        $squareService = $this->container->get('infrastructure.payment.square.service');

        /** @var \AmeliaBooking\Domain\Services\Settings\SettingsService $settingsService */
        $settingsService = $this->container->get('domain.settings.service');

        $squareSettings = $settingsService->getCategorySettings('payments')['square'];

        set_transient(
            'amelia_square_access_token',
            [
                'access_token' => $accessToken['decrypted_access_token'],
                'refresh_token' => $accessToken['decrypted_refresh_token']
            ],
            604800
        );

        $squareService->registerDomainForApplePay();

        $squareSettings['accessToken'] = [
            'access_token'  => $accessToken['access_token'],
            'refresh_token' => $accessToken['refresh_token'],
            'expires_at'    => $accessToken['expires_at'],
            'merchant_id'   => $accessToken['merchant_id'],
        ];

        $squareSettings['enabled'] = true;

        $settingsService->setSetting('payments', 'square', $squareSettings);

        $locations = $squareService->getLocations();

        if ($locations && sizeof($locations)) {
            $squareSettings = $settingsService->getCategorySettings('payments')['square'];
            $squareSettings['locationId'] = $locations[0]->getId();
            $squareSettings['countryCode'] = $locations[0]->getCountry();
            $settingsService->setSetting('payments', 'square', $squareSettings);
        }

        $result->setResult(CommandResult::RESULT_SUCCESS);
        $result->setMessage('Successfully fetched access token');
        $result->setData(
            [
                'locations' => $locations
            ]
        );

        $result->setUrl(PageSlugService::url('wpamelia-settings', '/payment?square=1'));

        return $result;
    }
}
