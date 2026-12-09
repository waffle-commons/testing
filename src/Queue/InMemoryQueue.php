<?php

declare(strict_types=1);

namespace Waffle\Commons\Testing\Queue;

use DateTimeImmutable;
use IgorPhp\IgorBundle\Attribute\WorkerSafe;
use Psr\Clock\ClockInterface;
use Waffle\Commons\Contracts\Queue\Envelope;
use Waffle\Commons\Contracts\Queue\MessageInterface;
use Waffle\Commons\Contracts\Queue\QueueConsumerInterface;
use Waffle\Commons\Contracts\Queue\QueueDispatcherInterface;
use Waffle\Commons\Testing\Exception\InvalidQueueNameException;
use Waffle\Commons\Testing\Exception\UnknownDeliveryException;

use function array_filter;
use function array_key_exists;
use function array_values;
use function preg_match;
use function preg_replace;
use function sprintf;
use function substr;

/**
 * A queue held in memory, for tests ([TEST-01]): it dispatches like the real
 * driver and records every message, so a test asserts what the code under test
 * queued.
 *
 * It also consumes, so a test can run a worker against it. Time comes from the
 * injected clock: a delayed message becomes available when the test advances a
 * frozen clock, and `receive()` never blocks. `reclaim()` plays the transport's
 * recovery after a worker crash.
 *
 * Ids (`memory-1`, `memory-2`, …) and receipts (`receipt-1`, …) are
 * deterministic. No trace context is recorded.
 *
 * The double is mutable on purpose and does not implement `ResettableInterface`:
 * the kernel resets after every request, and a reset would erase what the test
 * is about to assert.
 */
final class InMemoryQueue implements QueueDispatcherInterface, QueueConsumerInterface
{
    #[WorkerSafe(
        scope: 'test',
        reason: 'test double: one instance per test, never resident in a worker; it numbers ids and receipts',
    )]
    private int $sequence = 0;

    /**
     * @var list<Envelope>
     */
    #[WorkerSafe(
        scope: 'test',
        reason: 'test double: one instance per test, never resident in a worker; it records what the test asserts',
    )]
    private array $dispatched = [];

    /**
     * The messages waiting for a delivery, by queue, oldest first.
     *
     * @var array<string, list<Envelope>>
     */
    #[WorkerSafe(
        scope: 'test',
        reason: 'test double: one instance per test, never resident in a worker; it holds the queued messages',
    )]
    private array $waiting = [];

    /**
     * @var array<string, Envelope> The deliveries in flight, by receipt.
     */
    #[WorkerSafe(
        scope: 'test',
        reason: 'test double: one instance per test, never resident in a worker; it holds the deliveries in flight',
    )]
    private array $inFlight = [];

    /**
     * @var list<Envelope>
     */
    #[WorkerSafe(
        scope: 'test',
        reason: 'test double: one instance per test, never resident in a worker; it records what the test asserts',
    )]
    private array $acknowledged = [];

    public function __construct(
        private readonly ClockInterface $clock,
    ) {}

    /**
     * @throws InvalidQueueNameException When the queue name is not a portable one.
     */
    #[\Override]
    public function dispatch(
        MessageInterface $message,
        string $queue = self::DEFAULT_QUEUE,
        ?DateTimeImmutable $availableAt = null,
    ): Envelope {
        self::assertQueueName($queue);
        $envelope = new Envelope('memory-' . ++$this->sequence, $message, $queue, $availableAt ?? $this->clock->now());
        $this->dispatched[] = $envelope;
        $this->waiting[$queue][] = $envelope;

        return $envelope;
    }

    /**
     * The oldest message of `$queue` whose `availableAt` has come, by the
     * clock; it never waits, whatever `$timeoutMs` says.
     *
     * @throws InvalidQueueNameException When the queue name is not a portable one.
     */
    #[\Override]
    public function receive(string $queue, int $timeoutMs = 0): ?Envelope
    {
        self::assertQueueName($queue);
        $now = $this->clock->now();
        $waiting = $this->waiting[$queue] ?? [];
        foreach ($waiting as $index => $envelope) {
            if ($envelope->availableAt > $now) {
                continue;
            }

            unset($waiting[$index]);
            $this->waiting[$queue] = array_values($waiting);

            $receipt = 'receipt-' . ++$this->sequence;
            $received = $envelope->withReceipt($receipt);
            $this->inFlight[$receipt] = $received;

            return $received;
        }

        return null;
    }

    /**
     * @return bool True when this call settled the delivery; false when its receipt is not, or no longer, in flight.
     *
     * @throws UnknownDeliveryException When the envelope carries no receipt: it was never received.
     */
    #[\Override]
    public function acknowledge(Envelope $envelope): bool
    {
        if (!$this->settle($envelope)) {
            return false;
        }

        $this->acknowledged[] = $envelope;

        return true;
    }

    /**
     * @return bool True when this call settled the delivery and queued its next attempt; false when its receipt
     *              is not, or no longer, in flight: nothing is queued.
     *
     * @throws UnknownDeliveryException When the envelope carries no receipt: it was never received.
     */
    #[\Override]
    public function release(Envelope $envelope, DateTimeImmutable $availableAt): bool
    {
        if (!$this->settle($envelope)) {
            return false;
        }

        $this->waiting[$envelope->queue][] = $envelope->withNextAttempt($availableAt);

        return true;
    }

    /**
     * Plays the transport's recovery after a worker crash: every delivery still
     * in flight comes back to its queue as a failed attempt, available now.
     */
    public function reclaim(): void
    {
        $now = $this->clock->now();
        foreach ($this->inFlight as $envelope) {
            $this->waiting[$envelope->queue][] = $envelope->withNextAttempt($now);
        }

        $this->inFlight = [];
    }

    /**
     * Every envelope dispatched, in order, on any queue or on `$queue` only.
     *
     * @return list<Envelope>
     */
    public function dispatched(?string $queue = null): array
    {
        if ($queue === null) {
            return $this->dispatched;
        }

        return array_values(array_filter(
            $this->dispatched,
            static fn(Envelope $envelope): bool => $envelope->queue === $queue,
        ));
    }

    /**
     * Every delivery acknowledged, in order.
     *
     * @return list<Envelope>
     */
    public function acknowledged(): array
    {
        return $this->acknowledged;
    }

    /**
     * Takes the delivery out of flight. Another worker may have settled it first (a real driver's reclaim), so a
     * receipt no longer in flight changes nothing and returns false, as the contract promises.
     *
     * @throws UnknownDeliveryException When the envelope carries no receipt: it was never received.
     */
    private function settle(Envelope $envelope): bool
    {
        $receipt = $envelope->receipt ?? throw new UnknownDeliveryException($envelope->id, null);
        if (!array_key_exists($receipt, $this->inFlight)) {
            return false;
        }

        unset($this->inFlight[$receipt]);

        return true;
    }

    /**
     * The double refuses the names a real driver refuses (the contracts' portable queue name), so a test
     * cannot pass with a name production rejects.
     *
     * @throws InvalidQueueNameException When the queue name is not a portable one.
     */
    private static function assertQueueName(string $queue): void
    {
        if (preg_match(self::QUEUE_NAME_PATTERN, $queue) !== 1) {
            throw new InvalidQueueNameException(sprintf(
                'A queue name keeps to letters, digits, ".", "_" and "-" (at most 200), "%s" given.',
                preg_replace('/[^\x20-\x7E]/', '?', substr($queue, 0, 64)) ?? '?',
            ));
        }
    }
}
