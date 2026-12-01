<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Registry;

use Flexipos\Contracts\Access\PermissionDeclaration;

/**
 * The ten permission keys this package owns (T-040 AC-104, plan Ruling 5).
 *
 * **All ten are `is_branch_scoped = false`.** Channels, templates, consents
 * and deliveries belong to the tenant, not to a branch, and every handler
 * asks the resolver at a null scope, so a branch-scoped key would refuse
 * every request. All ten are declared in part 1, so T-040b adds none.
 *
 * `deliveries.view_content` is not a gate on a slice: it is the second
 * decision inside the delivery reads that chooses between the metadata
 * projection and the full one (AC-92). `inbox.read` is used by T-040b.
 *
 * The declarations are values, not rows: the registry sync is the only
 * writer of `permissions`.
 */
final class NotificationsPermissions
{
    public const CHANNELS_VIEW = 'notifications.channels.view';

    public const CHANNELS_MANAGE = 'notifications.channels.manage';

    public const TEMPLATES_VIEW = 'notifications.templates.view';

    public const TEMPLATES_MANAGE = 'notifications.templates.manage';

    public const DELIVERIES_VIEW = 'notifications.deliveries.view';

    public const DELIVERIES_VIEW_CONTENT = 'notifications.deliveries.view_content';

    public const DELIVERIES_RETRY = 'notifications.deliveries.retry';

    public const CONSENTS_VIEW = 'notifications.consents.view';

    public const CONSENTS_MANAGE = 'notifications.consents.manage';

    public const INBOX_READ = 'notifications.inbox.read';

    /** The module name every declaration here carries. */
    public const MODULE = 'notifications';

    /**
     * Every key, in declaration order.
     *
     * @var list<string>
     */
    public const KEYS = [
        self::CHANNELS_VIEW,
        self::CHANNELS_MANAGE,
        self::TEMPLATES_VIEW,
        self::TEMPLATES_MANAGE,
        self::DELIVERIES_VIEW,
        self::DELIVERIES_VIEW_CONTENT,
        self::DELIVERIES_RETRY,
        self::CONSENTS_VIEW,
        self::CONSENTS_MANAGE,
        self::INBOX_READ,
    ];

    /**
     * @return list<PermissionDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new PermissionDeclaration(self::CHANNELS_VIEW, self::MODULE, 'channels', 'List and read channel configurations (never their credentials).', false),
            new PermissionDeclaration(self::CHANNELS_MANAGE, self::MODULE, 'channels', 'Create, update, activate, deactivate and delete channel configurations and replace their credentials.', false),
            new PermissionDeclaration(self::TEMPLATES_VIEW, self::MODULE, 'templates', 'List and read notification templates.', false),
            new PermissionDeclaration(self::TEMPLATES_MANAGE, self::MODULE, 'templates', 'Create, update, activate and deactivate notification templates.', false),
            new PermissionDeclaration(self::DELIVERIES_VIEW, self::MODULE, 'deliveries', 'List, read and count deliveries (metadata and a masked recipient).', false),
            new PermissionDeclaration(self::DELIVERIES_VIEW_CONTENT, self::MODULE, 'deliveries', 'See the subject, the body and the full recipient of a delivery.', false),
            new PermissionDeclaration(self::DELIVERIES_RETRY, self::MODULE, 'deliveries', 'Retry a failed delivery.', false),
            new PermissionDeclaration(self::CONSENTS_VIEW, self::MODULE, 'consents', 'List a customer\'s notification consents.', false),
            new PermissionDeclaration(self::CONSENTS_MANAGE, self::MODULE, 'consents', 'Record a customer\'s notification consent.', false),
            new PermissionDeclaration(self::INBOX_READ, self::MODULE, 'inbox', 'Read one\'s own in-app notifications.', false),
        ];
    }

    private function __construct() {}
}
