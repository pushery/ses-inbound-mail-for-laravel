<?php

declare(strict_types=1);

namespace Pushery\SesInboundMail\Aws;

use Aws\Exception\AwsException;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Config\Repository as Config;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

/**
 * The recipients the application adds to the receiving path at runtime, such as a domain a customer
 * points at SES with its MX record once the application has seen the domain verified.
 *
 * They stand in a receipt rule of their own beside the application's rule, with the same actions.
 * `ses-inbound-mail:setup-aws` creates it where `ses-inbound-mail.aws.runtime_recipients` is on, keeps
 * its actions as wanted and leaves its recipients alone, and so does a check. A rule without
 * recipients takes the mail of every verified domain of the account, so the rule is off while it
 * holds none: removing the last recipient turns it off, and adding the first turns it on.
 *
 * Adding and removing are idempotent. Each reads the rule and writes it back under a lock of the
 * default cache store, so two changes at once do not undo each other. SES takes at most 100
 * recipients in one rule.
 *
 * @phpstan-type RuleFields array{Name?: string, TlsPolicy?: 'Optional'|'Require', Actions?: list<array<mixed>>, ScanEnabled?: bool}
 */
final readonly class RuntimeRecipients
{
    /** The most recipients SES takes in one receipt rule. */
    public const int MAXIMUM = 100;

    /** A recipient as SES takes it: an address, a domain, or a domain with a leading dot for its subdomains. */
    private const string RECIPIENT = '/^(?:[^@\s,]+@)?\.?(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+(?:[a-z]{2,63}|xn--[a-z0-9-]{1,59})\z/';

    /** How many seconds a change waits for the lock, and how long it may hold it. */
    private const int LOCK_WAIT = 10;

    private const int LOCK_HOLD = 30;

    public function __construct(
        private AwsClients $clients,
        private Config $config,
        private Cache $cache,
    ) {}

    /**
     * The recipients the rule holds, in lowercase and in their order.
     *
     * @return list<string>
     *
     * @throws LogicException when runtime recipients are off
     * @throws RuntimeException when the rule does not exist
     */
    public function all(): array
    {
        return $this->rule($this->target())[0];
    }

    /**
     * Adds a recipient, and turns the rule on where it was the first.
     *
     * @return bool whether the rule changed, false where it held the recipient already
     *
     * @throws InvalidArgumentException when the recipient is no address or domain
     * @throws LogicException when runtime recipients are off
     * @throws RuntimeException when the rule does not exist or holds the most recipients SES takes
     */
    public function add(string $recipient): bool
    {
        $recipient = $this->normalized($recipient);

        return $this->locked(function (SetupTarget $target) use ($recipient): bool {
            [$recipients, $rule] = $this->rule($target);

            if (in_array($recipient, $recipients, true)) {
                return false;
            }

            if (count($recipients) >= self::MAXIMUM) {
                throw new RuntimeException(sprintf('The receipt rule %s holds %d recipients, the most SES takes in one rule.', $target->runtimeRule(), self::MAXIMUM));
            }

            $this->write($rule, [...$recipients, $recipient]);

            return true;
        });
    }

    /**
     * Removes a recipient, and turns the rule off where it was the last.
     *
     * @return bool whether the rule changed, false where it did not hold the recipient
     *
     * @throws InvalidArgumentException when the recipient is no address or domain
     * @throws LogicException when runtime recipients are off
     * @throws RuntimeException when the rule does not exist
     */
    public function remove(string $recipient): bool
    {
        $recipient = $this->normalized($recipient);

        return $this->locked(function (SetupTarget $target) use ($recipient): bool {
            [$recipients, $rule] = $this->rule($target);

            if (! in_array($recipient, $recipients, true)) {
                return false;
            }

            $this->write($rule, array_values(array_diff($recipients, [$recipient])));

            return true;
        });
    }

    /** @throws LogicException when runtime recipients are off */
    private function target(): SetupTarget
    {
        $target = SetupTarget::fromConfig($this->config);

        if (! $target->runtimeRecipients) {
            throw new LogicException('Recipients are added at runtime only where SES_INBOUND_MAIL_RUNTIME_RECIPIENTS is on and ses-inbound-mail:setup-aws has run with it.');
        }

        return $target;
    }

    /**
     * The recipients of the runtime rule in lowercase, and the fields of the rule an update takes back, as
     * SES describes them. The recipients and whether the rule is on are not among the fields, since a
     * write sets both.
     *
     * @return array{list<string>, RuleFields}
     *
     * @throws RuntimeException when the rule does not exist
     */
    private function rule(SetupTarget $target): array
    {
        try {
            $described = $this->clients->ses()->describeReceiptRule(['RuleSetName' => AwsSetup::RULE_SET, 'RuleName' => $target->runtimeRule()])->get('Rule');
        } catch (AwsException $exception) {
            throw in_array($exception->getAwsErrorCode(), ['RuleDoesNotExist', 'RuleSetDoesNotExist'], true)
                ? new RuntimeException(sprintf('The receipt rule %s does not exist. Run ses-inbound-mail:setup-aws with SES_INBOUND_MAIL_RUNTIME_RECIPIENTS on first.', $target->runtimeRule()), 0, $exception)
                : $exception;
        }

        $described = is_array($described) ? $described : [];
        $name = $described['Name'] ?? null;
        $policy = $described['TlsPolicy'] ?? null;
        $actions = $described['Actions'] ?? null;
        $scan = $described['ScanEnabled'] ?? null;
        $rule = [];

        if (is_string($name)) {
            $rule['Name'] = $name;
        }

        if ($policy === 'Optional' || $policy === 'Require') {
            $rule['TlsPolicy'] = $policy;
        }

        if (is_array($actions)) {
            $rule['Actions'] = array_values(array_filter($actions, is_array(...)));
        }

        if (is_bool($scan)) {
            $rule['ScanEnabled'] = $scan;
        }

        $held = $described['Recipients'] ?? null;
        $recipients = [];

        foreach (is_array($held) ? $held : [] as $recipient) {
            if (is_string($recipient) && ! in_array(strtolower($recipient), $recipients, true)) {
                $recipients[] = strtolower($recipient);
            }
        }

        return [$recipients, $rule];
    }

    /**
     * Writes the rule back with the given recipients, on where it has any and off where it has none.
     *
     * @param  RuleFields  $rule
     * @param  list<string>  $recipients
     */
    private function write(array $rule, array $recipients): void
    {
        $this->clients->ses()->updateReceiptRule([
            'RuleSetName' => AwsSetup::RULE_SET,
            'Rule' => ['Recipients' => $recipients, 'Enabled' => $recipients !== []] + $rule,
        ]);
    }

    /**
     * Runs a change of the rule under the lock of the default cache store.
     *
     * @param  callable(SetupTarget): bool  $change
     *
     * @throws RuntimeException when the default cache store gives no lock
     */
    private function locked(callable $change): bool
    {
        $target = $this->target();
        $store = $this->cache->getStore();

        if (! $store instanceof LockProvider) {
            throw new RuntimeException('The recipients of the runtime rule change under a lock, and the default cache store gives none. Use a store that does, such as database, redis or file.');
        }

        return $store->lock('ses-inbound-mail:recipients:'.$target->runtimeRule(), self::LOCK_HOLD)
            ->block(self::LOCK_WAIT, static fn (): bool => $change($target)) === true;
    }

    /** @throws InvalidArgumentException when the recipient is no address or domain */
    private function normalized(string $recipient): string
    {
        $normalized = strtolower(trim($recipient));

        if (preg_match(self::RECIPIENT, $normalized) !== 1) {
            throw new InvalidArgumentException(sprintf('"%s" is no address or domain SES takes as a recipient.', $recipient));
        }

        return $normalized;
    }
}
