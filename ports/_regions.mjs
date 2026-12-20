// Administrative city/regency (kota/kabupaten) resolution and boundary checks
// for the compiled worker. Mirrors app/Support/Regions/RegionDirectory.php and
// PointInPolygon.php: reverse geocode with OSM/Nominatim (zoom 8), cache the
// administrative boundary GeoJSON in the D1 `regions` table, and validate
// points with ray-casting point-in-polygon.

export class RegionLookupError extends Error {
  constructor(message, options) {
    super(message, options);
    this.name = 'RegionLookupError';
  }
}

function text(value) {
  return value === null || value === undefined ? '' : String(value);
}

function sqlTimestamp(ms = Date.now()) {
  return new Date(ms).toISOString().slice(0, 19).replace('T', ' ');
}

function geocoderConfig(env) {
  const source = env || {};
  const reverse = text(source.NEARFIND_NOMINATIM_REVERSE_ENDPOINT).trim();
  const lookup = text(source.NEARFIND_NOMINATIM_LOOKUP_ENDPOINT).trim();
  const timeout = Number.parseInt(text(source.NEARFIND_REGION_LOOKUP_TIMEOUT_MS), 10);
  const userAgent = text(source.NEARFIND_NOMINATIM_USER_AGENT).trim();

  return {
    reverseEndpoint: reverse !== '' ? reverse : 'https://nominatim.openstreetmap.org/reverse',
    lookupEndpoint: lookup !== '' ? lookup : 'https://nominatim.openstreetmap.org/lookup',
    timeoutMs: Number.isFinite(timeout) && timeout > 0 ? timeout : 8000,
    userAgent: userAgent !== '' ? userAgent : 'nearFind/1.0 (+https://nf.nietzsc.de)',
    zoom: 8,
  };
}

async function getJson(endpoint, params, env) {
  const settings = geocoderConfig(env);
  let url;

  try {
    url = new URL(endpoint);
    for (const [key, value] of params.entries()) {
      url.searchParams.set(key, value);
    }
  } catch {
    throw new RegionLookupError('Endpoint wilayah tidak valid.');
  }

  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), Math.max(1000, settings.timeoutMs));
  let response;

  try {
    response = await fetch(url.toString(), {
      headers: {
        'User-Agent': settings.userAgent,
        Accept: 'application/json',
        'Accept-Language': 'id',
      },
      signal: controller.signal,
    });
  } catch (error) {
    throw new RegionLookupError('Layanan wilayah tidak dapat dihubungi.', { cause: error });
  } finally {
    clearTimeout(timer);
  }

  if (!response.ok) {
    throw new RegionLookupError('Layanan wilayah mengembalikan status ' + response.status + '.');
  }

  try {
    const data = await response.json();
    return data && typeof data === 'object' ? data : null;
  } catch {
    return null;
  }
}

function slug(value) {
  return text(value)
    .normalize('NFKD')
    .replace(/[\u0300-\u036f]/g, '')
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-+|-+$/g, '');
}

function labelFromPlace(data) {
  const address = data.address && typeof data.address === 'object' ? data.address : {};
  let name = text(data.name).trim();

  if (name === '') {
    name = text(address.city ?? address.county ?? address.municipality ?? '').trim();
  }

  if (name === '') return '';

  if (/^(Kota|Kabupaten)\s+/.test(name)) {
    return name;
  }

  let match = /^(.*)\s+City$/i.exec(name);
  if (match) return 'Kota ' + match[1].trim();

  match = /^(.*)\s+Regency$/i.exec(name);
  if (match) return 'Kabupaten ' + match[1].trim();

  const countryCode = text(address.country_code).trim().toLowerCase();

  if (countryCode === 'id') {
    const addresstype = text(data.addresstype);

    if (addresstype === 'city') return 'Kota ' + name;
    if (addresstype === 'county') return 'Kabupaten ' + name;
  }

  return name;
}

function parseRegion(data) {
  if (!data || typeof data !== 'object' || Array.isArray(data)) return null;

  const osmType = text(data.osm_type);
  const osmId = text(data.osm_id);
  const category = text(data.category);
  const placeType = text(data.type);
  const rank = Number.parseInt(text(data.place_rank), 10) || 0;

  if (osmType === '' || osmId === '' || category !== 'boundary' || placeType !== 'administrative') {
    return null;
  }

  if (rank < 10 || rank > 14) return null;

  const label = labelFromPlace(data);
  if (label === '') return null;

  let id = slug(label);
  if (id === '') id = 'osm-' + osmType + '-' + osmId;

  return { id, label, osm_type: osmType, osm_id: osmId };
}

/**
 * Reverse geocode coordinates to the city/regency (place_rank 10-14) and
 * cache the region row. Returns null for coordinates outside a recognized
 * administrative area; throws RegionLookupError when the service fails.
 *
 * @returns {Promise<{id: string, label: string}|null>}
 */
export async function resolveRegion(db, latitude, longitude, env) {
  const settings = geocoderConfig(env);
  const lat = Number(latitude);
  const lng = Number(longitude);

  if (!Number.isFinite(lat) || !Number.isFinite(lng)) return null;

  const params = new URLSearchParams({
    format: 'jsonv2',
    lat: String(lat),
    lon: String(lng),
    zoom: String(settings.zoom),
    addressdetails: '1',
  });
  const data = await getJson(settings.reverseEndpoint, params, env);
  const region = parseRegion(data);

  if (!region) return null;

  if (db && typeof db.prepare === 'function') {
    const now = sqlTimestamp();
    await db
      .prepare(
        'insert into regions (id, label, osm_type, osm_id, created_at, updated_at) values (?, ?, ?, ?, ?, ?) ' +
          'on conflict(id) do update set label = excluded.label, osm_type = excluded.osm_type, ' +
          'osm_id = excluded.osm_id, updated_at = excluded.updated_at'
      )
      .bind(region.id, region.label, region.osm_type, region.osm_id, now, now)
      .run();
  }

  return { id: region.id, label: region.label };
}

export async function regionById(db, id) {
  const wanted = text(id).trim();
  if (wanted === '' || !db || typeof db.prepare !== 'function') return null;

  const row = await db
    .prepare('select id, label, osm_type, osm_id, boundary from regions where id = ? limit 1')
    .bind(wanted)
    .first();

  if (!row) return null;

  return {
    id: text(row.id),
    label: text(row.label),
    osm_type: text(row.osm_type),
    osm_id: text(row.osm_id),
    boundary: row.boundary ?? null,
  };
}

/**
 * Boundary GeoJSON for a region, fetched lazily through the Nominatim lookup
 * endpoint and cached on the region row.
 */
export async function regionGeometry(db, regionId, env) {
  const region = await regionById(db, regionId);

  if (!region) throw new RegionLookupError('Wilayah tidak ditemukan.');

  if (typeof region.boundary === 'string' && region.boundary !== '') {
    try {
      const decoded = JSON.parse(region.boundary);
      if (decoded && typeof decoded === 'object') return decoded;
    } catch {
      // A malformed cached value is refreshed from the lookup endpoint below.
    }
  } else if (region.boundary && typeof region.boundary === 'object') {
    return region.boundary;
  }

  if (region.osm_type === '' || region.osm_id === '') {
    throw new RegionLookupError('Batas wilayah tidak tersedia.');
  }

  const prefix = region.osm_type === 'relation' ? 'R' : region.osm_type === 'way' ? 'W' : 'N';
  const settings = geocoderConfig(env);
  const params = new URLSearchParams({
    format: 'jsonv2',
    osm_ids: prefix + region.osm_id,
    polygon_geojson: '1',
  });
  const data = await getJson(settings.lookupEndpoint, params, env);
  let geometry = null;

  if (Array.isArray(data)) {
    for (const place of data) {
      if (place && typeof place === 'object' && place.geojson && typeof place.geojson === 'object' && !Array.isArray(place.geojson)) {
        geometry = place.geojson;
        break;
      }
    }
  }

  if (!geometry) throw new RegionLookupError('Batas wilayah tidak dapat diambil.');

  const now = sqlTimestamp();
  await db
    .prepare('update regions set boundary = ?, updated_at = ? where id = ?')
    .bind(JSON.stringify(geometry), now, region.id)
    .run();

  return geometry;
}

export async function regionContains(db, regionId, latitude, longitude, env) {
  const geometry = await regionGeometry(db, regionId, env);
  return pointInPolygon(geometry, Number(latitude), Number(longitude));
}

/** Ray-casting point-in-polygon for GeoJSON Polygon/MultiPolygon geometries. */
export function pointInPolygon(geometry, latitude, longitude) {
  const lat = Number(latitude);
  const lng = Number(longitude);

  if (!Number.isFinite(lat) || !Number.isFinite(lng)) return false;
  if (!geometry || typeof geometry !== 'object') return false;

  const coordinates = geometry.coordinates;
  if (!Array.isArray(coordinates)) return false;

  if (geometry.type === 'Polygon') {
    return polygonContains(coordinates, lat, lng);
  }

  if (geometry.type === 'MultiPolygon') {
    for (const polygon of coordinates) {
      if (Array.isArray(polygon) && polygonContains(polygon, lat, lng)) return true;
    }
  }

  return false;
}

function polygonContains(polygon, lat, lng) {
  if (!Array.isArray(polygon) || polygon.length === 0 || !Array.isArray(polygon[0])) return false;
  if (!ringContains(polygon[0], lat, lng)) return false;

  for (let index = 1; index < polygon.length; index++) {
    if (Array.isArray(polygon[index]) && ringContains(polygon[index], lat, lng)) return false;
  }

  return true;
}

function ringContains(ring, lat, lng) {
  if (!Array.isArray(ring) || ring.length < 3) return false;

  let inside = false;

  for (let index = 0; index < ring.length; index++) {
    const current = ring[index];
    const next = ring[(index + 1) % ring.length];

    if (!Array.isArray(current) || current.length < 2 || !Array.isArray(next) || next.length < 2) {
      continue;
    }

    const x1 = Number(current[0]);
    const y1 = Number(current[1]);
    const x2 = Number(next[0]);
    const y2 = Number(next[1]);

    if (!Number.isFinite(x1) || !Number.isFinite(y1) || !Number.isFinite(x2) || !Number.isFinite(y2)) {
      continue;
    }

    if (onSegment(x1, y1, x2, y2, lng, lat)) return true;

    const crosses =
      ((y1 > lat) !== (y2 > lat)) &&
      lng < ((x2 - x1) * (lat - y1)) / (y2 - y1) + x1;

    if (crosses) inside = !inside;
  }

  return inside;
}

function onSegment(x1, y1, x2, y2, lng, lat) {
  const cross = (lng - x1) * (y2 - y1) - (lat - y1) * (x2 - x1);

  if (Math.abs(cross) > 1e-12) return false;

  return (
    lng >= Math.min(x1, x2) - 1e-9 &&
    lng <= Math.max(x1, x2) + 1e-9 &&
    lat >= Math.min(y1, y2) - 1e-9 &&
    lat <= Math.max(y1, y2) + 1e-9
  );
}
