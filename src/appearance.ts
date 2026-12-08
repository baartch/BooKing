import { getStoredVenueRatingColor, venueRatingDefaults, venueRatingStorageKey, type VenueRating } from './venue-rating-colors.js';

export type ThemeChoice = 'system' | 'light' | 'dark';

export type ThemeSelection = ThemeChoice | null;

const storageKey = 'appearance_theme';

export const getStoredTheme = (): ThemeSelection => {
  if (typeof window === 'undefined') {
    return null;
  }

  const stored = window.localStorage.getItem(storageKey);
  if (stored === 'light' || stored === 'dark' || stored === 'system') {
    return stored;
  }

  return null;
};

const applyTheme = (choice: ThemeSelection): void => {
  if (typeof document === 'undefined') {
    return;
  }

  const root = document.documentElement;

  if (choice === 'light' || choice === 'dark') {
    root.setAttribute('data-theme', choice);
  } else {
    root.removeAttribute('data-theme');
  }
};

const setStoredTheme = (choice: ThemeChoice): void => {
  window.localStorage.setItem(storageKey, choice);
};

const updateSelect = (selectEl: HTMLSelectElement, choice: ThemeSelection): void => {
  if (!choice) {
    return;
  }

  selectEl.value = choice;
};

const syncStoredTheme = (): void => {
  const stored = getStoredTheme();

  if (stored) {
    applyTheme(stored);
  } else {
    applyTheme('system');
  }
};

const ratings: VenueRating[] = ['a', 'b', 'c'];

const syncVenueRatingColors = (): void => {
  for (const rating of ratings) {
    const color = getStoredVenueRatingColor(rating);
    const style = document.documentElement.style;
    if (color) {
      style.setProperty(`--venue-rating-${rating}`, color);
      const channels = [1, 3, 5].map(offset => {
        const value = parseInt(color.slice(offset, offset + 2), 16) / 255;
        return value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4;
      });
      const luminance = channels[0] * 0.2126 + channels[1] * 0.7152 + channels[2] * 0.0722;
      style.setProperty(`--venue-rating-${rating}-text`, luminance > 0.179 ? '#000' : '#fff');
    } else {
      style.removeProperty(`--venue-rating-${rating}`);
      style.removeProperty(`--venue-rating-${rating}-text`);
    }
    const input = document.querySelector<HTMLInputElement>(`[data-appearance-rating-color="${rating}"]`);
    if (input) input.value = color ?? venueRatingDefaults[rating];
  }
};

const initAppearance = (): void => {
  const selectEl = document.querySelector<HTMLSelectElement>('[data-appearance-theme]');

  syncStoredTheme();
  syncVenueRatingColors();
  for (const rating of ratings) {
    const input = document.querySelector<HTMLInputElement>(`[data-appearance-rating-color="${rating}"]`);
    input?.addEventListener('input', () => {
      if (!/^#[0-9a-f]{6}$/i.test(input.value)) return;
      window.localStorage.setItem(venueRatingStorageKey(rating), input.value);
      syncVenueRatingColors();
      window.dispatchEvent(new Event('venue-rating-colors-changed'));
    });
  }

  if (!selectEl) {
    return;
  }

  updateSelect(selectEl, getStoredTheme() ?? 'system');

  selectEl.addEventListener('change', () => {
    const value = selectEl.value as ThemeChoice;

    if (value !== 'system' && value !== 'light' && value !== 'dark') {
      return;
    }

    setStoredTheme(value);
    applyTheme(value);
  });
};

syncStoredTheme();

if (typeof document !== 'undefined') {
  syncVenueRatingColors();
  window.addEventListener('storage', (event) => {
    if (event.key === null || ratings.some(rating => event.key === venueRatingStorageKey(rating))) {
      syncVenueRatingColors();
    }
  });
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initAppearance, { once: true });
  } else {
    initAppearance();
  }
}
