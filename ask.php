<?php
// Public web chat — same Q&A as SMS, works while Twilio is blocked.
declare(strict_types=1);

const ASK_TWILIO = '+18882882807';

function ask_norm_phone(string $raw): string
{
    $digits = preg_replace('/\D+/', '', $raw) ?? '';
    if (strlen($digits) === 11 && str_starts_with($digits, '1')) {
        $digits = substr($digits, 1);
    }
    if (strlen($digits) !== 10) {
        return '';
    }
    return '+1' . $digits;
}

function ask_listing_hint(?PDO $db, int $id): ?array
{
    if ($id <= 0 || !$db instanceof PDO) {
        return null;
    }
    $stmt = $db->prepare(
        'SELECT id, address FROM zillow_sale_listings WHERE id = ? AND is_active = 1 LIMIT 1'
    );
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    require_once __DIR__ . '/pdo_connect.php';
    $db = db_pdo_connect();
    header('Content-Type: application/json; charset=utf-8');

    $action = (string) ($_POST['action'] ?? '');
    $phone = ask_norm_phone((string) ($_POST['phone'] ?? ''));
    if ($phone === '') {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Enter a valid US mobile number.']);
        exit;
    }

    if ($action === 'reset') {
        if ($db) {
            $db->prepare('DELETE FROM sms_leads WHERE buyer_phone = ?')->execute([$phone]);
            $db->prepare('DELETE FROM sms_subscribers WHERE buyer_phone = ?')->execute([$phone]);
        }
        echo json_encode(['ok' => true]);
        exit;
    }

    if ($action === 'send') {
        $_POST = [
            'From' => $phone,
            'To' => ASK_TWILIO,
            'Body' => (string) ($_POST['body'] ?? ''),
        ];
        define('YH_SMS_TEST', true);
        define('YH_SMS_WEB', true);
        require __DIR__ . '/sms/webhook.php';
        exit;
    }

    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Unknown action']);
    exit;
}

require_once __DIR__ . '/pdo_connect.php';
$db = db_pdo_connect();
$listingId = (int) ($_GET['id'] ?? 0);
$listing = ask_listing_hint($db instanceof PDO ? $db : null, $listingId);
$hintAddress = $listing ? (string) $listing['address'] : '';
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Ask about a home — yHome.ai</title>
<meta name="description" content="Ask free questions about Arcadia home listings — price, open house, schools, and more. No app needed.">
<style>
  body { margin: 0; font-family: -apple-system, system-ui, sans-serif; background: #f2f2f7; }
  .wrap { max-width: 420px; margin: 0 auto; padding: 16px 12px 24px; }
  .brand { text-align: center; margin: 0 0 12px; }
  .brand a { color: #176948; font-weight: 800; text-decoration: none; font-size: 1.05rem; }
  .brand p { margin: 4px 0 0; color: #8e8e93; font-size: 0.88rem; line-height: 1.35; }
  .phone { background: #fff; border-radius: 24px; box-shadow: 0 4px 24px rgba(0,0,0,.1);
           display: flex; flex-direction: column; height: calc(100vh - 110px); min-height: 480px; overflow: hidden; }
  header { padding: 14px 16px; border-bottom: 1px solid #e5e5ea; display: flex; justify-content: space-between; align-items: center; gap: 8px; }
  header b { font-size: 16px; }
  header small { color: #8e8e93; display: block; }
  header button { border: 0; background: #e5e5ea; border-radius: 14px; padding: 6px 12px; cursor: pointer; white-space: nowrap; }
  #gate { padding: 20px 16px; display: flex; flex-direction: column; gap: 10px; }
  #gate label { font-size: 0.92rem; font-weight: 600; }
  #gate input { border: 1px solid #d1d1d6; border-radius: 14px; padding: 12px 14px; font-size: 16px; }
  #gate button { border: 0; background: #0b84ff; color: #fff; border-radius: 14px; padding: 12px; font-size: 16px; font-weight: 600; cursor: pointer; }
  #gate .hint { color: #8e8e93; font-size: 0.8rem; margin: 0; line-height: 1.35; }
  #chat { flex: 1; overflow-y: auto; padding: 16px; display: none; flex-direction: column; gap: 8px; }
  .msg { max-width: 78%; padding: 9px 13px; border-radius: 18px; line-height: 1.35; white-space: pre-wrap; font-size: 15px; }
  .me { align-self: flex-end; background: #0b84ff; color: #fff; }
  .bot { align-self: flex-start; background: #e9e9eb; color: #000; }
  .note { align-self: center; color: #8e8e93; font-size: 12px; text-align: center; }
  #composer { display: none; gap: 8px; padding: 10px; border-top: 1px solid #e5e5ea; }
  #composer input { flex: 1; border: 1px solid #d1d1d6; border-radius: 18px; padding: 9px 14px; font-size: 15px; outline: none; }
  #composer button { border: 0; background: #0b84ff; color: #fff; border-radius: 18px; padding: 0 16px; font-size: 15px; cursor: pointer; }
  #composer button:disabled { background: #a0c8f5; }
</style>
</head>
<body>
<div class="wrap">
  <div class="brand">
    <a href="/">yHome.ai</a>
    <p>Ask free questions about a listing while you browse.</p>
  </div>
  <div class="phone">
    <header>
      <div>
        <b>Ask about a home</b>
        <small id="headerSub">Enter your mobile to start</small>
      </div>
      <button id="reset" type="button" hidden>Start over</button>
    </header>

    <div id="gate">
      <label for="phone">Your mobile number</label>
      <input id="phone" type="tel" inputmode="tel" autocomplete="tel" placeholder="(626) 555-0100">
      <button id="start" type="button">Start chatting</button>
      <p class="hint">We use your number only to save your questions for the listing. No spam. SMS replies may come later when texting works.</p>
    </div>

    <div id="chat"></div>
    <form id="composer">
      <input id="body" autocomplete="off" placeholder="Ask a question…">
      <button id="send" type="submit">Send</button>
    </form>
  </div>
</div>
<script>
const hintAddress = <?= json_encode($hintAddress, JSON_UNESCAPED_UNICODE) ?>;
const gate = document.getElementById('gate');
const chat = document.getElementById('chat');
const composer = document.getElementById('composer');
const input = document.getElementById('body');
const send = document.getElementById('send');
const phoneInput = document.getElementById('phone');
const headerSub = document.getElementById('headerSub');
const resetBtn = document.getElementById('reset');
let phone = '';
let seeded = false;

function add(text, cls) {
  const d = document.createElement('div');
  d.className = 'msg ' + cls;
  d.textContent = text;
  chat.appendChild(d);
  chat.scrollTop = chat.scrollHeight;
  return d;
}

async function post(data) {
  const r = await fetch('/ask.php', { method: 'POST', body: new URLSearchParams(data) });
  const j = await r.json();
  if (!r.ok) throw new Error(j.error || 'Request failed');
  return j;
}

function showChat() {
  gate.style.display = 'none';
  chat.style.display = 'flex';
  composer.style.display = 'flex';
  resetBtn.hidden = false;
  headerSub.textContent = hintAddress
    ? ('Asking about ' + hintAddress.split(',')[0])
    : 'Web chat — same answers as text';
  chat.innerHTML = '';
  add(hintAddress
    ? 'Say hi, then ask anything about this home.'
    : 'Say hi, then reply with street, city, state, and ZIP (for example: 323 Santa Rosa Rd, Arcadia, CA 91007).', 'note');
  input.focus();
}

document.getElementById('start').addEventListener('click', () => {
  const raw = phoneInput.value.trim();
  if (!raw) { phoneInput.focus(); return; }
  phone = raw;
  showChat();
});

composer.addEventListener('submit', async (e) => {
  e.preventDefault();
  const text = input.value.trim();
  if (!text || !phone) return;
  add(text, 'me');
  input.value = '';
  send.disabled = true;
  const typing = add('…', 'bot');
  try {
    const res = await post({ action: 'send', phone, body: text });
    typing.remove();
    const replies = res.replies || [];
    if (!replies.length) add('(no reply)', 'note');
    replies.forEach((t) => add(t, 'bot'));

    // If this page was opened for a listing, auto-send the address once after the first reply.
    if (hintAddress && !seeded) {
      seeded = true;
      const looksLikeAskAddress = replies.some((t) => /which home|street address/i.test(t));
      if (looksLikeAskAddress) {
        add(hintAddress, 'me');
        const typing2 = add('…', 'bot');
        const res2 = await post({ action: 'send', phone, body: hintAddress });
        typing2.remove();
        (res2.replies || []).forEach((t) => add(t, 'bot'));
      }
    }
  } catch (err) {
    typing.remove();
    add(err.message || 'Something went wrong', 'note');
  }
  send.disabled = false;
  input.focus();
});

resetBtn.addEventListener('click', async () => {
  if (!phone) return;
  await post({ action: 'reset', phone });
  seeded = false;
  showChat();
});
</script>
</body>
</html>
