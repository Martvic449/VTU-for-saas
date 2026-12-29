<?php

namespace App\Models\Concerns;

/**
 * Deprecated: do not use.
 *
 * Tenant isolation in this codebase is explicit at each query/controller
 * boundary because platform, tenant-owner, tenant-customer and direct-user
 * contexts have different scoping rules. A global tenant scope would break
 * platform/finance queries and can silently hide rows in console jobs.
 * Retained as a no-op for backwards compatibility; new models must scope
 * tenant-owned queries explicitly and be covered by isolation tests.
 */
trait BelongsToCurrentTenant
{
}
