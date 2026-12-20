<?php
/**
 * Smart Local Financial Summary Engine
 * =====================================
 * Parses Indian banking SMS to extract credits, debits, balances
 * WITHOUT any AI or external API. Pure PHP regex engine.
 * 
 * Supports: SBI, Union Bank, HDFC, ICICI, Axis, PNB, BOB, Canara,
 * Kotak, Bandhan, IndusInd, IOB, CBoI, Airtel Payments Bank, Paytm,
 * and all other Indian banks with standard SMS formats.
 */

require_once __DIR__ . "/../include/db.php";

/* =========================================================
   BANK NAME DETECTION
========================================================= */

function detectBankName($senderAddress, $body)
{
    $address = strtoupper($senderAddress);
    $bodyUp = strtoupper($body);

    // Phase 1: Sender address matching (most reliable in India DLT/TRAI system)
    $senderMap = [
        'Union Bank of India'   => ['UNIONB', 'UBISMS'],
        'Bank of Baroda'        => ['BOBAAA', 'BOBSMS', 'BOBTXN', '-BOB'],
        'Bank of India'         => ['BOISMS', 'BOITXN', '-BOI'],
        'Central Bank of India' => ['CBOISM', 'CBOI'],
        'SBI'                   => ['SBIINB', 'SBISMS', 'SBIPSG', 'SBIBNK', '-SBI'],
        'HDFC Bank'             => ['HDFCBK', 'HDFCBN', 'HDFCSM'],
        'ICICI Bank'            => ['ICICIB', 'ICICIT'],
        'Axis Bank'             => ['AXISBK', 'AXISBN'],
        'PNB'                   => ['PNBSMS', '-PNB'],
        'Canara Bank'           => ['CANBNK', 'CANABN'],
        'Kotak Mahindra Bank'   => ['KOTAKB', 'KOTAKM'],
        'IndusInd Bank'         => ['INDBNK', 'INDUSI'],
        'IDFC First Bank'       => ['IDFCFB', 'IDFCBK'],
        'Bandhan Bank'          => ['BANDHN'],
        'IOB'                   => ['IOBSMS', '-IOB'],
        'UCO Bank'              => ['UCOSMS', 'UCOBNK'],
        'Punjab & Sind Bank'    => ['PSBSMS'],
        'South Indian Bank'     => ['SIBANK'],
        'Indian Bank'           => ['INDIANB'],
        'Federal Bank'          => ['FEDERA', 'FEDBNK'],
        'Yes Bank'              => ['YESBK'],
        'IDBI Bank'             => ['IDBIBK'],
        'Airtel Payments Bank'  => ['AIRBNK', 'APBL', 'AIRPAY'],
        'Paytm Payments Bank'   => ['PAYTM'],
        'Bajaj Finance'         => ['BAJAJ'],
    ];

    foreach ($senderMap as $bank => $patterns) {
        foreach ($patterns as $p) {
            if (strpos($address, $p) !== false) {
                return $bank;
            }
        }
    }

    // Phase 2: Body keywords (order matters: specific compound names first)
    $bodyMap = [
        'Union Bank of India'   => ['UNION BANK OF INDIA', 'UNION BANK'],
        'Central Bank of India' => ['CENTRAL BANK OF INDIA', 'CENTRAL BANK'],
        'Bank of Baroda'        => ['BANK OF BARODA', 'BOB ONE'],
        'South Indian Bank'     => ['SOUTH INDIAN BANK'],
        'Indian Overseas Bank'  => ['INDIAN OVERSEAS BANK'],
        'Punjab & Sind Bank'    => ['PUNJAB & SIND'],
        'Kotak Mahindra Bank'   => ['KOTAK MAHINDRA', 'KOTAK BANK'],
        'Airtel Payments Bank'  => ['AIRTEL PAYMENTS BANK', 'AIRTEL PAYMENTS'],
        'Paytm Payments Bank'   => ['PAYTM PAYMENTS BANK', 'PAYTM'],
        'IDFC First Bank'       => ['IDFC FIRST BANK', 'IDFC BANK'],
        'HDFC Bank'             => ['HDFC BANK'],
        'ICICI Bank'            => ['ICICI BANK'],
        'Axis Bank'             => ['AXIS BANK'],
        'Canara Bank'           => ['CANARA BANK'],
        'IndusInd Bank'         => ['INDUSIND BANK'],
        'Federal Bank'          => ['FEDERAL BANK'],
        'Bandhan Bank'          => ['BANDHAN BANK'],
        'Indian Bank'           => ['INDIAN BANK'],
        'Bank of India'         => ['BANK OF INDIA', '-BOI'],
        'SBI'                   => ['STATE BANK OF INDIA', '-SBI', 'SBI '],
        'PNB'                   => ['PUNJAB NATIONAL BANK', 'PNB ONE', '-PNB'],
        'UCO Bank'              => ['UCO BANK'],
        'Yes Bank'              => ['YES BANK'],
        'IDBI Bank'             => ['IDBI BANK'],
        'Bajaj Finance'         => ['BAJAJ FINANCE'],
    ];

    foreach ($bodyMap as $bank => $patterns) {
        foreach ($patterns as $p) {
            if (strpos($bodyUp, $p) !== false) {
                return $bank;
            }
        }
    }

    // Fallback: try to extract from SMS body patterns like "-Bank Name" at end
    if (preg_match('/[-–]\s*([A-Za-z ]+(?:Bank|BANK))\s*$/i', $body, $m)) {
        return trim($m[1]);
    }
    if (preg_match('/[-–]\s*([A-Z]{2,})$/i', trim($body), $m)) {
        return strtoupper(trim($m[1]));
    }

    return 'Unknown Bank';
}

/* =========================================================
   AMOUNT EXTRACTION
========================================================= */

function parseAmount($str)
{
    if (!$str) return null;
    // Remove currency symbols, prefixes — but keep digits, dots
    $clean = preg_replace('/[₹]/', '', $str);
    $clean = preg_replace('/Rs\.?\s*:?\s*/i', '', $clean);
    $clean = preg_replace('/INR\s*/i', '', $clean);
    $clean = str_replace(',', '', $clean);  // remove thousand separators
    $clean = rtrim(trim($clean), '.');      // remove trailing dot if any
    if (!is_numeric($clean)) return null;
    $val = floatval($clean);
    // Ignore 10-digit phone numbers starting with 6-9 falsely matched as amounts (>= 1,000,000,000)
    if ($val >= 6000000000 && strlen((string)(int)$val) === 10) return null;
    return $val;
}

/* =========================================================
   PROMOTIONAL & MARKETING SMS FILTER
========================================================= */

function isPromotionalOrSpamSms($body, $senderAddress = '')
{
    $sender = trim($senderAddress);

    // 1. TRAI DLT Promotional Header Suffix (-P, _P)
    if (preg_match('/[-_][P]$/i', $sender)) {
        return true;
    }

    // 2. Promotional, Marketing, and Telecom Recharge patterns
    $promoPattern = '/\b(?:'
        . 'recharge\s*now|plan\s*expired|pack\s*expired|recharge\s*with\s*(?:rs\.?|inr|₹)?\s*\d+'
        . '|exclusive\s*offer|special\s*offer|limited\s*period\s*offer|best\s*offer|mega\s*offer'
        . '|get\s*upto|win\s*(?:cashback|rewards?|prizes?)|rewards?\s*points?'
        . '|use\s+[a-z0-9\-_]+\s*app\s*&\s*get|apply\s*coupon|discount\s*code|promo\s*code'
        . '|flat\s*(?:rs\.?|inr|₹)?\s*\d+\s*(?:off|cashback)|discount\s*voucher|cashback\s*voucher'
        . '|claim\s*now|click\s*here\s*to|avail\s*offer|free\s*ai\s*benefits'
        . '|unlimited\s*(?:5g|4g|data|calls|voice)|gb\/day|daily\s*data|\d+\s*days?\s*validity'
        . '|pre[- ]?approved\s*(?:loan|credit\s*card|limit)|instant\s*loan\s*offer|apply\s*(?:now|online)\s*for'
        . '|check\s*(?:free\s*)?credit\s*score|free\s*cibil|congratulations!?\s*you\s*(?:have\s*won|are\s*eligible)'
        . ')\b/i';

    if (preg_match($promoPattern, $body)) {
        return true;
    }

    // 3. Plan / Pack detection (e.g. "Rs.349 plan", "Rs 299 pack")
    if (preg_match('/(?:rs\.?|inr|₹)\s*:?\s*\d+\s*(?:plan|pack|recharge|voucher)/i', $body)) {
        return true;
    }

    return false;
}

/* =========================================================
   SMS PARSING ENGINE
========================================================= */

function parseBankingSms($body, $senderAddress, $dateStr, $simSlot)
{
    // Skip promotional senders and marketing SMS
    if (isPromotionalOrSpamSms($body, $senderAddress)) {
        return null;
    }

    $result = null;
    $bank = detectBankName($senderAddress, $body);
    $type = null; // 'credit' or 'debit'
    $amount = null;
    $balance = null;

    // ── CREDIT patterns ──
    $creditPatterns = [
        // "credited by Rs.10000" / "Credited for Rs:5000.00" / "credited with 500"
        '/(?:credited|credit)\s*(?:by|for|with|of)?\s*(?:Rs\.?|INR|₹)?\s*:?\s*([\d,]+\.?\d*)/i',
        // "Rs. 5000 credited" / "INR 5000 credited"
        '/(?:Rs\.?|INR|₹)\s*:?\s*([\d,]+\.?\d*)\s*(?:has been\s+)?credited/i',
        // "received payment of 999" / "received Rs 1000" / "received INR 1000"
        '/(?:received|rcvd)\s*(?:a\s+)?(?:payment\s*(?:of)?)?\s*(?:Rs\.?|INR|₹)?\s*:?\s*([\d,]+\.?\d*)/i',
    ];

    // ── DEBIT patterns ──
    $debitPatterns = [
        // "Debited for Rs:1970.00" / "debited by Rs.500"
        '/(?:debited|debit)\s*(?:by|for|with|of)?\s*(?:Rs\.?|INR|₹)?\s*:?\s*([\d,]+\.?\d*)/i',
        // "Rs. 300.00 debited" / "INR 9200.00 debited"
        '/(?:Rs\.?|INR|₹)\s*:?\s*([\d,]+\.?\d*)\s*(?:has been\s+)?debited/i',
        // "debited INR 9200.00"
        '/debited\s*(?:Rs\.?|INR|₹)?\s*:?\s*([\d,]+\.?\d*)/i',
        // "sent payment of 500" / "paid 500"
        '/\b(?:sent|paid)\b\s*(?:a\s+)?(?:payment\s*(?:of)?)?\s*(?:Rs\.?|INR|₹)?\s*:?\s*([\d,]+\.?\d*)/i',
        // "withdrawn Rs 5000"
        '/withdrawn?\s*(?:Rs\.?|INR|₹)?\s*:?\s*([\d,]+\.?\d*)/i',
    ];

    // ── BALANCE patterns ──
    $balancePatterns = [
        // "Avl Bal Rs:1976.62" / "Avl Bal 999" / "Available Balance: Rs. 2000"
        '/(?:Avl\.?\s*Bal\.?|Available\s+Balance)\s*(?:is|:)?\s*(?:Rs\.?|INR|₹)?\s*:?\s*([\d,]+\.?\d*)/i',
        // "Bal:10688.32" / "Bal INR 41.70"
        '/Bal\.?\s*:?\s*(?:Rs\.?|INR|₹)?\s*:?\s*([\d,]+\.?\d*)/i',
        // "balance is Rs 1500" / "Available Balance: Rs. 2000"
        '/(?:available\s+)?balance\s*(?:is|:)?\s*(?:Rs\.?|INR|₹)\s*:?\s*([\d,]+\.?\d*)/i',
        // "A/c Bal: Rs 500"
        '/(?:a\/c|ac|account)\s*bal\.?\s*:?\s*(?:Rs\.?|INR|₹)\s*:?\s*([\d,]+\.?\d*)/i',
    ];

    // Try credit
    foreach ($creditPatterns as $pat) {
        if (preg_match($pat, $body, $m)) {
            $type = 'credit';
            $amount = parseAmount($m[1]);
            break;
        }
    }

    // Try debit (only if not already matched as credit)
    if (!$type) {
        foreach ($debitPatterns as $pat) {
            if (preg_match($pat, $body, $m)) {
                $type = 'debit';
                $amount = parseAmount($m[1]);
                break;
            }
        }
    }

    // If no amount found, skip this SMS
    if (!$type || !$amount || $amount <= 0) {
        return null;
    }

    // Extract balance
    foreach ($balancePatterns as $pat) {
        if (preg_match($pat, $body, $m)) {
            $balance = parseAmount($m[1]);
            break;
        }
    }

    // Extract date from SMS body if present, else use provided date
    $txnDate = $dateStr;
    if (preg_match('/on\s+(\d{2}[-\/]\d{2}[-\/]\d{2,4})\s+(\d{2}:\d{2}(?::\d{2})?)/i', $body, $dm)) {
        $rawDate = $dm[1] . ' ' . $dm[2];
        $parsed = strtotime($rawDate);
        if ($parsed) {
            $txnDate = date('Y-m-d h:i A', $parsed);
        }
    } elseif (preg_match('/on\s+(\d{1,2}\s*[A-Za-z]{3}\s*\d{2,4})/i', $body, $dm)) {
        $parsed = strtotime($dm[1]);
        if ($parsed) {
            $txnDate = date('Y-m-d h:i A', $parsed);
        }
    }

    return [
        'type'    => $type,
        'amount'  => $amount,
        'balance' => $balance,
        'bank'    => $bank,
        'date'    => $txnDate,
        'sim'     => $simSlot,
        'body'    => $body,
        'address' => $senderAddress,
    ];
}

/* =========================================================
   RICH EXTRACTION FUNCTIONS: CARDS, UPI, LOANS, INVESTMENTS
========================================================= */

function extractCardsFromSms($body, $senderAddress, $dateStr = '')
{
    if (isPromotionalOrSpamSms($body, $senderAddress)) {
        return [];
    }

    $cards = [];
    $bank = detectBankName($senderAddress, $body);

    if (preg_match_all('/(?:(credit|debit)\s*card|card)\s*(?:ending\s*(?:with|in)?|no\.?|a\/c|xx+)\s*[:#\s]*([0-9]{4})\b/i', $body, $matches, PREG_SET_ORDER)) {
        foreach ($matches as $m) {
            $type = !empty($m[1]) ? strtoupper($m[1]) : (preg_match('/credit/i', $body) ? 'CREDIT' : 'DEBIT');
            $last4 = $m[2];
            $cards[] = [
                'type'    => $type,
                'bank'    => $bank !== 'Unknown Bank' ? $bank : 'Bank Card',
                'last4'   => $last4,
                'date'    => $dateStr,
                'body'    => $body,
                'address' => $senderAddress
            ];
        }
    } elseif (preg_match_all('/(?:spent\s+on\s+(?:your\s+)?|using\s+)(?:(credit|debit)\s+)?card\s*(?:ending\s*(?:with|in)?\s*|xx+)\s*([0-9]{4})\b/i', $body, $matches, PREG_SET_ORDER)) {
        foreach ($matches as $m) {
            $type = !empty($m[1]) ? strtoupper($m[1]) : (preg_match('/credit/i', $body) ? 'CREDIT' : 'DEBIT');
            $last4 = $m[2];
            $cards[] = [
                'type'    => $type,
                'bank'    => $bank !== 'Unknown Bank' ? $bank : 'Bank Card',
                'last4'   => $last4,
                'date'    => $dateStr,
                'body'    => $body,
                'address' => $senderAddress
            ];
        }
    }

    return $cards;
}

function extractUpiFromSms($body, $dateStr, $senderAddress = '')
{
    if (isPromotionalOrSpamSms($body, $senderAddress)) {
        return null;
    }

    $isUpi = preg_match('/(?:UPI|VPA|BHIM|Google\s*Pay|PhonePe|Paytm|GPay|\@okhdfcbank|\@okaxis|\@oksbi|\@okicici|\@ybl|\@ibl|\@axl|\@paytm)/i', $body);
    if (!$isUpi) return null;

    // Must contain a genuine transactional action or banking reference
    $hasTxnVerb = preg_match('/\b(?:'
        . 'paid|pay|debited|debit|credited|credit|transferred|transfer|sent|send|received|receiving|deposit(?:ed)?'
        . '|spent|withdrawn|money\s*transfer|payment\s*(?:of|to|from|received|successful|failed)'
        . '|upi\s*ref|upi\s*txn|utr|txn\s*id|txn\s*ref|ref\s*(?:no|number)|mandate|autopay'
        . ')\b/i', $body);

    if (!$hasTxnVerb) {
        return null;
    }

    $amount = null;
    if (preg_match('/(?:Rs\.?|INR|₹)\s*:?\s*([\d,]+\.?\d*)/iu', $body, $m)) {
        $amount = parseAmount($m[1]);
    }

    if (!$amount || $amount <= 0) {
        return null;
    }

    // Make sure amount is not followed by plan / pack / recharge
    if (preg_match('/(?:Rs\.?|INR|₹)\s*:?\s*' . preg_quote($m[1], '/') . '\s*(?:plan|pack|recharge|voucher|benefits)/i', $body)) {
        return null;
    }

    $app = 'UPI';
    if (preg_match('/(?:@okhdfcbank|@okaxis|@oksbi|@okicici|Google\s*Pay|GPay)/i', $body)) {
        $app = 'Google Pay';
    } elseif (preg_match('/(?:@ybl|@ibl|@axl|PhonePe)/i', $body)) {
        $app = 'PhonePe';
    } elseif (preg_match('/(?:@paytm|Paytm)/i', $body)) {
        $app = 'Paytm';
    } elseif (preg_match('/(?:@upi|BHIM)/i', $body)) {
        $app = 'BHIM';
    }

    $status = 'SUCCESS';
    if (preg_match('/(?:failed|declined|timed\s*out|insufficient|cancelled)/i', $body)) {
        $status = 'FAILED';
    }

    $type = 'SENT';
    if (preg_match('/(?:credit|credited|received|deposit)/i', $body)) {
        $type = 'RECEIVED';
    }

    $vpa = '';
    if (preg_match('/([a-zA-Z0-9.\-_]+@[a-zA-Z0-9]+)/', $body, $vm)) {
        $vpa = $vm[1];
    }

    return [
        'app'     => $app,
        'status'  => $status,
        'type'    => $type,
        'amount'  => $amount,
        'vpa'     => $vpa,
        'date'    => $dateStr,
        'body'    => $body,
        'address' => $senderAddress
    ];
}

function extractLoanFromSms($body, $senderAddress, $dateStr)
{
    if (isPromotionalOrSpamSms($body, $senderAddress)) {
        return null;
    }

    // Reject loan spam & pre-approved promotions
    if (preg_match('/\b(?:pre[- ]?approved|congratulations!?|apply\s*now|eligible\s*for\s*(?:a\s*)?loan|instant\s*(?:cash|approval)|zero\s*processing\s*fee|check\s*offer)\b/i', $body)) {
        return null;
    }

    $isLoan = preg_match('/(?:BAJAJ|IDFCFB|HOMECR|KREDIT|TVSCRD|MUTHOOT|MANAPP|DHANI|TATACAP)/i', $senderAddress)
        || preg_match('/\b(?:loan|emi|auto[- ]?debit|instalment|installment)\b\s*(?:of|for|amount)?/i', $body);
    
    if (!$isLoan) return null;

    $lender = detectBankName($senderAddress, $body);
    if ($lender === 'Unknown Bank') {
        if (preg_match('/BAJAJ/i', $senderAddress . ' ' . $body)) $lender = 'Bajaj Finserv';
        elseif (preg_match('/HOME\s*CREDIT|HOMECR/i', $senderAddress . ' ' . $body)) $lender = 'Home Credit';
        elseif (preg_match('/KREDIT|KREDITBEE/i', $senderAddress . ' ' . $body)) $lender = 'KreditBee';
        elseif (preg_match('/TVS/i', $senderAddress . ' ' . $body)) $lender = 'TVS Credit';
        elseif (preg_match('/MUTHOOT/i', $senderAddress . ' ' . $body)) $lender = 'Muthoot Finance';
        elseif (preg_match('/MANAPP/i', $senderAddress . ' ' . $body)) $lender = 'Manappuram';
        elseif (preg_match('/DHANI/i', $senderAddress . ' ' . $body)) $lender = 'Dhani';
        elseif (preg_match('/TATACAP/i', $senderAddress . ' ' . $body)) $lender = 'Tata Capital';
        else $lender = 'Loan Provider';
    }

    $amount = null;
    if (preg_match('/\b(?:emi|installment|instalment|loan\s*amount|auto[- ]?debit)\b\s*(?:of)?\s*(?:rs\.?|inr|₹)?\s*([\d,]+\.?\d*)/iu', $body, $m)) {
        $amount = parseAmount($m[1]);
    }

    $dueDate = null;
    if (preg_match('/\b(?:due\s*(?:on|by|date)?)\b\s*[:\s]*([0-9]{1,2}[-\/\.][0-9]{1,2}[-\/\.][0-9]{2,4}|[0-9]{1,2}\s*[A-Za-z]{3}\s*[0-9]{2,4})/i', $body, $dm)) {
        $dueDate = trim($dm[1]);
    }

    if (!$amount && !$dueDate) return null;

    return [
        'lender'     => $lender,
        'emi_amount' => $amount,
        'due_date'   => $dueDate ?: 'N/A',
        'date'       => $dateStr,
        'body'       => $body,
        'address'    => $senderAddress
    ];
}

function extractInvestmentFromSms($body, $senderAddress, $dateStr)
{
    if (isPromotionalOrSpamSms($body, $senderAddress)) {
        return null;
    }

    // SIP / Mutual Funds
    if (preg_match('/\b(?:sip|mutual\s*fund|nav\s*allot|uti\s*mf|sbi\s*mf|hdfc\s*mf|nippon\s*india|groww|zerodha\s*coin)\b/i', $body)) {
        $amount = null;
        if (preg_match('/\b(?:sip|instalment|installment|amount)\b\s*(?:of)?\s*(?:rs\.?|inr|₹)\s*:?\s*([\d,]+\.?\d*)/iu', $body, $m)) {
            $amount = parseAmount($m[1]);
        }
        $platform = 'Mutual Fund';
        if (stripos($body, 'Groww') !== false) $platform = 'Groww';
        elseif (stripos($body, 'Zerodha') !== false) $platform = 'Zerodha';
        elseif (stripos($body, 'Nippon') !== false) $platform = 'Nippon India';
        elseif (stripos($body, 'SBI') !== false) $platform = 'SBI Mutual Fund';
        elseif (stripos($body, 'HDFC') !== false) $platform = 'HDFC Mutual Fund';

        return [
            'type'     => 'SIP / MUTUAL FUND',
            'provider' => $platform,
            'amount'   => $amount,
            'date'     => $dateStr,
            'body'     => $body,
            'address'  => $senderAddress
        ];
    }

    // Fixed Deposit (FD)
    if (preg_match('/\b(?:fixed\s*deposit|fd\s*(?:a\/c|account|created|booked|matured))\b/i', $body)) {
        $amount = null;
        if (preg_match('/(?:rs\.?|inr|₹)\s*:?\s*([\d,]+\.?\d*)/iu', $body, $m)) {
            $amount = parseAmount($m[1]);
        }
        $bank = detectBankName($senderAddress, $body);
        return [
            'type'     => 'FIXED DEPOSIT (FD)',
            'provider' => $bank !== 'Unknown Bank' ? $bank : 'Bank FD',
            'amount'   => $amount,
            'date'     => $dateStr,
            'body'     => $body,
            'address'  => $senderAddress
        ];
    }

    // Demat / Trading
    if (preg_match('/\b(?:zerodha|angel\s*one|upstox|cdsl|nsdl|sharekhan|5paisa)\b/i', $body . ' ' . $senderAddress)) {
        $amount = null;
        if (preg_match('/(?:rs\.?|inr|₹)\s*:?\s*([\d,]+\.?\d*)/iu', $body, $m)) {
            $amount = parseAmount($m[1]);
        }
        $broker = 'Demat Account';
        if (stripos($body, 'Zerodha') !== false || stripos($senderAddress, 'ZERODH') !== false) $broker = 'Zerodha';
        elseif (stripos($body, 'Angel') !== false || stripos($senderAddress, 'ANGEL') !== false) $broker = 'Angel One';
        elseif (stripos($body, 'Upstox') !== false || stripos($senderAddress, 'UPSTOX') !== false) $broker = 'Upstox';

        return [
            'type'     => 'DEMAT / TRADING',
            'provider' => $broker,
            'amount'   => $amount,
            'date'     => $dateStr,
            'body'     => $body,
            'address'  => $senderAddress
        ];
    }

    // Insurance (Must match genuine insurance entities or keywords with word boundaries)
    if (preg_match('/\b(?:LIC|Max\s*Life|HDFC\s*Life|ICICI\s*Pru(?:dential)?|ICICI\s*Lombard|General\s*Insurance|SBI\s*Life|Star\s*Health|Policybazaar|insurance\s*(?:premium|of|cover|policy)|life\s*insurance|health\s*insurance)\b/i', $body . ' ' . $senderAddress)) {
        $amount = null;
        if (preg_match('/\b(?:premium|amount|cover|insurance)?\b\s*(?:of)?\s*(?:rs\.?|inr|₹)\s*:?\s*([\d,]+\.?\d*)/iu', $body, $m)) {
            $amount = parseAmount(rtrim($m[1], '.'));
        }
        $insurer = 'Insurance';
        if (preg_match('/\bLIC\b/i', $body . ' ' . $senderAddress)) $insurer = 'LIC of India';
        elseif (stripos($body, 'HDFC Life') !== false) $insurer = 'HDFC Life';
        elseif (stripos($body, 'Max Life') !== false) $insurer = 'Max Life';
        elseif (stripos($body, 'ICICI Lombard') !== false) $insurer = 'ICICI Lombard';
        elseif (stripos($body, 'ICICI Pru') !== false) $insurer = 'ICICI Prudential';
        elseif (stripos($body, 'SBI Life') !== false) $insurer = 'SBI Life';
        elseif (stripos($body, 'Star Health') !== false) $insurer = 'Star Health';
        elseif (stripos($body, 'Policybazaar') !== false) $insurer = 'Policybazaar';

        return [
            'type'     => 'INSURANCE',
            'provider' => $insurer,
            'amount'   => $amount,
            'date'     => $dateStr,
            'body'     => $body,
            'address'  => $senderAddress
        ];
    }

    return null;
}

function extractProfileInfo($conn, $device_id, array $smsBodies)
{
    $name = null;
    $gender = 'UNKNOWN';
    $age = null;
    $dob = null;

    // 1. Check api_phone_data for this device_id
    if ($conn) {
        $stmt = $conn->prepare("SELECT name, fname, raw_json FROM api_phone_data WHERE device_id = ? ORDER BY id DESC LIMIT 5");
        if ($stmt) {
            $stmt->bind_param("s", $device_id);
            $stmt->execute();
            $pRes = $stmt->get_result();
            while ($pRow = $pRes->fetch_assoc()) {
                if (empty($name) && !empty($pRow['name'])) {
                    $name = trim($pRow['name']);
                }
                $raw = json_decode($pRow['raw_json'] ?? '{}', true) ?: [];
                if (empty($name) && !empty($raw['name'])) {
                    $name = trim($raw['name']);
                }
                if (!empty($raw['gender'])) {
                    $g = strtoupper(trim($raw['gender']));
                    if ($g === 'M' || $g === 'MALE') $gender = 'MALE';
                    elseif ($g === 'F' || $g === 'FEMALE') $gender = 'FEMALE';
                }
                if (!empty($raw['dob'])) {
                    $dob = trim($raw['dob']);
                    $birthYear = (int)date('Y', strtotime($dob));
                    if ($birthYear > 1940 && $birthYear <= (int)date('Y')) {
                        $age = (int)date('Y') - $birthYear;
                    }
                }
                if ($gender !== 'UNKNOWN' && $age !== null && !empty($name)) break;
            }
            $stmt->close();
        }
    }

    // 2. Extract Name and Salutations from SMS
    foreach ($smsBodies as $body) {
        // A. Telecom Welcome / Customer Acquisition Form (CAF) / Bank Greetings
        if (!$name) {
            if (preg_match('/\b(?:Hi|Hello|Dear)\s+([A-Za-z]+(?:\s+[A-Za-z]+){1,3})\s*,\s*(?:You can download|welcome|your\s+(?:account|a\/c|caf|mobile|order)|thank\s*you)/i', $body, $nm)) {
                $candidateName = trim($nm[1]);
                if (!preg_match('/\b(?:customer|user|valued|cardholder|member|sir|madam)\b/i', $candidateName)) {
                    $name = ucwords(strtolower($candidateName));
                }
            } elseif (preg_match('/\b(?:Mr\.|Mrs\.|Ms\.|Shri|Smt\.)\s+([A-Za-z]+(?:\s+[A-Za-z]+){1,3})/i', $body, $nm)) {
                $candidateName = trim($nm[1]);
                if (!preg_match('/\b(?:customer|user|valued|cardholder|member)\b/i', $candidateName)) {
                    $name = ucwords(strtolower($candidateName));
                }
            }
        }

        // B. Gender checks from salutations
        if ($gender === 'UNKNOWN') {
            if (preg_match('/\b(?:Dear\s+)?(?:Mr\.|Shri)\s+[A-Z]/i', $body)) {
                $gender = 'MALE';
            } elseif (preg_match('/\b(?:Dear\s+)?(?:Mrs\.|Ms\.|Smt\.)\s+[A-Z]/i', $body)) {
                $gender = 'FEMALE';
            }
        }

        // C. Age checks from birthday wishes
        if ($age === null) {
            if (preg_match('/happy\s*birthday.*?(?:turning|turned)?\s*(\d{1,2})\b/i', $body, $m)) {
                $candidate = (int)$m[1];
                if ($candidate >= 16 && $candidate <= 90) {
                    $age = $candidate;
                }
            }
        }
    }

    // 3. If gender still unknown but name detected, deduce from Indian name markers
    if ($gender === 'UNKNOWN' && !empty($name)) {
        if (preg_match('/\b(?:kumar|singh|lal|prasad|bhai|chandra|nath|ram|khan|ali|satish|rahul|amit|rohit|vijay|suresh|ramesh)\b/i', $name)) {
            $gender = 'MALE';
        } elseif (preg_match('/\b(?:kumari|devi|kaur|ben|bai|begum|priya|pooja|neha|anita|sunita|geeta)\b/i', $name)) {
            $gender = 'FEMALE';
        }
    }

    return [
        'name'   => $name,
        'gender' => $gender,
        'age'    => $age,
        'dob'    => $dob
    ];
}

/* =========================================================
   SALARY & RECURRING INCOME DETECTION
========================================================= */

function detectSalaryInsight(array $allCredits)
{
    if (empty($allCredits)) return null;

    $candidates = [];

    foreach ($allCredits as $c) {
        $amount = floatval($c['amount'] ?? 0);
        if ($amount < 5000) continue; // Minimum threshold for monthly salary / income

        $body = $c['body'] ?? '';
        $dateStr = $c['date'] ?? '';

        $hasSalaryMarker = preg_match('/\b(?:salary|sal|payroll|stipend|pension|wages|remuneration)\b/i', $body);
        $hasCorporateMarker = preg_match('/\b(?:nach|neft|rtgs|ach|cms|direct\s*credit|by\s*transfer)\b/i', $body);

        $day = null;
        if ($dateStr) {
            $ts = strtotime($dateStr);
            if ($ts) {
                $day = (int)date('j', $ts);
            }
        }

        $isPaydayRange = ($day !== null && ($day >= 25 || $day <= 7));

        $weight = 0;
        if ($hasSalaryMarker) $weight += 10;
        if ($hasCorporateMarker) $weight += 3;
        if ($isPaydayRange) $weight += 4;

        if ($weight >= 4) {
            $candidates[] = [
                'amount'   => $amount,
                'date'     => $dateStr,
                'bank'     => $c['bank'] ?? 'Bank',
                'weight'   => $weight,
                'day'      => $day,
                'body'     => $body,
                'address'  => $c['address'] ?? ''
            ];
        }
    }

    if (empty($candidates)) {
        // Look for recurring credits with similar amount (e.g. ₹25,000 every month)
        $amountBuckets = [];
        foreach ($allCredits as $c) {
            $amt = floatval($c['amount'] ?? 0);
            if ($amt >= 7000) {
                $rounded = round($amt / 500) * 500;
                $amountBuckets[$rounded][] = $c;
            }
        }
        foreach ($amountBuckets as $roundedAmt => $group) {
            if (count($group) >= 2) {
                $latest = $group[0];
                return [
                    'amount'           => $latest['amount'],
                    'estimated_payday' => 'Monthly Recurring (~' . ($latest['date'] ? date('jS', strtotime($latest['date'])) : '1st') . ')',
                    'last_date'        => $latest['date'] ?? 'N/A',
                    'bank'             => $latest['bank'] ?? '',
                    'type'             => 'RECURRING INCOME',
                    'body'             => $latest['body'] ?? '',
                    'address'          => $latest['address'] ?? ''
                ];
            }
        }
        return null;
    }

    // Sort by weight desc, then date desc
    usort($candidates, function($a, $b) {
        if ($a['weight'] === $b['weight']) {
            return strtotime($b['date']) <=> strtotime($a['date']);
        }
        return $b['weight'] <=> $a['weight'];
    });

    $best = $candidates[0];
    $paydayLabel = !empty($best['date']) ? (date('jS', strtotime($best['date'])) . " of month") : "1st–5th of month";

    return [
        'amount'           => $best['amount'],
        'estimated_payday' => $paydayLabel,
        'last_date'        => $best['date'],
        'bank'             => $best['bank'],
        'type'             => 'SALARY',
        'body'             => $best['body'],
        'address'          => $best['address']
    ];
}

/* =========================================================
   MAIN: runFinancialSummary
========================================================= */

function runFinancialSummary($conn, $device_id)
{
    if (!$device_id) {
        return ['status' => 'error', 'message' => 'Missing device_id'];
    }
    if (!$conn) {
        return ['status' => 'error', 'message' => 'Database connection failed'];
    }

    // 1️⃣ Fetch last 500 SMS for this device
    $stmt = $conn->prepare("
        SELECT address, body, date, simslot
        FROM sms_data
        WHERE device_id = ?
        ORDER BY date DESC
        LIMIT 500
    ");
    if (!$stmt) {
        return ['status' => 'error', 'message' => 'DB query failed: ' . $conn->error];
    }
    $stmt->bind_param("s", $device_id);
    $stmt->execute();
    $res = $stmt->get_result();

    $transactions = []; // per SIM slot
    $cards = [];        // per SIM slot
    $upiEvents = [];    // per SIM slot
    $loans = [];        // per SIM slot
    $investments = [];  // per SIM slot
    $allBodies = [];

    // 2️⃣ Parse each SMS
    while ($sms = $res->fetch_assoc()) {
        $rawSlot = intval($sms['simslot'] ?? 0);
        $slot = ($rawSlot === 1) ? 2 : 1;

        $body = $sms['body'] ?? '';
        $address = $sms['address'] ?? '';
        $dateStr = date('Y-m-d h:i A', (int)($sms['date'] / 1000));
        $allBodies[] = $body;

        // Skip promotional and spam SMS from all financial analysis
        if (isPromotionalOrSpamSms($body, $address)) {
            continue;
        }

        // A. Banking Credits / Debits / Balances
        $isLikelyBank = preg_match('/-[STG]$/i', $address)
            || preg_match('/(SBI|HDFC|ICICI|AXIS|PNB|BOB|BOI|CAN|UNION|KOTAK|INDUS|IDFC|BANDH|IOB|CBOI|UCO|AIRBNK|PAYTM)/i', $address)
            || detectBankName($address, $body) !== 'Unknown Bank';

        if ($isLikelyBank) {
            $parsed = parseBankingSms($body, $address, $dateStr, $slot);
            if ($parsed) {
                $transactions[$slot][] = $parsed;
            }
        }

        // B. Cards Detection
        $extractedCards = extractCardsFromSms($body, $address, $dateStr);
        foreach ($extractedCards as $c) {
            $cards[$slot][] = $c;
        }

        // C. UPI Detection
        $extractedUpi = extractUpiFromSms($body, $dateStr, $address);
        if ($extractedUpi) {
            $upiEvents[$slot][] = $extractedUpi;
        }

        // D. Loans & EMI Detection
        $extractedLoan = extractLoanFromSms($body, $address, $dateStr);
        if ($extractedLoan) {
            $loans[$slot][] = $extractedLoan;
        }

        // E. Investments Detection
        $extractedInv = extractInvestmentFromSms($body, $address, $dateStr);
        if ($extractedInv) {
            $investments[$slot][] = $extractedInv;
        }
    }
    $stmt->close();

    // 3️⃣ Extract Profile Info (Gender & Age)
    $profileInfo = extractProfileInfo($conn, $device_id, $allBodies);

    // Determine all active slots
    $allSlots = array_unique(array_merge(
        array_keys($transactions),
        array_keys($cards),
        array_keys($upiEvents),
        array_keys($loans),
        array_keys($investments)
    ));

    if (empty($allSlots)) {
        // Clear any stale summary that may contain obsolete or falsely parsed entries
        $delStmt = $conn->prepare("DELETE FROM financial_summaries WHERE device_id = ?");
        if ($delStmt) {
            $delStmt->bind_param("s", $device_id);
            $delStmt->execute();
            $delStmt->close();
        }
        return ['status' => 'error', 'message' => 'No financial or payment data found in SMS for this device.'];
    }

    // 4️⃣ Build summary per SIM slot
    $summaries = [];

    foreach ($allSlots as $simSlot) {
        $txns = $transactions[$simSlot] ?? [];
        $banks = [];
        $credits = [];
        $debits = [];
        $latestBalancePerBank = [];
        $latestBalSmsPerBank = [];

        $bankTotalCredits = [];
        $bankTotalDebits = [];
        $bankCreditCounts = [];
        $bankDebitCounts = [];
        $bankLastCredit = [];
        $bankLastDebit = [];

        foreach ($txns as $txn) {
            $bank = $txn['bank'];
            $banks[$bank] = true;

            if ($txn['type'] === 'credit') {
                $creditItem = [
                    'amount'  => $txn['amount'],
                    'date'    => $txn['date'],
                    'bank'    => $bank,
                    'body'    => $txn['body'] ?? '',
                    'address' => $txn['address'] ?? ''
                ];
                $credits[] = $creditItem;
                $bankTotalCredits[$bank] = ($bankTotalCredits[$bank] ?? 0.0) + $txn['amount'];
                $bankCreditCounts[$bank] = ($bankCreditCounts[$bank] ?? 0) + 1;
                if (!isset($bankLastCredit[$bank])) {
                    $bankLastCredit[$bank] = $creditItem;
                }
            } else {
                $debitItem = [
                    'amount'  => $txn['amount'],
                    'date'    => $txn['date'],
                    'bank'    => $bank,
                    'body'    => $txn['body'] ?? '',
                    'address' => $txn['address'] ?? ''
                ];
                $debits[] = $debitItem;
                $bankTotalDebits[$bank] = ($bankTotalDebits[$bank] ?? 0.0) + $txn['amount'];
                $bankDebitCounts[$bank] = ($bankDebitCounts[$bank] ?? 0) + 1;
                if (!isset($bankLastDebit[$bank])) {
                    $bankLastDebit[$bank] = $debitItem;
                }
            }

            // Track latest balance per bank (first occurrence = latest since sorted DESC)
            if ($txn['balance'] !== null && !isset($latestBalancePerBank[$bank])) {
                $latestBalancePerBank[$bank] = $txn['balance'];
                $latestBalSmsPerBank[$bank] = [
                    'amount'  => $txn['balance'],
                    'date'    => $txn['date'],
                    'body'    => $txn['body'] ?? '',
                    'address' => $txn['address'] ?? ''
                ];
            }
        }

        // Bankwise Rich Summary
        $bankwiseSummary = [];
        foreach (array_keys($banks) as $bName) {
            $bankwiseSummary[$bName] = [
                'latest_balance' => $latestBalancePerBank[$bName] ?? null,
                'total_credit'   => $bankTotalCredits[$bName] ?? 0.0,
                'total_debit'    => $bankTotalDebits[$bName] ?? 0.0,
                'credit_count'   => $bankCreditCounts[$bName] ?? 0,
                'debit_count'    => $bankDebitCounts[$bName] ?? 0,
                'last_credit'    => $bankLastCredit[$bName] ?? null,
                'last_debit'     => $bankLastDebit[$bName] ?? null,
                'latest_bal_sms' => $latestBalSmsPerBank[$bName] ?? null,
            ];
        }

        // Sort by date desc (already roughly sorted from DB)
        $bankNames = array_keys($banks);
        $lastCredit = !empty($credits) ? $credits[0] : null;
        $lastDebit = !empty($debits) ? $debits[0] : null;
        $last3Credits = array_slice($credits, 0, 3);
        $last3Debits = array_slice($debits, 0, 3);

        $totalBalance = 0.0;
        foreach ($latestBalancePerBank as $bal) {
            $totalBalance += $bal;
        }

        // Deduplicate Cards
        $simCards = [];
        $seenCards = [];
        foreach ($cards[$simSlot] ?? [] as $c) {
            $key = $c['bank'] . '_' . $c['last4'] . '_' . $c['type'];
            if (!isset($seenCards[$key])) {
                $seenCards[$key] = true;
                $simCards[] = $c;
            }
        }

        // Aggregate UPI
        $slotUpiList = $upiEvents[$simSlot] ?? [];
        $upiSuccess = 0;
        $upiFailed = 0;
        $upiApps = [];
        foreach ($slotUpiList as $u) {
            if ($u['status'] === 'SUCCESS') $upiSuccess++;
            else $upiFailed++;
            if (!empty($u['app']) && $u['app'] !== 'UPI') {
                $upiApps[$u['app']] = true;
            }
        }
        $simUpiData = [
            'total_txns'    => count($slotUpiList),
            'success_count' => $upiSuccess,
            'failed_count'  => $upiFailed,
            'apps'          => array_keys($upiApps),
            'recent'        => array_slice($slotUpiList, 0, 6)
        ];

        // Deduplicate Loans
        $simLoans = [];
        $seenLoans = [];
        foreach ($loans[$simSlot] ?? [] as $l) {
            $key = $l['lender'];
            if (!isset($seenLoans[$key])) {
                $seenLoans[$key] = true;
                $simLoans[] = $l;
            }
        }

        // Deduplicate Investments
        $simInvestments = [];
        $seenInv = [];
        foreach ($investments[$simSlot] ?? [] as $inv) {
            $key = $inv['provider'] . '_' . $inv['type'];
            if (!isset($seenInv[$key])) {
                $seenInv[$key] = true;
                $simInvestments[] = $inv;
            }
        }

        // Detect Salary / Recurring Income for this SIM slot
        $salaryInsight = detectSalaryInsight($credits);

        // Find latest activity timestamp across credit, debit, and UPI
        $latestActivityDate = null;
        if (!empty($credits[0]['date'])) $latestActivityDate = $credits[0]['date'];
        if (!empty($debits[0]['date'])) {
            if (!$latestActivityDate || strtotime($debits[0]['date']) > strtotime($latestActivityDate)) {
                $latestActivityDate = $debits[0]['date'];
            }
        }
        if (!empty($slotUpiList[0]['date'])) {
            if (!$latestActivityDate || strtotime($slotUpiList[0]['date']) > strtotime($latestActivityDate)) {
                $latestActivityDate = $slotUpiList[0]['date'];
            }
        }

        // Build note string (sanitized)
        $noteParts = [];
        foreach ($latestBalancePerBank as $bName => $bBal) {
            $noteParts[] = "{$bName} - " . number_format($bBal, 2, '.', '');
        }
        $note = "SIM {$simSlot}: " . (!empty($noteParts) ? implode(', ', $noteParts) : 'No balance data');

        $summary = [
            'sim_slot'         => $simSlot,
            'banks'            => $bankNames,
            'last_credit'      => $lastCredit,
            'last_debit'       => $lastDebit,
            'last_3_credits'   => $last3Credits,
            'last_3_debits'    => $last3Debits,
            'bankwise_balance' => $latestBalancePerBank,
            'bankwise_summary' => $bankwiseSummary,
            'total_balance'    => $totalBalance,
            'cards'            => $simCards,
            'upi_data'         => $simUpiData,
            'loans'            => $simLoans,
            'investments'      => $simInvestments,
            'profile_info'     => $profileInfo,
            'salary_insight'   => $salaryInsight,
            'latest_activity'  => $latestActivityDate,
            'note'             => $note,
        ];

        $summaries[] = $summary;

        // 5️⃣ Save to database
        saveSummaryToDB($conn, $device_id, $summary);
    }

    return [
        'status'   => 'success',
        'message'  => 'Rich financial summary generated successfully (Local Engine).',
        'response' => ['summary' => $summaries]
    ];
}

/* =========================================================
   SAVE TO DB (same schema as before)
========================================================= */

function saveSummaryToDB($conn, $device_id, $summary)
{
    $simSlot = (int)($summary['sim_slot'] ?? 1);
    $banks = $conn->real_escape_string(json_encode($summary['banks'] ?? []));

    $last_credit = !empty($summary['last_credit'])
        ? "'" . $conn->real_escape_string(json_encode($summary['last_credit'])) . "'"
        : "NULL";
    $last_debit = !empty($summary['last_debit'])
        ? "'" . $conn->real_escape_string(json_encode($summary['last_debit'])) . "'"
        : "NULL";

    $last_3_credits = $conn->real_escape_string(json_encode($summary['last_3_credits'] ?? []));
    $last_3_debits = $conn->real_escape_string(json_encode($summary['last_3_debits'] ?? []));
    $bankwise_balance = $conn->real_escape_string(json_encode($summary['bankwise_balance'] ?? []));
    $total_balance = ($summary['total_balance'] !== null && $summary['total_balance'] !== '')
        ? floatval($summary['total_balance'])
        : 'NULL';
    $note = $conn->real_escape_string($summary['note'] ?? '');
    $full_json = $conn->real_escape_string(json_encode($summary));

    $sql = "
        INSERT INTO financial_summaries 
        (device_id, sim_slot, banks, last_credit, last_debit, last_3_credits, last_3_debits, bankwise_balance, total_balance, note, full_json)
        VALUES (
            '{$device_id}', {$simSlot}, '{$banks}', {$last_credit}, {$last_debit},
            '{$last_3_credits}', '{$last_3_debits}', '{$bankwise_balance}', {$total_balance}, '{$note}', '{$full_json}'
        )
        ON DUPLICATE KEY UPDATE
            banks = VALUES(banks),
            last_credit = VALUES(last_credit),
            last_debit = VALUES(last_debit),
            last_3_credits = VALUES(last_3_credits),
            last_3_debits = VALUES(last_3_debits),
            bankwise_balance = VALUES(bankwise_balance),
            total_balance = VALUES(total_balance),
            note = VALUES(note),
            full_json = VALUES(full_json),
            updated_at = CURRENT_TIMESTAMP
    ";
    if (!$conn->query($sql)) {
        error_log("MySQL Error ({$device_id}, SIM {$simSlot}): " . $conn->error);
    }
}

/* =========================================================
   BACKWARD COMPATIBILITY: keep old function name working
========================================================= */

function runOpenAiSummary($conn, $device_id)
{
    return runFinancialSummary($conn, $device_id);
}

/* =========================================================
   STANDALONE EXECUTION
========================================================= */

if (basename(__FILE__) === basename($_SERVER['SCRIPT_FILENAME'] ?? '')) {
    header('Content-Type: application/json');
    $device_id = $_POST['device_id'] ?? ($_GET['device_id'] ?? '');
    $res = runFinancialSummary($conn, $device_id);
    echo json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
}
