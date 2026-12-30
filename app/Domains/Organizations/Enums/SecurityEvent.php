<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Enums;

/**
 * Security-relevant events recorded to the activity log.
 *
 * Every entry is written with `category = security` so the activity log page
 * can separate the security audit trail from ordinary record changes. The
 * enum value is stored in the `action` column.
 */
enum SecurityEvent: string
{
    public const CATEGORY = 'security';

    case LOGIN = 'auth.login';
    case LOGOUT = 'auth.logout';
    case LOGIN_FAILED = 'auth.failed';
    case LOCKOUT = 'auth.lockout';
    case PASSWORD_CHECK_FAILED = 'auth.password_check_failed';
    case PASSWORD_CHECK_LOCKED = 'auth.password_check_locked';
    case PASSWORD_RESET_REQUESTED = 'auth.password_reset_requested';
    case PASSWORD_RESET = 'auth.password_reset';
    case TWO_FACTOR_ENABLED = 'two_factor.enabled';
    case TWO_FACTOR_DISABLED = 'two_factor.disabled';
    case TWO_FACTOR_FAILED = 'two_factor.failed';
    case SIGN_IN_UNLOCKED = 'auth.sign_in_unlocked';
    case TWO_FACTOR_UNLOCKED = 'two_factor.unlocked';
    case API_TOKEN_CREATED = 'api_token.created';
    case API_TOKEN_REVOKED = 'api_token.revoked';
    case PERMISSION_DENIED = 'authz.denied';
    case USER_CREATED = 'user.created';
    case USER_ROLE_CHANGED = 'user.role_changed';
    case USER_ROLES_SYNCED = 'user.roles_synced';
    case PASSWORD_CHANGED = 'user.password_changed';
    case EMAIL_CHANGED = 'user.email_changed';
    case ROLE_CREATED = 'role.created';
    case ROLE_UPDATED = 'role.updated';
    case ROLE_DELETED = 'role.deleted';
    case PORTAL_LOGIN = 'portal.login';
    case PORTAL_LOGIN_FAILED = 'portal.failed';
    case PORTAL_LOCKOUT = 'portal.lockout';
    case PORTAL_INVITE_SENT = 'portal.invite_sent';
    case PORTAL_ACCESS_REVOKED = 'portal.access_revoked';
    case PORTAL_SIGN_IN_UNLOCKED = 'portal.sign_in_unlocked';
    case ORGANIZATION_SWITCHED = 'organization.switched';
    case ORGANIZATION_CREATED = 'organization.created';
    case ORGANIZATION_STATUS_CHANGED = 'organization.status_changed';
    case MEMBERSHIP_ADDED = 'membership.added';
    case MEMBERSHIP_ROLE_CHANGED = 'membership.role_changed';
    case MEMBERSHIP_ACCESS_CHANGED = 'membership.access_changed';
    case MEMBERSHIP_REMOVED = 'membership.removed';
    case INVITATION_SENT = 'invitation.sent';
    case INVITATION_ACCEPTED = 'invitation.accepted';
    case INVITATION_REVOKED = 'invitation.revoked';
    case WAREHOUSE_ACCESS_POLICY_CHANGED = 'warehouse.access_policy_changed';
    case PLUGIN_UPLOADED = 'plugin.uploaded';
    case PLUGIN_INSTALLED = 'plugin.installed';
    case PLUGIN_UPDATED = 'plugin.updated';
    case PLUGIN_ACTIVATED = 'plugin.activated';
    case PLUGIN_DEACTIVATED = 'plugin.deactivated';
    case PLUGIN_DELETED = 'plugin.deleted';
    case UPDATE_STARTED = 'update.started';
    case UPDATE_FINISHED = 'update.finished';
    case UPDATE_FAILED = 'update.failed';
    case BACKUP_CREATED = 'backup.created';
    case BACKUP_RESTORED = 'backup.restored';
    case BACKUP_RESTORE_FAILED = 'backup.restore_failed';
    case BACKUP_DELETED = 'backup.deleted';
    case WEBHOOK_CREATED = 'webhook.created';
    case WEBHOOK_UPDATED = 'webhook.updated';
    case WEBHOOK_DELETED = 'webhook.deleted';
    case SHIPPING_SETTINGS_CHANGED = 'settings.shipping_changed';
    case EXCHANGE_RATE_SETTINGS_CHANGED = 'settings.exchange_rates_changed';
    case FAILED_JOB_RETRIED = 'queue.failed_job_retried';
    case FAILED_JOB_DELETED = 'queue.failed_job_deleted';

    /**
     * Human-readable label for display.
     */
    public function label(): string
    {
        return match ($this) {
            self::LOGIN => 'Signed in',
            self::LOGOUT => 'Signed out',
            self::LOGIN_FAILED => 'Failed sign-in',
            self::LOCKOUT => 'Sign-in locked out',
            self::PASSWORD_CHECK_FAILED => 'Wrong password when confirming identity',
            self::PASSWORD_CHECK_LOCKED => 'Identity confirmation locked after wrong passwords',
            self::PASSWORD_RESET_REQUESTED => 'Password reset requested',
            self::PASSWORD_RESET => 'Password reset completed',
            self::TWO_FACTOR_ENABLED => 'Two-factor enabled',
            self::TWO_FACTOR_DISABLED => 'Two-factor disabled',
            self::TWO_FACTOR_FAILED => 'Two-factor challenge failed',
            self::SIGN_IN_UNLOCKED => 'Sign-in limit cleared',
            self::TWO_FACTOR_UNLOCKED => 'Two-factor lockout cleared',
            self::API_TOKEN_CREATED => 'API token created',
            self::API_TOKEN_REVOKED => 'API token revoked',
            self::PERMISSION_DENIED => 'Permission denied',
            self::USER_CREATED => 'User created',
            self::USER_ROLE_CHANGED => 'User role changed',
            self::USER_ROLES_SYNCED => 'User custom roles changed',
            self::PASSWORD_CHANGED => 'Password changed',
            self::EMAIL_CHANGED => 'Sign-in email changed',
            self::ROLE_CREATED => 'Role created',
            self::ROLE_UPDATED => 'Role updated',
            self::ROLE_DELETED => 'Role deleted',
            self::PORTAL_LOGIN => 'Customer portal sign-in',
            self::PORTAL_LOGIN_FAILED => 'Failed customer portal sign-in',
            self::PORTAL_LOCKOUT => 'Customer portal sign-in locked out',
            self::PORTAL_INVITE_SENT => 'Customer portal invitation sent',
            self::PORTAL_ACCESS_REVOKED => 'Customer portal access revoked',
            self::PORTAL_SIGN_IN_UNLOCKED => 'Customer portal sign-in limit cleared',
            self::ORGANIZATION_SWITCHED => 'Switched organization',
            self::ORGANIZATION_CREATED => 'Organization created',
            self::ORGANIZATION_STATUS_CHANGED => 'Organization status changed',
            self::MEMBERSHIP_ADDED => 'Organization member added',
            self::MEMBERSHIP_ROLE_CHANGED => 'Organization member role changed',
            self::MEMBERSHIP_ACCESS_CHANGED => 'Organization member access changed',
            self::MEMBERSHIP_REMOVED => 'Organization member removed',
            self::INVITATION_SENT => 'Organization invitation sent',
            self::INVITATION_ACCEPTED => 'Organization invitation accepted',
            self::INVITATION_REVOKED => 'Organization invitation revoked',
            self::WAREHOUSE_ACCESS_POLICY_CHANGED => 'Warehouse access policy changed',
            self::PLUGIN_UPLOADED => 'Plugin uploaded',
            self::PLUGIN_INSTALLED => 'Plugin installed',
            self::PLUGIN_UPDATED => 'Plugin updated',
            self::PLUGIN_ACTIVATED => 'Plugin activated',
            self::PLUGIN_DEACTIVATED => 'Plugin deactivated',
            self::PLUGIN_DELETED => 'Plugin deleted',
            self::UPDATE_STARTED => 'Update started',
            self::UPDATE_FINISHED => 'Update finished',
            self::UPDATE_FAILED => 'Update failed',
            self::BACKUP_CREATED => 'Backup created',
            self::BACKUP_RESTORED => 'Backup restored',
            self::BACKUP_RESTORE_FAILED => 'Backup restore failed',
            self::BACKUP_DELETED => 'Backup deleted',
            self::WEBHOOK_CREATED => 'Webhook created',
            self::WEBHOOK_UPDATED => 'Webhook changed',
            self::WEBHOOK_DELETED => 'Webhook deleted',
            self::SHIPPING_SETTINGS_CHANGED => 'Shipping settings changed',
            self::EXCHANGE_RATE_SETTINGS_CHANGED => 'Exchange rate settings changed',
            self::FAILED_JOB_RETRIED => 'Failed job retried',
            self::FAILED_JOB_DELETED => 'Failed job deleted',
        };
    }

    /**
     * Label/value pairs for front-end filter options.
     *
     * @return array<int, array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(
            fn (self $c) => ['value' => $c->value, 'label' => $c->label()],
            self::cases()
        );
    }
}
