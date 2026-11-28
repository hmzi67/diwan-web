<?php
/**
 * POST /api/logout.php — ends the session on the server, then clears the cookie.
 * Always succeeds.
 *
 * The cookie is stateless, so clearing it alone would leave a copied cookie
 * valid until it expired. Bumping the customer's session epoch revokes every
 * cookie and app token issued so far: signing out signs out every device.
 */
declare(strict_types=1);

require __DIR__ . '/_bootstrap.php';

use Diwan\Auth\Session;
use Diwan\Database\Database;
use Diwan\Support\Http;

Http::requireMethod('POST');

$customerId = Session::customerId();
if ($customerId !== null) {
    Session::revokeAll(Database::pdo(), $customerId);
}
Session::destroy();

Http::json(['message' => 'Logged out.']);
