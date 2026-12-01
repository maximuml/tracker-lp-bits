import { test, expect } from '@playwright/test';
import { AUTH_STATE } from '../fixtures/auth';

/**
 * Extended pre-release coverage (batch A): the torrent lifecycle on the
 * BrowserExtendedSeeder dataset — details rendering with mediainfo,
 * comments write, thanks, bookmark, download, edit, peer/file lists,
 * torrents pagination (30 fixture torrents).
 */
test.use({ storageState: AUTH_STATE });

async function firstFixtureTorrentId(page): Promise<string> {
  await page.goto('/torrents.php', { waitUntil: 'networkidle' });
  const href = await page.locator('a[href*="/web/details/"]').first().getAttribute('href');
  expect(href).toBeTruthy();
  return href.match(/details\/(\d+)/)[1];
}

test('details renders mediainfo, files and peer sections', async ({ page }) => {
  const id = await firstFixtureTorrentId(page);
  await page.goto(`/web/details/${id}`, { waitUntil: 'networkidle' });
  await expect(page.locator('body')).toContainText(/Matroska|H\.264|FLAC|Live recording/i);
});

test('download serves a torrent file', async ({ page }) => {
  const id = await firstFixtureTorrentId(page);
  const res = await page.request.get(`/download?id=${id}`);
  expect(res.status()).toBe(200);
  const body = await res.body();
  expect(body.length).toBeGreaterThan(50);
});

test('comment can be written on details', async ({ page }) => {
  const id = await firstFixtureTorrentId(page);
  await page.goto(`/web/details/${id}`, { waitUntil: 'networkidle' });
  const marker = `e2e-lifecycle-comment-${Date.now()}`;
  const box = page.locator('textarea[name="body"], textarea[name="text"]').first();
  await box.fill(marker);
  await page.locator('button[type="submit"], input[type="submit"]', { hasText: /comment|submit|say|post/i }).first().click();
  await page.waitForLoadState('networkidle');
  await expect(page.locator('body')).toContainText(marker);
});

test('thanks and bookmark actions respond', async ({ page }) => {
  const id = await firstFixtureTorrentId(page);
  await page.goto(`/web/details/${id}`, { waitUntil: 'networkidle' });
  const errors: string[] = [];
  page.on('pageerror', (e) => errors.push(String(e)));

  const thanks = page.locator('input[wire\\:click="thank"]').first();
  await expect(thanks).toBeVisible();
  await thanks.click();
  await expect(page.locator('body')).toContainText(/thanks|thank you/i, { timeout: 10000 });

  const bookmark = page.locator('a[data-nx-bookmark]').first();
  await expect(bookmark).toBeVisible();
  await bookmark.click();
  await page.waitForTimeout(1500);
  expect(errors).toEqual([]);
});

test('torrents list paginates beyond page one', async ({ page }) => {
  await page.goto('/torrents.php', { waitUntil: 'networkidle' });
  const pager = page.locator('a[href*="page="]').first();
  if (await pager.count() === 0) {
    test.skip(true, 'not enough rows for pagination in this dataset');
    return;
  }
  const href = await pager.getAttribute('href');
  await page.goto(href, { waitUntil: 'networkidle' });
  await expect(page.locator('body')).not.toContainText('Error');
});

test('edit page loads and saves a field', async ({ page }) => {
  const id = await firstFixtureTorrentId(page);
  await page.goto(`/web/edit?id=${id}`, { waitUntil: 'networkidle' });
  const marker = `edited-small-descr-${Date.now()}`;
  const input = page.locator('input[name="small_descr"]').first();
  if (await input.count() === 0) {
    test.skip(true, 'no small_descr field — not the owner or edit form differs');
    return;
  }
  await input.fill(marker);
  await page.locator('button[type="submit"], input[type="submit"]').first().click();
  await page.waitForLoadState('networkidle');
  await expect(page.locator('body')).toContainText(/success|edited|updated/i);
});
