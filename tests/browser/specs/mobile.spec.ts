import AxeBuilder from '@axe-core/playwright';
import { expect, test } from '@playwright/test';
import { AUTH_STATE, BROWSER_TID } from '../fixtures/auth';

/**
 * 390×844 viewport — pages must not scroll horizontally. Covers both the
 * modern chrome and representative legacy-layout pages (swept clean in
 * stage 4.2; data-nx tables become scrollers/cards via modern.css).
 */
const MODERN_PAGES = [
  '/index.php',
  '/torrents.php',
  `/details.php?id=${BROWSER_TID}`,
  '/forums.php',
  '/usercp.php',
];

const LEGACY_PAGES = [
  '/messages.php',
  '/mybonus.php',
  '/topten.php',
  '/staffpanel.php',
  '/settings.php',
  '/userdetails.php?id=1',
];

test.describe('320px BBCode toolbar', () => {
  test.use({
    viewport: { width: 320, height: 800 },
    storageState: AUTH_STATE,
  });

  test('toolbar controls wrap inside the editor', async ({ page }) => {
    await page.goto('/sendmessage?receiver=1', { waitUntil: 'networkidle' });
    await expect(page.locator('.bbcode-editor').first()).toBeVisible();
    const outside = await page.locator('.bbcode-editor').first().evaluate((root) => {
      const box = root.getBoundingClientRect();
      return [...root.querySelectorAll('input, select, button, textarea, label')]
        .filter((el) => {
          const r = el.getBoundingClientRect();
          return r.width > 0 && (r.left < box.left - 1 || r.right > box.right + 1);
        })
        .map((el) => `${el.tagName.toLowerCase()}[name=${el.getAttribute('name') ?? ''}]`);
    });
    expect(outside, `controls clipped by the editor: ${outside.join(', ')}`).toEqual([]);
  });
});

test.describe('mobile viewport', () => {
  test.use({
    viewport: { width: 390, height: 844 },
    storageState: AUTH_STATE,
  });

  for (const path of [...MODERN_PAGES, ...LEGACY_PAGES]) {
    test(`${path} has no horizontal scroll`, async ({ page }) => {
      await page.goto(path, { waitUntil: 'networkidle' });
      const overflow = await page.evaluate(
        () => document.documentElement.scrollWidth - document.documentElement.clientWidth,
      );
      expect(overflow, `${path}: horizontal overflow ${overflow}px`).toBeLessThanOrEqual(1);
    });
  }

  test('torrent card buttons do not cover the title and counters are visible', async ({ page }) => {
    await page.goto('/torrents.php', { waitUntil: 'networkidle' });
    const row = page.locator('.nxm-trow').first();
    await expect(row.locator('.nxm-trow__stat--s')).toBeVisible();
    await expect(row.locator('.nxm-trow__stat--l')).toBeVisible();
    const title = (await row.locator('.nxm-trow__main').boundingBox())!;
    for (const button of await row.locator('.nxm-trow__act').all()) {
      const box = (await button.boundingBox())!;
      expect(box.y).toBeGreaterThanOrEqual(title.y + title.height - 1);
      expect(Math.min(box.width, box.height)).toBeGreaterThanOrEqual(44);
    }
    const bookmark = (await row.locator('[data-nx-bookmark]').boundingBox())!;
    expect(Math.min(bookmark.width, bookmark.height)).toBeGreaterThanOrEqual(40);
  });

  test('burger toggles collapsed nav+userbar', async ({ page }) => {
    await page.goto('/index.php', { waitUntil: 'networkidle' });

    await expect(page.locator('summary.nxm-usermenu__toggle')).toHaveAccessibleName(
      'Account menu',
    );

    const burger = page.locator('.nxm-burger');
    const panel = page.locator('#nxm-collapse');
    await expect(burger).toBeVisible();
    await expect(burger).toHaveAttribute('aria-expanded', 'false');
    await expect(burger).toHaveAttribute('aria-controls', 'nxm-collapse');
    await expect(panel).toBeHidden();

    await burger.click();
    await expect(burger).toHaveAttribute('aria-expanded', 'true');
    await expect(panel).toBeVisible();
    await expect(page.locator('.nxm-nav__list a').first()).toBeVisible();
    await expect(page.locator('details.nxm-usermenu')).toBeVisible();

    await burger.click();
    await expect(burger).toHaveAttribute('aria-expanded', 'false');
    await expect(panel).toBeHidden();

    // Re-open, then Escape closes and returns focus to the button.
    await burger.click();
    await expect(panel).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(panel).toBeHidden();
    await expect(burger).toBeFocused();
  });

  test('nav links meet 44px touch target when menu open', async ({ page }) => {
    await page.goto('/index.php', { waitUntil: 'networkidle' });
    await page.locator('.nxm-burger').click();

    const heights = await page.locator('.nxm-nav__list a').evaluateAll(
      (els) => els.map((el) => el.getBoundingClientRect().height),
    );
    expect(heights.length).toBeGreaterThan(3);
    for (const h of heights) {
      expect(h).toBeGreaterThanOrEqual(44);
    }
  });

  test('collapsed header stays under 25% of viewport height', async ({ page }) => {
    await page.goto('/index.php', { waitUntil: 'networkidle' });
    const height = await page.evaluate(
      () => document.querySelector('.nxm-header')!.getBoundingClientRect().height,
    );
    expect(height, `collapsed header ${height}px`).toBeLessThanOrEqual(844 * 0.25);
  });

  test('torrents listing renders as cards at 390px', async ({ page }) => {
    await page.goto('/torrents.php', { waitUntil: 'networkidle' });
    const row = page.locator('.nx-torrents .nxm-trow').first();
    if (await row.count() === 0) {
      test.skip(true, 'no torrents seeded');
    }
    const display = await row.evaluate((el) => getComputedStyle(el).display);
    expect(display).toBe('flex');
    // Card stays inside the viewport and meta labels are rendered.
    const width = await row.evaluate((el) => el.getBoundingClientRect().width);
    expect(width).toBeLessThanOrEqual(390);
    await expect(row.locator('.nxm-trow__name').first()).toBeVisible();
  });

  test('burger hidden on desktop viewport', async ({ browser }) => {
    const ctx = await browser.newContext({
      viewport: { width: 1280, height: 900 },
      storageState: AUTH_STATE,
    });
    const page = await ctx.newPage();
    await page.goto('/index.php', { waitUntil: 'networkidle' });
    await expect(page.locator('.nxm-burger')).toBeHidden();
    await expect(page.locator('.nxm-nav__list a').first()).toBeVisible();
    await ctx.close();
  });
});

test.describe('mobile staff forms', () => {
  test.use({
    viewport: { width: 390, height: 844 },
    storageState: AUTH_STATE,
  });

  // #main-content is overflow-x:auto, so inner overflow never reaches
  // document.scrollWidth — measure the container itself plus the
  // geometry of its controls instead.
  for (const path of [
    '/web/modrules',
    '/web/invite?id=1',
    '/web/shoutbox_history',
    '/forums',
    '/forums?action=viewforum&forumid=1',
    '/forums?action=viewtopic&topicid=1',
    '/forums?action=viewunread',
    '/forums?action=search',
    '/web/donate',
    '/web/users',
    '/web/uploaders',
    '/web/bonus-log?uid=1',
    '/web/tags',
    '/web/staff',
    `/web/viewsnatches?id=${BROWSER_TID}`,
    '/web/getrss',
    '/web/donated',
    '/web/complains',
    '/web/staffmess',
    '/web/staffpanel',
    '/web/settings',
    '/web/faqmanage',
    '/web/faqactions?action=addsection',
    '/web/location',
    '/web/clearcache',
    '/web/user-ban-log',
  ]) {
    test(`${path} form controls stay inside main-content`, async ({ page }) => {
      await page.goto(path, { waitUntil: 'networkidle' });
      const main = page.locator('#main-content');
      const overflow = await main.evaluate((el) => el.scrollWidth - el.clientWidth);
      expect(overflow, `${path}: inner horizontal overflow ${overflow}px`).toBeLessThanOrEqual(1);

      const outside = await main.evaluate((root) => {
        const box = root.getBoundingClientRect();
        // Controls inside an intentionally horizontally scrollable region
        // (e.g. the single-row x-tabs list on narrow screens) are clipped by
        // that region, not by the page — they must not count as overflow.
        const inScroller = (el: Element): boolean => {
          for (let p = el.parentElement; p !== null && p !== root; p = p.parentElement) {
            const ox = getComputedStyle(p).overflowX;
            if ((ox === 'auto' || ox === 'scroll') && p.scrollWidth > p.clientWidth) return true;
          }
          return false;
        };
        return [...root.querySelectorAll('input:not([type=hidden]), select, textarea, button, a')]
          .filter((el) => {
            const r = el.getBoundingClientRect();
            return r.width > 0 && r.height > 0 && (r.left < box.left - 1 || r.right > box.right + 1) && !inScroller(el);
          })
          .map((el) => `${el.tagName.toLowerCase()}[${el.getAttribute('name') ?? el.getAttribute('href') ?? ''}]`);
      });
      expect(outside, `controls outside main-content: ${outside.join(', ')}`).toEqual([]);
    });
  }
});

test.describe('forum cards', () => {
  test.use({ storageState: AUTH_STATE });

  for (const [path, last] of [
    ['/forums', '.nx-cards__last'],
    ['/forums?action=viewforum&forumid=1', '.nx-cards__meta--line'],
  ] as const) {
    test(`${path} shows the last post inside a card on phones and a table on desktop`, async ({ page }) => {
      for (const width of [320, 390, 767]) {
        await page.setViewportSize({ width, height: 844 });
        await page.goto(path, { waitUntil: 'networkidle' });
        const table = page.locator('.nx-cards');
        const card = page.locator('.nx-cards__card').first();
        await card.locator('.nx-cards__main a').first().evaluate((el) => {
          el.textContent = 'averyveryverylongunbrokentopicname'.repeat(4);
        });
        const overflow = await table.evaluate(
          (el) => el.parentElement!.scrollWidth - el.parentElement!.clientWidth,
        );
        expect(overflow, `${width}px`).toBeLessThanOrEqual(1);
        const lastOverflow = await card.locator(last).evaluate((el) => {
          el.querySelector('time')!.textContent = '2026-12-27 17:03:50 averylongtimestamp';
          el.lastElementChild!.textContent = 'averyveryverylongusername';
          return el.scrollWidth - el.clientWidth;
        });
        expect(lastOverflow, `${width}px: last post`).toBeLessThanOrEqual(1);
        const cardBox = (await card.boundingBox())!;
        const lastBox = (await card.locator(last).boundingBox())!;
        expect(lastBox.x + lastBox.width, `${width}px`).toBeLessThanOrEqual(cardBox.x + cardBox.width);
        const axe = await new AxeBuilder({ page }).include('.nx-cards').analyze();
        expect(axe.violations, `${width}px`).toEqual([]);
      }

      await page.setViewportSize({ width: 1280, height: 844 });
      await expect(page.locator('.nx-cards')).toHaveCSS('display', 'table');
      await expect(page.locator('.nx-cards__only').first()).toBeHidden();
    });
  }
});

test.describe('torrent details on phones', () => {
  test.use({ viewport: { width: 390, height: 844 }, storageState: AUTH_STATE });

  test('info hash fits the card and copies in full', async ({ page, context }) => {
    await context.grantPermissions(['clipboard-read', 'clipboard-write']);
    await page.goto(`/web/details/${BROWSER_TID}`, { waitUntil: 'networkidle' });
    const hash = page.locator('.nxm-hash');
    const fits = await hash.evaluate((el) => {
      const box = el.closest('.overflow-x-auto')!.getBoundingClientRect();
      return el.querySelector('code')!.getBoundingClientRect().right <= box.right;
    });
    expect(fits).toBe(true);
    await page.getByRole('button', { name: 'Copy info hash' }).click();
    await expect(hash.locator('button')).toHaveText('Copied');
    const copied = await page.evaluate(() => navigator.clipboard.readText());
    expect(copied).toMatch(/^[0-9a-f]{40}$/);
    expect(copied).toBe(await hash.locator('code').textContent());

    const download = page.locator('.nx-det-actions .nx-btn--primary');
    await expect(download).toHaveText('Download torrent');
    expect((await download.boundingBox())!.height).toBeGreaterThanOrEqual(44);
    const axe = await new AxeBuilder({ page }).include('.nx-det-actions').include('.nxm-hash').analyze();
    expect(axe.violations).toEqual([]);
  });
});

test.describe('topic list sorting on phones', () => {
  test.use({ viewport: { width: 390, height: 844 }, storageState: AUTH_STATE });

  test('Order By opens and sorts with the keyboard', async ({ page }) => {
    await page.goto('/forums?action=viewforum&forumid=1', { waitUntil: 'networkidle' });
    const order = page.getByRole('button', { name: 'Order By' });
    await order.focus();
    await page.keyboard.press('Enter');
    await expect(order).toHaveAttribute('aria-expanded', 'true');
    await page.keyboard.press('Tab');
    await page.keyboard.press('Enter');
    await page.waitForURL(/sort=firstpostdesc/);
  });
});

test.describe('320px search filters', () => {
  test.use({
    viewport: { width: 320, height: 800 },
    storageState: AUTH_STATE,
  });

  test('expanded search filters stay inside the panel', async ({ page }) => {
    await page.goto('/web/torrents', { waitUntil: 'networkidle' });
    const details = page.locator('#ksearchboxmain');
    if (!(await details.evaluate((element) => (element as HTMLDetailsElement).open))) {
      await details.locator('summary').click();
    }
    await expect.poll(() => details.evaluate((element) => (element as HTMLDetailsElement).open)).toBe(true);
    const outside = await details.locator('.nxm-filters__content').evaluate((root) => {
      const box = root.getBoundingClientRect();
      return [...root.querySelectorAll('input, select, button, textarea, label')]
        .filter((el) => {
          const r = el.getBoundingClientRect();
          return r.width > 0 && (r.left < box.left - 1 || r.right > box.right + 1);
        })
        .map((el) => `${el.tagName.toLowerCase()}[name=${el.getAttribute('name') ?? ''}]`);
    });
    expect(outside, `controls clipped by the search panel: ${outside.join(', ')}`).toEqual([]);
  });
});

test.describe('desktop header', () => {
  test.use({ storageState: AUTH_STATE });

  test('menu and search share one row', async ({ page }) => {
    await page.goto('/torrents.php', { waitUntil: 'networkidle' });
    for (const width of [1201, 1280, 1440, 1920]) {
      await page.setViewportSize({ width, height: 800 });
      const nav = (await page.locator('.nxm-nav').boundingBox())!;
      const search = (await page.locator('.nxm-search').boundingBox())!;
      const actions = (await page.locator('.nxm-header__actions').boundingBox())!;
      expect(search.y, `${width}px: search row`).toBeLessThan(nav.y + nav.height);
      expect(search.x, `${width}px: search after menu`).toBeGreaterThanOrEqual(nav.x + nav.width);
      expect(search.x + search.width, `${width}px: search before actions`).toBeLessThanOrEqual(actions.x);
    }
  });

  test('a wide logo does not push search over the account buttons', async ({ page }) => {
    await page.goto('/torrents.php', { waitUntil: 'networkidle' });
    await page.locator('a.nxm-logo').evaluate((logo: HTMLElement) => {
      logo.style.width = '300px';
    });
    await page.locator('.nxm-search input[type="text"]').focus();
    for (const width of [1201, 1440, 1920]) {
      await page.setViewportSize({ width, height: 800 });
      await page.waitForTimeout(300);
      const go = (await page.locator('.nxm-search__go').boundingBox())!;
      const search = (await page.locator('.nxm-search').boundingBox())!;
      const actions = (await page.locator('.nxm-header__actions').boundingBox())!;
      expect(go.x + go.width, `${width}px: button inside search`).toBeLessThanOrEqual(search.x + search.width + 1);
      expect(search.x + search.width, `${width}px: search before actions`).toBeLessThanOrEqual(actions.x + 1);
    }
  });
});
