<?php declare(strict_types=1);

namespace App\Command;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use Shopware\Core\Defaults;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Deletes the contexts (logins) that have not changed for a number of days, before a longer
 * `context_lifetime` would open them again. Shopware's own task (sales_channel_context.cleanup)
 * does the same, but reports success when the database refuses: here that fails the deploy.
 *
 * Runs once, as one-time task in .shopware-project.yml.
 */
#[AsCommand(
    name: 'app:context:end-idle',
    description: 'Deletes the contexts (logins) that have not changed for the given number of days',
)]
final class EndIdleContextsCommand extends Command
{
    private const ATTEMPTS = 3;

    /** All attempts have to fit into the 300 seconds the Deployment Helper gives a script. */
    private const LOCK_WAIT_SECONDS = 20;

    public function __construct(private readonly Connection $connection)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('days', InputArgument::REQUIRED, 'The lifetime that has applied until now, in days');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $days = filter_var($input->getArgument('days'), \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($days === false) {
            $output->writeln('<error>The days must be a whole number from 1.</error>');

            return self::INVALID;
        }

        $before = new \DateTimeImmutable(\sprintf('-%d days', $days), new \DateTimeZone('UTC'));

        for ($attempt = 1; ; ++$attempt) {
            try {
                $this->connection->executeStatement('SET SESSION innodb_lock_wait_timeout = ' . self::LOCK_WAIT_SECONDS);
                $deleted = $this->connection->executeStatement(
                    'DELETE FROM sales_channel_api_context WHERE updated_at <= :before',
                    ['before' => $before->format(Defaults::STORAGE_DATE_TIME_FORMAT)],
                );
                $output->writeln(\sprintf('%d idle contexts deleted', $deleted));

                return self::SUCCESS;
            } catch (DbalException $exception) {
                $output->writeln(\sprintf('<error>Attempt %d of %d failed: %s</error>', $attempt, self::ATTEMPTS, $exception->getMessage()));

                if ($attempt === self::ATTEMPTS) {
                    return self::FAILURE;
                }

                sleep(2);
            }
        }
    }
}
