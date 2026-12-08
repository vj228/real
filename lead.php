<?php

declare(strict_types=1);

/**
 * Agent leads:
 *   /lead.php         — all buyers by phone (latest first); click phone → listing detail
 *   /lead.php?id=2548 — Q&A for one listing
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

$pdo = db_pdo_connect();
if ($pdo === null) {
    http_response_code(500);
    echo 'Database connection failed.';
    exit;
}

$id = isset($_GET['id']) ? (int) $_GET['id'] : 0;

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
    $listingStmt = $pdo->prepare(
        "SELECT l.listing_id, z.address
         FROM sms_leads l
         LEFT JOIN zillow_sale_listings z ON z.id = l.listing_id
         WHERE l.buyer_phone = ? AND l.listing_id > 0
         ORDER BY l.id DESC
         LIMIT 1"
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
        $listingStmt->execute([$phone]);
        $latest = $listingStmt->fetch(PDO::FETCH_ASSOC) ?: null;
        $lastInStmt->execute([$phone]);
        $lastMsg = (string) ($lastInStmt->fetchColumn() ?: '');

        $indexRows[] = [
            'buyer_phone' => $phone,
            'last_at' => (string) ($pr['last_at'] ?? ''),
            'question_count' => (int) ($pr['question_count'] ?? 0),
            'need_count' => (int) ($pr['need_count'] ?? 0),
            'listing_id' => (int) ($latest['listing_id'] ?? 0),
            'address' => (string) ($latest['address'] ?? ''),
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
        <p class="lead-sub">Grouped by phone number · newest activity first. Click a phone to open that buyer’s listing thread.</p>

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
                            $href = $listingId > 0 ? '/lead.php?id=' . $listingId : '';
                            ?>
                            <tr class="<?= $need ? 'is-need' : '' ?>">
                                <td><?= lead_h($when !== '' ? date('M j, Y g:ia', strtotime($when)) : '—') ?></td>
                                <td class="lead-phone">
                                    <?php if ($href !== ''): ?>
                                        <a href="<?= lead_h($href) ?>"><?= lead_h($phoneLabel) ?></a>
                                    <?php else: ?>
                                        <?= lead_h($phoneLabel) ?>
                                    <?php endif; ?>
                                    <?php if ($need): ?><span class="lead-badge">Needs help</span><?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($listingId > 0): ?>
                                        <p class="lead-addr">
                                            <a href="/lead.php?id=<?= $listingId ?>" style="color:inherit;text-decoration:none;font-weight:600;">
                                                <?= lead_h($r['address'] !== '' ? $r['address'] : ('Listing #' . $listingId)) ?>
                                            </a>
                                        </p>
                                    <?php else: ?>
                                        <p class="lead-addr">No listing picked yet</p>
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

// ---------- Detail: one listing ----------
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

$stmt = $pdo->prepare(
    "SELECT id, buyer_phone, direction, message, cannot_answer, created_at
     FROM sms_leads
     WHERE listing_id = ?
     ORDER BY id ASC
     LIMIT 2000"
);
$stmt->execute([$id]);
$all = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

/** @var list<array{id:int,buyer_phone:string,message:string,cannot_answer:int,created_at:string,reply:?string}> $rows */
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

$rows = array_reverse($rows);

$needCount = 0;
foreach ($rows as $r) {
    if ((int) ($r['cannot_answer'] ?? 0) === 1) {
        $needCount++;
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
        }
        .lead-table tr.is-need { background: #fff8f3; }
        .lead-badge {
            display: inline-block;
            margin-bottom: 6px;
            padding: 2px 8px;
            border-radius: 999px;
            font-size: 0.72rem;
            font-weight: 700;
            background: #ffe8d6;
            color: #9a3412;
        }
        .lead-empty { padding: 28px 18px; color: var(--muted); line-height: 1.45; }
        .lead-q {
            margin: 0 0 8px;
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
        .lead-a strong {
            color: var(--accent-dark);
            font-weight: 700;
        }
        .lead-phone a { color: var(--accent-dark); font-weight: 700; text-decoration: none; }
        .lead-phone a:hover { text-decoration: underline; }
        @media (max-width: 640px) {
            .lead-table th:nth-child(1),
            .lead-table td:nth-child(1) { display: none; }
        }
    </style>
</head>
<body>
<main class="lead-page">
    <div class="container">
        <header class="site-header">
            <a class="site-logo" href="/">yHome.ai</a>
            <div class="site-header-actions">
                <a href="/lead.php" class="button">All leads</a>
                <a href="/house.php?id=<?= $id ?>" class="button button-nav-cta">View listing</a>
            </div>
        </header>

        <h1>Buyer leads</h1>
        <p class="lead-sub">
            <?= lead_h($address) ?>
            <?php if ($agentName !== ''): ?>
                <br>Listed by <?= lead_h($agentName) ?><?= $broker !== '' ? ' · ' . lead_h($broker) : '' ?>
            <?php endif; ?>
        </p>

        <div class="lead-stats">
            <div class="lead-stat"><b><?= count($rows) ?></b><span>Buyer questions</span></div>
            <div class="lead-stat"><b><?= $needCount ?></b><span>Need your help</span></div>
        </div>

        <div class="lead-card">
            <?php if ($rows === []): ?>
                <p class="lead-empty">No buyer questions yet for this home. When someone texts about this listing, their phone number and question will appear here.</p>
            <?php else: ?>
                <table class="lead-table">
                    <thead>
                        <tr>
                            <th>Date</th>
                            <th>Phone</th>
                            <th>Question + reply</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($rows as $r): ?>
                            <?php
                            $need = (int) ($r['cannot_answer'] ?? 0) === 1;
                            $phone = trim((string) ($r['buyer_phone'] ?? ''));
                            $phoneLabel = lead_phone($phone);
                            $when = (string) ($r['created_at'] ?? '');
                            $reply = trim((string) ($r['reply'] ?? ''));
                            ?>
                            <tr class="<?= $need ? 'is-need' : '' ?>">
                                <td><?= lead_h($when !== '' ? date('M j, Y g:ia', strtotime($when)) : '—') ?></td>
                                <td class="lead-phone">
                                    <?php if ($phone !== ''): ?>
                                        <a href="tel:<?= lead_h(preg_replace('/[^\d+]/', '', $phone) ?: $phone) ?>"><?= lead_h($phoneLabel) ?></a>
                                    <?php else: ?>
                                        —
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($need): ?><span class="lead-badge">Needs your reply</span><br><?php endif; ?>
                                    <p class="lead-q"><?= lead_h((string) ($r['message'] ?? '')) ?></p>
                                    <?php if ($reply !== ''): ?>
                                        <p class="lead-a"><strong>Reply:</strong> <?= lead_h($reply) ?></p>
                                    <?php else: ?>
                                        <p class="lead-a"><strong>Reply:</strong> —</p>
                                    <?php endif; ?>
                                </td>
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
