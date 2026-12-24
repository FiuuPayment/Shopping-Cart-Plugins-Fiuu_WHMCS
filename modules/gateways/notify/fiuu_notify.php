<?php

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
 
 if($nbcb == 2)
{
	$_POST['treq'] = 1; 
}
else
{
	foreach ($_POST as $k => $v) 
	{
	    $postData[] = $k . "=" . $v;
	}
	$postdata =implode("&",$postData);
	$url	="https://pay.fiuu.com/RMS/API/chkstat/returnipn.php";
	$ch 	=curl_init();
	curl_setopt($ch, CURLOPT_POST , 1 );
	curl_setopt($ch, CURLOPT_POSTFIELDS , $postdata );
	curl_setopt($ch, CURLOPT_URL , $url );
	curl_setopt($ch, CURLOPT_HEADER , 1 );
	curl_setopt($ch, CURLINFO_HEADER_OUT , TRUE );
	curl_setopt($ch, CURLOPT_RETURNTRANSFER , 1 );
	curl_setopt($ch, CURLOPT_SSL_VERIFYPEER , FALSE);
	$result = curl_exec( $ch );
	curl_close( $ch );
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
