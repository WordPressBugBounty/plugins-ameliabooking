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
use AmeliaBooking\Infrastructure\WP\Http\RequestFinisher;
use Throwable;

/**
 * Runs side effects in the saving request after the response is sent. A scheduled Action
 * Scheduler row is the fallback when that run does not finish.
 *
 * Class AbstractActionSubscriber
 *
 * @package AmeliaBooking\Infrastructure\WP\ActionSubscribers
 */
abstract class AbstractActionSubscriber
{
    private const FALLBACK_DELAY = 600;

    private const STAGE_LOG_PREFIX = 'Amelia stage done: ';

    /** @var int */
    private static $runningActionId = 0;

    /**
     * @return string
     */
    abstract protected static function hook(): string;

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
     * @param string[]      $completedStages
     * @param callable      $stageDone
     *
     * @return void
     */
    abstract protected static function execute(
        CommandResult $result,
        Container $container,
        array $completedStages,
        callable $stageDone
    ): void;

    /**
     * @return void
     */
    public static function register(): void
    {
        add_action(static::hook(), [static::class, 'handle'], 10, 1);
        add_action('action_scheduler_before_execute', [self::class, 'rememberRunningAction'], 10, 1);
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

        if (!function_exists('as_schedule_single_action')) {
            self::runInline($payload);

            return;
        }

        try {
            $actionId = (int)as_schedule_single_action(
                time() + self::FALLBACK_DELAY,
                static::hook(),
                [$payload],
                static::group()
            );
        } catch (Throwable $exception) {
            self::log($payload, $exception);
            self::runInline($payload);

            return;
        }

        // as_schedule_single_action() returns 0 when Action Scheduler is not initialized yet.
        if ($actionId === 0) {
            self::runInline($payload);

            return;
        }

        RequestFinisher::deferUntilAfterResponse(
            function () use ($payload, $actionId): void {
                self::process($payload, $actionId, true);
            }
        );
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return void
     */
    private static function runInline(array $payload): void
    {
        try {
            self::process($payload, 0, false);
        } catch (Throwable $exception) {
            // process() has logged it. The appointment is saved, so the save must not report an error.
        }
    }

    /**
     * @param mixed $actionId
     *
     * @return void
     */
    public static function rememberRunningAction($actionId): void
    {
        self::$runningActionId = (int)$actionId;
    }

    /**
     * Queue-runner entry. It runs only when the run in the saving request did not complete the row.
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

        self::process($payload, self::$runningActionId, false);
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
     * @param array $payload
     * @param int   $actionId 0 when the work has no Action Scheduler row.
     * @param bool  $deferred True for the run in the saving request, which completes the row itself.
     *
     * @return void
     * @throws Throwable
     */
    private static function process(array $payload, int $actionId, bool $deferred): void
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
        } catch (Throwable $exception) {
            self::log($payload, $exception);

            throw $exception;
        }

        $completedStages = self::completedStages($actionId);

        if (!$deferred && $actionId > 0) {
            self::logResumed($payload, $completedStages);
        }

        try {
            static::execute(
                $result,
                $container,
                $completedStages,
                function (string $stage) use ($actionId): void {
                    self::markStage($actionId, $stage);
                }
            );
        } catch (Throwable $exception) {
            self::log($payload, $exception);

            throw $exception;
        }

        if ($deferred) {
            self::complete($actionId);
        }
    }

    /**
     * @param int $actionId
     *
     * @return string[]
     */
    private static function completedStages(int $actionId): array
    {
        if ($actionId <= 0 || !class_exists('ActionScheduler_Logger')) {
            return [];
        }

        $stages = [];

        try {
            foreach (\ActionScheduler_Logger::instance()->get_logs($actionId) as $entry) {
                $message = (string)$entry->get_message();

                if (strpos($message, self::STAGE_LOG_PREFIX) === 0) {
                    $stages[] = substr($message, strlen(self::STAGE_LOG_PREFIX));
                }
            }
        } catch (Throwable $exception) {
            return [];
        }

        return $stages;
    }

    /**
     * @param int    $actionId
     * @param string $stage
     *
     * @return void
     */
    private static function markStage(int $actionId, string $stage): void
    {
        if ($actionId <= 0 || !class_exists('ActionScheduler_Logger')) {
            return;
        }

        try {
            \ActionScheduler_Logger::instance()->log($actionId, self::STAGE_LOG_PREFIX . $stage);
        } catch (Throwable $exception) {
            // A missing checkpoint only makes a fallback run repeat the stage.
        }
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
                'status'    => 'pending',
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
     * @param array<string, mixed> $payload
     * @param string[]             $completedStages
     *
     * @return void
     */
    private static function logResumed(array $payload, array $completedStages): void
    {
        try {
            self::container()->getLoggerService()->channel(static::loggerChannel())->warning(
                'Amelia queued actions did not finish in the saving request, the fallback run resumes them',
                ['hook' => static::hook(), 'completedStages' => $completedStages]
                + array_diff_key($payload, ['actingProviderId' => true])
            );
        } catch (Throwable $loggingError) {
            // A logging failure must not stop the fallback run.
        }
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
