<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Audit\Html;

use Olgun\PagePerformance\Audit\HtmlAuditor;
use Olgun\PagePerformance\Audit\HtmlFinding;

/**
 * Strategy contract for a cohesive group of deterministic HTML audit checks.
 *
 * Pattern: **Strategy** — adding a new SEO, accessibility, or Core Web Vitals
 * check is an addition implementing this interface rather than growing a
 * monolithic {@see HtmlAuditor::audit()} method.
 */
interface HtmlCheck
{
    /**
     * @return list<HtmlFinding>
     */
    public function check(HtmlAuditContext $context): array;
}
