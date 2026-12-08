import { expect, test } from 'bun:test';
import { GlobalRegistrator } from '@happy-dom/global-registrator';

if (!GlobalRegistrator.isRegistered) GlobalRegistrator.register();

test('map markers use saved rating colors and update when preferences change', async () => {
  window.localStorage.clear();
  window.localStorage.setItem('appearance_venue_rating_a', '#123456');
  window.localStorage.setItem('appearance_venue_rating_b', 'invalid');
  window.localStorage.setItem('appearance_venue_rating_c', '#fedcba');
  document.body.innerHTML = '<div id="mapid"></div><input id="waypoint-search"><div class="dropdown"><div id="search-results"><div class="dropdown-content"></div></div></div>';
  const icons: string[] = [];
  const map = {
    _loaded: true, setView() {}, invalidateSize() {},
    getCenter: () => ({ lat: 50, lng: 11 }), getZoom: () => 10,
    getBounds: () => ({ getSouth: () => 49, getNorth: () => 51, getWest: () => 10, getEast: () => 12 }),
    whenReady: (fn: () => void) => fn(), on() {}, off() {}
  };
  const leaflet = {
    map: () => map, layerGroup: () => ({ addTo() { return this; }, clearLayers() {} }),
    tileLayer: () => ({ addTo() {} }), divIcon: (options: { html: string }) => options,
    marker: (_coordinates: unknown, options: { icon: { html: string } }) => {
      icons.push(options.icon.html);
      return { addTo() { return this; }, bindTooltip() {}, on() {}, setIcon(icon: { html: string }) { icons.push(icon.html); } };
    }
  };
  (window as any).L = leaflet;
  (globalThis as any).L = leaflet;
  const originalFetch = globalThis.fetch;
  globalThis.fetch = (async () => new Response('<gpx><wpt venue_id="1" lat="50" lon="11" rating="A"><name>Hall</name></wpt><wpt venue_id="2" lat="50" lon="11" rating="B"><name>Room</name></wpt><wpt venue_id="3" lat="50" lon="11" rating="C"><name>Club</name></wpt><wpt venue_id="4" lat="50" lon="11"><name>Unrated</name></wpt></gpx>')) as typeof fetch;
  try {
    await import('../src/map.ts');
    await Bun.sleep(10);
    expect(icons[0]).toContain('rgb(18, 52, 86)');
    expect(icons[1]).toContain('rgb(205, 170, 0)');
    expect(icons[2]).toContain('rgb(254, 220, 186)');
    expect(icons[3]).toContain('rgb(0, 60, 30)');
    window.localStorage.setItem('appearance_venue_rating_a', '#abcdef');
    window.dispatchEvent(new Event('venue-rating-colors-changed'));
    expect(icons[4]).toContain('rgb(171, 205, 239)');
    window.localStorage.setItem('appearance_venue_rating_c', '#445566');
    window.dispatchEvent(new StorageEvent('storage', { key: 'appearance_venue_rating_c' }));
    expect(icons[10]).toContain('rgb(68, 85, 102)');
  } finally {
    globalThis.fetch = originalFetch;
    delete (globalThis as any).L;
  }
});
