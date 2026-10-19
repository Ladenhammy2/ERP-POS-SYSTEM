<?php

namespace App\Support;

/**
 * Gateway to the Notifications module's dispatch engine.
 *
 * Core code fires triggers through this shim instead of importing the
 * module's DispatchService directly. The module binds
 * 'notifications.dispatcher' in its service provider; when
 * Modules/Notifications is absent or disabled, every call no-ops
 * (returns null) so sales, purchases and payments keep working with
 * no messaging layer installed.
 */
class NotificationDispatcher
{
    /**
     * Fire a notification trigger.
     *
     * @param string $key    Template key — e.g. 'new_sale', 'sale_payment_received'
     * @param mixed  $model  Source document (Sale, SalePayment, PurchaseOrder, ...)
     * @param array  $extra  Additional context merged into the tag map
     */
    public function trigger(string $key, $model = null, array $extra = []): mixed
    {
        $service = self::service();

        return ($service && method_exists($service, 'trigger'))
            ? $service->trigger($key, $model, $extra)
            : null;
    }

    /**
     * Scheduled/internal dispatch — no source document (low stock, daily
     * summary, security alerts). Same no-op contract as trigger().
     */
    public function triggerSystem(string $key, int $companyId, array $extra = []): mixed
    {
        $service = self::service();

        return ($service && method_exists($service, 'triggerSystem'))
            ? $service->triggerSystem($key, $companyId, $extra)
            : null;
    }

    public static function available(): bool
    {
        return self::service() !== null;
    }

    private static function service(): ?object
    {
        return app()->bound('notifications.dispatcher')
            ? app('notifications.dispatcher')
            : null;
    }
}
