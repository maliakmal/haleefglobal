<?php
declare(strict_types=1);

namespace Haleef\Orders;

use Haleef\Payments\{PaymentMethodRegistry, StripeCheckout};
use Haleef\Support\Database;
use Haleef\Training\Editorial;
use PDO;
use RuntimeException;
use Throwable;

final class OrderService
{
    public function __construct(private readonly PaymentMethodRegistry $paymentMethods = new PaymentMethodRegistry())
    {
    }

    public function create(array $edition, array $input): array
    {
        $delegates = Delegates::validate($input['delegates'] ?? null);
        $quantity = count($delegates);
        $contact = $delegates[0];
        $paymentCode = is_string($input['payment_method'] ?? null) ? trim($input['payment_method']) : '';

        $method = $this->paymentMethods->enabledMethod((int) $edition['brand_id'], $paymentCode);
        $publicToken = bin2hex(random_bytes(32));
        $pdo = Database::connection();
        $pdo->beginTransaction();

        try {
            $editionLock = $pdo->prepare('SELECT e.*, t.status AS training_status, t.title AS training_title FROM training_editions e JOIN trainings t ON t.id=e.training_id WHERE e.id = ? FOR UPDATE');
            $editionLock->execute([$edition['id']]);
            $lockedEdition = $editionLock->fetch();
            if (!$lockedEdition || $lockedEdition['registration_status'] !== 'open' || $lockedEdition['publication_status'] !== 'published' || $lockedEdition['training_status'] !== 'published' || Editorial::ended($lockedEdition)) {
                throw new RuntimeException('Registration for this edition has closed.');
            }
            if (!PaymentMethodRegistry::allows($lockedEdition,$paymentCode)) throw new RuntimeException('This payment method is not available for this edition.');
            $usesVat = VatCheckout::applies($lockedEdition);
            $issueInvoice = !$usesVat && $paymentCode === 'bank_transfer' && Invoices::enabled();
            $billingAddress = $issueInvoice ? Invoices::billingAddress($input['billing_address'] ?? '') : '';
            if ($issueInvoice && !RegistrationEmail::configured()) {
                error_log('Bank transfer invoices enabled without a Brevo registration sender.');
                throw new RuntimeException('Bank transfer registration is temporarily unavailable. Please contact Haleef.');
            }
            $unitCents = Delegates::cents((string)$lockedEdition['price']);
            $subtotalCents = $unitCents * $quantity;
            if ($subtotalCents > 999999999999) throw new RuntimeException('This group total is too large. Please contact Haleef to book.');
            $promoCode = PromoCodes::normalize($input['promo_code'] ?? '');
            $promo = null;
            if ($promoCode !== '') {
                $promo = PromoCodes::quote($pdo, $promoCode, $contact['email'], (int)$lockedEdition['training_id'], $subtotalCents, true);
                if ((string)$promo['percentage'] !== ($input['promo_rate'] ?? null)
                    || (string)$unitCents !== ($input['promo_unit'] ?? null)) {
                    throw new RuntimeException('Apply the promo code again to review your current discount before booking.');
                }
            }
            $totalCents = $subtotalCents - ($promo['discount'] ?? 0);
            $vat = null;
            if ($usesVat) {
                $vat = VatCheckout::confirmed($_SESSION['training_vat_quote'] ?? null,$input['vat_quote'] ?? null,$lockedEdition,
                    VatCheckout::billing(is_array($input['billing'] ?? null) ? $input['billing'] : []),
                    $totalCents,$quantity,$promoCode,PromoCodes::contactEmail($contact['email']));
                $totalCents = $vat['gross_cents'];
                if ($paymentCode === 'bank_transfer') {
                    $config = $method['configuration'];
                    if (!VatCheckout::allowsBankTransfer() || !str_starts_with(strtoupper(trim($config['iban'] ?? '')),'HU') ||
                        empty($config['bank_name']) || ($config['account_name'] ?? null) !== VatCheckout::SELLER) {
                        throw new RuntimeException('Bank transfer details are not ready for this seller. Please choose card or request an invoice review.');
                    }
                }
            }
            if ($paymentCode==='stripe' && ($totalCents < 1 || $totalCents > 99999999)) {
                throw new RuntimeException('This booking total is not available for card payment. Choose bank transfer if available or contact Haleef.');
            }
            $amount = PromoCodes::amount($totalCents);
            $edition['currency'] = $lockedEdition['currency'];
            if ($lockedEdition['capacity'] !== null) {
                $seatStatement = $pdo->prepare(
                    "SELECT COUNT(*) FROM registrations r
                     INNER JOIN orders o ON o.id = r.order_id
                     WHERE r.edition_id = ? AND r.status <> 'cancelled'
                       AND (o.status IN ('paid','partially_refunded') OR o.payment_due_at IS NULL OR o.payment_due_at >= ?)"
                );
                $seatStatement->execute([$edition['id'],date('Y-m-d H:i:s')]);
                if ((int) $seatStatement->fetchColumn() + $quantity > (int) $lockedEdition['capacity']) {
                    throw new RuntimeException('There are not enough seats for your group. Reduce the number of delegates or contact Haleef.');
                }
            }

            $dueDays = max(1, (int) ($method['configuration']['payment_due_days'] ?? 3));
            $now = new \DateTimeImmutable('now');
            $standardDue = $now->modify('+' . $dueDays . ' days');
            $courseDeadline = Editorial::date($lockedEdition, 'starts_at')->modify('-1 day');
            $paymentDue = $standardDue < $courseDeadline ? $standardDue : $courseDeadline;
            if ($paymentDue <= $now) {
                $paymentDue = $now->modify('+2 hours');
            }
            if ($paymentCode==='stripe') {
                $paymentDue = $now->modify('+75 minutes'); // 60-minute Checkout session plus webhook grace.
            }

            $temporary = 'TMP-' . bin2hex(random_bytes(10));
            $orderStatement = $pdo->prepare(
                'INSERT INTO orders (brand_id, edition_id, order_number, public_token_hash, purchaser_name, purchaser_email, purchaser_phone, company_name, quantity, subtotal, total, currency, selected_payment_method, payment_due_at, promo_code)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $orderStatement->execute([
                $edition['brand_id'], $edition['id'], $temporary, hash('sha256', $publicToken), $contact['name'], $contact['email'],
                $contact['phone'], $contact['company'], $quantity, PromoCodes::amount($subtotalCents), $amount, $edition['currency'], $paymentCode,
                $paymentDue->setTimezone($now->getTimezone())->format('Y-m-d H:i:s'), $promo['code'] ?? null,
            ]);
            $orderId = (int) $pdo->lastInsertId();
            if ($promo !== null) {
                $pdo->prepare('INSERT INTO promo_redemptions (order_id,promo_id,contact_email) VALUES (?,?,?)')
                    ->execute([$orderId,$promo['id'],$promo['email']]);
            }
            $orderNumber = sprintf('HL-%s-%06d', date('Y'), $orderId);
            $pdo->prepare('UPDATE orders SET order_number = ? WHERE id = ?')->execute([$orderNumber, $orderId]);
            if ($vat !== null) {
                if ($paymentCode === 'bank_transfer') {
                    $vat['bank'] = $method['adapter']->customerInstructions($method['configuration'],['order_number'=>$orderNumber]);
                }
                $pdo->prepare('UPDATE orders SET vat_snapshot=? WHERE id=?')->execute([json_encode($vat,JSON_THROW_ON_ERROR),$orderId]);
            }
            if ($paymentCode==='stripe') StripeCheckout::reserve($pdo,$orderId,$now->getTimestamp());

            $attendeeStatement = $pdo->prepare(
                'INSERT INTO attendees (name, email, phone, company_name, job_title, first_name, surname) VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $registration = $pdo->prepare(
                'INSERT INTO registrations (order_id, edition_id, attendee_id, attendee_email, registration_number) VALUES (?, ?, ?, ?, ?)'
            );
            foreach ($delegates as $i=>$delegate) {
                $attendeeStatement->execute([$delegate['name'],$delegate['email'],$delegate['phone'],$delegate['company'],
                    $delegate['job_title'],$delegate['first_name'],$delegate['surname']]);
                $attendeeId = (int)$pdo->lastInsertId();
                $number = sprintf('HLR-%s-%06d', date('Y'), $orderId) . ($i ? '-' . ($i + 1) : '');
                $registration->execute([$orderId,$edition['id'],$attendeeId,$delegate['email'],$number]);
                $delegates[$i]['registration_number'] = $number;
                $delegates[$i]['registration_id'] = (int)$pdo->lastInsertId();
            }

            $order = [
                'id' => $orderId,
                'order_number' => $orderNumber,
                'total' => (float)$amount,
                'total_cents' => $totalCents,
                'promo_code' => $promo['code'] ?? null,
                'quantity' => $quantity,
                'currency' => $edition['currency'],
                'public_token' => $publicToken,
                'payment_method' => $method,
            ];

            if ($issueInvoice) {
                try {
                    $invoice = Invoices::issue($pdo, $order, $lockedEdition, $contact, $billingAddress,
                        $now, $paymentDue->setTimezone($now->getTimezone()), $unitCents);
                    RegistrationEmail::queue($pdo, $orderId, $invoice, $delegates);
                    $order['has_invoice'] = true;
                } catch (Throwable $exception) {
                    error_log('Could not issue bank transfer invoice: ' . get_class($exception) . ' (' . $exception->getCode() . ')');
                    throw new RuntimeException('We couldn’t prepare your invoice. No booking was placed. Please try again or contact Haleef.', 0, $exception);
                }
            }

            $pdo->commit();
            if ($vat !== null) unset($_SESSION['training_vat_quote']);
            return $order;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function findByPublicToken(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }

        $statement = Database::connection()->prepare(
            "SELECT o.*, e.starts_at, e.ends_at, e.timezone, e.delivery_mode, e.venue_name,
                    CASE WHEN o.status='paid' AND e.delivery_mode IN ('online','hybrid')
                         AND EXISTS (SELECT 1 FROM registrations r WHERE r.order_id=o.id AND r.status IN ('confirmed','attended'))
                         THEN e.zoom_url ELSE NULL END AS attendee_zoom_url,
                    t.title AS training_title, t.slug AS training_slug, b.name AS brand_name, i.invoice_number, i.payment_snapshot,
                    sc.review_reason AS stripe_review_reason, sc.live_mode AS stripe_live_mode
             FROM orders o
             INNER JOIN training_editions e ON e.id = o.edition_id
             INNER JOIN trainings t ON t.id = e.training_id
             INNER JOIN brands b ON b.id = o.brand_id
             LEFT JOIN order_invoices i ON i.order_id=o.id
             LEFT JOIN stripe_checkouts sc ON sc.order_id=o.id
             WHERE o.public_token_hash = ? LIMIT 1"
        );
        $statement->execute([hash('sha256', $token)]);
        $order = $statement->fetch();
        if (!$order) {
            return null;
        }

        $method = $this->paymentMethods->configuredMethod((int) $order['brand_id'], (string) $order['selected_payment_method']);
        $order['vat'] = $order['vat_snapshot'] ? json_decode($order['vat_snapshot'],true,512,JSON_THROW_ON_ERROR) : null;
        $order['payment_method'] = $method;
        $order['payment_instructions'] = $order['invoice_number']
            ? json_decode($order['payment_snapshot'], true, 512, JSON_THROW_ON_ERROR)
            : ($order['vat']['bank'] ?? $method['adapter']->customerInstructions($method['configuration'], $order));
        return $order;
    }
}

