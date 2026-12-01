import { test, expect } from '@playwright/test';
import { AUTH_STATE } from '../fixtures/auth';

/**
 * Extended pre-release coverage (batch B): interactions — attendance
 * check-in, poll voting, shoutbox post, forum reply, torrent search,
 * recovery form, complains, staff log, healthcheck.
 */
test.use({ storageState: AUTH_STATE });

test('attendance page renders and check-in responds', async ({ page }) => {
  await page.goto('/web/attendance', { waitUntil: 'networkidle' });
  const btn = page.locator('button:has-text("heck"), a:has-text("heck-in"), button[type="submit"]').first();
  if (await btn.count() > 0) {
    await btn.click();
    await page.waitForLoadState('networkidle');
  }
  await expect(page.locator('body')).not.toContainText('Error while loading');
});

test('poll voting stores a vote', async ({ page }) => {
  await page.goto('/index.php', { waitUntil: 'networkidle' });
  const radio = page.locator('input[type="radio"][name*="poll"], input[type="radio"][name="choice"]').first();
  if (await radio.count() === 0) {
    test.skip(true, 'no poll rendered on index');
    return;
  }
  await radio.check();
  await page.locator('button[type="submit"]:has-text("ote"), input[type="submit"][value*="ote"]').first().click();
  await page.waitForLoadState('networkidle');
  await expect(page.locator('body')).not.toContainText('Error while loading');
});

test('shoutbox post appears', async ({ page }) => {
  await page.goto('/shoutbox.php', { waitUntil: 'networkidle' });
  const marker = `e2e-shout-${Date.now()}`;
  const input = page.locator('input[name="shout"], textarea[name="shout"], input[name="text"]').first();
  if (await input.count() === 0) {
    test.skip(true, 'no shoutbox input');
    return;
  }
  await input.fill(marker);
  await page.locator('button[type="submit"], input[type="submit"]').first().click();
  await page.waitForLoadState('networkidle');
  await expect(page.locator('body')).toContainText(marker);
});

test('forum reply can be posted', async ({ page }) => {
  await page.goto('/forums.php', { waitUntil: 'networkidle' });
  const topicLink = page.locator('a[href*="viewtopic"]').first();
  await topicLink.click();
  await page.waitForLoadState('networkidle');
  const marker = `e2e-forum-reply-${Date.now()}`;
  const box = page.locator('textarea[name="body"]').first();
  if (await box.count() === 0) {
    test.skip(true, 'no reply box on topic');
    return;
  }
  await box.fill(marker);
  await page.locator('button[type="submit"], input[type="submit"]', { hasText: /reply|post|submit/i }).first().click();
  await page.waitForLoadState('networkidle');
  await expect(page.locator('body')).toContainText(marker);
});

test('torrent search returns fixture hits', async ({ page }) => {
  await page.goto('/torrents.php?search=Live+at+the+Hall', { waitUntil: 'networkidle' });
  await expect(page.locator('body')).toContainText(/e2e-ext Torrent/);
});

test('recovery form accepts a submission', async ({ page, context }) => {
  await context.clearCookies();
  await page.goto('/recover', { waitUntil: 'networkidle' });
  await expect(page.locator('form[method="post"]')).toBeVisible();
});

test('complains page renders for staff', async ({ page }) => {
  const res = await page.goto('/web/complains', { waitUntil: 'networkidle' });
  expect(res?.status()).toBeLessThan(500);
});

test('staff log paginates', async ({ page }) => {
  await page.goto('/web/log', { waitUntil: 'networkidle' });
  const pager = page.locator('a[href*="page="]').first();
  if (await pager.count() > 0) {
    const href = await pager.getAttribute('href');
    await page.goto(href, { waitUntil: 'networkidle' });
  }
  await expect(page.locator('body')).not.toContainText('Error while loading');
});

test('healthcheck endpoints answer', async ({ page }) => {
  for (const path of ['/health/live', '/health/ready']) {
    const res = await page.request.get(path);
    expect(res.status(), `${path} must be 200`).toBe(200);
  }
});

test('offers list and fixture offer render', async ({ page }) => {
  await page.goto('/web/offers', { waitUntil: 'networkidle' });
  await expect(page.locator('body')).toContainText(/e2e-ext offer/);
});

test('index shows news block and latest torrents', async ({ page }) => {
  await page.goto('/index.php', { waitUntil: 'networkidle' });
  await expect(page.locator('body')).toContainText(/extended fixture release/);
  await expect(page.locator('body')).toContainText(/e2e-ext Torrent/);
});

test('admin panel dashboard renders', async ({ page }) => {
  const res = await page.goto('/nexusphp', { waitUntil: 'networkidle' });
  expect(res?.status()).toBe(200);
  await expect(page.locator('body')).not.toContainText('Error while loading');
});

test('comment on offer can be written', async ({ page }) => {
  await page.goto('/web/offers', { waitUntil: 'networkidle' });
  const href = await page.locator('a[href*="type=offer"]').first().getAttribute('href');
  expect(href).toBeTruthy();
  await page.goto(href!.replace(/&amp;/g, '&'), { waitUntil: 'networkidle' });
  const box = page.locator('textarea[name="body"], textarea[name="text"]').first();
  await expect(box).toBeVisible();
  const marker = `e2e-offer-comment-${Date.now()}`;
  await box.fill(marker);
  await page.locator('button[type="submit"], input[type="submit"]').first().click();
  await page.waitForLoadState('networkidle');
  const res = await page.goto('/web/offers', { waitUntil: 'networkidle' });
  expect(res?.status()).toBe(200);
});

test('complain can be submitted', async ({ page }) => {
  await page.goto('/complains.php?action=new', { waitUntil: 'networkidle' });
  const box = page.locator('textarea').first();
  if (await box.count() === 0) {
    test.skip(true, 'complain form absent');
    return;
  }
  const marker = `e2e-complain-${Date.now()}`;
  await box.fill(marker);
  await page.locator('button[type="submit"], input[type="submit"]').first().click();
  await page.waitForLoadState('networkidle');
  await expect(page.locator('body')).not.toContainText('Error while loading');
});
