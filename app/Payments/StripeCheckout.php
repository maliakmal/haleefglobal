<?php
declare(strict_types=1);

namespace Haleef\Payments;

use Haleef\Orders\{Delegates, PromoCodes};
use PDO;
use RuntimeException;
use Throwable;

final class StripeCheckout
{
    private const EVENTS = ['checkout.session.completed','checkout.session.expired',
        'checkout.session.async_payment_succeeded','checkout.session.async_payment_failed'];

    public function __construct(private readonly PDO $pdo) {}

    public static function reserve(PDO $pdo, int $orderId, int $created): void
    {
        $pdo->prepare('INSERT INTO stripe_checkouts (order_id,live_mode,expires_unix,return_origin) VALUES (?,?,?,?)')
            ->execute([$orderId,(int)(StripeApi::mode()==='live'),$created+3600,StripeApi::origin()]);
    }

    public function start(int $orderId, callable $request): string
    {
        $pdo = $this->pdo;
        $pdo->beginTransaction();
        try {
            $order = $this->lockedOrder($orderId);
            if (!$order || $order['status'] !== 'pending_payment' || (bool)$order['live_mode'] !== (StripeApi::mode()==='live')
                || !StripeApi::canCheckOutForEdition((int)$order['edition_id'])
                || $order['return_origin'] !== StripeApi::origin()
                || date('Y-m-d H:i:s') >= $order['payment_due_at']) {
                throw new RuntimeException('This booking is no longer available for card payment.');
            }
            if ($order['session_id'] !== null) {
                $session = $request('/checkout/sessions/' . $order['session_id'], null, null);
                if (($session['id'] ?? null) !== $order['session_id']) throw new RuntimeException('Could not verify the existing card checkout.');
            } else {
                // Stripe allows custom expiry from 30 minutes. Never create a new session late in the hold.
                if ((int)$order['expires_unix'] < time()+1860) throw new RuntimeException('The checkout window is closing. Please wait for this booking to expire before booking again.');
                $return = $order['return_origin'] . '/training/stripe/return/' . $orderId;
                $session = $request('/checkout/sessions', [
                    'mode'=>'payment', 'payment_method_types'=>['card'], 'expires_at'=>(int)$order['expires_unix'],
                    'success_url'=>$return . '?checkout=complete', 'cancel_url'=>$return . '?checkout=cancelled',
                    'client_reference_id'=>$order['order_number'],
                    'line_items'=>[['quantity'=>1,'price_data'=>[
                        'currency'=>strtolower($order['currency']), 'unit_amount'=>Delegates::cents((string)$order['total']),
                        'product_data'=>['name'=>'Haleef Learning booking ' . $order['order_number']],
                    ]]],
                ], 'haleef-learning-checkout-' . $order['order_number']);
                if (!is_string($session['id'] ?? null) || !preg_match('/\Acs_[A-Za-z0-9_]{1,240}\z/', $session['id'])
                    || ($session['livemode'] ?? null) !== (bool)$order['live_mode']) {
                    throw new RuntimeException('Could not verify the new card checkout.');
                }
                $pdo->prepare('UPDATE stripe_checkouts SET session_id=? WHERE order_id=?')->execute([$session['id'],$orderId]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        if (($session['status'] ?? null) !== 'open') {
            throw new RuntimeException('This checkout is no longer open. If you paid, wait for Haleef to confirm it before trying again.');
        }
        $url = $session['url'] ?? null;
        if (!is_string($url) || !preg_match('~\Ahttps://checkout\.stripe\.com/[^[:space:]]+\z~', $url)) {
            throw new RuntimeException('Could not verify the card checkout URL.');
        }
        return $url;
    }

    private function lockedOrder(int $orderId): ?array
    {
        // Acquire the orders lock first; the expiry job and manual ledger use the same boundary.
        $lock = $this->pdo->prepare("SELECT * FROM orders WHERE id=? AND selected_payment_method='stripe' FOR UPDATE");
        $lock->execute([$orderId]);
        $order = $lock->fetch();
        if (!$order) return null;
        $checkout = $this->pdo->prepare('SELECT * FROM stripe_checkouts WHERE order_id=? FOR UPDATE');
        $checkout->execute([$orderId]);
        $fields = $checkout->fetch();
        return $fields ? $order + $fields : null;
    }

    public function accept(array $event): void
    {
        $type = $event['type'] ?? null;
        if (!in_array($type,self::EVENTS,true)) return;
        $session = $event['data']['object'] ?? null;
        if (!is_array($session) || ($session['object'] ?? null) !== 'checkout.session'
            || !is_string($session['id'] ?? null) || !preg_match('/\Acs_[A-Za-z0-9_]{1,240}\z/', $session['id'])) return;
        $pdo = $this->pdo;
        $lookup = $pdo->prepare('SELECT order_id FROM stripe_checkouts WHERE session_id=?');
        $lookup->execute([$session['id']]);
        $id = (int)$lookup->fetchColumn();
        if (!$id) return; // This Stripe account may also handle unrelated products.

        $pdo->beginTransaction();
        try {
            $order = $this->lockedOrder($id);
            if (!$order || $order['session_id'] !== $session['id'] || ($event['livemode'] ?? null) !== (bool)$order['live_mode']
                || ($session['livemode'] ?? null) !== (bool)$order['live_mode']) {
                throw new RuntimeException('Stripe Checkout environment did not match the booking.');
            }
            if ($type === 'checkout.session.expired') {
                if ($order['status']==='pending_payment' && ($session['status'] ?? null)==='expired'
                    && ($session['payment_status'] ?? null)==='unpaid') {
                    $pdo->prepare("UPDATE orders SET status='cancelled' WHERE id=?")->execute([$id]);
                    $pdo->prepare("UPDATE registrations SET status='cancelled' WHERE order_id=? AND status='pending_payment'")->execute([$id]);
                }
            } elseif ($type !== 'checkout.session.async_payment_failed' && ($session['payment_status'] ?? null)==='paid') {
                $this->record($order,$session);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    private function record(array $order, array $session): void
    {
        $intent = $session['payment_intent'] ?? null;
        $currency = strtoupper(is_string($session['currency'] ?? null) ? $session['currency'] : '');
        $amount = $session['amount_total'] ?? null;
        if (!is_string($intent) || !preg_match('/\Api_[A-Za-z0-9_]{1,240}\z/', $intent)
            || !is_int($amount) || $amount < 1 || $amount > 999999999999 || !StripeApi::supportsCurrency($currency)) {
            throw new RuntimeException('Stripe returned an invalid payment reference or amount.');
        }
        $pdo = $this->pdo;
        $check = $pdo->prepare('SELECT order_id FROM payments WHERE stripe_intent_ref=?');
        $check->execute([$intent]);
        $existing = $check->fetchColumn();
        if ($existing !== false) {
            if ((int)$existing !== (int)$order['id']) throw new RuntimeException('Stripe payment already belongs to another booking.');
            return;
        }
        $seats = $pdo->prepare("SELECT COUNT(*) FROM registrations WHERE order_id=? AND status='pending_payment'");
        $seats->execute([$order['id']]);
        $reason = match (true) {
            ($session['mode'] ?? null)!=='payment', ($session['client_reference_id'] ?? null)!==$order['order_number'] => 'checkout_reference_mismatch',
            $amount!==Delegates::cents((string)$order['total']), $currency!==strtoupper($order['currency']) => 'amount_or_currency_mismatch',
            $order['status']!=='pending_payment', date('Y-m-d H:i:s') >= $order['payment_due_at'],
                (int)$seats->fetchColumn() !== (int)$order['quantity'] => 'booking_not_available',
            default => null,
        };
        $pdo->prepare("INSERT INTO payments (order_id,payment_method_code,provider,provider_reference,amount,currency,status,paid_at)
            VALUES (?,'stripe','stripe',?,?,?,'paid',NOW())")->execute([$order['id'],$intent,PromoCodes::amount($amount),$currency]);
        $payment = (int)$pdo->lastInsertId();
        if ($reason !== null) {
            $pdo->prepare('UPDATE stripe_checkouts SET review_reason=? WHERE order_id=?')->execute([$reason,$order['id']]);
            if ($order['status']==='pending_payment') {
                $pdo->prepare("UPDATE orders SET status='payment_review' WHERE id=?")->execute([$order['id']]);
                // Do not keep an expired reservation alive or revive cancelled seats.
                if ($reason==='booking_not_available') {
                    $pdo->prepare("UPDATE registrations SET status='cancelled' WHERE order_id=? AND status='pending_payment'")->execute([$order['id']]);
                }
            }
            StripePaymentEmails::queue($pdo,$payment,$order,$amount,$currency,$reason);
            return;
        }
        $pdo->prepare("UPDATE orders SET status='paid', paid_at=NOW() WHERE id=?")->execute([$order['id']]);
        $update = $pdo->prepare("UPDATE registrations SET status='confirmed', confirmed_at=NOW() WHERE order_id=? AND status='pending_payment'");
        $update->execute([$order['id']]);
        if ($update->rowCount() !== (int)$order['quantity']) throw new RuntimeException('Unexpected Stripe booking seat count.');
        StripePaymentEmails::queue($pdo,$payment,$order,$amount,$currency,null);
    }
}
