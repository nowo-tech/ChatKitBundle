import { defineConfig, devices } from '@playwright/test';
import { readFileSync, existsSync } from 'node:fs';
import { resolve } from 'node:path';

/** Resolve demo PORT from sibling .env / .env.example (demo/symfony8). */
function resolvePort(fallback = 8147): number {
  for (const file of ['.env', '.env.example']) {
    const path = resolve(__dirname, '..', file);
    if (!existsSync(path)) {
      continue;
    }
    const m = readFileSync(path, 'utf8').match(/^PORT=(\d+)/m);
    if (m) {
      return Number(m[1]);
    }
  }
  return fallback;
}

const port = Number(process.env.DEMO_PORT || resolvePort());
const baseURL = process.env.DEMO_BASE_URL || `http://127.0.0.1:${port}`;

export default defineConfig({
  testDir: './tests',
  fullyParallel: false,
  forbidOnly: !!process.env.CI,
  retries: process.env.CI ? 1 : 0,
  workers: 1,
  reporter: [['list']],
  use: {
    baseURL,
    trace: 'on-first-retry',
    viewport: { width: 1280, height: 720 },
  },
  projects: [
    {
      name: 'chromium',
      use: { ...devices['Desktop Chrome'] },
      testMatch: /.*\.spec\.ts/,
      testIgnore: /(screenshots|legal-hold|phone|context-menu-touch|message-menu-phone|message-menu-136-phone)\.spec\.ts/,
    },
    // 1.23: the phone layout at 390 × 844 in Chromium and WebKit (host mobile UX audit, MUX-02 / 08 / 25 / 91).
    {
      name: 'phone-chromium',
      use: { ...devices['Pixel 7'], viewport: { width: 390, height: 844 } },
      testMatch: /(phone|message-menu-phone|message-menu-136-phone)\.spec\.ts/,
    },
    {
      name: 'phone-webkit',
      use: { ...devices['iPhone 14'], viewport: { width: 390, height: 844 } },
      testMatch: /(phone|message-menu-phone|message-menu-136-phone)\.spec\.ts/,
    },
    // 1.33: long press on a message (UiKit 2.54 context menu), Chromium with touch emulation (pointer: coarse).
    {
      name: 'context-menu-touch',
      use: { ...devices['Pixel 7'] },
      testMatch: /context-menu-touch\.spec\.ts/,
    },
    // 2.51 (spec 028): with the demo's legal hold on (`make test-e2e-hold`), on both screen sizes.
    {
      name: 'legal-hold-desktop',
      use: { ...devices['Desktop Chrome'], viewport: { width: 1280, height: 720 } },
      testMatch: /legal-hold\.spec\.ts/,
    },
    {
      name: 'legal-hold-phone',
      use: { ...devices['Pixel 7'], viewport: { width: 390, height: 844 } },
      testMatch: /legal-hold\.spec\.ts/,
    },
    {
      name: 'screenshots',
      use: { ...devices['Desktop Chrome'] },
      testMatch: /screenshots\.spec\.ts/,
    },
  ],
});
