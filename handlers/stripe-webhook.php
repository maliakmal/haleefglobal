<?php
declare(strict_types=1);

require dirname(__DIR__) . '/includes/bootstrap.php';

use Haleef\Payments\{StripeApi, StripeCheckout};
use Haleef\Support\Database;

header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit;
}
$secret = StripeApi::webhookSecret();
if ($secret === '') { http_response_code(503); exit; }
$body = file_get_contents('php://input', false, null, 0, 1048577);
$signature = $_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '';
if (!is_string($body) || strlen($body) > 1048576 || !StripeApi::authenticate($body,$signature,$secret,time())) {
    http_response_code(400);
    exit;
}
$event = json_decode($body,true);
if (!is_array($event) || !is_string($event['type'] ?? null) || !is_string($event['id'] ?? null)) {
    http_response_code(400);
    exit;
}
try {
    (new StripeCheckout(Database::connection()))->accept($event);
    http_response_code(204);
} catch (Throwable $e) {
    // No payloads, parameters, credentials or customer information go into the logs.
    error_log('Stripe webhook could not be processed; Stripe will retry ('.get_class($e).').');
    http_response_code(500);
}
