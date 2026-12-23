<?php
declare(strict_types=1);
namespace App;

/* Role → permission matrix. Checked on every admin request (server side), not just hidden in the UI. */
final class Perm
{
    public const MATRIX = [
        'dashboard.view'    => ['owner', 'manager', 'catalog', 'fulfilment', 'support', 'finance'],
        'queue.work'        => ['owner', 'manager', 'fulfilment', 'support'],
        'products.view'     => ['owner', 'manager', 'catalog', 'support', 'fulfilment'],
        'products.edit'     => ['owner', 'manager', 'catalog'],
        'products.publish'  => ['owner', 'manager'],
        'inventory.view'    => ['owner', 'manager', 'catalog', 'fulfilment', 'finance'],
        'inventory.adjust'  => ['owner', 'manager', 'fulfilment'],
        'orders.view'       => ['owner', 'manager', 'fulfilment', 'support', 'finance'],
        'orders.transition' => ['owner', 'manager', 'fulfilment'],
        'orders.note'       => ['owner', 'manager', 'fulfilment', 'support'],
        'payments.view'     => ['owner', 'manager', 'finance'],
        'payments.refund'   => ['owner', 'finance'],
        'payments.reconcile'=> ['owner', 'finance'],
        'shipping.view'     => ['owner', 'manager', 'fulfilment'],
        'shipping.manage'   => ['owner', 'manager', 'fulfilment'],
        'returns.view'      => ['owner', 'manager', 'fulfilment', 'support'],
        'returns.manage'    => ['owner', 'manager', 'fulfilment'],
        'customers.view'    => ['owner', 'manager', 'support'],
        'customers.reveal'  => ['owner', 'manager', 'support'],
        'leads.manage'      => ['owner', 'manager', 'support'],
        'content.edit'      => ['owner', 'manager', 'catalog'],
        'cms.publish'       => ['owner', 'manager'],
        'coupons.edit'      => ['owner', 'manager'],
        'campaigns.manage'  => ['owner', 'manager'],
        'reviews.view'      => ['owner', 'manager', 'support', 'catalog'],
        'reviews.moderate'  => ['owner', 'manager', 'support'],
        'shipping.rules'    => ['owner', 'manager'],
        'orders.cancel'     => ['owner', 'manager'],
        'finance.view'      => ['owner', 'manager', 'finance'],
        'customers.export'  => ['owner', 'manager'],
        'customers.erase'   => ['owner'],
        'storage.manage'    => ['owner', 'manager'],
        'reports.view'      => ['owner', 'manager', 'finance'],
        'reports.export'    => ['owner', 'finance'],
        'settings.edit'     => ['owner'],
        'staff.manage'      => ['owner'],
        'system.view'       => ['owner', 'manager'],
        'audit.view'        => ['owner'],
    ];

    public static function can(?array $user, string $perm): bool
    {
        return $user !== null && in_array($user['role'], self::MATRIX[$perm] ?? [], true);
    }

    public static function require(?array $user, string $perm): void
    {
        if (!self::can($user, $perm)) {
            if ($user) Audit::log('permission.denied', 'permission', $perm, [], '', $user);
            throw HttpException::forbidden('Your role cannot do this.');
        }
    }
}
