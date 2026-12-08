<?php

declare(strict_types=1);

/**
 * Agent leads:
 *   /lead.php              — all buyers by phone (latest first; all addresses)
 *   /lead.php?phone=+1...  — full SMS thread for one buyer (all homes)
 *   /lead.php?id=2548      — one card per buyer on this listing (this home’s Q&A;
 *                            other homes shown as “Also looking at”)
 */

require_once __DIR__ . '/pdo_connect.php';

function lead_h(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}

function lead_phone(?string $phone): string
{
    $phone = trim((string) $phone);
    if (preg_match('/^\+1(\d{10})$/', $phone, $m)) {
        return '(' . substr($m[1], 0, 3) . ') ' . substr($m[1], 3, 3) . '-' . substr($m[1], 6);
    }
    return $phone !== '' ? $phone : '—';
}

/** Normalize query phone to E.164-ish +1XXXXXXXXXX when possible. */
function lead_normalize_phone(?string $phone): string
{
    $phone = trim((string) $phone);
    $digits = preg_replace('/\D+/', '', $phone) ?? '';
    if (strlen($digits) === 11 && str_starts_with($digits, '1')) {
        return '+' . $digits;
    }
    if (strlen($digits) === 10) {
        return '+1' . $digits;
    }
    return $phone;
}

/**
 * Pair inbound questions with the next outbound reply (same phone).
 *
 * @param list<array<string,mixed>> $all
 * @return list<array{id:int,buyer_phone:string,message:string,cannot_answer:int,created_at:string,reply:?string,listing_id:int}>
 */
function lead_pair_rows(array $all): array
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

$pdo = db_pdo_connect();
if ($pdo === null) {
    http_response_code(500);
    echo 'Database connection failed.';
    exit;
}

$id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
$phoneParam = lead_normalize_phone(isset($_GET['phone']) ? (string) $_GET['phone'] : '');

// ---------- Phone thread (works even when no listing was picked) ----------
if ($id <= 0 && $phoneParam !== '') {
    $stmt = $pdo->prepare(
        "SELECT id, listing_id, buyer_phone, direction, message, cannot_answer, created_at
         FROM sms_leads
         WHERE buyer_phone = ?
         ORDER BY id ASC
         LIMIT 2000"
    );
    $stmt->execute([$phoneParam]);
    $all = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    if ($all === []) {
        http_response_code(404);
        echo 'No messages for that phone.';
        exit;
    }
    $rows = lead_pair_rows($all);
    $needCount = 0;
    foreach ($rows as $r) {
        if ((int) ($r['cannot_answer'] ?? 0) === 1) {
            $needCount++;
        }
    }
    $phoneLabel = lead_phone($phoneParam);
    $latestListingId = 0;
    $latestAddress = '';
    $phoneListingIds = [];
    foreach (array_reverse($all) as $row) {
        $lid = (int) ($row['listing_id'] ?? 0);
        if ($lid <= 0) {
            continue;
        }
        if ($latestListingId === 0) {
            $latestListingId = $lid;
        }
        $phoneListingIds[$lid] = true;
    }
    $phoneListingIds = array_keys($phoneListingIds);
    $phoneAddressById = [];
    if ($phoneListingIds !== []) {
        $ph = implode(',', array_fill(0, count($phoneListingIds), '?'));
        $st = $pdo->prepare("SELECT id, address FROM zillow_sale_listings WHERE id IN ($ph)");
        $st->execute($phoneListingIds);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $lr) {
            $phoneAddressById[(int) $lr['id']] = (string) ($lr['address'] ?? '');
        }
        $latestAddress = $phoneAddressById[$latestListingId] ?? '';
    }
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Buyer thread — <?= lead_h($phoneLabel) ?> — yHome</title>
    <meta name="robots" content="noindex,nofollow">
    <link rel="stylesheet" href="/style.css">
    <style>
        .lead-page { min-height: 100vh; padding-bottom: 64px; background: linear-gradient(180deg, #fff 0%, #f7fbf8 100%); }
        .lead-page .container { padding-top: 24px; max-width: 960px; }
        .lead-page h1 { margin: 8px 0 8px; font-size: clamp(1.45rem, 3vw, 1.9rem); letter-spacing: -0.03em; line-height: 1.2; }
        .lead-sub { margin: 0 0 20px; color: var(--muted); line-height: 1.45; }
        .lead-sub a { color: var(--accent-dark); font-weight: 700; text-decoration: none; }
        .lead-sub a:hover { text-decoration: underline; }
        .lead-stats { display: flex; flex-wrap: wrap; gap: 10px; margin-bottom: 18px; }
        .lead-stat { background: #fff; border: 1px solid var(--border); border-radius: 12px; padding: 12px 16px; min-width: 130px; }
        .lead-stat b { display: block; font-size: 1.4rem; letter-spacing: -0.02em; }
        .lead-stat span { color: var(--muted); font-size: 0.88rem; }
        .lead-card { background: #fff; border: 1px solid var(--border); border-radius: 14px; overflow: hidden; }
        .lead-table { width: 100%; border-collapse: collapse; font-size: 0.95rem; }
        .lead-table th, .lead-table td { text-align: left; padding: 12px 14px; border-bottom: 1px solid #eef2f0; vertical-align: top; }
        .lead-table th { color: var(--muted); font-size: 0.78rem; text-transform: uppercase; letter-spacing: 0.04em; }
        .lead-table tr.is-need { background: #fff8f3; }
        .lead-badge { display: inline-block; margin-bottom: 6px; padding: 2px 8px; border-radius: 999px; font-size: 0.72rem; font-weight: 700; background: #ffe8d6; color: #9a3412; }
        .lead-q { margin: 0 0 8px; font-weight: 700; white-space: pre-wrap; line-height: 1.4; }
        .lead-a { margin: 0; color: var(--muted); white-space: pre-wrap; line-height: 1.4; }
        .lead-a strong { color: var(--accent-dark); font-weight: 700; }
        .lead-meta { margin: 0 0 6px; color: var(--muted); font-size: 0.82rem; }
        .lead-meta a { color: var(--accent-dark); font-weight: 700; text-decoration: none; }
        .lead-meta a:hover { text-decoration: underline; }
    </style>
</head>
<body>
<main class="lead-page">
    <div class="container">
        <header class="site-header">
            <a class="site-logo" href="/">yHome.ai</a>
            <div class="site-header-actions">
                <a href="/lead.php" class="button">All leads</a>
                <?php if ($latestListingId > 0): ?>
                    <a href="/agent-leads.php?id=<?= $latestListingId ?>" class="button">Agent page</a>
                    <a href="/lead.php?id=<?= $latestListingId ?>" class="button button-nav-cta">Listing thread</a>
                <?php endif; ?>
            </div>
        </header>

        <h1><?= lead_h($phoneLabel) ?></h1>
        <p class="lead-sub">
            Full SMS thread for this buyer (all addresses)
            <?php if ($phoneListingIds === []): ?>
                <br>No listing picked yet
            <?php elseif (count($phoneListingIds) === 1): ?>
                <br>Listing:
                <a href="/agent-leads.php?id=<?= $latestListingId ?>"><?= lead_h($latestAddress !== '' ? $latestAddress : ('#' . $latestListingId)) ?></a>
            <?php else: ?>
                <br><?= count($phoneListingIds) ?> homes · latest:
                <a href="/agent-leads.php?id=<?= $latestListingId ?>"><?= lead_h($latestAddress !== '' ? $latestAddress : ('#' . $latestListingId)) ?></a>
                <?php foreach ($phoneListingIds as $plid): ?>
                    <?php if ($plid === $latestListingId) {
                        continue;
                    } ?>
                    · <a href="/agent-leads.php?id=<?= (int) $plid ?>"><?= lead_h($phoneAddressById[$plid] ?? ('#' . $plid)) ?></a>
                <?php endforeach; ?>
            <?php endif; ?>
        </p>

        <div class="lead-stats">
            <div class="lead-stat"><b><?= count($rows) ?></b><span>Buyer messages</span></div>
            <div class="lead-stat"><b><?= $needCount ?></b><span>Need your help</span></div>
        </div>

        <div class="lead-card">
            <table class="lead-table">
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Question + reply</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $r): ?>
                        <?php
                        $need = (int) ($r['cannot_answer'] ?? 0) === 1;
                        $when = (string) ($r['created_at'] ?? '');
                        $reply = trim((string) ($r['reply'] ?? ''));
                        $lid = (int) ($r['listing_id'] ?? 0);
                        ?>
                        <tr class="<?= $need ? 'is-need' : '' ?>">
                            <td><?= lead_h($when !== '' ? date('M j, Y g:ia', strtotime($when)) : '—') ?></td>
                            <td>
                                <?php if ($need): ?><span class="lead-badge">Needs your reply</span><br><?php endif; ?>
                                <?php if ($lid > 0): ?>
                                    <?php $addrLabel = $phoneAddressById[$lid] ?? ('Listing #' . $lid); ?>
                                    <p class="lead-meta">
                                        <a href="/agent-leads.php?id=<?= $lid ?>"><?= lead_h($addrLabel) ?></a>
                                        · <a href="/lead.php?id=<?= $lid ?>">internal</a>
                                    </p>
                                <?php else: ?>
                                    <p class="lead-meta">No listing yet</p>
                                <?php endif; ?>
                                <p class="lead-q"><?= lead_h((string) ($r['message'] ?? '')) ?></p>
                                <p class="lead-a"><strong>Reply:</strong> <?= lead_h($reply !== '' ? $reply : '—') ?></p>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</main>
</body>
</html>
    <?php
    exit;
}

// ---------- Index: all leads by phone ----------
if ($id <= 0) {
    $phoneRows = $pdo->query(
        "SELECT buyer_phone,
                MAX(id) AS last_id,
                MAX(created_at) AS last_at,
                SUM(direction = 'in') AS question_count,
                SUM(direction = 'in' AND cannot_answer = 1) AS need_count
         FROM sms_leads
         WHERE buyer_phone IS NOT NULL AND buyer_phone != ''
         GROUP BY buyer_phone
         ORDER BY last_id DESC
         LIMIT 500"
    )->fetchAll(PDO::FETCH_ASSOC) ?: [];

    $indexRows = [];
    $listingsStmt = $pdo->prepare(
        "SELECT l.listing_id, MAX(l.id) AS last_id, z.address
         FROM sms_leads l
         LEFT JOIN zillow_sale_listings z ON z.id = l.listing_id
         WHERE l.buyer_phone = ? AND l.listing_id > 0
         GROUP BY l.listing_id, z.address
         ORDER BY last_id DESC
         LIMIT 20"
    );
    $lastInStmt = $pdo->prepare(
        "SELECT message FROM sms_leads
         WHERE buyer_phone = ? AND direction = 'in'
         ORDER BY id DESC LIMIT 1"
    );

    foreach ($phoneRows as $pr) {
        $phone = trim((string) ($pr['buyer_phone'] ?? ''));
        if ($phone === '') {
            continue;
        }
        $listingsStmt->execute([$phone]);
        $homes = $listingsStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $latest = $homes[0] ?? null;
        $lastInStmt->execute([$phone]);
        $lastMsg = (string) ($lastInStmt->fetchColumn() ?: '');

        $indexRows[] = [
            'buyer_phone' => $phone,
            'last_at' => (string) ($pr['last_at'] ?? ''),
            'question_count' => (int) ($pr['question_count'] ?? 0),
            'need_count' => (int) ($pr['need_count'] ?? 0),
            'listing_id' => (int) ($latest['listing_id'] ?? 0),
            'address' => (string) ($latest['address'] ?? ''),
            'homes' => $homes,
            'last_message' => $lastMsg,
        ];
    }

    $totalPhones = count($indexRows);
    $totalNeed = 0;
    foreach ($indexRows as $r) {
        $totalNeed += (int) $r['need_count'];
    }
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>All buyer leads — yHome</title>
    <meta name="robots" content="noindex,nofollow">
    <link rel="stylesheet" href="/style.css">
    <style>
        .lead-page {
            min-height: 100vh;
            padding-bottom: 64px;
            background: linear-gradient(180deg, #fff 0%, #f7fbf8 100%);
        }
        .lead-page .container { padding-top: 24px; max-width: 1000px; }
        .lead-page h1 {
            margin: 8px 0 8px;
            font-size: clamp(1.45rem, 3vw, 1.9rem);
            letter-spacing: -0.03em;
            line-height: 1.2;
        }
        .lead-sub { margin: 0 0 20px; color: var(--muted); line-height: 1.45; }
        .lead-stats { display: flex; flex-wrap: wrap; gap: 10px; margin-bottom: 18px; }
        .lead-stat {
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 12px 16px;
            min-width: 130px;
        }
        .lead-stat b { display: block; font-size: 1.4rem; letter-spacing: -0.02em; }
        .lead-stat span { color: var(--muted); font-size: 0.88rem; }
        .lead-card {
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 14px;
            overflow: hidden;
        }
        .lead-table { width: 100%; border-collapse: collapse; font-size: 0.95rem; }
        .lead-table th, .lead-table td {
            text-align: left;
            padding: 12px 14px;
            border-bottom: 1px solid #eef2f0;
            vertical-align: top;
        }
        .lead-table th {
            color: var(--muted);
            font-size: 0.78rem;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            background: #f8fbf9;
        }
        .lead-table tr.is-need { background: #fff8f3; }
        .lead-empty { padding: 28px 18px; color: var(--muted); line-height: 1.45; }
        .lead-phone a { color: var(--accent-dark); font-weight: 800; text-decoration: none; }
        .lead-phone a:hover { text-decoration: underline; }
        .lead-addr { margin: 0; color: var(--muted); font-size: 0.9rem; line-height: 1.35; }
        .lead-snip {
            margin: 4px 0 0;
            color: var(--text);
            font-size: 0.92rem;
            line-height: 1.35;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            max-width: 28rem;
        }
        .lead-badge {
            display: inline-block;
            margin-left: 6px;
            padding: 2px 8px;
            border-radius: 999px;
            font-size: 0.72rem;
            font-weight: 700;
            background: #ffe8d6;
            color: #9a3412;
            vertical-align: middle;
        }
        @media (max-width: 700px) {
            .lead-table th:nth-child(3),
            .lead-table td:nth-child(3) { display: none; }
        }
    </style>
</head>
<body>
<main class="lead-page">
    <div class="container">
        <header class="site-header">
            <a class="site-logo" href="/">yHome.ai</a>
            <div class="site-header-actions">
                <a href="/houses.php" class="button button-nav-cta">Browse homes</a>
            </div>
        </header>

        <h1>All buyer leads</h1>
        <p class="lead-sub">Grouped by phone number · newest activity first. Click a phone for the full thread. Address links open the shareable agent page (internal view next to each address).</p>

        <div class="lead-stats">
            <div class="lead-stat"><b><?= $totalPhones ?></b><span>Buyers</span></div>
            <div class="lead-stat"><b><?= $totalNeed ?></b><span>Need your help</span></div>
        </div>

        <div class="lead-card">
            <?php if ($indexRows === []): ?>
                <p class="lead-empty">No SMS leads yet.</p>
            <?php else: ?>
                <table class="lead-table">
                    <thead>
                        <tr>
                            <th>Latest</th>
                            <th>Phone</th>
                            <th>Listing</th>
                            <th>Questions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($indexRows as $r): ?>
                            <?php
                            $phone = (string) $r['buyer_phone'];
                            $phoneLabel = lead_phone($phone);
                            $listingId = (int) $r['listing_id'];
                            $when = (string) $r['last_at'];
                            $need = (int) $r['need_count'] > 0;
                            $homes = is_array($r['homes'] ?? null) ? $r['homes'] : [];
                            // Phone thread always — it handles every address this buyer asked about.
                            $href = '/lead.php?phone=' . rawurlencode($phone);
                            ?>
                            <tr class="<?= $need ? 'is-need' : '' ?>">
                                <td><?= lead_h($when !== '' ? date('M j, Y g:ia', strtotime($when)) : '—') ?></td>
                                <td class="lead-phone">
                                    <a href="<?= lead_h($href) ?>"><?= lead_h($phoneLabel) ?></a>
                                    <?php if ($need): ?><span class="lead-badge">Needs help</span><?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($homes === []): ?>
                                        <p class="lead-addr">No listing picked yet</p>
                                    <?php else: ?>
                                        <?php foreach ($homes as $home): ?>
                                            <?php
                                            $hid = (int) ($home['listing_id'] ?? 0);
                                            $haddr = trim((string) ($home['address'] ?? ''));
                                            if ($hid <= 0) {
                                                continue;
                                            }
                                            $label = $haddr !== '' ? $haddr : ('Listing #' . $hid);
                                            ?>
                                            <p class="lead-addr">
                                                <a href="/agent-leads.php?id=<?= $hid ?>" style="color:inherit;text-decoration:none;font-weight:600;">
                                                    <?= lead_h($label) ?>
                                                </a>
                                                <span style="color:var(--muted);font-weight:500;"> · </span>
                                                <a href="/lead.php?id=<?= $hid ?>" style="color:var(--muted);font-weight:500;text-decoration:none;">internal</a>
                                            </p>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                    <?php if (trim((string) $r['last_message']) !== ''): ?>
                                        <p class="lead-snip"><?= lead_h((string) $r['last_message']) ?></p>
                                    <?php endif; ?>
                                </td>
                                <td><?= (int) $r['question_count'] ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
    </div>
</main>
</body>
</html>
    <?php
    exit;
}

// ---------- Detail: one card per buyer on this listing ----------
$stmt = $pdo->prepare(
    'SELECT id, address, listing_agent_name, listing_broker_name
     FROM zillow_sale_listings WHERE id = ? LIMIT 1'
);
$stmt->execute([$id]);
$listing = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
if ($listing === null) {
    http_response_code(404);
    echo 'Listing not found.';
    exit;
}

// Messages about THIS home (what the agent needs on this page).
$stmt = $pdo->prepare(
    "SELECT id, listing_id, buyer_phone, direction, message, cannot_answer, created_at
     FROM sms_leads
     WHERE listing_id = ?
     ORDER BY id ASC
     LIMIT 2000"
);
$stmt->execute([$id]);
$thisListingRows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
$paired = lead_pair_rows($thisListingRows);

// Group Q&A by phone (one buyer = one card).
/** @var array<string, array{phone:string,questions:list<array<string,mixed>>,need:int,last_at:string,last_id:int}> $byPhone */
$byPhone = [];
foreach ($paired as $r) {
    $phone = trim((string) ($r['buyer_phone'] ?? ''));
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

// Other homes each buyer also asked about (signal only — full thread is on ?phone=).
$otherByPhone = [];
$addressById = [$id => (string) ($listing['address'] ?? '')];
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
        $addressById[$lid] = $addr;
        $otherByPhone[$p][] = [
            'id' => $lid,
            'address' => $addr !== '' ? $addr : ('Listing #' . $lid),
        ];
    }
}

// Sort: needs help → shopping multiple homes → most recent activity.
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
$multiShopperCount = 0;
foreach ($buyers as $b) {
    if (!empty($otherByPhone[$b['phone'] ?? ''])) {
        $multiShopperCount++;
    }
}

$address = (string) ($listing['address'] ?? '');
$agentName = trim((string) ($listing['listing_agent_name'] ?? ''));
$broker = trim((string) ($listing['listing_broker_name'] ?? ''));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Buyer leads — <?= lead_h($address) ?> — yHome</title>
    <meta name="robots" content="noindex,nofollow">
    <link rel="stylesheet" href="/style.css">
    <style>
        .lead-page {
            min-height: 100vh;
            padding-bottom: 64px;
            background: linear-gradient(180deg, #fff 0%, #f7fbf8 100%);
        }
        .lead-page .container { padding-top: 24px; max-width: 960px; }
        .lead-page h1 {
            margin: 8px 0 8px;
            font-size: clamp(1.45rem, 3vw, 1.9rem);
            letter-spacing: -0.03em;
            line-height: 1.2;
        }
        .lead-sub { margin: 0 0 20px; color: var(--muted); line-height: 1.45; }
        .lead-stats { display: flex; flex-wrap: wrap; gap: 10px; margin-bottom: 18px; }
        .lead-stat {
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 12px 16px;
            min-width: 130px;
        }
        .lead-stat b { display: block; font-size: 1.4rem; letter-spacing: -0.02em; }
        .lead-stat span { color: var(--muted); font-size: 0.88rem; }
        .lead-empty {
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 14px;
            padding: 28px 18px;
            color: var(--muted);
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
        .buyer-qa li {
            padding: 12px 16px;
            border-bottom: 1px solid #eef2f0;
        }
        .buyer-qa li:last-child { border-bottom: 0; }
        .buyer-when { margin: 0 0 6px; color: var(--muted); font-size: 0.82rem; }
        .lead-q {
            margin: 0 0 6px;
            font-weight: 700;
            white-space: pre-wrap;
            line-height: 1.4;
        }
        .lead-a {
            margin: 0;
            color: var(--muted);
            white-space: pre-wrap;
            line-height: 1.4;
        }
        .lead-a strong { color: var(--accent-dark); font-weight: 700; }
        .buyer-foot {
            padding: 10px 16px;
            border-top: 1px solid #eef2f0;
            font-size: 0.88rem;
        }
        .buyer-foot a { color: var(--accent-dark); font-weight: 700; text-decoration: none; }
        .buyer-foot a:hover { text-decoration: underline; }
    </style>
</head>
<body>
<main class="lead-page">
    <div class="container">
        <header class="site-header">
            <a class="site-logo" href="/">yHome.ai</a>
            <div class="site-header-actions">
                <a href="/lead.php" class="button">All leads</a>
                <a href="/agent-leads.php?id=<?= $id ?>" class="button">Agent page</a>
                <a href="/house.php?id=<?= $id ?>" class="button button-nav-cta">View listing</a>
            </div>
        </header>

        <h1>Buyer leads</h1>
        <p class="lead-sub">
            <?= lead_h($address) ?>
            <?php if ($agentName !== ''): ?>
                <br>Listed by <?= lead_h($agentName) ?><?= $broker !== '' ? ' · ' . lead_h($broker) : '' ?>
            <?php endif; ?>
            <br>Internal view · share <a href="/agent-leads.php?id=<?= $id ?>">agent-leads.php?id=<?= $id ?></a> with the listing agent
        </p>

        <div class="lead-stats">
            <div class="lead-stat"><b><?= $buyerCount ?></b><span>Buyers</span></div>
            <div class="lead-stat"><b><?= $questionCount ?></b><span>Questions here</span></div>
            <div class="lead-stat"><b><?= $needCount ?></b><span>Need your help</span></div>
            <?php if ($multiShopperCount > 0): ?>
                <div class="lead-stat"><b><?= $multiShopperCount ?></b><span>Also viewing other homes</span></div>
            <?php endif; ?>
        </div>

        <?php if ($buyers === []): ?>
            <p class="lead-empty">No buyer questions yet for this home. When someone texts about this listing, they will appear here as a buyer card.</p>
        <?php else: ?>
            <div class="buyer-list">
                <?php foreach ($buyers as $buyer): ?>
                    <?php
                    $phone = (string) ($buyer['phone'] ?? '');
                    $phoneLabel = lead_phone($phone);
                    $need = (int) ($buyer['need'] ?? 0) > 0;
                    $when = (string) ($buyer['last_at'] ?? '');
                    $others = $phone !== '' ? ($otherByPhone[$phone] ?? []) : [];
                    $qCount = count($buyer['questions'] ?? []);
                    $phoneHref = $phone !== '' ? '/lead.php?phone=' . rawurlencode($phone) : '';
                    ?>
                    <article class="buyer-card<?= $need ? ' is-need' : '' ?>">
                        <div class="buyer-head">
                            <p class="buyer-phone">
                                <?php if ($phoneHref !== ''): ?>
                                    <a href="<?= lead_h($phoneHref) ?>"><?= lead_h($phoneLabel) ?></a>
                                <?php else: ?>
                                    Unknown number
                                <?php endif; ?>
                                <?php if ($need): ?><span class="buyer-badge">Needs your reply</span><?php endif; ?>
                            </p>
                            <span class="buyer-head-meta">
                                <?= $qCount ?> question<?= $qCount === 1 ? '' : 's' ?>
                                <?php if ($when !== ''): ?>
                                    · last <?= lead_h(date('M j, g:ia', strtotime($when))) ?>
                                <?php endif; ?>
                            </span>
                        </div>

                        <?php if ($others !== []): ?>
                            <p class="buyer-also">
                                Also looking at:
                                <?php foreach ($others as $i => $oh): ?>
                                    <?php if ($i > 0): ?>, <?php endif; ?>
                                    <a href="/agent-leads.php?id=<?= (int) $oh['id'] ?>"><?= lead_h((string) $oh['address']) ?></a>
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
                                        <?= lead_h($qWhen !== '' ? date('M j, Y g:ia', strtotime($qWhen)) : '—') ?>
                                        <?php if ($qNeed): ?> · needs reply<?php endif; ?>
                                    </p>
                                    <p class="lead-q"><?= lead_h((string) ($r['message'] ?? '')) ?></p>
                                    <p class="lead-a"><strong>Reply:</strong> <?= lead_h($reply !== '' ? $reply : '—') ?></p>
                                </li>
                            <?php endforeach; ?>
                        </ul>

                        <?php if ($phoneHref !== ''): ?>
                            <div class="buyer-foot">
                                <a href="<?= lead_h($phoneHref) ?>">Full SMS thread<?= $others !== [] ? ' (all homes)' : '' ?></a>
                                ·
                                <a href="tel:<?= lead_h(preg_replace('/[^\d+]/', '', $phone) ?: $phone) ?>">Call</a>
                            </div>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</main>
</body>
</html>
