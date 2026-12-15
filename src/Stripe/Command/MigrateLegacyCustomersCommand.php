<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Command;

use InvalidArgumentException;
use RuntimeException;
use SplFileObject;
use OxidEsales\Payments\Stripe\Service\LegacyCustomer\LegacyCustomerCandidate;
use OxidEsales\Payments\Stripe\Service\LegacyCustomer\LegacyCustomerMigrationBlockedException;
use OxidEsales\Payments\Stripe\Service\LegacyCustomer\LegacyCustomerMigrationOptions;
use OxidEsales\Payments\Stripe\Service\LegacyCustomer\LegacyCustomerMigrationReport;
use OxidEsales\Payments\Stripe\Service\LegacyCustomer\LegacyCustomerMigrationServiceInterface;
use OxidEsales\Payments\Stripe\Service\LegacyCustomer\LegacyCustomerOutcome;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * STRP-188 phase 2: moves legacy Stripe customer ids into the scoped customer mapping of payment-base.
 *
 * Usage:
 *   bin/oe-console stripe:migrate-legacy-customers                 # dry run
 *   bin/oe-console stripe:migrate-legacy-customers --apply --report-file=var/log/stripe-customers.jsonl
 */
class MigrateLegacyCustomersCommand extends Command
{
    public const EXIT_BLOCKED = 2;
    public const EXIT_INTERRUPTED = 130;

    protected static $defaultName = 'stripe:migrate-legacy-customers';
    protected static $defaultDescription = 'Move legacy Stripe customer ids into the scoped customer mapping';

    private bool $stopRequested = false;

    public function __construct(
        private readonly LegacyCustomerMigrationServiceInterface $migrationService
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setDescription((string) self::$defaultDescription)
            ->setHelp($this->helpText())
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Write the mapping (default is a dry run)')
            ->addOption('source', null, InputOption::VALUE_REQUIRED, 'all | pre-scoping | legacy-module', 'all')
            ->addOption('batch-size', null, InputOption::VALUE_REQUIRED, 'Candidates read per query', '500')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Stop after this many candidates (0 = all)', '0')
            ->addOption('rate', null, InputOption::VALUE_REQUIRED, 'Stripe calls per second (0 = unpaced)', '20')
            ->addOption('max-retries', null, InputOption::VALUE_REQUIRED, 'Retries of a transient Stripe error', '5')
            ->addOption(
                'max-consecutive-failures',
                null,
                InputOption::VALUE_REQUIRED,
                'Abort after this many failures in a row (0 = never)',
                '50'
            )
            ->addOption('after', null, InputOption::VALUE_REQUIRED, 'Resume after this user id', '')
            ->addOption('report-file', null, InputOption::VALUE_REQUIRED, 'Append one JSON line per candidate here');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        try {
            $options = $this->options($input);
            $report = $this->runMigration($io, $options, $this->reportFile($input));
        } catch (InvalidArgumentException $error) {
            $io->error($error->getMessage());

            return Command::INVALID;
        } catch (LegacyCustomerMigrationBlockedException $error) {
            $io->error($error->getMessage());

            return self::EXIT_BLOCKED;
        }
        $this->printSummary($io, $report);

        return $this->exitCode($report);
    }

    private function runMigration(
        SymfonyStyle $io,
        LegacyCustomerMigrationOptions $options,
        ?SplFileObject $reportFile
    ): LegacyCustomerMigrationReport {
        $progress = null;
        try {
            $io->title('Legacy Stripe customer migration');
            $io->text('Scope: ' . $this->migrationService->scope());
            if (!$options->apply) {
                $io->note('DRY RUN - Stripe is asked, nothing is written. Use --apply to write the mapping.');
            }
            $this->listenForInterrupt($io);
            $progress = $this->startProgress($io, $options);

            return $this->migrationService->migrate(
                $options,
                static function (LegacyCustomerOutcome $outcome) use ($progress, $reportFile): void {
                    $progress->advance();
                    $reportFile?->fwrite(json_encode($outcome->toArray(), JSON_THROW_ON_ERROR) . "\n");
                },
                fn (): bool => $this->stopRequested
            );
        } finally {
            if ($progress !== null) {
                $progress->finish();
                $io->newLine(2);
            }
            $reportFile?->fflush();
        }
    }

    private function startProgress(SymfonyStyle $io, LegacyCustomerMigrationOptions $options): ProgressBar
    {
        $total = 0;
        foreach ($this->migrationService->pending($options) as $origin => $count) {
            $io->text(sprintf('Open candidates (%s): %s', $origin, $count === null ? 'source not present' : $count));
            $total += $count ?? 0;
        }
        if ($options->limit > 0) {
            $total = min($total, $options->limit);
        }
        $progress = $io->createProgressBar($total);
        $progress->setFormat(' %current%/%max% [%bar%] %percent:3s%% %elapsed:6s%/%estimated:-6s% %memory:6s%');

        return $progress;
    }

    /**
     * Ctrl+C / SIGTERM finish the current candidate, then stop with a resumable report. Without ext-pcntl the signal
     * kills the process - still safe: every write commits on its own and the lock dies with the connection.
     */
    private function listenForInterrupt(SymfonyStyle $io): void
    {
        if (!function_exists('pcntl_signal') || !function_exists('pcntl_async_signals')) {
            $io->text('Interrupt: ext-pcntl missing - Ctrl+C ends the run at once (safe; re-run to continue).');

            return;
        }
        $io->text('Interrupt: Ctrl+C finishes the current candidate and prints a resume cursor.');
        pcntl_async_signals(true);
        $stop = function (): void {
            $this->stopRequested = true;
        };
        pcntl_signal(SIGINT, $stop);
        pcntl_signal(SIGTERM, $stop);
    }

    private function options(InputInterface $input): LegacyCustomerMigrationOptions
    {
        $source = $this->text($input, 'source');

        return new LegacyCustomerMigrationOptions(
            (bool) $input->getOption('apply'),
            $source === 'all' ? LegacyCustomerCandidate::ORIGINS : [$source],
            $this->integer($input, 'batch-size'),
            $this->integer($input, 'limit'),
            (float) $this->number($input, 'rate'),
            $this->integer($input, 'max-retries'),
            $this->integer($input, 'max-consecutive-failures'),
            $this->text($input, 'after')
        );
    }

    /**
     * Appended to, so the report of a resumed run continues the one of the interrupted run.
     */
    private function reportFile(InputInterface $input): ?SplFileObject
    {
        $path = $this->text($input, 'report-file');
        if ($path === '') {
            return null;
        }
        try {
            return new SplFileObject($path, 'ab');
        } catch (RuntimeException $error) {
            throw new InvalidArgumentException('Cannot write the report file ' . $path . ': ' . $error->getMessage());
        }
    }

    private function printSummary(SymfonyStyle $io, LegacyCustomerMigrationReport $report): void
    {
        $rows = [];
        foreach (LegacyCustomerOutcome::STATUSES as $status) {
            $label = $status === LegacyCustomerOutcome::MIGRATED && !$report->apply ? 'would migrate' : $status;
            $rows[] = [$label, $report->countOf($status)];
        }
        $rows[] = ['stripe calls', $report->stripeCalls()];
        $io->table(['Outcome', 'Candidates'], $rows);

        foreach ($report->unavailable() as $origin => $reason) {
            $io->text(sprintf('Source %s skipped: %s', $origin, $reason));
        }
        foreach ($report->listedFailures() as $failure) {
            $candidate = $failure->candidate;
            $io->text(sprintf('FAILED user %s (%s): %s', $candidate->userId, $candidate->customerId, $failure->detail));
        }
        $this->printStop($io, $report);
    }

    private function printStop(SymfonyStyle $io, LegacyCustomerMigrationReport $report): void
    {
        if (!$report->isStopped()) {
            $io->success('Done. Re-running is safe: users already mapped are no candidates any more.');

            return;
        }
        $io->warning('Stopped (' . $report->stopKind() . '): ' . $report->stopReason());
        foreach ($report->cursors() as $origin => $userId) {
            $io->text(sprintf('Resume %s with --source=%s --after=%s', $origin, $origin, $userId));
        }
    }

    private function exitCode(LegacyCustomerMigrationReport $report): int
    {
        if ($report->stopKind() === LegacyCustomerMigrationReport::STOP_INTERRUPTED) {
            return self::EXIT_INTERRUPTED;
        }
        $aborted = $report->stopKind() === LegacyCustomerMigrationReport::STOP_ABORTED;

        return $aborted || $report->countOf(LegacyCustomerOutcome::FAILED) > 0 ? Command::FAILURE : Command::SUCCESS;
    }

    private function text(InputInterface $input, string $name): string
    {
        $value = $input->getOption($name);

        return is_string($value) ? trim($value) : '';
    }

    private function number(InputInterface $input, string $name): string
    {
        $value = $this->text($input, $name);
        if (!is_numeric($value)) {
            throw new InvalidArgumentException(sprintf('--%s must be a number, got "%s"', $name, $value));
        }

        return $value;
    }

    private function integer(InputInterface $input, string $name): int
    {
        $value = $this->number($input, $name);
        if ((string) (int) $value !== $value) {
            throw new InvalidArgumentException(sprintf('--%s must be a whole number, got "%s"', $name, $value));
        }

        return (int) $value;
    }

    private function helpText(): string
    {
        return <<<'HELP'
Moves Stripe customer ids that live outside the scoped customer mapping into it, for the
scope of the shop the console is bound to (<account>:<live|test>):

  pre-scoping    rows of oe_payments_customer written before scoping (the checkout also
                 adopts these lazily, one user at a time)
  legacy-module  oxuser.STRIPECUSTOMERID of the legacy oxid-esales/stripe-module

A legacy id names no mode and no account, so every candidate is checked with one Stripe
retrieve with the shop's key: known -> mapped to this scope; unknown (resource_missing) ->
left for the other mode or account; deleted at Stripe -> skipped. Nothing is overwritten:
a user who already has a customer for this scope is never a candidate, and a customer a
checkout stores while the command runs wins. A customer id another user already has in
this scope is never given to a second user (claimed_by_other_user): it would show that
user's saved cards. Source columns and rows stay untouched.

Large data: candidates are read in keyset-paginated batches, Stripe calls are paced
(--rate, keep it well below your account's limit - the live checkout shares it) and
transient errors (429, 5xx, connection) are retried with exponential backoff. The run
aborts on an invalid API key and after --max-consecutive-failures failures in a row.
One run per scope at a time (database lock). Ctrl+C stops after the current candidate
and prints a --after cursor; re-running without it is always safe.

Run it once per mode (switch test/live) and per subshop with its own Stripe account.

Exit codes: 0 done, 1 failures or aborted, 2 could not start, 130 interrupted.

<info>Examples:</info>
  <comment>bin/oe-console stripe:migrate-legacy-customers --limit=200</comment>
  <comment>bin/oe-console stripe:migrate-legacy-customers --apply --report-file=/tmp/customers.jsonl</comment>
  <comment>bin/oe-console stripe:migrate-legacy-customers --apply --shop-id=2</comment>
HELP;
    }
}
