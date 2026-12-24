import { clipEnd, propAt } from './model.js';

// Canvas compositor for the preview. Draws the frame at time t from the same
// document the server renderer uses: tracks listed first are drawn on top.
export class Preview {
  constructor(canvas, media) {
    this.canvas = canvas;
    this.ctx = canvas.getContext('2d');
    this.media = media; // MediaPool
    this.scratch = document.createElement('canvas');
  }

  resize(doc) {
    const max = 1280;
    const s = Math.min(1, max / Math.max(doc.canvas.width, doc.canvas.height));
    this.scale = s;
    this.canvas.width = Math.round(doc.canvas.width * s);
    this.canvas.height = Math.round(doc.canvas.height * s);
  }

  draw(doc, t, selectedIds = new Set()) {
    const { ctx } = this;
    const W = this.canvas.width, H = this.canvas.height;
    ctx.save();
    ctx.globalAlpha = 1;
    ctx.filter = 'none';
    ctx.fillStyle = doc.canvas.background || '#000';
    ctx.fillRect(0, 0, W, H);
    const order = new Map(doc.tracks.map((tr, i) => [tr.id, i]));
    const visible = doc.clips
      .filter((c) => c.kind !== 'audio' && t >= c.start_ms && t < clipEnd(c))
      .filter((c) => { const tr = doc.tracks.find((x) => x.id === c.track_id); return tr && !tr.hidden; })
      .sort((a, b) => order.get(b.track_id) - order.get(a.track_id));
    for (const c of visible) this.drawClip(c, t, W, H, selectedIds.has(c.id));
    ctx.restore();
  }

  drawClip(c, t, W, H, selected) {
    const { ctx } = this;
    const local = t - c.start_ms;
    const tf = c.transform;
    let x = propAt(c, 'x', local, tf.x) * W;
    let y = propAt(c, 'y', local, tf.y) * H;
    let scale = propAt(c, 'scale', local, tf.scale);
    const rot = propAt(c, 'rotation', local, tf.rotation);
    let alpha = propAt(c, 'opacity', local, tf.opacity);
    let clipRect = null;

    // Fades / transitions / in-out animations.
    const applyEdge = (spec, progress, entering) => {
      if (!spec || spec.type === 'none' || progress >= 1) return;
      const p = Math.max(0, progress);
      const type = spec.type;
      if (/^slide/.test(type)) {
        const d = 1 - p;
        const dir = { slideleft: [1, 0], 'slide-left': [1, 0], slideright: [-1, 0], 'slide-right': [-1, 0], slideup: [0, 1], 'slide-up': [0, 1], slidedown: [0, -1], 'slide-down': [0, -1] }[type] || [0, 0];
        const sign = entering ? 1 : -1;
        x += dir[0] * d * W * sign; y += dir[1] * d * H * sign;
      } else if (/^wipe/.test(type)) {
        clipRect = { type, p };
      } else if (type === 'zoomin' || type === 'zoom-in' || type === 'pop') {
        scale *= 0.6 + 0.4 * p; alpha *= p;
      } else if (type === 'zoom-out') {
        scale *= 1.4 - 0.4 * p; alpha *= p;
      } else if (type === 'rise') {
        y += (1 - p) * H * 0.08; alpha *= p;
      } else if (type === 'spin') {
        alpha *= p;
      } else {
        alpha *= p;
      }
    };
    const tin = c.transition_in || c.animation?.in;
    const tout = c.transition_out || c.animation?.out;
    if (tin) applyEdge(tin, local / tin.duration_ms, true);
    if (tout) applyEdge(tout, (c.duration_ms - local) / tout.duration_ms, false);
    if (c.fade_in_ms > 0) alpha *= Math.min(1, local / c.fade_in_ms);
    if (c.fade_out_ms > 0) alpha *= Math.min(1, (c.duration_ms - local) / c.fade_out_ms);
    if (alpha <= 0.001) return;

    ctx.save();
    ctx.globalAlpha = Math.min(1, alpha);
    ctx.translate(x, y);
    ctx.rotate((rot * Math.PI) / 180);
    if (clipRect) {
      const { type, p } = clipRect;
      const bw = W * scale * 2, bh = H * scale * 2;
      ctx.beginPath();
      if (type === 'wipeleft') ctx.rect(bw / 2 - bw * p, -bh / 2, bw * p, bh);
      else if (type === 'wiperight') ctx.rect(-bw / 2, -bh / 2, bw * p, bh);
      else if (type === 'wipeup') ctx.rect(-bw / 2, bh / 2 - bh * p, bw, bh * p);
      else ctx.rect(-bw / 2, -bh / 2, bw, bh * p);
      ctx.clip();
    }
    ctx.filter = cssFilter(c.filters || {});
    let box = null;
    if (c.kind === 'video' || c.kind === 'image') {
      const src = this.media.frameSource(c, t);
      if (src && src.w && src.h) {
        const crop = c.crop || { left: 0, top: 0, right: 0, bottom: 0 };
        const sx = src.w * crop.left, sy = src.h * crop.top;
        const sw = src.w * (1 - crop.left - crop.right), sh = src.h * (1 - crop.top - crop.bottom);
        const fit = Math.min((W * scale) / sw, (H * scale) / sh);
        const dw = sw * fit, dh = sh * fit;
        let image = src.el;
        if (c.chroma?.enabled) image = this.chroma(src.el, sx, sy, sw, sh, dw, dh, c.chroma);
        if (image === src.el) ctx.drawImage(image, sx, sy, sw, sh, -dw / 2, -dh / 2, dw, dh);
        else ctx.drawImage(image, -dw / 2, -dh / 2, dw, dh);
        box = [dw, dh];
      } else {
        ctx.fillStyle = '#1f2937';
        ctx.fillRect((-W * scale) / 2, (-H * scale) / 2, W * scale, H * scale);
        box = [W * scale, H * scale];
      }
    } else if (c.kind === 'color' || c.kind === 'shape') {
      ctx.fillStyle = c.color || '#000';
      ctx.fillRect((-W * scale) / 2, (-H * scale) / 2, W * scale, H * scale);
      box = [W * scale, H * scale];
    } else if (c.kind === 'text') {
      box = this.drawText(c, local, W, H);
    }
    ctx.filter = 'none';
    if (selected && box) {
      ctx.globalAlpha = 1;
      ctx.strokeStyle = '#8b7bff';
      ctx.lineWidth = 2;
      ctx.setLineDash([6, 4]);
      ctx.strokeRect(-box[0] / 2, -box[1] / 2, box[0], box[1]);
    }
    ctx.restore();
  }

  drawText(c, local, W, H) {
    const { ctx } = this;
    const t = c.text || {};
    const sub = t.subtitle;
    const size = (sub ? H * 0.045 / this.scale : t.fontSize || 64) * this.scale;
    ctx.font = `${t.fontWeight || 700} ${size}px "${t.fontFamily || 'Inter'}", Inter, system-ui, sans-serif`;
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';
    let content = String(t.content || '');
    const anim = c.animation?.in;
    if (anim?.type === 'typewriter' && local < anim.duration_ms) content = content.slice(0, Math.ceil(content.length * (local / anim.duration_ms)));
    const lines = content.split('\n');
    const lh = size * 1.2;
    const widths = lines.map((l) => ctx.measureText(l).width);
    const bw = Math.max(...widths, 1), bh = lh * lines.length;
    if (sub) ctx.translate(-(c.transform.x - 0.5) * W, -(c.transform.y - 0.88) * H);
    if (t.background) {
      ctx.fillStyle = t.background;
      const pad = size * 0.3;
      ctx.fillRect(-bw / 2 - pad, -bh / 2 - pad, bw + pad * 2, bh + pad * 2);
    }
    lines.forEach((l, i) => {
      const ly = -bh / 2 + lh * (i + 0.5);
      const sw = sub ? Math.max(1, size / 12) : (t.strokeWidth || 0) * this.scale;
      if (sw > 0) { ctx.lineWidth = sw * 2; ctx.strokeStyle = sub ? 'rgba(0,0,0,.8)' : t.strokeColor || '#000'; ctx.lineJoin = 'round'; ctx.strokeText(l, 0, ly); }
      ctx.fillStyle = sub ? '#fff' : t.color || '#fff';
      ctx.fillText(l, 0, ly);
    });
    return [bw, bh];
  }

  chroma(el, sx, sy, sw, sh, dw, dh, ck) {
    const s = this.scratch;
    s.width = Math.max(1, Math.round(dw)); s.height = Math.max(1, Math.round(dh));
    const g = s.getContext('2d', { willReadFrequently: true });
    g.drawImage(el, sx, sy, sw, sh, 0, 0, s.width, s.height);
    const img = g.getImageData(0, 0, s.width, s.height);
    const d = img.data;
    const kr = parseInt(ck.color.slice(1, 3), 16), kg = parseInt(ck.color.slice(3, 5), 16), kb = parseInt(ck.color.slice(5, 7), 16);
    const sim = ck.similarity * 442, blend = Math.max(1, ck.blend * 442);
    for (let i = 0; i < d.length; i += 4) {
      const dist = Math.hypot(d[i] - kr, d[i + 1] - kg, d[i + 2] - kb);
      if (dist < sim) d[i + 3] = 0;
      else if (dist < sim + blend) d[i + 3] = Math.round(d[i + 3] * ((dist - sim) / blend));
    }
    g.putImageData(img, 0, 0);
    return s;
  }
}

export function cssFilter(f) {
  const parts = [];
  if (f.brightness) parts.push(`brightness(${1 + f.brightness})`);
  if (f.exposure) parts.push(`brightness(${2 ** (f.exposure / 2)})`);
  if (f.contrast !== undefined && f.contrast !== 1) parts.push(`contrast(${f.contrast})`);
  if (f.saturation !== undefined && f.saturation !== 1) parts.push(`saturate(${f.saturation})`);
  if (f.hue) parts.push(`hue-rotate(${f.hue}deg)`);
  if (f.blur) parts.push(`blur(${f.blur}px)`);
  if (f.grayscale) parts.push(`grayscale(${f.grayscale})`);
  if (f.sepia) parts.push(`sepia(${f.sepia})`);
  if (f.invert) parts.push(`invert(${f.invert})`);
  if (f.temperature) parts.push(`sepia(${Math.max(0, f.temperature) * 0.3}) hue-rotate(${f.temperature < 0 ? -f.temperature * 20 : 0}deg)`);
  return parts.length ? parts.join(' ') : 'none';
}
