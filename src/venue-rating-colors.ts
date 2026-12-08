export type VenueRating = 'a' | 'b' | 'c';

export const venueRatingDefaults: Record<VenueRating, string> = {
  a: '#21b358',
  b: '#f4d03f',
  c: '#f29d38'
};

export const venueRatingStorageKey = (rating: VenueRating): string => `appearance_venue_rating_${rating}`;

export const getStoredVenueRatingColor = (rating: VenueRating): string | null => {
  if (typeof window === 'undefined') return null;
  const value = window.localStorage.getItem(venueRatingStorageKey(rating));
  return value && /^#[0-9a-f]{6}$/i.test(value) ? value.toLowerCase() : null;
};
