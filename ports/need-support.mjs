// `POST /needs/{id}/support` dan `POST /edge/needs/{id}/support`:
// NeedController::support() untuk worker. Dukungan "Saya juga butuh" hanya
// diterima bila wilayah aktif pengguna (`profiles.region`, hasil /region
// terakhir) sama dengan wilayah kebutuhan. Riwayat kunjungan tidak memberi
// akses. Dukungan berulang idempoten.

import { authenticatedEmail, findProfileByEmail, sqlTimestamp, str } from './_lib.mjs';
import { regionById, resolveRegion } from './_regions.mjs';

function jsonResponse(status, payload) {
  return {
    status,
    headers: { 'content-type': 'application/json; charset=utf-8', 'cache-control': 'no-cache, private' },
    body: JSON.stringify(payload),
  };
}

function primaryParam(ctx) {
  if (ctx.params && ctx.params.id !== undefined && ctx.params.id !== null) return String(ctx.params.id);
  const path = str(ctx.request && typeof ctx.request.path === 'function' ? ctx.request.path() : ctx.path);
  const match = /\/needs\/([^/]+)\/support\/?$/.exec(path);
  return match ? decodeURIComponent(match[1]) : '';
}

async function needRegion(db, need, env) {
  const stored = str(need.region).trim();

  if (stored !== '') {
    const resolved = await regionById(db, stored);
    if (resolved) return { id: resolved.id, label: resolved.label };
  }

  if (need.latitude !== null && need.latitude !== undefined && need.longitude !== null && need.longitude !== undefined) {
    const resolved = await resolveRegion(db, Number(need.latitude), Number(need.longitude), env);
    if (resolved) {
      await db.prepare('update needs set region = ?, updated_at = ? where id = ?').bind(resolved.id, sqlTimestamp(), need.id).run();
      return resolved;
    }
  }

  return null;
}

export default async function handle(ctx, env) {
  const verb = String(ctx.method || '').toUpperCase();
  if (verb !== 'POST') {
    return { status: 405, headers: { allow: 'POST', 'content-type': 'text/plain; charset=utf-8' }, body: 'Method Not Allowed' };
  }

  const email = await authenticatedEmail(ctx);
  if (email === '') return jsonResponse(401, { message: 'Masuk dulu untuk menambahkan dukunganmu pada kebutuhan ini.' });

  const db = ctx.db;
  if (!db || typeof db.prepare !== 'function') return jsonResponse(503, { message: 'Database tidak tersedia.' });

  const id = primaryParam(ctx);
  if (id === '') return jsonResponse(404, { message: 'Kebutuhan tidak ditemukan.' });

  const need = await db.prepare('select * from needs where id = ? limit 1').bind(id).first();
  if (!need) return jsonResponse(404, { message: 'Kebutuhan tidak ditemukan.' });

  let targetRegion;

  try {
    targetRegion = await needRegion(db, need, env);
  } catch {
    return jsonResponse(503, { message: 'Layanan wilayah sedang tidak tersedia. Coba lagi sebentar.' });
  }

  if (!targetRegion) {
    return jsonResponse(422, { message: 'Lokasi kebutuhan ini belum jelas sehingga belum bisa didukung.' });
  }

  const profile = await findProfileByEmail(db, email);
  const activeRegionId = str(profile && profile.region).trim();

  if (!profile || activeRegionId === '') {
    return jsonResponse(422, {
      message: 'Wilayahmu belum terdeteksi. Izinkan akses lokasi di browser agar nearFind bisa memastikan kamu berada di wilayah yang sama.',
    });
  }

  if (activeRegionId !== targetRegion.id) {
    return jsonResponse(422, {
      message:
        'Kamu berada di luar wilayah ' +
        targetRegion.label +
        '. Dukungan hanya bisa diberikan oleh warga yang sedang berada di wilayah tersebut.',
    });
  }

  const existing = await db
    .prepare('select id from need_supports where need_id = ? and profile_id = ? limit 1')
    .bind(need.id, profile.id)
    .first();

  if (existing) {
    return jsonResponse(200, {
      supported: true,
      already_supported: true,
      supporters: Number(need.supporters) || 0,
      message: 'Kamu sudah mendukung kebutuhan ini.',
    });
  }

  const now = sqlTimestamp();
  await db
    .prepare('insert into need_supports (need_id, profile_id, created_at, updated_at) values (?, ?, ?, ?)')
    .bind(need.id, profile.id, now, now)
    .run();

  await db.prepare('update needs set supporters = supporters + 1, updated_at = ? where id = ?').bind(now, need.id).run();

  const updated = await db.prepare('select supporters from needs where id = ? limit 1').bind(need.id).first();

  return jsonResponse(200, {
    supported: true,
    already_supported: false,
    supporters: updated ? Number(updated.supporters) || 0 : (Number(need.supporters) || 0) + 1,
    message: 'Dukunganmu untuk “' + str(need.title) + '” tercatat.',
  });
}
