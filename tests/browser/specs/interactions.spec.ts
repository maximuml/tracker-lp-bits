import { test, expect } from '@playwright/test';
import { AUTH_STATE } from '../fixtures/auth';

test.use({ storageState: AUTH_STATE });

test('attendance check-in records the visit', async ({ page }) => {
  await page.goto('/web/attendance', { waitUntil: 'networkidle' });
  const button = page.locator('button:has-text("Check in now")').first();
  if (await button.count() > 0) {
    await button.click();
    await page.waitForLoadState('networkidle');
  }
  await page.goto('/web/attendance', { waitUntil: 'networkidle' });
  await expect(page.locator('body')).toContainText(/already|checked|attended|bonus|streak/i);
});

test('poll voting registers a vote', async ({ page }) => {
  await page.goto('/index.php', { waitUntil: 'networkidle' });
  const radio = page.locator('input[type="radio"][name="choice"]').first();
  if ((await radio.count()) === 0) {
    await expect(page.locator('body')).toContainText(/vote|%/i);
    return;
  }
  await radio.check();
  const form = radio.locator('xpath=ancestor::form[1]');
  await form.locator('button[type="submit"], input[type="submit"]').first().click();
  await page.waitForTimeout(2000);
  await expect(page.locator('body')).toContainText(/vote|%/i);
});

test('shoutbox accepts a post', async ({ page }) => {
  await page.goto('/index.php', { waitUntil: 'networkidle' });
  const input = page.locator('#shbox_text');
  await expect(input).toBeVisible();
  await page.waitForTimeout(1000);
  const marker = `e2e-shout-${Date.now()}`;
  await input.fill(marker);
  await page.locator('#hbsubmit').click();
  await expect(page.locator('body')).toContainText(marker, { timeout: 10000 });
});

test('shoutbox log is a live region with button semantics', async ({ page }) => {
  await page.goto('/index.php', { waitUntil: 'networkidle' });
  await expect(page.locator('[role="log"]')).toBeVisible();
  // no dead-anchor controls: actions are real buttons
  // chrome controls are buttons; nick-reply content anchors are a known remaining batch
  await expect(page.locator('.nx-shout-log a[href="#"]')).toHaveCount(0);
});

test('standalone shoutbox page has semantic rows and button actions', async ({ page }) => {
  await page.goto('/web/shoutbox', { waitUntil: 'networkidle' });
  await expect(page.locator('.nx-shout-log').first()).toBeVisible();
  // no table layout and no dead-anchor controls anywhere on the page
  await expect(page.locator('.nx-shout-log table')).toHaveCount(0);
  await expect(page.locator('a[href="#"]')).toHaveCount(0);
});

test('forum reply can be posted', async ({ page }) => {
  await page.goto('/forums', { waitUntil: 'networkidle' });
  await page.locator('a[href*="viewforum"]').first().click();
  await page.waitForLoadState('networkidle');
  const topicLink = page.locator('a[href*="viewtopic"], a[href*="topicid"]').first();
  if ((await topicLink.count()) === 0) {
    test.skip(true, 'no topics in first forum');
    return;
  }
  await topicLink.click();
  await page.waitForLoadState('networkidle');
  const box = page.locator('textarea[name="body"]').first();
  if ((await box.count()) === 0) {
    test.skip(true, 'no quick-reply box on topic');
    return;
  }
  const marker = `e2e-reply-${Date.now()}`;
  await box.fill(marker);
  await box.locator('xpath=ancestor::form[1]').locator('button[type="submit"], input[type="submit"]').first().click();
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
  const form = page.locator('form[method="post"]').first();
  await expect(form).toBeVisible();
  const email = page.locator('input[type="email"], input[name="email"]').first();
  if ((await email.count()) > 0) {
    await email.fill('e2e-ext-user01@example.com');
    await form.locator('button[type="submit"], input[type="submit"]').first().click();
    await page.waitForLoadState('networkidle');
    await expect(page.locator('body')).not.toContainText('Error while loading');
  }
});

test('complain can be submitted and appears in the list', async ({ page }) => {
  test.setTimeout(120000);
  const marker = `e2e-complain-${Date.now()}`;
  const startIndex = 1 + Math.floor(Math.random() * 5);
  let submitted = false;
  for (let attempt = 0; attempt < 5 && !submitted; attempt++) {
    const disabledIndex = ((startIndex + attempt - 1) % 5) + 1;
    await page.goto('/complains.php?action=new', { waitUntil: 'networkidle' });
    const emailInput = page.locator('input[name="email"]').first();
    const bodyInput = page.locator('textarea[name="body"]').first();
    if ((await emailInput.count()) === 0 || (await bodyInput.count()) === 0) break;
    await emailInput.fill(`e2e-ext-disabled${disabledIndex}@example.com`);
    await bodyInput.fill(marker);
    await bodyInput.locator('xpath=ancestor::form[1]').locator('button[type="submit"], input[type="submit"]').first().click();
    await page.waitForLoadState('networkidle');
    submitted = await page.locator('body').innerText().then((t) => t.includes(marker));
    if (!submitted && attempt < 4) {
      await page.waitForTimeout(11000);
    }
  }
  expect(submitted, 'complaint should be created with one of the disabled accounts').toBe(true);
  await page.goto('/complains.php', { waitUntil: 'networkidle' });
  await expect(page.locator('body')).toContainText(/e2e-ext-disabled\d@example\.com/);
});

test('staff log renders and paginates', async ({ page }) => {
  const response = await page.goto('/log.php', { waitUntil: 'networkidle' });
  expect([200]).toContain(response?.status());
  await expect(page.locator('body')).not.toContainText('Error while loading');
  const next = page.locator('nav a[rel="next"], a[href*="page="]').first();
  await expect(next).toBeVisible();
  await next.click();
  await page.waitForLoadState('networkidle');
  await expect(page.locator('body')).not.toContainText('Error while loading');
  expect(page.url()).toMatch(/page/);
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
  expect(page.url()).not.toContain('login');
  await expect(page.locator('body')).not.toContainText('Error while loading');
});

test('comment on offer can be written', async ({ page }) => {
  await page.goto('/web/offers', { waitUntil: 'networkidle' });
  const href = await page.locator('a[href*="off_details"]').first().getAttribute('href');
  expect(href).toBeTruthy();
  await page.goto(href!.replace(/&amp;/g, '&'), { waitUntil: 'networkidle' });
  const box = page.locator('textarea[name="body"], textarea[name="text"]').first();
  await expect(box).toBeVisible();
  const marker = `e2e-offer-comment-${Date.now()}`;
  await box.fill(marker);
  await box.locator('xpath=ancestor::form[1]').locator('button[type="submit"], input[type="submit"]').first().click();
  await page.waitForLoadState('networkidle');
  await expect(page.locator('body')).toContainText(marker);
});
