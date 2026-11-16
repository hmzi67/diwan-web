<?php
declare(strict_types=1);

use Diwan\Admin\ReleaseAdmin;
use Diwan\Download\DownloadDenied;
use Diwan\Download\DownloadService;
use Diwan\Download\ReleaseRegistrar;
use Diwan\Support\UserFacingException;

/** A local installer file in private storage plus its active release row. */
function fixtureRelease(string $platform = 'windows', string $variant = ''): int
{
    $version = TestKit::RELEASE_PREFIX . bin2hex(random_bytes(4));
    $file    = "{$version}.exe";
    file_put_contents(DIWAN_PRIVATE_STORAGE . "/releases/{$file}", 'installer bytes');
    TestKit::exec(
        'INSERT INTO releases (platform, variant, version, filename, storage_path, source, is_active, released_at)
         VALUES (:platform, :variant, :version, :filename, :path, "local", 1, DATE_ADD(NOW(), INTERVAL 1 DAY))',
        ['platform' => $platform, 'variant' => $variant, 'version' => $version, 'filename' => "Diwan-{$file}", 'path' => $file]
    );
    return (int) TestKit::scalar('SELECT id FROM releases WHERE version = :v', ['v' => $version]);
}

/** The licence row issueToken() takes, as issue-download.php passes it. */
function licenseRow(int $licenseId): array
{
    $stmt = Diwan\Database\Database::pdo()->prepare('SELECT * FROM licenses WHERE id = :id');
    $stmt->execute(['id' => $licenseId]);
    return $stmt->fetch();
}

/** A licence id with downloads available, plus a token for it. */
function issuedDownload(): array
{
    fixtureRelease();
    [$order] = TestKit::paidLicense(TestKit::customer());
    $licenseId = (int) TestKit::scalar('SELECT id FROM licenses WHERE order_id = :id', ['id' => $order['id']]);
    $issued = (new DownloadService())->issueToken(licenseRow($licenseId), 'windows', TestKit::ip());
    return [$licenseId, $issued['token']];
}

function deniedWith(int $status, callable $redeem, string $message): void
{
    try {
        $redeem();
    } catch (DownloadDenied $e) {
        TestKit::same($status, $e->status, $message);
        return;
    }
    throw new TestFailure("{$message} — the download was allowed");
}

/** A test IP with no download attempts yet: TestKit::ip() is random and can repeat one a throttle test filled. */
function freshIp(): string
{
    do {
        $ip = TestKit::ip();
    } while ((int) TestKit::scalar('SELECT COUNT(*) FROM download_attempts WHERE ip = :ip', ['ip' => $ip]) > 0);
    return $ip;
}

/** The lookup hash of a random, almost certainly unissued key: one brute-force guess. */
function guessHash(): string
{
    return (new Diwan\License\LicenseService())->lookupHash('DIWAN-' . strtoupper(bin2hex(random_bytes(16))));
}

return [
    'a token redeems to the installer once, and counts the download' => static function (): void {
        [$licenseId, $token] = issuedDownload();
        $target = (new DownloadService())->redeem($token, TestKit::ip());
        TestKit::check(is_file((string) $target['path']), 'resolves to the file in private storage');
        TestKit::same(1, (int) TestKit::scalar('SELECT downloads_used FROM licenses WHERE id = :id', ['id' => $licenseId]), 'downloads counted');
        deniedWith(410, static fn () => (new DownloadService())->redeem($token, TestKit::ip()), 'second use');
    },

    'an unknown token is refused' => static function (): void {
        deniedWith(404, static fn () => (new DownloadService())->redeem(str_repeat('0', 64), TestKit::ip()), 'unknown token');
    },

    'an expired token is refused and not burned' => static function (): void {
        [$licenseId, $token] = issuedDownload();
        TestKit::exec('UPDATE download_tokens SET expires_at = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE license_id = :id', ['id' => $licenseId]);
        deniedWith(410, static fn () => (new DownloadService())->redeem($token, TestKit::ip()), 'expired token');
        TestKit::same(0, (int) TestKit::scalar('SELECT downloads_used FROM licenses WHERE id = :id', ['id' => $licenseId]), 'nothing counted');
    },

    'a revoked or expired licence cannot redeem an issued token' => static function (): void {
        [$licenseId, $token] = issuedDownload();
        TestKit::exec('UPDATE licenses SET status = "revoked" WHERE id = :id', ['id' => $licenseId]);
        deniedWith(403, static fn () => (new DownloadService())->redeem($token, TestKit::ip()), 'revoked licence');

        [$licenseId, $token] = issuedDownload();
        TestKit::exec('UPDATE licenses SET expires_at = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE id = :id', ['id' => $licenseId]);
        deniedWith(403, static fn () => (new DownloadService())->redeem($token, TestKit::ip()), 'expired licence');
    },

    'the download quota is enforced at redemption' => static function (): void {
        [$licenseId, $token] = issuedDownload();
        TestKit::exec('UPDATE licenses SET downloads_used = max_downloads WHERE id = :id', ['id' => $licenseId]);
        deniedWith(403, static fn () => (new DownloadService())->redeem($token, TestKit::ip()), 'quota used up');
    },

    'a missing installer file costs the customer nothing' => static function (): void {
        [$licenseId, $token] = issuedDownload();
        TestKit::exec(
            'UPDATE releases r JOIN download_tokens t ON t.release_id = r.id SET r.storage_path = "missing.exe" WHERE t.license_id = :id',
            ['id' => $licenseId]
        );
        deniedWith(503, static fn () => (new DownloadService())->redeem($token, TestKit::ip()), 'missing file');
        TestKit::same(null, TestKit::scalar('SELECT used_at FROM download_tokens WHERE license_id = :id', ['id' => $licenseId]), 'token not burned');
    },

    'storage paths cannot escape private storage' => static function (): void {
        [$licenseId, $token] = issuedDownload();
        TestKit::exec(
            'UPDATE releases r JOIN download_tokens t ON t.release_id = r.id SET r.storage_path = "../test.env" WHERE t.license_id = :id',
            ['id' => $licenseId]
        );
        deniedWith(503, static fn () => (new DownloadService())->redeem($token, TestKit::ip()), 'path traversal');
    },

    'link requests are limited to 10 per IP per hour' => static function (): void {
        $service = new DownloadService();
        $ip = freshIp();
        for ($i = 0; $i < 10; $i++) {
            TestKit::check($service->allowAttempt($ip, guessHash()), "attempt " . ($i + 1) . ' allowed');
        }
        TestKit::check(!$service->allowAttempt($ip, guessHash()), 'the 11th is refused');
        TestKit::check($service->allowAttempt(freshIp(), guessHash()), 'another IP is unaffected');
    },

    '50 rapid guesses from one IP: only the first 10 get through' => static function (): void {
        $service = new DownloadService();
        $ip = freshIp();
        $allowed = 0;
        for ($i = 0; $i < 50; $i++) {
            $allowed += $service->allowAttempt($ip, guessHash()) ? 1 : 0;
        }
        TestKit::same(10, $allowed, 'allowed of 50');
    },

    'past the hourly limit, an IP is capped at 30 a day' => static function (): void {
        $service = new DownloadService();
        $ip = freshIp();
        for ($i = 0; $i < 29; $i++) {
            TestKit::exec(
                'INSERT INTO download_attempts (ip, key_hash, attempted_at) VALUES (:ip, :k, DATE_SUB(NOW(), INTERVAL 3 HOUR))',
                ['ip' => $ip, 'k' => guessHash()]
            );
        }
        TestKit::check($service->allowAttempt($ip, guessHash()), 'the 30th of the day is allowed');
        TestKit::check(!$service->allowAttempt($ip, guessHash()), 'the 31st is refused, though the hour is quiet');
    },

    'one key is limited to 5 tries in 15 minutes, across IPs' => static function (): void {
        $service = new DownloadService();
        $key = guessHash();
        for ($i = 0; $i < 5; $i++) {
            TestKit::check($service->allowAttempt(freshIp(), $key), 'try ' . ($i + 1) . ' allowed');
        }
        TestKit::check(!$service->allowAttempt(freshIp(), $key), 'the 6th from a fresh IP is refused');
        TestKit::check($service->allowAttempt(freshIp(), guessHash()), 'another key is unaffected');
    },

    'new keys carry 128 random bits, and a legacy 64-bit key still downloads' => static function (): void {
        $customer = TestKit::customer();
        [, $key] = TestKit::paidLicense($customer);
        TestKit::check(preg_match('/^DIWAN(-[0-9A-F]{4}){8}$/', $key) === 1, "new key shape: 8 groups");

        // Newest of all, so no other test's deliberately broken release is picked.
        TestKit::exec('UPDATE releases SET released_at = DATE_ADD(NOW(), INTERVAL 2 DAY) WHERE id = :id', ['id' => fixtureRelease()]);
        $legacy ='DIWAN-' . implode('-', array_map(static fn () => strtoupper(bin2hex(random_bytes(2))), range(1, 4)));
        $licenses = new Diwan\License\LicenseService();
        TestKit::exec(
            'UPDATE licenses SET license_key_hash = :h WHERE customer_id = :c',
            ['h' => $licenses->lookupHash($legacy), 'c' => $customer]
        );
        $license = $licenses->findActive(strtolower($legacy));
        TestKit::check($license !== null, 'legacy key found, as typed in lower case');
        $issued = (new DownloadService())->issueToken($license, 'windows', TestKit::ip());
        TestKit::same('installer bytes', file_get_contents((new DownloadService())->redeem($issued['token'], TestKit::ip())['path']), 'served');
    },

    'a requested build wins, with the platform-wide build as fallback' => static function (): void {
        $intel = fixtureRelease('macos', 'intel');
        [$order] = TestKit::paidLicense(TestKit::customer());
        $licenseId = (int) TestKit::scalar('SELECT id FROM licenses WHERE order_id = :id', ['id' => $order['id']]);
        $service = new DownloadService();
        $service->issueToken(licenseRow($licenseId), 'macos', TestKit::ip(), 'intel');
        TestKit::same($intel, (int) TestKit::scalar(
            'SELECT release_id FROM download_tokens WHERE license_id = :id ORDER BY id DESC LIMIT 1', ['id' => $licenseId]
        ), 'intel build chosen');
        TestKit::throws(RuntimeException::class, static fn () => $service->issueToken(licenseRow($licenseId), 'android', TestKit::ip()),
            'a platform with no release has nothing to issue', 'No active release');
    },
    'a release picks one installer per build and ignores everything else' => static function (): void {
        $asset = static fn (string $name, int $size = 1000): array => ['name' => $name, 'size' => $size];
        $chosen = ReleaseRegistrar::choose([
            $asset('Diwan_1.3.3_x64-setup.exe'), $asset('Diwan_1.3.3_x64_en-US.msi'),
            $asset('Diwan_1.3.3_x86-setup.exe'), $asset('Diwan_1.3.3_x86_en-US.msi'),
            $asset('Diwan_1.3.3_aarch64.dmg'), $asset('Diwan_1.3.3_x64.dmg'),
            $asset('Diwan_1.3.3_amd64.AppImage'), $asset('Diwan_1.3.3_amd64.deb'), $asset('Diwan-1.3.3-1.x86_64.rpm'),
            $asset('app-universal-release.apk'), $asset('app-arm64-release.apk', 9000), $asset('app-universal-release.aab'),
            $asset('latest.json'), $asset('Diwan_x64.app.tar.gz'),
        ]);
        $names = array_map(static fn (array $builds): array => array_map(static fn (array $a): string => $a['name'], $builds), $chosen);
        TestKit::same([
            'windows' => ['x64' => 'Diwan_1.3.3_x64-setup.exe', 'x86' => 'Diwan_1.3.3_x86-setup.exe'],
            'macos'   => ['apple-silicon' => 'Diwan_1.3.3_aarch64.dmg', 'intel' => 'Diwan_1.3.3_x64.dmg'],
            'linux'   => ['appimage' => 'Diwan_1.3.3_amd64.AppImage', 'deb' => 'Diwan_1.3.3_amd64.deb', 'rpm' => 'Diwan-1.3.3-1.x86_64.rpm'],
            'android' => ['' => 'app-universal-release.apk'],
        ], $names, 'the picks match the documented rules');
    },

    'registering a release replaces only the platforms it has builds for' => static function (): void {
        $admin = TestKit::admin();
        $oldWindows = fixtureRelease('windows');
        $oldMac = fixtureRelease('macos');
        $tag = TestKit::RELEASE_PREFIX . bin2hex(random_bytes(4));
        $assets = [
            ['name' => 'Diwan_x64-setup.exe', 'size' => 100],
            ['name' => 'Diwan_x86-setup.exe', 'size' => 90],
        ];

        $summary = (new ReleaseAdmin())->registerAssets($tag, $assets, $admin);

        TestKit::same(0, (int) TestKit::scalar('SELECT is_active FROM releases WHERE id = :id', ['id' => $oldWindows]), 'the old Windows build stops being served');
        TestKit::same(1, (int) TestKit::scalar('SELECT is_active FROM releases WHERE id = :id', ['id' => $oldMac]), 'macOS keeps the build it had');
        TestKit::same(2, (int) TestKit::scalar('SELECT COUNT(*) FROM releases WHERE github_tag = :t AND is_active = 1 AND source = "github"', ['t' => $tag]), 'both Windows builds are live');
        TestKit::same(['macos', 'linux', 'android'], $summary['missing'], 'the admin is told what was not on the release');
        TestKit::same(1, (int) TestKit::scalar('SELECT COUNT(*) FROM audit_logs WHERE action = "release.register" AND details LIKE :t', ['t' => "%{$tag}%"]), 'it is audited');

        (new ReleaseAdmin())->registerAssets($tag, $assets, $admin);
        TestKit::same(2, (int) TestKit::scalar('SELECT COUNT(*) FROM releases WHERE github_tag = :t', ['t' => $tag]), 'registering twice changes nothing');
    },

    'a release with no installers or a malformed tag changes nothing' => static function (): void {
        $admin = TestKit::admin();
        $old = fixtureRelease('windows');
        $tag = TestKit::RELEASE_PREFIX . bin2hex(random_bytes(4));
        TestKit::throws(UserFacingException::class, static fn () => (new ReleaseAdmin())->registerAssets($tag, [['name' => 'notes.txt', 'size' => 1]], $admin), 'no installers is refused');
        TestKit::throws(UserFacingException::class, static fn () => (new ReleaseAdmin())->previewGithub('../../etc'), 'a bad tag never reaches GitHub');
        TestKit::same(1, (int) TestKit::scalar('SELECT is_active FROM releases WHERE id = :id', ['id' => $old]), 'the current build keeps serving');
    },
];
