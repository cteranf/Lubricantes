<?php

namespace App\Support;

use InvalidArgumentException;

final class AuditEventContract
{
    public const AUTH_LOGIN_SUCCEEDED = 'auth.login.succeeded';

    public const AUTH_LOGIN_FAILED = 'auth.login.failed';

    public const AUTH_LOGIN_DENIED = 'auth.login.denied';

    public const AUTH_LOGIN_UNVERIFIED_REJECTED = 'auth.login.unverified_rejected';

    public const AUTH_LOGOUT = 'auth.logout';

    public const AUTH_SESSION_REVOKED = 'auth.session.revoked';

    public const USER_CREATED = 'user.created';

    public const USER_UPDATED = 'user.updated';

    public const USER_ROLE_CHANGED = 'user.role.changed';

    public const USER_STATUS_CHANGED = 'user.status.changed';

    public const USER_PASSWORD_CHANGED = 'user.password.changed';

    public const USER_PASSWORD_RESET = 'user.password.reset';

    public const EMAIL_VERIFICATION_SENT = 'email_verification.sent';

    public const EMAIL_VERIFICATION_COMPLETED = 'email_verification.completed';

    public const EMAIL_VERIFICATION_RESEND_REQUESTED = 'email_verification.resend_requested';

    public const PRODUCT_REVIEW_PUBLISHED = 'product_review.published';

    public const PRODUCT_REVIEW_REJECTED = 'product_review.rejected';

    public const PRODUCT_REVIEW_HIDDEN = 'product_review.hidden';

    public const PRODUCT_REVIEW_SETTINGS_UPDATED = 'product_review.settings_updated';

    public const PRODUCT_REVIEW_REOPENED = 'product_review.reopened';

    public const BUSINESS_PROFILE_UPDATED = 'business_profile.updated';

    public const BUSINESS_TAX_PROFILE_VERSION_CREATED = 'business_tax_profile.version_created';

    public const ELECTRONIC_INVOICE_SETTINGS_UPDATED = 'electronic_invoice.settings_updated';

    public const ELECTRONIC_DOCUMENT_PREPARED = 'electronic_document.prepared';

    public const ELECTRONIC_DOCUMENT_UPDATED = 'electronic_document.updated';

    public const SECURITY_ACCESS_DENIED = 'security.access.denied';

    public const SYSTEM_COMMAND_COMPLETED = 'system.command.completed';

    public const AUDIT_LOGS_VIEWED = 'audit.logs.viewed';

    public const AUDIT_LOG_VIEWED = 'audit.log.viewed';

    public const ACTOR_USER = 'user';

    public const ACTOR_SYSTEM = 'system';

    public const ACTOR_COMMAND = 'command';

    public const RESULT_SUCCEEDED = 'succeeded';

    public const RESULT_FAILED = 'failed';

    public const RESULT_DENIED = 'denied';

    public const FAILURE_INVALID_CREDENTIALS = 'invalid_credentials';

    public const FAILURE_ACCOUNT_INACTIVE = 'account_inactive';

    public const FAILURE_PROTECTED_ACCESS_DENIED = 'protected_access_denied';

    public const FAILURE_EMAIL_VERIFICATION_REQUIRED = 'email_verification_required';

    public const CATEGORY_AUTHENTICATION = 'authentication';

    public const CATEGORY_ACCESS = 'access';

    public const CATEGORY_USER_SECURITY = 'user_security';

    public const CATEGORY_SYSTEM = 'system';

    public const RETENTION_ACCESS = 'access';

    public const RETENTION_ADMINISTRATIVE = 'administrative';

    public const ACTIONS = [
        self::AUTH_LOGIN_SUCCEEDED,
        self::AUTH_LOGIN_FAILED,
        self::AUTH_LOGIN_DENIED,
        self::AUTH_LOGIN_UNVERIFIED_REJECTED,
        self::AUTH_LOGOUT,
        self::AUTH_SESSION_REVOKED,
        self::USER_CREATED,
        self::USER_UPDATED,
        self::USER_ROLE_CHANGED,
        self::USER_STATUS_CHANGED,
        self::USER_PASSWORD_CHANGED,
        self::USER_PASSWORD_RESET,
        self::EMAIL_VERIFICATION_SENT,
        self::EMAIL_VERIFICATION_COMPLETED,
        self::EMAIL_VERIFICATION_RESEND_REQUESTED,
        self::PRODUCT_REVIEW_PUBLISHED,
        self::PRODUCT_REVIEW_REJECTED,
        self::PRODUCT_REVIEW_HIDDEN,
        self::PRODUCT_REVIEW_SETTINGS_UPDATED,
        self::PRODUCT_REVIEW_REOPENED,
        self::BUSINESS_PROFILE_UPDATED,
        self::BUSINESS_TAX_PROFILE_VERSION_CREATED,
        self::ELECTRONIC_INVOICE_SETTINGS_UPDATED,
        self::ELECTRONIC_DOCUMENT_PREPARED,
        self::ELECTRONIC_DOCUMENT_UPDATED,
        self::SECURITY_ACCESS_DENIED,
        self::SYSTEM_COMMAND_COMPLETED,
        self::AUDIT_LOGS_VIEWED,
        self::AUDIT_LOG_VIEWED,
    ];

    public const ACTOR_TYPES = [self::ACTOR_USER, self::ACTOR_SYSTEM, self::ACTOR_COMMAND];

    public const RESULTS = [self::RESULT_SUCCEEDED, self::RESULT_FAILED, self::RESULT_DENIED];

    public const FAILURE_CODES = [self::FAILURE_INVALID_CREDENTIALS, self::FAILURE_ACCOUNT_INACTIVE, self::FAILURE_PROTECTED_ACCESS_DENIED, self::FAILURE_EMAIL_VERIFICATION_REQUIRED];

    public const AUDITABLE_TYPES = ['user', 'order', 'product', 'category', 'brand', 'branch', 'warehouse', 'payment_setting', 'payment_receiving_account', 'product_review_setting', 'business_profile', 'business_tax_profile', 'electronic_invoice_settings', 'electronic_document'];

    public const SPECIALIZED_LOG_TYPES = [
        'contact_inquiry_histories', 'inventory_movements', 'inventory_reservations',
        'order_delivery_histories', 'order_fulfillment_histories', 'order_handling_histories',
        'payment_resolution_histories', 'payment_submission_histories', 'payment_transactions',
        'payment_webhook_events',
    ];

    public static function categoryFor(string $action): string
    {
        return match ($action) {
            self::AUTH_LOGIN_SUCCEEDED, self::AUTH_LOGIN_FAILED, self::AUTH_LOGIN_DENIED,
            self::AUTH_LOGOUT, self::AUTH_SESSION_REVOKED, self::AUTH_LOGIN_UNVERIFIED_REJECTED => self::CATEGORY_AUTHENTICATION,
            self::SECURITY_ACCESS_DENIED => self::CATEGORY_ACCESS,
            self::AUDIT_LOGS_VIEWED, self::AUDIT_LOG_VIEWED => self::CATEGORY_ACCESS,
            self::USER_CREATED, self::USER_UPDATED, self::USER_ROLE_CHANGED,
            self::USER_STATUS_CHANGED, self::USER_PASSWORD_CHANGED, self::USER_PASSWORD_RESET => self::CATEGORY_USER_SECURITY,
            self::EMAIL_VERIFICATION_SENT, self::EMAIL_VERIFICATION_COMPLETED, self::EMAIL_VERIFICATION_RESEND_REQUESTED => self::CATEGORY_USER_SECURITY,
            self::PRODUCT_REVIEW_PUBLISHED, self::PRODUCT_REVIEW_REJECTED, self::PRODUCT_REVIEW_HIDDEN, self::PRODUCT_REVIEW_SETTINGS_UPDATED, self::PRODUCT_REVIEW_REOPENED, self::BUSINESS_PROFILE_UPDATED, self::BUSINESS_TAX_PROFILE_VERSION_CREATED, self::ELECTRONIC_INVOICE_SETTINGS_UPDATED, self::ELECTRONIC_DOCUMENT_PREPARED, self::ELECTRONIC_DOCUMENT_UPDATED => self::CATEGORY_SYSTEM,
            self::SYSTEM_COMMAND_COMPLETED => self::CATEGORY_SYSTEM,
            default => throw new InvalidArgumentException('La acción de auditoría no está permitida.'),
        };
    }

    public static function retentionFor(string $action): string
    {
        return in_array($action, [self::AUTH_LOGIN_SUCCEEDED, self::AUTH_LOGIN_FAILED, self::AUTH_LOGIN_DENIED, self::AUTH_LOGIN_UNVERIFIED_REJECTED, self::AUTH_LOGOUT, self::AUTH_SESSION_REVOKED, self::SECURITY_ACCESS_DENIED, self::AUDIT_LOGS_VIEWED, self::AUDIT_LOG_VIEWED, self::EMAIL_VERIFICATION_RESEND_REQUESTED], true)
            ? self::RETENTION_ACCESS
            : self::RETENTION_ADMINISTRATIVE;
    }

    public static function expectedFailureCode(string $action): ?string
    {
        return match ($action) {
            self::AUTH_LOGIN_FAILED => self::FAILURE_INVALID_CREDENTIALS,
            self::AUTH_LOGIN_DENIED => self::FAILURE_ACCOUNT_INACTIVE,
            self::AUTH_LOGIN_UNVERIFIED_REJECTED => self::FAILURE_EMAIL_VERIFICATION_REQUIRED,
            self::SECURITY_ACCESS_DENIED => self::FAILURE_PROTECTED_ACCESS_DENIED,
            default => null,
        };
    }

    public static function expectedResult(string $action): string
    {
        return match ($action) {
            self::AUTH_LOGIN_FAILED => self::RESULT_FAILED,
            self::AUTH_LOGIN_DENIED, self::AUTH_LOGIN_UNVERIFIED_REJECTED, self::SECURITY_ACCESS_DENIED => self::RESULT_DENIED,
            default => self::RESULT_SUCCEEDED,
        };
    }

    public static function allowedSnapshotKeys(string $action): array
    {
        return match ($action) {
            self::USER_CREATED => ['role', 'is_active'],
            self::USER_ROLE_CHANGED => ['role'],
            self::USER_STATUS_CHANGED => ['is_active'],
            default => [],
        };
    }

    public static function allowedMetadataKeys(string $action): array
    {
        return match ($action) {
            self::USER_UPDATED => ['changed_fields'],
            self::AUTH_SESSION_REVOKED => ['reason', 'revoked_count'],
            self::SYSTEM_COMMAND_COMPLETED => ['command_name'],
            self::PRODUCT_REVIEW_PUBLISHED, self::PRODUCT_REVIEW_REJECTED, self::PRODUCT_REVIEW_HIDDEN, self::PRODUCT_REVIEW_REOPENED => ['review_id', 'from_status', 'to_status'],
            self::PRODUCT_REVIEW_SETTINGS_UPDATED, self::BUSINESS_PROFILE_UPDATED, self::ELECTRONIC_INVOICE_SETTINGS_UPDATED, self::ELECTRONIC_DOCUMENT_PREPARED, self::ELECTRONIC_DOCUMENT_UPDATED => ['changed_fields'],
            self::BUSINESS_TAX_PROFILE_VERSION_CREATED => ['version', 'event_type', 'regime_code', 'effective_from', 'reason_code', 'context', 'context_label'],
            self::AUDIT_LOGS_VIEWED => ['scope', 'page', 'per_page'],
            self::AUDIT_LOG_VIEWED => ['scope', 'audit_log_id'],
            default => [],
        };
    }
}
