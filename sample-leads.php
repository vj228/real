<?php

declare(strict_types=1);

/**
 * Back-compat: old demo URL now opens the live agent leads page for Miloann.
 * Prefer /agent-leads.php?id={listing_id} for any listing.
 */

$id = isset($_GET['id']) ? (int) $_GET['id'] : 2542;
if ($id <= 0) {
    $id = 2542;
}
header('Location: /agent-leads.php?id=' . $id, true, 301);
exit;
