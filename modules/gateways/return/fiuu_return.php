<?php

# Same-site bounce: keep the client logged in after paying.
# Fiuu returns the customer to this URL with a cross-site POST from pay.fiuu.com. Modern browsers treat the WHMCS
# session cookie (no SameSite attribute) as SameSite=Lax and do not send it on a cross-site POST, so including
# init.php here starts a NEW empty session and overwrites the client's login cookie: after a successful payment the
# client lands on the login page instead of the paid invoice. On that first POST we therefore do not load WHMCS; we
# re-submit the same fields to this URL from our own origin (a same-site POST, which carries the session cookie) and
# the existing code below then runs unchanged with the client's session. Payment validation is not modified.
# Ref: WHMCS developer docs, Payment Gateways > Callback Files (return the visitor via a same-site navigation).
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && empty($_POST['fiuu_bounced'])) {
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('X-Robots-Tag: noindex');
    $h = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
    $fields = '';
    foreach ($_POST as $k => $v) {
        if (is_array($v)) { continue; }
        $fields .= '<input type="hidden" name="' . $h($k) . '" value="' . $h($v) . '">';
    }
    $action = $h(strtok($_SERVER['REQUEST_URI'] ?? 'fiuu_return.php', '?'));
    echo '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="robots" content="noindex">'
        . '<title>Returning to merchant</title></head>'
        . '<body style="font-family:sans-serif;text-align:center;padding-top:60px">'
        . '<form id="fiuuret" method="post" action="' . $action . '">' . $fields
        . '<input type="hidden" name="fiuu_bounced" value="1">'
        . '<p>Payment received. Returning you to your account&hellip;</p>'
        . '<noscript><button type="submit">Continue</button></noscript>'
        . '</form><script>document.getElementById("fiuuret").submit();</script></body></html>';
    exit;
}
unset($_POST['fiuu_bounced']);

# Required File Includes
include("../../../init.php");
include("../../../includes/functions.php");
include("../../../includes/gatewayfunctions.php");
include("../../../includes/invoicefunctions.php");


global $CONFIG;

$gatewaymodule = "rms"; # Enter your gateway module name here replacing template

$GATEWAY = getGatewayVariables($gatewaymodule);
if (!$GATEWAY["type"]) die("Module Not Activated"); # Checks gateway module is active before accepting callback

# Get Returned Variables

$_POST['treq'] = 1;
$nbcb = $_POST['nbcb'];

 $transid = $_POST['tranID'];
 $orderid = $_POST['orderid'];	
 $status = $_POST['status'];
 $domain = $_POST['domain'];
 $amount = $_POST['amount'];
 $currency = $_POST['currency'];
 $appcode = $_POST['appcode'];
 $paydate = $_POST['paydate'];
 $skey = $_POST['skey'];
 $cust_name = $_POST['cust_name'];
 $cust_email = $_POST['email'];
 $passwd = $GATEWAY['secretkey'];

// Check if the current $skey is the same as the one stored in the session
session_start();
if (isset($_SESSION['prev_skey']) && $_SESSION['prev_skey'] === $skey) {
    die("Duplicate response. Request terminated.");
} else {
    $_SESSION['prev_skey'] = $skey;
}
 
  $key0 = md5($transid.$orderid.$status.$domain.$amount.$currency);
  $key1 = md5($paydate.$domain.$key0.$appcode.$passwd);

  if ( $skey != $key1 ) $status = -1;

  // A Secret Key is required to verify the payment result
  $secretKeyMissing = trim((string) $passwd) == '';
  if ( $secretKeyMissing ) $status = -1;

 $viewinvoice = $CONFIG['SystemURL']."/viewinvoice.php?id=".$orderid;
 $clientarea = $CONFIG['SystemURL']."/clientarea.php?action=invoices";

$invoiceid = checkCbInvoiceID($orderid,$GATEWAY["name"]); # Checks invoice ID is a valid invoice number or ends processing

//checkCbTransID($transid); # Checks transaction number isn't already in the database and ends processing if it does


if ($status=="00") {
    # Successful
    
    $checkResult = select_query("tblaccounts", "COUNT(*)", array("transid" => $transid));
    $checkData = mysql_fetch_array($checkResult);
	
    if ($checkData[0]) {
	header("Location: ".$viewinvoice);
	exit();
    }
    
    // --- BEGIN: Currency and amount check ---
    // Same rule as the other Fiuu plugins: the result must match what the plugin sent.
    // Sent: the invoice balance in the invoice currency, or converted by WHMCS to the
    // gateway's "Convert To For Processing" currency.
    $paidCurrency = strtoupper($currency);

    if ($paidCurrency == "RM") {
        $paidCurrency = "MYR";
    }

    $paidAmount = number_format((float) $amount, 2, '.', '');

    $invoiceResult = select_query("tblinvoices", "userid, total", array("id" => $invoiceid));
    $invoiceData = mysql_fetch_array($invoiceResult);

    $clientResult = select_query("tblclients", "currency", array("id" => $invoiceData['userid']));
    $clientData = mysql_fetch_array($clientResult);
    $invoiceCurrencyId = $clientData['currency'];

    $invoiceCurrencyResult = select_query("tblcurrencies", "code", array("id" => $invoiceCurrencyId));
    $invoiceCurrencyData = mysql_fetch_array($invoiceCurrencyResult);
    $invoiceCurrencyCode = strtoupper($invoiceCurrencyData['code']);

    $paidResult = select_query("tblaccounts", "SUM(amountin), SUM(amountout)", array("invoiceid" => $invoiceid));
    $paidData = mysql_fetch_array($paidResult);
    $balance = round($invoiceData['total'] - $paidData[0] + $paidData[1], 2);

    if ($invoiceCurrencyCode == $paidCurrency) {
        // Sent in the invoice currency: the amount must match exactly
        $expectedCurrency = $invoiceCurrencyCode;
        $expectedAmount = number_format($balance, 2, '.', '');
        $allowance = 0;
    } else {
        $convertToResult = select_query("tblcurrencies", "id, code", array("id" => $GATEWAY['convertto']));
        $convertToData = mysql_fetch_array($convertToResult);
        $convertToCode = $convertToData ? strtoupper($convertToData['code']) : '';

        if ($convertToCode != $paidCurrency) {
            // A currency the plugin never sent: do not record a payment
            logTransaction($GATEWAY["name"], $_POST, "Unsuccessful - currency mismatch (expected ".$invoiceCurrencyCode.($convertToCode ? " or ".$convertToCode : "").", received ".$paidCurrency.")");
            header('Location: '.$viewinvoice);
            exit();
        }

        // Sent in the "Convert To For Processing" currency: allow 1% for exchange rate rounding
        $expectedCurrency = $convertToCode;
        $expectedAmount = number_format(convertCurrency($balance, $invoiceCurrencyId, $convertToData['id']), 2, '.', '');
        $allowance = $expectedAmount * 0.01;
    }

    $difference = abs($paidAmount - $expectedAmount);

    if ($difference > $allowance + 0.001) {
        // Paid amount does not match the invoice balance: do not record a payment
        logTransaction($GATEWAY["name"], $_POST, "Unsuccessful - amount mismatch (expected ".$expectedCurrency." ".$expectedAmount.", received ".$paidCurrency." ".$paidAmount.")");
        header('Location: '.$viewinvoice);
        exit();
    }

    // Result matches what was sent: record the invoice balance, in the invoice currency
    $paymentAmount = $balance;
    // --- END: Currency and amount check ---
    
    // Initialize $fee explicitly to prevent PHP uninitialized variable warnings 
    $fee = 0;
    addInvoicePayment($invoiceid, $transid, $paymentAmount, $fee, $gatewaymodule);
    logTransaction($GATEWAY["name"], $_POST, "Successful");
    header('Location: '.$viewinvoice);
	
		
} else {
	# Unsuccessful
    logTransaction($GATEWAY["name"],$_POST,$secretKeyMissing ? "Unsuccessful - Secret Key is not set" : "Unsuccessful");
    header('Location: '.$clientarea);
}

?>
