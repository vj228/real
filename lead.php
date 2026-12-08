<?php

declare(strict_types=1);

/**
 * Agent lead page for one house. Same id as house.php: /lead.php?id=2548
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
if ($id <= 0) {
    http_response_code(400);
    echo 'Add a listing id, for example /lead.php?id=2548';
    exit;
}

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

// Pull both directions so each buyer question can show the bot reply that followed it.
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
$pendingOutByPhone = [];
foreach ($all as $row) {
    $dir = (string) ($row['direction'] ?? '');
    $phone = trim((string) ($row['buyer_phone'] ?? ''));
    if ($dir === 'out') {
        if ($phone === '') {
            continue;
        }
        if (!isset($pendingOutByPhone[$phone])) {
            $pendingOutByPhone[$phone] = [];
        }
        $pendingOutByPhone[$phone][] = (string) ($row['message'] ?? '');
        continue;
    }
    if ($dir !== 'in') {
        continue;
    }

    // Match this question to the next unused outbound to the same phone.
    $reply = null;
    if ($phone !== '' && !empty($pendingOutByPhone[$phone])) {
        // Outbounds are collected in order; after an inbound, the next out is usually the reply.
        // Rebuild pairing in a second pass below.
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

// Second pass: for each inbound, attach the first outbound with a higher id from same phone.
$outs = [];
foreach ($all as $row) {
    if (($row['direction'] ?? '') !== 'out') {
        continue;
    }
    $phone = trim((string) ($row['buyer_phone'] ?? ''));
    if ($phone === '') {
        continue;
    }
    $outs[$phone][] = $row;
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
            // Also prefer cannot_answer from the outbound row when set.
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

// Newest first for agents.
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
