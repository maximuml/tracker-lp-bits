import { test, expect } from '@playwright/test';
import { login } from '../fixtures/auth';

// WebAuthn forbids IP addresses as rpId — passkey ceremonies can never run
// when the tracker is reached over a bare IP. The UI must explain this
// instead of letting users hit a SecurityError mid-ceremony.
test('passkey login blocked with explanation on bare IP host', async ({ page }) => {
  await page.addInitScript(() => {
    (window as any).__alerts = [] as string[];
    window.alert = (m?: any) => { (window as any).__alerts.push(String(m)); };
  });
  await page.goto('http://127.0.0.1/login', { waitUntil: 'networkidle' });
  await page.locator('#passkey_login').evaluate((el: HTMLElement) => el.click());
  const alerts = await page.evaluate(() => (window as any).__alerts);
  expect(alerts.length).toBe(1);
  expect(alerts[0]).toContain('IP');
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
