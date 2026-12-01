<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Drivers;

use Flexipos\Contracts\Notifications\Channel;
use Flexipos\Contracts\Notifications\ChannelDriver;
use Flexipos\Contracts\Notifications\CredentialField;
use Flexipos\Contracts\Notifications\DriverCredentials;
use Flexipos\Contracts\Notifications\OutboundMessage;
use Flexipos\Contracts\Notifications\SendResult;
use Flexipos\Notifications\Channels\ProviderPolicy;
use Flexipos\Notifications\Rendering\Masking;
use Illuminate\Contracts\Container\Container;
use Psr\Log\LoggerInterface;

/**
 * The `log` provider (T-040 AC-6, AC-8, AC-18).
 *
 * It sends nothing. It writes **exactly one** structured line: the delivery
 * id, the channel, the provider, the template key and the recipient
 * **masked**. Never the subject, the body, the sender, a credential or the
 * unmasked address: a log is read by more people and kept longer than a
 * delivery row, and AC-8 names the five facts that may appear.
 *
 * It declares one optional credential, `sandbox_token`, which has no effect
 * and exists so the encrypted-secret path is exercised end to end without a
 * real secret (D-8). It is received and never read.
 */
final class LogDriver implements BuiltPerChannel, ChannelDriver
{
    public const PROVIDER = 'log';

    public function __construct(
        private readonly Channel $channel,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * @return list<self>
     */
    public static function forEachChannel(Container $container): array
    {
        /** @var LoggerInterface $logger */
        $logger = $container->make(LoggerInterface::class);

        return array_map(
            static fn (Channel $channel): self => new self($channel, $logger),
            ProviderPolicy::configurableChannels(),
        );
    }

    public function channel(): Channel
    {
        return $this->channel;
    }

    public function provider(): string
    {
        return self::PROVIDER;
    }

    /**
     * @return list<CredentialField>
     */
    public function credentialFields(): array
    {
        return [new CredentialField('sandbox_token', false)];
    }

    public function send(OutboundMessage $message, DriverCredentials $credentials): SendResult
    {
        $this->logger->info('notification.log_driver.sent', [
            'delivery_id' => $message->clientReference,
            'channel' => $this->channel->value,
            'provider' => self::PROVIDER,
            'template_key' => $message->templateKey,
            'recipient' => Masking::address($message->recipientAddress),
        ]);

        return SendResult::accepted(self::PROVIDER.':'.$message->clientReference);
    }
}
