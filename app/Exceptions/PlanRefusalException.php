<?php

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;

/**
 * The plan of the community does not give what a person asks for (#1910, ADR 0090). The answer is a 403 with the words for the person,
 * and `metadata.reason` says that it is not about the right of the person or of a token.
 *
 * A BusinessException, so a page that shows the words of one shows these too. Only PlanRefusals makes it. It is a normal answer, so the
 * log has no error for it.
 */
class PlanRefusalException extends BusinessException implements ShouldntReport
{
    /**
     * For a person who can read the plan of the community. WARNING: aligned with PLAN_REQUIRED_REASON (constants.ts)
     */
    public const string PLAN_REQUIRED = 'plan_required';

    /**
     * For everybody else: the answer names no plan. WARNING: aligned with NOT_AVAILABLE_REASON (constants.ts)
     */
    public const string NOT_AVAILABLE = 'not_available';

    /**
     * A number is reached: every reader gets this reason, and only a person who can read the plan gets the numbers.
     * WARNING: aligned with LIMIT_REACHED_REASON (constants.ts)
     */
    public const string LIMIT_REACHED = 'limit_reached';

    /**
     * @param  self::PLAN_REQUIRED|self::NOT_AVAILABLE|self::LIMIT_REACHED  $reason
     * @param  array{feature?: string, limit?: string, used?: int, most?: int, plan?: string|null, plan_url?: string}  $plan  For the people who read the plan only
     * @param  string|null  $field  The field of the thing that the plan does not give, when it has one: it gets the same words
     */
    public function __construct(string $message, string $reason, array $plan = [], ?string $field = null)
    {
        parent::__construct($message, errors: $field === null ? [] : [$field => [$message]], metadata: ['reason' => $reason, ...$plan]);
    }
}
