import { api } from '../../lib/api.js';
import { clipEnd } from './model.js';

// Owns media elements for clips, keeps them in sync with the playhead and
// routes audio through Web Audio gain nodes (volume > 100%, fades, mute).
export class MediaPool {
  constructor(onFrame) {
    this.onFrame = onFrame;
    this.assets = new Map();
    this.els = new Map(); // clip id -> { el, kind, gain }
    this.images = new Map(); // asset uuid -> HTMLImageElement
    this.peaks = new Map();
    this.audioCtx = null;
  }

  register(asset) { this.assets.set(asset.uuid, asset); }

  async ensure(uuids) {
    const missing = [...new Set(uuids)].filter((u) => u && !this.assets.has(u));
    await Promise.all(missing.map(async (u) => {
      try { const { data } = await api('GET', `/api/v1/media/${u}`); this.register(data); } catch { this.assets.set(u, { uuid: u, missing: true }); }
    }));
  }

  ensureAudio() {
    if (!this.audioCtx) {
      const Ctx = window.AudioContext || window.webkitAudioContext;
      if (Ctx) this.audioCtx = new Ctx();
    }
    if (this.audioCtx?.state === 'suspended') this.audioCtx.resume();
    for (const rec of this.els.values()) this.connect(rec);
  }

  connect(rec) {
    if (!this.audioCtx || rec.gain || rec.kind === 'image') return;
    try {
      const src = this.audioCtx.createMediaElementSource(rec.el);
      rec.gain = this.audioCtx.createGain();
      src.connect(rec.gain).connect(this.audioCtx.destination);
    } catch { /* element already connected */ }
  }

  elementFor(clip) {
    const asset = this.assets.get(clip.asset);
    if (!asset || asset.missing) return null;
    if (clip.kind === 'image' || asset.kind === 'image') {
      let img = this.images.get(asset.uuid);
      if (!img) {
        img = new Image();
        img.onload = () => this.onFrame();
        img.src = asset.url;
        this.images.set(asset.uuid, img);
      }
      return { el: img, kind: 'image' };
    }
    let rec = this.els.get(clip.id);
    if (!rec || rec.asset !== asset.uuid) {
      if (rec) rec.el.pause();
      const el = document.createElement(clip.kind === 'audio' ? 'audio' : 'video');
      el.preload = 'auto';
      el.playsInline = true;
      el.src = clip.kind === 'audio' ? asset.url : asset.preview_url || asset.url;
      el.addEventListener('seeked', () => this.onFrame());
      el.addEventListener('loadeddata', () => this.onFrame());
      rec = { el, kind: clip.kind, asset: asset.uuid, gain: null };
      this.els.set(clip.id, rec);
      this.connect(rec);
    }
    return rec;
  }

  sourceTime(clip, t) { return (clip.in_ms + (t - clip.start_ms) * clip.speed) / 1000; }

  /** Returns a drawable for the clip at timeline time t (seeking when paused). */
  frameSource(clip, t) {
    const rec = this.elementFor(clip);
    if (!rec) return null;
    if (rec.kind === 'image') return { el: rec.el, w: rec.el.naturalWidth, h: rec.el.naturalHeight };
    const el = rec.el;
    if (el.paused && !el.seeking && el.readyState >= 1) {
      const target = this.sourceTime(clip, t);
      if (Math.abs(el.currentTime - target) > 0.02) el.currentTime = target;
    }
    return el.readyState >= 2 ? { el, w: el.videoWidth, h: el.videoHeight } : null;
  }

  sync(doc, t, playing) {
    const live = new Set();
    for (const c of doc.clips) {
      if (c.kind !== 'video' && c.kind !== 'audio') continue;
      const track = doc.tracks.find((x) => x.id === c.track_id);
      const active = t >= c.start_ms && t < clipEnd(c);
      const rec = active || playing ? this.elementFor(c) : this.els.get(c.id);
      if (!rec || rec.kind === 'image') continue;
      live.add(c.id);
      const el = rec.el;
      if (playing && active) {
        const local = t - c.start_ms;
        let g = c.muted || track?.muted ? 0 : c.volume * (track?.volume ?? 1);
        if (c.fade_in_ms > 0) g *= Math.min(1, local / c.fade_in_ms);
        if (c.fade_out_ms > 0) g *= Math.min(1, (c.duration_ms - local) / c.fade_out_ms);
        if (rec.gain) { rec.gain.gain.value = g; el.volume = 1; } else el.volume = Math.min(1, g);
        if (el.playbackRate !== c.speed) el.playbackRate = c.speed;
        const target = this.sourceTime(c, t);
        if (Math.abs(el.currentTime - target) > 0.25) el.currentTime = target;
        if (el.paused) el.play().catch(() => {});
      } else if (!el.paused) {
        el.pause();
      }
    }
    for (const [id, rec] of this.els) {
      if (!live.has(id) && !doc.clips.some((c) => c.id === id)) { rec.el.pause(); rec.el.removeAttribute('src'); this.els.delete(id); }
    }
  }

  pauseAll() { for (const rec of this.els.values()) rec.el.pause(); }

  async waveform(uuid) {
    if (this.peaks.has(uuid)) return this.peaks.get(uuid);
    const a = this.assets.get(uuid);
    if (!a?.waveform_url) return null;
    const p = fetch(a.waveform_url, { credentials: 'same-origin' }).then((r) => (r.ok ? r.json() : null)).catch(() => null);
    this.peaks.set(uuid, p);
    return p;
  }
}
