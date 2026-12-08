import { getStoredVenueRatingColor, venueRatingStorageKey, type VenueRating } from './venue-rating-colors.js';

// Type definitions for Leaflet (basic types needed for this project)
declare const L: any;

type LeafletLoader = () => Promise<void>;

const LEAFLET_SCRIPT_SRC = 'https://unpkg.com/leaflet@1.7.1/dist/leaflet.js';
const LEAFLET_SCRIPT_INTEGRITY = 'sha512-XQoYMqMTK8LvdxXYG3nZ448hOEQiglfqkJs1NOQV44cWnUrBc8PkAOcXy20w0vlaXaVUearIOBhiXZ5V3ynxwA==';

const loadLeaflet: LeafletLoader = (): Promise<void> => {
  if ((window as typeof window & { L?: unknown }).L) {
    return Promise.resolve();
  }

  return new Promise((resolve, reject) => {
    const existingScript = document.querySelector<HTMLScriptElement>(`script[src="${LEAFLET_SCRIPT_SRC}"]`);
    if (existingScript) {
      existingScript.addEventListener('load', () => resolve());
      existingScript.addEventListener('error', () => reject(new Error('Failed to load Leaflet')));
      return;
    }

    const script = document.createElement('script');
    script.src = LEAFLET_SCRIPT_SRC;
    script.integrity = LEAFLET_SCRIPT_INTEGRITY;
    script.crossOrigin = '';
    script.addEventListener('load', () => resolve());
    script.addEventListener('error', () => reject(new Error('Failed to load Leaflet')));
    document.head.appendChild(script);
  });
};

interface Waypoint {
  id: number;
  name: string;
  url: string;
  detailUrl: string;
  description: string;
  rating: string;
  lat: number;
  lon: number;
  marker: any;
  popup: any;
}

interface SearchResult {
  id: number;
  name: string;
  lat: number;
  lng: number;
  website: string;
}

type VenueDetailResponse = {
  html: string;
};

const MAP_CONTAINER_ID = 'mapid';
const MAPBOX_ACCESS_TOKEN = (() => {
  const container = document.getElementById(MAP_CONTAINER_ID) as HTMLElement | null;
  return container?.dataset.mapboxToken ?? '';
})();

const MAP_TEAM_ID = (() => {
  const container = document.getElementById(MAP_CONTAINER_ID) as HTMLElement | null;
  return container?.dataset.teamId ?? '';
})();
const SEARCH_INPUT_ID = 'waypoint-search';
const SEARCH_RESULTS_ID = 'search-results';
const WAYPOINTS_URL = 'app/controllers/waypoints/index.php';
const VENUE_DETAIL_URL = 'app/controllers/venues/detail.php';
const SEARCH_RESULT_CLASS = 'dropdown-item';
const SELECTED_CLASS = 'is-active';
const DROPDOWN_ACTIVE_CLASS = 'is-active';
const SEARCH_API_URL = 'app/controllers/venues/search.php';
const SEARCH_MIN_LENGTH = 2;
const SEARCH_DEBOUNCE_MS = 500;
const DEFAULT_LAT = 50.394512;
const DEFAULT_LNG = 11.480713;
const DEFAULT_ZOOM = 6;
const FOCUS_ZOOM = 15;
const MARKER_COLOR_DEFAULT = [0, 60, 30];
const MARKER_COLOR_A = [35, 155, 90];
const MARKER_COLOR_B = [205, 170, 0];
const MARKER_COLOR_C = [210, 130, 20];
const MIN_FETCH_ZOOM = 9;
const URL_LAT_PARAM = 'lat';
const URL_LNG_PARAM = 'lng';
const URL_ZOOM_PARAM = 'zoom';
const URL_VENUE_ID_PARAM = 'venue_id';
const ZOOM_HINT_ID = 'map-zoom-hint';
const MAP_VIEW_STORAGE_KEY = 'mapView';

let map: any;
let markerLayer: any;
let hasUrlView = false;
const allWaypoints: Waypoint[] = [];

const markerHtmlStyles = `
  width: 1rem;
  height: 1rem;
  display: block;
  left: -0.5rem;
  top: 0rem;
  position: relative;
  border-radius: 1rem 1rem 0;
  transform: rotate(45deg);
  border: 1px solid #FFFFFF;`;

const markerColorByRating = (rating: string): number[] => {
  const normalized = rating.toLowerCase();
  if (normalized === 'a' || normalized === 'b' || normalized === 'c') {
    const color = getStoredVenueRatingColor(normalized);
    if (color) return [1, 3, 5].map(offset => parseInt(color.slice(offset, offset + 2), 16));
  }
  switch (rating) {
    case "A":
      return MARKER_COLOR_A;
    case "B":
      return MARKER_COLOR_B;
    case "C":
      return MARKER_COLOR_C;
    default:
      return MARKER_COLOR_DEFAULT;
  }
};

const createMarkerIcon = (rating: string): any => {
  const [r, g, b] = markerColorByRating(rating);
  return L.divIcon({
    className: 'my-custom-pin',
    iconAnchor: [0, 24],
    labelAnchor: [-6, 0],
    popupAnchor: [0, -36],
    html: `<span style="background-color: rgb(${r}, ${g}, ${b}); ${markerHtmlStyles}" />`
  });
};

const parseWaypointElement = (wpt: Element): Waypoint | null => {
  const name = wpt.getElementsByTagName('name')[0]?.textContent?.trim() || 'Unknown venue';
  const url = wpt.getElementsByTagName('url')[0]?.textContent?.trim() || '';
  const detailUrl = wpt.getElementsByTagName('link')[0]?.getAttribute('href')?.trim() || '';
  const description = wpt.getElementsByTagName('desc')[0]?.textContent?.trim() || '';
  const rating = wpt.getAttribute('rating')?.trim() || '';
  const id = Number(wpt.getAttribute('venue_id'));
  const lat = Number(wpt.getAttribute('lat'));
  const lon = Number(wpt.getAttribute('lon'));

  if (Number.isNaN(lat) || Number.isNaN(lon)) {
    return null;
  }

  return {
    id: Number.isNaN(id) ? 0 : id,
    name,
    url,
    detailUrl,
    description,
    rating,
    lat,
    lon,
    marker: null,
    popup: null
  };
};

const createWaypointMarker = (waypoint: Waypoint, icon: any): Waypoint => {
  const marker = L.marker([waypoint.lat, waypoint.lon], { icon }).addTo(markerLayer ?? map);
  const tooltipContent = document.createElement('span');
  tooltipContent.textContent = waypoint.name;
  marker.bindTooltip(tooltipContent);
  const descriptionHtml = waypoint.description
    ? `<div class="venue-description">${waypoint.description
        .split('\n')
        .map(line => `<div>${line}</div>`)
        .join('')}</div>`
    : '';
  marker.on("click", (event: { originalEvent?: Event }) => {
    event.originalEvent?.stopPropagation();
    void fetchVenueDetail(waypoint.id);
  });

  return {
    ...waypoint,
    marker,
    popup: null
  };
};

const focusWaypoint = (
  waypoint: Waypoint,
  searchInput?: HTMLInputElement,
  searchMenu?: HTMLDivElement,
  searchDropdown?: HTMLElement | null
): void => {
  map.setView([waypoint.lat, waypoint.lon], FOCUS_ZOOM);

  if (searchInput) {
    searchInput.value = waypoint.name;
  }

  if (searchMenu) {
    searchMenu.classList.add('is-hidden');
  }
  searchDropdown?.classList.remove(DROPDOWN_ACTIVE_CLASS);
};

const focusSearchResult = (
  result: SearchResult,
  searchInput?: HTMLInputElement,
  searchMenu?: HTMLDivElement,
  searchDropdown?: HTMLElement | null
): void => {
  map.setView([result.lat, result.lng], FOCUS_ZOOM);

  if (searchInput) {
    searchInput.value = result.name;
  }

  if (searchMenu) {
    searchMenu.classList.add('is-hidden');
  }
  searchDropdown?.classList.remove(DROPDOWN_ACTIVE_CLASS);
};

const clearWaypoints = (): void => {
  allWaypoints.length = 0;
  if (markerLayer) {
    markerLayer.clearLayers();
  }
};

const getVenueDetailContainer = (): HTMLElement | null =>
  document.querySelector<HTMLElement>("[data-map-venue-detail]");

const updateMapVenueUrlParam = (venueId: number | null): void => {
  const params = new URLSearchParams(window.location.search);

  if (venueId && venueId > 0) {
    params.set(URL_VENUE_ID_PARAM, String(venueId));
  } else {
    params.delete(URL_VENUE_ID_PARAM);
  }

  const newUrl = `${window.location.pathname}?${params.toString()}`;
  window.history.replaceState({}, '', newUrl);
};

const hideVenueDetail = (): void => {
  const container = getVenueDetailContainer();
  if (!container) {
    return;
  }
  container.classList.add("is-hidden");
  container.innerHTML = "";
  updateMapVenueUrlParam(null);
};

const showVenueDetail = (html: string): void => {
  const container = getVenueDetailContainer();
  if (!container) {
    return;
  }
  container.innerHTML = html;
  container.classList.remove("is-hidden");
};

const fetchVenueDetail = async (venueId: number): Promise<void> => {
  const container = getVenueDetailContainer();
  if (!container || venueId <= 0) {
    return;
  }

  updateMapVenueUrlParam(venueId);
  const params = new URLSearchParams({
    venue_id: String(venueId),
    source: 'map'
  });
  if (MAP_TEAM_ID) {
    params.set("team_id", MAP_TEAM_ID);
  }

  if (map && (map as { _loaded?: boolean })._loaded) {
    const center = map.getCenter();
    params.set('lat', center.lat.toFixed(6));
    params.set('lng', center.lng.toFixed(6));
    params.set('zoom', String(map.getZoom()));
  }

  try {
    const response = await fetch(`${VENUE_DETAIL_URL}?${params.toString()}`);
    if (!response.ok) {
      hideVenueDetail();
      return;
    }
    const data = (await response.json()) as VenueDetailResponse;
    if (!data.html) {
      hideVenueDetail();
      return;
    }
    showVenueDetail(data.html);
  } catch {
    hideVenueDetail();
  }
};

const getZoomHint = (): HTMLElement | null =>
  document.getElementById(ZOOM_HINT_ID) as HTMLElement | null;

const setZoomHintVisible = (isVisible: boolean): void => {
  const hint = getZoomHint();
  if (!hint) {
    return;
  }
  hint.classList.toggle('is-hidden', !isVisible);
  hint.setAttribute('aria-hidden', isVisible ? 'false' : 'true');
};

const buildWaypointsUrl = (): string | null => {
  if (!map || !(map as { _loaded?: boolean })._loaded) {
    return null;
  }

  const zoom = map.getZoom();
  if (zoom < MIN_FETCH_ZOOM) {
    setZoomHintVisible(true);
    return null;
  }

  setZoomHintVisible(false);
  const bounds = map.getBounds();
  const params = new URLSearchParams({
    minLat: bounds.getSouth().toFixed(6),
    maxLat: bounds.getNorth().toFixed(6),
    minLng: bounds.getWest().toFixed(6),
    maxLng: bounds.getEast().toFixed(6)
  });

  if (MAP_TEAM_ID) {
    params.set("team_id", MAP_TEAM_ID);
  }

  return `${WAYPOINTS_URL}?${params.toString()}`;
};

async function parseWaypoints(): Promise<void> {
  const url = buildWaypointsUrl();
  if (!url) {
    clearWaypoints();
    return;
  }

  const response = await fetch(url);

  if (!response.ok) {
    throw new Error('Failed to load waypoints');
  }

  const parser = new DOMParser();
  const xmlDoc = parser.parseFromString(await response.text(), 'text/xml');
  const waypointNodes = Array.from(xmlDoc.getElementsByTagName('wpt'));
  clearWaypoints();
  waypointNodes.forEach((node) => {
    const parsed = parseWaypointElement(node);
    if (!parsed) {
      return;
    }

    const markerIcon = createMarkerIcon(parsed.rating);
    const waypoint = createWaypointMarker(parsed, markerIcon);
    allWaypoints.push(waypoint);
  });

  map.off("click");
  map.on("click", () => {
    hideVenueDetail();
  });
}

const updateMapUrl = (): void => {
  if (!map || !(map as { _loaded?: boolean })._loaded) {
    return;
  }

  const center = map.getCenter();
  const zoom = map.getZoom();
  const params = new URLSearchParams(window.location.search);

  params.set(URL_LAT_PARAM, center.lat.toFixed(6));
  params.set(URL_LNG_PARAM, center.lng.toFixed(6));
  params.set(URL_ZOOM_PARAM, String(zoom));

  const newUrl = `${window.location.pathname}?${params.toString()}`;
  window.history.replaceState({}, '', newUrl);
};

const getStoredView = (): { lat: number; lng: number; zoom: number } | null => {
  try {
    const raw = window.localStorage.getItem(MAP_VIEW_STORAGE_KEY);
    if (!raw) {
      return null;
    }
    const parsed = JSON.parse(raw) as { lat?: number; lng?: number; zoom?: number };
    if (typeof parsed.lat !== 'number' || typeof parsed.lng !== 'number' || typeof parsed.zoom !== 'number') {
      return null;
    }
    return { lat: parsed.lat, lng: parsed.lng, zoom: parsed.zoom };
  } catch (error) {
    console.warn('Failed to read stored map view', error);
    return null;
  }
};

const storeMapView = (): void => {
  if (!map || !(map as { _loaded?: boolean })._loaded) {
    return;
  }
  const center = map.getCenter();
  const zoom = map.getZoom();

  try {
    window.localStorage.setItem(
      MAP_VIEW_STORAGE_KEY,
      JSON.stringify({
        lat: Number(center.lat.toFixed(6)),
        lng: Number(center.lng.toFixed(6)),
        zoom
      })
    );
  } catch (error) {
    console.warn('Failed to store map view', error);
  }
};

const applyUrlView = (): void => {
  const params = new URLSearchParams(window.location.search);
  const latParam = params.get(URL_LAT_PARAM);
  const lngParam = params.get(URL_LNG_PARAM);
  const zoomParam = params.get(URL_ZOOM_PARAM);

  if (!latParam || !lngParam || !zoomParam) {
    return;
  }

  const lat = Number.parseFloat(latParam);
  const lng = Number.parseFloat(lngParam);
  const zoom = Number.parseInt(zoomParam, 10);

  if (Number.isNaN(lat) || Number.isNaN(lng) || Number.isNaN(zoom)) {
    return;
  }

  hasUrlView = true;
  map.setView([lat, lng], zoom);
};

const applyStoredView = (): void => {
  if (hasUrlView) {
    return;
  }

  const storedView = getStoredView();
  if (!storedView) {
    return;
  }

  hasUrlView = true;
  map.setView([storedView.lat, storedView.lng], storedView.zoom);
};

function initializeSearch(): void {
  const searchInput = document.getElementById(SEARCH_INPUT_ID) as HTMLInputElement | null;
  const searchMenu = document.getElementById(SEARCH_RESULTS_ID) as HTMLDivElement | null;
  const searchResults = searchMenu?.querySelector<HTMLDivElement>('.dropdown-content') ?? null;
  const searchDropdown = searchMenu?.closest<HTMLElement>('.dropdown') ?? null;

  if (!searchInput || !searchMenu || !searchResults || !searchDropdown) {
    console.error('Search elements not found');
    return;
  }

  let selectedIndex = -1;
  let filteredWaypoints: Waypoint[] = [];
  let searchMatches: SearchResult[] = [];
  let activeRequest = 0;
  let debounceId: number | null = null;

  const clearSearchResults = (): void => {
    searchMenu.classList.add('is-hidden');
    searchDropdown.classList.remove(DROPDOWN_ACTIVE_CLASS);
    searchResults.innerHTML = '';
    selectedIndex = -1;
  };

  const selectItem = (index: number): void => {
    const items = searchResults.querySelectorAll(`.${SEARCH_RESULT_CLASS}`);

    items.forEach(item => item.classList.remove(SELECTED_CLASS));

    if (index >= 0 && index < items.length) {
      selectedIndex = index;
      const selected = items[index] as HTMLElement;
      selected.classList.add(SELECTED_CLASS);
      selected.scrollIntoView({ block: 'nearest' });
      return;
    }

    selectedIndex = -1;
  };

  const navigateToSelected = (): void => {
    if (selectedIndex < 0) {
      return;
    }

    if (searchMatches[selectedIndex]) {
      focusSearchResult(searchMatches[selectedIndex], searchInput, searchMenu, searchDropdown);
      selectedIndex = -1;
      return;
    }

    if (filteredWaypoints[selectedIndex]) {
      focusWaypoint(filteredWaypoints[selectedIndex], searchInput, searchMenu, searchDropdown);
      selectedIndex = -1;
    }
  };

  const renderResults = (): void => {
    if (searchMatches.length === 0 && filteredWaypoints.length === 0) {
      searchResults.innerHTML = `<div class="dropdown-item">No venues found</div>`;
      searchMenu.classList.remove('is-hidden');
      searchDropdown.classList.add(DROPDOWN_ACTIVE_CLASS);
      return;
    }

    if (searchMatches.length > 0) {
      searchResults.innerHTML = searchMatches.map((result, index) => `
        <a class="${SEARCH_RESULT_CLASS}" data-index="${index}">
          ${result.name}
        </a>
      `).join('');
      searchMenu.classList.remove('is-hidden');
      searchDropdown.classList.add(DROPDOWN_ACTIVE_CLASS);
      return;
    }

    searchResults.innerHTML = filteredWaypoints.map((wp, index) => `
      <a class="${SEARCH_RESULT_CLASS}" data-index="${index}">
        ${wp.name}
      </a>
    `).join('');

    searchMenu.classList.remove('is-hidden');
    searchDropdown.classList.add(DROPDOWN_ACTIVE_CLASS);
  };

  const performSearch = async (query: string): Promise<void> => {
    const requestId = ++activeRequest;

    if (query.length < SEARCH_MIN_LENGTH) {
      searchMatches = [];
      renderResults();
      return;
    }

    try {
      const response = await fetch(`${SEARCH_API_URL}?q=${encodeURIComponent(query)}`);
      if (!response.ok) {
        return;
      }
      const data = (await response.json()) as SearchResult[];
      if (requestId !== activeRequest) {
        return;
      }
      searchMatches = data;
      renderResults();
    } catch (error) {
      console.error('Failed to search venues', error);
    }
  };

  searchInput.addEventListener('input', (event: Event) => {
    const target = event.target as HTMLInputElement;
    const searchTerm = target.value.trim();

    if (!searchTerm) {
      filteredWaypoints = [];
      searchMatches = [];
      clearSearchResults();
      return;
    }

    filteredWaypoints = allWaypoints.filter(waypoint =>
      waypoint.name.toLowerCase().includes(searchTerm.toLowerCase())
    );

    if (debounceId) {
      window.clearTimeout(debounceId);
    }

    debounceId = window.setTimeout(() => {
      void performSearch(searchTerm);
    }, SEARCH_DEBOUNCE_MS);

    renderResults();
  });

  searchResults.addEventListener('click', (event: Event) => {
    const target = (event.target as HTMLElement).closest(`.${SEARCH_RESULT_CLASS}`) as HTMLElement | null;
    if (!target || !target.dataset.index) {
      return;
    }

    const index = Number(target.dataset.index);
    if (Number.isNaN(index)) {
      return;
    }

    if (searchMatches[index]) {
      focusSearchResult(searchMatches[index], searchInput, searchMenu, searchDropdown);
      return;
    }

    if (filteredWaypoints[index]) {
      focusWaypoint(filteredWaypoints[index], searchInput, searchMenu, searchDropdown);
    }
  });

  searchInput.addEventListener('keydown', (event: KeyboardEvent) => {
    if (searchMatches.length === 0 && filteredWaypoints.length === 0) {
      return;
    }

    switch (event.key) {
      case 'ArrowDown':
        event.preventDefault();
        selectItem(selectedIndex < Math.max(searchMatches.length, filteredWaypoints.length) - 1 ? selectedIndex + 1 : 0);
        break;
      case 'ArrowUp':
        event.preventDefault();
        selectItem(selectedIndex > 0 ? selectedIndex - 1 : Math.max(searchMatches.length, filteredWaypoints.length) - 1);
        break;
      case 'Enter':
        event.preventDefault();
        navigateToSelected();
        break;
      case 'Escape':
        clearSearchResults();
        break;
    }
  });

  document.addEventListener('click', (event: Event) => {
    const target = event.target as HTMLElement;
    if (!searchInput.contains(target) && !searchMenu.contains(target)) {
      clearSearchResults();
    }
  });

  document.addEventListener('keydown', (event: KeyboardEvent) => {
    if ((event.ctrlKey || event.metaKey) && event.key === 'k') {
      event.preventDefault();
      searchInput.focus();
      searchInput.select();
    }
  });
}

async function initializeMap(): Promise<void> {
  await loadLeaflet();
  map = L.map(MAP_CONTAINER_ID);
  markerLayer = L.layerGroup().addTo(map);

  L.tileLayer('https://api.mapbox.com/styles/v1/{id}/tiles/{z}/{x}/{y}?access_token={accessToken}', {
    attribution: 'Map data &copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors, Imagery © <a href="https://www.mapbox.com/">Mapbox</a>',
    maxZoom: 18,
    id: 'mapbox/streets-v11',
    tileSize: 512,
    zoomOffset: -1,
    accessToken: MAPBOX_ACCESS_TOKEN
  }).addTo(map);

  applyUrlView();
  applyStoredView();
  if (!hasUrlView) {
    map.setView([DEFAULT_LAT, DEFAULT_LNG], DEFAULT_ZOOM);
  }

  map.whenReady(() => {
    map.invalidateSize();
    updateMapUrl();
    storeMapView();
    void parseWaypoints();
  });

  map.on('moveend', () => {
    updateMapUrl();
    storeMapView();
    void parseWaypoints();
  });

  const params = new URLSearchParams(window.location.search);
  const selectedVenueId = Number.parseInt(params.get(URL_VENUE_ID_PARAM) ?? '', 10);
  if (!Number.isNaN(selectedVenueId) && selectedVenueId > 0) {
    void fetchVenueDetail(selectedVenueId);
  }

  initializeSearch();
}

const refreshMarkerColors = (): void => {
  allWaypoints.forEach(waypoint => waypoint.marker.setIcon(createMarkerIcon(waypoint.rating)));
};

window.addEventListener('venue-rating-colors-changed', refreshMarkerColors);
window.addEventListener('storage', (event) => {
  if (event.key === null || (['a', 'b', 'c'] as VenueRating[]).some(rating => event.key === venueRatingStorageKey(rating))) {
    refreshMarkerColors();
  }
});

void initializeMap();
