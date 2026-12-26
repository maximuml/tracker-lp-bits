import { expect, test, type Page } from '@playwright/test';
import { login } from '../fixtures/auth';
import { watchIssues } from '../helpers';

/**
 * Passkey end-to-end: register on the security settings page, log out,
 * log back in with the passkey, delete it. Uses a CDP virtual
 * authenticator — chromium-only, real WebAuthn ceremony both ways.
 *
 * Runs on `localhost` rather than the suite's 127.0.0.1: the WebAuthn
 * spec forbids IP addresses as rpId, so the ceremony throws
 * `SecurityError: This is an invalid domain` on any IP-only origin.
 * The spec therefore performs its own form login on the localhost
 * origin instead of replaying the shared 127.0.0.1 auth state.
 */
test.use({ baseURL: 'http://localhost' });

async function addVirtualAuthenticator(page: Page): Promise<string> {
  const cdp = await page.context().newCDPSession(page);
  await cdp.send('WebAuthn.enable');
  const { authenticatorId } = (await cdp.send('WebAuthn.addVirtualAuthenticator', {
    options: {
      protocol: 'ctap2',
      transport: 'internal',
      hasResidentKey: true,
      hasUserVerification: true,
      isUserVerified: true,
      automaticPresenceSimulation: true,
    },
  })) as { authenticatorId: string };
  return authenticatorId;
}

test('passkey register, login, delete end-to-end', async ({ page }) => {
  test.skip(
    page.context().browser()?.browserType().name() !== 'chromium',
    'CDP virtual authenticator requires chromium',
  );
  const issues = watchIssues(page);
  await addVirtualAuthenticator(page);
  // The login page auto-starts conditional mediation when the browser
  // reports it available. In headless chromium the conditional ceremony
  // never resolves (no autofill UI exists) and it disables the manual
  // button while pending — so the spec pins CMA off. The explicit
  // non-conditional ceremony the button then drives is still the real
  // WebAuthn assertion end-to-end.
  await page.addInitScript(() => {
    if (window.PublicKeyCredential) {
      window.PublicKeyCredential.isConditionalMediationAvailable = async () => false;
    }
  });
  await login(page);

  // 1. Register a passkey from the security settings page. The assertion
  // must be the row count INCREASING, not a row being visible: leftover
  // passkeys from earlier runs render delete buttons immediately, and
  // navigating away while the create ceremony is still in flight aborts
  // it — the authenticator then holds no credential and the login step
  // can never succeed.
  await page.goto('/usercp?action=security', { waitUntil: 'networkidle' });
  const deleteButton = page.locator('button[data-passkey-id]');
  const before = await deleteButton.count();
  await page.locator('#passkey_create').click();
  await expect
    .poll(async () => deleteButton.count(), { timeout: 20_000 })
    .toBe(before + 1);

  // 2. Drop the session and log back in with the passkey.
  await page.context().clearCookies();
  await page.goto('/login', { waitUntil: 'networkidle' });
  // The login page auto-starts conditional mediation when available —
  // with a resident-key virtual authenticator that resolves without any
  // gesture, so the click below races the automatic flow. Both paths are
  // the feature working end-to-end; accept either.
  await page.locator('#passkey_login').click();
  await page.waitForURL(/\/index(\.php)?/, { timeout: 20_000 });

  const cookies = await page.context().cookies();
  expect(
    cookies.some((c) => c.name === 'c_secure_pass'),
    'passkey login must set the auth cookie',
  ).toBeTruthy();

  // 3. Delete the passkey so reruns start clean; the empty state returns.
  await page.goto('/usercp?action=security', { waitUntil: 'networkidle' });
  const beforeDelete = await page.locator('button[data-passkey-id]').count();
  await page.locator('button[data-passkey-id]').first().click();
  // layer.confirm renders through the nx-layer native <dialog> shim —
  // the accept (yes) button is the first .nx-modal__btn.
  await page.locator('dialog[open] .nx-modal__btn').first().click();
  await expect
    .poll(async () => page.locator('button[data-passkey-id]').count(), { timeout: 20_000 })
    .toBe(beforeDelete - 1);

  expect(issues.pageErrors, 'uncaught page errors').toEqual([]);
});
