<?php
/**
 * Smart Behavioral, Life Intelligence & Activity Engine
 * -------------------------------------------------------------------------
 * Fully analyzes EVERY single SMS message for a device from sms_data dynamically:
 * 1. Personal Profile (Name, Phone, Alternate, Email, Address, Relations from actual SMS/device)
 * 2. Today's Life Update (Last 24h timeline from real messages, mood inference)
 * 3. Schedule Tracker (Real upcoming dates & deadlines found in SMS)
 * 4. Online Shopping Orders (Real Amazon, Flipkart, Meesho, etc. from SMS)
 * 5. Food Delivery Orders (Real Zomato, Swiggy, etc. from SMS)
 * 6. Courier & Logistics (Real Delhivery, BlueDart, DTDC AWBs from SMS)
 * 7. Travel & Stays (Real IRCTC PNRs, OYO/MMT bookings, Cab rides from SMS)
 * 8. FASTag & Traffic Challans (Real vehicle numbers and toll deductions from SMS)
 * 9. Relationship Insights (Real interactions from SMS)
 * 10. OTP & App Usage Detection (Categorized platforms dynamically detected from sender addresses)
 * 11. Daily Alerts (Real recharges, deliveries from SMS)
 * 12. Overall Lifestyle Summary (Dynamic statistical overview based on SMS activity)
 */

if (!function_exists('cleanIndianMobile')) {
    function cleanIndianMobile($raw): ?string {
        if (empty($raw)) return null;
        $digits = preg_replace('/\D+/', '', (string)$raw);
        if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
            $digits = substr($digits, 2);
        } elseif (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            $digits = substr($digits, 1);
        }
        if (strlen($digits) === 10 && preg_match('/^[6-9]\d{9}$/', $digits)) {
            return $digits;
        }
        return null;
    }
}

function runParentalAnalysis($conn, $device_id) {
    if (!$device_id || !$conn) return null;

    try {
        // 1. Fetch real device registered phone number & SIM info from device_data
        $primaryPhone = null;
        $phoneModel = null;
        $detectedSimNumbers = []; // number => ['number' => ..., 'carrier' => ..., 'source' => ...]

        $devStmt = $conn->prepare("SELECT sim_info, brand, model FROM device_data WHERE device_id = ? OR id = ? LIMIT 1");
        if ($devStmt) {
            $devStmt->bind_param("ss", $device_id, $device_id);
            $devStmt->execute();
            $devRes = $devStmt->get_result();
            if ($devRow = $devRes->fetch_assoc()) {
                $phoneModel = $devRow['model'] ?? null;
                if (!empty($devRow['sim_info'])) {
                    $sims = json_decode($devRow['sim_info'], true);
                    if (is_array($sims)) {
                        foreach ($sims as $s) {
                            $sNum = cleanIndianMobile($s['number'] ?? '');
                            $sCarrier = trim((string)($s['carrier'] ?? 'SIM ' . ((int)($s['slot'] ?? 0) + 1)));
                            if ($sNum) {
                                $detectedSimNumbers[$sNum] = [
                                    'number'  => $sNum,
                                    'carrier' => $sCarrier,
                                    'slot'    => (int)($s['slot'] ?? 0),
                                    'source'  => 'Device SIM Slot ' . ((int)($s['slot'] ?? 0) + 1),
                                    'date'    => 'Current Active'
                                ];
                                if (!$primaryPhone) $primaryPhone = $sNum;
                            }
                        }
                    }
                }
            }
            $devStmt->close();
        }

        // Also fetch from api_phone_data if traced
        $tracedPhone = null;
        $tracedAlt = null;
        $tracedName = null;
        $pStmt = $conn->prepare("SELECT mobile, alt, name FROM api_phone_data WHERE device_id = ? ORDER BY id DESC LIMIT 1");
        if ($pStmt) {
            $pStmt->bind_param("s", $device_id);
            $pStmt->execute();
            $pRow = $pStmt->get_result()->fetch_assoc();
            $pStmt->close();
            if ($pRow) {
                $tracedPhone = cleanIndianMobile($pRow['mobile'] ?? '');
                $tracedAlt = cleanIndianMobile($pRow['alt'] ?? '');
                $tracedName = trim((string)($pRow['name'] ?? ''));
                if ($tracedPhone && !$primaryPhone) {
                    $primaryPhone = $tracedPhone;
                }
            }
        }

        // 2. Fetch all SMS messages for this device
        $stmt = $conn->prepare("SELECT address, body, date FROM sms_data WHERE device_id = ? ORDER BY date DESC LIMIT 300");
        if (!$stmt) return null;
        $stmt->bind_param("s", $device_id);
        $stmt->execute();
        $res = $stmt->get_result();

    $messages = [];
    while ($row = $res->fetch_assoc()) {
        $messages[] = $row;
    }
    $stmt->close();

    if (empty($messages)) {
        return null;
    }

    // Dynamic extraction containers
    $extractedName = null;
    $extractedEmail = null;
    $extractedAddress = null;
    $alternateNumbers = [];
    if ($tracedAlt) $alternateNumbers[] = $tracedAlt;
    $contactsRelations = [];
    $personalContacts = [];
    $deliveryContacts = [];
    $upiContacts = [];
    $otherFoundNumbers = [];
    $ordersShopping = [];
    $ordersFood = [];
    $couriers = [];
    $travelBookings = [];
    $fastagRecords = [];
    $challanRecords = [];
    $rechargeAlert = null;
    $deliveryAlerts = [];
    $emergencyAlerts = [];
    $scheduleTracker = [];
    $last24hActivities = [];
    $otp24hCount = 0;
    $seenChallans = [];
    $detectedAppsByCategory = [
        'Banking & Wallets' => [],
        'Shopping & E-Commerce' => [],
        'Food & Dining' => [],
        'Travel & Transit' => [],
        'Entertainment & OTT' => [],
        'Govt & Utility Services' => [],
        'Telecom & Recharge' => []
    ];

    $now = time();
    $twentyFourHoursAgo = $now - (24 * 3600);
    $totalSmsCount = count($messages);
    $shoppingSmsCount = 0;
    $deliverySmsCount = 0;

    foreach ($messages as $row) {
        $body = trim((string)$row['body']);
        $rawAddr = trim((string)$row['address']);
        $addr = strtoupper($rawAddr);
        $rawDate = $row['date'];
        $timestamp = (strlen((string)$rawDate) > 10) ? (int)($rawDate / 1000) : (int)$rawDate;
        if ($timestamp <= 0) $timestamp = time();

        $dateFormatted = date('d M Y, h:i A', $timestamp);
        $fullText = $addr . ' ' . $body;

        // Skip non-actionable betting promo spam
        if (preg_match('/(winzo|rummy|teen patti|yonoarcade|game bonus|play now & win)/i', $body)) {
            continue;
        }

        // 1. NAME EXTRACTION
        if (!$extractedName) {
            if (preg_match('/(?:dear|hi|hello)\s+([a-zA-Z]{3,15}(?:\s+[a-zA-Z]{3,15})?)\b/i', $body, $nm)) {
                $cand = trim($nm[1]);
                if (!preg_match('/^(customer|user|cardholder|member|sir|madam|subscriber|all|patron)/i', $cand)) {
                    $extractedName = ucwords(strtolower($cand));
                }
            }
        }

        // 2. EMAIL EXTRACTION
        if (!$extractedEmail) {
            if (preg_match('/([a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,6})/i', $body, $em)) {
                if (!preg_match('/(support|help|no-reply|noreply|service|alert|customercare)@/i', $em[1])) {
                    $extractedEmail = strtolower($em[1]);
                }
            }
        }

        // 3. ADDRESS EXTRACTION
        if (!$extractedAddress) {
            if (preg_match('/(?:delivered to|delivering to|shipping to|address:?)\s*([A-Za-z0-9\s,\/\-#]+(?:\d{6}))/i', $body, $am)) {
                $extractedAddress = trim($am[1]);
            }
        }

        // 4. PHONE NUMBER INTELLIGENCE EXTRACTION (SIMs, Contacts, Delivery, UPI, Others)

        // 4A. Check if sender address itself is a personal 10-digit mobile number
        $senderNum = cleanIndianMobile($rawAddr);
        if ($senderNum && !isset($detectedSimNumbers[$senderNum])) {
            if (!isset($personalContacts[$senderNum])) {
                $personalContacts[$senderNum] = [
                    'number'   => $senderNum,
                    'label'    => 'Direct Sender',
                    'source'   => $rawAddr,
                    'date'     => $dateFormatted,
                    'snippet'  => (mb_strlen($body) > 75 ? mb_substr($body, 0, 75) . '...' : $body)
                ];
            }
        }

        // 4B. SIM & Telecom Recharge Numbers in SMS (Jio, Airtel, Vi, BSNL)
        $isTelecomMsg = (bool)preg_match('/(jio|airtel|vi\b|vil\b|vodafone|idea|bsnl|recharge|plan\b|pack\b|validity|daily\s+data)/i', $fullText);
        if ($isTelecomMsg) {
            if (preg_match('/(?:recharge|pack|plan|bill|validity|data)\s+(?:of|for|on)?\s*(?:rs\.?|inr|₹)?[\d\.]*.*?(?:for|on|to)\s+(?:your\s+)?(?:mobile|number|no\.?)?\s*[:\-]?\s*(\+?91[\s\-]?[6-9]\d{9}|[6-9]\d{9})/i', $body, $simM) ||
                preg_match('/(?:for\s+your\s+(?:jio|airtel|vi|vodafone|idea|bsnl|mobile)\s+(?:number|no\.?))\s*[:\-]?\s*(\+?91[\s\-]?[6-9]\d{9}|[6-9]\d{9})/i', $body, $simM) ||
                preg_match('/(?:your\s+)?(?:jio|airtel|vi|vodafone|idea|bsnl)\s+(?:number|no\.?|mobile)\s*[:\-]?\s*(\+?91[\s\-]?[6-9]\d{9}|[6-9]\d{9})/i', $body, $simM) ||
                preg_match('/(?:recharged\s+number|recharge\s+done\s+for|recharge\s+successful\s+for)\s*[:\-]?\s*(\+?91[\s\-]?[6-9]\d{9}|[6-9]\d{9})/i', $body, $simM) ||
                preg_match('/(?:data\s+pack\s+active\s+on|plan\s+active\s+on)\s*[:\-]?\s*(\+?91[\s\-]?[6-9]\d{9}|[6-9]\d{9})/i', $body, $simM) ||
                preg_match('/(?:welcome\s+to\s+(?:jio|airtel|vi|bsnl)).*?(?:mobile|number)\s*[:\-]?\s*(\+?91[\s\-]?[6-9]\d{9}|[6-9]\d{9})/i', $body, $simM) ||
                preg_match('/(?:registered|linked)\s+(?:mobile|number)\s*[:\-]?\s*(\+?91[\s\-]?[6-9]\d{9}|[6-9]\d{9})/i', $body, $simM)) {
                $cSimNum = cleanIndianMobile($simM[1]);
                if ($cSimNum) {
                    $cCarrier = (stripos($fullText, 'jio') !== false) ? 'Jio' : 
                               ((stripos($fullText, 'airtel') !== false) ? 'Airtel' : 
                               ((stripos($fullText, 'vi') !== false || stripos($fullText, 'vodafone') !== false || stripos($fullText, 'idea') !== false) ? 'Vi' : 
                               ((stripos($fullText, 'bsnl') !== false) ? 'BSNL' : 'Telecom SIM')));
                    if (!isset($detectedSimNumbers[$cSimNum])) {
                        $detectedSimNumbers[$cSimNum] = [
                            'number'  => $cSimNum,
                            'carrier' => $cCarrier,
                            'slot'    => count($detectedSimNumbers),
                            'source'  => 'Recharge / Telecom SMS (' . $addr . ')',
                            'date'    => $dateFormatted
                        ];
                    }
                    if (!$primaryPhone) {
                        $primaryPhone = $cSimNum;
                    }
                }
            }
        }

        // 4C. Relationships & Alternate Contacts in SMS
        if (preg_match('/(mom|mother|maa|mummy|papa|dad|father|bhai|brother|behen|sister|didi|wife|husband|bhabhi|kaka|chacha|mama)\b.*?(?:call|contact|num|no\.?|at)?\s*[:\-]?\s*(\+?91[\s\-]?[6-9]\d{9}|[6-9]\d{9})/i', $body, $relM)) {
            $relLabel = ucwords(strtolower($relM[1]));
            $rNum = cleanIndianMobile($relM[2]);
            if ($rNum) {
                $contactsRelations[$relLabel] = $rNum;
                $personalContacts[$rNum] = [
                    'number'   => $rNum,
                    'label'    => $relLabel,
                    'source'   => $addr,
                    'date'     => $dateFormatted,
                    'snippet'  => (mb_strlen($body) > 75 ? mb_substr($body, 0, 75) . '...' : $body)
                ];
            }
        } elseif (preg_match('/(?:call|contact|alt(?:ernate)?|reach\s+at)\s*[:\-]?\s*(\+?91[\s\-]?[6-9]\d{9}|[6-9]\d{9})/i', $body, $numM)) {
            $cleanNum = cleanIndianMobile($numM[1]);
            if ($cleanNum && $cleanNum !== $primaryPhone && !in_array($cleanNum, $alternateNumbers)) {
                $alternateNumbers[] = $cleanNum;
            }
        }

        // 4D. Delivery / Rider Contacts
        if (preg_match('/(amazon|flipkart|zomato|swiggy|blinkit|zepto|domino|uber|ola|rapido|delhivery|bluedart|shadowfax|ekart|dtdc)/i', $fullText)) {
            if (preg_match('/(?:delivery\s*(?:partner|agent|boy|person|executive)|rider|driver|courier)\s*(?:contact|call|number|no\.?|at)?\s*[:\-]?\s*(\+?91[\s\-]?[6-9]\d{9}|[6-9]\d{9})/i', $body, $delM) ||
                preg_match('/(?:call|contact)\s+(?:the\s+)?(?:delivery|rider|driver|agent)\s*(?:at|on)?\s*[:\-]?\s*(\+?91[\s\-]?[6-9]\d{9}|[6-9]\d{9})/i', $body, $delM)) {
                $delNum = cleanIndianMobile($delM[1]);
                if ($delNum && !isset($deliveryContacts[$delNum])) {
                    $delPlatform = (stripos($fullText, 'zomato') !== false) ? 'Zomato' : 
                                  ((stripos($fullText, 'swiggy') !== false) ? 'Swiggy' : 
                                  ((stripos($fullText, 'amazon') !== false) ? 'Amazon' : 
                                  ((stripos($fullText, 'flipkart') !== false) ? 'Flipkart' : 
                                  ((stripos($fullText, 'blinkit') !== false) ? 'Blinkit' : 
                                  ((stripos($fullText, 'zepto') !== false) ? 'Zepto' : 
                                  ((stripos($fullText, 'uber') !== false) ? 'Uber' : 'Delivery Service'))))));
                    $deliveryContacts[$delNum] = [
                        'number'  => $delNum,
                        'service' => $delPlatform,
                        'role'    => $delPlatform . ' Delivery Partner',
                        'source'  => $addr,
                        'date'    => $dateFormatted,
                        'snippet' => (mb_strlen($body) > 75 ? mb_substr($body, 0, 75) . '...' : $body)
                    ];
                }
            }
        }

        // 4E. UPI & Payment Beneficiary Numbers
        if (preg_match('/(?:sent|paid|transfer(?:red)?|credited\s+by|debited\s+for)\s+(?:rs\.?|inr|₹)?[\d\.]*\s*(?:to|from|for)\s*(?:vpa|upi\s+id|mobile|number)?\s*[:\-]?\s*(\+?91[\s\-]?[6-9]\d{9}|[6-9]\d{9})/i', $body, $upiM) ||
            preg_match('/(?:vpa|upi\s+id)\s*[:\-]?\s*([6-9]\d{9})@/i', $body, $upiM)) {
            $upiNum = cleanIndianMobile($upiM[1]);
            if ($upiNum && !isset($upiContacts[$upiNum]) && !isset($detectedSimNumbers[$upiNum])) {
                $upiContacts[$upiNum] = [
                    'number'  => $upiNum,
                    'details' => 'UPI / Payment Beneficiary',
                    'source'  => $addr,
                    'date'    => $dateFormatted,
                    'snippet' => (mb_strlen($body) > 75 ? mb_substr($body, 0, 75) . '...' : $body)
                ];
            }
        }

        // 4F. Scan body for any remaining valid 10-digit Indian Mobile Numbers
        if (preg_match_all('/(?:\+?91[\s\-]?)?([6-9]\d{9})\b/', $body, $allNumMatches)) {
            foreach ($allNumMatches[1] as $candNum) {
                $cleanCand = cleanIndianMobile($candNum);
                if ($cleanCand) {
                    if (!isset($detectedSimNumbers[$cleanCand]) && 
                        !isset($personalContacts[$cleanCand]) && 
                        !isset($deliveryContacts[$cleanCand]) && 
                        !isset($upiContacts[$cleanCand]) && 
                        !isset($otherFoundNumbers[$cleanCand])) {
                        
                        // Safety filters: skip if looks like an account number, OTP, or PNR
                        $pos = strpos($body, $candNum);
                        $lead = ($pos !== false && $pos > 15) ? substr($body, $pos - 15, 15) : '';
                        if (!preg_match('/(?:a\/c|acct|account|card|otp|code|pin|pnr|order|ref|txn|utr)/i', $lead)) {
                            $otherFoundNumbers[$cleanCand] = [
                                'number'  => $cleanCand,
                                'source'  => $addr,
                                'date'    => $dateFormatted,
                                'snippet' => (mb_strlen($body) > 75 ? mb_substr($body, 0, 75) . '...' : $body)
                            ];
                        }
                    }
                }
            }
        }

        // 5. SHOPPING ORDERS (Amazon, Flipkart, Meesho, Myntra, Ajio)
        if (preg_match('/(amazon|flipkart|meesho|myntra|ajio)/i', $fullText) && preg_match('/(order|shipped|arriving|delivered|out for delivery)/i', $body)) {
            $shoppingSmsCount++;
            $amt = null;
            if (preg_match('/(?:rs\.?|inr|₹)\s*([\d,]+(?:\.\d{2})?)/i', $body, $m)) {
                $amt = floatval(str_replace(',', '', $m[1]));
            }
            $orderId = null;
            if (preg_match('/(?:order|id|od)[\s#:]*([0-9A-Z\-]{6,24})/i', $body, $om)) {
                $orderId = $om[1];
            }
            $itemDesc = null;
            if (preg_match('/(?:for|item|pkg)\s+([A-Za-z0-9\s\-]+?)(?:\s+has|\s+is|\s+worth|\.|\n|$)/i', $body, $im)) {
                $candItem = trim($im[1]);
                if (strlen($candItem) > 2 && strlen($candItem) < 30 && !preg_match('/^(order|delivery|package|shipment)/i', $candItem)) {
                    $itemDesc = $candItem;
                }
            }
            $platform = stripos($fullText, 'amazon') !== false ? 'Amazon' : (stripos($fullText, 'flipkart') !== false ? 'Flipkart' : (stripos($fullText, 'meesho') !== false ? 'Meesho' : 'Online Store'));
            $statusStr = stripos($body, 'delivered') !== false ? 'Delivered' : (stripos($body, 'out for delivery') !== false ? 'Out for Delivery' : (stripos($body, 'shipped') !== false ? 'Shipped' : 'Active'));

            $ordersShopping[] = [
                'platform' => $platform,
                'order_id' => $orderId,
                'amount' => $amt,
                'item' => $itemDesc,
                'status' => $statusStr,
                'date' => $dateFormatted
            ];
        }

        // 6. FOOD DELIVERY (Zomato, Swiggy, Blinkit, Zepto)
        if (preg_match('/(zomato|swiggy|blinkit|zepto|domino)/i', $fullText) && preg_match('/(order|delivered|delivery|on the way|picked up)/i', $body)) {
            $fAmt = null;
            if (preg_match('/(?:rs\.?|inr|₹)\s*([\d,]+(?:\.\d{2})?)/i', $body, $m)) {
                $fAmt = floatval(str_replace(',', '', $m[1]));
            }
            $fPlatform = stripos($fullText, 'zomato') !== false ? 'Zomato' : (stripos($fullText, 'swiggy') !== false ? 'Swiggy' : (stripos($fullText, 'blinkit') !== false ? 'Blinkit' : 'Zepto'));
            $fOrderId = null;
            if (preg_match('/(?:order|id)[\s#:]*([0-9A-Z\-]{5,18})/i', $body, $fom)) {
                $fOrderId = $fom[1];
            }
            $restName = null;
            if (preg_match('/(?:from|at)\s+([A-Za-z0-9\s&]+?)(?:\s+has|\s+is|\s+worth|\.|\n|$)/i', $body, $frm)) {
                $candRest = trim($frm[1]);
                if (strlen($candRest) > 2 && strlen($candRest) < 28 && !preg_match('/^(delivery|order|restaurant)/i', $candRest)) {
                    $restName = $candRest;
                }
            }

            $ordersFood[] = [
                'platform' => $fPlatform,
                'amount' => $fAmt,
                'order_id' => $fOrderId,
                'restaurant' => $restName ?: ($fPlatform . ' Order'),
                'date' => $dateFormatted
            ];
        }

        // 7. COURIER & LOGISTICS (Delhivery, BlueDart, DTDC, Shadowfax)
        if (preg_match('/(delhivery|bluedart|dtdc|ecom express|shadowfax|shipment|awb)/i', $fullText)) {
            $deliverySmsCount++;
            $awb = null;
            if (preg_match('/(?:awb|tracking|shipment|packet|track)[\s#:]*([0-9A-Z]{8,20})/i', $body, $am)) {
                $awb = $am[1];
            }
            $courierName = stripos($fullText, 'bluedart') !== false ? 'BlueDart' : (stripos($fullText, 'delhivery') !== false ? 'Delhivery' : (stripos($fullText, 'dtdc') !== false ? 'DTDC' : 'Courier'));
            $cStatus = stripos($body, 'delivered') !== false ? 'Delivered' : (stripos($body, 'out for delivery') !== false ? 'Out for Delivery' : (stripos($body, 'dispatched') !== false ? 'Dispatched' : 'In Transit'));

            if ($awb || stripos($body, 'delivery') !== false) {
                $couriers[] = [
                    'courier' => $courierName,
                    'awb' => $awb,
                    'status' => $cStatus,
                    'date' => $dateFormatted
                ];
                $deliveryAlerts[] = $courierName . ($awb ? " (AWB: {$awb})" : '') . " – {$cStatus}";
            }
        }

        // 8. TRAVEL & STAYS (IRCTC, Train, OYO, MakeMyTrip, Uber, Ola)
        if (preg_match('/(irctc|train|pnr|makemytrip|oyo|hotel|flight|uber|ola)\b/i', $fullText)) {
            $pnr = null;
            if (preg_match('/(?:pnr)[\s#:]*([0-9]{10})/i', $body, $pm)) {
                $pnr = $pm[1];
            }
            if (stripos($fullText, 'irctc') !== false || stripos($fullText, 'train') !== false || $pnr) {
                $tFare = null;
                if (preg_match('/(?:rs\.?|inr|₹)\s*([\d,]+(?:\.\d{2})?)/i', $body, $fm)) {
                    $tFare = floatval(str_replace(',', '', $fm[1]));
                }
                $route = null;
                if (preg_match('/([A-Za-z\s]+)\s+(?:to|➔|-)\s+([A-Za-z\s]+)/i', $body, $rm)) {
                    $route = trim($rm[1]) . ' ➔ ' . trim($rm[2]);
                }
                $travelBookings['train'] = [
                    'pnr' => $pnr,
                    'route' => $route ?: 'Train Booking',
                    'fare' => $tFare,
                    'date' => $dateFormatted
                ];
            }
            if (stripos($fullText, 'oyo') !== false || stripos($fullText, 'hotel') !== false || stripos($fullText, 'makemytrip') !== false) {
                $hAmt = null;
                if (preg_match('/(?:rs\.?|inr|₹)\s*([\d,]+(?:\.\d{2})?)/i', $body, $hm)) {
                    $hAmt = floatval(str_replace(',', '', $hm[1]));
                }
                $hBookId = null;
                if (preg_match('/(?:booking|id)[\s#:]*([A-Za-z0-9\-]{5,18})/i', $body, $hbm)) {
                    $hBookId = $hbm[1];
                }
                $travelBookings['hotel'] = [
                    'hotel' => stripos($fullText, 'oyo') !== false ? 'OYO Hotel' : 'Hotel Stay',
                    'booking_id' => $hBookId,
                    'stay_dates' => $dateFormatted,
                    'amount' => $hAmt
                ];
            }
            if (stripos($fullText, 'uber') !== false || stripos($fullText, 'ola') !== false) {
                $uAmt = null;
                if (preg_match('/(?:rs\.?|inr|₹)\s*([\d,]+(?:\.\d{2})?)/i', $body, $um)) {
                    $uAmt = floatval(str_replace(',', '', $um[1]));
                }
                $travelBookings['uber'] = [
                    'ride' => stripos($fullText, 'uber') !== false ? 'Uber trip' : 'Ola ride',
                    'amount' => $uAmt,
                    'date' => $dateFormatted
                ];
            }
        }

        // 9. FASTAG & CHALLANS
        if (stripos($fullText, 'fastag') !== false || stripos($body, 'toll plaza') !== false || stripos($body, 'toll deducted') !== false) {
            $tAmt = null;
            if (preg_match('/(?:rs\.?|inr|₹)\s*([\d,]+(?:\.\d{2})?)/i', $body, $m)) {
                $tAmt = floatval(str_replace(',', '', $m[1]));
            }
            $vNo = null;
            if (preg_match('/\b([A-Z]{2}[0-9]{1,2}[A-Z]{1,3}[0-9]{4})\b/i', $body, $vm)) {
                $vNo = strtoupper($vm[1]);
            }
            $plazaName = null;
            if (preg_match('/at\s+([A-Za-z0-9\s\-]+?)(?:\s+toll|\s+plaza|on|\.|\,|$)/i', $body, $plm)) {
                $plazaName = trim($plm[1]);
            }
            $fastagRecords[] = [
                'vehicle' => $vNo,
                'toll_plaza' => $plazaName ?: 'Toll Plaza',
                'amount' => $tAmt,
                'status' => 'Deducted successfully',
                'date' => $dateFormatted
            ];
        }
        if (preg_match('/(traffic\s*challan|echallan|e-challan|parivahan|violation\s*of\s*traffic|traffic\s*violation)/i', $fullText)) {
            $cAmt = null;
            if (preg_match('/(?:rs\.?|inr|₹)\s*([\d,]+(?:\.\d{2})?)/i', $body, $cam)) {
                $cAmt = floatval(str_replace(',', '', $cam[1]));
            }
            $cVeh = null;
            if (preg_match('/(?:for|vahan|vehicle(?:\s*no\.?)?|against)\s*[:\-]?\s*([A-Z]{2}\s*[0-9]{1,2}\s*[A-Z]{1,3}\s*[0-9]{4}|[A-Z0-9]{6,12})/i', $body, $cvm)) {
                $cand = strtoupper(trim($cvm[1]));
                if (!preg_match('/^(your|this|the|any)/i', $cand)) {
                    $cVeh = str_replace(' ', '', $cand);
                }
            }
            if (!$cVeh && preg_match('/\b([A-Z]{2}[0-9]{1,2}[A-Z]{1,3}[0-9]{4})\b/i', $body, $cvm2)) {
                $cVeh = strtoupper($cvm2[1]);
            }
            $cDate = null;
            if (preg_match('/(?:dated|recorded\s*on|on)\s*[:\-]?\s*([0-9]{1,2}[\/\-\.][0-9]{1,2}[\/\-\.][0-9]{2,4})/i', $body, $cdm)) {
                $cDate = trim($cdm[1]);
            }
            $cUrl = null;
            if (preg_match('/(https?:\/\/[^\s,]+)/i', $body, $cum)) {
                $cUrl = rtrim($cum[1], '.,');
            }

            $cSummary = $body;
            if (preg_match('/(violation\s*of\s*traffic[^,\.\n]+|traffic\s*violation[^,\.\n]+|outstanding\s*challan[^,\.\n]+)/i', $body, $csm)) {
                $cSummary = trim($csm[1]);
            } elseif (strlen($body) > 90) {
                $cSummary = substr($body, 0, 90) . '...';
            }

            $dupKey = ($cVeh ?: 'veh') . '_' . ($cAmt ?: 'amt') . '_' . ($cDate ?: $dateFormatted);
            if (!isset($seenChallans[$dupKey])) {
                $seenChallans[$dupKey] = true;
                $challanRecords[] = [
                    'vehicle' => $cVeh ?: 'Vehicle',
                    'amount' => $cAmt,
                    'date' => $cDate ?: $dateFormatted,
                    'url' => $cUrl,
                    'summary' => $cSummary
                ];
            }
        }

        // 10. RECHARGE & TELECOM ALERTS
        if (preg_match('/(recharge|pack active|validity|expir|data balance)/i', $body) && preg_match('/(airtel|jio|vi\b|bsnl|vodafone)/i', $fullText)) {
            if (!$rechargeAlert) {
                $rechargeAlert = $body;
            }
        }

        // 11. EMERGENCY / SOS / LEGAL
        if (preg_match('/(sos alert|emergency alert|legal notice|court notice|fir registered)/i', $body)) {
            $emergencyAlerts[] = $body;
        }

        // 12. SCHEDULE & UPCOMING EVENTS DETECTION (Strict: Real Events Only, Never Promo Cashback!)
        $isPromoOrWallet = (bool)preg_match('/(zomato|swiggy|cashback|wallet|bonus|spins|coupon|voucher|discount|added to|congratulations|reward|winzo|rummy|teen patti)/i', $body);

        if (!$isPromoOrWallet && count($scheduleTracker) < 6) {
            $eventDate = null;
            $eventDesc = null;

            // A. Travel / Journey / Flight / Train / Bus
            if (preg_match('/(?:journey\s*(?:date|on)?|travel\s*date|departs?\s*(?:on)?|boarding\s*(?:on)?|flight\s*on|bus\s*on|train\s*on)\s*[:\-]?\s*([0-9]{1,2}[\/\-\.][0-9]{1,2}[\/\-\.][0-9]{2,4}|[0-9]{1,2}\s+[A-Za-z]+(?:\s+[0-9]{4})?)/i', $body, $sdm)) {
                $eventDate = trim($sdm[1]);
                $pnrMatch = '';
                if (preg_match('/(?:pnr)[\s#:]*([0-9]{10})/i', $body, $pm)) {
                    $pnrMatch = ' (PNR: ' . $pm[1] . ')';
                }
                $eventDesc = '🚆 Travel / Train Journey' . $pnrMatch;
            }
            // B. Hotel Check-In
            elseif (preg_match('/(?:check[\s\-]*in\s*(?:date|on)?|stay\s*(?:from|date))\s*[:\-]?\s*([0-9]{1,2}[\/\-\.][0-9]{1,2}[\/\-\.][0-9]{2,4}|[0-9]{1,2}\s+[A-Za-z]+(?:\s+[0-9]{4})?)/i', $body, $sdm)) {
                $eventDate = trim($sdm[1]);
                $eventDesc = '🏨 Hotel Check-In / Booking';
            }
            // C. Loan / EMI Payment Due
            elseif (preg_match('/(?:emi|loan)\s*(?:amount|installment)?\s*[^,\.\n]*?due\s*(?:on|by|date)\s*[:\-]?\s*([0-9]{1,2}[\/\-\.][0-9]{1,2}[\/\-\.][0-9]{2,4}|[0-9]{1,2}\s+[A-Za-z]+(?:\s+[0-9]{4})?)/i', $body, $sdm)) {
                $eventDate = trim($sdm[1]);
                $emiAmt = '';
                if (preg_match('/(?:rs\.?|inr|₹)\s*([\d,]+(?:\.\d{2})?)/i', $body, $em)) {
                    $emiAmt = ' (₹' . $em[1] . ')';
                }
                $eventDesc = '💳 Loan / EMI Payment Due' . $emiAmt;
            }
            // D. Credit Card Bill Due Date
            elseif (preg_match('/(?:credit\s*card|card)\s*[^,\.\n]*?due\s*(?:date|by|on)\s*[:\-]?\s*([0-9]{1,2}[\/\-\.][0-9]{1,2}[\/\-\.][0-9]{2,4}|[0-9]{1,2}\s+[A-Za-z]+(?:\s+[0-9]{4})?)/i', $body, $sdm)) {
                $eventDate = trim($sdm[1]);
                $cardAmt = '';
                if (preg_match('/(?:rs\.?|inr|₹)\s*([\d,]+(?:\.\d{2})?)/i', $body, $cm)) {
                    $cardAmt = ' (₹' . $cm[1] . ')';
                }
                $eventDesc = '💳 Credit Card Bill Due' . $cardAmt;
            }
            // E. Electricity / Gas / Utility Bill Due
            elseif (preg_match('/(?:electricity|gas|water|broadband|bill)\s*[^,\.\n]*?due\s*(?:date|on|by)\s*[:\-]?\s*([0-9]{1,2}[\/\-\.][0-9]{1,2}[\/\-\.][0-9]{2,4}|[0-9]{1,2}\s+[A-Za-z]+(?:\s+[0-9]{4})?)/i', $body, $sdm)) {
                $eventDate = trim($sdm[1]);
                $eventDesc = '💡 Utility / Service Bill Due Date';
            }
            // F. Doctor Appointment, Exam or Job Interview
            elseif (preg_match('/(?:appointment|interview|exam(?:ination)?|hall\s*ticket|admit\s*card)\s*(?:is)?\s*[^,\.\n]*?(?:on|for|dated)\s*[:\-]?\s*([0-9]{1,2}[\/\-\.][0-9]{1,2}[\/\-\.][0-9]{2,4}|[0-9]{1,2}\s+[A-Za-z]+(?:\s+[0-9]{4})?)/i', $body, $sdm)) {
                $eventDate = trim($sdm[1]);
                $eventDesc = '📅 Scheduled Appointment / Exam / Event';
            }

            if ($eventDate && $eventDesc && !isset($scheduleTracker[$eventDate])) {
                $scheduleTracker[$eventDate] = $eventDesc;
            }
        }

        // 13. APP CATEGORY DETECTION FROM SENDER ADDRESS
        $appMap = [
            'Banking & Wallets' => ['HDFC', 'SBI', 'ICICI', 'AXIS', 'BOB', 'PNB', 'KOTAK', 'CANARA', 'UNION', 'INDUS', 'IDFC', 'YES', 'PAYTM', 'PHONEPE', 'CRED', 'BHIM', 'GPAY'],
            'Shopping & E-Commerce' => ['AMAZON', 'FLIPKT', 'MEESHO', 'MYNTRA', 'AJIO', 'NYKAA', 'TATA', 'SNAPDEAL', 'PURPLLE'],
            'Food & Dining' => ['ZOMATO', 'SWIGGY', 'BLINKIT', 'ZEPTO', 'DOMINO', 'PIZZAHUT', 'KFC'],
            'Travel & Transit' => ['IRCTC', 'UBER', 'OLA', 'MAKEMYTRIP', 'REDBUS', 'RAPIDO', 'YATRA', 'GOIBIBO', 'CLEARTRIP'],
            'Entertainment & OTT' => ['NETFLIX', 'HOTSTAR', 'SPOTIFY', 'JIOSAAVN', 'SONYLIV', 'ZEE5', 'PRIME', 'BOOKMYSHOW'],
            'Govt & Utility Services' => ['FASTAG', 'NETC', 'UIDAI', 'EPFO', 'INCOMETAX', 'BSES', 'BESCOM', 'MAHAVITARAN', 'PARIVAHAN'],
            'Telecom & Recharge' => ['AIRTEL', 'JIO', 'VODAFONE', 'VI', 'BSNL']
        ];
        foreach ($appMap as $category => $keywords) {
            foreach ($keywords as $kw) {
                if (stripos($addr, $kw) !== false) {
                    if (!in_array($kw, $detectedAppsByCategory[$category])) {
                        $detectedAppsByCategory[$category][] = $kw;
                    }
                    break;
                }
            }
        }

        // 14. LAST 24 HOURS ACTIVITIES & TIMELINE
        if ($timestamp >= $twentyFourHoursAgo) {
            $isOtp = (bool)preg_match('/(?:otp|one[\s\-]*time\s*password|verification\s*code|login\s*code|auth(?:entication)?\s*code|security\s*code)\b/i', $body);
            $preview = (strlen($body) > 65) ? substr($body, 0, 65) . '...' : $body;

            if ($isOtp) {
                $otp24hCount++;
                // Keep only top 2 unique recent OTP previews in timeline
                if ($otp24hCount <= 2 && !in_array($preview, $last24hActivities, true)) {
                    $last24hActivities[] = $preview;
                }
            } else {
                if (!in_array($preview, $last24hActivities, true)) {
                    $last24hActivities[] = $preview;
                }
            }

            $hour = (int)date('G', $timestamp);
            $eventLabel = '';
            if (preg_match('/(?:debited|paid|sent)\s*(?:rs\.?|inr|₹)?\s*([\d,]+(?:\.\d{2})?)/i', $body, $dm)) {
                $eventLabel = '₹' . $dm[1] . ' Debit/Payment';
                $partyStr = '';
                if (preg_match('/(?:to|for UPI to)\s+([a-zA-Z0-9\s.]+?)(?:\s+on|\.|\n|$)/i', $body, $pm)) {
                    $partyStr = ' to ' . ucwords(strtolower(trim($pm[1])));
                }
                $snapshots['debit'] = '💳 Payment: ₹' . $dm[1] . $partyStr;
                $hasDebit = true;
            } elseif (preg_match('/(?:credited|received)\s*(?:rs\.?|inr|₹)?\s*([\d,]+(?:\.\d{2})?)/i', $body, $cm)) {
                $eventLabel = '₹' . $cm[1] . ' Credit';
                $snapshots['credit'] = '💰 Payment Received: ₹' . $cm[1];
                $hasCredit = true;
            } elseif (preg_match('/(?:otp|code|one time password)\s*(?:is)?\s*[:\s]*(\d+)/i', $body)) {
                $eventLabel = 'Security OTP';
                $snapshots['otp'] = '🔑 App Authentication / OTP';
            } elseif (preg_match('/(order|delivered|out for delivery|shipped)/i', $body)) {
                $eventLabel = 'Shopping/Order Update';
                $snapshots['order'] = '📦 Delivery & Order Active';
                $hasOrders = true;
            } elseif (preg_match('/(recharge|data balance|pack active|expir)/i', $body)) {
                $eventLabel = 'Telecom Alert';
                $snapshots['recharge'] = '📱 Telecom & Data Pack Alert';
            } else {
                $eventLabel = 'Activity Alert';
            }

            if ($hour >= 5 && $hour < 12) {
                $morningEvents[] = $eventLabel;
            } elseif ($hour >= 12 && $hour < 18) {
                $dayEvents[] = $eventLabel;
            } else {
                $eveningEvents[] = $eventLabel;
            }
        }
    }

    // If excessive OTPs were detected in 24h, append a neat summary item
    if ($otp24hCount > 2) {
        $extraOtps = $otp24hCount - 2;
        $last24hActivities[] = "🔑 +{$extraOtps} more OTP / verification codes received in last 24h (Total: {$otp24hCount})";
    }

    // Limit total timeline activities to max 12 items to prevent page clutter
    if (count($last24hActivities) > 12) {
        $last24hActivities = array_slice($last24hActivities, 0, 12);
    }

    // Clean up detected apps (remove empty categories)
    $finalApps = [];
    foreach ($detectedAppsByCategory as $cat => $apps) {
        if (!empty($apps)) {
            $finalApps[$cat] = $apps;
        }
    }

    // Fallback for timeline if exactly 24h was quiet but device has recent messages
    if (empty($last24hActivities) && !empty($messages)) {
        $recentSlice = array_slice($messages, 0, 8);
        $fallbackOtp = 0;
        foreach ($recentSlice as $rm) {
            $rBody = trim((string)$rm['body']);
            $isRBodyOtp = (bool)preg_match('/(?:otp|one[\s\-]*time\s*password|verification\s*code|login\s*code)\b/i', $rBody);
            if ($isRBodyOtp) {
                $fallbackOtp++;
                if ($fallbackOtp > 1) continue;
            }
            $prev = (strlen($rBody) > 65) ? substr($rBody, 0, 65) . '...' : $rBody;
            if (!in_array($prev, $last24hActivities, true)) {
                $last24hActivities[] = $prev;
            }
            if (empty($snapshots)) {
                if (preg_match('/(?:debited|paid)\s*(?:rs\.?|inr|₹)?\s*([\d,]+)/i', $rBody, $dm)) {
                    $snapshots['debit'] = '💳 Recent Payment: ₹' . $dm[1];
                } elseif (preg_match('/(?:credited|received)\s*(?:rs\.?|inr|₹)?\s*([\d,]+)/i', $rBody, $cm)) {
                    $snapshots['credit'] = '💰 Recent Credit: ₹' . $cm[1];
                }
            }
        }
    }

    // Ensure snapshot markers exist
    if (empty($snapshots)) {
        if (!empty($last24hActivities)) {
            $snapshots['active'] = '📱 Device Active on Network';
            $snapshots['routine'] = '⚡ Digital Activity Detected';
        }
    }

    // Dynamic Mood of the Day (Morning, Day, Evening, Overall)
    $mood = [
        'morning' => !empty($morningEvents) 
            ? 'Active – ' . implode(', ', array_slice(array_unique($morningEvents), 0, 2)) 
            : 'Quiet / No morning notifications',
        'day' => !empty($dayEvents) 
            ? 'Active – ' . implode(', ', array_slice(array_unique($dayEvents), 0, 2)) 
            : 'Quiet / Moderate afternoon',
        'evening' => !empty($eveningEvents) 
            ? 'Active – ' . implode(', ', array_slice(array_unique($eveningEvents), 0, 2)) 
            : 'Relaxed / Low evening traffic',
        'overall' => ($hasDebit || $hasCredit) 
            ? 'Active – Financial & UPI Transactions' 
            : ($hasOrders ? 'Active – Consumer Orders & Deliveries' : (!empty($last24hActivities) ? 'Active – Routine Digital Engagement' : 'Normal / Routine Lifestyle'))
    ];

    // Dynamic lifestyle summary based on actual counts
    $lifestylePersona = null;
    if ($totalSmsCount > 0) {
        $lifestylePersona = "Analyzed {$totalSmsCount} messages for this device. Detected {$shoppingSmsCount} shopping alerts and {$deliverySmsCount} delivery updates.";
    }

    // If primaryPhone is still null, pick from detectedSimNumbers or alternate numbers
    if (!$primaryPhone && !empty($detectedSimNumbers)) {
        $simKeys = array_keys($detectedSimNumbers);
        $primaryPhone = $simKeys[0];
    }

    $allExtractedKeys = array_unique(array_merge(
        array_keys($detectedSimNumbers),
        array_keys($personalContacts),
        array_keys($deliveryContacts),
        array_keys($upiContacts),
        array_keys($otherFoundNumbers)
    ));

    return [
        'profile' => [
            'name' => $extractedName ?: ($tracedName ?? null),
            'phone' => $primaryPhone,
            'alternate' => !empty($alternateNumbers) ? implode(', ', array_unique($alternateNumbers)) : null,
            'email' => $extractedEmail,
            'address' => $extractedAddress,
            'relations' => $contactsRelations,
            'sim_numbers' => array_values($detectedSimNumbers)
        ],
        'phone_intelligence' => [
            'sim_numbers'        => array_values($detectedSimNumbers),
            'personal_contacts'  => array_values($personalContacts),
            'delivery_contacts'  => array_values($deliveryContacts),
            'upi_contacts'       => array_values($upiContacts),
            'other_numbers'      => array_values($otherFoundNumbers),
            'total_unique'       => count($allExtractedKeys)
        ],
        'travel' => $travelBookings,
        'shopping' => $ordersShopping,
        'food' => $ordersFood,
        'couriers' => $couriers,
        'last24h' => [
            'activities' => $last24hActivities,
            'mood' => $mood,
            'snapshot' => array_values($snapshots)
        ],
        'schedule_tracker' => $scheduleTracker,
        'fastag_challan' => [
            'fastag' => !empty($fastagRecords) ? $fastagRecords[0] : null,
            'challans' => !empty($challanRecords) ? $challanRecords : null
        ],
        'app_usage' => $finalApps,
        'daily_alerts' => [
            'recharge' => $rechargeAlert,
            'deliveries' => !empty($deliveryAlerts) ? implode(', ', array_slice($deliveryAlerts, 0, 3)) : null,
            'emergency' => !empty($emergencyAlerts) ? implode(', ', $emergencyAlerts) : null
        ],
            'lifestyle_summary' => $lifestylePersona
        ];
    } catch (Throwable $e) {
        error_log("runParentalAnalysis failed: " . $e->getMessage());
        return null;
    }
}