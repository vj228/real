<?php
// yhome.ai/sms/webhook.php
// Twilio incoming SMS -> ask which home (address) -> Gemini listing Q&A -> lead capture -> agent alert
//
// Live at: https://yhome.ai/sms/webhook.php
// The repo is public — never hardcode secrets here. They come from:
//   db.credentials.php      host, name, user, pass   (gitignored; same DB as the rest of the site)
//   ai.credentials.php      gemini_api_key, gemini_model           (gitignored, optional)
//   twilio.credentials.php  twilio_sid, twilio_token               (gitignored, optional)
//   app_secrets DB table    same keys, used when the files above are missing on the server

// sms/test.php includes this file with YH_SMS_TEST defined: Twilio is skipped and replies come back as JSON.
$yhTest = defined('YH_SMS_TEST');
// Web lookups can outlast Twilio's 15s webhook timeout; replies go out via the REST API, so keep running.
ignore_user_abort(true);
set_time_limit(90);

// Browser visits and anything that isn't a Twilio POST get a blank 200.
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || empty($_POST['From']) || empty($_POST['To'])) {
    exit;
}

// ---------------- CONFIG ----------------
$yhRoot = dirname(__DIR__);
require_once $yhRoot . '/helpers/listing_agent.php';
$yhLoad = static function (string $file) use ($yhRoot): array {
    $path = $yhRoot . '/' . $file;
    $cfg = is_readable($path) ? require $path : [];
    return is_array($cfg) ? $cfg : [];
};
$yhDb = $yhLoad('db.credentials.php');
$yhSecrets = $yhLoad('ai.credentials.php') + $yhLoad('twilio.credentials.php');

define('DB_HOST', (string) ($yhDb['host'] ?? 'localhost'));
define('DB_NAME', (string) ($yhDb['name'] ?? ''));
define('DB_USER', (string) ($yhDb['user'] ?? ''));
define('DB_PASS', (string) ($yhDb['pass'] ?? ''));

$db = new PDO(
    'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
    DB_USER, DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
foreach ($db->query("SELECT name, value FROM app_secrets")->fetchAll(PDO::FETCH_KEY_PAIR) as $k => $v) {
    if (empty($yhSecrets[$k])) {
        $yhSecrets[$k] = $v;
    }
}

define('TWILIO_SID',   (string) ($yhSecrets['twilio_sid'] ?? ''));
define('TWILIO_TOKEN', (string) ($yhSecrets['twilio_token'] ?? ''));
define('GEMINI_KEY',   (string) ($yhSecrets['gemini_api_key'] ?? ''));
define('RAPIDAPI_KEY', (string) ($yhSecrets['rapidapi_key'] ?? ''));
// ----------------------------------------

// Reject requests not signed by Twilio, so nobody can spoof From and make us text arbitrary numbers.
// Without a token configured, the webhook stays inert.
function twilioSignatureValid(): bool {
    if (TWILIO_TOKEN === '') {
        return false;
    }
    $sig = $_SERVER['HTTP_X_TWILIO_SIGNATURE'] ?? '';
    $url = 'https://' . ($_SERVER['HTTP_HOST'] ?? 'yhome.ai') . ($_SERVER['REQUEST_URI'] ?? '/sms/webhook.php');
    $params = $_POST;
    ksort($params);
    foreach ($params as $k => $v) {
        $url .= $k . $v;
    }
    $expected = base64_encode(hash_hmac('sha1', $url, TWILIO_TOKEN, true));
    return $sig !== '' && hash_equals($expected, $sig);
}
if (!$yhTest && !twilioSignatureValid()) {
    // TEMP debug — remove after alert test
    $dbgUrl = 'https://' . ($_SERVER['HTTP_HOST'] ?? 'yhome.ai') . ($_SERVER['REQUEST_URI'] ?? '/sms/webhook.php');
    $dbgParams = $_POST;
    ksort($dbgParams);
    foreach ($dbgParams as $k => $v) {
        $dbgUrl .= $k . $v;
    }
    $dbgExpected = TWILIO_TOKEN === '' ? '(empty-token)' : base64_encode(hash_hmac('sha1', $dbgUrl, TWILIO_TOKEN, true));
    error_log('twilio sig fail got=' . ($_SERVER['HTTP_X_TWILIO_SIGNATURE'] ?? '') . ' exp=' . $dbgExpected . ' url=' . $dbgUrl . ' tokenlen=' . strlen(TWILIO_TOKEN));
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, "SIGFAIL got=" . ($_SERVER['HTTP_X_TWILIO_SIGNATURE'] ?? '') . " exp=$dbgExpected tokenlen=" . strlen(TWILIO_TOKEN) . "\nurl=$dbgUrl\n");
    }
    @file_put_contents(__DIR__ . '/_sigdbg.txt', json_encode([
        'host' => $_SERVER['HTTP_HOST'] ?? null,
        'uri' => $_SERVER['REQUEST_URI'] ?? null,
        'https' => $_SERVER['HTTPS'] ?? null,
        'url' => $dbgUrl,
        'tokenlen' => strlen(TWILIO_TOKEN),
        'post_keys' => array_keys($_POST),
        'ts' => date('c'),
    ], JSON_PRETTY_PRINT));
    header('Content-Type: text/xml');
    echo '<Response></Response>';
    exit;
}

$from  = $_POST['From'] ?? '';
$to    = $_POST['To']   ?? '';   // your Twilio number
$body  = trim($_POST['Body'] ?? '');
$upper = strtoupper($body);

// Master switch for agent lead alerts (SMS + email together). OFF by default.
// When false: leads still save and the bot still answers; agents get nothing.
// Flip to true when the listing agent has consented to receive lead alerts.
const LEAD_ALERTS_ENABLED = true;

// Get or create subscriber row (consent tracking)
$stmt = $db->prepare("SELECT * FROM sms_subscribers WHERE buyer_phone = ? AND twilio_number = ? LIMIT 1");
$stmt->execute([$from, $to]);
$sub = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$sub) {
    $stmt = $db->prepare("INSERT INTO sms_subscribers (buyer_phone, twilio_number, status) VALUES (?, ?, 'pending')");
    $stmt->execute([$from, $to]);
    $sub = ['status' => 'pending'];
}
$status = $sub['status'];

function logLead($db, $listingId, $phone, $direction, $message, $cannotAnswer = 0) {
    $stmt = $db->prepare("INSERT INTO sms_leads (listing_id, buyer_phone, direction, message, cannot_answer) VALUES (?, ?, ?, ?, ?)");
    $stmt->execute([$listingId, $phone, $direction, $message, $cannotAnswer ? 1 : 0]);
    return (int) $db->lastInsertId();
}

function flagLeadCannotAnswer($db, $leadId, $listingId = 0) {
    if ($leadId > 0) {
        $db->prepare("UPDATE sms_leads SET cannot_answer = 1, listing_id = IF(listing_id > 0, listing_id, ?) WHERE id = ?")
            ->execute([$listingId, $leadId]);
    }
}

// True when the buyer asked something we couldn't answer from our facts (for day-by-day improvement).
function answerNeedsInfo($answer) {
    $a = strtolower($answer);
    return $answer === ''
        || str_contains($a, "couldn't pull that up")
        || str_contains($a, 'need_info')
        || (bool) preg_match("/\b(i don't have|do not have|don't have|no (idea|information|info|data|record)|not sure|can't tell|cannot tell|isn't available|is not available|aren't available|no .{0,40} (listed|on file|in my (data|records)))\b/i", $answer);
}

function setStatus($db, $from, $to, $status) {
    $stmt = $db->prepare("UPDATE sms_subscribers SET status = ? WHERE buyer_phone = ? AND twilio_number = ?");
    $stmt->execute([$status, $from, $to]);
}

// Registered A2P 10DLC messaging service. Carriers filter (error 30007) texts that don't match the
// campaign's sample messages, and the campaign declares no links or phone numbers in messages.
const MESSAGING_SERVICE_SID = 'MGc049c9b7fadc8cbd2edc5ded01ad15ca';
// Do not put "yhome.ai" in SMS bodies — Twilio/carriers flag that domain (30007) even on toll-free.
const SMS_BRAND = 'yHome';

function smsSafe($text) {
    $text = preg_replace('~(https?://|www\.)\S+~i', '', $text);
    // Strip domains including yhome.ai — that domain string alone triggers 30007.
    // Keep phone numbers so we can share the listing agent's contact when asked.
    $text = preg_replace('/\b[a-z0-9-]+\.(com|net|org|ai|io|co)\b/i', '', $text);
    return trim(preg_replace('/\s{2,}/', ' ', $text));
}

function sendSms($toNumber, $fromNumber, $text, bool $applySafe = true) {
    if (defined('YH_SMS_TEST')) {
        $GLOBALS['yhTestReplies'][] = $applySafe ? smsSafe($text) : $text;
        return '';
    }
    // Prefer the number the buyer texted (toll-free). Messaging Service alone can
    // sticky-send from the old 10DLC and hit carrier filter 30007.
    $fields = [
        'To'   => $toNumber,
        'Body' => $applySafe ? smsSafe($text) : $text,
    ];
    if ($fromNumber !== '') {
        $fields['From'] = $fromNumber;
    } else {
        $fields['MessagingServiceSid'] = MESSAGING_SERVICE_SID;
    }
    $ch = curl_init('https://api.twilio.com/2010-04-01/Accounts/' . TWILIO_SID . '/Messages.json');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERPWD => TWILIO_SID . ':' . TWILIO_TOKEN,
        CURLOPT_POSTFIELDS => http_build_query($fields),
    ]);
    return (string) curl_exec($ch);
}

/** Format +16266740482 → (626) 674-0482 for agent alerts. */
function formatBuyerPhone(string $phone): string
{
    if (preg_match('/^\+1(\d{10})$/', $phone, $m)) {
        return '(' . substr($m[1], 0, 3) . ') ' . substr($m[1], 3, 3) . '-' . substr($m[1], 6);
    }
    return $phone;
}

/** True when this inbound is the buyer's first real question on this listing (not address / hi / yes). */
function isFirstListingQuestion(PDO $db, int $listingId, string $buyerPhone, int $inboundLeadId, string $body): bool
{
    if ($listingId <= 0 || $body === '') {
        return false;
    }
    // Address-only pickups are not "questions".
    if (looksLikeStreetAddress($body) && !str_contains($body, '?')
        && !preg_match('/\b(hoa|tax|school|agent|tour|open house|price|bed|bath)\b/i', $body)) {
        return false;
    }
    if (preg_match('/^(hi|hii+|hello|hey|yo|sup|yes|yeah|yep|yup|sure|ok|okay|y|thanks|thank you)[.!]*$/i', trim($body))) {
        return false;
    }
    $stmt = $db->prepare(
        "SELECT message FROM sms_leads
         WHERE listing_id = ? AND buyer_phone = ? AND direction = 'in' AND id < ?
         ORDER BY id ASC"
    );
    $stmt->execute([$listingId, $buyerPhone, $inboundLeadId]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $msg) {
        $msg = trim((string) $msg);
        if ($msg === '') {
            continue;
        }
        if (preg_match('/^(hi|hii+|hello|hey|yo|sup|yes|yeah|yep|yup|sure|ok|okay|y|thanks|thank you)[.!]*$/i', $msg)) {
            continue;
        }
        if (looksLikeStreetAddress($msg) && !str_contains($msg, '?')
            && !preg_match('/\b(hoa|tax|school|agent|tour|open house|price|bed|bath)\b/i', $msg)) {
            continue;
        }
        // A prior real question already exists for this listing.
        return false;
    }
    return true;
}

/**
 * Once per new lead (first question): SMS + email to listing agent.
 * Skips when LEAD_ALERTS_ENABLED is false, or YH_SMS_TEST (demo / test.php / ask.php).
 * Failures are logged only — never break the buyer reply.
 */
function maybeSendLeadAlerts(
    PDO $db,
    int $listingId,
    array $listing,
    ?array $smsListing,
    string $buyerPhone,
    string $question,
    int $inboundLeadId,
    string $agentPhone,
    string $agentName
): void {
    if (!LEAD_ALERTS_ENABLED) {
        return;
    }
    // Demo /sms/test.php, /demo.php, and /ask.php all define YH_SMS_TEST.
    if (defined('YH_SMS_TEST')) {
        return;
    }
    if ($listingId <= 0 || $buyerPhone === '' || $question === '') {
        return;
    }
    if (!isFirstListingQuestion($db, $listingId, $buyerPhone, $inboundLeadId, $question)) {
        return;
    }

    $agentEmail = trim((string) ($smsListing['agent_email'] ?? ''));
    if ($agentEmail === '') {
        $agentEmail = trim((string) ($listing['listing_agent_email'] ?? ''));
    }
    if ($agentPhone === '' && $agentEmail === '') {
        return;
    }

    $buyerLabel = formatBuyerPhone($buyerPhone);
    $address = trim((string) ($listing['address'] ?? ''));
    $street = trim(explode(',', $address)[0]);
    if ($street === '') {
        $street = $address !== '' ? $address : ('listing #' . $listingId);
    }
    $price = '';
    if (!empty($smsListing['price'])) {
        $price = trim((string) $smsListing['price']);
    } elseif ($listing['list_price'] !== null && $listing['list_price'] !== '') {
        $price = '$' . number_format((float) $listing['list_price']);
    }
    $qShort = $question;
    if (mb_strlen($qShort) > 80) {
        $qShort = mb_substr($qShort, 0, 77) . '...';
    }
    $leadsUrl = 'https://yhome.ai/agent-leads.php?id=' . $listingId;

    // SMS to agent (from toll-free). Keep URL intact — do not run smsSafe.
    if ($agentPhone !== '') {
        $smsBody = "yHome new lead: $buyerLabel asked '$qShort' about $street. Leads: yhome.ai/agent-leads.php?id=$listingId";
        try {
            $raw = sendSms($agentPhone, '+18882882807', $smsBody, false);
            $decoded = json_decode($raw, true);
            if (is_array($decoded) && !empty($decoded['error_code'])) {
                error_log('lead alert SMS failed: ' . $raw);
            }
        } catch (Throwable $e) {
            error_log('lead alert SMS exception: ' . $e->getMessage());
        }
    }

    // Email to agent.
    if ($agentEmail !== '' && filter_var($agentEmail, FILTER_VALIDATE_EMAIL)) {
        $subject = 'New lead: buyer asked about ' . $street;
        $lines = [
            'You have a new lead.',
            '',
            'Buyer: ' . $buyerLabel,
            "Asked: '" . $question . "'",
            'Listing: ' . ($address !== '' ? $address : $street) . ($price !== '' ? ' — ' . $price : ''),
            'The buyer already got an instant answer.',
            '',
            'See all leads: ' . $leadsUrl,
        ];
        $headers = "From: yHome <noreply@yhome.ai>\r\n"
            . "MIME-Version: 1.0\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n";
        try {
            if (!@mail($agentEmail, $subject, implode("\n", $lines), $headers)) {
                error_log('lead alert email failed to ' . $agentEmail);
            }
        } catch (Throwable $e) {
            error_log('lead alert email exception: ' . $e->getMessage());
        }
    }
}

// Strip trailing STOP line (templates often include it; we only keep it on the first outbound).
function stripOptOut($text) {
    return trim(preg_replace('/\s*Reply STOP to opt out\.?/i', '', $text));
}

// Carriers expect opt-out language on the first outbound to each buyer.
function withOptOut($text) {
    $text = stripOptOut($text);
    return rtrim($text) . "\nReply STOP to opt out.";
}

// True when we have not yet sent any outbound SMS to this buyer.
function isFirstBuyerOutbound($db, $buyerPhone) {
    $stmt = $db->prepare("SELECT COUNT(*) FROM sms_leads WHERE buyer_phone = ? AND direction = 'out'");
    $stmt->execute([$buyerPhone]);
    return (int) $stmt->fetchColumn() === 0;
}

// Buyer replies — STOP language only on the first SMS of a conversation (skip on web chat).
function sendBuyerSms($db, $toNumber, $fromNumber, $text) {
    if (defined('YH_SMS_WEB')) {
        $text = stripOptOut($text);
    } elseif (isFirstBuyerOutbound($db, $toNumber)) {
        $text = withOptOut($text);
    } else {
        $text = stripOptOut($text);
    }
    sendSms($toNumber, $fromNumber, $text);
    return $text;
}

// Free-tier daily caps are per model (gemini-3.6-flash allows only ~20/day), so use models with
// higher free limits and fall through to the next one when a model errors or hits its cap.
const SMS_AI_MODELS = ['gemini-3.5-flash-lite', 'gemma-4-31b-it'];

function askGemini($prompt) {
    $req = json_encode(['contents' => [['parts' => [['text' => $prompt]]]]]);
    foreach (SMS_AI_MODELS as $model) {
        $ch = curl_init('https://generativelanguage.googleapis.com/v1beta/models/' . $model . ':generateContent?key=' . GEMINI_KEY);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => $req,
            CURLOPT_TIMEOUT => 40,
        ]);
        $data = json_decode((string) curl_exec($ch), true);
        $text = '';
        foreach ($data['candidates'][0]['content']['parts'] ?? [] as $part) {
            if (empty($part['thought'])) {
                $text .= $part['text'] ?? '';
            }
        }
        if (trim($text) !== '') {
            return trim($text);
        }
    }
    return '';
}

// RapidAPI "Real Estate Zillow.com". Free plan has a hard monthly cap, so only call it for homes
// that aren't in the DB yet, and cache the details per listing in sms_home_facts.
function rapidGet($path, array $params) {
    if (RAPIDAPI_KEY === '') {
        return null;
    }
    $ch = curl_init('https://real-estate-zillow-com.p.rapidapi.com' . $path . '?' . http_build_query($params));
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 25,
        CURLOPT_HTTPHEADER => [
            'x-rapidapi-key: ' . RAPIDAPI_KEY,
            'x-rapidapi-host: real-estate-zillow-com.p.rapidapi.com',
        ],
    ]);
    $data = json_decode((string) curl_exec($ch), true);
    return (int) ($data['status'] ?? 0) === 200 && is_array($data['data'] ?? null) ? $data['data'] : null;
}

// Street-type words used to spot "123 Main St Arcadia" (city after the street type).
const ADDRESS_STREET_TYPES = ['st', 'street', 'ave', 'avenue', 'rd', 'road', 'dr', 'drive', 'blvd', 'ln', 'lane', 'way', 'ct', 'court', 'pl', 'place', 'ter', 'terrace', 'cir', 'circle'];

// House number + street token. Allows ordinal streets like "2335 6th ..." (digit after the number).
const ADDRESS_HOUSE_STREET_RE = '/\b(\d{1,6})\s+(?:\d{1,3}(?:st|nd|rd|th)\b|[A-Za-z])/i';

function looksLikeStreetAddress($text) {
    return (bool) preg_match(ADDRESS_HOUSE_STREET_RE, $text);
}

// True when the buyer included city + state + ZIP (e.g. Arcadia, CA 91007).
function addressHasFullPlace($text) {
    return (bool) preg_match(
        '/\b[A-Za-z][A-Za-z\.\s]{1,40}?,?\s*[A-Z]{2}\s+\d{5}(?:-\d{4})?\b/i',
        $text
    ) || (bool) preg_match(
        '/\b[A-Za-z][A-Za-z\.\s]{1,40}\s+[A-Z]{2}\s+\d{5}(?:-\d{4})?\b/i',
        $text
    );
}

// Back-compat alias used by older call sites in this file.
function addressHasCity($text) {
    return addressHasFullPlace($text);
}

// Normalize buyer/listing address text: lowercase, strip punctuation, drop noise tokens.
// Keeps house number, street name pieces (incl. 6th), city, and ZIP. Ignores direction + street suffix.
function normalizeAddressTokens(string $text): array
{
    $text = strtolower($text);
    $text = preg_replace('/[^a-z0-9\s]/', ' ', $text) ?? '';
    $words = preg_split('/\s+/', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $skip = array_merge(
        ADDRESS_STREET_TYPES,
        ['n', 's', 'e', 'w', 'north', 'south', 'east', 'west', 'ca', 'california', 'the', 'and', 'of']
    );
    $house = null;
    $zip = null;
    $core = [];
    foreach ($words as $w) {
        // First number is always the house (incl. 5-digit streets like 11316).
        // A later 5-digit token is the ZIP — never treat the street number as ZIP.
        if (preg_match('/^\d{1,6}$/', $w)) {
            if ($house === null) {
                $house = $w;
            } elseif (preg_match('/^\d{5}$/', $w)) {
                $zip = $w;
            }
            continue;
        }
        if (preg_match('/^\d{9}$/', $w)) {
            // ZIP+4 with punctuation already stripped (910061234).
            if ($house === null) {
                $house = substr($w, 0, 5);
            } else {
                $zip = substr($w, 0, 5);
            }
            continue;
        }
        if (in_array($w, $skip, true)) {
            continue;
        }
        $core[] = $w;
    }
    return ['house' => $house, 'zip' => $zip, 'core' => array_values(array_unique($core)), 'words' => $words];
}

// Loose match: same house number + shared street-name token; ZIP if the buyer provided one.
// "2335 6th Arcadia ca 91006" matches "2335 S 6th Ave, Arcadia, CA 91006".
// "11316 miloann arcadia" matches "11316 Miloann St, Arcadia, CA 91006".
function addressesMatchLoose(string $buyerText, string $listingAddress): bool
{
    $a = normalizeAddressTokens($buyerText);
    $b = normalizeAddressTokens($listingAddress);
    if ($a['house'] === null || $b['house'] === null || $a['house'] !== $b['house']) {
        return false;
    }
    if ($a['zip'] !== null && $b['zip'] !== null && $a['zip'] !== $b['zip']) {
        return false;
    }
    // Shared core token that isn't only a 2-letter leftover (street name like miloann / 6th).
    $shared = array_intersect($a['core'], $b['core']);
    foreach ($shared as $tok) {
        if (strlen((string) $tok) >= 2) {
            return true;
        }
    }
    return false;
}

// City token from buyer text: after comma, or a known city word in the normalized tokens.
function buyerCityHint($text) {
    if (preg_match('/,\s*([A-Za-z][A-Za-z\s\.]+?)(?:,|\b[A-Z]{2}\b|\b\d{5}\b|$)/', $text, $m)) {
        $city = strtolower(trim($m[1]));
        if ($city !== '') {
            return $city;
        }
    }
    $types = implode('|', ADDRESS_STREET_TYPES);
    if (preg_match('/\b(?:' . $types . ')\b\.?\s+(.+)$/i', $text, $m)) {
        $rest = preg_replace('/\b([A-Z]{2})\b|\b\d{5}(?:-\d{4})?\b/i', '', $m[1]);
        $city = strtolower(trim(preg_replace('/\s+/', ' ', $rest)));
        return $city !== '' ? $city : null;
    }
    return null;
}

// If the buyer named a city, the listing address must include that city.
function cityMatchesListing($userText, $listingAddress) {
    $hint = buyerCityHint($userText);
    if ($hint === null || $hint === '') {
        // Also accept bare city tokens from loose normalization (e.g. "11316 miloann arcadia").
        $a = normalizeAddressTokens($userText);
        $b = normalizeAddressTokens($listingAddress);
        foreach ($a['core'] as $tok) {
            if (strlen($tok) < 4) {
                continue;
            }
            // Skip tokens that look like street names already required by addressesMatchLoose.
            if (in_array($tok, $b['core'], true) && preg_match('/^[a-z]{4,}$/', $tok)) {
                // If buyer included a city-like word present in listing, OK.
                $parts = array_map('trim', explode(',', (string) $listingAddress));
                $listingCity = strtolower($parts[1] ?? '');
                if ($listingCity !== '' && str_contains($listingCity, $tok)) {
                    return true;
                }
            }
        }
        return true;
    }
    $addr = strtolower((string) $listingAddress);
    $parts = array_map('trim', explode(',', (string) $listingAddress));
    $listingCity = strtolower($parts[1] ?? '');
    if ($listingCity !== '' && (str_contains($listingCity, $hint) || str_contains($hint, $listingCity))) {
        return true;
    }
    foreach (preg_split('/\s+/', $hint) as $w) {
        if (strlen($w) >= 3 && !str_contains($addr, $w)) {
            return false;
        }
    }
    return true;
}

// Address text -> Zillow address-search URL, which /v1/property resolves in the same call.
function zillowAddressUrl($text) {
    $text = trim(preg_replace('/\s+/', ' ', $text));
    // Normalize "123 Main St Arcadia CA 91007" -> "123 Main St, Arcadia, CA 91007".
    // Also handles ordinal streets: "2335 6th Arcadia CA 91006".
    if (!str_contains($text, ',')) {
        $streetTypes = implode('|', ADDRESS_STREET_TYPES);
        if (preg_match(
            '/^(.+?\b(?:' . $streetTypes . ')\b\.?)\s+([A-Za-z][A-Za-z\.\s]+?)\s+([A-Z]{2})\s+(\d{5}(?:-\d{4})?)$/i',
            $text,
            $m
        )) {
            $text = trim($m[1]) . ', ' . trim($m[2]) . ', ' . strtoupper($m[3]) . ' ' . $m[4];
        } elseif (preg_match(
            '/^(\d{1,6}\s+\d{1,3}(?:st|nd|rd|th))\s+([A-Za-z][A-Za-z\.\s]+?)\s+([A-Z]{2})\s+(\d{5}(?:-\d{4})?)$/i',
            $text,
            $m
        )) {
            $text = trim($m[1]) . ', ' . trim($m[2]) . ', ' . strtoupper($m[3]) . ' ' . $m[4];
        }
    }
    $slug = trim(preg_replace('/[^A-Za-z0-9,]+/', '-', $text), '-');
    return 'https://www.zillow.com/homes/' . $slug . '_rb/';
}

// Loose street compare for RapidAPI results (direction/suffix optional).
function sameStreetAddress($text, $street) {
    return addressesMatchLoose($text, $street);
}

// Property details for a zpid or Zillow URL (1 API call), trimmed to what the bot needs.
function rapidDetails($zpidOrUrl) {
    $d = rapidGet('/v1/property', ['zpid_or_url' => $zpidOrUrl]);
    if (!$d || empty($d['streetAddress'])) {
        return null;
    }
    return [
        'zpid' => (string) ($d['zpid'] ?? ''),
        'address' => trim("{$d['streetAddress']}, {$d['city']}, {$d['state']} {$d['zipcode']}"),
        'status' => $d['homeStatus'] ?? null,
        'type' => $d['homeType'] ?? null,
        'price' => $d['price'] ?? null,
        'zestimate' => $d['zestimate'] ?? null,
        'rent_zestimate' => $d['rentZestimate'] ?? null,
        'beds' => $d['bedrooms'] ?? null,
        'baths' => $d['bathrooms'] ?? null,
        'sqft' => $d['livingArea'] ?? null,
        'lot_sqft' => $d['lotSize'] ?? null,
        'year_built' => $d['yearBuilt'] ?? null,
        'hoa_monthly' => $d['monthlyHoaFee'] ?? null,
        'tax_assessed' => $d['taxAssessedValue'] ?? null,
        'days_on_zillow' => $d['daysOnZillow'] ?? null,
        'last_sold_price' => $d['lastSoldPrice'] ?? null,
        'open_house' => rapidOpenHouse($d['openHouseSchedule'] ?? []),
        'agent' => $d['attributionInfo']['agentName'] ?? null,
        'img' => $d['responsivePhotos'][0]['url'] ?? ($d['thumb'] ?? null),
        'url' => !empty($d['hdpUrl']) ? 'https://www.zillow.com' . $d['hdpUrl'] : null,
        'description' => mb_substr(trim((string) ($d['description'] ?? '')), 0, 600),
        'row' => rapidListingRow($d),
    ];
}

// Flatten Zillow openHouseSchedule into a short text the AI can use (or null if none listed).
function rapidOpenHouse($schedule) {
    if (!is_array($schedule) || $schedule === []) {
        return null;
    }
    $parts = [];
    foreach ($schedule as $e) {
        if (!is_array($e)) {
            continue;
        }
        $day = trim((string) ($e['startTime'] ?? $e['date'] ?? $e['day'] ?? ''));
        $end = trim((string) ($e['endTime'] ?? ''));
        $line = trim($day . ($end !== '' && $day !== '' ? " – $end" : $end));
        if ($line !== '') {
            $parts[] = $line;
        }
    }
    return $parts ? implode('; ', array_slice($parts, 0, 3)) : null;
}

// zillow_sale_listings columns from the same /v1/property response, matching what cron/rapid.php stores.
function rapidListingRow(array $d) {
    $num = static fn($v) => is_numeric($v) ? (float) $v : null;
    $forSale = ($d['homeStatus'] ?? '') === 'FOR_SALE';
    $price = $forSale ? $num($d['price'] ?? null) : null;
    $zest = $num($d['zestimate'] ?? null);
    $sqft = $num($d['livingArea'] ?? null);

    $images = [];
    foreach ($d['responsivePhotos'] ?? [] as $p) {
        $jpegs = $p['mixedSources']['jpeg'] ?? [];
        $url = $jpegs ? end($jpegs)['url'] : ($p['url'] ?? null);
        if ($url) {
            $images[] = $url;
        }
    }

    $taxPaid = null;
    foreach ($d['taxHistory'] ?? [] as $t) {
        if (is_numeric($t['taxPaid'] ?? null)) {
            $taxPaid = (float) $t['taxPaid'];
            break;
        }
    }
    if ($taxPaid === null && $num($d['taxAssessedValue'] ?? null) && $num($d['propertyTaxRate'] ?? null)) {
        $taxPaid = round($d['taxAssessedValue'] * $d['propertyTaxRate'] / 100, 2);
    }

    $agent = listing_agent_from_rapid_payload($d);
    $agent['phone'] = $agent['phone']
        ?? listing_agent_phone(listing_agent_str($d['attributionInfo']['listingAgentAttributionContact'] ?? null))
        ?? listing_agent_phone(listing_agent_str($d['attributionInfo']['listingAttributionContact'] ?? null));
    $agent['broker'] = $agent['broker'] ?? listing_agent_str($d['brokerageName'] ?? null);
    $hasAgent = $agent['name'] || $agent['phone'] || $agent['email'] || $agent['broker'];

    return [
        'detail_url' => !empty($d['hdpUrl']) ? 'https://www.zillow.com' . $d['hdpUrl'] : null,
        'list_price' => $price,
        'zestimate' => $zest,
        'price_vs_zestimate_pct' => $price && $zest ? round(($price - $zest) / $zest * 100, 2) : null,
        'price_per_sqft' => $price && $sqft ? round($price / $sqft, 2) : null,
        'property_tax_annual' => $taxPaid,
        'tax_assessed_value' => $num($d['taxAssessedValue'] ?? null),
        'hoa_fee' => $num($d['monthlyHoaFee'] ?? null),
        'beds' => $num($d['bedrooms'] ?? null),
        'baths' => $num($d['bathrooms'] ?? null),
        'sqft' => $sqft !== null ? (int) $sqft : null,
        'days_on_zillow' => is_numeric($d['daysOnZillow'] ?? null) ? (int) $d['daysOnZillow'] : null,
        'img_src' => $images[0] ?? null,
        'images_json' => $images ? json_encode($images, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
        'listing_agent_name' => $agent['name'],
        'listing_agent_phone' => $agent['phone'],
        'listing_agent_email' => $agent['email'],
        'listing_broker_name' => $agent['broker'],
        'listing_agent_source' => $hasAgent ? 'rapidapi' : null,
        'listing_agent_raw_json' => $hasAgent ? json_encode([
            'name' => $agent['name'], 'phone' => $agent['phone'], 'email' => $agent['email'], 'broker' => $agent['broker'],
        ], JSON_UNESCAPED_UNICODE) : null,
    ];
}

function saveFacts($db, $listingId, array $facts) {
    unset($facts['row']);
    $open = isset($facts['open_house']) && $facts['open_house'] !== ''
        ? mb_substr(trim((string) $facts['open_house']), 0, 500)
        : null;
    // Keep a manually set open_house if RapidAPI has nothing (or would blank it).
    $stmt = $db->prepare(
        "INSERT INTO sms_home_facts (listing_id, facts_json, open_house) VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE
           facts_json = VALUES(facts_json),
           open_house = IF(VALUES(open_house) IS NULL OR VALUES(open_house) = '', open_house, VALUES(open_house))"
    );
    $stmt->execute([$listingId, json_encode($facts), $open]);
}

// Cached Zillow details for a listing; fetched once (1 API call) if the listing has a real zpid.
// Prefer the open_house column over the JSON blob so manual edits are easy.
function homeFacts($db, $listing) {
    $stmt = $db->prepare("SELECT facts_json, open_house FROM sms_home_facts WHERE listing_id = ?");
    $stmt->execute([$listing['id']]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        $facts = json_decode((string) $row['facts_json'], true) ?: [];
        // Non-null column wins (including '' to clear a stale JSON value).
        if ($row['open_house'] !== null) {
            $col = trim((string) $row['open_house']);
            $facts['open_house'] = $col !== '' ? $col : null;
        }
        return $facts ?: null;
    }
    if (!ctype_digit((string) $listing['zpid'])) {
        return null;
    }
    $facts = rapidDetails($listing['zpid']);
    if ($facts) {
        saveFacts($db, (int) $listing['id'], $facts);
    }
    return $facts;
}

// An address that isn't an active listing: check every row in the DB first (free),
// then RapidAPI (1 call), and save it as an SMS-only listing (is_active = 0, search_query = 'sms')
// so it stays off the public houses page.
function lookupAndSaveListing($db, $text) {
    // Need city + state + ZIP before calling Zillow (avoids wrong-city hits).
    if (!addressHasFullPlace($text)) {
        return null;
    }
    $listing = findListingInText($db, $text, true);
    if ($listing) {
        return $listing;
    }
    $f = rapidDetails(zillowAddressUrl($text));
    if (
        !$f || $f['zpid'] === ''
        || !sameStreetAddress($text, explode(',', $f['address'])[0])
        || !cityMatchesListing($text, $f['address'])
    ) {
        return null;
    }
    $zpid = $f['zpid'];
    $stmt = $db->prepare("SELECT id FROM zillow_sale_listings WHERE zpid = ? LIMIT 1");
    $stmt->execute([$zpid]);
    $id = (int) $stmt->fetchColumn();
    if ($id) {
        return loadListing($db, $id);
    }
    $row = $f['row'];
    $cols = array_keys($row);
    $stmt = $db->prepare("INSERT INTO zillow_sale_listings
        (last_fetched_at, listing_agent_fetched_at, search_query, zpid, address, is_active, " . implode(', ', $cols) . ")
        VALUES (NOW(), " . ($row['listing_agent_source'] ? 'NOW()' : 'NULL') . ", 'sms', ?, ?, 0, "
        . implode(', ', array_fill(0, count($cols), '?')) . ")");
    $stmt->execute(array_merge([$zpid, $f['address']], array_values($row)));
    $id = (int) $db->lastInsertId();
    saveFacts($db, $id, $f);
    return loadListing($db, $id);
}

function twimlOk() {
    if (defined('YH_SMS_TEST')) {
        header('Content-Type: application/json');
        echo json_encode(['replies' => $GLOBALS['yhTestReplies'] ?? []]);
        exit;
    }
    header('Content-Type: text/xml');
    echo '<Response></Response>';
    exit;
}

function loadListing($db, $id) {
    $stmt = $db->prepare("SELECT * FROM zillow_sale_listings WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

// Match a yhome.ai house link or a street address to a listing.
// Normalizes buyer text and matches house number + street name (+ ZIP when provided).
function findListingInText($db, $text, $anyStatus = false) {
    if (preg_match('~house\.php\?id=(\d+)~i', $text, $m)) {
        return loadListing($db, (int) $m[1]);
    }
    $parts = normalizeAddressTokens($text);
    if ($parts['house'] === null) {
        return null;
    }
    $stmt = $db->prepare("SELECT * FROM zillow_sale_listings WHERE "
        . ($anyStatus ? "1" : "(is_active = 1 OR search_query = 'sms')") . " AND address LIKE ?");
    $stmt->execute([$parts['house'] . ' %']);
    $candidates = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (!$candidates) {
        // Also try "123 S ..." style where number isn't at the very start after trim quirks.
        $stmt = $db->prepare("SELECT * FROM zillow_sale_listings WHERE "
            . ($anyStatus ? "1" : "(is_active = 1 OR search_query = 'sms')") . " AND address LIKE ?");
        $stmt->execute(['% ' . $parts['house'] . ' %']);
        $candidates = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    if (!$candidates) {
        return null;
    }
    $matches = [];
    foreach ($candidates as $c) {
        $addr = (string) ($c['address'] ?? '');
        if (!addressesMatchLoose($text, $addr)) {
            continue;
        }
        if (!cityMatchesListing($text, $addr)) {
            continue;
        }
        $matches[] = $c;
    }
    if (count($matches) === 1) {
        return $matches[0];
    }
    if ($matches === []) {
        return null;
    }
    // Prefer ZIP / more token overlap when multiple rows share the house number.
    $best = null;
    $bestScore = -1;
    $tie = false;
    $buyer = normalizeAddressTokens($text);
    foreach ($matches as $c) {
        $list = normalizeAddressTokens((string) $c['address']);
        $score = count(array_intersect($buyer['core'], $list['core']));
        if ($buyer['zip'] && $list['zip'] && $buyer['zip'] === $list['zip']) {
            $score += 5;
        }
        if ($score > $bestScore) {
            [$best, $bestScore, $tie] = [$c, $score, false];
        } elseif ($score === $bestScore) {
            $tie = true;
        }
    }
    return ($best && !$tie) ? $best : null;
}

function listingSummary($l) {
    $price = $l['list_price'] !== null ? '$' . number_format((float) $l['list_price']) : '';
    $beds = $l['beds'] !== null ? rtrim(rtrim((string) $l['beds'], '0'), '.') . ' bed' : '';
    $baths = $l['baths'] !== null ? rtrim(rtrim((string) $l['baths'], '0'), '.') . ' bath' : '';
    $facts = implode(', ', array_filter([$beds, $baths, $price]));
    return $facts === '' ? $l['address'] : "{$l['address']} — $facts";
}

// First-touch copy (brand without .ai — domain string triggers carrier filter 30007).
$askAddress = SMS_BRAND . ": Which home are you asking about? Reply with street, city, state, and ZIP (for example: 323 Santa Rosa Rd, Arcadia, CA 91007).";
$askAddressNeedCity = SMS_BRAND . ": Please re-enter the address with city, state, and ZIP (for example: 323 Santa Rosa Rd, Arcadia, CA 91007).";
$askAddressNotFound = SMS_BRAND . ": I couldn't find that address. Please re-enter it with street, city, state, and ZIP (for example: 323 Santa Rosa Rd, Arcadia, CA 91007).";

// Which house: one named in this message, else the last one this buyer asked about.
$listing = findListingInText($db, $body);
$justPicked = $listing !== null;
if (!$listing) {
    $stmt = $db->prepare("SELECT listing_id FROM sms_leads WHERE buyer_phone = ? AND listing_id > 0 ORDER BY id DESC LIMIT 1");
    $stmt->execute([$from]);
    $lastId = (int) $stmt->fetchColumn();
    $listing = $lastId ? loadListing($db, $lastId) : null;
}
$listingId = $listing ? (int) $listing['id'] : 0;

// Log every inbound message (attach listing_id when we already know the home).
$inboundLeadId = 0;
if ($body !== '') {
    $inboundLeadId = logLead($db, $listingId, $from, 'in', $body);
}

// --- STOP / HELP: Twilio's opt-out handling already sends the registered reply; just record it ---
if (in_array($upper, ['STOP', 'END', 'CANCEL', 'UNSUBSCRIBE', 'QUIT', 'STOPALL', 'OPTOUT', 'REVOKE'], true)) {
    setStatus($db, $from, $to, 'opted_out');
    twimlOk();
}
if (in_array($upper, ['HELP', 'INFO'], true)) {
    twimlOk();
}

// --- START / UNSTOP: Twilio resubscribes them; continue as a normal conversation ---
if (in_array($upper, ['START', 'UNSTOP'], true)) {
        setStatus($db, $from, $to, 'confirmed');
    $status = 'confirmed';
}

// --- Already opted out: stay silent ---
if ($status === 'opted_out') {
    twimlOk();
}

// Texting us first is the opt-in. STOP is handled by Twilio's automatic opt-out reply.
if ($status !== 'confirmed') {
    setStatus($db, $from, $to, 'confirmed');
}

// --- An address that isn't an active listing: check the DB, then RapidAPI, and save it ---
if (!$justPicked && looksLikeStreetAddress($body)) {
    // DB loose-match already ran above. For API lookup, ask for city/state/ZIP if missing.
    if (!addressHasFullPlace($body)) {
        $msg = sendBuyerSms($db, $from, $to, $askAddressNeedCity);
        logLead($db, 0, $from, 'out', $msg);
        twimlOk();
    }
    $listing = lookupAndSaveListing($db, $body);
    if (!$listing) {
        $msg = sendBuyerSms($db, $from, $to, $askAddressNotFound);
        logLead($db, 0, $from, 'out', $msg);
    twimlOk();
    }
    $justPicked = true;
    $listingId = (int) $listing['id'];
}

// --- No house yet: ask for the address ---
if (!$listing) {
    if (looksLikeStreetAddress($body)) {
        $msg = addressHasFullPlace($body) ? $askAddressNotFound : $askAddressNeedCity;
    } else {
        $msg = $askAddress;
    }
    $msg = sendBuyerSms($db, $from, $to, $msg);
    logLead($db, 0, $from, 'out', $msg);
    twimlOk();
}

// --- They just named the house: confirm it ---
if ($justPicked) {
    // Attach address inbound + prior "Which home?" ask so lead.php shows the full pickup.
    if ($inboundLeadId > 0) {
        $db->prepare('UPDATE sms_leads SET listing_id = ? WHERE id = ? AND listing_id = 0')
            ->execute([$listingId, $inboundLeadId]);
    }
    $stmt = $db->prepare(
        "SELECT id FROM sms_leads
         WHERE buyer_phone = ? AND listing_id = 0 AND direction = 'out'
           AND message LIKE ?
         ORDER BY id DESC LIMIT 1"
    );
    $stmt->execute([$from, SMS_BRAND . ': Which home%']);
    $askOutId = (int) $stmt->fetchColumn();
    if ($askOutId > 0) {
        $stmt = $db->prepare(
            "SELECT id FROM sms_leads
             WHERE buyer_phone = ? AND listing_id = 0 AND direction = 'in' AND id < ?
             ORDER BY id DESC LIMIT 1"
        );
        $stmt->execute([$from, $askOutId]);
        $askInId = (int) $stmt->fetchColumn();
        $ids = array_values(array_filter([$askOutId, $askInId]));
        if ($ids) {
            $db->prepare('UPDATE sms_leads SET listing_id = ? WHERE listing_id = 0 AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')')
                ->execute(array_merge([$listingId], $ids));
        }
    }

    $msg = SMS_BRAND . ": Got it — " . listingSummary($listing) . ". What would you like to know about this home?";
    $msg = sendBuyerSms($db, $from, $to, $msg);
    logLead($db, $listingId, $from, 'out', $msg);
    twimlOk();
}

// --- Greeting while a home is already remembered: reply without using Gemini ---
if (preg_match('/^(hi|hii+|hello|hey|yo|sup|good\s*(morning|afternoon|evening))[!?.]*$/i', $body)) {
    $msg = SMS_BRAND . ": Still helping with " . listingSummary($listing) . ". What would you like to know about this home? Reply STOP to opt out.";
    $msg = sendBuyerSms($db, $from, $to, $msg);
    logLead($db, $listingId, $from, 'out', $msg);
    twimlOk();
}

// --- Answer the question with Gemini ---
$stmt = $db->prepare("SELECT total_low, total_high FROM ai_analyses WHERE listing_id = ? ORDER BY analyzed_at DESC, id DESC LIMIT 1");
$stmt->execute([$listingId]);
$estimate = $stmt->fetch(PDO::FETCH_ASSOC);
$agentName = trim((string) ($listing['listing_agent_name'] ?? '')) ?: 'the listing agent';
$agentPhone = trim((string) ($listing['listing_agent_phone'] ?? ''));
$zillow = homeFacts($db, $listing);
if ($zillow) {
    unset($zillow['img'], $zillow['url'], $zillow['address'], $zillow['row']);
}

// Optional agent-checked facts from sms_listings (matched by street address).
$smsListing = null;
$street = trim(explode(',', (string) ($listing['address'] ?? ''))[0]);
if ($street !== '') {
    $stmt = $db->prepare(
        "SELECT agent_name, agent_phone, agent_email, price, beds, baths, sqft, description
         FROM sms_listings WHERE address LIKE ? ORDER BY id DESC LIMIT 1"
    );
    try {
        $stmt->execute(['%' . $street . '%']);
        $smsListing = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Throwable $e) {
        // Older DBs without agent_email — fall back.
        $stmt = $db->prepare(
            "SELECT agent_name, agent_phone, price, beds, baths, sqft, description
             FROM sms_listings WHERE address LIKE ? ORDER BY id DESC LIMIT 1"
        );
        $stmt->execute(['%' . $street . '%']);
        $smsListing = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }
}
if ($smsListing) {
    $agentName = trim((string) ($smsListing['agent_name'] ?? '')) ?: $agentName;
    if (trim((string) ($smsListing['agent_phone'] ?? '')) !== '') {
        $agentPhone = trim((string) $smsListing['agent_phone']);
    }
}

// Last bot reply for this buyer+listing (detect tour-offer follow-ups).
$lastOutMsg = '';
$stmt = $db->prepare(
    "SELECT message FROM sms_leads
     WHERE buyer_phone = ? AND listing_id = ? AND direction = 'out'
     ORDER BY id DESC LIMIT 1"
);
$stmt->execute([$from, $listingId]);
$lastOutMsg = (string) ($stmt->fetchColumn() ?: '');
$offeredTour = (bool) preg_match('/book a tour|have them call you|listing agent will contact you directly/i', $lastOutMsg);
$isYes = (bool) preg_match('/^(yes|yeah|yep|yup|sure|ok|okay|please|y)[.!]*$/i', trim($body));
$asksTour = (bool) preg_match('/\b(tour|schedule|showing|book a (tour|showing)|visit|see the (home|house)|call (me|them))\b/i', $body);
$asksAgent = (bool) preg_match('/\b(agent|realtor|broker|listing\s*agent|agent\s*contact|contact(\s+info|\s+information)?|phone)\b/i', $body);

// Buyer said YES / tour after we offered a callback — confirm once (no loop).
if ($offeredTour && ($isYes || $asksTour)) {
    $who = ($agentName !== '' && strtolower($agentName) !== 'the listing agent') ? $agentName : 'the listing agent';
    if ($agentPhone !== '') {
        $answer = SMS_BRAND . ": Got it — I'll ask $who ($agentPhone) to call you to book a tour.";
    } else {
        $answer = SMS_BRAND . ": Got it — the listing agent will call you to book a tour.";
    }
    $needsInfo = true;
    flagLeadCannotAnswer($db, $inboundLeadId, $listingId);
    $answer = sendBuyerSms($db, $from, $to, $answer);
    logLead($db, $listingId, $from, 'out', $answer, $needsInfo);
    // Fall through to optional AGENT_ALERTS below.
} elseif ($asksAgent || $asksTour) {
    // Agent contact / tour ask — never refuse. Give contact once; don't re-ask the same offer.
    if ($agentPhone !== '') {
        $who = ($agentName !== '' && strtolower($agentName) !== 'the listing agent') ? $agentName : 'the listing agent';
        if ($offeredTour) {
            $answer = SMS_BRAND . ": The listing agent is $who, $agentPhone. Reply YES and I'll have them call you.";
        } else {
            $answer = SMS_BRAND . ": The listing agent is $who, $agentPhone. Want me to have them call you to book a tour?";
        }
        $needsInfo = false;
    } else {
        $answer = SMS_BRAND . ": The listing agent will contact you directly about this home.";
        $needsInfo = true;
        flagLeadCannotAnswer($db, $inboundLeadId, $listingId);
    }
    $answer = sendBuyerSms($db, $from, $to, $answer);
    logLead($db, $listingId, $from, 'out', $answer, $needsInfo);
    // Fall through to optional AGENT_ALERTS below.
} else {
$prompt = "You are a friendly AI assistant for yhome.ai answering a homebuyer by text about the home at {$listing['address']}. "
    . "Facts: list price " . ($listing['list_price'] !== null ? '$' . number_format((float) $listing['list_price']) : 'unknown')
    . ", beds " . ($listing['beds'] ?? 'unknown') . ", baths " . ($listing['baths'] ?? 'unknown')
    . ", sqft " . ($listing['sqft'] ?? 'unknown')
    . ", HOA " . (($listing['hoa_fee'] !== null && $listing['hoa_fee'] !== '') ? ('$' . number_format((float) $listing['hoa_fee']) . '/month') : 'unknown') . ". "
    . "Listing agent name: $agentName. Listing agent phone: " . ($agentPhone !== '' ? $agentPhone : 'not in data') . ". "
    . ($smsListing
        ? "Agent-checked listing facts (preferred when present): "
            . json_encode(array_filter([
                'agent_name' => $smsListing['agent_name'] ?? null,
                'agent_phone' => $smsListing['agent_phone'] ?? null,
                'price' => $smsListing['price'] ?? null,
                'beds' => $smsListing['beds'] ?? null,
                'baths' => $smsListing['baths'] ?? null,
                'sqft' => $smsListing['sqft'] ?? null,
                'description' => $smsListing['description'] ?? null,
            ], static fn($v) => $v !== null && $v !== ''), JSON_UNESCAPED_UNICODE) . ". "
        : '')
    . ($zillow
        ? "Cached listing details (status FOR_SALE means 'price' is the asking price; otherwise the home isn't for sale and 'price' is only an estimate): "
            . json_encode(array_filter($zillow, static fn($v) => $v !== null && $v !== '')) . ". "
        : '')
    . (!$estimate
        ? "No yhome.ai renovation estimate yet. "
        : ((int) $estimate['total_high'] > 0
            ? "yhome.ai AI renovation estimate from listing media: $" . number_format((int) $estimate['total_low']) . " – $" . number_format((int) $estimate['total_high']) . ". "
            : "yhome.ai AI estimate from listing media found no visible renovation work needed (looks move-in ready); hidden issues need an inspection. "))
    . "Answer the buyer's question briefly, like a text message, under 240 characters, plain text. "
    . "Answer ONLY what was asked — do not add unrelated facts (example: if asked about schools, do not mention open house, HOA, or price unless asked). "
    . "Never include links, URLs, or website names. "
    . "If asked for the agent/realtor/broker contact: never refuse. If agent phone is in the facts, give the agent name and phone and offer to connect them or book a tour. If agent phone is not in the facts, say the listing agent will contact the buyer directly and mark NEED_INFO. "
    . "If asked about renovation cost, use the estimate above if available and say clearly it is not a quote. "
    . "For home facts (price, beds, baths, size, year built, lot, HOA, taxes, parking, heating, cooling, schools, vacant, terms, water, sewer, ADU notes, open_house), use only the facts above. Prefer agent-checked listing facts when they conflict with cached details. "
    . "If a fact is missing (open house time, roof age, HVAC age, renovations, appliances, utilities cost, offers, disclosures, flood zone, etc.), say you do not have that yet — do not guess. "
    . "Only mention open house when the buyer asks about open house. If they ask and open_house is missing: if status is FOR_SALE, say no open house is listed right now; if not FOR_SALE, say it isn't currently listed so there is no open house. "
    . "Don't pad answers by repeating beds/baths/sqft unless asked. "
    . "After your text reply, on a new line write exactly OK if you answered from the facts above, or NEED_INFO if you are missing the specific info the buyer asked for. "
    . "Buyer asks: \"$body\"";

$rawAnswer = askGemini($prompt);
$needsInfo = (bool) preg_match('/\bNEED_INFO\b/i', $rawAnswer) || $rawAnswer === '';
$answer = trim(preg_replace('/\b(NEED_INFO|OK)\b/i', '', $rawAnswer));
$answer = $answer === ''
    ? SMS_BRAND . ": Sorry, I couldn't pull that up right now."
    : SMS_BRAND . ": " . rtrim(smsSafe($answer));
if ($needsInfo || answerNeedsInfo($answer)) {
    flagLeadCannotAnswer($db, $inboundLeadId, $listingId);
    $needsInfo = true;
}
$answer = sendBuyerSms($db, $from, $to, $answer);
logLead($db, $listingId, $from, 'out', $answer, $needsInfo);
}

// --- Lead alerts: one SMS + one email on the buyer's first question for this listing ---
maybeSendLeadAlerts(
    $db,
    $listingId,
    $listing,
    $smsListing,
    $from,
    $body,
    $inboundLeadId,
    $agentPhone,
    $agentName
);

twimlOk();
