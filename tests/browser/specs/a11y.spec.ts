import { AxeBuilder } from '@axe-core/playwright';
import { expect, test } from '@playwright/test';
import { existsSync, readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { AUTH_STATE, BROWSER_TID } from '../fixtures/auth';

/**
 * axe-core accessibility ratchet — replaces the a11y.yml CLI scan.
 *
 * `a11y-baseline.json` records the sorted axe rule-ids each page
 * violates today, split into public and authenticated pages. A rule-id
 * NOT in the baseline fails (new violation type); a baseline entry
 * that disappears is tolerated — delete it in the fixing PR (baseline
 * only shrinks, same as the PHPUnit ratchets).
 *
 * Regenerate after intentional a11y fixes:
 *   A11Y_UPDATE_BASELINE=1 npx playwright test a11y
 *
 * /nexusphp is intentionally absent — that is Filament's own UI
 * surface, outside the legacy/modernisation scope.
 */

interface Baseline {
  public: Record<string, string[]>;
  authenticated: Record<string, string[]>;
}

const BASELINE_PATH = join(__dirname, '..', 'a11y-baseline.json');
const UPDATE = process.env.A11Y_UPDATE_BASELINE === '1';
const BASELINE: Baseline = existsSync(BASELINE_PATH)
  ? (JSON.parse(readFileSync(BASELINE_PATH, 'utf-8')) as Baseline)
  : { public: {}, authenticated: {} };

const PAGES: Record<keyof Baseline, string[]> = {
  public: ['/index.php', '/torrents.php', '/forums.php', '/login'],
  authenticated: [
    '/index.php',
    '/torrents.php',
    `/details.php?id=${BROWSER_TID}`,
    '/forums.php',
    '/usercp.php',
    '/topten.php',
    '/messages.php',
    // Modernized public pages (x-page / x-tabs / x-notice shells).
    '/web/friends',
    '/web/attendance',
    '/web/mybonus',
    '/web/myhr',
    '/web/offers',
    '/web/bonus-log?uid=1',
    '/web/log',
    '/web/reports',
    '/web/polloverview',
    '/web/shoutbox_history',
    '/web/latestcomments',
    '/web/invite?id=1',
    '/web/users',
    '/web/uploaders',
    `/web/viewsnatches?id=${BROWSER_TID}`,
    '/web/complains',
    '/web/tags',
    '/web/staff',
    '/web/rules',
    '/web/faq',
    '/web/donate',
    '/web/downloadnotice',
    '/web/settings',
    '/forums?action=viewforum&forumid=1',
    '/forums?action=viewtopic&topicid=1',
    '/forums?action=viewunread',
    '/forums?action=search',
  ],
};

const TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'];

test.describe('a11y violations do not grow', () => {
  for (const [group, pages] of Object.entries(PAGES) as [keyof Baseline, string[]][]) {
    test.describe(group, () => {
      if (group === 'authenticated') {
        test.use({ storageState: AUTH_STATE });
      }

      for (const path of pages) {
        test(`${group} ${path} has no new axe violations`, async ({ page }) => {
          await page.goto(path, { waitUntil: 'networkidle' });
          const results = await new AxeBuilder({ page }).withTags(TAGS).analyze();
          const ruleIds = [...new Set(results.violations.map((v) => v.id))].sort();

          if (UPDATE) {
            BASELINE[group][path] = ruleIds;
            return;
          }

          // W7 blocking gate: critical/serious violations fail unconditionally,
          // even when the rule-id sits in the baseline. Only minor/moderate
          // findings may be ratcheted — anything worse must be fixed in the PR
          // that introduces it.
          const severe = [
            ...new Set(
              results.violations
                .filter((v) => v.impact === 'critical' || v.impact === 'serious')
                .map((v) => v.id),
            ),
          ].sort();
          expect(
            severe,
            `${path}: critical/serious axe violations ${severe.join(', ')} — these are blocking, fix them`,
          ).toEqual([]);

          const baselineIds = BASELINE[group][path];
          test.skip(!baselineIds, `${path} missing from a11y-baseline.json — regenerate it`);
          const unexpected = ruleIds.filter((id) => !baselineIds.includes(id));
          expect(
            unexpected,
            `${path}: new axe violations ${unexpected.join(', ')} — fix them or update a11y-baseline.json`,
          ).toEqual([]);
        });
      }
    });
  }

  test.afterAll(() => {
    if (UPDATE) {
      writeFileSync(BASELINE_PATH, `${JSON.stringify(BASELINE, null, 2)}\n`);
    }
  });
});

test.describe('expanded search panel', () => {
  test.use({ storageState: AUTH_STATE });

  test('native search filters open by keyboard and pass axe', async ({
    page,
  }) => {
    await page.goto('/torrents.php', { waitUntil: 'networkidle' });

    const details = page.locator('#ksearchboxmain');
    const summary = details.locator('summary');
    await expect.poll(() => details.evaluate((element) => (element as HTMLDetailsElement).open)).toBe(false);

    await summary.focus();
    await page.keyboard.press('Enter');
    await expect.poll(() => details.evaluate((element) => (element as HTMLDetailsElement).open)).toBe(true);

    await page.keyboard.press('Tab');
    const focused = await page.evaluate(() => {
      const el = document.activeElement;
      return el ? el.closest('#ksearchboxmain') !== null : false;
    });
    expect(focused, 'Tab from summary should land inside the panel').toBe(true);

    const results = await new AxeBuilder({ page })
      .include('#ksearchboxmain')
      .withTags(TAGS)
      .analyze();
    const ruleIds = [...new Set(results.violations.map((v) => v.id))].sort();
    expect(
      ruleIds,
      `expanded search panel violations: ${ruleIds.join(', ')}`,
    ).toEqual([]);
  });

  test('notification panel toggles with aria state and passes axe', async ({
    page,
  }) => {
    await page.goto('/index.php', { waitUntil: 'networkidle' });

    const bell = page.locator('#nx-notif-bell');
    const panel = page.locator('#nx-notif-panel');
    await expect(bell).toHaveAttribute('aria-expanded', 'false');

    await bell.click();
    await expect(bell).toHaveAttribute('aria-expanded', 'true');
    await expect(panel).toBeVisible();

    const results = await new AxeBuilder({ page })
      .include('#nx-notif-panel')
      .withTags(TAGS)
      .analyze();
    const ruleIds = [...new Set(results.violations.map((v) => v.id))].sort();
    expect(
      ruleIds,
      `notification panel violations: ${ruleIds.join(', ')}`,
    ).toEqual([]);

    // Escape closes it again.
    await page.keyboard.press('Escape');
    await expect(bell).toHaveAttribute('aria-expanded', 'false');
  });
});

test.describe('attendance calendar', () => {
  test.use({ storageState: AUTH_STATE });

  test('month navigation keeps zero critical/serious axe violations', async ({
    page,
  }) => {
    await page.goto('/web/attendance', { waitUntil: 'networkidle' });

    // FullCalendar re-renders the day grid on navigation; the post-render
    // role stripping in AttendanceController must re-run via its datesSet
    // hook or aria-required-children comes back.
    const prev = page.locator('.fc-prev-button');
    test.skip(!(await prev.isEnabled()), 'validRange leaves no previous month');
    await prev.click();
    await page.waitForTimeout(500);

    const results = await new AxeBuilder({ page }).withTags(TAGS).analyze();
    const severe = [
      ...new Set(
        results.violations
          .filter((v) => v.impact === 'critical' || v.impact === 'serious')
          .map((v) => v.id),
      ),
    ].sort();
    expect(
      severe,
      `attendance after month navigation violations: ${severe.join(', ')}`,
    ).toEqual([]);
  });
});

test.describe('compose form', () => {
  test.use({ storageState: AUTH_STATE });

  test('PM compose: labels, named toolbar selects, keyboard preview+submit', async ({
    page,
  }) => {
    await page.goto('/sendmessage?receiver=1', { waitUntil: 'networkidle' });

    // Explicit label association for subject + body (a11y fix targets).
    await expect(page.locator('label[for="subject"]')).toBeVisible();
    await expect(page.locator('input#subject')).toBeVisible();
    await expect(page.locator('label[for="body"]')).toBeVisible();
    await expect(page.locator('textarea#body')).toBeVisible();

    // Toolbar selects expose accessible names.
    for (const name of ['color', 'font', 'size']) {
      await expect(
        page.locator(`select[name="${name}"]`),
      ).toHaveAttribute('aria-label', /.+/);
    }

    // Keyboard path: subject -> (toolbar controls) -> body -> preview -> edit
    // -> submit button.
    await page.locator('input#subject').focus();
    await page.keyboard.type('a11y spec subject');
    const tabStopCount = await page
      .locator(
        '#compose a[href], #compose button:not([disabled]), #compose input:not([type="hidden"]):not([disabled]), #compose select:not([disabled]), #compose textarea:not([disabled]), #compose iframe, #compose summary, #compose [tabindex]:not([tabindex="-1"])',
      )
      .count();
    let bodyFocused = false;
    for (let i = 0; i < tabStopCount && !bodyFocused; i++) {
      await page.keyboard.press('Tab');
      bodyFocused = await page.evaluate(
        () => document.activeElement?.id === 'body',
      );
    }
    expect(bodyFocused, 'Tab from subject should reach body').toBe(true);
    await page.keyboard.type('a11y spec body');

    await page.getByRole('button', { name: 'Preview' }).focus();
    await page.keyboard.press('Enter');
    await expect(
      page.locator('.nx-box:not(.text-center):has-text("a11y spec body")'),
    ).toBeVisible();

    await page.getByRole('button', { name: 'Edit' }).focus();
    await page.keyboard.press('Enter');
    await expect(page.locator('textarea#body')).toBeVisible();

    // The submit control is reachable and enabled from the keyboard.
    const submit = page.locator('#qr');
    await expect(submit).toBeEnabled();
    await submit.focus();
    await expect(submit).toBeFocused();
  });
});

test.describe('Filament dashboard', () => {
  test.use({ storageState: AUTH_STATE });

  test('Latest Torrents widget has no color contrast violations', async ({
    page,
  }) => {
    await page.goto('/nexusphp', { waitUntil: 'networkidle' });

    const widget = page
      .locator('.fi-wi-table')
      .filter({ hasText: 'Torrent latest' });
    await expect(widget).toBeVisible();
    await expect(
      widget.locator('a[href^="/web/details/"]'),
    ).not.toHaveCount(0);
    await widget.evaluate((element) =>
      element.setAttribute('data-testid', 'latest-torrents-contrast'),
    );

    const results = await new AxeBuilder({ page })
      .include('[data-testid="latest-torrents-contrast"]')
      .withRules(['color-contrast'])
      .analyze();
    expect(results.violations).toEqual([]);
  });
});

test.describe('tracker settings form', () => {
  test.use({ storageState: AUTH_STATE });

  test('tracker controls have accessible names', async ({ page }) => {
    await page.goto('/usercp.php?action=tracker', { waitUntil: 'networkidle' });

    const results = await new AxeBuilder({ page })
      .include('form')
      .withRules(['label', 'select-name'])
      .analyze();
    const violationCounts = results.violations.map(
      ({ id, nodes }) => `${id}: ${nodes.length}`,
    );
    expect(violationCounts).toEqual([]);
  });
});

test.describe('staff form accessible names', () => {
  test.use({ storageState: AUTH_STATE });

  const LABEL_RULES = [
    'label',
    'select-name',
    'form-field-multiple-labels',
    'aria-input-field-name',
  ];

  const FORM_PAGES = [
    `/edit?id=${BROWSER_TID}`,
    '/forums?action=viewforum&forumid=1',
    '/web/getrss',
    '/web/modrules?act=newsect',
    '/web/makepoll',
    '/web/faqactions?action=addsection',
    '/web/adduser',
    '/userdetails?id=10001',
    '/web/clearcache',
    '/web/settings?action=basicsettings',
    '/web/settings?action=mainsettings',
    '/web/settings?action=smtpsettings',
    '/web/settings?action=securitysettings',
    '/web/settings?action=authoritysettings',
    '/web/settings?action=tweaksettings',
    '/web/settings?action=bonussettings',
    '/web/settings?action=accountsettings',
    '/web/settings?action=torrentsettings',
    '/web/settings?action=attachmentsettings',
  ] as const;

  for (const path of FORM_PAGES) {
    test(`${path} controls have accessible names`, async ({ page }) => {
      await page.goto(path, { waitUntil: 'networkidle' });

      const results = await new AxeBuilder({ page })
        .withRules(LABEL_RULES)
        .analyze();
      const violationCounts = results.violations.map(
        ({ id, nodes }) => `${id}: ${nodes.length}`,
      );
      expect(violationCounts).toEqual([]);
    });
  }

  test('upload taxonomy controls stay labelled after category pick', async ({
    page,
  }) => {
    await page.goto('/web/upload', { waitUntil: 'networkidle' });

    const category = page.locator('select[name="type"]');
    await expect(category).toBeVisible();
    // Selecting a category reveals the taxonomy selects (medium/codec/…)
    // and tag checkboxes — the filled state that used to hide unnamed
    // controls. scan after the pick, not just the empty form.
    await category.selectOption({ index: 2 });
    await page.waitForTimeout(500);

    const results = await new AxeBuilder({ page })
      .withRules(LABEL_RULES)
      .analyze();
    const violationCounts = results.violations.map(
      ({ id, nodes }) => `${id}: ${nodes.length}`,
    );
    expect(violationCounts).toEqual([]);
  });
});
