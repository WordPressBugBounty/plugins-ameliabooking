<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Prompts;

use AmeliaBooking\Domain\Entity\User\AbstractUser;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use DateTimeImmutable;
use Throwable;
use WP_Error;

class DailyBriefingPrompt extends AbstractAmeliaAbility
{
    private const ALLOWED_FOCUS = array('all', 'pending_actions', 'unpaid', 'schedule_gaps');

    public function getName(): string
    {
        return 'amelia/daily-briefing';
    }

    protected function getLabel(): string
    {
        return __('Daily Briefing', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Generate a structured operational briefing for a target day: appointments timeline,' .
            ' pending approvals, unpaid balances, blocked calendar windows, group events, and open schedule gaps.',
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
     * MCP Prompt arguments are always strings in JSON-RPC prompts/get requests.
     *
     * @return array<string, mixed>
     */
    protected function getInputSchema(): array
    {
        $properties = array(
            'date' => array(
                'type'        => 'string',
                'description' => 'Target date in YYYY-MM-DD format (optional; defaults to today in the WordPress site timezone).',
            ),
        );

        if (McpPermissions::isMultipleEmployeesAvailable()) {
            $properties['employeeId'] = array(
                'type'        => 'string',
                'description' => 'Optional employee ID to scope the briefing to a single staff member.',
            );
        }

        $properties['focus'] = array(
            'type'        => 'string',
            'description' => 'Optional briefing focus: "all" (default), "pending_actions", "unpaid", or "schedule_gaps".',
        );

        return array(
            'type'                 => 'object',
            'default'              => array(),
            'properties'           => $properties,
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

        $rawDate = isset($input['date']) ? sanitize_text_field(trim(McpDataHelper::toString($input['date']))) : '';
        if ($rawDate === '') {
            $targetDt = $now;
        } else {
            $parsedDt = McpDataHelper::parseDateTime($rawDate, 'Y-m-d', $tz);
            if ($parsedDt === null) {
                return new WP_Error(
                    'amelia_invalid_date',
                    __('Invalid date format. Expected YYYY-MM-DD.', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            $targetDt = $parsedDt;
        }

        $focus = isset($input['focus']) ? sanitize_text_field(trim(McpDataHelper::toString($input['focus']))) : 'all';
        if ($focus === '') {
            $focus = 'all';
        }
        if (!in_array($focus, self::ALLOWED_FOCUS, true)) {
            return new WP_Error(
                'amelia_invalid_focus',
                __('Invalid focus. Allowed values: "all", "pending_actions", "unpaid", "schedule_gaps".', 'ameliabooking'),
                array('status' => 400)
            );
        }

        $employeeId = null;
        if (isset($input['employeeId']) && trim(McpDataHelper::toString($input['employeeId'])) !== '') {
            $parsedEmpId = McpDataHelper::toNullableId($input['employeeId']);
            if ($parsedEmpId === null) {
                return new WP_Error(
                    'amelia_invalid_employee',
                    __('employeeId must be a positive integer.', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            $employeeId = $parsedEmpId;
        }

        $context = self::resolveSiteContext($employeeId);

        $dateStr      = $targetDt->format('Y-m-d');
        $dayOfWeek    = $targetDt->format('l');
        $capabilities = self::resolvePromptCapabilities();
        $text         = self::buildPromptText(
            $dateStr,
            $dayOfWeek,
            $now->format('Y-m-d H:i'),
            $tz->getName(),
            $focus,
            $context['employeeId'],
            $context['currency'],
            $capabilities
        );

        return array(
            'description' => sprintf('Amelia operational daily briefing for %s (%s)', $dateStr, $dayOfWeek),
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
        return McpPermissions::canReadDailyBriefing();
    }

    /**
     * @return array{employeeId: int|null, currency: string}
     */
    private static function resolveSiteContext(?int $requestedEmployeeId): array
    {
        $employeeId = $requestedEmployeeId;
        $currency   = '';

        try {
            $container = McpApplicationInvoker::getContainer();
            if ($container->has('logged.in.user')) {
                $user = $container->get('logged.in.user');
                if ($user instanceof AbstractUser && $user->getType() === AbstractUser::USER_ROLE_PROVIDER) {
                    $userData = $user->toArray();
                    $parsedId = isset($userData['id']) ? McpDataHelper::toNullableId($userData['id']) : null;
                    if ($parsedId !== null) {
                        $employeeId = $parsedId;
                    }
                }
            }
            if ($container->has('domain.settings.service')) {
                $payments = $container->get('domain.settings.service')->getCategorySettings('payments');
                if (is_array($payments) && !empty($payments['currency'])) {
                    $currency = McpDataHelper::toString($payments['currency']);
                }
            }
        } catch (Throwable $e) {
            // Best-effort site metadata enrichment; prompt still works without container state.
        }

        return array(
            'employeeId' => $employeeId,
            'currency'   => $currency,
        );
    }

    /**
     * Resolve which tools the current user can actually call so the briefing prompt
     * never instructs the model to invoke unexposed or forbidden abilities.
     *
     * @return array<string, bool>
     */
    private static function resolvePromptCapabilities(): array
    {
        if (!McpPermissions::isAuthorizedAmeliaUser()) {
            return array(
                'canReadBlockTimes'          => true,
                'canReadEvents'              => true,
                'canListServices'            => true,
                'canReadEmployees'           => true,
                'canUpdateAppointmentStatus' => true,
                'canManageBlockTime'         => true,
            );
        }

        return array(
            'canReadBlockTimes'          => McpPermissions::canReadBlockTimes(),
            'canReadEvents'              => McpPermissions::canReadEvents(),
            'canListServices'            => McpPermissions::canListServices(),
            'canReadEmployees'           => McpPermissions::canReadEmployees(),
            'canUpdateAppointmentStatus' => McpPermissions::canUpdateAppointmentStatus(),
            'canManageBlockTime'         => McpPermissions::canManageBlockTime(),
        );
    }

    /**
     * @param array<string, bool>|null $capabilities
     */
    public static function buildPromptText(
        string $date,
        string $dayOfWeek,
        string $currentSiteTime,
        string $timeZone,
        string $focus,
        ?int $employeeId,
        string $currency = '',
        ?array $capabilities = null
    ): string {
        $caps = $capabilities !== null ? $capabilities : self::resolvePromptCapabilities();

        $scopeLine    = $employeeId !== null
            ? "Staff scope: employeeId={$employeeId} only."
            : 'Staff scope: all active employees.';
        $currencyLine = $currency !== '' ? " | Currency: {$currency}" : '';

        $empFilterHint = $employeeId !== null
            ? " (filtering by employeeId={$employeeId} where supported)"
            : '';

        $steps   = array();
        $stepNum = 1;

        $steps[] = "{$stepNum}. Call amelia/list-appointments with dates=[\"{$date}\", \"{$date}\"]{$empFilterHint}.";
        $stepNum++;

        $steps[] = "{$stepNum}. For any pending appointments or appointments where payment/notes need inspection, call amelia/get-appointment"
            . ' to check paid vs due amounts, coupon codes, extras, and customer contact info.';
        $stepNum++;

        if (!empty($caps['canReadBlockTimes'])) {
            $steps[] = "{$stepNum}. Call amelia/list-block-times with dates=[\"{$date}\", \"{$date}\"]{$empFilterHint}"
                . ' to identify staff meetings, breaks, or time off.';
            $stepNum++;
        }

        if (!empty($caps['canReadEvents'])) {
            $steps[] = "{$stepNum}. If events are relevant to the business, call amelia/list-events with dates=[\"{$date}\", \"{$date}\"]"
                . ' to include group events.';
            $stepNum++;
        }

        $catalogTools = array();
        if (!empty($caps['canListServices'])) {
            $catalogTools[] = 'amelia/list-services';
        }
        if (!empty($caps['canReadEmployees'])) {
            $catalogTools[] = 'amelia/list-employees';
        }
        if (!empty($catalogTools)) {
            $steps[] = "{$stepNum}. Resolve catalog names via " . implode(' and ', $catalogTools) . ' if needed.';
            $stepNum++;
        }

        $sections   = array(
            '- **Summary KPIs**: total appointments (approved / pending / canceled), total expected vs paid revenue, and active staff.',
            '- **Chronological Schedule**: time, service, employee, customer, and booking/payment status.',
            '- **Action Required**: pending bookings awaiting approval, unpaid/partially paid balances, or special customer notes.',
        );
        if (!empty($caps['canReadBlockTimes']) || !empty($caps['canReadEvents'])) {
            if (!empty($caps['canReadBlockTimes']) && !empty($caps['canReadEvents'])) {
                $sections[] = '- **Blocked Time & Events**: calendar blocks and group events affecting capacity.';
            } elseif (!empty($caps['canReadBlockTimes'])) {
                $sections[] = '- **Blocked Time**: calendar blocks affecting capacity.';
            } else {
                $sections[] = '- **Group Events**: scheduled events affecting capacity.';
            }
        }

        $followUps = array();
        if (!empty($caps['canUpdateAppointmentStatus'])) {
            $followUps[] = 'approving pending bookings';
        }
        if (!empty($caps['canManageBlockTime'])) {
            $followUps[] = 'blocking time';
        }
        $followUpHint = !empty($followUps)
            ? ' (e.g. ' . implode(' or ', $followUps) . ')'
            : '';
        $sections[]   = '- **Next Suggested Actions**: concrete follow-ups available to this user on confirmation' . $followUpHint . '.';

        return implode("\n", array_merge(
            array(
                "Prepare an Amelia operational daily briefing for {$date} ({$dayOfWeek}).",
                "Site local time now: {$currentSiteTime} ({$timeZone}){$currencyLine}",
                $scopeLine,
                "Briefing focus: {$focus}",
                '',
                'Follow these steps using read-only Amelia MCP tools first (do NOT modify any records without asking first):',
            ),
            $steps,
            array(
                '',
                'Present a concise, scannable briefing structured into:',
            ),
            $sections
        ));
    }
}
