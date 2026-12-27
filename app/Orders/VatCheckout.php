<?php
declare(strict_types=1);

namespace Haleef\Orders;

use Haleef\Payments\StripeApi;
use Haleef\Support\Env;
use RuntimeException;

final class VatCheckout
{
    public const SELLER = 'Halef Global Kft.';
    public const REVIEW = 'We couldn’t confirm VAT for this booking. Request an invoice review before paying.';
    private const EU = ['AT','BE','BG','HR','CY','CZ','DK','EE','FI','FR','DE','GR','HU','IE','IT','LV','LT','LU','MT','NL','PL','PT','RO','SK','SI','ES','SE'];

    public static function applies(array $edition): bool
    {
        $id = filter_var(Env::get('VAT_CHECKOUT_EDITION_ID',''), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        return $id !== false && $id === (int)$edition['id'];
    }

    public static function allowsBankTransfer(): bool
    {
        return StripeApi::mode() === 'live' || in_array(Env::get('APP_ENV'),['local','test','staging'],true);
    }

    public static function billing(array $input): array
    {
        $billing = [];
        foreach (['type'=>12,'name'=>160,'country'=>2,'line1'=>160,'city'=>100,'postal_code'=>20,'vat_id'=>40] as $field=>$limit) {
            $value = is_string($input[$field] ?? null) ? trim($input[$field]) : '';
            if (!preg_match('//u',$value) || mb_strlen($value) > $limit || preg_match('/[\x00-\x1F\x7F]/',$value)) {
                throw new RuntimeException('Check the length and format of your billing details.');
            }
            $billing[$field] = $value;
        }
        $billing['country'] = strtoupper($billing['country']);
        if (!in_array($billing['type'],['individual','company'],true) ||
            !preg_match('/\A[A-Z]{2}\z/',$billing['country']) ||
            in_array('',[$billing['name'],$billing['line1'],$billing['city'],$billing['postal_code']],true)) {
            throw new RuntimeException('Select who is paying and enter the full billing address.');
        }
        $billing['vat_id'] = $billing['type'] === 'company'
            ? strtoupper(str_replace([' ','-'],'',$billing['vat_id'])) : '';
        return $billing;
    }

    private static function fingerprint(array $edition, array $billing, int $net, int $quantity, string $promo, string $email): string
    {
        return hash('sha256',json_encode([(int)$edition['id'],$edition['delivery_mode'],$edition['currency'],
            (string)$edition['price'],$billing,$net,$quantity,$promo,$email,
            Env::get('VAT_CHECKOUT_TAX_CODE'),StripeApi::mode()],JSON_THROW_ON_ERROR));
    }

    public static function quote(array $edition, array $billing, int $net, int $quantity, string $promo, string $email,
        ?callable $verify = null, ?callable $calculate = null): array
    {
        $taxCode = Env::get('VAT_CHECKOUT_TAX_CODE','') ?? '';
        $country = $billing['country'];
        if (($edition['delivery_mode'] ?? '') !== 'online' || $edition['currency'] !== 'EUR' ||
            !preg_match('/\Atxcd_[0-9]{8}\z/',$taxCode) || $net < 1 || $net > 99999999 ||
            !in_array($country,self::EU,true)) {
            throw new RuntimeException(self::REVIEW);
        }

        $treatment = 'vat';
        $vatId = $billing['vat_id'];
        $verifiedAt = null;
        $customer = ['address'=>array_intersect_key($billing,array_flip(['line1','city','postal_code','country'])),
            'address_source'=>'billing'];
        if ($billing['type'] === 'company') {
            $prefix = $country === 'GR' ? 'EL' : $country;
            if ($vatId !== '' && !preg_match('/\A' . $prefix . '[0-9A-Z]{2,14}\z/',$vatId)) {
                throw new RuntimeException('Enter the EU VAT number with the correct country prefix, or request an invoice review.');
            }
            if ($country !== 'HU') {
                if ($vatId === '' || !($verify ?? [self::class,'verifyVies'])($prefix,substr($vatId,2))) {
                    throw new RuntimeException('We couldn’t verify the business VAT number. Check the number or request an invoice review.');
                }
                $verifiedAt = gmdate('c');
                $customer['tax_ids'] = [['type'=>'eu_vat','value'=>$vatId]];
                $treatment = 'reverse_charge';
            }
        }
        try {
            $result = ($calculate ?? static fn(array $fields): array => StripeApi::request('/tax/calculations',$fields))([
                'currency'=>'eur','customer_details'=>$customer,
                'line_items'=>[['amount'=>$net,'reference'=>'training-' . (int)$edition['id'],'tax_behavior'=>'exclusive','tax_code'=>$taxCode]],
            ]);
        } catch (RuntimeException $ex) {
            throw new RuntimeException(self::REVIEW,0,$ex);
        }
        $tax = self::confirmedTax($result,$net,$country,$treatment);
        return [
            'token'=>bin2hex(random_bytes(24)),
            'fingerprint'=>self::fingerprint($edition,$billing,$net,$quantity,$promo,$email),
            'expires'=>min(time()+900,$result['expires_at']),
            'snapshot'=>['seller'=>self::SELLER,'billing'=>$billing,'currency'=>'EUR','net_cents'=>$net,
                'vat_cents'=>$tax,'gross_cents'=>$net+$tax,'treatment'=>$treatment,'tax_code'=>$taxCode,
                'rate_percent'=>$tax > 0 ? reset($result['tax_breakdown'])['tax_rate_details']['percentage_decimal'] : null,
                'calculation_id'=>$result['id'],'mode'=>StripeApi::mode(),'vat_verified_at'=>$verifiedAt],
        ];
    }

    private static function confirmedTax(array $result, int $net, string $country, string $treatment): int
    {
        $tax = $result['tax_amount_exclusive'] ?? null;
        $rows = $result['tax_breakdown'] ?? [];
        if (!is_int($tax) || $tax < 0 || $tax > 99999999 || ($result['amount_total'] ?? null) !== $net+$tax ||
            ($result['currency'] ?? null) !== 'eur' || ($result['tax_amount_inclusive'] ?? null) !== 0 ||
            !is_string($result['id'] ?? null) || !preg_match('/\Ataxcalc_[A-Za-z0-9_]+\z/',$result['id']) ||
            !is_int($result['expires_at'] ?? null) || $result['expires_at'] <= time() ||
            ($result['customer_details']['address']['country'] ?? null) !== $country ||
            !is_array($rows) || count($rows) !== 1 || !is_array($row = reset($rows)) ||
            ($row['amount'] ?? null) !== $tax ||
            ($treatment === 'reverse_charge'
                ? $tax !== 0 || ($row['taxability_reason'] ?? null) !== 'reverse_charge'
                : $tax === 0 || ($row['taxability_reason'] ?? null) !== 'standard_rated'
                    || ($row['tax_rate_details']['country'] ?? null) !== $country
                    || ($row['tax_rate_details']['tax_type'] ?? null) !== 'vat'
                    || !is_numeric($row['tax_rate_details']['percentage_decimal'] ?? null))) {
            throw new RuntimeException(self::REVIEW);
        }
        return $tax;
    }

    public static function confirmed(?array $quote, mixed $token, array $edition, array $billing, int $net, int $quantity, string $promo, string $email): array
    {
        if (!$quote || !is_string($token) || !hash_equals($quote['token'],$token) || $quote['expires'] <= time() ||
            !hash_equals($quote['fingerprint'],self::fingerprint($edition,$billing,$net,$quantity,$promo,$email))) {
            throw new RuntimeException('Your billing details or booking changed, or the quote expired. Review the VAT and total again before paying.');
        }
        return $quote['snapshot'];
    }

    public static function verifyVies(string $prefix, string $number): bool
    {
        if (!function_exists('curl_init')) return false;
        $curl = curl_init('https://ec.europa.eu/taxation_customs/vies/rest-api/check-vat-number');
        if (!$curl) return false;
        try {
            curl_setopt_array($curl,[CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,
                CURLOPT_CONNECTTIMEOUT=>3,CURLOPT_TIMEOUT=>6,CURLOPT_HTTPHEADER=>['Content-Type: application/json','Accept: application/json'],
                CURLOPT_POSTFIELDS=>json_encode(['countryCode'=>$prefix,'vatNumber'=>$number],JSON_THROW_ON_ERROR)]);
            $raw = curl_exec($curl);
            $data = is_string($raw) && (int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE) === 200 ? json_decode($raw,true) : null;
            return ($data['valid'] ?? null) === true && ($data['countryCode'] ?? null) === $prefix &&
                ($data['vatNumber'] ?? null) === $number;
        } finally {
            curl_close($curl);
        }
    }
}
