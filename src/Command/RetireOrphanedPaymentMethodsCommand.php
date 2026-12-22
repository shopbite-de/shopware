<?php declare(strict_types=1);

namespace App\Command;

use Shopware\Core\Checkout\Payment\Cart\PaymentHandler\PaymentHandlerRegistry;
use Shopware\Core\Checkout\Payment\PaymentMethodCollection;
use Shopware\Core\Checkout\Payment\PaymentMethodEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Cleans up after a payment plugin that is no longer active. Not every plugin deactivates its
 * payment methods (Mollie does not), and none changes a sales channel that has one as default,
 * which blocks every new cart. A payment method without a registered handler cannot take a
 * payment, so it is set inactive, and a sales channel using it as default gets its first
 * working payment method instead. Payment methods are never deleted, old orders refer to them.
 *
 * Runs after every update deploy (post-update hook in .shopware-project.yml), no-op when clean.
 */
#[AsCommand(
    name: 'app:payment-method:retire-orphaned',
    description: 'Deactivates payment methods whose payment handler is gone and replaces them as sales channel default',
)]
final class RetireOrphanedPaymentMethodsCommand extends Command
{
    /**
     * @param EntityRepository<PaymentMethodCollection> $paymentMethodRepository
     * @param EntityRepository<SalesChannelCollection> $salesChannelRepository
     */
    public function __construct(
        private readonly EntityRepository $paymentMethodRepository,
        private readonly EntityRepository $salesChannelRepository,
        private readonly PaymentHandlerRegistry $paymentHandlerRegistry,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $context = Context::createCLIContext();

        $orphaned = $this->paymentMethodRepository->search(new Criteria(), $context)->getEntities()->filter(
            fn (PaymentMethodEntity $method): bool => $this->paymentHandlerRegistry->getPaymentMethodHandler($method->getId()) === null
        );

        $active = $orphaned->filter(static fn (PaymentMethodEntity $method): bool => $method->getActive());

        if ($active->count() > 0) {
            $this->paymentMethodRepository->update(
                array_values($active->map(static fn (PaymentMethodEntity $method): array => ['id' => $method->getId(), 'active' => false])),
                $context,
            );
        }

        foreach ($active as $method) {
            $output->writeln(\sprintf('Payment method "%s" deactivated, its handler is gone', $method->getTechnicalName()));
        }

        $criteria = new Criteria();
        $criteria->addAssociation('paymentMethods');
        $criteria->getAssociation('paymentMethods')->addSorting(new FieldSorting('position'));

        foreach ($this->salesChannelRepository->search($criteria, $context)->getEntities() as $salesChannel) {
            $default = $orphaned->get($salesChannel->getPaymentMethodId());

            if ($default === null) {
                continue;
            }

            $replacement = $salesChannel->getPaymentMethods()?->firstWhere(
                static fn (PaymentMethodEntity $method): bool => $method->getActive() && !$orphaned->has($method->getId())
            );

            if ($replacement === null) {
                $output->writeln(\sprintf(
                    '<comment>Sales channel "%s" has no working payment method left, its default "%s" is inactive: assign one in the Administration</comment>',
                    $salesChannel->getTranslation('name'),
                    $default->getTechnicalName(),
                ));

                continue;
            }

            $this->salesChannelRepository->update([['id' => $salesChannel->getId(), 'paymentMethodId' => $replacement->getId()]], $context);

            $output->writeln(\sprintf(
                'Sales channel "%s": default payment method changed from "%s" to "%s"',
                $salesChannel->getTranslation('name'),
                $default->getTechnicalName(),
                $replacement->getTechnicalName(),
            ));
        }

        return self::SUCCESS;
    }
}
