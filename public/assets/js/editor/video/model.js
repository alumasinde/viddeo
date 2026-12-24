// Pure helpers over the video document (no DOM). Shared by timeline, preview and properties.
export const uid = (p) => `${p}${Math.random().toString(36).slice(2, 10)}${Date.now().toString(36).slice(-4)}`;
export const clipEnd = (c) => c.start_ms + c.duration_ms;
export const TRACK_ACCEPTS = {
  video: ['video', 'image', 'color', 'shape'],
  overlay: ['video', 'image', 'color', 'shape', 'text'],
  image: ['image', 'color', 'shape'],
  text: ['text'],
  audio: ['audio'],
};
export const accepts = (track, kind) => (TRACK_ACCEPTS[track.kind] || []).includes(kind);
export const defaultTransform = () => ({ x: 0.5, y: 0.5, scale: 1, rotation: 0, opacity: 1, fit: 'contain' });

export function recomputeDuration(doc) {
  doc.duration_ms = doc.clips.reduce((m, c) => Math.max(m, clipEnd(c)), 0);
}

export function newClip(kind, trackId, startMs, extra = {}) {
  return {
    id: uid('cl_'), track_id: trackId, kind, name: extra.name || kind[0].toUpperCase() + kind.slice(1),
    start_ms: Math.max(0, Math.round(startMs)), duration_ms: 3000, in_ms: 0, speed: 1, volume: 1, muted: false,
    fade_in_ms: 0, fade_out_ms: 0, transform: defaultTransform(), filters: {}, ...extra,
  };
}

/** Finds a free slot for [start, start+dur) on a track, pushing right past overlaps. */
export function freeStart(doc, trackId, start, dur, ignoreId = null) {
  const others = doc.clips.filter((c) => c.track_id === trackId && c.id !== ignoreId).sort((a, b) => a.start_ms - b.start_ms);
  let s = Math.max(0, start);
  for (const c of others) {
    if (s < clipEnd(c) && s + dur > c.start_ms) s = clipEnd(c);
  }
  return s;
}

export function overlaps(doc, trackId, start, dur, ignoreId) {
  return doc.clips.some((c) => c.track_id === trackId && c.id !== ignoreId && start < clipEnd(c) && start + dur > c.start_ms);
}

const ease = { linear: (t) => t, 'ease-in': (t) => t * t, 'ease-out': (t) => 1 - (1 - t) * (1 - t), 'ease-in-out': (t) => (t < 0.5 ? 2 * t * t : 1 - (-2 * t + 2) ** 2 / 2), hold: () => 0 };

/** Value of an animatable property at clip-local time (ms), honouring keyframes. */
export function propAt(clip, prop, localMs, base) {
  const kf = clip.keyframes?.[prop];
  if (!kf || !kf.length) return base;
  if (localMs <= kf[0].t) return kf[0].v;
  for (let i = 0; i < kf.length - 1; i++) {
    const a = kf[i], b = kf[i + 1];
    if (localMs >= a.t && localMs <= b.t) {
      const p = b.t === a.t ? 1 : (localMs - a.t) / (b.t - a.t);
      return a.v + (b.v - a.v) * (ease[a.ease] || ease.linear)(p);
    }
  }
  return kf[kf.length - 1].v;
}

export function fmtTime(ms, fps = 30) {
  const s = Math.max(0, ms) / 1000;
  const m = Math.floor(s / 60);
  const sec = Math.floor(s % 60);
  const f = Math.floor((s % 1) * fps);
  return `${String(m).padStart(2, '0')}:${String(sec).padStart(2, '0')}.${String(f).padStart(2, '0')}`;
}

export function parseSrt(text) {
  const out = [];
  const toMs = (t) => { const m = t.trim().match(/(\d+):(\d+):(\d+)[,.](\d+)/); return m ? ((+m[1] * 60 + +m[2]) * 60 + +m[3]) * 1000 + +m[4].padEnd(3, '0').slice(0, 3) : 0; };
  for (const block of text.replace(/\r/g, '').split(/\n\n+/)) {
    const lines = block.trim().split('\n');
    const i = lines.findIndex((l) => l.includes('-->'));
    if (i < 0) continue;
    const [a, b] = lines[i].split('-->');
    const content = lines.slice(i + 1).join('\n').replace(/<[^>]+>/g, '').trim();
    if (content) out.push({ start: toMs(a), end: toMs(b), text: content });
  }
  return out;
}

export function toSrt(clips) {
  const t = (ms) => { const h = Math.floor(ms / 3600000), m = Math.floor(ms / 60000) % 60, s = Math.floor(ms / 1000) % 60; return `${String(h).padStart(2, '0')}:${String(m).padStart(2, '0')}:${String(s).padStart(2, '0')},${String(ms % 1000).padStart(3, '0')}`; };
  return clips.map((c, i) => `${i + 1}\n${t(c.start_ms)} --> ${t(clipEnd(c))}\n${c.text.content}\n`).join('\n');
}
