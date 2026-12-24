<?php
declare(strict_types=1);

require dirname(__DIR__) . '/includes/bootstrap.php';

use Haleef\Orders\Invoices;
use Haleef\Support\WebSession;

Invoices::privateHeaders();
WebSession::resume();
$token = $_SESSION['stripe_booking_tokens'][$stripeOrderId] ?? null;
if (!is_string($token) || !preg_match('/\A[a-f0-9]{64}\z/', $token)) {
    header('Location: /training/courses',true,303);
    exit;
}
$state = ($_GET['checkout'] ?? '') === 'complete' ? 'complete' : 'cancelled';
header('Location: /training/booking/' . $token . '?checkout=' . $state,true,303);
