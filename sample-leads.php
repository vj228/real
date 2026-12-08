<?php

declare(strict_types=1);

/**
 * Public demo for agents: sample buyer SMS leads + lead alert.
 * Live example: Maggie Ly / 11316 Miloann St.
 */

require_once __DIR__ . '/pdo_connect.php';

function sample_h(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}

function sample_money($v): string
{
    if ($v === null || $v === '') {
        return '';
    }
    return '$' . number_format((float) $v);
}

$listingId = 2542;
$listing = [
    'id' => $listingId,
    'address' => '11316 Miloann St, Arcadia, CA 91006',
    'list_price' => 1038000,
    'beds' => 5,
    'baths' => 3,
    'sqft' => 1664,
    'img_src' => '/listing_photos/2542.jpg',
    'listing_agent_name' => 'Maggie Ly',
];

$pdo = db_pdo_connect();
if ($pdo !== null) {
    $stmt = $pdo->prepare(
        'SELECT id, address, list_price, beds, baths, sqft, img_src, listing_agent_name
         FROM zillow_sale_listings WHERE id = ? LIMIT 1'
    );
    $stmt->execute([$listingId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (is_array($row)) {
        $listing = $row;
    }
}

$address = (string) ($listing['address'] ?? '');
$streetCity = trim((string) preg_replace('/,\s*[A-Z]{2}\s*\d{5}(?:-\d{4})?\s*$/', '', $address));
$agentName = trim((string) ($listing['listing_agent_name'] ?? 'Maggie Ly')) ?: 'Maggie Ly';
$price = sample_money($listing['list_price'] ?? null);
$beds = isset($listing['beds']) ? rtrim(rtrim(number_format((float) $listing['beds'], 1), '0'), '.') : '5';
$baths = isset($listing['baths']) ? rtrim(rtrim(number_format((float) $listing['baths'], 1), '0'), '.') : '3';
$sqft = isset($listing['sqft']) ? number_format((int) $listing['sqft']) : '1,664';
$img = trim((string) ($listing['img_src'] ?? '/listing_photos/2542.jpg'));
$smsNumber = '+18882882807';
$smsLabel = '+1 (888) 288-2807';
$houseUrl = '/house.php?id=' . (int) ($listing['id'] ?? $listingId);

// Curated demo leads (not live test traffic). Shows what agents see.
$sampleLeads = [
    [
        'when' => 'Today, 9:14 AM',
        'phone' => '(626) 555-0142',
        'question' => 'Is there an HOA?',
        'answer' => 'No HOA — $0/month.',
        'alert' => true,
    ],
    [
        'when' => 'Today, 8:41 AM',
        'phone' => '(626) 555-0198',
        'question' => 'What are the property taxes?',
        'answer' => '$9,220/year (2026–2027).',
        'alert' => true,
    ],
    [
        'when' => 'Yesterday, 6:22 PM',
        'phone' => '(818) 555-0173',
        'question' => 'How big is the lot?',
        'answer' => '7,906 sq ft (0.1815 acres).',
        'alert' => false,
    ],
    [
        'when' => 'Yesterday, 4:05 PM',
        'phone' => '(323) 555-0116',
        'question' => 'Is there parking?',
        'answer' => '2-car garage, 2 spaces.',
        'alert' => true,
    ],
    [
        'when' => 'Mon, 7:58 PM',
        'phone' => '(562) 555-0139',
        'question' => 'When was the home built?',
        'answer' => 'Built in 1950.',
        'alert' => false,
    ],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sample leads — yHome.ai</title>
    <meta name="description" content="See the buyer SMS questions and lead alerts yHome captures for a live listing — demo for agents.">
    <link rel="stylesheet" href="/style.css">
    <style>
        .sl-page { padding-bottom: 48px; }

        .sl-hero {
            padding: 0 0 56px;
            background:
                radial-gradient(ellipse 110% 80% at 0% 0%, rgba(46, 157, 120, 0.12), transparent 52%),
                radial-gradient(ellipse 80% 60% at 100% 10%, rgba(200, 167, 107, 0.1), transparent 48%),
                linear-gradient(180deg, #ffffff 0%, #f7fbf8 70%, #edf6f1 100%);
        }

        .sl-hero__inner { padding-top: 24px; }

        .sl-hero__grid {
            display: grid;
            grid-template-columns: minmax(0, 1fr);
            gap: 28px;
            align-items: end;
            margin-top: 8px;
        }

        @media (min-width: 900px) {
            .sl-hero__grid {
                grid-template-columns: minmax(0, 1.05fr) minmax(0, 0.95fr);
                gap: 40px;
                align-items: center;
            }
        }

        .sl-hero__title {
            margin: 0 0 14px;
            font-size: clamp(2rem, 4.8vw, 3rem);
            line-height: 1.1;
            letter-spacing: -0.04em;
            font-weight: 800;
        }

        .sl-hero__sub {
            margin: 0 0 22px;
            font-size: clamp(1.05rem, 2.1vw, 1.18rem);
            color: var(--muted);
            line-height: 1.55;
            max-width: 34rem;
        }

        .sl-hero__actions {
            display: flex;
            flex-wrap: wrap;
            gap: 12px;
            align-items: center;
        }

        .sl-hero__photo {
            display: block;
            width: 100%;
            height: clamp(220px, 38vw, 420px);
            object-fit: cover;
        }

        @media (min-width: 900px) {
            .sl-hero__photo { height: min(460px, 54vh); }
        }

        .sl-photo-meta {
            margin-top: 10px;
            color: var(--muted);
            font-size: 0.92rem;
            line-height: 1.4;
        }

        .sl-photo-meta strong { color: var(--text); }

        .sl-section { padding: 64px 0; }
        .sl-section--soft {
            background: linear-gradient(180deg, #f7fbf8 0%, #edf6f1 100%);
        }

        .sl-kicker {
            margin: 0 0 10px;
            font-size: 0.8rem;
            font-weight: 800;
            letter-spacing: 0.06em;
            text-transform: uppercase;
            color: var(--accent-dark);
        }

        .sl-section h2 {
            margin: 0 0 12px;
            font-size: clamp(1.55rem, 3.2vw, 2.15rem);
            line-height: 1.15;
            letter-spacing: -0.035em;
            font-weight: 800;
        }

        .sl-lead {
            margin: 0 0 28px;
            max-width: 38rem;
            color: var(--muted);
            font-size: 1.05rem;
            line-height: 1.55;
        }

        .sl-split {
            display: grid;
            grid-template-columns: 1fr;
            gap: 28px;
            align-items: start;
        }

        @media (min-width: 860px) {
            .sl-split {
                grid-template-columns: 1fr 1fr;
                gap: 36px;
            }
        }

        .sl-phone {
            background: #111827;
            color: #f8fafc;
            border-radius: 28px;
            padding: 18px 14px 22px;
            max-width: 360px;
            box-shadow: 0 24px 50px rgba(15, 23, 42, 0.18);
        }

        .sl-phone__bar {
            text-align: center;
            font-size: 0.78rem;
            color: #94a3b8;
            margin-bottom: 14px;
            letter-spacing: 0.02em;
        }

        .sl-bubble {
            max-width: 86%;
            padding: 10px 13px;
            border-radius: 18px;
            margin-bottom: 8px;
            font-size: 0.95rem;
            line-height: 1.35;
            white-space: pre-wrap;
        }

        .sl-bubble--me {
            margin-left: auto;
            background: #0b84ff;
            color: #fff;
            border-bottom-right-radius: 6px;
        }

        .sl-bubble--bot {
            background: #e9e9eb;
            color: #111;
            border-bottom-left-radius: 6px;
        }

        .sl-alert {
            border-left: 4px solid var(--accent);
            background: #fff;
            padding: 18px 18px 18px 16px;
            box-shadow: var(--shadow);
        }

        .sl-alert__label {
            margin: 0 0 8px;
            font-size: 0.78rem;
            font-weight: 800;
            letter-spacing: 0.05em;
            text-transform: uppercase;
            color: var(--accent-dark);
        }

        .sl-alert__body {
            margin: 0;
            font-size: 1.05rem;
            line-height: 1.45;
            letter-spacing: -0.01em;
        }

        .sl-alert__note {
            margin: 12px 0 0;
            color: var(--muted);
            font-size: 0.92rem;
            line-height: 1.45;
        }

        .sl-table-wrap {
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 16px;
            overflow: hidden;
        }

        .sl-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 0.95rem;
        }

        .sl-table th,
        .sl-table td {
            text-align: left;
            padding: 14px 16px;
            border-bottom: 1px solid #eef2f0;
            vertical-align: top;
        }

        .sl-table th {
            color: var(--muted);
            font-size: 0.75rem;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            background: #f8fbf9;
        }

        .sl-table tr:last-child td { border-bottom: 0; }

        .sl-q { font-weight: 700; margin: 0 0 4px; }
        .sl-a { margin: 0; color: var(--muted); line-height: 1.4; }
        .sl-badge {
            display: inline-block;
            margin-top: 6px;
            padding: 2px 8px;
            border-radius: 999px;
            font-size: 0.72rem;
            font-weight: 700;
            background: #ebf8f1;
            color: var(--accent-dark);
        }

        .sl-demo-note {
            margin: 14px 0 0;
            color: var(--muted);
            font-size: 0.88rem;
        }

        .sl-steps {
            display: grid;
            grid-template-columns: 1fr;
            gap: 22px;
            margin-top: 8px;
        }

        @media (min-width: 760px) {
            .sl-steps { grid-template-columns: repeat(3, 1fr); gap: 28px; }
        }

        .sl-step h3 {
            margin: 0 0 8px;
            font-size: 1.15rem;
            letter-spacing: -0.02em;
            font-weight: 800;
        }

        .sl-step p {
            margin: 0;
            color: var(--muted);
            line-height: 1.5;
        }

        .sl-final {
            max-width: 38rem;
        }

        .sl-final .button,
        .sl-final .home-text-cta {
            margin-top: 8px;
        }

        .home-text-cta {
            display: inline-block;
            padding: 16px 22px;
            border: 2px solid var(--accent, #2e9d78);
            border-radius: 14px;
            background: #ebf8f1;
            color: var(--accent-dark, #176948);
            font-size: clamp(1.05rem, 2.2vw, 1.25rem);
            font-weight: 800;
            line-height: 1.3;
            text-decoration: none;
            box-shadow: 0 12px 28px rgba(46, 157, 120, 0.18);
        }

        .home-text-cta:hover { background: #dcf2e6; }

        .sl-footer-links {
            margin-top: 28px;
            text-align: center;
            font-size: 0.86rem;
        }

        .sl-footer-links a {
            color: var(--muted);
            text-decoration: none;
            margin: 0 10px;
        }

        .sl-footer-links a:hover { color: var(--accent-dark); }

        .sl-reveal { animation: slFadeUp 0.7s ease both; }
        .sl-reveal--2 { animation-delay: 0.08s; }
        .sl-reveal--3 { animation-delay: 0.16s; }

        @keyframes slFadeUp {
            from { opacity: 0; transform: translateY(12px); }
            to { opacity: 1; transform: translateY(0); }
        }

        @media (prefers-reduced-motion: reduce) {
            .sl-reveal { animation: none; }
        }

        @media (max-width: 640px) {
            .sl-table th:nth-child(1),
            .sl-table td:nth-child(1) { display: none; }
        }
    </style>
</head>
<body>
<main class="sl-page">
    <section class="sl-hero">
        <div class="container sl-hero__inner">
            <header class="site-header">
                <a class="site-logo" href="/">yHome.ai</a>
                <div class="site-header-actions">
                    <a href="<?= sample_h($houseUrl) ?>" class="button button-nav-cta">View listing</a>
                </div>
            </header>

            <div class="sl-hero__grid">
                <div>
                    <h1 class="sl-hero__title sl-reveal">Sample leads from a live listing</h1>
                    <p class="sl-hero__sub sl-reveal sl-reveal--2">
                        Buyers text questions. yHome answers instantly — and you get the phone number plus what they asked.
                    </p>
                    <div class="sl-hero__actions sl-reveal sl-reveal--3">
                        <a class="home-text-cta" href="sms:<?= sample_h($smsNumber) ?>?&body=Hi">Text <?= sample_h($smsLabel) ?></a>
                        <a class="button" href="<?= sample_h($houseUrl) ?>">Open <?= sample_h($streetCity) ?></a>
                    </div>
                </div>
                <div class="sl-reveal sl-reveal--2">
                    <img class="sl-hero__photo" src="<?= sample_h($img) ?>" alt="<?= sample_h($streetCity) ?>">
                    <p class="sl-photo-meta">
                        <strong><?= sample_h($streetCity) ?></strong><br>
                        <?= sample_h($price) ?> · <?= sample_h($beds) ?> bed · <?= sample_h($baths) ?> bath · <?= sample_h($sqft) ?> sqft
                        · Listed by <?= sample_h($agentName) ?>
                    </p>
                </div>
            </div>
        </div>
    </section>

    <section class="sl-section">
        <div class="container">
            <p class="sl-kicker">Buyer experience</p>
            <h2>They text. The listing answers.</h2>
            <p class="sl-lead">Same flow your buyers use — no app, no signup. Answers stay inside the facts you approve.</p>

            <div class="sl-split">
                <div class="sl-phone" aria-label="Sample SMS conversation">
                    <div class="sl-phone__bar">Messages · yHome.ai</div>
                    <div class="sl-bubble sl-bubble--me">Hi</div>
                    <div class="sl-bubble sl-bubble--bot">yHome: Which home are you asking about? Reply with street, city, state, and ZIP (for example: 323 Santa Rosa Rd, Arcadia, CA 91007). Reply STOP to opt out.</div>
                    <div class="sl-bubble sl-bubble--me">11316 Miloann St</div>
                    <div class="sl-bubble sl-bubble--bot">yHome: Got it — <?= sample_h($streetCity) ?> — <?= sample_h($beds) ?> bed, <?= sample_h($baths) ?> bath, <?= sample_h($price) ?>. What would you like to know about this home?</div>
                    <div class="sl-bubble sl-bubble--me">Is there an HOA?</div>
                    <div class="sl-bubble sl-bubble--bot">yHome: No, there is no HOA ($0/month).</div>
                </div>

                <div class="sl-alert">
                    <p class="sl-alert__label">Your lead alert</p>
                    <p class="sl-alert__body">
                        yHome lead for <?= sample_h($address) ?>: (626) 555-0142 asked “Is there an HOA?”
                    </p>
                    <p class="sl-alert__note">
                        That text is the proof. You get the buyer’s number and the exact question — while they already got a fast answer.
                    </p>
                </div>
            </div>
        </div>
    </section>

    <section class="sl-section sl-section--soft">
        <div class="container">
            <p class="sl-kicker">What you see</p>
            <h2>Sample leads for <?= sample_h($streetCity) ?></h2>
            <p class="sl-lead">Demo questions based on this listing’s checked facts. Real leads appear the same way on your lead page.</p>

            <div class="sl-table-wrap">
                <table class="sl-table">
                    <thead>
                        <tr>
                            <th>When</th>
                            <th>Buyer</th>
                            <th>Question + answer</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($sampleLeads as $lead): ?>
                            <tr>
                                <td><?= sample_h($lead['when']) ?></td>
                                <td><strong><?= sample_h($lead['phone']) ?></strong></td>
                                <td>
                                    <p class="sl-q"><?= sample_h($lead['question']) ?></p>
                                    <p class="sl-a"><?= sample_h($lead['answer']) ?></p>
                                    <?php if (!empty($lead['alert'])): ?>
                                        <span class="sl-badge">Lead alert sent</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <p class="sl-demo-note">Sample data for demo. Live buyer phones and questions show on <a href="/lead.php?id=<?= (int) ($listing['id'] ?? $listingId) ?>">the listing lead page</a>.</p>
        </div>
    </section>

    <section class="sl-section">
        <div class="container">
            <p class="sl-kicker">For listing agents</p>
            <h2>How to try it on your listing</h2>
            <div class="sl-steps">
                <div class="sl-step">
                    <h3>1. Text the number</h3>
                    <p>Ask about <?= sample_h($streetCity) ?> yourself. Confirm the answers match your facts.</p>
                </div>
                <div class="sl-step">
                    <h3>2. Watch the alert</h3>
                    <p>When a buyer asks a question, you get an SMS with their number and what they asked.</p>
                </div>
                <div class="sl-step">
                    <h3>3. Add one Syndication line</h3>
                    <p>On Zillow Syndication Remarks only: “Questions about this home? Text the number for instant answers.” Never put contact info in Public Remarks.</p>
                </div>
            </div>
        </div>
    </section>

    <section class="sl-section sl-section--soft">
        <div class="container sl-final">
            <p class="sl-kicker">Try it now</p>
            <h2>Text the listing. See a lead.</h2>
            <p class="sl-lead">Start with “Hi”, then ask about HOA, taxes, lot size, or parking for <?= sample_h($streetCity) ?>.</p>
            <a class="home-text-cta" href="sms:<?= sample_h($smsNumber) ?>?&body=Hi">Text <?= sample_h($smsLabel) ?></a>
            <p style="margin:18px 0 0;">
                <a href="<?= sample_h($houseUrl) ?>">Buyer page for this home →</a>
            </p>
        </div>
    </section>

    <div class="sl-footer-links">
        <a href="/">Home</a>
        <a href="<?= sample_h($houseUrl) ?>">Listing</a>
        <a href="/privacy.php">Privacy</a>
        <a href="/terms.php">Terms</a>
    </div>
</main>
</body>
</html>
