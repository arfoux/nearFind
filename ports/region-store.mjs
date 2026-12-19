// `POST /region` dan `POST /edge/region`: RegionController::store() untuk
// worker. Mengikat akun yang login ke wilayah geofence dari koordinat browser;
// wilayah pertama menjadi wilayah rumah (`profiles.region`) dan setiap wilayah
// yang terdeteksi dicatat di `profile_visits` untuk riwayat kunjungan.

import { findProfileByEmail, input, normalizeEmail, sqlTimestamp, str, usernameTaken } from './_lib.mjs';
import { resolveRegion } from './_regions.mjs';

const MESSAGES = {
  'latitude.required': 'Lokasi tidak terbaca.',
  'latitude.numeric': 'Lokasi tidak valid.',
  'latitude.between': 'Lokasi di luar jangkauan.',
  'longitude.required': 'Lokasi tidak terbaca.',
  'longitude.numeric': 'Lokasi tidak valid.',
  'longitude.between': 'Lokasi di luar jangkauan.',
};

function jsonResponse(status, payload) {
  return {
    status,
    headers: { 'content-type': 'application/json; charset=utf-8', 'cache-control': 'no-cache, private' },
    body: JSON.stringify(payload),
  };
}

function validate(body) {
  const errors = {};
  const latRaw = str(body.latitude).trim();
  const lngRaw = str(body.longitude).trim();
  const lat = Number(latRaw);
  const lng = Number(lngRaw);

  if (latRaw === '') errors.latitude = MESSAGES['latitude.required'];
  else if (!Number.isFinite(lat)) errors.latitude = MESSAGES['latitude.numeric'];
  else if (lat < -90 || lat > 90) errors.latitude = MESSAGES['latitude.between'];

  if (lngRaw === '') errors.longitude = MESSAGES['longitude.required'];
  else if (!Number.isFinite(lng)) errors.longitude = MESSAGES['longitude.numeric'];
  else if (lng < -180 || lng > 180) errors.longitude = MESSAGES['longitude.between'];

  return { errors, latitude: lat, longitude: lng };
}

async function uniqueUsername(db, email) {
  let base = normalizeEmail(email).split('@')[0].replace(/[^a-z0-9._-]/g, '').replace(/^[._-]+|[._-]+$/g, '');
  if (base === '') base = 'warga';
  base = base.slice(0, 24);

  let username = base;
  let suffix = 1;

  while (await usernameTaken(db, username)) {
    suffix += 1;
    username = base + suffix;
  }

  return username;
}

export default async function handle(ctx, env) {
  const verb = String(ctx.method || '').toUpperCase();
  if (verb !== 'POST') {
    return { status: 405, headers: { allow: 'POST', 'content-type': 'text/plain; charset=utf-8' }, body: 'Method Not Allowed' };
  }

  const email = normalizeEmail(ctx.session && typeof ctx.session.get === 'function' ? ctx.session.get('seal_email') : '');
  if (email === '') return jsonResponse(401, { message: 'Masuk untuk mencatat wilayahmu.' });

  const body = input(ctx);
  const checked = validate(body);
  if (Object.keys(checked.errors).length > 0) {
    return jsonResponse(422, { message: Object.values(checked.errors)[0], errors: checked.errors });
  }

  const db = ctx.db;
  if (!db || typeof db.prepare !== 'function') return jsonResponse(503, { message: 'Database tidak tersedia.' });

  let profile = await findProfileByEmail(db, email);
  if (!profile) {
    const name = str(ctx.session.get('seal_name')) || 'Warga nearFind';
    const username = await uniqueUsername(db, email);
    const now = sqlTimestamp();

    await db
      .prepare('insert into profiles (email, name, username, created_at, updated_at) values (?, ?, ?, ?, ?)')
      .bind(email, name, username, now, now)
      .run();

    profile = await findProfileByEmail(db, email);
  }

  if (!profile) return jsonResponse(503, { message: 'Profil tidak dapat dibuat.' });

  const region = resolveRegion(checked.latitude, checked.longitude, env);
  if (!region) {
    return jsonResponse(200, {
      region: null,
      message: 'Lokasimu berada di luar wilayah layanan nearFind.',
    });
  }

  const now = sqlTimestamp();
  const home = str(profile.region);

  if (home === '') {
    await db.prepare('update profiles set region = ?, updated_at = ? where id = ?').bind(region.id, now, profile.id).run();
  }

  const existing = await db
    .prepare('select id from profile_visits where profile_id = ? and region = ? limit 1')
    .bind(profile.id, region.id)
    .first();

  if (!existing) {
    await db
      .prepare('insert into profile_visits (profile_id, region, created_at, updated_at) values (?, ?, ?, ?)')
      .bind(profile.id, region.id, now, now)
      .run();
  }

  return jsonResponse(200, {
    region,
    message: 'Wilayahmu terdeteksi: ' + region.label + '.',
  });
}
