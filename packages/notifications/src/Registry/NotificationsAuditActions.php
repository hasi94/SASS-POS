<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Registry;

use Flexipos\Notifications\Features\ActivateChannelConfig\ActivateChannelConfigHandler;
use Flexipos\Notifications\Features\ActivateTemplate\ActivateTemplateHandler;
use Flexipos\Notifications\Features\CreateChannelConfig\CreateChannelConfigHandler;
use Flexipos\Notifications\Features\CreateTemplate\CreateTemplateHandler;
use Flexipos\Notifications\Features\DeactivateChannelConfig\DeactivateChannelConfigHandler;
use Flexipos\Notifications\Features\DeactivateTemplate\DeactivateTemplateHandler;
use Flexipos\Notifications\Features\DeleteChannelConfig\DeleteChannelConfigHandler;
use Flexipos\Notifications\Features\PurgeDeliveries\PurgeDeliveriesHandler;
use Flexipos\Notifications\Features\RecordConsent\RecordConsentHandler;
use Flexipos\Notifications\Features\RetryDelivery\RetryDeliveryHandler;
use Flexipos\Notifications\Features\UpdateChannelConfig\UpdateChannelConfigHandler;
use Flexipos\Notifications\Features\UpdateTemplate\UpdateTemplateHandler;

/**
 * The audit actions this package's handlers write through
 * `AuditTrail::record()` (T-040 plan Ruling 12, AC-103, T-017 Ruling 3).
 *
 * **Built from each handler's own `ACTION` constant, so no literal is
 * copied** (the finance, organization, catalog and customers precedent):
 * this list cannot drift from what the handlers actually pass. It holds the
 * twelve actions T-040 declares, the last of them (a manual retry) arriving
 * with the delivery reads, and T-040b's thirteenth,
 * `notifications_deliveries_purged`, which arrives with the purge handler.
 */
final class NotificationsAuditActions
{
    /**
     * The module every action below belongs to.
     */
    public const MODULE = 'notifications';

    /**
     * @var list<string>
     */
    public const ALL = [
        CreateChannelConfigHandler::ACTION,
        UpdateChannelConfigHandler::ACTION,
        UpdateChannelConfigHandler::CREDENTIALS_ACTION,
        ActivateChannelConfigHandler::ACTION,
        DeactivateChannelConfigHandler::ACTION,
        DeleteChannelConfigHandler::ACTION,
        CreateTemplateHandler::ACTION,
        UpdateTemplateHandler::ACTION,
        ActivateTemplateHandler::ACTION,
        DeactivateTemplateHandler::ACTION,
        RecordConsentHandler::ACTION,
        RetryDeliveryHandler::ACTION,
        PurgeDeliveriesHandler::ACTION,
    ];

    private function __construct() {}
}
