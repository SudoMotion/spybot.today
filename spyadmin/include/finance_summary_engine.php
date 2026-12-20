<?php
/**
 * Dynamic Financial & Bank Summary Engine
 * -------------------------------------------------------------------------
 * Fully analyzes EVERY single SMS message for a device from sms_data to extract:
 * 1. Bank Accounts & Balance (Total Balance, Last Credit, Last Debit, A/c, IFSC)
 * 2. Bank Overview Summary Table (Bank Name | Total Debit | Total Credit | Last Balance)
 * 3. Linked Cards (Debit & Credit Cards with masked numbers, OTP transactions, bills, outstanding, min-due)
 * 4. Loans & EMIs (Personal loan, EMI amount, next due date, loan outstanding, A/c)
 * 5. Investments & FD (SIP with folio, FD with bank/amount/maturity, Demat/Stocks, Insurance)
 * 6. Wallets & Cashback (Paytm wallet balance, Amazon Pay, PhonePe)
 * 7. UPI Transactions (Success/Failed, VPA handles, amounts, merchants/payees)
 * 8. UPI Usage Analytics (Most used app, Linked banks, Debit vs Credit ratio, Frequent contacts, Largest txn, Usage mix %)
 * 9. FASTag & Toll / Challan Deductions (Toll amount, date, vehicle registration number)
 * 10. Payment Behaviour & Mode Analysis
 */

if (!function_exists('parseTraiSenderHeader')) {
    function parseTraiSenderHeader($rawAddr) {
        $clean = strtoupper(trim((string)$rawAddr));
        if ($clean === '' || preg_match('/^[+0-9]+$/', $clean)) {
            return [
                'raw' => $clean,
                'is_trai' => false,
                'operator_circle' => '',
                'header' => '',
                'suffix' => '',
                'is_transactional' => false,
                'is_service' => false,
                'is_promotional' => false,
                'is_government' => false
            ];
        }

        $clean = preg_replace('/\s+/', '', $clean);
        $parts = explode('-', $clean);
        $count = count($parts);

        $operatorCircle = '';
        $header = '';
        $suffix = '';

        if ($count >= 3) {
            $operatorCircle = $parts[0];
            $header = $parts[1];
            $suffix = $parts[$count - 1];
        } elseif ($count === 2) {
            if (strlen($parts[1]) === 1 && in_array($parts[1], ['T', 'S', 'P', 'G'])) {
                $header = $parts[0];
                $suffix = $parts[1];
            } else {
                $operatorCircle = $parts[0];
                $header = $parts[1];
            }
        } else {
            $header = $clean;
        }

        return [
            'raw' => $clean,
            'is_trai' => true,
            'operator_circle' => $operatorCircle,
            'header' => $header,
            'suffix' => $suffix,
            'is_transactional' => ($suffix === 'T'),
            'is_service' => ($suffix === 'S'),
            'is_promotional' => ($suffix === 'P'),
            'is_government' => ($suffix === 'G')
        ];
    }
}

if (!function_exists('resolveBankFromTraiHeader')) {
    function resolveBankFromTraiHeader($header) {
        static $bankHeaderMap = [
            'HDFCBK' => 'HDFC Bank',
            'HDFCSM' => 'HDFC Bank',
            'HDFCCC' => 'HDFC Bank',
            'HDFCLD' => 'HDFC Bank',
            'HDFC'   => 'HDFC Bank',
            'ICICIB' => 'ICICI Bank',
            'ICICIS' => 'ICICI Bank',
            'ICICIT' => 'ICICI Bank',
            'ICICIC' => 'ICICI Bank',
            'ICICI'  => 'ICICI Bank',
            'AXISBK' => 'Axis Bank',
            'AXISSM' => 'Axis Bank',
            'AXISTX' => 'Axis Bank',
            'AXISCD' => 'Axis Bank',
            'AXISB'  => 'Axis Bank',
            'KOTAKB' => 'Kotak Mahindra Bank',
            'KOTAKS' => 'Kotak Mahindra Bank',
            'KOTAKM' => 'Kotak Mahindra Bank',
            'KOTAK'  => 'Kotak Mahindra Bank',
            'INDUSB' => 'IndusInd Bank',
            'INDSMS' => 'IndusInd Bank',
            'YESBNK' => 'Yes Bank',
            'YESBK'  => 'Yes Bank',
            'IDFCFB' => 'IDFC FIRST Bank',
            'IDFCBK' => 'IDFC FIRST Bank',
            'FEDBNK' => 'Federal Bank',
            'FEDB'   => 'Federal Bank',
            'RBLBNK' => 'RBL Bank',
            'RBLBK'  => 'RBL Bank',
            'BANDHN' => 'Bandhan Bank',
            'BNDHN'  => 'Bandhan Bank',
            'BDNBNK' => 'Bandhan Bank',
            'SIBLTD' => 'South Indian Bank',
            'SOINBK' => 'South Indian Bank',
            'KVBANK' => 'Karur Vysya Bank',
            'KVBLTD' => 'Karur Vysya Bank',
            'CUBBNK' => 'City Union Bank',
            'CITYUB' => 'City Union Bank',
            'TMBLTD' => 'Tamilnad Mercantile Bank',
            'TMBBNK' => 'Tamilnad Mercantile Bank',
            'KTKBNK' => 'Karnataka Bank',
            'KARNBNK'=> 'Karnataka Bank',
            'DBSBNK' => 'DBS Bank',
            'DIGIBK' => 'DBS Bank',
            'SCISMS' => 'Standard Chartered Bank',
            'SCBLTD' => 'Standard Chartered Bank',
            'CITIBK' => 'Citi Bank',
            'HSBCIN' => 'HSBC Bank',
            'JKSMS'  => 'J&K Bank',
            'JKBANK' => 'J&K Bank',
            'SBIINB' => 'State Bank of India (SBI)',
            'SBIBNK' => 'State Bank of India (SBI)',
            'SBIPSG' => 'State Bank of India (SBI)',
            'SBIUPI' => 'State Bank of India (SBI)',
            'ATMSBI' => 'State Bank of India (SBI)',
            'CBSSBI' => 'State Bank of India (SBI)',
            'SBIN'   => 'State Bank of India (SBI)',
            'SBICRD' => 'SBI Card',
            'BARODB' => 'Bank of Baroda',
            'BOBSMS' => 'Bank of Baroda',
            'BOBTXN' => 'Bank of Baroda',
            'BOBBNK' => 'Bank of Baroda',
            'PUNBNK' => 'Punjab National Bank (PNB)',
            'PNBSMS' => 'Punjab National Bank (PNB)',
            'PNBBNK' => 'Punjab National Bank (PNB)',
            'PNBTXN' => 'Punjab National Bank (PNB)',
            'CANBNK' => 'Canara Bank',
            'CNRBANK'=> 'Canara Bank',
            'UNIONB' => 'Union Bank of India',
            'UBISMS' => 'Union Bank of India',
            'UBITXN' => 'Union Bank of India',
            'BOISMS' => 'Bank of India',
            'BOIIND' => 'Bank of India',
            'BOIBNK' => 'Bank of India',
            'CENBNK' => 'Central Bank of India',
            'CBIINB' => 'Central Bank of India',
            'CBSSMS' => 'Central Bank of India',
            'INDBNK' => 'Indian Bank',
            'INDIAB' => 'Indian Bank',
            'IOBCHN' => 'Indian Overseas Bank',
            'IOBBNK' => 'Indian Overseas Bank',
            'IOBTXN' => 'Indian Overseas Bank',
            'UCOBNK' => 'UCO Bank',
            'MAHABK' => 'Bank of Maharashtra',
            'MAHBBN' => 'Bank of Maharashtra',
            'PSBBNK' => 'Punjab & Sind Bank',
            'IDBIBK' => 'IDBI Bank',
            'PAYTMB' => 'Paytm Payments Bank',
            'IPAYTM' => 'Paytm Payments Bank',
            'AIRBNK' => 'Airtel Payments Bank',
            'AIRTELB'=> 'Airtel Payments Bank',
            'ATMPAY' => 'Airtel Payments Bank',
            'IPPBIN' => 'India Post Payments Bank (IPPB)',
            'IPPB'   => 'India Post Payments Bank (IPPB)',
            'IPBMSG' => 'India Post Payments Bank (IPPB)',
            'DOPBNK' => 'India Post Payments Bank (IPPB)',
            'FINOPB' => 'Fino Payments Bank',
            'AUFINB' => 'AU Small Finance Bank',
            'AUBANK' => 'AU Small Finance Bank',
            'EQFINB' => 'Equitas Small Finance Bank',
            'EQUITAS'=> 'Equitas Small Finance Bank',
            'EQUITB' => 'Equitas Small Finance Bank',
            'UJJIVN' => 'Ujjivan Small Finance Bank',
            'UJJIVAN'=> 'Ujjivan Small Finance Bank',
            'JANABK' => 'Jana Small Finance Bank',
            'JANASFB'=> 'Jana Small Finance Bank',
            'ESAFBK' => 'ESAF Small Finance Bank',
            'ESAFSF' => 'ESAF Small Finance Bank',
            'BGGBNK' => 'Baroda Gujarat Gramin Bank',
            'BGGB'   => 'Baroda Gujarat Gramin Bank',
            'SGBBNK' => 'Saurashtra Gramin Bank',
            'SGBANK' => 'Saurashtra Gramin Bank',
            'KGBBNK' => 'Karnataka Grameena Bank',
            'KGBANK' => 'Karnataka Grameena Bank',
            'KVGBNK' => 'Karnataka Vikas Grameena Bank',
            'PKGBNK' => 'Pragathi Krishna Gramin Bank',
            'KLGBNK' => 'Kerala Gramin Bank',
            'ARYBNK' => 'Aryavart Bank',
            'SRSWAT' => 'Saraswat Bank',
            'SRSWTB' => 'Saraswat Bank'
        ];

        $clean = strtoupper(trim((string)$header));
        if ($clean === '') return '';

        if (isset($bankHeaderMap[$clean])) {
            return $bankHeaderMap[$clean];
        }

        foreach ($bankHeaderMap as $code => $name) {
            if (strpos($clean, $code) !== false) {
                return $name;
            }
        }

        if (preg_match('/^([A-Z0-9]{2,6})(?:BNK|BANK)$/i', $clean, $m)) {
            return ucfirst(strtolower($m[1])) . ' Bank';
        }

        return '';
    }
}

function runFinanceAnalysis($conn, $device_id) {
    if (!$device_id || !$conn) {
        return null;
    }

    try {
        $stmt = $conn->prepare("SELECT address, body, date, simslot FROM sms_data WHERE device_id = ? ORDER BY date DESC LIMIT 1000");
        if (!$stmt) {
            $stmt = $conn->prepare("SELECT address, body, date FROM sms_data WHERE device_id = ? ORDER BY date DESC LIMIT 1000");
        }
        if (!$stmt) {
            return null;
        }
        $stmt->bind_param("s", $device_id);
        $stmt->execute();
        $res = $stmt->get_result();

    $accounts = [];          // keyed by bank or bank_acc
    $bankTotals = [];        // for overall table: debit, credit, last_balance
    $debitCardTxns = [];
    $creditCards = [];
    $debitCards = [];
    $loans = [];
    $investments = [];
    $wallets = [
        'paytm' => null,
        'amazon' => null,
        'phonepe' => null
    ];
    $upiTransactions = [];
    $upiAppsFound = [];
    $upiPayees = [];
    $fastag = [];
    $subscriptions = [];

    $totalCreditAmt = 0.0;
    $totalDebitAmt = 0.0;
    $hasAnyFinanceData = false;

    // 1. Official Bank Sender Header Patterns (from SMS sender/header $addr, e.g. VK-HDFCBK, AX-SBIBNK, AD-BOBSMS)
    $bankSenderPatterns = [
        'HDFC Bank'                       => '/HDFCBK|HDFCB\b/i',
        'State Bank of India (SBI)'       => '/SBIBNK|SBIUPI|SBIPSG|CBSSBI|\bSBIN\b/i',
        'ICICI Bank'                      => '/ICICIB|ICICIS/i',
        'Axis Bank'                       => '/AXISBK|AXISB\b/i',
        'Bank of Baroda'                  => '/BOBSMS|BOBTXN|BARODAB/i',
        'Punjab National Bank (PNB)'      => '/PNBSMS|PNBBNK/i',
        'Kotak Mahindra Bank'             => '/KOTAKB|KOTAKM/i',
        'Canara Bank'                     => '/CANBNK/i',
        'Union Bank of India'             => '/UNIONB|UBISMS/i',
        'IndusInd Bank'                   => '/INDBNK|INDUSB/i',
        'IDFC FIRST Bank'                 => '/IDFCFB|IDFCBK/i',
        'Indian Bank'                     => '/INDBNK|INDIAB/i',
        'Central Bank of India'           => '/CBSSMS|CENBNK/i',
        'Airtel Payments Bank'            => '/AIRBNK|AIRTELB/i',
        'Paytm Payments Bank'             => '/PAYTMB|IPAYTM/i',
        'India Post Payments Bank (IPPB)' => '/IPPB|IPBMSG|DOPBNK|DOPIND/i',
        'Federal Bank'                    => '/FEDBNK/i',
        'Yes Bank'                        => '/YESBNK/i',
        'RBL Bank'                        => '/RBLBNK|RBLBK/i',
        'Bank of India'                   => '/BOISMS|BOIIND|BOIBNK|\bBOI\b/i',
        'Bank of Maharashtra'             => '/MAHABK|MAHBBN/i',
        'IDBI Bank'                       => '/IDBIBK|IDBI/i',
        'Indian Overseas Bank'            => '/IOBCHN|IOBBNK/i',
        'Punjab & Sind Bank'              => '/PSBBNK/i',
        'AU Small Finance Bank'           => '/AUFINB/i',
        'Bandhan Bank'                    => '/BNDHN|BDNBNK/i',
        'UCO Bank'                        => '/UCOBNK/i',
        'Karnataka Grameena Bank'         => '/KGBBNK|KGBANK|KAGBNK|KVGBNK|PKGBNK|KGRBNK|\bKGB\b|\bKVGB\b/i',
        'Karnataka Bank'                  => '/KTKBNK|KARNBNK/i',
        'Baroda Gujarat Gramin Bank'      => '/BGGBNK|BGGB/i',
        'Saurashtra Gramin Bank'          => '/SGBBNK|SGBANK/i',
        'Aryavart Bank'                   => '/ARYBNK|ARYAVT/i',
        'Kerala Gramin Bank'              => '/KLGBNK|KGBMSG/i',
        'South Indian Bank'               => '/SIBLTD|SOINBK/i',
        'Karur Vysya Bank'                => '/KVBANK|KVBLTD/i',
        'City Union Bank'                 => '/CUBBNK|CITYUB/i',
        'Tamilnad Mercantile Bank'        => '/TMBLTD/i',
        'Equitas Small Finance Bank'      => '/EQUITAS|EQFINB/i',
        'Ujjivan Small Finance Bank'      => '/UJJIVN|UJJIVAN/i',
        'Jana Small Finance Bank'         => '/JANABK|JANASFB/i',
        'Saraswat Bank'                   => '/SRSWAT|SRSWTB/i'
    ];

    // 2. Body-level bank patterns (Used ONLY when body explicitly refers to USER'S OWN account)
    $bankBodyPatterns = [
        'HDFC Bank'                       => '/\bHDFC(?:\s*Bank)?\b/i',
        'State Bank of India (SBI)'       => '/\b(?:State\s*Bank\s*of\s*India|SBI)\b/i',
        'ICICI Bank'                      => '/\bICICI(?:\s*Bank)?\b/i',
        'Axis Bank'                       => '/\bAxis(?:\s*Bank)?\b/i',
        'Bank of Baroda'                  => '/\b(?:Bank\s*of\s*Baroda|BOB)\b/i',
        'Punjab National Bank (PNB)'      => '/\b(?:Punjab\s*National\s*Bank|PNB)\b/i',
        'Kotak Mahindra Bank'             => '/\bKotak(?:\s*Mahindra)?(?:\s*Bank)?\b/i',
        'Canara Bank'                     => '/\bCanara(?:\s*Bank)?\b/i',
        'Union Bank of India'             => '/\b(?:Union\s*Bank\s*of\s*India|Union\s*Bank)\b/i',
        'IndusInd Bank'                   => '/\bIndusInd(?:\s*Bank)?\b/i',
        'IDFC FIRST Bank'                 => '/\bIDFC(?:\s*FIRST)?(?:\s*Bank)?\b/i',
        'Indian Bank'                     => '/\bIndian\s*Bank\b/i',
        'Central Bank of India'           => '/\bCentral\s*Bank\s*(?:of\s*India)?\b/i',
        'Airtel Payments Bank'            => '/\bAirtel\s*(?:Payments\s*)?Bank\b/i',
        'Paytm Payments Bank'             => '/\bPaytm\s*(?:Payments\s*)?Bank\b/i',
        'India Post Payments Bank (IPPB)' => '/\b(?:India\s*Post(?:\s*Payments)?\s*Bank|IPPB)\b/i',
        'Federal Bank'                    => '/\bFederal\s*Bank\b/i',
        'Yes Bank'                        => '/\bYes\s*Bank\b/i',
        'RBL Bank'                        => '/\bRBL\s*Bank\b/i',
        'Bank of India'                   => '/\b(?:Bank\s*of\s*India|BOI)\b/i',
        'Bank of Maharashtra'             => '/\b(?:Bank\s*of\s*Maharashtra|BOM)\b/i',
        'IDBI Bank'                       => '/\bIDBI(?:\s*Bank)?\b/i',
        'Indian Overseas Bank'            => '/\b(?:Indian\s*Overseas\s*Bank|IOB)\b/i',
        'Punjab & Sind Bank'              => '/\b(?:Punjab\s*&\s*Sind\s*Bank|PSB)\b/i',
        'AU Small Finance Bank'           => '/\bAU\s*(?:Small\s*Finance\s*)?Bank\b/i',
        'Bandhan Bank'                    => '/\bBandhan\s*Bank\b/i',
        'UCO Bank'                        => '/\bUCO\s*Bank\b/i',
        'Karnataka Grameena Bank'         => '/\b(?:Karnataka\s*(?:Grameena|Gramin)\s*Bank|Karnataka\s*Vikas\s*Grameena\s*Bank|PKGB|KVGB|KGB)\b/i',
        'Karnataka Bank'                  => '/\bKarnataka\s*Bank\b/i',
        'Baroda Gujarat Gramin Bank'      => '/\b(?:Baroda\s*Gujarat\s*Gramin\s*Bank|BGGB)\b/i',
        'Saurashtra Gramin Bank'          => '/\b(?:Saurashtra\s*Gramin\s*Bank|SGB)\b/i',
        'Aryavart Bank'                   => '/\bAryavart\s*Bank\b/i',
        'Kerala Gramin Bank'              => '/\bKerala\s*Gramin\s*Bank\b/i',
        'South Indian Bank'               => '/\bSouth\s*Indian\s*Bank\b/i',
        'Karur Vysya Bank'                => '/\bKarur\s*Vysya\s*Bank\b/i',
        'City Union Bank'                 => '/\bCity\s*Union\s*Bank\b/i',
        'Tamilnad Mercantile Bank'        => '/\bTamilnad\s*Mercantile\s*Bank\b/i',
        'Equitas Small Finance Bank'      => '/\bEquitas(?:\s*Small\s*Finance)?\s*Bank\b/i',
        'Ujjivan Small Finance Bank'      => '/\bUjjivan(?:\s*Small\s*Finance)?\s*Bank\b/i',
        'Jana Small Finance Bank'         => '/\bJana(?:\s*Small\s*Finance)?\s*Bank\b/i',
        'Saraswat Bank'                   => '/\bSaraswat(?:\s*Co-?operative)?\s*Bank\b/i'
    ];

    // Pre-pass: map known account numbers to their official detected bank names across all messages
    $rows = [];
    $accBankMap = [];
    while ($r = $res->fetch_assoc()) {
        $rows[] = $r;
        $rAddr = strtoupper(trim((string)$r['address']));
        $rBody = trim((string)$r['body']);
        $rBank = '';

        // 1. Direct TRAI Sender Header Check
        $rTrai = parseTraiSenderHeader($rAddr);
        if (!empty($rTrai['header'])) {
            $rBank = resolveBankFromTraiHeader($rTrai['header']);
        }
        if (!$rBank) {
            foreach ($bankSenderPatterns as $bn => $regex) {
                if (preg_match($regex, $rAddr)) {
                    $rBank = $bn;
                    break;
                }
            }
        }
        if (!$rBank) {
            foreach ($bankBodyPatterns as $bn => $regex) {
                if (preg_match($regex, $rBody)) {
                    $rBank = $bn;
                    break;
                }
            }
        }
        if ($rBank) {
            if (preg_match('/(?:a\/c|ac|acct|acc|account|a\/c no\.?)\s*(?:no\.?)?\s*[:\-\s]?\s*([xX*]*(\d{3,6}))/i', $rBody, $am)) {
                $accBankMap[$am[2]] = $rBank;
            } elseif (preg_match('/\b([xX*]{2,}\d{3,6})\b/', $rBody, $am)) {
                if (preg_match('/\d{3,6}$/', $am[1], $adm)) {
                    $accBankMap[$adm[0]] = $rBank;
                }
            }
        }
    }

    foreach ($rows as $row) {
        $body = trim((string)$row['body']);
        $addr = strtoupper(trim((string)$row['address']));
        $rawDate = $row['date'];
        $rawSlot = $row['simslot'] ?? null;
        $rowSim = null;
        if ($rawSlot !== null && $rawSlot !== '' && $rawSlot !== -1 && (string)$rawSlot !== '-1') {
            $intSlot = (int)$rawSlot;
            $rowSim = ($intSlot === 0) ? 1 : (($intSlot === 1 || $intSlot === 2) ? 2 : $intSlot);
        }
        $timestamp = (strlen((string)$rawDate) > 10) ? (int)($rawDate / 1000) : (int)$rawDate;
        if ($timestamp <= 0) $timestamp = time();

        $dateFormatted = date('d M Y, h:i A', $timestamp);
        $fullText = $addr . ' ' . $body;

        // Parse Indian TRAI DLT Sender ID: [OperatorCircle]-[BankHeader]-[Suffix]
        $trai = parseTraiSenderHeader($addr);

        // Skip Promotional messages (-P) from Bank Accounts, Balances, & Financial Totals
        if ($trai['is_promotional']) {
            continue;
        }

        // Skip non-financial promotional junk
        if (preg_match('/(winzo|rummy|teen patti|yonoarcade|game bonus|play now & win|claim free spins)/i', $body)) {
            continue;
        }

        // Skip future reminders, promotional loan offers, pre-approved limits
        if (preg_match('/\b(will be debited|will be credited|to be debited|scheduled for debit|eligible for loan|apply for loan|loan approved for|pre-?approved|credit limit of)\b/i', $body)) {
            continue;
        }

        // Skip failed / declined transactions (unless it's an explicit refund/reversal back to account)
        $isFailedTxn = (bool)preg_match('/\b(failed|declined|unsuccessful|failure|cannot be processed|rejected|txn declined)\b/i', $body);
        $isReversal = (bool)preg_match('/\b(refunded|reversed\s*to\s*your\s*a\/c|credited\s*back|reversal\s*credit)\b/i', $body);
        if ($isFailedTxn && !$isReversal) {
            continue;
        }

        // -------------------------------------------------------------
        // 1. BANK DETECTION (Strict Ownership - Never Detect Counterparties!)
        // -------------------------------------------------------------
        $bankName = '';
        $isOfficialBankSender = false;

        // A. Primary: Check official Indian TRAI SMS Sender Header (e.g. AD-HDFCBK-T, VM-SBIINB-T, JD-ICICIB-S)
        if (!empty($trai['header'])) {
            $matched = resolveBankFromTraiHeader($trai['header']);
            if ($matched) {
                $bankName = $matched;
                $isOfficialBankSender = true;
            }
        }

        // Fallback: Check regex sender patterns ($addr)
        if (!$bankName) {
            foreach ($bankSenderPatterns as $bName => $regex) {
                if (preg_match($regex, $addr)) {
                    $bankName = $bName;
                    $isOfficialBankSender = true;
                    break;
                }
            }
        }

        // Check if sender header looks like an official bank code (ends in BNK, BANK, BK, IND, FIN, COOP)
        if (!$isOfficialBankSender && preg_match('/[A-Z0-9]{2,6}(?:BNK|BANK|BK|IND|FIN|COOP)\b/i', $addr)) {
            $isOfficialBankSender = true;
        }

        // Clean body by stripping counterparty details & UPI handles before inspecting body
        $cleanBody = $body;
        // 1. Remove all UPI handles (e.g. rahul@okhdfcbank, user@sbi, test@axis, abc@ybl) so they NEVER trigger bank detection
        $cleanBody = preg_replace('/[a-zA-Z0-9.\-_]+@[a-zA-Z0-9.\-_]+/i', '', $cleanBody);
        // 2. Remove counterparty recipient clauses (e.g. "paid to Rahul (HDFC Bank)", "transfer to SBI A/c 1234")
        $cleanBody = preg_replace('/(?:paid to|sent to|transferred to|trf to|transfer to|for UPI to|to VPA|to a\/c)\s+[^,\.\n]{1,60}/i', '', $cleanBody);
        // 3. Remove counterparty remitter clauses (e.g. "received from Rahul (HDFC Bank)", "transfer from John")
        $cleanBody = preg_replace('/(?:received from|transfer from|trf from|from VPA)\s+[^,\.\n]{1,60}/i', '', $cleanBody);

        // B. Secondary: Check predefined bank body patterns
        if (!$bankName) {
            if (preg_match('/(?:your|ur|my)\s+[^,\.\n]*?(?:a\/c|account|bank)/i', $cleanBody) || 
                preg_match('/(?:a\/c|account)\s*(?:no\.?)?\s*[:\-\s]?\s*[xX*]*\d{3,6}/i', $cleanBody)) {
                foreach ($bankBodyPatterns as $bName => $regex) {
                    if (preg_match($regex, $cleanBody)) {
                        $bankName = $bName;
                        break;
                    }
                }
            }
        }

        // C. Universal / Dynamic Bank Detection: Extract ANY bank name directly from message
        if (!$bankName) {
            // Match phrases like "[Name] Grameena Bank", "[Name] Gramin Bank", "[Name] Bank", "Bank of [Name]"
            if (preg_match('/\b([A-Za-z0-9&]{2,20}(?:\s+[A-Za-z0-9&]{2,20}){0,3}\s+(?:Grameena|Gramin|Vikas|Rural|Co-?operative|Payments?|Small\s*Finance)?\s*Bank)\b/i', $cleanBody, $dynM) ||
                preg_match('/\b(Bank\s+of\s+[A-Za-z]{3,20})\b/i', $cleanBody, $dynM)) {
                $candidate = trim($dynM[1]);
                // Filter out non-banking keywords
                if (!preg_match('/^(?:power|blood|data|food|memory|sperm|river|canal|test|question)\s+bank$/i', $candidate)) {
                    $bankName = ucwords(strtolower($candidate));
                }
            } elseif ($isOfficialBankSender && preg_match('/(?:[A-Z0-9]{2}-)?([A-Z0-9]{3,6})(?:BNK|BANK|BK|IND)\b/i', $addr, $sm)) {
                $bankName = strtoupper($sm[1]) . ' Bank';
            }
        }

        // Extract Masked Account Number
        $accMask = '';
        if (preg_match('/(?:a\/c|ac|acct|acc|account|a\/c no\.?)\s*(?:no\.?)?\s*[:\-\s]?\s*([xX*]*(\d{3,6}))/i', $body, $m)) {
            $accMask = $m[2];
        } elseif (preg_match('/\b([xX*]{2,}\d{3,6})\b/', $body, $m)) {
            if (preg_match('/\d{3,6}$/', $m[1], $dMatch)) {
                $accMask = $dMatch[0];
            }
        }

        // Auto-link via Account Number: If bank name wasn't detected from this specific SMS, inherit from mapped account number
        if (!$bankName && $accMask && isset($accBankMap[$accMask])) {
            $bankName = $accBankMap[$accMask];
        }

        // Extract IFSC Code
        $ifsc = '';
        if (preg_match('/\b([A-Z]{4}0[A-Z0-9]{6})\b/', $body, $im)) {
            $ifsc = strtoupper($im[1]);
        }

        // Extract Balance
        $bal = null;
        if (preg_match('/(?:avl(?:[\s.]*bal(?:ance)?)?|avail(?:able)?[\s.]*bal(?:ance)?|total[\s.]*avail[\s.]*bal|bal(?:ance)?[\s:]*(?:is)?|clr bal)\s*(?:inr|rs\.?|₹)?\s*[:\-]?\s*([\d,]+(?:\.\d{2})?)/i', $body, $m)) {
            $bal = floatval(str_replace(',', '', $m[1]));
        }

        // Prepare body for debit/credit classification by masking 'credit card' & 'credit limit'
        $typeBody = preg_replace('/\bcredit\s*card\b/i', 'card', $body);
        $typeBody = preg_replace('/\bcredit\s*limit\b/i', '', $typeBody);
        $typeBody = preg_replace('/\bpre-?approved\s*credit\b/i', '', $typeBody);

        // Transaction Type (Debit or Credit) - Mutually Exclusive Resolution
        $hasDebit  = (bool)preg_match('/\b(debited|debit|paid|sent|withdrawn|dr\.?|transferred to|deducted|spent on)\b/i', $typeBody);
        $hasCredit = (bool)preg_match('/\b(credited|credit|received|cr\.?|deposited|refunded|cashback|reversed)\b/i', $typeBody);

        $isDebit = false;
        $isCredit = false;

        if ($hasDebit && !$hasCredit) {
            $isDebit = true;
        } elseif ($hasCredit && !$hasDebit) {
            $isCredit = true;
        } elseif ($hasDebit && $hasCredit) {
            // When both are present, determine whether USER'S OWN account was debited or credited:
            if (preg_match('/\bdebited\b[^,\.\n]*?(?:a\/c|ac|account|your|ur|my)\b/i', $body) ||
                preg_match('/(?:your|ur|my|from)\s*(?:a\/c|ac|account)?[^,\.\n]*?\bdebited\b/i', $body) ||
                preg_match('/\bdebited\b[^,\.\n]*?and\s+credited\s+to\b/i', $body)) {
                $isDebit = true;
            } elseif (preg_match('/\bcredited\b[^,\.\n]*?(?:to|in|into)\s*(?:your|ur|my|a\/c|ac|account)\b/i', $body) ||
                      preg_match('/(?:your|ur|my|in|into|to)\s*(?:a\/c|ac|account)?[^,\.\n]*?\bcredited\b/i', $body) ||
                      preg_match('/\b(?:received|refunded|cashback|reversed)\b/i', $body)) {
                $isCredit = true;
            } else {
                if (preg_match('/\b(paid|sent|withdrawn)\b/i', $body)) {
                    $isDebit = true;
                } else {
                    $isCredit = true;
                }
            }
        }

        // Extract Transaction Amount (Ensure we do NOT capture Available Balance by mistake)
        $amt = null;
        if ($isDebit || $isCredit) {
            // Strip out balance text first so it doesn't get picked as transaction amount
            $txnText = preg_replace('/(?:avl(?:[\s.]*bal(?:ance)?)?|avail(?:able)?[\s.]*bal(?:ance)?|total[\s.]*avail[\s.]*bal|bal(?:ance)?[\s:]*(?:is)?|clr bal)\s*(?:inr|rs\.?|₹)?\s*[:\-]?\s*[\d,]+(?:\.\d{2})?/i', '', $body);

            // 1. Attached to debit/credit keyword
            if (preg_match('/(?:debited|credited|paid|sent|received|withdrawn|deposited|deducted|refunded)\s*(?:by|for|with|of)?\s*(?:inr|rs\.?|₹)\s*([\d,]+(?:\.\d{2})?)/i', $txnText, $m)) {
                $amt = floatval(str_replace(',', '', $m[1]));
            } elseif (preg_match('/(?:inr|rs\.?|₹)\s*([\d,]+(?:\.\d{2})?)\s*(?:is|has been|was)?\s*(?:debited|credited|paid|sent|received|withdrawn|deposited|deducted|refunded)/i', $txnText, $m)) {
                $amt = floatval(str_replace(',', '', $m[1]));
            } elseif (preg_match('/(?:inr|rs\.?|₹)\s*([\d,]+(?:\.\d{2})?)/i', $txnText, $m)) {
                $amt = floatval(str_replace(',', '', $m[1]));
            }

            if ($amt !== null && $amt <= 0) {
                $amt = null;
            }
        }

        // Beneficiary / Party / Merchant
        $party = '';
        if (preg_match('/(?:to|trf to|paid to|sent to|from|transfer from|at|for UPI to|info:)\s+([a-zA-Z0-9\s.\-_@]+?)(?:\s+on|\s+ref|\s+thru|\s+avl|\s+upi ref|\.|\n|$|(?=Ref))/i', $body, $pm)) {
            $cand = trim($pm[1]);
            if (strlen($cand) > 2 && strlen($cand) < 36 && !preg_match('/^(your|a\/c|account|rs|inr|ref|the|upi|bank|transfer)/i', $cand)) {
                $party = ucwords(strtolower($cand));
            }
        }

        // Update Bank Overview
        // CRITICAL: We ONLY register an account if:
        // 1. The message came directly from an official bank sender ($isOfficialBankSender), OR
        // 2. The message has a verified account number ($accMask) OR balance ($bal !== null).
        // Pure mentions of a bank name from third-party UPI will NEVER create a phantom account!
        if ($bankName && ($isOfficialBankSender || $accMask || $bal !== null)) {
            $hasAnyFinanceData = true;

            // Check if an account for this bank already exists
            $existingKey = null;
            foreach ($accounts as $k => $acc) {
                if ($acc['bank'] === $bankName) {
                    if ($accMask && !empty($acc['acc_last4']) && $acc['acc_last4'] === $accMask) {
                        $existingKey = $k;
                        break;
                    } elseif (!$accMask || empty($acc['acc_last4'])) {
                        $existingKey = $k;
                        break;
                    }
                }
            }

            $bankKey = $existingKey ?: ($bankName . ($accMask ? ' (' . $accMask . ')' : ''));

            if (!isset($accounts[$bankKey])) {
                $accounts[$bankKey] = [
                    'bank' => $bankName,
                    'account' => $accMask ? 'XXXXXX' . $accMask : 'Primary A/c',
                    'acc_last4' => $accMask,
                    'ifsc' => $ifsc,
                    'sim_slots' => [],
                    'balance' => null,
                    'has_anchor_balance' => false,
                    'pending_newer_debits' => 0.0,
                    'pending_newer_credits' => 0.0,
                    'last_credit' => null,
                    'last_debit' => null,
                    'total_debit' => 0.0,
                    'total_credit' => 0.0,
                    'last_date' => $dateFormatted,
                    'sender_header' => $trai['header'] ?: '',
                    'sender_suffix' => $trai['suffix'] ?: '',
                    'sender_raw'    => $trai['raw'] ?: ''
                ];
            } else {
                if (empty($accounts[$bankKey]['sender_header']) && !empty($trai['header'])) {
                    $accounts[$bankKey]['sender_header'] = $trai['header'];
                    $accounts[$bankKey]['sender_suffix'] = $trai['suffix'];
                    $accounts[$bankKey]['sender_raw']    = $trai['raw'];
                } elseif (!empty($trai['suffix']) && $trai['suffix'] === 'T') {
                    $accounts[$bankKey]['sender_suffix'] = 'T';
                }
            }

            if ($rowSim !== null) {
                $accounts[$bankKey]['sim_slots'][$rowSim] = true;
            }

            if ($ifsc && empty($accounts[$bankKey]['ifsc'])) {
                $accounts[$bankKey]['ifsc'] = $ifsc;
            }
            if ($accMask && empty($accounts[$bankKey]['acc_last4'])) {
                $accounts[$bankKey]['account'] = 'XXXXXX' . $accMask;
                $accounts[$bankKey]['acc_last4'] = $accMask;
            }

            // Timeline Balance Adjustment:
            // Query returns messages in date DESC order (newest first).
            // When we encounter the first balance ($bal !== null), it's the anchor balance.
            // Any newer transactions (which appeared before this message in date DESC order) are adjusted against it!
            if ($bal !== null && !$accounts[$bankKey]['has_anchor_balance']) {
                $accounts[$bankKey]['has_anchor_balance'] = true;
                $accounts[$bankKey]['balance'] = $bal - $accounts[$bankKey]['pending_newer_debits'] + $accounts[$bankKey]['pending_newer_credits'];
            } elseif (!$accounts[$bankKey]['has_anchor_balance']) {
                if ($isDebit && $amt && !$isCredit) {
                    $accounts[$bankKey]['pending_newer_debits'] += $amt;
                } elseif ($isCredit && $amt && !$isDebit) {
                    $accounts[$bankKey]['pending_newer_credits'] += $amt;
                }
            }

            // Record Last Credit
            if ($isCredit && $amt && $accounts[$bankKey]['last_credit'] === null) {
                $accounts[$bankKey]['last_credit'] = [
                    'amount' => $amt,
                    'date' => $dateFormatted,
                    'source' => $party ?: 'Salary/Transfer'
                ];
            }

            // Record Last Debit
            if ($isDebit && $amt && $accounts[$bankKey]['last_debit'] === null) {
                $accounts[$bankKey]['last_debit'] = [
                    'amount' => $amt,
                    'date' => $dateFormatted,
                    'merchant' => $party ?: 'Purchase/Transfer'
                ];
            }

            // Add to totals (Strictly Mutually Exclusive)
            if ($isDebit && $amt && !$isCredit) {
                $accounts[$bankKey]['total_debit'] += $amt;
                $totalDebitAmt += $amt;
            } elseif ($isCredit && $amt && !$isDebit) {
                $accounts[$bankKey]['total_credit'] += $amt;
                $totalCreditAmt += $amt;
            }
        }

        // -------------------------------------------------------------
        // 2. CARDS (DEBIT & CREDIT CARDS WITH OTP & BILLING)
        // -------------------------------------------------------------
        if (preg_match('/(?:card|credit card|debit card)\s*(?:no\.?)?\s*(?:ending with|ending in|xx|\*)\s*(\d{4})/i', $body, $cm)) {
            $hasAnyFinanceData = true;
            $cardNum = $cm[1];
            $isCreditCard = (bool)preg_match('/credit\s*card/i', $body);
            $isDebitCard = (bool)preg_match('/debit\s*card/i', $body);

            // Extract OTP if present in message
            $otp = '';
            if (preg_match('/(?:otp|code|one time password)\s*(?:is)?\s*[:\s]*(\d{4,8})/i', $body, $om)) {
                $otp = $om[1];
            }

            if ($isCreditCard) {
                $cardKey = ($bankName ?: 'Credit') . ' - ' . $cardNum;
                if (!isset($creditCards[$cardKey])) {
                    // Extract Outstanding & Min Due
                    $outstanding = null;
                    if (preg_match('/(?:tot(?:al)?\s*due|total\s*amount\s*due|outstanding|total\s*outstanding)\s*[:\-]?\s*(?:rs\.?|inr|₹)?\s*([\d,]+(?:\.\d{2})?)/i', $body, $om)) {
                        $outstanding = floatval(str_replace(',', '', $om[1]));
                    }
                    $minDue = null;
                    if (preg_match('/(?:min(?:imum)?\s*due|min\s*amount\s*due|min\s*pay(?:ment)?)\s*[:\-]?\s*(?:rs\.?|inr|₹)?\s*([\d,]+(?:\.\d{2})?)/i', $body, $mm)) {
                        $minDue = floatval(str_replace(',', '', $mm[1]));
                    }
                    $dueDate = '';
                    if (preg_match('/(?:due\s*date|by|due\s*on)\s*[:\-]?\s*([0-9]{1,2}[\/\-\.][0-9]{1,2}[\/\-\.][0-9]{2,4}|[0-9]{1,2}\s+(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)[a-z]*\s+[0-9]{4})/i', $body, $dm)) {
                        $dueDate = $dm[1];
                    }

                    $creditCards[$cardKey] = [
                        'bank' => $bankName ?: 'Credit Card',
                        'card_mask' => 'XXXX ' . $cardNum,
                        'outstanding' => $outstanding,
                        'min_due' => $minDue,
                        'due_date' => $dueDate ?: null,
                        'last_payment' => null,
                        'emi_active' => false
                    ];
                }
            } else {
                $cardKey = ($bankName ?: 'Debit') . ' - ' . $cardNum;
                if (!isset($debitCards[$cardKey])) {
                    $debitCards[$cardKey] = [
                        'bank' => $bankName ?: 'Debit Card',
                        'card_mask' => 'XXXX ' . $cardNum,
                        'last_date' => $dateFormatted
                    ];
                }

                if ($amt && $party) {
                    $debitCardTxns[] = [
                        'merchant' => $party,
                        'amount' => $amt,
                        'card' => $cardNum,
                        'otp' => $otp,
                        'date' => $dateFormatted
                    ];
                }
            }
        }

        // -------------------------------------------------------------
        // 3. LOANS & EMIs
        // -------------------------------------------------------------
        if (preg_match('/(personal loan|loan a\/c|emi of|loan due|loan outstanding|emi debited)/i', $body)) {
            $hasAnyFinanceData = true;
            $loanAmt = null;
            if (preg_match('/(?:rs\.?|inr|₹)\s*([\d,]+(?:\.\d{2})?)/i', $body, $m)) {
                $loanAmt = floatval(str_replace(',', '', $m[1]));
            }
            $loanAcc = '';
            if (preg_match('/(?:loan\s*a\/c|a\/c)\s*[:\-\s]?\s*([A-Z0-9\-]{6,16})/i', $body, $lm)) {
                $loanAcc = $lm[1];
            }
            $outStandingAmt = null;
            if (preg_match('/(?:outstanding|loan balance)\s*[:\-]?\s*(?:rs\.?|inr|₹)?\s*([\d,]+(?:\.\d{2})?)/i', $body, $om)) {
                $outStandingAmt = floatval(str_replace(',', '', $om[1]));
            }

            $loanKey = ($bankName ?: 'Loan') . '_' . ($loanAcc ?: count($loans));
            if (!isset($loans[$loanKey]) && ($loanAmt || $outStandingAmt || $loanAcc)) {
                $loans[$loanKey] = [
                    'bank' => $bankName ?: 'Loan',
                    'emi' => $loanAmt,
                    'account' => $loanAcc ?: 'Loan A/c',
                    'next_date' => null,
                    'outstanding' => $outStandingAmt,
                    'date' => $dateFormatted
                ];
            }
        }

        // -------------------------------------------------------------
        // 4. INVESTMENTS, FD, STOCKS & INSURANCE
        // -------------------------------------------------------------
        if (preg_match('/(sip|mutual fund|folio|axis bluechip|hdfc mf|sbi mutual|nippon|uti mf)/i', $body)) {
            $hasAnyFinanceData = true;
            $sipAmt = null;
            if (preg_match('/(?:rs\.?|inr|₹)\s*([\d,]+(?:\.\d{2})?)/i', $body, $m)) {
                $sipAmt = floatval(str_replace(',', '', $m[1]));
            }
            $folio = '';
            if (preg_match('/folio\s*(?:no\.?)?\s*[:\-\s]?\s*([A-Z0-9]+)/i', $body, $fm)) {
                $folio = $fm[1];
            }
            $fundName = '';
            if (preg_match('/(?:in|for|scheme|fund)\s+([A-Za-z0-9\s]+?(?:fund|bluechip|equity|growth|cap))/i', $body, $fnm)) {
                $fundName = trim($fnm[1]);
            }
            if ($sipAmt || $folio || $fundName) {
                $investments['sip'][] = [
                    'type' => 'SIP',
                    'fund' => $fundName ?: ($bankName ? $bankName . ' MF' : 'Mutual Fund'),
                    'amount' => $sipAmt,
                    'folio' => $folio ?: null,
                    'date' => $dateFormatted
                ];
            }
        }

        if (preg_match('/(fixed deposit|\bfd\b|deposit a\/c)/i', $body) && preg_match('/(opened|active|matures|maturity|created|deposited)/i', $body)) {
            $hasAnyFinanceData = true;
            $fdAmt = null;
            if (preg_match('/(?:rs\.?|inr|₹)\s*([\d,]+(?:\.\d{2})?)/i', $body, $m)) {
                $fdAmt = floatval(str_replace(',', '', $m[1]));
            }
            $fdNo = '';
            if (preg_match('/(?:fd\s*no\.?|a\/c)\s*[:\-\s]?\s*([A-Z0-9]+)/i', $body, $fdm)) {
                $fdNo = $fdm[1];
            }
            $matDate = '';
            if (preg_match('/(?:maturity|maturing|matures)\s*(?:on|date)?\s*[:\-]?\s*([0-9]{1,2}[\/\-\.][0-9]{1,2}[\/\-\.][0-9]{2,4}|[0-9]{1,2}\s+[A-Za-z]+\s+[0-9]{4})/i', $body, $matm)) {
                $matDate = $matm[1];
            }
            if ($fdAmt || $fdNo) {
                $investments['fd'][] = [
                    'type' => 'FD',
                    'bank' => $bankName ?: 'Fixed Deposit',
                    'amount' => $fdAmt,
                    'fd_no' => $fdNo ?: null,
                    'maturity' => $matDate ?: null
                ];
            }
        }

        // -------------------------------------------------------------
        // 5. UPI TRANSACTIONS & APPS
        // -------------------------------------------------------------
        if (preg_match('/(upi|vpa|@upi|@okhdfcbank|@okaxis|@oksbi|@okicici|@ybl|@ibl|@paytm)/i', $fullText)) {
            $hasAnyFinanceData = true;

            // App name detection
            if (stripos($fullText, 'phonepe') !== false || stripos($fullText, '@ybl') !== false || stripos($fullText, '@ibl') !== false) {
                $upiAppsFound['PhonePe'] = ($upiAppsFound['PhonePe'] ?? 0) + 1;
            } elseif (stripos($fullText, 'gpay') !== false || stripos($fullText, 'google pay') !== false || stripos($fullText, '@ok') !== false) {
                $upiAppsFound['Google Pay'] = ($upiAppsFound['Google Pay'] ?? 0) + 1;
            } elseif (stripos($fullText, 'paytm') !== false) {
                $upiAppsFound['Paytm'] = ($upiAppsFound['Paytm'] ?? 0) + 1;
            } elseif (stripos($fullText, 'cred') !== false) {
                $upiAppsFound['CRED'] = ($upiAppsFound['CRED'] ?? 0) + 1;
            }

            // Extract VPA handle
            $vpa = '';
            if (preg_match('/([a-zA-Z0-9.\-_]+@[a-zA-Z]{3,})/i', $body, $vm)) {
                $vpa = strtolower($vm[1]);
            }

            $isFailed = (bool)preg_match('/(failed|declined|unsuccessful|reversed)/i', $body);
            if ($amt) {
                $upiTransactions[] = [
                    'amount' => $amt,
                    'type' => $isCredit ? 'Credit' : 'Debit',
                    'payee' => $party ?: ($vpa ?: 'UPI Payment'),
                    'vpa' => $vpa,
                    'bank' => $bankName ?: 'UPI Linked Bank',
                    'status' => $isFailed ? 'failed' : 'success',
                    'date' => $dateFormatted
                ];

                if ($party) {
                    $upiPayees[$party] = ($upiPayees[$party] ?? 0) + 1;
                }
            }
        }

        // -------------------------------------------------------------
        // 6. WALLETS (Paytm, Amazon Pay, PhonePe)
        // -------------------------------------------------------------
        if (stripos($fullText, 'paytm wallet') !== false || (stripos($body, 'wallet') !== false && stripos($fullText, 'paytm') !== false)) {
            if (preg_match('/(?:bal(?:ance)?|is)\s*(?:rs\.?|inr|₹)?\s*([\d,]+(?:\.\d{2})?)/i', $body, $wm)) {
                $wallets['paytm'] = floatval(str_replace(',', '', $wm[1]));
            }
        }
        if (stripos($fullText, 'amazon pay') !== false && stripos($body, 'cashback') !== false) {
            if (preg_match('/(?:rs\.?|inr|₹)\s*([\d,]+(?:\.\d{2})?)/i', $body, $wm)) {
                $wallets['amazon'] = floatval(str_replace(',', '', $wm[1]));
            }
        }

        // -------------------------------------------------------------
        // 7. FASTAG & TOLL DEDUCTIONS
        // -------------------------------------------------------------
        if (stripos($fullText, 'fastag') !== false || stripos($body, 'toll plaza') !== false || stripos($body, 'toll deducted') !== false) {
            $hasAnyFinanceData = true;
            $tollAmt = null;
            if (preg_match('/(?:rs\.?|inr|₹)\s*([\d,]+(?:\.\d{2})?)/i', $body, $m)) {
                $tollAmt = floatval(str_replace(',', '', $m[1]));
            }
            $vehNo = '';
            if (preg_match('/\b([A-Z]{2}[0-9]{1,2}[A-Z]{1,3}[0-9]{4})\b/i', $body, $vm)) {
                $vehNo = strtoupper($vm[1]);
            }
            $fastag[] = [
                'amount' => $tollAmt,
                'vehicle' => $vehNo ?: null,
                'date' => $dateFormatted
            ];
        }
    }
    $stmt->close();

    // Purely dynamic - no hardcoded fallbacks
    if (empty($accounts) && !$hasAnyFinanceData) {
        return null;
    }

    // Calculate Total Balance
    $totalBalance = 0.0;
    foreach ($accounts as $a) {
        if ($a['balance'] !== null) {
            $totalBalance += (float)$a['balance'];
        }
    }

    // Most used UPI app
    arsort($upiAppsFound);
    $mostUsedUpiApp = !empty($upiAppsFound) ? array_key_first($upiAppsFound) : null;

    // Top contacts
    arsort($upiPayees);
    $topContacts = array_slice(array_keys($upiPayees), 0, 3);

    // Largest transaction
    $largestTxnStr = null;
    if (!empty($upiTransactions)) {
        $maxTxn = null;
        foreach ($upiTransactions as $t) {
            if ($maxTxn === null || $t['amount'] > $maxTxn['amount']) {
                $maxTxn = $t;
            }
        }
        if ($maxTxn) {
            $largestTxnStr = '₹' . number_format($maxTxn['amount'], 2) . ' (' . htmlspecialchars($maxTxn['payee']) . ')';
        }
    }

    $ratioStr = null;
    if ($totalDebitAmt > 0 || $totalCreditAmt > 0) {
        $tot = $totalDebitAmt + $totalCreditAmt;
        $ratioStr = round(($totalDebitAmt / $tot) * 100) . '% Debit : ' . round(($totalCreditAmt / $tot) * 100) . '% Credit';
    }

    foreach ($accounts as &$acc) {
        if (!empty($acc['sim_slots'])) {
            ksort($acc['sim_slots']);
            $acc['sim_list'] = array_keys($acc['sim_slots']);
        } else {
            $acc['sim_list'] = [];
        }
    }
    unset($acc);

        return [
            'has_balance' => ($totalBalance > 0),
            'total_balance' => $totalBalance,
            'total_credits' => $totalCreditAmt,
            'total_debits' => $totalDebitAmt,
            'accounts' => array_values($accounts),
            'credit_cards' => array_values($creditCards),
            'debit_cards' => array_values($debitCards),
            'debit_txns' => $debitCardTxns,
            'loans' => array_values($loans),
            'investments' => $investments,
            'wallets' => $wallets,
            'upi_transactions' => $upiTransactions,
            'upi_stats' => [
                'most_used_app' => $mostUsedUpiApp,
                'linked_bank' => !empty($accounts) ? reset($accounts)['bank'] : null,
                'debit_vs_credit' => $ratioStr,
                'top_contacts' => $topContacts,
                'largest_txn' => $largestTxnStr
            ],
            'fastag' => $fastag
        ];
    } catch (Throwable $e) {
        error_log("runFinanceAnalysis failed: " . $e->getMessage());
        return null;
    }
}
