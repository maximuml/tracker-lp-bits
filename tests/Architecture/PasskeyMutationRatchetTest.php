<?php

declare(strict_types=1);

namespace Tests\Architecture;

use PHPUnit\Framework\TestCase;
use Tests\Attributes\TestCategory;

/**
 * Passkey writes must live only at audited sites. The 2026-12 audit found
 * that rotating a passkey did not invalidate the passkey-lookup cache
 * (stale key authenticated announce/RSS for up to an hour) — fixed in the
 * two rotation funnels. Backfill sites (empty/invalid existing passkey)
 * are safe by construction: no positive lookup cache can exist for a key
 * that was never valid. Creation sites are safe: no prior state at all.
 *
 * Any NEW write site must either implement capture-before / clear-after
 * invalidation (see UsercpSecurityCommand) or argue safety-by-construction
 * here — silently adding one reintroduces the vulnerability class.
 *
 * Write shapes scanned: `->passkey =` property assignment, and files that
 * combine a users-table write (`->update(`/`->insert(`/`DB::table('users')`)
 * with a `'passkey' =>` array key. Allowlist pins per-file shapes so a new
 * write inside an audited file also forces a look.
 */
#[TestCategory(TestCategory::ARCHITECTURE)]
final class PasskeyMutationRatchetTest extends TestCase
{
    private const APP_DIR = __DIR__.'/../../app';

    /**
     * Audited files containing passkey write shapes.
     *
     * - Repositories/AuthRepository — the write primitive itself.
     * - Support/SiteAccess — backfill when the row has no passkey (safe
     *   by construction: no positive lookup cache for a nonexistent key).
     * - Http/Controllers/TorrentDownloadController — backfill when the
     *   stored passkey is invalid (same construction argument).
     * - Repositories/UsercpSecurityCommand — rotation funnel, implements
     *   capture-before + clear-after invalidation (fixed 2026-12).
     * - Http/Controllers/StaffModerationController — staff rotation,
     *   same capture/clear pattern (fixed 2026-12).
     * - Repositories/UserRepository, Services/RegistrationService,
     *   Services/PasswordSetup — user creation: no prior passkey state.
     *
     * @var list<string>
     */
    private const ALLOWED_FILES = [
        'Repositories/AuthRepository.php',
        'Support/SiteAccess.php',
        'Http/Controllers/TorrentDownloadController.php',
        'Repositories/UsercpSecurityCommand.php',
        'Http/Controllers/StaffModerationController.php',
        'Repositories/UserRepository.php',
        'Services/RegistrationService.php',
        'Services/PasswordSetup.php',
        // Announcer hot path: updates users counters only; the passkey array
        // keys are lock/params payloads, never written to users.passkey.
        'Services/Announce/PeerLifecycle.php',
        // Download flow: passkey appears in read/return shapes; the write
        // primitive is AuthRepository::updateUserPasskey (allowlisted).
        'Repositories/TorrentDownloadRepository.php',
    ];

    public function test_passkey_writes_are_confined_to_audited_sites(): void
    {
        $violations = [];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(self::APP_DIR, \RecursiveDirectoryIterator::SKIP_DOTS),
        );

        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $relative = str_replace(self::APP_DIR.'/', '', $file->getPathname());
            if (in_array($relative, self::ALLOWED_FILES, true)) {
                continue;
            }
            $code = (string) file_get_contents($file->getPathname());

            if (preg_match('/->passkey\s*=/', $code)) {
                $violations[] = $relative.' — assigns ->passkey outside the audited sites';
            }

            $writesUsers = preg_match('/->update\(|->insert\(|DB::table\((?:\'|")users(?:\'|")\)/', $code) === 1;
            $hasPasskeyKey = preg_match('/(?:\'|")passkey(?:\'|")\s*=>/', $code) === 1;
            if ($writesUsers && $hasPasskeyKey) {
                $violations[] = $relative.' — combines users-table writes with a passkey array key';
            }
        }

        self::assertSame(
            [],
            $violations,
            "Passkey writes outside audited sites — new rotation paths must invalidate the passkey-lookup cache:\n".implode("\n", $violations),
        );
    }
}
