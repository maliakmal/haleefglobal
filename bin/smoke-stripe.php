<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || getenv('DB_DATABASE') !== 'haleef_test' || getenv('DB_HOST') !== '127.0.0.1'
    || getenv('STRIPE_SECRET_KEY') !== 'sk_test_fixture' || getenv('STRIPE_WEBHOOK_SECRET') !== 'whsec_fixture') exit(1);

require dirname(__DIR__) . '/includes/bootstrap.php';

use Haleef\Orders\{OrderService, PromoCodes, RegistrationEmail, VatCheckout};
use Haleef\Payments\{PaymentMethodRegistry, StripeApi, StripeCheckout, StripePaymentEmails};
use Haleef\Support\Database;
use Haleef\Training\TrainingRepository;

$expect = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};
$pdo = Database::connection();
$registry = new PaymentMethodRegistry();
$repo = new TrainingRepository();
$edition = static fn(): array => $repo->findOpenEdition('advanced-learning-2035');
$codes = static fn(): array => array_column($registry->enabledForEdition($edition()),'code');
$expect($codes() === ['bank_transfer'],'Stripe must start disabled');
$pdo->exec("UPDATE payment_methods SET enabled=1 WHERE code='stripe'");
$expect($codes() === ['bank_transfer','stripe'],'Both active methods should show');
$pdo->exec("UPDATE training_editions SET payment_policy='none' WHERE id=1");
$expect($codes() === [],'An edition can disallow all methods');
$pdo->exec("UPDATE training_editions SET payment_policy='stripe' WHERE id=1");
$expect($codes() === ['stripe'],'An edition can be card only');
$service = new OrderService();
$delegates = [
    ['first_name'=>'Stripe','surname'=>'Payer','job_title'=>'CEO','phone_region'=>'AE','phone'=>'0500000000','email'=>'stripe-payer@example.test','company'=>'TestCo'],
    ['first_name'=>'Stripe','surname'=>'Guest','job_title'=>'CTO','phone_region'=>'AE','phone'=>'0500000000','email'=>'stripe-guest@example.test','company'=>'TestCo'],
];
putenv('APP_ENV=production');
putenv('STRIPE_PRODUCTION_TEST_EDITION_ID');
$expect(!StripeApi::configured(),'Production must refuse Stripe test mode without an explicit edition');
putenv('STRIPE_PRODUCTION_TEST_EDITION_ID=invalid');
$expect(!StripeApi::configured(),'An invalid sandbox edition is not an opt-in');
putenv('STRIPE_PRODUCTION_TEST_EDITION_ID=' . (int)$edition()['id']);
$expect(StripeApi::configured(),'Production can explicitly opt into a sandbox');
putenv('STRIPE_SECRET_KEY=sk_live_fixture');
$expect(!StripeApi::configured(),'Production sandbox must reject a live API key');
putenv('STRIPE_SECRET_KEY=sk_test_fixture');
unset($_SESSION['admin_user_id']);
$expect($codes() === [],'No public access to the production sandbox');
try {
    $service->create($edition(),['delegates'=>$delegates,'payment_method'=>'stripe']);
    throw new LogicException('A guest created a production sandbox order.');
} catch (RuntimeException $e) {
    $expect(str_contains($e->getMessage(),'not available for this edition'),'Guest checkout was not blocked by the edition policy');
}
$_SESSION['admin_user_id'] = (int)$pdo->query("SELECT id FROM admin_users WHERE email='operator@example.test'")->fetchColumn();
$expect($codes() === ['stripe'],'An active operator can use the production sandbox');
$expect(!StripeApi::canCheckOutForEdition((int)$edition()['id']+1),'Sandbox checkout must be limited to the opted-in edition');
putenv('APP_ENV=test');
putenv('STRIPE_PRODUCTION_TEST_EDITION_ID');
unset($_SESSION['admin_user_id']);
try {
    $service->create($edition(),['delegates'=>$delegates,'payment_method'=>'bank_transfer']);
    throw new LogicException('Server accepted a disallowed bank transfer.');
} catch (RuntimeException $e) {
    $expect(str_contains($e->getMessage(),'not available for this edition'),'Unexpected policy failure');
}
$pdo->exec("UPDATE training_editions SET currency='JPY' WHERE id=1");
$expect($codes() === [],'Non-two-decimal currency must not silently use the wrong units');
$pdo->exec("UPDATE training_editions SET currency='EUR' WHERE id=1");
$pdo->exec("INSERT INTO promo_codes (code,percentage,enabled) VALUES ('STRIPE10',10,1)");
$checkout = new StripeCheckout($pdo);
$new = static fn(array $extra=[]): array => $service->create($edition(), $extra + ['delegates'=>$delegates,'payment_method'=>'stripe']);
$read = static function (string $sql, array $params) use ($pdo): mixed {
    $s=$pdo->prepare($sql); $s->execute($params); return $s->fetchColumn();
};
$start = static function(array $order,string $sessionId,int $amount) use ($checkout,$expect): void {
    $make = static function(string $path, ?array $fields, ?string $key) use ($order,$sessionId,$amount,$expect): array {
        $expect($path==='/checkout/sessions' && $key==='haleef-learning-checkout-'.$order['order_number'],'Booking idempotency key');
        $expect($fields['line_items'][0]['price_data']['unit_amount']===$amount && $fields['line_items'][0]['price_data']['currency']==='eur','Exact saved group total');
        $expect(!str_contains(json_encode($fields), $order['public_token']),'Booking token must not be sent to Stripe');
        return ['id'=>$sessionId,'livemode'=>false,'status'=>'open','url'=>'https://checkout.stripe.com/c/pay/fixture'];
    };
    $expect($checkout->start($order['id'],$make)==='https://checkout.stripe.com/c/pay/fixture','Hosted Checkout URL');
    $expect($checkout->start($order['id'],static function($path,$fields,$key) use ($sessionId,$expect) {
        $expect($path==='/checkout/sessions/'.$sessionId && $fields===null && $key===null,'Reuse the original session');
        return ['id'=>$sessionId,'status'=>'open','url'=>'https://checkout.stripe.com/c/pay/fixture'];
    })==='https://checkout.stripe.com/c/pay/fixture','Existing Checkout URL');
};
$deliver = static function (array $event, string $signatureMode='valid'): int {
    $body = json_encode($event,JSON_THROW_ON_ERROR);
    $time = time() - ($signatureMode==='stale' ? 600 : 0);
    $sign = hash_hmac('sha256', "$time.$body", $signatureMode==='wrong' ? 'whsec_wrong' : 'whsec_fixture');
    $curl = curl_init('http://127.0.0.1:8097/payments/stripe/webhook');
    curl_setopt_array($curl,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$body,CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>5,
        CURLOPT_HTTPHEADER=>['Content-Type: application/json',"Stripe-Signature: t=$time,v1=$sign"]]);
    curl_exec($curl);
    $status=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    return $status;
};
$event = static fn(array $order,string $session,string $intent,int $amount): array => [
    'id'=>'evt_'.$intent,'type'=>'checkout.session.completed','livemode'=>false,
    'data'=>['object'=>['object'=>'checkout.session','id'=>$session,'livemode'=>false,'mode'=>'payment',
        'status'=>'complete','payment_status'=>'paid','client_reference_id'=>$order['order_number'],
        'currency'=>'eur','amount_total'=>$amount,'payment_intent'=>$intent]],
];

putenv('APP_ENV=production');
putenv('STRIPE_PRODUCTION_TEST_EDITION_ID=' . (int)$edition()['id']);
$_SESSION['admin_user_id'] = (int)$pdo->query("SELECT id FROM admin_users WHERE email='operator@example.test'")->fetchColumn();
$order=$new(['promo_code'=>'STRIPE10','promo_rate'=>'10','promo_unit'=>'119900']);
$operator = $_SESSION['admin_user_id'];
unset($_SESSION['admin_user_id']);
try {
    $checkout->start($order['id'],static fn()=>throw new LogicException('Guest reached the Stripe adapter.'));
    throw new LogicException('Guest started production sandbox checkout.');
} catch (RuntimeException $e) {
    $expect(str_contains($e->getMessage(),'no longer available'),'Production sandbox booking needs an active admin even with the booking URL');
}
$_SESSION['admin_user_id'] = $operator;
$start($order,'cs_test_success',215820);
putenv('APP_ENV=test');
putenv('STRIPE_PRODUCTION_TEST_EDITION_ID');
unset($_SESSION['admin_user_id']);
$notice=$event($order,'cs_test_success','pi_test_success',215820);
$expect($deliver($notice,'wrong')===400 && $deliver($notice,'stale')===400,'Reject forged and stale webhook events');
$unpaid=$notice;
$unpaid['data']['object']['payment_status']='unpaid';
$expect($deliver($unpaid)===204 && $read('SELECT status FROM orders WHERE id=?',[$order['id']])==='pending_payment','Unpaid webhook must not confirm');
$expect($deliver($notice)===204 && $deliver($notice)===204,'Webhook accepted on replay');
$expect($read('SELECT status FROM orders WHERE id=?',[$order['id']])==='paid','Paid webhook updates booking');
$expect((int)$read("SELECT COUNT(*) FROM registrations WHERE order_id=? AND status='confirmed'",[$order['id']])===2,'Paid webhook confirms all delegates');
$expect((int)$read('SELECT COUNT(*) FROM payments WHERE order_id=?',[$order['id']])===1,'Webhook replay must not duplicate payment');
$expect($read('SELECT amount FROM payments WHERE order_id=?',[$order['id']])==='2158.20','Discounted amount is stored');

$review=$new();
$start($review,'cs_test_review',239800);
$expect($deliver($event($review,'cs_test_review','pi_test_review',239700))===204,'Amount mismatch is recorded for review');
$expect($read('SELECT status FROM orders WHERE id=?',[$review['id']])==='payment_review','Amount mismatch is not confirmed');

$expired=$new();
$start($expired,'cs_test_expired',239800);
$expiration=$event($expired,'cs_test_expired','pi_test_expired',239800);
$expiration['type']='checkout.session.expired';
$expiration['data']['object']['status']='expired';
$expiration['data']['object']['payment_status']='unpaid';
$expect($deliver($expiration)===204 && $read('SELECT status FROM orders WHERE id=?',[$expired['id']])==='cancelled','Expired checkout releases the order');
$expect((int)$read("SELECT COUNT(*) FROM registrations WHERE order_id=? AND status='cancelled'",[$expired['id']])===2,'Expired checkout releases the seats');
$late=$event($expired,'cs_test_expired','pi_test_expired',239800);
$expect($deliver($late)===204 && $read('SELECT status FROM orders WHERE id=?',[$expired['id']])==='cancelled','Late payment cannot revive seats');
$expect($read('SELECT review_reason FROM stripe_checkouts WHERE order_id=?',[$expired['id']])==='booking_not_available','Late payment flagged for review');
$kinds=[];
$sent=StripePaymentEmails::process($pdo,static function(array $job) use (&$kinds,$expect): string {
    $payload=RegistrationEmail::payload($job);
    $expect(str_starts_with($job['subject'],'[Stripe test] ') && str_contains($job['body'],'No real money was collected'),'Sandbox email must be marked as a test');
    $expect(!isset($payload['attachment']) && $payload['tags']===['haleef-payment'],'Payment notification has no invoice attachment');
    $kinds[]=$job['kind'];
    return 'mock-delivery';
});
$expect($sent===5 && $kinds===['confirmation','customer_review','ops_review','customer_review','ops_review'],'Send one confirmation and two notices per review');
$expect(StripePaymentEmails::process($pdo,static fn()=>throw new RuntimeException('Already sent'))===0,'No immediate mail replay');
echo "Stripe webhook, policy, ledger and email checks passed.\n";

putenv('VAT_CHECKOUT_EDITION_ID=1');
putenv('VAT_CHECKOUT_TAX_CODE=txcd_12345678');
$pdo->exec("UPDATE training_editions SET payment_policy='both',capacity=NULL WHERE id=1");
$pdo->prepare("UPDATE payment_methods SET config_json=? WHERE code='bank_transfer'")
    ->execute([json_encode(['account_name'=>VatCheckout::SELLER,'bank_name'=>'Fixture Bank','iban'=>'HU0000000000'])]);
$billing = ['type'=>'individual','name'=>'Fixture','country'=>'HU','line1'=>'Fixture Street','city'=>'Budapest','postal_code'=>'1011','vat_id'=>''];
$calculation = static fn(string $country, int $tax, string $reason): array => [
    'id'=>'taxcalc_fixture','currency'=>'eur','expires_at'=>time()+3600,'amount_total'=>119900+$tax,
    'customer_details'=>['address'=>['country'=>$country]],
    'tax_amount_exclusive'=>$tax,'tax_amount_inclusive'=>0,
    'tax_breakdown'=>[['amount'=>$tax,'taxability_reason'=>$reason,
        'tax_rate_details'=>['country'=>$country,'tax_type'=>'vat','percentage_decimal'=>'27.0']]],
];
$email = PromoCodes::contactEmail($delegates[0]['email']);
$quote = static fn(array $buyer, callable $verify, callable $calculate): array => VatCheckout::quote(
    $edition(),VatCheckout::billing($buyer),119900,1,'',$email,$verify,$calculate);
$fails = static function (callable $attempt, string $message) use ($expect): void {
    try {
        $attempt();
    } catch (RuntimeException $error) {
        $expect(str_contains($error->getMessage(),$message),'Unexpected rejection: ' . $error->getMessage());
        return;
    }
    throw new LogicException('Expected to reject: ' . $message);
};
$company = array_replace($billing,['type'=>'company','country'=>'DE','vat_id'=>'DE123456789']);
$fails(static fn()=> $quote($company,static fn()=>false,static fn()=>throw new LogicException('Unverified ID reached Stripe')),
    'couldn’t verify');
$reverse = $quote($company,static fn($prefix,$id)=>$prefix==='DE' && $id==='123456789',
    static fn($fields)=>($fields['customer_details']['tax_ids'][0]['value'] ?? '') === 'DE123456789'
        ? $calculation('DE',0,'reverse_charge') : throw new LogicException('Verified ID was not sent'));
$expect($reverse['snapshot']['gross_cents']===119900 && $reverse['snapshot']['treatment']==='reverse_charge','Verified reverse charge');
$fails(static fn()=> $quote($billing,static fn()=>false,static fn()=> $calculation('HU',0,'not_collecting')),VatCheckout::REVIEW);
$domestic = static fn()=> $quote($billing,static fn()=>false,static fn()=> $calculation('HU',32373,'standard_rated'));
$input = ['billing'=>$billing,'delegates'=>[$delegates[0]],'payment_method'=>'bank_transfer'];
$fails(static fn()=> $service->create($edition(),$input),'Review the VAT');
$q = $domestic();
$_SESSION['training_vat_quote'] = $q;
$fails(static fn()=> $service->create($edition(),['billing'=>array_replace($billing,['city'=>'Changed']),'vat_quote'=>$q['token']]+$input),'Review the VAT');
$bank = $service->create($edition(),['vat_quote'=>$q['token']]+$input);
$q = $domestic();
$_SESSION['training_vat_quote'] = $q;
$card = $service->create($edition(),['payment_method'=>'stripe','vat_quote'=>$q['token']]+$input);
$start($card,'cs_test_vat',152273);
$saved = $service->findByPublicToken($bank['public_token']);
$expect($card['total_cents']===152273 && $bank['total_cents']===152273
    && $saved['vat']['vat_cents']===32373 && $saved['payment_instructions']['iban']==='HU0000000000'
    && $saved['invoice_number']===null,'Card and bank use the same reviewed gross; VAT invoices are manual');
echo "VAT quote, review gates and payment parity checks passed.\n";
