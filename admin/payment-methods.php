<?php
declare(strict_types=1);

require dirname(__DIR__) . '/includes/config.php';

use Haleef\Admin\AdminAuth;
use Haleef\Orders\RegistrationEmail;
use Haleef\Payments\StripeApi;
use Haleef\Support\Csrf;
use Haleef\Support\Database;
use Haleef\Support\Flash;

$adminUser = AdminAuth::requireUser();
$pdo = Database::connection();
$statement = $pdo->query("SELECT pm.* FROM payment_methods pm INNER JOIN brands b ON b.id=pm.brand_id WHERE b.code='haleef-learning' AND pm.code='bank_transfer' LIMIT 1");
$method = $statement->fetch();
if (!$method) { throw new RuntimeException('Bank transfer payment method is missing. Run the database migrations.'); }
$stripeQuery = $pdo->prepare("SELECT * FROM payment_methods WHERE brand_id=? AND code='stripe'");
$stripeQuery->execute([$method['brand_id']]);
$stripe = $stripeQuery->fetch();
$stripeReady = StripeApi::configured() && RegistrationEmail::configured();
$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        Csrf::verify($_POST['_csrf'] ?? null);
        if (($_POST['method'] ?? '') === 'stripe') {
            if (!$stripe) throw new RuntimeException('Run the payment migrations first.');
            if (isset($_POST['enabled']) && !$stripeReady) {
                throw new RuntimeException('Configure Stripe and the payment email sender on the server before enabling card checkout.');
            }
            $pdo->prepare('UPDATE payment_methods SET enabled=? WHERE id=?')->execute([isset($_POST['enabled']) ? 1 : 0,$stripe['id']]);
            Flash::set('success','Stripe settings updated.');
            header('Location: /admin/payment-methods',true,303);
            exit;
        }
        $config = ['account_name'=>trim((string)($_POST['account_name']??'')),'bank_name'=>trim((string)($_POST['bank_name']??'')),'iban'=>trim((string)($_POST['iban']??'')),'swift'=>trim((string)($_POST['swift']??'')),'payment_due_days'=>max(1,(int)($_POST['payment_due_days']??3)),'instructions'=>trim((string)($_POST['instructions']??''))];
        if (isset($_POST['enabled']) && ($config['account_name'] === '' || $config['bank_name'] === '' || $config['iban'] === '')) {
            throw new RuntimeException('Account name, bank name and IBAN are required before bank transfer can be enabled.');
        }
        $update = $pdo->prepare('UPDATE payment_methods SET enabled=?, label=?, config_json=? WHERE id=?');
        $update->execute([isset($_POST['enabled'])?1:0,trim((string)($_POST['label']??''))?:'Bank transfer',json_encode($config,JSON_THROW_ON_ERROR),(int)$method['id']]);
        Flash::set('success','Bank transfer settings updated.');
        header('Location: /admin/payment-methods'); exit;
    } catch(Throwable $exception) { $error=$exception->getMessage(); }
}
$config=json_decode((string)$method['config_json'],true)?:[];
$adminPageTitle='Payment methods';
require __DIR__.'/_header.php';
?>
<?php if($error): ?><div class="admin-alert admin-alert-error"><?= e($error) ?></div><?php endif; ?>
<section class="admin-panel admin-form-panel admin-narrow"><span>Payment adapter</span><h2>Bank transfer</h2><p>Bank transfers are manually verified in Orders.</p><form method="post"><?= Csrf::field() ?><label class="check-label"><input type="checkbox" name="enabled" value="1" <?= $method['enabled']?'checked':'' ?>> Accept bank-transfer registrations</label><label>Customer-facing label<input name="label" value="<?= e($method['label']) ?>" required></label><label>Account name<input name="account_name" value="<?= e((string)($config['account_name']??'')) ?>"></label><label>Bank name<input name="bank_name" value="<?= e((string)($config['bank_name']??'')) ?>"></label><label>IBAN<input name="iban" value="<?= e((string)($config['iban']??'')) ?>"></label><label>SWIFT / BIC<input name="swift" value="<?= e((string)($config['swift']??'')) ?>"></label><label>Payment due after registration (days)<input type="number" name="payment_due_days" min="1" max="30" value="<?= e((string)($config['payment_due_days']??3)) ?>"></label><label>Customer instructions<textarea name="instructions" rows="4"><?= e((string)($config['instructions']??'')) ?></textarea></label><button type="submit">Save payment settings</button></form></section>
<section class="admin-panel admin-form-panel admin-narrow">
    <span>Payment adapter</span><h2>Stripe Checkout</h2>
    <p>Mode: <strong><?= e(StripeApi::mode() ?? 'Invalid') ?></strong> · <?= $stripeReady ? 'Server configuration present' : 'Server keys or email sender missing' ?>.</p>
    <?php if ($testEdition = StripeApi::productionTestEditionId()): ?>
        <p><strong>Production sandbox:</strong> Stripe is available only to signed-in admins on edition #<?= $testEdition ?>. No real money is collected.</p>
    <?php endif; ?>
    <p>Configure the keys on the server. The card form is hosted by Stripe; Haleef does not store card details.</p>
    <form method="post"><?= Csrf::field() ?><input type="hidden" name="method" value="stripe">
        <label class="check-label"><input type="checkbox" name="enabled" value="1" <?= !empty($stripe['enabled']) ? 'checked' : '' ?>> Accept new card registrations</label>
        <button type="submit">Save Stripe settings</button>
    </form>
</section>
<?php require __DIR__.'/_footer.php'; ?>

