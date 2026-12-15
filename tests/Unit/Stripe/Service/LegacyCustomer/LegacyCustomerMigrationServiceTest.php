<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Tests\Unit\Stripe\Service\LegacyCustomer;

use OxidEsales\PaymentBase\Adapter\Exception\PaymentAdapterException;
use OxidEsales\Payments\Stripe\Adapter\Dto\StripeCustomerDto;
use OxidEsales\Payments\Stripe\Adapter\Helper\StripeExceptionConverter;
use OxidEsales\Payments\Stripe\Adapter\StripeAdapterInterface;
use OxidEsales\Payments\Stripe\Service\Factory\StripeAdapterFactoryInterface;
use OxidEsales\Payments\Stripe\Service\LegacyCustomer\LegacyCustomerAdopter;
use OxidEsales\Payments\Stripe\Service\LegacyCustomer\LegacyCustomerCandidate;
use OxidEsales\Payments\Stripe\Service\LegacyCustomer\LegacyCustomerMigrationBlockedException;
use OxidEsales\Payments\Stripe\Service\LegacyCustomer\LegacyCustomerMigrationLock;
use OxidEsales\Payments\Stripe\Service\LegacyCustomer\LegacyCustomerMigrationOptions;
use OxidEsales\Payments\Stripe\Service\LegacyCustomer\LegacyCustomerMigrationReport;
use OxidEsales\Payments\Stripe\Service\LegacyCustomer\LegacyCustomerMigrationRun;
use OxidEsales\Payments\Stripe\Service\LegacyCustomer\LegacyCustomerMigrationService;
use OxidEsales\Payments\Stripe\Service\LegacyCustomer\LegacyCustomerOutcome;
use OxidEsales\Payments\Stripe\Service\LegacyCustomer\LegacyCustomerSource;
use OxidEsales\Payments\Stripe\Service\StripeCustomerScopeInterface;
use OxidEsales\Payments\Stripe\Service\StripeCustomerScopeUnknownException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Stripe\Exception\AuthenticationException;

/**
 * STRP-188 phase 2: every legacy customer id is checked with Stripe in the shop's scope and mapped there, in batches,
 * without overwriting anything, stopping cleanly on limits, interrupts and outages.
 */
#[CoversClass(LegacyCustomerMigrationService::class)]
#[CoversClass(LegacyCustomerMigrationRun::class)]
#[CoversClass(LegacyCustomerMigrationReport::class)]
#[CoversClass(LegacyCustomerMigrationOptions::class)]
final class LegacyCustomerMigrationServiceTest extends TestCase
{
    private const SCOPE = 'acct_1:live';

    /** @var array<string, list<LegacyCustomerCandidate>> origin => candidates, ascending by user id */
    private array $candidates = [];

    /** @var array<string, StripeCustomerDto|PaymentAdapterException|list<PaymentAdapterException|StripeCustomerDto>> */
    private array $stripeAnswers = [];

    /** @var list<string> */
    private array $stripeCalls = [];

    /** @var list<array{string, string}> origin, after */
    private array $batchCalls = [];

    private bool $legacyColumnExists = true;

    /** @var array<string, string> customer id => user id that has it in the scope (DB) */
    private array $dbOwners = [];

    private LegacyCustomerAdopter&MockObject $adopter;
    private LegacyCustomerMigrationLock&MockObject $lock;
    private StripeCustomerScopeInterface&MockObject $scope;
    private LegacyCustomerMigrationService $service;

    protected function setUp(): void
    {
        $this->adopter = $this->createMock(LegacyCustomerAdopter::class);
        $this->adopter->method('adopt')->willReturn(LegacyCustomerOutcome::MIGRATED);
        $this->lock = $this->createMock(LegacyCustomerMigrationLock::class);
        $this->lock->method('acquire')->willReturn(true);
        $this->scope = $this->createMock(StripeCustomerScopeInterface::class);
        $this->scope->method('current')->willReturn(self::SCOPE);

        $this->service = new LegacyCustomerMigrationService(
            $this->scope,
            $this->source(),
            $this->adopter,
            $this->lock,
            $this->adapterFactory(),
            new FakeMigrationTimer(),
            new NullLogger()
        );
    }

    public function testMigrate_Apply_MapsEveryCustomerStripeConfirms(): void
    {
        $this->legacyCandidates(['u1' => 'cus_A', 'u2' => 'cus_B']);
        $this->adopter->expects($this->exactly(2))->method('adopt')->with(
            $this->isInstanceOf(LegacyCustomerCandidate::class),
            self::SCOPE
        );

        $report = $this->migrate($this->options(apply: true));

        $this->assertSame(2, $report->countOf(LegacyCustomerOutcome::MIGRATED));
        $this->assertSame(['cus_A', 'cus_B'], $this->stripeCalls);
        $this->assertFalse($report->isStopped());
    }

    public function testMigrate_CustomerUnknownOrDeletedAtStripe_IsSkippedNotWritten(): void
    {
        $this->legacyCandidates(['u1' => 'cus_OTHERMODE', 'u2' => 'cus_GONE']);
        $this->stripeAnswers['cus_OTHERMODE'] = new PaymentAdapterException('stripe', 'resource_missing');
        $this->stripeAnswers['cus_GONE'] = new StripeCustomerDto('cus_GONE', null, [], true);
        $this->adopter->expects($this->never())->method('adopt');

        $report = $this->migrate($this->options(apply: true));

        $this->assertSame(1, $report->countOf(LegacyCustomerOutcome::NOT_IN_SCOPE));
        $this->assertSame(1, $report->countOf(LegacyCustomerOutcome::DELETED));
    }

    /**
     * A customer id is one shop user's: giving it to a second user would show the first user's saved cards.
     */
    public function testMigrate_CustomerIdAnotherUserHasInTheScope_IsNeverShared(): void
    {
        $this->legacyCandidates(['u1' => 'cus_TAKEN', 'u2' => 'cus_OWN']);
        $this->dbOwners = ['cus_TAKEN' => 'u9', 'cus_OWN' => 'u2'];
        $this->adopter->expects($this->once())->method('adopt');

        $report = $this->migrate($this->options(apply: true));

        $this->assertSame(1, $report->countOf(LegacyCustomerOutcome::CLAIMED_BY_OTHER_USER));
        $this->assertSame(['cus_OWN'], $this->stripeCalls, 'no Stripe call for a claimed id');
    }

    public function testMigrate_SameCustomerIdTwiceInABatch_GoesToTheFirstUserOnly(): void
    {
        $this->legacyCandidates(['u1' => 'cus_DUP', 'u2' => 'cus_DUP']);

        $report = $this->migrate($this->options(apply: false));

        $this->assertSame(1, $report->countOf(LegacyCustomerOutcome::MIGRATED));
        $this->assertSame(1, $report->countOf(LegacyCustomerOutcome::CLAIMED_BY_OTHER_USER));
    }

    public function testMigrate_ValueThatIsNoCustomerId_IsSkippedWithoutAStripeCall(): void
    {
        $this->legacyCandidates(['u1' => 'cus_; DROP TABLE']);

        $report = $this->migrate($this->options(apply: true));

        $this->assertSame(1, $report->countOf(LegacyCustomerOutcome::INVALID_ID));
        $this->assertSame([], $this->stripeCalls);
    }

    public function testMigrate_DryRun_AsksStripeWritesNothingAndCountsAUserOnce(): void
    {
        $this->candidates[LegacyCustomerCandidate::ORIGIN_PRE_SCOPING] = [$this->candidate('pre-scoping', 'u1', 'cus_NEW')];
        $this->legacyCandidates(['u1' => 'cus_OLD', 'u2' => 'cus_B']);
        $this->adopter->expects($this->never())->method('adopt');

        $report = $this->migrate($this->options(apply: false));

        $this->assertSame(2, $report->countOf(LegacyCustomerOutcome::MIGRATED), 'u1 from its pre-scoping row, u2');
        $this->assertSame(1, $report->countOf(LegacyCustomerOutcome::ALREADY_MAPPED), 'u1 legacy id not counted again');
        $this->assertSame(['cus_NEW', 'cus_B'], $this->stripeCalls, 'pre-scoping rows first');
    }

    public function testMigrate_ReadsInKeysetBatchesUntilAShortBatch(): void
    {
        $this->legacyCandidates(['u1' => 'cus_A', 'u2' => 'cus_B', 'u3' => 'cus_C']);

        $report = $this->migrate($this->options(apply: true, batchSize: 2, origins: ['legacy-module']));

        $this->assertSame(3, $report->processed());
        $this->assertSame([['legacy-module', ''], ['legacy-module', 'u2']], $this->batchCalls);
        $this->assertSame(['legacy-module' => 'u3'], $report->cursors());
    }

    public function testMigrate_TransientStripeError_IsRetriedAndCounted(): void
    {
        $this->legacyCandidates(['u1' => 'cus_A']);
        $this->stripeAnswers['cus_A'] = [
            new PaymentAdapterException('stripe', 'rate_limit'),
            new StripeCustomerDto('cus_A', null, []),
        ];

        $report = $this->migrate($this->options(apply: true));

        $this->assertSame(1, $report->countOf(LegacyCustomerOutcome::MIGRATED));
        $this->assertSame(2, $report->stripeCalls());
    }

    public function testMigrate_InvalidApiKey_AbortsAtTheFirstCandidate(): void
    {
        $this->legacyCandidates(['u1' => 'cus_A', 'u2' => 'cus_B']);
        $this->stripeAnswers['cus_A'] = StripeExceptionConverter::convert(AuthenticationException::factory('Invalid API Key', 401));

        $report = $this->migrate($this->options(apply: true));

        $this->assertSame(LegacyCustomerMigrationReport::STOP_ABORTED, $report->stopKind());
        $this->assertSame(['cus_A'], $this->stripeCalls, 'no further call with a rejected key');
        $this->assertSame(1, $report->countOf(LegacyCustomerOutcome::FAILED));
    }

    public function testMigrate_FailuresInARow_TripTheCircuitBreaker(): void
    {
        $this->legacyCandidates(['u1' => 'cus_A', 'u2' => 'cus_B', 'u3' => 'cus_C', 'u4' => 'cus_D']);
        foreach (['cus_A', 'cus_B', 'cus_C'] as $id) {
            $this->stripeAnswers[$id] = new PaymentAdapterException('stripe', 'unknown_error');
        }

        $report = $this->migrate($this->options(apply: true, maxConsecutiveFailures: 2));

        $this->assertSame(LegacyCustomerMigrationReport::STOP_ABORTED, $report->stopKind());
        $this->assertSame(2, $report->processed());
        $this->assertSame(['legacy-module' => 'u2'], $report->cursors(), 'resume point');
    }

    public function testMigrate_WriteError_IsAFailureOfThatCandidateOnly(): void
    {
        $this->legacyCandidates(['u1' => 'cus_A', 'u2' => 'cus_B']);
        $adopter = $this->createMock(LegacyCustomerAdopter::class);
        $adopter->method('adopt')->willReturnCallback(
            static fn (LegacyCustomerCandidate $c): string => $c->userId === 'u1'
                ? throw new \RuntimeException('deadlock')
                : LegacyCustomerOutcome::MIGRATED
        );
        $service = new LegacyCustomerMigrationService(
            $this->scope,
            $this->source(),
            $adopter,
            $this->lock,
            $this->adapterFactory(),
            new FakeMigrationTimer(),
            new NullLogger()
        );

        $report = $service->migrate($this->options(apply: true), static fn () => null, static fn (): bool => false);

        $this->assertSame(1, $report->countOf(LegacyCustomerOutcome::FAILED));
        $this->assertSame(1, $report->countOf(LegacyCustomerOutcome::MIGRATED));
        $this->assertSame('write: deadlock', $report->listedFailures()[0]->detail);
    }

    public function testMigrate_Limit_StopsAfterThatManyCandidates(): void
    {
        $this->legacyCandidates(['u1' => 'cus_A', 'u2' => 'cus_B', 'u3' => 'cus_C']);

        $report = $this->migrate($this->options(apply: true, limit: 2));

        $this->assertSame(2, $report->processed());
        $this->assertSame(LegacyCustomerMigrationReport::STOP_LIMIT, $report->stopKind());
    }

    public function testMigrate_Interrupt_StopsBetweenCandidates(): void
    {
        $this->legacyCandidates(['u1' => 'cus_A', 'u2' => 'cus_B']);
        $seen = 0;

        $report = $this->service->migrate(
            $this->options(apply: true),
            static function () use (&$seen): void {
                $seen++;
            },
            static function () use (&$seen): bool {
                return $seen >= 1;
            }
        );

        $this->assertSame(1, $report->processed());
        $this->assertSame(LegacyCustomerMigrationReport::STOP_INTERRUPTED, $report->stopKind());
    }

    public function testMigrate_ShopWithoutTheLegacyColumn_SkipsThatSource(): void
    {
        $this->legacyColumnExists = false;

        $report = $this->migrate($this->options(apply: true));

        $this->assertArrayHasKey('legacy-module', $report->unavailable());
        $this->assertSame(0, $report->processed());
    }

    public function testMigrate_AnotherRunHoldsTheScope_DoesNotStart(): void
    {
        $lock = $this->createMock(LegacyCustomerMigrationLock::class);
        $lock->method('acquire')->willReturn(false);
        $lock->expects($this->never())->method('release');
        $service = new LegacyCustomerMigrationService(
            $this->scope,
            $this->source(),
            $this->adopter,
            $lock,
            $this->adapterFactory(),
            new FakeMigrationTimer(),
            new NullLogger()
        );

        $this->expectException(LegacyCustomerMigrationBlockedException::class);
        $service->migrate($this->options(apply: true), static fn () => null, static fn (): bool => false);
    }

    public function testMigrate_ReleasesTheLockEvenWhenTheRunThrows(): void
    {
        $this->legacyCandidates(['u1' => 'cus_A']);
        $this->lock->expects($this->once())->method('release')->with(self::SCOPE);

        try {
            $this->service->migrate(
                $this->options(apply: true),
                static fn () => throw new \RuntimeException('report disk full'),
                static fn (): bool => false
            );
        } catch (\RuntimeException) {
        }
    }

    public function testMigrate_UnknownAccount_IsBlocked(): void
    {
        $scope = $this->createMock(StripeCustomerScopeInterface::class);
        $scope->method('current')->willThrowException(new StripeCustomerScopeUnknownException('no account'));
        $service = new LegacyCustomerMigrationService(
            $scope,
            $this->source(),
            $this->adopter,
            $this->lock,
            $this->adapterFactory(),
            new FakeMigrationTimer(),
            new NullLogger()
        );

        $this->expectException(LegacyCustomerMigrationBlockedException::class);
        $service->migrate($this->options(apply: true), static fn () => null, static fn (): bool => false);
    }

    public function testPending_CountsPerOriginAndNullForAMissingSource(): void
    {
        $this->legacyColumnExists = false;

        $this->assertSame(['pre-scoping' => 7, 'legacy-module' => null], $this->service->pending($this->options(apply: false)));
    }

    /**
     * @param list<string> $origins
     */
    private function options(
        bool $apply,
        int $batchSize = 100,
        int $limit = 0,
        int $maxConsecutiveFailures = 0,
        array $origins = ['pre-scoping', 'legacy-module']
    ): LegacyCustomerMigrationOptions {
        return new LegacyCustomerMigrationOptions($apply, $origins, $batchSize, $limit, 0.0, 2, $maxConsecutiveFailures, '');
    }

    private function migrate(LegacyCustomerMigrationOptions $options): LegacyCustomerMigrationReport
    {
        return $this->service->migrate($options, static fn () => null, static fn (): bool => false);
    }

    /**
     * @param array<string, string> $customers user id => customer id
     */
    private function legacyCandidates(array $customers): void
    {
        foreach ($customers as $userId => $customerId) {
            $this->candidates['legacy-module'][] = $this->candidate('legacy-module', $userId, $customerId);
        }
    }

    private function candidate(string $origin, string $userId, string $customerId): LegacyCustomerCandidate
    {
        return new LegacyCustomerCandidate($origin, $userId, $customerId);
    }

    private function source(): LegacyCustomerSource
    {
        $source = $this->createMock(LegacyCustomerSource::class);
        $source->method('isAvailable')->willReturnCallback(
            fn (string $origin): bool => $origin !== 'legacy-module' || $this->legacyColumnExists
        );
        $source->method('count')->willReturn(7);
        $source->method('owners')->willReturnCallback(
            fn (string $scope, array $ids): array => array_intersect_key($this->dbOwners, array_flip($ids))
        );
        $source->method('batch')->willReturnCallback(
            function (string $origin, string $scope, string $after, int $size): array {
                $this->batchCalls[] = [$origin, $after];
                $open = array_filter(
                    $this->candidates[$origin] ?? [],
                    static fn (LegacyCustomerCandidate $c): bool => strcmp($c->userId, $after) > 0
                );

                return array_slice(array_values($open), 0, $size);
            }
        );

        return $source;
    }

    private function adapterFactory(): StripeAdapterFactoryInterface
    {
        $adapter = $this->createMock(StripeAdapterInterface::class);
        $adapter->method('retrieveStripeCustomer')->willReturnCallback(function (string $id): StripeCustomerDto {
            $this->stripeCalls[] = $id;
            $answer = $this->stripeAnswers[$id] ?? new StripeCustomerDto($id, null, []);
            if (is_array($answer)) {
                $answer = array_shift($this->stripeAnswers[$id]);
            }
            if ($answer instanceof PaymentAdapterException) {
                throw $answer;
            }

            return $answer;
        });
        $factory = $this->createMock(StripeAdapterFactoryInterface::class);
        $factory->method('getStripeAdapter')->willReturn($adapter);

        return $factory;
    }
}
