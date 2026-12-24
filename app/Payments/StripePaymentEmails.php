<?php
declare(strict_types=1);

namespace Haleef\Payments;

use Haleef\Support\Env;
use PDO;
use RuntimeException;

final class StripePaymentEmails
{
    public static function opsEmail(): string
    {
        $email = trim(Env::get('STRIPE_PAYMENT_ALERT_EMAIL') ?? '');
        return filter_var($email,FILTER_VALIDATE_EMAIL) ? $email : 'team@haleefglobal.com';
    }

    public static function queue(PDO $pdo, int $payment, array $order, int $amount, string $currency, ?string $reason): void
    {
        $ref = $order['order_number'];
        $received = $currency . ' ' . number_format($amount/100,2,'.',',');
        $customer = $order['purchaser_email'];
        $ops = self::opsEmail();
        $sandbox = !(bool)$order['live_mode'];
        $prefix = $sandbox ? '[Stripe test] ' : '';
        $note = $sandbox ? "This is a sandbox booking. No real money was collected.\n\n" : '';
        $add = $pdo->prepare('INSERT INTO stripe_payment_email_jobs (payment_id,kind,recipient,subject,body) VALUES (?,?,?,?,?)');
        if ($reason === null) {
            $add->execute([$payment,'confirmation',$customer,$prefix . "Haleef payment confirmed — $ref",
                $note . "We received your card payment of $received. The {$order['quantity']} seat(s) on booking $ref are confirmed.\n\nFor help with your booking, reply to this email."]);
            return;
        }
        $add->execute([$payment,'customer_review',$customer,$prefix . "Haleef is reviewing your payment — $ref",
            $note . "Stripe reported a payment of $received for booking $ref, but we could not automatically confirm the booking. Our team will review it. Please do not pay again."]);
        $add->execute([$payment,'ops_review',$ops,$prefix . "Haleef card payment needs review — $ref",
            $note . "A card payment of $received was recorded for booking $ref (reason: $reason). Review the order in the Haleef admin and reconcile the payment in Stripe before confirming seats or issuing a refund."]);
    }

    public static function process(PDO $pdo, callable $send): int
    {
        if ((int)$pdo->query("SELECT GET_LOCK('haleef_stripe_email_worker',0)")->fetchColumn() !== 1) return 0;
        try {
            $count = 0;
            foreach ($pdo->query("SELECT * FROM stripe_payment_email_jobs WHERE status='queued' AND available_at<=NOW() ORDER BY id LIMIT 10")->fetchAll() as $job) {
                $attempt = (int)$job['attempts'] + 1;
                try {
                    $id = $send($job + ['attach_invoice'=>false,'reply_to'=>self::opsEmail(),'tag'=>'haleef-payment']);
                } catch (RuntimeException $e) {
                    $delay = [2,10,30,90,240][min(4,$attempt-1)];
                    $pdo->prepare("UPDATE stripe_payment_email_jobs SET status=?,attempts=?,available_at=DATE_ADD(NOW(),INTERVAL $delay MINUTE) WHERE id=?")
                        ->execute([$attempt>=5?'failed':'queued',$attempt,$job['id']]);
                    continue;
                }
                $pdo->prepare("UPDATE stripe_payment_email_jobs SET status='sent',attempts=?,provider_id=?,sent_at=NOW() WHERE id=?")
                    ->execute([$attempt,$id,$job['id']]);
                ++$count;
            }
            return $count;
        } finally {
            $pdo->query("SELECT RELEASE_LOCK('haleef_stripe_email_worker')");
        }
    }
}
