<?php
declare(strict_types=1);

namespace Diwan\Auth;

use Diwan\Database\Database;
use Diwan\Support\Crypto;
use Diwan\Support\Logger;
use PDO;

/**
 * Customer dashboard session: a signed, mostly-stateless HttpOnly cookie.
 *
 * No session table — the cookie itself is the proof. Same trust model as
 * everywhere else in this codebase (LicenseService, DownloadService): an HMAC
 * over APP_KEY. A stolen cookie without APP_KEY is useless; APP_KEY without
 * the cookie mints nothing on its own.
 *
 * The one piece of server state is customers.session_epoch, signed into the
 * cookie and checked on read. Without it a purely stateless cookie could not
 * be revoked before its 30-day expiry, so a password reset could not evict an
 * attacker who already had a session — which is the main thing a reset is for.
 * Bumping the epoch invalidates every cookie issued before it.
 */
final class Session
{
    private const COOKIE_NAME = 'diwan_session';
    /** Absolute lifetime from sign-in, however active the session is. */
    private const TTL_DAYS = 30;
    /** Idle lifetime: unused this long, the session ends. Renewed at most once a day. */
    private const IDLE_DAYS = 7;
    private const APP_TOKEN_TTL_SECONDS = 3600;

    /**
     * Sets the session cookie for this customer. Called right after sign-in.
     *
     * $epoch lets a caller that has already read the customer row pass the
     * value in rather than making this re-query for it — sign-in.php selects
     * it alongside the password hash, so the common path costs no extra query.
     */
    public static function start(int $customerId, ?int $epoch = null): void
    {
        self::issue($customerId, $epoch ?? self::epochFor($customerId), time());
    }

    /**
     * Cookie shape since 2026-11: id.epoch.started.expires.signature, where
     * `expires` is the idle deadline, never later than started + TTL_DAYS.
     */
    private static function issue(int $customerId, int $epoch, int $started): void
    {
        $expires = min(time() + self::IDLE_DAYS * 86400, $started + self::TTL_DAYS * 86400);
        $payload = $customerId . '.' . $epoch . '.' . $started . '.' . $expires;
        $signature = Crypto::hmac($payload);
        $_COOKIE[self::COOKIE_NAME] = $payload . '.' . $signature;
        if (headers_sent()) {
            return;
        }

        setcookie(self::COOKIE_NAME, $payload . '.' . $signature, [
            'expires'  => $expires,
            'path'     => '/',
            // Secure when the request arrived over HTTPS, including behind a
            // TLS-terminating proxy — same X-Forwarded-Proto test .htaccess
            // uses to force the redirect, so the flag and the redirect can
            // never disagree. Honoring HTTPS alone would leave the cookie
            // unflagged on any host where TLS terminates in front of PHP.
            'secure'   => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    /**
     * Returns the logged-in customer's id, or null if there is no valid
     * session — or if this is a state-changing request that did not come from
     * this site's own scripts (see isSameSiteScript()).
     */
    public static function customerId(): ?int
    {
        $value = (string) ($_COOKIE[self::COOKIE_NAME] ?? '');
        $parts = explode('.', $value);

        // 5 parts since 2026-11 (id.epoch.started.expires.signature). Older
        // shapes (4-part, no idle deadline; 3-part, no epoch) are rejected, so
        // their holders sign in once more rather than keep an unbounded session.
        if (count($parts) !== 5) {
            return null;
        }
        [$id, $epoch, $started, $expires, $signature] = $parts;

        $expected = Crypto::hmac($id . '.' . $epoch . '.' . $started . '.' . $expires);
        if (!hash_equals($expected, $signature)) {
            return null;
        }
        if ((int) $expires < time() || (int) $started + self::TTL_DAYS * 86400 < time()) {
            return null;
        }
        if ((int) $epoch !== self::epochFor((int) $id)) {
            return null;   // password reset or sign-out after this cookie was issued
        }
        if (!self::isSameSiteScript()) {
            Logger::warning('Session refused for a cross-site or scriptless write', ['customer_id' => (int) $id]);
            return null;
        }
        // Idle renewal, at most once a day so most responses carry no Set-Cookie.
        if ((int) $expires - time() < (self::IDLE_DAYS - 1) * 86400) {
            self::issue((int) $id, (int) $epoch, (int) $started);
        }
        return (int) $id;
    }

    /**
     * CSRF guard for cookie-authenticated writes. A GET/HEAD passes. Anything
     * else must carry X-Requested-With (a custom header, so a cross-site page
     * cannot send it without a CORS preflight this API never grants) and, when
     * the browser sends an Origin, it must be this host. api.js sets the header.
     */
    private static function isSameSiteScript(): bool
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        if ($method === 'GET' || $method === 'HEAD') {
            return true;
        }
        if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === '') {
            return false;
        }
        $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
        return $origin === '' || preg_replace('#^https?://#', '', $origin) === ($_SERVER['HTTP_HOST'] ?? '');
    }

    /**
     * Short-lived bearer token for the iOS app, which talks to the API from
     * Rust with no cookie jar. Same shape and epoch check as the cookie, but
     * signed under a different domain prefix, so neither can ever be
     * replayed as the other. Held in the app's memory only; the TTL is
     * short because the app simply signs in with Apple again when needed.
     */
    public static function issueAppToken(int $customerId, ?int $epoch = null): string
    {
        $expires = time() + self::APP_TOKEN_TTL_SECONDS;
        $epoch ??= self::epochFor($customerId);
        $payload = $customerId . '.' . $epoch . '.' . $expires;
        return $payload . '.' . Crypto::hmac('app:' . $payload);
    }

    /**
     * The customer behind an app token, or null. The app sends it in the
     * JSON body (`app_token`), not an Authorization header: shared hosts
     * running PHP under FastCGI routinely strip that header before PHP
     * ever sees it.
     */
    public static function customerIdFromAppToken(?string $token): ?int
    {
        $parts = explode('.', (string) $token);
        if (count($parts) !== 4) {
            return null;
        }
        [$id, $epoch, $expires, $signature] = $parts;
        $expected = Crypto::hmac('app:' . $id . '.' . $epoch . '.' . $expires);
        if (!hash_equals($expected, $signature) || (int) $expires < time()) {
            return null;
        }
        if ((int) $epoch !== self::epochFor((int) $id)) {
            return null;
        }
        return (int) $id;
    }

    /** Website cookie or app token — for endpoints both clients call. */
    public static function customerIdFromCookieOrAppToken(?string $appToken): ?int
    {
        return self::customerId() ?? self::customerIdFromAppToken($appToken);
    }

    public static function destroy(): void
    {
        setcookie(self::COOKIE_NAME, '', [
            'expires'  => time() - 3600,
            'path'     => '/',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    /**
     * Invalidates every session cookie already issued for this customer, on
     * every device. Called after a password reset.
     */
    public static function revokeAll(PDO $pdo, int $customerId): void
    {
        $pdo->prepare('UPDATE customers SET session_epoch = session_epoch + 1 WHERE id = :id')
            ->execute(['id' => $customerId]);
    }

    /**
     * Reads the customer's current epoch. Missing (or suspended) returns -1,
     * which can never equal a stored epoch (UNSIGNED), so a deleted or
     * suspended account's cookie stops working immediately.
     */
    private static function epochFor(int $customerId): int
    {
        // A suspended account reads as missing: every cookie and app token
        // it holds stops working at once, and reactivating restores them.
        $stmt = Database::pdo()->prepare(
            "SELECT session_epoch FROM customers WHERE id = :id AND status = 'active' LIMIT 1"
        );
        $stmt->execute(['id' => $customerId]);
        $epoch = $stmt->fetchColumn();

        return $epoch === false ? -1 : (int) $epoch;
    }
}
