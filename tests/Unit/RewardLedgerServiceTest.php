<?php

declare(strict_types=1);

namespace App\Rewarding\Tests\Unit;

use App\Rewarding\Entity\RewardTransactionEntity;
use App\Rewarding\Exception\RewardAlreadyReversedException;
use App\Rewarding\Exception\RewardConcurrencyException;
use App\Rewarding\Exception\RewardIdempotencyConflictException;
use App\Rewarding\Exception\RewardInsufficientBalanceException;
use App\Rewarding\RepositoryInterface\RewardTransactionRepositoryInterface;
use App\Rewarding\Service\RewardLedgerService;
use PHPUnit\Framework\TestCase;

final class RewardLedgerServiceTest extends TestCase
{
    public function testEarnRedeemAndReplayProduceAuditableBalance(): void
    {
        $repository = new RewardInMemoryTransactionRepository();
        $service = new RewardLedgerService($repository);
        $at = new \DateTimeImmutable('2026-09-20T12:00:00+00:00');
        $earned = $service->earn('tx-1', 'account-1', 100, 'earn-order-1', $at, 0, 'order-1');
        $replayed = $service->earn('tx-ignored', 'account-1', 100, 'earn-order-1', $at, 1, 'order-1');
        $service->redeem('tx-2', 'account-1', 40, 'redeem-order-2', $at, 1, 'order-2');

        self::assertSame($earned, $replayed);
        self::assertSame(60, $service->balance('account-1'));
        self::assertCount(2, $repository->findForAccount('account-1'));
    }

    public function testRedeemReplayReturnsOriginalEntryAfterBalanceIsConsumed(): void
    {
        $repository = new RewardInMemoryTransactionRepository();
        $service = new RewardLedgerService($repository);
        $at = new \DateTimeImmutable('2026-09-20T12:00:00+00:00');
        $service->earn('tx-1', 'account-1', 40, 'earn-1', $at, 0);
        $redeemed = $service->redeem('tx-2', 'account-1', 40, 'redeem-1', $at, 1, 'order-1');
        $replayed = $service->redeem('tx-ignored', 'account-1', 40, 'redeem-1', $at, 2, 'order-1');

        self::assertSame($redeemed, $replayed);
        self::assertSame(0, $service->balance('account-1'));
        self::assertCount(2, $repository->findForAccount('account-1'));
    }

    public function testExpireAndNegativeAdjustmentReplayReturnStoredEntries(): void
    {
        $repository = new RewardInMemoryTransactionRepository();
        $service = new RewardLedgerService($repository);
        $at = new \DateTimeImmutable('2026-09-20T12:00:00+00:00');

        $service->earn('tx-earn-expire', 'expire-account', 25, 'earn-expire', $at, 0);
        $expired = $service->expire('tx-expire', 'expire-account', 25, 'expire-1', $at, 1, 'cycle-1');
        $expiredReplay = $service->expire('tx-expire-ignored', 'expire-account', 25, 'expire-1', $at, 0, 'cycle-1');

        $service->earn('tx-earn-adjust', 'adjust-account', 25, 'earn-adjust', $at, 0);
        $adjusted = $service->adjust('tx-adjust', 'adjust-account', -25, 'adjust-1', $at, 1, 'manual-debit');
        $adjustedReplay = $service->adjust('tx-adjust-ignored', 'adjust-account', -25, 'adjust-1', $at, 0, 'manual-debit');

        self::assertSame($expired, $expiredReplay);
        self::assertSame($adjusted, $adjustedReplay);
        self::assertSame(0, $service->balance('expire-account'));
        self::assertSame(0, $service->balance('adjust-account'));
        self::assertCount(2, $repository->findForAccount('expire-account'));
        self::assertCount(2, $repository->findForAccount('adjust-account'));
    }

    public function testIdempotencyConflictSurvivesZeroBalance(): void
    {
        $repository = new RewardInMemoryTransactionRepository();
        $service = new RewardLedgerService($repository);
        $at = new \DateTimeImmutable('2026-09-20T12:00:00+00:00');
        $service->earn('tx-1', 'account-1', 40, 'earn-1', $at, 0);
        $service->redeem('tx-2', 'account-1', 40, 'redeem-1', $at, 1, 'order-1');

        try {
            $service->redeem('tx-3', 'account-1', 41, 'redeem-1', $at, 2, 'order-1');
            self::fail('Expected an idempotency conflict.');
        } catch (RewardIdempotencyConflictException) {
            self::assertSame(0, $service->balance('account-1'));
            self::assertCount(2, $repository->findForAccount('account-1'));
        }
    }

    public function testNewExpireStillRequiresAvailableBalance(): void
    {
        $repository = new RewardInMemoryTransactionRepository();
        $service = new RewardLedgerService($repository);
        $at = new \DateTimeImmutable('2026-09-20T12:00:00+00:00');
        $service->earn('tx-1', 'account-1', 10, 'earn-1', $at, 0);

        try {
            $service->expire('tx-2', 'account-1', 11, 'expire-new', $at, 1);
            self::fail('Expected insufficient balance.');
        } catch (RewardInsufficientBalanceException) {
            self::assertSame(10, $service->balance('account-1'));
            self::assertCount(1, $repository->findForAccount('account-1'));
        }
    }

    public function testIdempotencyKeysStayInsideTheirAccount(): void
    {
        $repository = new RewardInMemoryTransactionRepository();
        $service = new RewardLedgerService($repository);
        $at = new \DateTimeImmutable('2026-09-20T12:00:00+00:00');
        $first = $service->earn('tx-1', 'account-1', 40, 'shared-key', $at, 0, 'order-1');
        $second = $service->earn('tx-2', 'account-2', 15, 'shared-key', $at, 0, 'order-2');
        $replay = $service->earn('tx-ignored', 'account-1', 40, 'shared-key', $at, 1, 'order-1');

        self::assertSame($first, $replay);
        self::assertNotSame($second, $replay);
        self::assertSame(40, $service->balance('account-1'));
        self::assertSame(15, $service->balance('account-2'));
        self::assertCount(1, $repository->findForAccount('account-1'));
        self::assertCount(1, $repository->findForAccount('account-2'));
    }

    public function testIdempotencyKeyCannotBeReusedForDifferentMutation(): void
    {
        $repository = new RewardInMemoryTransactionRepository();
        $service = new RewardLedgerService($repository);
        $at = new \DateTimeImmutable('2026-09-20T12:00:00+00:00');
        $service->earn('tx-1', 'account-1', 100, 'same-key', $at, 0);
        $this->expectException(RewardIdempotencyConflictException::class);
        $service->earn('tx-2', 'account-1', 101, 'same-key', $at, 1);
    }

    public function testInsufficientBalanceRejectsRedemptionWithoutLedgerMutation(): void
    {
        $repository = new RewardInMemoryTransactionRepository();
        $service = new RewardLedgerService($repository);
        try {
            $service->redeem('tx-1', 'account-1', 1, 'redeem-1', new \DateTimeImmutable(), 0);
            self::fail('Expected insufficient balance exception.');
        } catch (RewardInsufficientBalanceException) {
            self::assertSame([], $repository->findForAccount('account-1'));
        }
    }

    public function testStaleVersionRejectsConcurrentRedemption(): void
    {
        $repository = new RewardInMemoryTransactionRepository();
        $service = new RewardLedgerService($repository);
        $at = new \DateTimeImmutable('2026-09-20T12:00:00+00:00');
        $service->earn('tx-1', 'account-1', 100, 'earn-1', $at, 0);
        $service->redeem('tx-2', 'account-1', 60, 'redeem-1', $at, 1);

        try {
            $service->redeem('tx-3', 'account-1', 30, 'redeem-2', $at, 1);
            self::fail('Expected a stale ledger version to be rejected.');
        } catch (RewardConcurrencyException) {
            self::assertSame(40, $service->balance('account-1'));
            self::assertCount(2, $repository->findForAccount('account-1'));
        }
    }

    public function testExpireAndAdjustPreserveNonNegativeLedgerSemantics(): void
    {
        $repository = new RewardInMemoryTransactionRepository();
        $service = new RewardLedgerService($repository);
        $at = new \DateTimeImmutable('2026-09-20T12:00:00+00:00');

        $service->earn('tx-1', 'account-1', 100, 'earn-1', $at, 0);
        $expired = $service->expire('tx-2', 'account-1', 20, 'expire-1', $at, 1, 'expiry-cycle-1');
        $creditAdjustment = $service->adjust('tx-3', 'account-1', 10, 'adjust-1', $at, 2, 'manual-credit');
        $debitAdjustment = $service->adjust('tx-4', 'account-1', -15, 'adjust-2', $at, 3, 'manual-debit');

        self::assertSame(-20, $expired->points);
        self::assertSame(10, $creditAdjustment->points);
        self::assertSame(-15, $debitAdjustment->points);
        self::assertSame(75, $service->balance('account-1'));
    }

    public function testInvalidMutationAmountsAreRejected(): void
    {
        $service = new RewardLedgerService(new RewardInMemoryTransactionRepository());
        $at = new \DateTimeImmutable('2026-09-20T12:00:00+00:00');

        foreach ([
            static fn () => $service->earn('tx-1', 'account-1', 0, 'earn-1', $at, 0),
            static fn () => $service->redeem('tx-2', 'account-1', 0, 'redeem-1', $at, 0),
            static fn () => $service->expire('tx-3', 'account-1', 0, 'expire-1', $at, 0),
            static fn () => $service->adjust('tx-4', 'account-1', 0, 'adjust-1', $at, 0),
        ] as $mutation) {
            try {
                $mutation();
                self::fail('Expected invalid reward mutation amount.');
            } catch (\InvalidArgumentException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
    }

    public function testNegativeAdjustmentCannotExceedAvailableBalance(): void
    {
        $service = new RewardLedgerService(new RewardInMemoryTransactionRepository());
        $at = new \DateTimeImmutable('2026-09-20T12:00:00+00:00');
        $service->earn('tx-1', 'account-1', 10, 'earn-1', $at, 0);

        $this->expectException(RewardInsufficientBalanceException::class);
        $service->adjust('tx-2', 'account-1', -11, 'adjust-1', $at, 1);
    }

    public function testReverseRequiresExistingTransaction(): void
    {
        $service = new RewardLedgerService(new RewardInMemoryTransactionRepository());

        $this->expectException(\InvalidArgumentException::class);
        $service->reverse('tx-1', 'missing', 'reverse-1', new \DateTimeImmutable(), 0);
    }

    public function testReverseCreditRequiresAvailablePoints(): void
    {
        $repository = new RewardInMemoryTransactionRepository();
        $service = new RewardLedgerService($repository);
        $at = new \DateTimeImmutable('2026-09-20T12:00:00+00:00');
        $service->earn('tx-1', 'account-1', 100, 'earn-1', $at, 0);
        $service->redeem('tx-2', 'account-1', 80, 'redeem-1', $at, 1);

        $this->expectException(RewardInsufficientBalanceException::class);
        $service->reverse('tx-3', 'tx-1', 'reverse-1', $at, 2);
    }

    public function testReverseIsAppendOnlyAndHistoricallyExplainable(): void
    {
        $repository = new RewardInMemoryTransactionRepository();
        $service = new RewardLedgerService($repository);
        $at = new \DateTimeImmutable('2026-09-20T12:00:00+00:00');
        $service->earn('tx-1', 'account-1', 80, 'earn-1', $at, 0, 'order-1');
        $reversal = $service->reverse('tx-2', 'tx-1', 'reverse-1', $at, 1);

        self::assertSame(-80, $reversal->points);
        self::assertSame('tx-1', $reversal->reversesTransactionId);
        self::assertSame(0, $service->balance('account-1'));
    }

    public function testReverseReplayReturnsExistingEntryWithoutCreatingSecondReversal(): void
    {
        $repository = new RewardInMemoryTransactionRepository();
        $service = new RewardLedgerService($repository);
        $at = new \DateTimeImmutable('2026-09-20T12:00:00+00:00');
        $service->earn('tx-1', 'account-1', 80, 'earn-1', $at, 0, 'order-1');
        $reversal = $service->reverse('tx-2', 'tx-1', 'reverse-1', $at, 1);
        $replayed = $service->reverse('tx-ignored', 'tx-1', 'reverse-1', $at, 2);

        self::assertSame($reversal, $replayed);
        self::assertCount(2, $repository->findForAccount('account-1'));
    }

    public function testSourceTransactionCannotBeReversedTwiceWithDifferentIdempotencyKeys(): void
    {
        $repository = new RewardInMemoryTransactionRepository();
        $service = new RewardLedgerService($repository);
        $at = new \DateTimeImmutable('2026-09-20T12:00:00+00:00');
        $service->earn('tx-1', 'account-1', 80, 'earn-1', $at, 0, 'order-1');
        $service->reverse('tx-2', 'tx-1', 'reverse-1', $at, 1);

        $this->expectException(RewardAlreadyReversedException::class);
        $service->reverse('tx-3', 'tx-1', 'reverse-2', $at, 2);
    }

    public function testReverseIdempotencyKeyCannotBeReusedForDifferentSource(): void
    {
        $repository = new RewardInMemoryTransactionRepository();
        $service = new RewardLedgerService($repository);
        $at = new \DateTimeImmutable('2026-09-20T12:00:00+00:00');
        $service->earn('tx-1', 'account-1', 80, 'earn-1', $at, 0, 'order-1');
        $service->earn('tx-2', 'account-1', 20, 'earn-2', $at, 1, 'order-2');
        $service->reverse('tx-3', 'tx-1', 'reverse-shared', $at, 2);

        $this->expectException(RewardIdempotencyConflictException::class);
        $service->reverse('tx-4', 'tx-2', 'reverse-shared', $at, 3);
    }

    public function testPipeDelimitedReversalIdentityDoesNotReplayADifferentSource(): void
    {
        $repository = new RewardInMemoryTransactionRepository();
        $service = new RewardLedgerService($repository);
        $at = new \DateTimeImmutable('2026-09-20T12:00:00+00:00');
        $later = new \DateTimeImmutable('2026-09-21T12:00:00+00:00');
        $service->earn('a|b', 'account-1', 1, 'earn-ab', $at, 0, 'x');
        $service->earn('b', 'account-1', 1, 'earn-b', $at, 1, 'x|a');

        $first = $service->reverse('rev-1', 'a|b', 'same', $at, 2);
        $replayed = $service->reverse('rev-ignored', 'a|b', 'same', $later, 9);

        self::assertSame($first, $replayed);
        self::assertSame('rev-1', $replayed->id);
        self::assertSame('a|b', $replayed->reversesTransactionId);
        self::assertSame($at, $replayed->occurredAt);
        self::assertSame(3, $replayed->ledgerVersion);
        self::assertSame(1, $service->balance('account-1'));
        self::assertCount(3, $repository->findForAccount('account-1'));

        try {
            $service->reverse('rev-2', 'b', 'same', $later, 3);
            self::fail('Expected an idempotency conflict for a different reversal.');
        } catch (RewardIdempotencyConflictException) {
            self::assertSame(1, $service->balance('account-1'));
            self::assertCount(3, $repository->findForAccount('account-1'));
            self::assertSame('rev-1', $repository->findByIdempotencyKey('account-1', 'same')?->id);
        }

        $second = $service->reverse('rev-2', 'b', 'same-other', $later, 3);

        self::assertSame('b', $second->reversesTransactionId);
        self::assertSame(-1, $second->points);
        self::assertSame(4, $second->ledgerVersion);
        self::assertSame(0, $service->balance('account-1'));
        self::assertCount(4, $repository->findForAccount('account-1'));
        self::assertSame('rev-2', $repository->findReversalOf('b')?->id);
    }

    public function testNullAndEmptyReferenceReplayAsTheSameMutation(): void
    {
        $repository = new RewardInMemoryTransactionRepository();
        $service = new RewardLedgerService($repository);
        $at = new \DateTimeImmutable('2026-09-20T12:00:00+00:00');
        $stored = $service->earn('tx-1', 'account-1', 5, 'earn-1', $at, 0, null);
        $replayed = $service->earn('tx-ignored', 'account-1', 5, 'earn-1', $at->modify('+1 hour'), 4, '');

        self::assertSame($stored, $replayed);
        self::assertNull($replayed->reference);
        self::assertSame('tx-1', $replayed->id);
        self::assertSame(5, $service->balance('account-1'));
        self::assertCount(1, $repository->findForAccount('account-1'));
    }
}

final class RewardInMemoryTransactionRepository implements RewardTransactionRepositoryInterface
{
    /** @var list<RewardTransactionEntity> */
    private array $transactions = [];

    public function findForAccount(string $accountId): array
    {
        return array_values(array_filter($this->transactions, static fn (RewardTransactionEntity $transaction): bool => $transaction->accountId === $accountId));
    }

    public function findById(string $transactionId): ?RewardTransactionEntity
    {
        foreach ($this->transactions as $transaction) {
            if ($transaction->id === $transactionId) {
                return $transaction;
            }
        }

        return null;
    }

    public function findByIdempotencyKey(string $accountId, string $idempotencyKey): ?RewardTransactionEntity
    {
        foreach ($this->transactions as $transaction) {
            if ($transaction->accountId === $accountId && $transaction->idempotencyKey === $idempotencyKey) {
                return $transaction;
            }
        }

        return null;
    }

    public function findReversalOf(string $transactionId): ?RewardTransactionEntity
    {
        foreach ($this->transactions as $transaction) {
            if ($transaction->reversesTransactionId === $transactionId) {
                return $transaction;
            }
        }

        return null;
    }

    public function append(RewardTransactionEntity $transaction, int $expectedVersion): RewardTransactionEntity
    {
        if (count($this->findForAccount($transaction->accountId)) !== $expectedVersion) {
            throw new RewardConcurrencyException('Reward ledger version changed before append.');
        }

        $this->transactions[] = $transaction;

        return $transaction;
    }
}
