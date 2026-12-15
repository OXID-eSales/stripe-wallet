<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Tests\Unit\Stripe\Command;

use OxidEsales\Payments\Stripe\Command\MigrateLegacyCustomersCommand;
use OxidEsales\Payments\Stripe\Service\LegacyCustomer\LegacyCustomerCandidate;
use OxidEsales\Payments\Stripe\Service\LegacyCustomer\LegacyCustomerMigrationBlockedException;
use OxidEsales\Payments\Stripe\Service\LegacyCustomer\LegacyCustomerMigrationOptions;
use OxidEsales\Payments\Stripe\Service\LegacyCustomer\LegacyCustomerMigrationReport;
use OxidEsales\Payments\Stripe\Service\LegacyCustomer\LegacyCustomerMigrationServiceInterface;
use OxidEsales\Payments\Stripe\Service\LegacyCustomer\LegacyCustomerOutcome;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

#[CoversClass(MigrateLegacyCustomersCommand::class)]
final class MigrateLegacyCustomersCommandTest extends TestCase
{
    private LegacyCustomerMigrationServiceInterface&MockObject $service;
    private CommandTester $tester;
    private ?LegacyCustomerMigrationOptions $passedOptions = null;

    /** @var list<LegacyCustomerOutcome> */
    private array $outcomes = [];

    private ?string $stopKind = null;

    protected function setUp(): void
    {
        $this->service = $this->createMock(LegacyCustomerMigrationServiceInterface::class);
        $this->service->method('scope')->willReturn('acct_1:live');
        $this->service->method('pending')->willReturn(['pre-scoping' => 1, 'legacy-module' => null]);
        $this->service->method('migrate')->willReturnCallback(
            function (LegacyCustomerMigrationOptions $options, callable $onOutcome): LegacyCustomerMigrationReport {
                $this->passedOptions = $options;
                $report = new LegacyCustomerMigrationReport('acct_1:live', $options->apply);
                foreach ($this->outcomes as $outcome) {
                    $report->record($outcome);
                    $onOutcome($outcome);
                }
                if ($this->stopKind !== null) {
                    $report->stop($this->stopKind, 'why');
                }

                return $report;
            }
        );
        $this->tester = new CommandTester(new MigrateLegacyCustomersCommand($this->service));
    }

    public function testExecute_Default_IsADryRunOverAllSources(): void
    {
        $this->outcomes = [$this->outcome(LegacyCustomerOutcome::MIGRATED)];

        $exit = $this->tester->execute([]);

        $this->assertSame(Command::SUCCESS, $exit);
        $this->assertNotNull($this->passedOptions);
        $this->assertFalse($this->passedOptions->apply);
        $this->assertSame(LegacyCustomerCandidate::ORIGINS, $this->passedOptions->orderedOrigins());
        $display = $this->tester->getDisplay();
        $this->assertStringContainsString('DRY RUN', $display);
        $this->assertStringContainsString('would migrate', $display);
        $this->assertStringContainsString('source not present', $display);
    }

    public function testExecute_PassesTheTuningOptions(): void
    {
        $this->tester->execute([
            '--apply' => true,
            '--source' => 'legacy-module',
            '--batch-size' => '1000',
            '--limit' => '5',
            '--rate' => '12.5',
            '--max-retries' => '3',
            '--max-consecutive-failures' => '0',
            '--after' => 'u9',
        ]);

        $this->assertEquals(
            new LegacyCustomerMigrationOptions(true, ['legacy-module'], 1000, 5, 12.5, 3, 0, 'u9'),
            $this->passedOptions
        );
    }

    public function testExecute_InvalidOption_IsRejectedBeforeAnythingRuns(): void
    {
        $this->service->expects($this->never())->method('migrate');

        $this->assertSame(Command::INVALID, $this->tester->execute(['--batch-size' => 'lots']));
        $this->assertSame(Command::INVALID, $this->tester->execute(['--source' => 'everything']));
    }

    public function testExecute_Blocked_ExitsWithTwo(): void
    {
        $service = $this->createMock(LegacyCustomerMigrationServiceInterface::class);
        $service->method('scope')->willThrowException(new LegacyCustomerMigrationBlockedException('locked'));
        $tester = new CommandTester(new MigrateLegacyCustomersCommand($service));

        $this->assertSame(MigrateLegacyCustomersCommand::EXIT_BLOCKED, $tester->execute(['--apply' => true]));
        $this->assertStringContainsString('locked', $tester->getDisplay());
    }

    public function testExecute_FailuresOrAbort_ExitWithOneAndPrintTheResumeCursor(): void
    {
        $this->outcomes = [$this->outcome(LegacyCustomerOutcome::FAILED)];
        $this->stopKind = LegacyCustomerMigrationReport::STOP_ABORTED;

        $exit = $this->tester->execute(['--apply' => true]);

        $this->assertSame(Command::FAILURE, $exit);
        $this->assertStringContainsString('--source=legacy-module --after=u1', $this->tester->getDisplay());
    }

    public function testExecute_Interrupted_ExitsWith130(): void
    {
        $this->stopKind = LegacyCustomerMigrationReport::STOP_INTERRUPTED;

        $this->assertSame(MigrateLegacyCustomersCommand::EXIT_INTERRUPTED, $this->tester->execute(['--apply' => true]));
    }

    public function testExecute_ReportFile_GetsOneJsonLinePerCandidate(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'strp188');
        $this->outcomes = [$this->outcome(LegacyCustomerOutcome::MIGRATED), $this->outcome(LegacyCustomerOutcome::NOT_IN_SCOPE)];

        $this->tester->execute(['--apply' => true, '--report-file' => $file]);

        $lines = file((string) $file, FILE_IGNORE_NEW_LINES);
        unlink((string) $file);
        $this->assertIsArray($lines);
        $this->assertCount(2, $lines);
        $this->assertSame(
            ['origin' => 'legacy-module', 'userId' => 'u1', 'customerId' => 'cus_A', 'status' => 'not_in_scope', 'detail' => '', 'stripeCalls' => 1],
            json_decode($lines[1], true)
        );
    }

    private function outcome(string $status): LegacyCustomerOutcome
    {
        return new LegacyCustomerOutcome(
            new LegacyCustomerCandidate(LegacyCustomerCandidate::ORIGIN_LEGACY_MODULE, 'u1', 'cus_A'),
            $status,
            '',
            1
        );
    }
}
