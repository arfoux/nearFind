// Wilayah layanan untuk port worker. HARUS seperti `config/needs.php`
// (`regions`): worker membaca koordinat pengguna dan koordinat kebutuhan di
// sini, sedangkan PHP membaca daftar yang sama dari config. `NEARFIND_REGIONS`
// (JSON array) dapat menimpa daftar bawaan bila wilayah diubah saat deploy.

export const DEFAULT_REGIONS = [
  {
    id: 'kota-bandung',
    label: 'Kota Bandung',
    bounds: { south: -6.99, west: 107.57, north: -6.82, east: 107.76 },
  },
  {
    id: 'kota-cimahi',
    label: 'Kota Cimahi',
    bounds: { south: -6.95, west: 107.48, north: -6.8, east: 107.57 },
  },
];

export function regions(env) {
  const raw = env && env.NEARFIND_REGIONS;
  if (typeof raw === 'string' && raw !== '') {
    try {
      const parsed = JSON.parse(raw);
      if (Array.isArray(parsed) && parsed.length > 0) return parsed;
    } catch {
      // Nilai rusak memakai daftar bawaan supaya pengecekan tetap berjalan.
    }
  }
  return DEFAULT_REGIONS;
}

export function resolveRegion(latitude, longitude, env) {
  for (const region of regions(env)) {
    const bounds = region && region.bounds;
    if (!bounds || typeof bounds !== 'object') continue;

    const lat = Number(latitude);
    const lng = Number(longitude);
    if (!Number.isFinite(lat) || !Number.isFinite(lng)) continue;
    if (lat < Number(bounds.south) || lat > Number(bounds.north)) continue;
    if (lng < Number(bounds.west) || lng > Number(bounds.east)) continue;

    return { id: String(region.id), label: String(region.label) };
  }
  return null;
}

export function regionById(id, env) {
  const wanted = String(id ?? '');
  if (wanted === '') return null;

  for (const region of regions(env)) {
    if (region && String(region.id) === wanted) {
      return { id: String(region.id), label: String(region.label) };
    }
  }
  return null;
}
