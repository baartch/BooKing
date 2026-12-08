import { expect, test } from 'bun:test';
import { GlobalRegistrator } from '@happy-dom/global-registrator';

if (!GlobalRegistrator.isRegistered) GlobalRegistrator.register();

test('appearance saves and restores each venue rating color for badges', async () => {
  const rendered = Bun.spawnSync(['php', '-r', "$activeTab = 'appearance'; require 'app/views/profile/appearance.php';"]);
  expect(rendered.exitCode).toBe(0);
  document.body.innerHTML = rendered.stdout.toString();
  window.localStorage.clear();
  window.localStorage.setItem('appearance_venue_rating_b', '#123456');
  await import('../src/appearance.ts');
  document.dispatchEvent(new Event('DOMContentLoaded'));

  const pickers = Array.from(document.querySelectorAll<HTMLInputElement>('[data-appearance-rating-color]'));
  expect(pickers).toHaveLength(3);
  const good = document.querySelector<HTMLInputElement>('[data-appearance-rating-color="a"]')!;
  const partial = document.querySelector<HTMLInputElement>('[data-appearance-rating-color="b"]')!;
  const bad = document.querySelector<HTMLInputElement>('[data-appearance-rating-color="c"]')!;
  expect(good.value).toBe('#21b358');
  expect(partial.value).toBe('#123456');
  expect(bad.value).toBe('#f29d38');
  expect(document.documentElement.style.getPropertyValue('--venue-rating-b')).toBe('#123456');

  good.value = '#abcdef';
  good.dispatchEvent(new Event('input'));
  expect(window.localStorage.getItem('appearance_venue_rating_a')).toBe('#abcdef');
  expect(document.documentElement.style.getPropertyValue('--venue-rating-a')).toBe('#abcdef');
  expect(document.documentElement.style.getPropertyValue('--venue-rating-b')).toBe('#123456');
  expect(document.documentElement.style.getPropertyValue('--venue-rating-a-text')).toBe('#000');
  good.value = '#ff0000';
  good.dispatchEvent(new Event('input'));
  expect(document.documentElement.style.getPropertyValue('--venue-rating-a-text')).toBe('#000');
  window.localStorage.setItem('appearance_venue_rating_c', '#000000');
  window.dispatchEvent(new StorageEvent('storage', { key: 'appearance_venue_rating_c' }));
  expect(bad.value).toBe('#000000');
  expect(document.documentElement.style.getPropertyValue('--venue-rating-c-text')).toBe('#fff');
  window.localStorage.setItem('appearance_venue_rating_b', 'invalid');
  window.dispatchEvent(new StorageEvent('storage', { key: 'appearance_venue_rating_b' }));
  expect(partial.value).toBe('#f4d03f');
  expect(document.documentElement.style.getPropertyValue('--venue-rating-b')).toBe('');
});
