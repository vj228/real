<?php
// Temporary — delete after probe
$to = 'maggiely28@yahoo.com';
$subject = 'New lead: buyer asked about 11316 Miloann St';
$body = "You have a new lead.\n\nBuyer: (555) 111-0004\nAsked: 'Is there an HOA?'\nListing: 11316 Miloann St, Arcadia, CA 91006 — \$1,038,000\nThe buyer already got an instant answer.\n\nSee all leads: https://yhome.ai/agent-leads.php?id=2542\n";
$headers = "From: yHome <noreply@yhome.ai>\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\n";
$ok = @mail($to, $subject, $body, $headers);
header('Content-Type: text/plain');
echo $ok ? "mail_ok\n" : "mail_fail\n";
