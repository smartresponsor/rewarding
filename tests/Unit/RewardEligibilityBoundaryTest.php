<?php

declare(strict_types=1);

namespace App\Rewarding\Tests\Unit;

use App\Rewarding\Entity\RewardTransactionEntity;
use App\Rewarding\Exception\RewardInsufficientBalanceException;
use App\Rewarding\RepositoryInterface\RewardTransactionRepositoryInterface;
use App\Rewarding\Service\RewardLedgerService;
use PHPUnit\Framework\TestCase;

final class RewardEligibilityBoundaryTest extends TestCase
{
    public function testNegativeAmountsAreRejectedWithoutAppending(): void
    {
        $repository = new RejectingRewardTransactionRepository();
        $service = new RewardLedgerService($repository);
        $at = new \DateTimeImmutable('2026-09-20T12:00:00+00:00');

        $rejected = [
            ['Earn points must be positive.', static fn () => $service->earn('tx-earn', 'account-1', -5, 'earn-negative', $at, 0)],
            ['Redeem points must be positive.', static fn () => $service->redeem('tx-redeem', 'account-1', -5, 'redeem-negative', $at, 0)],
            ['Expired points must be positive.', static fn () => $service->expire('tx-expire', 'account-1', -5, 'expire-negative', $at, 0)],
        ];

        foreach ($rejected as [$message, $mutation]) {
            try {
                $mutation();
                self::fail($message);
            } catch (\InvalidArgumentException $exception) {
                self::assertSame($message, $exception->getMessage());
            }
        }

        try {
            $service->adjust('tx-adjust', 'account-1', -1, 'adjust-negative', $at, 0);
            self::fail('Expected an unfunded negative adjustment to be rejected.');
        } catch (RewardInsufficientBalanceException $exception) {
            self::assertSame('Reward adjustment exceeds the available points balance.', $exception->getMessage());
        }

        self::assertSame(0, $repository->appends);
        self::assertSame(0, $service->balance('account-1'));
    }
}

final class RejectingRewardTransactionRepository implements RewardTransactionRepositoryInterface
{
    public int $appends = 0;

    public function findForAccount(string $accountId): array
    {
        return [];
    }

    public function findById(string $transactionId): ?RewardTransactionEntity
    {
        return null;
    }

    public function findByIdempotencyKey(string $accountId, string $idempotencyKey): ?RewardTransactionEntity
    {
        return null;
    }

    public function findReversalOf(string $transactionId): ?RewardTransactionEntity
    {
        return null;
    }

    public function append(RewardTransactionEntity $transaction, int $expectedVersion): RewardTransactionEntity
    {
        ++$this->appends;

        throw new \RuntimeException('Reward eligibility rejection must not append a ledger entry.');
    }
}
