import { readFileSync } from 'node:fs';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { THEME_STORAGE_KEY } from '@knowii/common';
import { applyTheme, followSystemTheme } from './theme';

const device = { isLight: false, changed: new Set<() => void>() };
const turnDevice = (isLight: boolean) => {
  device.isLight = isLight;
  device.changed.forEach((listener) => listener());
};
const theme = () => document.documentElement.getAttribute('data-theme');
const barOfBrowser = () => document.head.querySelector('meta[name="theme-color"]')?.getAttribute('content');

let stop: () => void = () => undefined;

describe('The theme of every page (#1580)', () => {
  beforeEach(() => {
    window.localStorage.clear();
    device.isLight = false;
    vi.stubGlobal('matchMedia', () => ({
      matches: device.isLight,
      addEventListener: (_type: string, listener: () => void) => device.changed.add(listener),
      removeEventListener: (_type: string, listener: () => void) => device.changed.delete(listener),
    }));
    document.head.insertAdjacentHTML('beforeend', '<meta name="theme-color" content="#303843" />');
  });
  afterEach(() => {
    stop();
    document.head.querySelector('meta[name="theme-color"]')?.remove();
    document.documentElement.removeAttribute('data-theme');
    window.localStorage.clear();
    vi.unstubAllGlobals();
  });

  it('gives the bar of the browser its color at the start, with no control of the theme on the page', () => {
    // The script of app.blade.php chose the theme
    document.documentElement.setAttribute('data-theme', 'light');
    stop = followSystemTheme();

    expect(barOfBrowser()).toBe('#f5f7fa');
  });

  it('follows the device while the person has not chosen one', () => {
    stop = followSystemTheme();
    turnDevice(true);

    expect(theme()).toBe('light');
    expect(barOfBrowser()).toBe('#f5f7fa');
    // The device changes again
    turnDevice(false);
    expect(theme()).toBe('dark');
  });

  it('keeps the theme that the person chose', () => {
    stop = followSystemTheme();
    applyTheme('dark');
    turnDevice(true);

    expect(theme()).toBe('dark');
  });

  it('follows the choice of another tab', () => {
    stop = followSystemTheme();
    window.localStorage.setItem(THEME_STORAGE_KEY, 'light');
    window.dispatchEvent(new StorageEvent('storage', { key: 'another-key' }));
    expect(theme()).toBeNull();
    window.dispatchEvent(new StorageEvent('storage', { key: THEME_STORAGE_KEY }));

    expect(theme()).toBe('light');
    expect(barOfBrowser()).toBe('#f5f7fa');
  });

  it('starts with the application', () => {
    expect(readFileSync(`${import.meta.dirname}/../../main.tsx`, 'utf8')).toMatch(/^followSystemTheme\(\);$/m);
  });
});
