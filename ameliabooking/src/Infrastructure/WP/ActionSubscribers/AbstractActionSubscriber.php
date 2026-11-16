<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace AmeliaBooking\Infrastructure\WP\ActionSubscribers;

use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Services\Mobile\PushNotificationService;
use AmeliaBooking\Domain\Services\Logger\LoggerInterface;
use AmeliaBooking\Infrastructure\Common\Container;
use AmeliaBooking\Infrastructure\Common\Exceptions\NotFoundException;
use Throwable;

/**
 * Queues side effects with Action Scheduler and runs them after the response is sent.
 *
 * Class AbstractActionSubscriber
 *
 * @package AmeliaBooking\Infrastructure\WP\ActionSubscribers
 */
abstract class AbstractActionSubscriber
{
    /**
     * @return string
     */
    abstract protected static function hook(): string;

    /**
     * @return string
     */
    abstract protected static function runner(): string;

    /**
     * @param array $data
     *
     * @return bool
     */
    abstract protected static function shouldEnqueue(array $data): bool;

    /**
     * @param array $data
     *
     * @return array
     */
    abstract protected static function payload(array $data): array;

    /**
     * @param Container $container
     * @param array     $payload
     *
     * @return CommandResult
     */
    abstract protected static function buildResult(Container $container, array $payload): CommandResult;

    /**
     * @param CommandResult $result
     * @param Container     $container
     *
     * @return void
     */
    abstract protected static function execute(CommandResult $result, Container $container): void;

    /**
     * @return void
     */
    public static function register(): void
    {
        add_action(static::hook(), [static::class, 'handle'], 10, 1);
        add_action('wp_ajax_' . static::runner(), [static::class, 'runQueued']);
        add_action('wp_ajax_nopriv_' . static::runner(), [static::class, 'runQueued']);
    }

    /**
     * @param CommandResult|null $result
     *
     * @return void
     */
    public static function enqueue($result): void
    {
        if (!$result instanceof CommandResult || $result->getResult() !== CommandResult::RESULT_SUCCESS) {
            return;
        }

        $data = $result->getData();

        if (!static::shouldEnqueue($data)) {
            return;
        }

        /** @var PushNotificationService $pushService */
        $pushService = self::container()->get('application.mobile.pushNotification.service');

        $payload = static::payload($data);

        $payload['actingProviderId'] = $pushService->getActingProviderId();

        if (!function_exists('as_enqueue_async_action')) {
            self::process($payload, 0);

            return;
        }

        try {
            // Unique actions match hook and group only, so they would block the next job.
            $actionId = as_enqueue_async_action(static::hook(), [$payload], static::group());
        } catch (Throwable $exception) {
            self::log($payload, $exception);
            self::process($payload, 0);

            return;
        }

        // as_enqueue_async_action() returns 0 when Action Scheduler is not initialized yet.
        if ($actionId === 0) {
            self::process($payload, 0);

            return;
        }

        self::dispatch($payload, (int)$actionId);
    }

    /**
     * Action Scheduler's own async runner is throttled to once a minute, so start this
     * action immediately. process() moves the row off pending, so the later run leaves it.
     *
     * @param array $payload
     * @param int   $actionId
     *
     * @return void
     */
    private static function dispatch(array $payload, int $actionId): void
    {
        $encoded = (string)wp_json_encode($payload);

        wp_remote_post(
            admin_url('admin-ajax.php'),
            [
                'timeout'   => 0.01,
                'blocking'  => false,
                'sslverify' => false,
                'body'      => [
                    'action'    => static::runner(),
                    'action_id' => $actionId,
                    'payload'   => $encoded,
                    'token'     => wp_hash(static::hook() . '|' . $actionId . '|' . $encoded),
                ],
            ]
        );
    }

    /**
     * @return void
     */
    public static function runQueued(): void
    {
        $encoded = isset($_POST['payload']) ? (string)wp_unslash($_POST['payload']) : '';
        $actionId = isset($_POST['action_id']) ? (int)wp_unslash($_POST['action_id']) : 0;
        $token = isset($_POST['token']) ? (string)wp_unslash($_POST['token']) : '';
        $expected = wp_hash(static::hook() . '|' . $actionId . '|' . $encoded);

        if ($actionId <= 0 || $encoded === '' || !hash_equals($expected, $token)) {
            wp_die('', '', ['response' => 403]);
        }

        $payload = json_decode($encoded, true);

        if (is_array($payload)) {
            self::process($payload, $actionId);
        }

        wp_die();
    }

    /**
     * Queue-runner entry. The runner has already claimed the row, so this must not claim again:
     * claim() only matches a pending row with no claim, and would skip the work.
     *
     * @param mixed $payload
     *
     * @return void
     * @throws Throwable
     */
    public static function handle($payload): void
    {
        if (!is_array($payload)) {
            return;
        }

        self::process($payload, 0);
    }

    /**
     * @return string
     */
    protected static function group(): string
    {
        return 'amelia';
    }

    /**
     * @return string
     */
    protected static function loggerChannel(): string
    {
        return LoggerInterface::CHANNEL_BOOKING;
    }

    /**
     * @return string
     */
    protected static function logMessage(): string
    {
        return 'Amelia queued actions failed';
    }

    /**
     * @param array     $payload
     * @param Throwable $exception
     *
     * @return array
     */
    protected static function logContext(array $payload, Throwable $exception): array
    {
        return [
            'exception' => $exception->getMessage(),
        ];
    }

    /**
     * @return Container
     */
    protected static function container(): Container
    {
        /** @var Container $container */
        $container = require AMELIA_PATH . '/src/Infrastructure/ContainerConfig/container.php';

        return $container;
    }

    /**
     * An action id of 0 runs the work directly. The immediate request passes the id and claims
     * the row. The queue runner passes 0 because it already owns the row.
     *
     * @param array $payload
     * @param int   $actionId
     *
     * @return void
     * @throws Throwable
     */
    private static function process(array $payload, int $actionId): void
    {
        $container = self::container();

        /** @var PushNotificationService $pushService */
        $pushService = $container->get('application.mobile.pushNotification.service');

        $pushService->setActingProviderId($payload['actingProviderId'] ?? null);

        try {
            $result = static::buildResult($container, $payload);
        } catch (NotFoundException $exception) {
            self::log($payload, $exception);

            return;
        }

        $claimed = $actionId > 0 && self::claim($actionId);

        if ($actionId > 0 && !$claimed) {
            return;
        }

        try {
            static::execute($result, $container);
        } catch (Throwable $exception) {
            if ($claimed) {
                self::release($actionId);
            }

            self::log($payload, $exception);

            throw $exception;
        }

        if ($claimed) {
            self::complete($actionId);
        }
    }

    /**
     * Moves a pending, unclaimed action to in-progress. The queue runner only takes rows that
     * are still pending and have claim_id 0, so the later run does not execute this hook.
     *
     * @param int $actionId
     *
     * @return bool
     */
    private static function claim(int $actionId): bool
    {
        global $wpdb;

        $updated = $wpdb->update(
            self::actionsTable(),
            [
                'status'             => 'in-progress',
                'last_attempt_gmt'   => current_time('mysql', true),
                'last_attempt_local' => current_time('mysql'),
            ],
            [
                'action_id' => $actionId,
                'status'    => 'pending',
                'claim_id'  => 0,
            ],
            ['%s', '%s', '%s'],
            ['%d', '%s', '%d']
        );

        return $updated === 1;
    }

    /**
     * Puts a failed immediate run back where the queue runner can retry it.
     *
     * @param int $actionId
     *
     * @return void
     */
    private static function release(int $actionId): void
    {
        global $wpdb;

        $wpdb->update(
            self::actionsTable(),
            [
                'status'   => 'pending',
                'claim_id' => 0,
            ],
            [
                'action_id' => $actionId,
                'status'    => 'in-progress',
            ],
            ['%s', '%d'],
            ['%d', '%s']
        );
    }

    /**
     * @param int $actionId
     *
     * @return void
     */
    private static function complete(int $actionId): void
    {
        global $wpdb;

        $wpdb->update(
            self::actionsTable(),
            [
                'status'             => 'complete',
                'last_attempt_gmt'   => current_time('mysql', true),
                'last_attempt_local' => current_time('mysql'),
            ],
            [
                'action_id' => $actionId,
                'status'    => 'in-progress',
                'claim_id'  => 0,
            ],
            ['%s', '%s', '%s'],
            ['%d', '%s', '%d']
        );
    }

    /**
     * @return string
     */
    private static function actionsTable(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'actionscheduler_actions';
    }

    /**
     * @param array     $payload
     * @param Throwable $exception
     *
     * @return void
     */
    private static function log(array $payload, Throwable $exception): void
    {
        try {
            self::container()->getLoggerService()->channel(static::loggerChannel())->error(
                static::logMessage(),
                static::logContext($payload, $exception)
            );
        } catch (Throwable $loggingError) {
            // A logging failure must not replace the original exception.
        }
    }
}
