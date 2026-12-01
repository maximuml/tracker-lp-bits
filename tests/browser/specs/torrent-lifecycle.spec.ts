import { test, expect } from '@playwright/test';
import { AUTH_STATE } from '../fixtures/auth';

test.use({ storageState: AUTH_STATE });

async function firstFixtureTorrentId(page: import('@playwright/test').Page): Promise<string> {
  await page.goto('/torrents.php?search=Live+at+the+Hall', { waitUntil: 'networkidle' });
  const href = await page.locator('a[href*="/web/details/"]').first().getAttribute('href');
  if (!href) throw new Error('no torrents visible in the list');
  return href.match(/details\/(\d+)/)![1];
}

test('details renders mediainfo, files and peer sections', async ({ page }) => {
  const id = await firstFixtureTorrentId(page);
  await page.goto(`/web/details/${id}`, { waitUntil: 'networkidle' });
  await expect(page.locator('body')).toContainText(/Matroska|AVC|FLAC/);
  await expect(page.locator('body')).toContainText(/Files & peers/i);
  await expect(page.locator('body')).toContainText(/User Comments/i);
});

test('download serves the torrent file payload', async ({ page }) => {
  const id = await firstFixtureTorrentId(page);
  const response = await page.request.get(`/download?id=${id}`);
  expect(response.status()).toBe(200);
  const body = await response.body();
  expect(body.length).toBeGreaterThan(50);
  expect(body[0]).toBe(0x64);
});

test('comment can be written on details', async ({ page }) => {
  const id = await firstFixtureTorrentId(page);
  await page.goto(`/web/details/${id}#comments`, { waitUntil: 'networkidle' });
  const marker = `e2e-comment-${Date.now()}`;
  const box = page.locator('textarea[name="body"], textarea[name="text"]').first();
  await expect(box).toBeVisible();
  await box.fill(marker);
  await box.locator('xpath=ancestor::form[1]').locator('button[type="submit"], input[type="submit"]').first().click();
  await page.waitForLoadState('networkidle');
  await expect(page.locator('body')).toContainText(marker);
});

test('thanks and bookmark actions respond', async ({ page }) => {
  const errors: string[] = [];
  page.on('pageerror', (err) => errors.push(err.message));
  const id = await firstFixtureTorrentId(page);
  await page.goto(`/web/details/${id}`, { waitUntil: 'networkidle' });

  const thanks = page.locator('input[wire\\:click="thank"]').first();
  await expect(thanks).toBeVisible();
  if (await thanks.isEnabled()) {
    await thanks.click();
    await page.waitForTimeout(1500);
  }
  await expect(page.locator('body')).not.toContainText('no thanks added yet', { timeout: 10000 });

  const bookmark = page.locator('a[data-nx-bookmark]').first();
  await expect(bookmark).toBeVisible();
  const before = await bookmark.getAttribute('data-bookmarked');
  await bookmark.click();
  await expect(bookmark).not.toHaveAttribute('data-bookmarked', before ?? '0', { timeout: 10000 });
  expect(errors).toEqual([]);
});

test('torrents list paginates beyond page one', async ({ page }) => {
  await page.goto('/torrents.php', { waitUntil: 'networkidle' });
  const next = page.locator('nav a[rel="next"]').first();
  await expect(next).toBeVisible();
  await next.click();
  await page.waitForLoadState('networkidle');
  await expect(page.locator('a[href*="/web/details/"]').first()).toBeVisible();
  expect(page.url()).toMatch(/page/);
});

test('torrent edit saves a changed description', async ({ page }) => {
  const id = await firstFixtureTorrentId(page);
  await page.goto(`/edit?id=${id}`, { waitUntil: 'networkidle' });
  const descr = page.locator('textarea[name="descr"]').first();
  await expect(descr).toBeVisible();
  const marker = `e2e-edit-${Date.now()}`;
  await descr.fill(`fixture description ${marker}`);
  await descr.locator('xpath=ancestor::form[1]').locator('button[type="submit"], input[type="submit"]').first().click();
  await page.waitForLoadState('networkidle');
  await page.goto(`/web/details/${id}`, { waitUntil: 'networkidle' });
  await expect(page.locator('body')).toContainText(marker);
});
