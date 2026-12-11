<?php
/* GET checkout.php?amount=7.50&lang=el
   Δημιουργεί σελίδα πληρωμής Stripe (Checkout Session) για ΜΗΝΙΑΙΑ συνδρομή με ποσό που διαλέγει
   ο υποστηρικτής, και τον στέλνει εκεί (303). Τα σταθερά ποσά (5/10/20) πηγαίνουν στα Payment Links.
   Χρειάζεται το restricted key να έχει και "Checkout Sessions: Write". */
declare(strict_types=1);
require __DIR__ . '/_lib.php';

header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');

$config = sa_config();
$lang = (($_GET['lang'] ?? $_POST['lang'] ?? 'el') === 'en') ? 'en' : 'el';
$min = (float) ($config['custom_min'] ?? 2);
$max = (float) ($config['custom_max'] ?? 1000);
$backUrl = 'https://veganlife.gr/35' . ($lang === 'el' ? '?lang=el' : '?lang=en');

function sa_checkout_fail(string $lang, string $backUrl, int $status, string $el, string $en): never {
  http_response_code($status);
  header('Content-Type: text/html; charset=utf-8');
  $title = $lang === 'el' ? 'Κάτι δεν πήγε καλά' : 'Something went wrong';
  $text = $lang === 'el' ? $el : $en;
  $back = $lang === 'el' ? 'Επιστροφή στη σελίδα' : 'Back to the page';
  echo '<!DOCTYPE html><html lang="' . $lang . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>' . $title . '</title>'
    . '<style>body{margin:0;font:17px/1.6 system-ui,sans-serif;background:#F7F5EF;color:#1E2421;display:grid;place-items:center;min-height:100vh;padding:20px}main{max-width:520px;background:#fff;border-radius:20px;padding:32px}h1{color:#0B4F43;font-size:1.6rem;margin:0 0 12px}a{display:inline-block;margin-top:20px;background:#0B4F43;color:#fff;padding:12px 20px;border-radius:10px;text-decoration:none;font-weight:600}</style></head>'
    . '<body><main><h1>' . $title . '</h1><p>' . htmlspecialchars($text) . '</p><a href="' . htmlspecialchars($backUrl) . '">' . $back . '</a></main></body></html>';
  exit;
}

/* 1. Ποσό: δεκτά "7", "7.5", "7,50". */
$raw = str_replace(',', '.', trim((string) ($_GET['amount'] ?? $_POST['amount'] ?? '')));
if (!preg_match('/^\d{1,4}(\.\d{1,2})?$/', $raw) || (float) $raw < $min || (float) $raw > $max) {
  $minText = rtrim(rtrim(number_format($min, 2, ',', ''), '0'), ',');
  $maxText = number_format($max, 0, ',', '.');
  sa_checkout_fail($lang, $backUrl, 400,
    "Το μηνιαίο ποσό πρέπει να είναι από €$minText έως €$maxText.",
    "The monthly amount must be between €$minText and €$maxText.");
}
$cents = (int) round((float) $raw * 100);

/* 2. Απλό όριο: έως 20 σελίδες πληρωμής την ώρα ανά IP. */
$ipKey = hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . date('YmdH'));
$rateFile = sa_data_dir() . '/checkout-rate.json';
$rate = is_file($rateFile) ? (json_decode((string) file_get_contents($rateFile), true) ?: []) : [];
$hour = date('YmdH');
if (($rate['hour'] ?? '') !== $hour) $rate = ['hour' => $hour, 'ips' => []];
$rate['ips'][$ipKey] = (int) ($rate['ips'][$ipKey] ?? 0) + 1;
@file_put_contents($rateFile, json_encode($rate), LOCK_EX);
if ($rate['ips'][$ipKey] > 20) {
  sa_checkout_fail($lang, $backUrl, 429, 'Πολλές προσπάθειες. Δοκιμάστε ξανά σε λίγο.', 'Too many attempts. Please try again shortly.');
}

/* 3. Checkout Session στο Stripe: μηνιαία συνδρομή, ίδια πεδία συναίνεσης/κινητού με τα Payment Links. */
$params = [
  'mode' => 'subscription',
  'locale' => $lang,
  'line_items[0][quantity]' => 1,
  'line_items[0][price_data][currency]' => 'eur',
  'line_items[0][price_data][unit_amount]' => $cents,
  'line_items[0][price_data][recurring][interval]' => 'month',
  'line_items[0][price_data][product_data][name]' => $lang === 'el'
    ? 'Μηνιαία στήριξη Vegan Life · Γίνε ένας από τους 35'
    : 'Monthly support for Vegan Life · Become one of the 35',
  'success_url' => 'https://35.veganlife.gr/thanks.html?lang=' . $lang,
  'cancel_url' => $backUrl,
  'billing_address_collection' => 'auto',
  'custom_fields[0][key]' => 'updates',
  'custom_fields[0][type]' => 'dropdown',
  'custom_fields[0][label][type]' => 'custom',
  'custom_fields[0][label][custom]' => 'Νέα από τη Vegan Life / Updates?',
  'custom_fields[0][dropdown][options][0][label]' => 'Ναι / Yes',
  'custom_fields[0][dropdown][options][0][value]' => 'yes',
  'custom_fields[0][dropdown][options][1][label]' => 'Όχι / No',
  'custom_fields[0][dropdown][options][1][value]' => 'no',
  'custom_fields[1][key]' => 'mobile',
  'custom_fields[1][type]' => 'text',
  'custom_fields[1][label][type]' => 'custom',
  'custom_fields[1][label][custom]' => 'Κινητό (προαιρετικό) / Mobile',
  'custom_fields[1][optional]' => 'true',
  'metadata[source]' => 'veganlife-35-custom-amount',
  'subscription_data[metadata][source]' => 'veganlife-35-custom-amount',
];
[$status, $session, $error] = sa_stripe_post('/v1/checkout/sessions', $params);
if ($status !== 200 || empty($session['url'])) {
  sa_log("checkout create failed for $cents cents: HTTP $status $error");
  sa_checkout_fail($lang, $backUrl, 502,
    'Δεν ήταν δυνατό να ανοίξει η σελίδα πληρωμής αυτή τη στιγμή. Μπορείτε να επιλέξετε ένα από τα σταθερά ποσά ή να δοκιμάσετε ξανά σε λίγο.',
    'The payment page could not be opened right now. You can choose one of the fixed amounts or try again shortly.');
}
sa_log("checkout created: $cents cents ($lang)");
header('Location: ' . $session['url'], true, 303);
