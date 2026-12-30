// Human labels for activity log actions and subject types.
//
// Actions are stored as raw keys ("payment_recorded", "portal.return_requested")
// and subjects as model class names ("App\Models\Purchasing\PurchaseOrder").
// Known ones are translated from admin.activityLog.actions / .subjects in the
// locale files; anything else (a plugin's own action, a new model) falls back
// to a humanized form rather than showing the raw key.

// Every action the core app records. The locale test checks en.json has a
// label for each, so a new action cannot ship showing its raw key.
export const ACTION_KEYS = [
    'created',
    'updated',
    'deleted',
    'viewed',
    'approval_requested',
    'approved',
    'rejected',
    'payment_recorded',
    'payment_refunded',
    'payment_voided',
    'invoice_emailed',
    'emailed',
    'marked_sent',
    'auto_reorder',
    'quick_reorder',
    'return.lines_updated',
    'portal.return_requested',
    'pre_tracking_marked_paid',
    'organization.switched',
    'organization.created',
    'organization.status_changed',
    'membership.added',
    'membership.role_changed',
    'membership.access_changed',
    'membership.removed',
    'invitation.sent',
    'invitation.accepted',
    'invitation.revoked',
    'user.roles_synced',
    'warehouse.access_policy_changed',
    'plugin.uploaded',
    'plugin.installed',
    'plugin.updated',
    'plugin.activated',
    'plugin.deactivated',
    'plugin.deleted',
    'auth.password_check_failed',
    'auth.password_check_locked',
    'auth.sign_in_unlocked',
    'two_factor.unlocked',
    'portal.sign_in_unlocked',
    'user.password_changed',
    'user.email_changed',
    'update.started',
    'update.finished',
    'update.failed',
    'backup.created',
    'backup.restored',
    'backup.restore_failed',
    'backup.deleted',
    'webhook.created',
    'webhook.updated',
    'webhook.deleted',
    'settings.shipping_changed',
    'settings.exchange_rates_changed',
    'queue.failed_job_retried',
    'queue.failed_job_deleted',
    'serial_unreadable',
    'serial_unreadable_undone',
    'serial_unreadable_resolved',
];

// Model basenames that appear as activity subjects.
export const SUBJECT_KEYS = [
    'Customer',
    'CycleCountSchedule',
    'ExchangeRateSetting',
    'Order',
    'Organization',
    'OrganizationInvitation',
    'Plugin',
    'Product',
    'ProductCategory',
    'ProductLocation',
    'ProductVariant',
    'PurchaseOrder',
    'ReturnOrder',
    'Role',
    'ScanSession',
    'Setting',
    'ShippingSetting',
    'StockAdjustmentRequest',
    'StockAudit',
    'StockTransfer',
    'Supplier',
    'User',
    'Warehouse',
    'Webhook',
];

/** "portal.return_requested" -> "portal_return_requested" (i18n paths split on dots). */
export const actionMessageKey = (action) => String(action ?? '').replace(/\./g, '_');

/** "portal.return_requested" -> "Portal return requested". */
export function humanizeKey(key) {
    const words = String(key ?? '')
        .replace(/[._-]+/g, ' ')
        .replace(/\s+/g, ' ')
        .trim()
        .toLowerCase();
    return words ? words.charAt(0).toUpperCase() + words.slice(1) : '';
}

/** "App\Models\Purchasing\PurchaseOrder" -> "PurchaseOrder". */
export const classBasename = (type) => String(type ?? '').split('\\').pop();

/** "PurchaseOrder" -> "Purchase order". */
export function humanizeClass(type) {
    const words = classBasename(type)
        .replace(/([a-z0-9])([A-Z])/g, '$1 $2')
        .replace(/([A-Z])([A-Z][a-z])/g, '$1 $2')
        .toLowerCase();
    return words ? words.charAt(0).toUpperCase() + words.slice(1) : '';
}

/**
 * Label for an action. `t` / `te` are vue-i18n's translate / exists.
 * `securityLabels` supplies default labels for uncatalogued security events.
 */
export function actionLabel(action, { t, te, securityLabels = {} } = {}) {
    if (!action) return '';
    const path = `admin.activityLog.actions.${actionMessageKey(action)}`;
    if (t && te && te(path)) return t(path);
    return securityLabels[action] ?? humanizeKey(action);
}

/** Label for a subject type (a class name or basename). */
export function subjectLabel(type, { t, te } = {}) {
    if (!type) return '';
    const path = `admin.activityLog.subjects.${classBasename(type)}`;
    if (t && te && te(path)) return t(path);
    return humanizeClass(type);
}
