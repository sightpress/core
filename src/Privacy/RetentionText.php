<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy;

use SightPress\Core\Privacy\Contract\RetentionPolicy;
use SightPress\Core\Template\Message;
use SightPress\Core\Tenant\TenantRetention;
use SightPress\Module\Privacy\Retention;

/**
 * How long a data set is kept, in plain words, with this site's own choice where it has one (GD-3, GD-5).
 */
final readonly class RetentionText
{
    public function __construct(private RetentionPolicy $policy)
    {
    }

    public function of(Retention $retention): Message
    {
        $setting = $retention->setting;
        if ($setting !== null && str_starts_with($setting, RetentionPolicy::PREFIX) && in_array(substr($setting, strlen(RetentionPolicy::PREFIX)), $this->policy->keys(), true)) {
            $key = substr($setting, strlen(RetentionPolicy::PREFIX));
            $value = $this->policy->value($key);

            return TenantRetention::inMonths($key)
                ? new Message('{count, plural, one {Kept for # month.} other {Kept for # months.}}', ['count' => $value])
                : new Message('{count, plural, one {Kept for # day.} other {Kept for # days.}}', ['count' => $value]);
        }

        return $retention->days === null
            ? new Message('Kept while your account exists.')
            : new Message('{count, plural, one {Kept for # day.} other {Kept for # days.}}', ['count' => $retention->days]);
    }
}
