<?php

declare(strict_types=1);

/**
 * Agent demo page (Email 1): try the bot on Maggie’s listing, see the lead you’d get.
 * Live chat posts to /sms/test.php (same bot brain as SMS, no real texts).
 */

require_once __DIR__ . '/pdo_connect.php';

function demo_h(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}

$listingId = 2542;
$smsListingId = 1;
$pdo = db_pdo_connect();

$signupOk = false;
$signupError = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['form'] ?? '') === 'pilot') {
    $name = trim((string) ($_POST['name'] ?? ''));
    $email = trim((string) ($_POST['email'] ?? ''));
    $phone = trim((string) ($_POST['phone'] ?? ''));
    $listing = trim((string) ($_POST['listing'] ?? ''));
    if ($name === '' || $email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $signupError = 'Please enter your name and a valid email.';
    } elseif ($pdo instanceof PDO) {
        try {
            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS agent_pilot_signups (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    name VARCHAR(255) NOT NULL,
                    email VARCHAR(255) NOT NULL,
                    phone VARCHAR(64) NULL,
                    listing_address VARCHAR(512) NULL,
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                 ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
            );
            $st = $pdo->prepare(
                'INSERT INTO agent_pilot_signups (name, email, phone, listing_address) VALUES (?, ?, ?, ?)'
            );
            $st->execute([$name, $email, $phone !== '' ? $phone : null, $listing !== '' ? $listing : null]);
            $signupOk = true;
        } catch (Throwable $e) {
            $signupError = 'Could not save your request. Email chin@yhome.ai and we’ll set you up.';
        }
    } else {
        $signupError = 'Could not save your request. Email chin@yhome.ai and we’ll set you up.';
    }
}

$sms = [
    'address' => '11316 Miloann St, Arcadia, CA 91006',
    'price' => '$1,038,000',
    'beds' => '5',
    'baths' => '3',
    'sqft' => '1664',
    'agent_name' => 'Maggie Ly',
    'agent_phone' => '626-203-9344',
    'twilio_number' => '+18882882807',
];
$zillow = [
    'img_src' => '/listing_photos/2542.jpg',
    'listing_broker_name' => 'Re/Max Premier Properties',
];

if ($pdo instanceof PDO) {
    $st = $pdo->prepare('SELECT address, price, beds, baths, sqft, agent_name, agent_phone, twilio_number FROM sms_listings WHERE id = ? LIMIT 1');
    $st->execute([$smsListingId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (is_array($row)) {
        $sms = array_merge($sms, array_filter($row, static fn($v) => $v !== null && $v !== ''));
    }
    $st = $pdo->prepare(
        'SELECT img_src, listing_broker_name, listing_agent_name, listing_agent_phone
         FROM zillow_sale_listings WHERE id = ? LIMIT 1'
    );
    $st->execute([$listingId]);
    $z = $st->fetch(PDO::FETCH_ASSOC);
    if (is_array($z)) {
        if (!empty($z['img_src'])) {
            $zillow['img_src'] = (string) $z['img_src'];
        }
        if (!empty($z['listing_broker_name'])) {
            $zillow['listing_broker_name'] = (string) $z['listing_broker_name'];
        }
    }
}

$address = (string) ($sms['address'] ?? '');
$price = (string) ($sms['price'] ?? '');
$beds = rtrim(rtrim((string) ($sms['beds'] ?? ''), '0'), '.');
$baths = rtrim(rtrim((string) ($sms['baths'] ?? ''), '0'), '.');
$sqft = number_format((int) ($sms['sqft'] ?? 0));
$agentName = (string) ($sms['agent_name'] ?? 'Maggie Ly');
$agentPhone = (string) ($sms['agent_phone'] ?? '626-203-9344');
$broker = (string) ($zillow['listing_broker_name'] ?? 'Re/Max Premier Properties');
$img = (string) ($zillow['img_src'] ?? '/listing_photos/2542.jpg');
$smsTel = '+18882882807';
$smsDisplay = '(888) 288-2807';
$leadUrl = '/lead.php?id=' . $listingId;
$houseUrl = '/house.php?id=' . $listingId;
$streetOnly = trim(explode(',', $address)[0]);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Agent demo — try yHome on your listing</title>
    <meta name="description" content="Try the yHome listing bot on a live Arcadia home. Instant answers, buyer lead alerts, free 2-week pilot.">
    <link rel="stylesheet" href="/style.css">
    <style>
        .demo-page { padding-bottom: 56px; }
        .demo-hero {
            padding: 0 0 40px;
            background:
                radial-gradient(ellipse 110% 80% at 0% 0%, rgba(46, 157, 120, 0.12), transparent 52%),
                linear-gradient(180deg, #ffffff 0%, #f7fbf8 70%, #edf6f1 100%);
        }
        .demo-hero .container { padding-top: 24px; }
        .demo-hero h1 {
            margin: 8px 0 12px;
            font-size: clamp(1.85rem, 4.5vw, 2.6rem);
            letter-spacing: -0.04em;
            font-weight: 800;
            line-height: 1.12;
        }
        .demo-hero__sub {
            margin: 0 0 18px;
            max-width: 36rem;
            color: var(--muted);
            font-size: 1.08rem;
            line-height: 1.55;
        }
        .demo-number {
            display: inline-block;
            margin: 0 0 8px;
            padding: 10px 14px;
            border-radius: 12px;
            background: #ebf8f1;
            border: 1px solid #b7e4cd;
            font-weight: 800;
            color: var(--accent-dark);
            text-decoration: none;
        }
        .demo-number:hover { background: #dcf2e6; }
        .demo-section { padding: 48px 0; }
        .demo-section--soft { background: linear-gradient(180deg, #f7fbf8 0%, #edf6f1 100%); }
        .demo-kicker {
            margin: 0 0 8px;
            font-size: 0.78rem;
            font-weight: 800;
            letter-spacing: 0.06em;
            text-transform: uppercase;
            color: var(--accent-dark);
        }
        .demo-section h2 {
            margin: 0 0 12px;
            font-size: clamp(1.4rem, 3vw, 1.9rem);
            letter-spacing: -0.03em;
            font-weight: 800;
        }
        .demo-lead {
            margin: 0 0 22px;
            max-width: 40rem;
            color: var(--muted);
            line-height: 1.5;
        }
        .demo-grid {
            display: grid;
            gap: 24px;
            align-items: start;
        }
        @media (min-width: 900px) {
            .demo-grid { grid-template-columns: 1fr 1fr; gap: 32px; }
        }
        .listing-card {
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 16px;
            overflow: hidden;
        }
        .listing-card img {
            display: block;
            width: 100%;
            height: 220px;
            object-fit: cover;
            background: #e8eee9;
        }
        .listing-card__body { padding: 16px 18px 18px; }
        .listing-card__body h3 {
            margin: 0 0 6px;
            font-size: 1.15rem;
            letter-spacing: -0.02em;
        }
        .listing-card__meta { margin: 0; color: var(--muted); line-height: 1.45; font-size: 0.95rem; }
        .phone-demo {
            background: #111827;
            border-radius: 28px;
            padding: 14px 12px 12px;
            color: #f8fafc;
            box-shadow: 0 24px 50px rgba(15, 23, 42, 0.18);
            max-width: 400px;
        }
        .phone-demo__bar {
            text-align: center;
            font-size: 0.75rem;
            color: #94a3b8;
            margin-bottom: 8px;
        }
        .phone-demo__label {
            text-align: center;
            font-size: 0.72rem;
            font-weight: 700;
            letter-spacing: 0.04em;
            text-transform: uppercase;
            color: #fbbf24;
            margin-bottom: 10px;
        }
        #demo-chat {
            background: #fff;
            border-radius: 18px;
            min-height: 280px;
            max-height: 360px;
            overflow-y: auto;
            padding: 12px;
            display: flex;
            flex-direction: column;
            gap: 8px;
        }
        .dmsg {
            max-width: 82%;
            padding: 9px 12px;
            border-radius: 16px;
            font-size: 0.92rem;
            line-height: 1.35;
            white-space: pre-wrap;
        }
        .dmsg.me {
            align-self: flex-end;
            background: #0b84ff;
            color: #fff;
            border-bottom-right-radius: 5px;
        }
        .dmsg.bot {
            align-self: flex-start;
            background: #e9e9eb;
            color: #111;
            border-bottom-left-radius: 5px;
        }
        .dmsg.note {
            align-self: center;
            background: transparent;
            color: #64748b;
            font-size: 0.78rem;
            max-width: 95%;
            text-align: center;
        }
        .demo-chips {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            margin: 10px 0 8px;
        }
        .demo-chip {
            border: 0;
            background: #334155;
            color: #f8fafc;
            border-radius: 999px;
            padding: 7px 12px;
            font-size: 0.82rem;
            font-weight: 600;
            cursor: pointer;
        }
        .demo-chip:hover { background: #475569; }
        .demo-chip:disabled { opacity: 0.5; cursor: default; }
        .demo-form {
            display: flex;
            gap: 8px;
        }
        .demo-form input {
            flex: 1;
            border: 0;
            border-radius: 16px;
            padding: 10px 12px;
            font-size: 0.95rem;
        }
        .demo-form button {
            border: 0;
            background: #0b84ff;
            color: #fff;
            border-radius: 16px;
            padding: 0 14px;
            font-weight: 700;
            cursor: pointer;
        }
        .demo-form button:disabled { background: #64748b; }
        .demo-alert {
            border-left: 4px solid var(--accent);
            background: #fff;
            padding: 18px 18px 18px 16px;
            box-shadow: var(--shadow);
            border-radius: 0 12px 12px 0;
        }
        .demo-alert__label {
            margin: 0 0 8px;
            font-size: 0.75rem;
            font-weight: 800;
            letter-spacing: 0.05em;
            text-transform: uppercase;
            color: var(--accent-dark);
        }
        .demo-alert__body { margin: 0; font-size: 1.05rem; line-height: 1.45; }
        .demo-alert__note { margin: 10px 0 0; color: var(--muted); font-size: 0.9rem; line-height: 1.45; }
        .demo-steps {
            display: grid;
            gap: 16px;
        }
        @media (min-width: 760px) {
            .demo-steps { grid-template-columns: repeat(3, 1fr); gap: 20px; }
        }
        .demo-step {
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 14px;
            padding: 16px 18px;
        }
        .demo-step h3 { margin: 0 0 6px; font-size: 1.05rem; }
        .demo-step p { margin: 0; color: var(--muted); line-height: 1.45; font-size: 0.95rem; }
        .demo-pitch {
            margin: 0;
            padding: 18px 20px;
            background: #ebf8f1;
            border: 1px solid #b7e4cd;
            border-radius: 14px;
            font-size: 1.08rem;
            line-height: 1.5;
            font-weight: 700;
            color: var(--accent-dark);
        }
        .signup-card {
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 16px;
            padding: 20px;
            max-width: 480px;
        }
        .signup-card label {
            display: block;
            margin: 0 0 12px;
            font-size: 0.9rem;
            font-weight: 600;
        }
        .signup-card input {
            display: block;
            width: 100%;
            margin-top: 4px;
            border: 1px solid var(--border);
            border-radius: 10px;
            padding: 10px 12px;
            font-size: 1rem;
            box-sizing: border-box;
        }
        .signup-card .button { margin-top: 8px; }
        .signup-ok {
            padding: 14px 16px;
            background: #ebf8f1;
            border-radius: 12px;
            color: var(--accent-dark);
            font-weight: 700;
        }
        .signup-err { color: #9a3412; margin: 0 0 10px; }
        .demo-foot {
            margin-top: 28px;
            text-align: center;
            font-size: 0.86rem;
        }
        .demo-foot a { color: var(--muted); text-decoration: none; margin: 0 10px; }
        .demo-foot a:hover { color: var(--accent-dark); }
    </style>
</head>
<body>
<main class="demo-page">
    <section class="demo-hero">
        <div class="container">
            <header class="site-header">
                <a class="site-logo" href="/">yHome.ai</a>
                <div class="site-header-actions">
                    <a href="<?= demo_h($houseUrl) ?>" class="button button-nav-cta">View listing</a>
                </div>
            </header>
            <h1>Try the bot on a live listing</h1>
            <p class="demo-hero__sub">
                Ask about <?= demo_h($streetOnly) ?>. Get instant answers from listing facts —
                then see the exact lead alert you’d get when a buyer texts.
            </p>
            <a class="demo-number" href="tel:<?= demo_h($smsTel) ?>">Demo number <?= demo_h($smsDisplay) ?></a>
            <p style="margin:0;color:var(--muted);font-size:0.9rem;">Buyers text this number. You keep every lead.</p>
        </div>
    </section>

    <section class="demo-section" id="try">
        <div class="container">
            <p class="demo-kicker">Live demo</p>
            <h2>Ask a real question. Get a real answer.</h2>
            <p class="demo-lead">Same bot brain as SMS. Demo mode only — no real text is sent.</p>

            <div class="demo-grid">
                <article class="listing-card">
                    <img src="<?= demo_h($img) ?>" alt="<?= demo_h($streetOnly) ?>" onerror="this.style.display='none'">
                    <div class="listing-card__body">
                        <h3><?= demo_h($address) ?></h3>
                        <p class="listing-card__meta">
                            <?= demo_h($price) ?> · <?= demo_h($beds) ?> bed / <?= demo_h($baths) ?> bath / <?= demo_h($sqft) ?> sq ft
                            <br>Listed by <?= demo_h($agentName) ?>, <?= demo_h($broker) ?>, <?= demo_h($agentPhone) ?>
                        </p>
                    </div>
                </article>

                <div class="phone-demo" aria-label="Demo SMS chat">
                    <div class="phone-demo__bar">Messages · yHome</div>
                    <div class="phone-demo__label">Demo — test mode, no real SMS is sent</div>
                    <div id="demo-chat"><div class="dmsg note">Tap a sample question to start. Reply YES when asked.</div></div>
                    <div class="demo-chips" id="demo-chips">
                        <button type="button" class="demo-chip" data-q="Is there an HOA?">Is there an HOA?</button>
                        <button type="button" class="demo-chip" data-q="What are the property taxes?">What are the property taxes?</button>
                        <button type="button" class="demo-chip" data-q="When was the home built?">When was the home built?</button>
                        <button type="button" class="demo-chip" data-q="YES" id="chip-yes" hidden>YES</button>
                    </div>
                    <form class="demo-form" id="demo-form">
                        <input id="demo-input" autocomplete="off" placeholder="Type a question…">
                        <button type="submit" id="demo-send">Send</button>
                    </form>
                </div>
            </div>
        </div>
    </section>

    <section class="demo-section demo-section--soft" id="what-you-get">
        <div class="container">
            <p class="demo-kicker">What you get</p>
            <h2>The lead lands on your phone</h2>
            <div class="demo-alert">
                <p class="demo-alert__label">Sample lead alert</p>
                <p class="demo-alert__body">
                    New buyer lead: (555) 010-2030 asked “Is there an HOA?” about 11316 Miloann St.
                </p>
                <p class="demo-alert__note">
                    Sample only. Live buyer phones and questions are on your lead report.
                    <br><a href="<?= demo_h($leadUrl) ?>">Open the live lead report for this listing →</a>
                </p>
            </div>
        </div>
    </section>

    <section class="demo-section" id="how">
        <div class="container">
            <p class="demo-kicker">How it works</p>
            <h2>Three steps</h2>
            <div class="demo-steps">
                <div class="demo-step">
                    <h3>1. A buyer texts the number on your listing</h3>
                    <p>They use <?= demo_h($smsDisplay) ?> — the same number on this demo.</p>
                </div>
                <div class="demo-step">
                    <h3>2. The bot answers instantly, 24/7</h3>
                    <p>Answers stay inside the listing facts you approve. No app for the buyer.</p>
                </div>
                <div class="demo-step">
                    <h3>3. You get the lead by text</h3>
                    <p>The buyer’s phone number plus the exact question — while they already got a fast answer.</p>
                </div>
            </div>
        </div>
    </section>

    <section class="demo-section demo-section--soft">
        <div class="container">
            <p class="demo-kicker">The pitch</p>
            <p class="demo-pitch">Your number stays on the listing. Our number goes next to it — it catches the buyers your number misses, and you still get every lead.</p>
        </div>
    </section>

    <section class="demo-section" id="pilot">
        <div class="container">
            <p class="demo-kicker">Offer</p>
            <h2>Free 2-week pilot</h2>
            <p class="demo-lead">No card. You keep every lead. Then $49/month if you want to continue.</p>

            <?php if ($signupOk): ?>
                <p class="signup-ok">Thanks — we’ll reach out to set up your pilot.</p>
            <?php else: ?>
                <form class="signup-card" method="post" action="/demo.php#pilot">
                    <input type="hidden" name="form" value="pilot">
                    <?php if ($signupError !== ''): ?>
                        <p class="signup-err"><?= demo_h($signupError) ?></p>
                    <?php endif; ?>
                    <label>Name
                        <input name="name" type="text" required autocomplete="name" value="<?= demo_h((string) ($_POST['name'] ?? '')) ?>">
                    </label>
                    <label>Email
                        <input name="email" type="email" required autocomplete="email" value="<?= demo_h((string) ($_POST['email'] ?? '')) ?>">
                    </label>
                    <label>Phone
                        <input name="phone" type="tel" autocomplete="tel" value="<?= demo_h((string) ($_POST['phone'] ?? '')) ?>">
                    </label>
                    <label>Your listing address
                        <input name="listing" type="text" placeholder="Street, city, state ZIP" value="<?= demo_h((string) ($_POST['listing'] ?? '')) ?>">
                    </label>
                    <button type="submit" class="button button-primary">Start free pilot</button>
                </form>
            <?php endif; ?>
        </div>
    </section>

    <div class="demo-foot">
        <a href="/">Home</a>
        <a href="<?= demo_h($houseUrl) ?>">Listing</a>
        <a href="<?= demo_h($leadUrl) ?>">Lead report</a>
        <a href="/privacy.php">Privacy</a>
        <a href="/terms.php">Terms</a>
    </div>
</main>
<script>
(function () {
  const chat = document.getElementById('demo-chat');
  const form = document.getElementById('demo-form');
  const input = document.getElementById('demo-input');
  const sendBtn = document.getElementById('demo-send');
  const yesChip = document.getElementById('chip-yes');
  const endpoint = '/sms/test.php';
  const listingAddress = <?= json_encode($address, JSON_UNESCAPED_UNICODE) ?>;

  let needsYes = true;
  let listingReady = false;
  let pendingQuestion = null;
  let busy = false;

  function add(text, cls) {
    const d = document.createElement('div');
    d.className = 'dmsg ' + cls;
    d.textContent = text;
    chat.appendChild(d);
    chat.scrollTop = chat.scrollHeight;
    return d;
  }

  function setBusy(v) {
    busy = v;
    sendBtn.disabled = v;
    document.querySelectorAll('.demo-chip').forEach((b) => { b.disabled = v; });
  }

  async function api(data) {
    const r = await fetch(endpoint, { method: 'POST', body: new URLSearchParams(data) });
    if (!r.ok) throw new Error('Demo endpoint HTTP ' + r.status);
    return r.json();
  }

  async function botSend(body) {
    const typing = add('…', 'bot');
    try {
      const res = await api({ action: 'send', body });
      typing.remove();
      const replies = res.replies || [];
      if (!replies.length) add('(no reply)', 'note');
      replies.forEach((t) => add(t, 'bot'));
      return replies;
    } catch (err) {
      typing.remove();
      add('Error: ' + err.message, 'note');
      return [];
    }
  }

  async function ensureListing() {
    if (listingReady) return;
    await botSend(listingAddress);
    listingReady = true;
  }

  async function askQuestion(q) {
    await ensureListing();
    await botSend(q);
  }

  const CONSENT =
    'yHome: Reply YES to get listing answers by text. Msg & data rates may apply. Reply STOP to opt out.';

  async function handleUserText(text) {
    const raw = text.trim();
    if (!raw || busy) return;
    add(raw, 'me');
    input.value = '';
    setBusy(true);

    try {
      if (needsYes) {
        const isYes = /^yes[.!]?$/i.test(raw);
        if (!isYes) {
          pendingQuestion = raw;
          add(CONSENT, 'bot');
          yesChip.hidden = false;
          setBusy(false);
          input.focus();
          return;
        }
        needsYes = false;
        yesChip.hidden = true;
        await api({ action: 'reset' });
        listingReady = false;
        add('yHome: Thanks — you’re in. Ask about the home anytime.', 'bot');
        const q = pendingQuestion;
        pendingQuestion = null;
        if (q && !/^yes[.!]?$/i.test(q)) {
          await askQuestion(q);
        }
        setBusy(false);
        input.focus();
        return;
      }
      await askQuestion(raw);
    } finally {
      setBusy(false);
      input.focus();
    }
  }

  form.addEventListener('submit', (e) => {
    e.preventDefault();
    handleUserText(input.value);
  });

  document.getElementById('demo-chips').addEventListener('click', (e) => {
    const btn = e.target.closest('.demo-chip');
    if (!btn || busy) return;
    handleUserText(btn.getAttribute('data-q') || '');
  });

  // Fresh demo session
  api({ action: 'reset' }).catch(() => {});
})();
</script>
</body>
</html>
