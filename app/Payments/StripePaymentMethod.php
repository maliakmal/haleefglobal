<?php
declare(strict_types=1);

namespace Haleef\Payments;

final class StripePaymentMethod implements PaymentMethodInterface
{
    public function code(): string { return 'stripe'; }
    public function supportsOnlineCheckout(): bool { return true; }
    public function customerInstructions(array $configuration, array $order): array { return []; }
}
