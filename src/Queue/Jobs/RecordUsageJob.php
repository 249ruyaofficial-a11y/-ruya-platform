<?php
declare(strict_types=1);

namespace Ruya\Queue\Jobs;

use Ruya\Tenant\TenantContext;

/** Records monthly usage metrics for exactly one authenticated tenant. */
final class RecordUsageJob
{
    public function handle(array $payload, \Database $db): void
    {
        $tenantId = TenantContext::require();
        $requestedTenantId = (int)($payload['institution_id'] ?? 0);
        if ($requestedTenantId !== $tenantId) {
            throw new \RuntimeException('Usage job tenant does not match worker tenant context');
        }

        require_once RUYA_ROOT . '/app/Models/SubscriptionModel.php';
        $model = new \SubscriptionModel();
        $model->recordUsage($tenantId);
    }
}
