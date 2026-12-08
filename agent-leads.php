<?php

declare(strict_types=1);

/**
 * Agent lead page for one listing (shareable, dynamic):
 *   /agent-leads.php?id=2542
 *
 * Shows live buyer SMS Q&A for that home. Internal all-buyers view stays on /lead.php.
 */

require_once __DIR__ . '/pdo_connect.php';

function al_h(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}

function al_money($v): string
{
    if ($v === null || $v === '') {
        return '';
    }
    return '$' . number_format((float) $v);
}

function al_phone(?string $phone): string
{
    $phone = trim((string) $phone);
    if (preg_match('/^\+1(\d{10})$/', $phone, $m)) {
        return '(' . substr($m[1], 0, 3) . ') ' . substr($m[1], 3, 3) . '-' . substr($m[1], 6);
    }
    return $phone !== '' ? $phone : '—';
}

/** Fake / lab numbers — never show these on the agent-facing leads page. */
function al_is_test_buyer(?string $phone): bool
{
    $phone = trim((string) $phone);
    // Twilio-style 555 test range + sms/test.php buyer.
    return (bool) preg_match('/^\+1555\d{7}$/', $phone);
}

/**
 * @param list<array<string,mixed>> $all
 * @return list<array{id:int,buyer_phone:string,message:string,cannot_answer:int,created_at:string,reply:?string,listing_id:int}>
 */
function al_pair_rows(array $all): array
{
    $rows = [];
    $outs = [];
    foreach ($all as $row) {
        $dir = (string) ($row['direction'] ?? '');
        $phone = trim((string) ($row['buyer_phone'] ?? ''));
        if ($dir === 'out') {
            if ($phone !== '') {
                $outs[$phone][] = $row;
            }
            continue;
        }
        if ($dir !== 'in') {
            continue;
        }
        $rows[] = [
            'id' => (int) ($row['id'] ?? 0),
            'buyer_phone' => $phone,
            'message' => (string) ($row['message'] ?? ''),
            'cannot_answer' => (int) ($row['cannot_answer'] ?? 0),
            'created_at' => (string) ($row['created_at'] ?? ''),
            'reply' => null,
            'listing_id' => (int) ($row['listing_id'] ?? 0),
        ];
    }
    foreach ($rows as &$q) {
        $phone = $q['buyer_phone'];
        $qid = $q['id'];
        if ($phone === '' || empty($outs[$phone])) {
            continue;
        }
        foreach ($outs[$phone] as $i => $out) {
            if ((int) ($out['id'] ?? 0) > $qid) {
                $q['reply'] = (string) ($out['message'] ?? '');
                if ((int) ($out['cannot_answer'] ?? 0) === 1) {
                    $q['cannot_answer'] = 1;
                }
                unset($outs[$phone][$i]);
                $outs[$phone] = array_values($outs[$phone]);
                break;
            }
        }
    }
    unset($q);
    // Oldest first — read like a normal SMS thread.
    return $rows;
}

$id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
if ($id <= 0) {
    http_response_code(400);
    echo 'Add a listing id, for example /agent-leads.php?id=2542';
    exit;
}

$pdo = db_pdo_connect();
if ($pdo === null) {
    http_response_code(500);
    echo 'Database unavailable.';
    exit;
}

$stmt = $pdo->prepare(
    'SELECT id, address, list_price, beds, baths, sqft, img_src,
            listing_agent_name, listing_broker_name, hoa_fee
     FROM zillow_sale_listings WHERE id = ? LIMIT 1'
);
$stmt->execute([$id]);
$listing = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$listing) {
    http_response_code(404);
    echo 'Listing not found.';
    exit;
}

// Prefer agent-checked name from sms_listings when present.
$street = trim(explode(',', (string) ($listing['address'] ?? ''))[0]);
if ($street !== '') {
    $st = $pdo->prepare(
        'SELECT agent_name, agent_phone FROM sms_listings WHERE address LIKE ? ORDER BY id DESC LIMIT 1'
    );
    $st->execute(['%' . $street . '%']);
    $smsRow = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($smsRow && trim((string) ($smsRow['agent_name'] ?? '')) !== '') {
        $listing['listing_agent_name'] = trim((string) $smsRow['agent_name']);
    }
}

$address = (string) ($listing['address'] ?? '');
$streetCity = trim((string) preg_replace('/,\s*[A-Z]{2}\s*\d{5}(?:-\d{4})?\s*$/', '', $address));
$agentName = trim((string) ($listing['listing_agent_name'] ?? ''));
$broker = trim((string) ($listing['listing_broker_name'] ?? ''));
$price = al_money($listing['list_price'] ?? null);
$beds = isset($listing['beds']) && $listing['beds'] !== null && $listing['beds'] !== ''
    ? rtrim(rtrim(number_format((float) $listing['beds'], 1), '0'), '.')
    : '';
$baths = isset($listing['baths']) && $listing['baths'] !== null && $listing['baths'] !== ''
    ? rtrim(rtrim(number_format((float) $listing['baths'], 1), '0'), '.')
    : '';
$sqft = isset($listing['sqft']) && $listing['sqft'] !== null && $listing['sqft'] !== ''
    ? number_format((int) $listing['sqft'])
    : '';
$img = trim((string) ($listing['img_src'] ?? ''));
if ($img === '') {
    $img = '/listing_photos/' . $id . '.jpg';
}
$smsNumber = '+18882882807';
$smsLabel = '+1 (888) 288-2807';
$houseUrl = '/house.php?id=' . $id;
$facts = array_filter([$price, $beds !== '' ? $beds . ' bed' : '', $baths !== '' ? $baths . ' bath' : '', $sqft !== '' ? $sqft . ' sqft' : '']);

// Live Q&A for this listing (every buyer phone that asked).
$stmt = $pdo->prepare(
    "SELECT id, listing_id, buyer_phone, direction, message, cannot_answer, created_at
     FROM sms_leads
     WHERE listing_id = ?
     ORDER BY id ASC
     LIMIT 2000"
);
$stmt->execute([$id]);
$raw = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
$paired = al_pair_rows($raw);

/** @var array<string, array{phone:string,questions:list<array<string,mixed>>,need:int,last_at:string,last_id:int}> $byPhone */
$byPhone = [];
foreach ($paired as $r) {
    $phone = trim((string) ($r['buyer_phone'] ?? ''));
    if (al_is_test_buyer($phone)) {
        continue;
    }
    $key = $phone !== '' ? $phone : '__unknown__';
    if (!isset($byPhone[$key])) {
        $byPhone[$key] = [
            'phone' => $phone,
            'questions' => [],
            'need' => 0,
            'last_at' => '',
            'last_id' => 0,
        ];
    }
    $byPhone[$key]['questions'][] = $r;
    if ((int) ($r['cannot_answer'] ?? 0) === 1) {
        $byPhone[$key]['need']++;
    }
    $qid = (int) ($r['id'] ?? 0);
    if ($qid >= $byPhone[$key]['last_id']) {
        $byPhone[$key]['last_id'] = $qid;
        $byPhone[$key]['last_at'] = (string) ($r['created_at'] ?? '');
    }
}

$otherByPhone = [];
$buyerPhones = array_values(array_filter(array_map(
    static fn(array $b): string => (string) $b['phone'],
    $byPhone
)));
if ($buyerPhones !== []) {
    $ph = implode(',', array_fill(0, count($buyerPhones), '?'));
    $st = $pdo->prepare(
        "SELECT l.buyer_phone, l.listing_id, MAX(l.id) AS last_id, z.address
         FROM sms_leads l
         LEFT JOIN zillow_sale_listings z ON z.id = l.listing_id
         WHERE l.buyer_phone IN ($ph) AND l.listing_id > 0 AND l.listing_id != ?
         GROUP BY l.buyer_phone, l.listing_id, z.address
         ORDER BY last_id DESC"
    );
    $st->execute([...$buyerPhones, $id]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
        $p = trim((string) ($row['buyer_phone'] ?? ''));
        $lid = (int) ($row['listing_id'] ?? 0);
        if ($p === '' || $lid <= 0) {
            continue;
        }
        $addr = trim((string) ($row['address'] ?? ''));
        $otherByPhone[$p][] = [
            'id' => $lid,
            'address' => $addr !== '' ? $addr : ('Listing #' . $lid),
        ];
    }
}

$buyers = array_values($byPhone);
usort($buyers, static function (array $a, array $b) use ($otherByPhone): int {
    $needA = $a['need'] > 0 ? 1 : 0;
    $needB = $b['need'] > 0 ? 1 : 0;
    if ($needA !== $needB) {
        return $needB <=> $needA;
    }
    $multiA = !empty($otherByPhone[$a['phone'] ?? '']) ? 1 : 0;
    $multiB = !empty($otherByPhone[$b['phone'] ?? '']) ? 1 : 0;
    if ($multiA !== $multiB) {
        return $multiB <=> $multiA;
    }
    return ($b['last_id'] ?? 0) <=> ($a['last_id'] ?? 0);
});

$questionCount = count($paired);
$needCount = 0;
foreach ($buyers as $b) {
    $needCount += (int) $b['need'];
}
$buyerCount = count($buyers);

// Latest real inbound for the “lead alert” example.
$alertPhone = '';
$alertQuestion = '';
foreach ($paired as $r) {
    $msg = trim((string) ($r['message'] ?? ''));
    $ph = trim((string) ($r['buyer_phone'] ?? ''));
    if ($msg === '' || $ph === '' || al_is_test_buyer($ph)) {
        continue;
    }
    // Prefer a real question over a bare address paste.
    if (preg_match('/\d{1,6}\s+\S+/', $msg) && strlen($msg) < 80 && !str_contains($msg, '?')) {
        continue;
    }
    $alertPhone = al_phone($ph);
    $alertQuestion = $msg;
    break;
}
if ($alertPhone === '' && $paired !== []) {
    $r = $paired[0];
    $alertPhone = al_phone((string) ($r['buyer_phone'] ?? ''));
    $alertQuestion = (string) ($r['message'] ?? '');
}

$hoaLine = 'Is there an HOA?';
$hoaReply = 'yHome: I can answer HOA and other facts once you ask.';
if (isset($listing['hoa_fee']) && $listing['hoa_fee'] !== null && $listing['hoa_fee'] !== '') {
    $hoa = (float) $listing['hoa_fee'];
    $hoaReply = $hoa <= 0
        ? 'yHome: No, there is no HOA ($0/month).'
        : 'yHome: HOA is $' . number_format($hoa) . '/month.';
}

$shortStreet = $street !== '' ? $street : $streetCity;
$gotItParts = array_filter([
    $shortStreet,
    $beds !== '' ? $beds . ' bed' : '',
    $baths !== '' ? $baths . ' bath' : '',
    $price,
]);
$gotIt = 'yHome: Got it — ' . implode(', ', $gotItParts) . '. What would you like to know about this home?';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Leads — <?= al_h($streetCity) ?> — yHome.ai</title>
    <meta name="description" content="Live buyer SMS questions and lead alerts for <?= al_h($streetCity) ?>.">
    <meta name="robots" content="noindex,nofollow">
    <link rel="stylesheet" href="/style.css">
    <style>
        .al-page { padding-bottom: 48px; }
        .al-hero {
            padding: 0 0 48px;
            background:
                radial-gradient(ellipse 110% 80% at 0% 0%, rgba(46, 157, 120, 0.12), transparent 52%),
                radial-gradient(ellipse 80% 60% at 100% 10%, rgba(200, 167, 107, 0.1), transparent 48%),
                linear-gradient(180deg, #ffffff 0%, #f7fbf8 70%, #edf6f1 100%);
        }
        .al-hero__inner { padding-top: 24px; }
        .al-hero__grid {
            display: grid;
            grid-template-columns: minmax(0, 1fr);
            gap: 28px;
            align-items: end;
            margin-top: 8px;
        }
        @media (min-width: 900px) {
            .al-hero__grid {
                grid-template-columns: minmax(0, 1.05fr) minmax(0, 0.95fr);
                gap: 40px;
                align-items: center;
            }
        }
        .al-hero__title {
            margin: 0 0 14px;
            font-size: clamp(1.85rem, 4.5vw, 2.75rem);
            line-height: 1.1;
            letter-spacing: -0.04em;
            font-weight: 800;
        }
        .al-hero__sub {
            margin: 0 0 22px;
            font-size: clamp(1.05rem, 2.1vw, 1.18rem);
            color: var(--muted);
            line-height: 1.55;
            max-width: 34rem;
        }
        .al-hero__actions { display: flex; flex-wrap: wrap; gap: 12px; align-items: center; }
        .al-hero__photo {
            display: block;
            width: 100%;
            height: clamp(220px, 38vw, 420px);
            object-fit: cover;
            background: #e8eee9;
        }
        @media (min-width: 900px) {
            .al-hero__photo { height: min(420px, 50vh); }
        }
        .al-photo-meta {
            margin-top: 10px;
            color: var(--muted);
            font-size: 0.92rem;
            line-height: 1.4;
        }
        .al-photo-meta strong { color: var(--text); }
        .al-stats { display: flex; flex-wrap: wrap; gap: 10px; margin: 22px 0 0; }
        .al-stat {
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 12px 16px;
            min-width: 120px;
        }
        .al-stat b { display: block; font-size: 1.35rem; letter-spacing: -0.02em; }
        .al-stat span { color: var(--muted); font-size: 0.86rem; }
        .al-section { padding: 56px 0; }
        .al-section--soft { background: linear-gradient(180deg, #f7fbf8 0%, #edf6f1 100%); }
        .al-kicker {
            margin: 0 0 10px;
            font-size: 0.8rem;
            font-weight: 800;
            letter-spacing: 0.06em;
            text-transform: uppercase;
            color: var(--accent-dark);
        }
        .al-section h2 {
            margin: 0 0 12px;
            font-size: clamp(1.45rem, 3vw, 2rem);
            line-height: 1.15;
            letter-spacing: -0.035em;
            font-weight: 800;
        }
        .al-lead {
            margin: 0 0 24px;
            max-width: 40rem;
            color: var(--muted);
            font-size: 1.05rem;
            line-height: 1.55;
        }
        .al-split {
            display: grid;
            grid-template-columns: 1fr;
            gap: 28px;
            align-items: start;
        }
        @media (min-width: 860px) {
            .al-split { grid-template-columns: 1fr 1fr; gap: 36px; }
        }
        .al-phone {
            background: #111827;
            color: #f8fafc;
            border-radius: 28px;
            padding: 18px 14px 22px;
            max-width: 360px;
            box-shadow: 0 24px 50px rgba(15, 23, 42, 0.18);
        }
        .al-phone__bar {
            text-align: center;
            font-size: 0.78rem;
            color: #94a3b8;
            margin-bottom: 14px;
        }
        .al-bubble {
            max-width: 86%;
            padding: 10px 13px;
            border-radius: 18px;
            margin-bottom: 8px;
            font-size: 0.95rem;
            line-height: 1.35;
            white-space: pre-wrap;
        }
        .al-bubble--me {
            margin-left: auto;
            background: #0b84ff;
            color: #fff;
            border-bottom-right-radius: 6px;
        }
        .al-bubble--bot {
            background: #e9e9eb;
            color: #111;
            border-bottom-left-radius: 6px;
        }
        .al-alert {
            border-left: 4px solid var(--accent);
            background: #fff;
            padding: 18px 18px 18px 16px;
            box-shadow: var(--shadow);
        }
        .al-alert__label {
            margin: 0 0 8px;
            font-size: 0.78rem;
            font-weight: 800;
            letter-spacing: 0.05em;
            text-transform: uppercase;
            color: var(--accent-dark);
        }
        .al-alert__body {
            margin: 0;
            font-size: 1.05rem;
            line-height: 1.45;
        }
        .al-alert__note {
            margin: 12px 0 0;
            color: var(--muted);
            font-size: 0.92rem;
            line-height: 1.45;
        }
        .buyer-list { display: flex; flex-direction: column; gap: 14px; }
        .buyer-card {
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 14px;
            overflow: hidden;
        }
        .buyer-card.is-need { border-color: #fdba74; }
        .buyer-head {
            display: flex;
            flex-wrap: wrap;
            align-items: baseline;
            justify-content: space-between;
            gap: 8px 16px;
            padding: 14px 16px 10px;
            border-bottom: 1px solid #eef2f0;
        }
        .buyer-phone { margin: 0; font-size: 1.05rem; font-weight: 800; letter-spacing: -0.02em; }
        .buyer-phone a { color: var(--accent-dark); text-decoration: none; }
        .buyer-phone a:hover { text-decoration: underline; }
        .buyer-head-meta { color: var(--muted); font-size: 0.88rem; }
        .buyer-badge {
            display: inline-block;
            margin-left: 8px;
            padding: 2px 8px;
            border-radius: 999px;
            font-size: 0.72rem;
            font-weight: 700;
            background: #ffe8d6;
            color: #9a3412;
            vertical-align: middle;
        }
        .buyer-also {
            margin: 0;
            padding: 10px 16px;
            background: #f7fbf8;
            border-bottom: 1px solid #eef2f0;
            color: var(--muted);
            font-size: 0.9rem;
            line-height: 1.4;
        }
        .buyer-also a { color: var(--accent-dark); font-weight: 700; text-decoration: none; }
        .buyer-also a:hover { text-decoration: underline; }
        .buyer-qa { list-style: none; margin: 0; padding: 0; }
        .buyer-qa li { padding: 12px 16px; border-bottom: 1px solid #eef2f0; }
        .buyer-qa li:last-child { border-bottom: 0; }
        .buyer-when { margin: 0 0 6px; color: var(--muted); font-size: 0.82rem; }
        .al-q { margin: 0 0 6px; font-weight: 700; white-space: pre-wrap; line-height: 1.4; }
        .al-a { margin: 0; color: var(--muted); white-space: pre-wrap; line-height: 1.4; }
        .al-a strong { color: var(--accent-dark); font-weight: 700; }
        .buyer-foot {
            padding: 10px 16px;
            border-top: 1px solid #eef2f0;
            font-size: 0.88rem;
        }
        .buyer-foot a { color: var(--accent-dark); font-weight: 700; text-decoration: none; }
        .buyer-foot a:hover { text-decoration: underline; }
        .al-empty {
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 14px;
            padding: 28px 18px;
            color: var(--muted);
            line-height: 1.5;
        }
        .al-steps {
            display: grid;
            grid-template-columns: 1fr;
            gap: 22px;
        }
        @media (min-width: 760px) {
            .al-steps { grid-template-columns: repeat(3, 1fr); gap: 28px; }
        }
        .al-step h3 {
            margin: 0 0 8px;
            font-size: 1.12rem;
            letter-spacing: -0.02em;
            font-weight: 800;
        }
        .al-step p { margin: 0; color: var(--muted); line-height: 1.5; }
        .home-text-cta {
            display: inline-block;
            padding: 16px 22px;
            border: 2px solid var(--accent, #2e9d78);
            border-radius: 14px;
            background: #ebf8f1;
            color: var(--accent-dark, #176948);
            font-size: clamp(1.05rem, 2.2vw, 1.2rem);
            font-weight: 800;
            line-height: 1.3;
            text-decoration: none;
            box-shadow: 0 12px 28px rgba(46, 157, 120, 0.18);
        }
        .home-text-cta:hover { background: #dcf2e6; }
        .al-footer-links {
            margin-top: 28px;
            text-align: center;
            font-size: 0.86rem;
        }
        .al-footer-links a {
            color: var(--muted);
            text-decoration: none;
            margin: 0 10px;
        }
        .al-footer-links a:hover { color: var(--accent-dark); }
    </style>
</head>
<body>
<main class="al-page">
    <section class="al-hero">
        <div class="container al-hero__inner">
            <header class="site-header">
                <a class="site-logo" href="/">yHome.ai</a>
                <div class="site-header-actions">
                    <a href="<?= al_h($houseUrl) ?>" class="button button-nav-cta">View listing</a>
                </div>
            </header>

            <div class="al-hero__grid">
                <div>
                    <h1 class="al-hero__title">Buyer leads for this listing</h1>
                    <p class="al-hero__sub">
                        Live SMS questions for <?= al_h($streetCity) ?>.
                        yHome answers instantly — you get the buyer’s number and what they asked.
                    </p>
                    <div class="al-hero__actions">
                        <a class="home-text-cta" href="sms:<?= al_h($smsNumber) ?>?&body=<?= rawurlencode($shortStreet) ?>">Text <?= al_h($smsLabel) ?></a>
                        <a class="button" href="<?= al_h($houseUrl) ?>">Open buyer page</a>
                    </div>
                    <div class="al-stats">
                        <div class="al-stat"><b><?= $buyerCount ?></b><span>Buyers</span></div>
                        <div class="al-stat"><b><?= $questionCount ?></b><span>Questions</span></div>
                        <div class="al-stat"><b><?= $needCount ?></b><span>Need your help</span></div>
                    </div>
                </div>
                <div>
                    <img class="al-hero__photo" src="<?= al_h($img) ?>" alt="<?= al_h($streetCity) ?>"
                         onerror="this.style.display='none'">
                    <p class="al-photo-meta">
                        <strong><?= al_h($streetCity) ?></strong><br>
                        <?= al_h(implode(' · ', $facts)) ?>
                        <?php if ($agentName !== ''): ?>
                            · Listed by <?= al_h($agentName) ?><?= $broker !== '' ? ' · ' . al_h($broker) : '' ?>
                        <?php endif; ?>
                    </p>
                </div>
            </div>
        </div>
    </section>

    <section class="al-section">
        <div class="container">
            <p class="al-kicker">How it works</p>
            <h2>They text. You get the lead.</h2>
            <p class="al-lead">Same flow for every listing — no app, no signup for the buyer.</p>

            <div class="al-split">
                <div class="al-phone" aria-label="Example SMS conversation">
                    <div class="al-phone__bar">Messages · yHome</div>
                    <div class="al-bubble al-bubble--me">Hi</div>
                    <div class="al-bubble al-bubble--bot">yHome: Which home are you asking about? Reply with street, city, state, and ZIP (for example: 323 Santa Rosa Rd, Arcadia, CA 91007).</div>
                    <div class="al-bubble al-bubble--me"><?= al_h($shortStreet) ?></div>
                    <div class="al-bubble al-bubble--bot"><?= al_h($gotIt) ?></div>
                    <div class="al-bubble al-bubble--me"><?= al_h($hoaLine) ?></div>
                    <div class="al-bubble al-bubble--bot"><?= al_h($hoaReply) ?></div>
                </div>

                <div class="al-alert">
                    <p class="al-alert__label">Your lead alert</p>
                    <?php if ($alertPhone !== '' && $alertQuestion !== ''): ?>
                        <p class="al-alert__body">
                            yHome lead for <?= al_h($address) ?>: <?= al_h($alertPhone) ?> asked “<?= al_h($alertQuestion) ?>”
                        </p>
                    <?php else: ?>
                        <p class="al-alert__body">
                            yHome lead for <?= al_h($address) ?>: (buyer phone) asked “(their question)”
                        </p>
                    <?php endif; ?>
                    <p class="al-alert__note">
                        You get the buyer’s number and the exact question — while they already got a fast answer.
                    </p>
                </div>
            </div>
        </div>
    </section>

    <section class="al-section al-section--soft">
        <div class="container">
            <p class="al-kicker">Live leads</p>
            <h2>Buyers asking about <?= al_h($streetCity) ?></h2>
            <p class="al-lead">One card per buyer. Questions about this home only. If they’re shopping other homes, that shows as a short note.</p>

            <?php if ($buyers === []): ?>
                <p class="al-empty">
                    No buyer questions yet for this home.
                    Text <?= al_h($smsLabel) ?> with this address to create the first lead, or share the number on your listing.
                </p>
            <?php else: ?>
                <div class="buyer-list">
                    <?php foreach ($buyers as $buyer): ?>
                        <?php
                        $phone = (string) ($buyer['phone'] ?? '');
                        $phoneLabel = al_phone($phone);
                        $need = (int) ($buyer['need'] ?? 0) > 0;
                        $when = (string) ($buyer['last_at'] ?? '');
                        $others = $phone !== '' ? ($otherByPhone[$phone] ?? []) : [];
                        $qCount = count($buyer['questions'] ?? []);
                        $tel = preg_replace('/[^\d+]/', '', $phone) ?: $phone;
                        ?>
                        <article class="buyer-card<?= $need ? ' is-need' : '' ?>">
                            <div class="buyer-head">
                                <p class="buyer-phone">
                                    <?php if ($phone !== ''): ?>
                                        <a href="tel:<?= al_h($tel) ?>"><?= al_h($phoneLabel) ?></a>
                                    <?php else: ?>
                                        Unknown number
                                    <?php endif; ?>
                                    <?php if ($need): ?><span class="buyer-badge">Needs your reply</span><?php endif; ?>
                                </p>
                                <span class="buyer-head-meta">
                                    <?= $qCount ?> question<?= $qCount === 1 ? '' : 's' ?>
                                    <?php if ($when !== ''): ?>
                                        · last <?= al_h(date('M j, g:ia', strtotime($when))) ?>
                                    <?php endif; ?>
                                </span>
                            </div>

                            <?php if ($others !== []): ?>
                                <p class="buyer-also">
                                    Also looking at:
                                    <?php foreach ($others as $i => $oh): ?>
                                        <?php if ($i > 0): ?>, <?php endif; ?>
                                        <a href="/agent-leads.php?id=<?= (int) $oh['id'] ?>"><?= al_h((string) $oh['address']) ?></a>
                                    <?php endforeach; ?>
                                </p>
                            <?php endif; ?>

                            <ul class="buyer-qa">
                                <?php foreach ($buyer['questions'] as $r): ?>
                                    <?php
                                    $qWhen = (string) ($r['created_at'] ?? '');
                                    $reply = trim((string) ($r['reply'] ?? ''));
                                    $qNeed = (int) ($r['cannot_answer'] ?? 0) === 1;
                                    ?>
                                    <li>
                                        <p class="buyer-when">
                                            <?= al_h($qWhen !== '' ? date('M j, Y g:ia', strtotime($qWhen)) : '—') ?>
                                            <?php if ($qNeed): ?> · needs reply<?php endif; ?>
                                        </p>
                                        <p class="al-q"><?= al_h((string) ($r['message'] ?? '')) ?></p>
                                        <p class="al-a"><strong>Reply:</strong> <?= al_h($reply !== '' ? $reply : '—') ?></p>
                                    </li>
                                <?php endforeach; ?>
                            </ul>

                            <?php if ($phone !== ''): ?>
                                <div class="buyer-foot">
                                    <a href="tel:<?= al_h($tel) ?>">Call buyer</a>
                                    ·
                                    <a href="sms:<?= al_h($tel) ?>">Text buyer</a>
                                </div>
                            <?php endif; ?>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </section>

    <section class="al-section">
        <div class="container">
            <p class="al-kicker">For listing agents</p>
            <h2>How to use this on your listing</h2>
            <div class="al-steps">
                <div class="al-step">
                    <h3>1. Text the number</h3>
                    <p>Ask about <?= al_h($streetCity) ?> yourself. Confirm the answers match your facts.</p>
                </div>
                <div class="al-step">
                    <h3>2. Watch for leads</h3>
                    <p>When a buyer asks, they show up on this page with their number and question. SMS alerts can notify you too.</p>
                </div>
                <div class="al-step">
                    <h3>3. Add one Syndication line</h3>
                    <p>On Zillow Syndication Remarks only: “Questions about this home? Text the number for instant answers.” Never put contact info in Public Remarks.</p>
                </div>
            </div>
        </div>
    </section>

    <div class="al-footer-links">
        <a href="/">Home</a>
        <a href="<?= al_h($houseUrl) ?>">Listing</a>
        <a href="/privacy.php">Privacy</a>
        <a href="/terms.php">Terms</a>
    </div>
</main>
</body>
</html>
