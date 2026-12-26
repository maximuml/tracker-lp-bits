import { test, expect } from '@playwright/test';
import { login } from '../fixtures/auth';

// WebAuthn forbids IP addresses as rpId — passkey ceremonies can never run
// when the tracker is reached over a bare IP. The UI must explain this
// instead of letting users hit a SecurityError mid-ceremony.
test('passkey login blocked with explanation on bare IP host', async ({ page }) => {
  await page.goto('http://127.0.0.1/login', { waitUntil: 'networkidle' });
  await page.locator('#passkey_login').evaluate((el: HTMLElement) => el.click());
  const err = page.locator('[data-passkey-error][role="alert"]');
  await expect(err).toBeVisible();
  await expect(err).toContainText('IP');
});

test('passkey create blocked with explanation on bare IP host', async ({ page }) => {
  await login(page);
  await page.goto('/usercp?action=security', { waitUntil: 'networkidle' });
  // layer.alert renders through the nx-layer native <dialog> shim
  await page.locator('#passkey_create').evaluate((el: HTMLElement) => el.click());
  const dialog = page.locator('dialog[open]');
  await expect(dialog).toBeVisible({ timeout: 5000 });
  await expect(dialog).toContainText('IP');
});
