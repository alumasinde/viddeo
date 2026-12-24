import { escapeHtml } from '../../lib/api.js';
import { accepts, clipEnd, overlaps } from './model.js';

const COLORS = { video: 'bg-indigo-600/80 border-indigo-400', image: 'bg-sky-600/80 border-sky-400', audio: 'bg-emerald-700/80 border-emerald-400', text: 'bg-amber-600/80 border-amber-400', color: 'bg-fuchsia-700/80 border-fuchsia-400', shape: 'bg-fuchsia-700/80 border-fuchsia-400' };
const LANE_H = 46;

// Multi-track timeline: ruler, track headers, clips with move/trim/drag-between-tracks, snapping and drop targets.
export class Timeline {
  constructor(ed) {
    this.ed = ed;
    this.heads = document.getElementById('track-heads');
    this.scroll = document.getElementById('tl-scroll');
    this.inner = document.getElementById('tl-inner');
    this.ruler = document.getElementById('ruler');
    this.lanes = document.getElementById('lanes');
    this.playhead = document.getElementById('playhead');
    this.pps = 80; // pixels per second
    this.scroll.addEventListener('scroll', () => { this.heads.scrollTop = this.scroll.scrollTop; });
    this.bindRuler();
    this.bindLanes();
    this.bindHeads();
  }

  x(ms) { return (ms / 1000) * this.pps; }
  ms(x) { return (x / this.pps) * 1000; }

  render() {
    const { doc } = this.ed;
    const total = Math.max(doc.duration_ms + 10000, 30000);
    const width = this.x(total);
    this.inner.style.width = `${width}px`;
    this.renderRuler(total);
    this.heads.innerHTML = '<div class="h-6 border-b border-white/10"></div>' + doc.tracks.map((t, i) => `
      <div class="flex items-center gap-1 border-b border-white/5 px-2 text-xs" style="height:${LANE_H}px" data-head="${t.id}">
        <span class="w-4 text-ink-500">${{ video: '▣', overlay: '◱', image: '▨', text: 'T', audio: '♪' }[t.kind] || '•'}</span>
        <span class="min-w-0 flex-1 truncate" data-act="rename" title="Double-click to rename">${escapeHtml(t.name)}</span>
        ${t.kind !== 'text' ? `<button class="ve-btn !px-1 ${t.muted ? 'text-red-400 line-through' : ''}" data-act="mute" title="Mute">M</button>` : ''}
        ${t.kind !== 'audio' ? `<button class="ve-btn !px-1 ${t.hidden ? 'text-ink-500' : ''}" data-act="hide" title="Show/hide">${t.hidden ? '◌' : '●'}</button>` : ''}
        <button class="ve-btn !px-1 ${t.locked ? 'text-amber-400' : 'text-ink-500'}" data-act="lock" title="Lock">${t.locked ? 'Locked' : 'L'}</button>
        <div class="flex flex-col leading-none"><button class="text-[9px] text-ink-500 hover:text-white" data-act="up" ${i === 0 ? 'disabled' : ''}>▲</button><button class="text-[9px] text-ink-500 hover:text-white" data-act="down" ${i === doc.tracks.length - 1 ? 'disabled' : ''}>▼</button></div>
        <button class="ve-btn !px-1 text-ink-500" data-act="remove" title="Delete track">✕</button>
      </div>`).join('');
    this.lanes.innerHTML = doc.tracks.map((t) => `<div class="relative border-b border-white/5 ${t.locked ? 'bg-white/[.02]' : ''}" style="height:${LANE_H}px" data-track="${t.id}">${
      doc.clips.filter((c) => c.track_id === t.id).map((c) => this.clipHtml(c, t)).join('')}</div>`).join('');
    for (const cv of this.lanes.querySelectorAll('canvas[data-wave]')) this.drawWave(cv);
    this.updatePlayhead();
  }

  clipHtml(c, track) {
    const a = c.asset ? this.ed.media.assets.get(c.asset) : null;
    const sel = this.ed.selected.has(c.id);
    const w = Math.max(4, this.x(c.duration_ms));
    const thumb = (c.kind === 'video' || c.kind === 'image') && a?.thumbnail_url ? `background-image:url('${a.thumbnail_url}');background-size:auto 100%;background-repeat:repeat-x;` : '';
    const label = c.kind === 'text' ? (c.text?.subtitle ? 'CC ' : 'T ') + c.text?.content : c.name;
    const badges = [c.speed !== 1 ? `${c.speed}×` : '', c.transition_in && c.transition_in.type !== 'none' ? '◀' : '', c.keyframes && Object.keys(c.keyframes).length ? '◆' : '', c.chroma?.enabled ? 'CK' : ''].filter(Boolean).join(' ');
    return `<div class="clip ${COLORS[c.kind] || COLORS.color} ${sel ? 'selected' : ''} ${track.locked ? 'opacity-60' : ''}" data-clip="${c.id}" style="left:${this.x(c.start_ms)}px;width:${w}px;${thumb}">
      ${c.kind === 'audio' || (c.kind === 'video' && a?.waveform_url) ? `<canvas data-wave="${c.id}" class="pointer-events-none absolute inset-x-0 bottom-0 h-1/2 w-full opacity-80" width="${Math.min(4000, Math.round(w))}" height="22"></canvas>` : ''}
      <div class="pointer-events-none relative truncate bg-black/30 px-1.5 leading-4">${escapeHtml(label || '')}${badges ? `<span class="ml-1 text-[10px] text-white/80">${badges}</span>` : ''}</div>
      ${c.fade_in_ms ? `<div class="pointer-events-none absolute left-0 top-0 h-full bg-gradient-to-r from-black/60" style="width:${this.x(c.fade_in_ms)}px"></div>` : ''}
      ${c.fade_out_ms ? `<div class="pointer-events-none absolute right-0 top-0 h-full bg-gradient-to-l from-black/60" style="width:${this.x(c.fade_out_ms)}px"></div>` : ''}
      <div class="handle left-0" data-handle="l"></div><div class="handle right-0" data-handle="r"></div>
    </div>`;
  }

  async drawWave(cv) {
    const c = this.ed.doc.clips.find((x) => x.id === cv.dataset.wave);
    if (!c) return;
    const data = await this.ed.media.waveform(c.asset);
    if (!data?.peaks?.length) return;
    const g = cv.getContext('2d');
    const pps = data.peaks_per_second || 50;
    g.clearRect(0, 0, cv.width, cv.height);
    g.fillStyle = 'rgba(255,255,255,.85)';
    for (let i = 0; i < cv.width; i++) {
      const srcMs = c.in_ms + (i / cv.width) * c.duration_ms * c.speed;
      const v = data.peaks[Math.floor((srcMs / 1000) * pps)] || 0;
      const h = Math.max(1, v * cv.height);
      g.fillRect(i, (cv.height - h) / 2, 1, h);
    }
  }

  renderRuler(total) {
    const step = [0.1, 0.25, 0.5, 1, 2, 5, 10, 30, 60].find((s) => s * this.pps >= 60) || 60;
    let html = '';
    for (let s = 0; s * 1000 <= total; s += step) {
      const label = s >= 60 ? `${Math.floor(s / 60)}:${String(Math.round(s % 60)).padStart(2, '0')}` : `${+s.toFixed(2)}s`;
      html += `<div class="pointer-events-none absolute top-0 h-full border-l border-white/20 pl-1 text-[10px] text-ink-400" style="left:${this.x(s * 1000)}px">${label}</div>`;
    }
    this.ruler.innerHTML = html;
  }

  updatePlayhead() {
    const px = this.x(this.ed.time);
    this.playhead.style.left = `${px}px`;
    if (this.ed.playing) {
      const { scrollLeft, clientWidth } = this.scroll;
      if (px > scrollLeft + clientWidth - 40) this.scroll.scrollLeft = px - 80;
    }
  }

  setZoom(pps) {
    const center = this.ms(this.scroll.scrollLeft + this.scroll.clientWidth / 2);
    this.pps = pps;
    this.render();
    this.scroll.scrollLeft = this.x(center) - this.scroll.clientWidth / 2;
  }

  pointerMs(e) {
    const r = this.inner.getBoundingClientRect();
    return Math.max(0, this.ms(e.clientX - r.left));
  }

  bindRuler() {
    this.ruler.addEventListener('pointerdown', (e) => {
      this.ruler.setPointerCapture(e.pointerId);
      this.ed.seek(this.pointerMs(e));
      const move = (ev) => this.ed.seek(this.pointerMs(ev));
      const up = () => { this.ruler.removeEventListener('pointermove', move); this.ruler.removeEventListener('pointerup', up); };
      this.ruler.addEventListener('pointermove', move);
      this.ruler.addEventListener('pointerup', up);
    });
  }

  snapPoints(ignore) {
    const pts = [0, this.ed.time];
    for (const c of this.ed.doc.clips) if (!ignore.has(c.id)) pts.push(c.start_ms, clipEnd(c));
    return pts;
  }

  snap(ms, pts) {
    if (!this.ed.snap) return ms;
    const th = this.ms(8);
    let best = ms, bd = th;
    for (const p of pts) { const d = Math.abs(p - ms); if (d < bd) { bd = d; best = p; } }
    return best;
  }

  bindLanes() {
    this.lanes.addEventListener('pointerdown', (e) => {
      const clipEl = e.target.closest('[data-clip]');
      if (!clipEl) {
        this.ed.select(null);
        this.ed.seek(this.pointerMs(e));
        return;
      }
      const clip = this.ed.doc.clips.find((c) => c.id === clipEl.dataset.clip);
      const track = this.ed.doc.tracks.find((t) => t.id === clip.track_id);
      this.ed.select(clip.id, e.shiftKey || e.metaKey || e.ctrlKey);
      if (track.locked || this.ed.readOnly) return;
      const mode = e.target.dataset.handle || 'move';
      const asset = clip.asset ? this.ed.media.assets.get(clip.asset) : null;
      const srcMax = (clip.kind === 'video' || clip.kind === 'audio') && asset?.duration_ms ? asset.duration_ms : Infinity;
      const orig = { ...clip };
      const x0 = e.clientX;
      const pts = this.snapPoints(new Set([clip.id]));
      let moved = false;
      clipEl.setPointerCapture(e.pointerId);
      const move = (ev) => {
        const dms = this.ms(ev.clientX - x0);
        if (!moved && Math.abs(ev.clientX - x0) < 3) return;
        moved = true;
        if (mode === 'move') {
          let s = Math.max(0, orig.start_ms + dms);
          const snapS = this.snap(s, pts), snapE = this.snap(s + orig.duration_ms, pts);
          s = snapS !== s ? snapS : snapE !== s + orig.duration_ms ? snapE - orig.duration_ms : s;
          clip.start_ms = Math.max(0, Math.round(s));
          const lane = document.elementFromPoint(ev.clientX, ev.clientY)?.closest('[data-track]');
          const target = lane && this.ed.doc.tracks.find((t) => t.id === lane.dataset.track);
          if (target && target.id !== clip.track_id && accepts(target, clip.kind) && !target.locked) {
            clip.track_id = target.id;
            lane.appendChild(clipEl);
          }
        } else if (mode === 'l') {
          let s = this.snap(orig.start_ms + dms, pts);
          const minS = Math.max(0, orig.start_ms - orig.in_ms / orig.speed);
          s = Math.min(Math.max(s, minS), clipEnd(orig) - 100);
          clip.start_ms = Math.round(s);
          clip.duration_ms = clipEnd(orig) - clip.start_ms;
          if (clip.kind === 'video' || clip.kind === 'audio') clip.in_ms = Math.max(0, Math.round(orig.in_ms + (clip.start_ms - orig.start_ms) * orig.speed));
        } else {
          let end = this.snap(clipEnd(orig) + dms, pts);
          const maxEnd = orig.start_ms + (srcMax - orig.in_ms) / orig.speed;
          end = Math.max(orig.start_ms + 100, Math.min(end, maxEnd));
          clip.duration_ms = Math.round(end - orig.start_ms);
        }
        clipEl.style.left = `${this.x(clip.start_ms)}px`;
        clipEl.style.width = `${Math.max(4, this.x(clip.duration_ms))}px`;
        this.ed.drawFrame();
      };
      const up = () => {
        clipEl.removeEventListener('pointermove', move);
        clipEl.removeEventListener('pointerup', up);
        if (!moved) return;
        if (overlaps(this.ed.doc, clip.track_id, clip.start_ms, clip.duration_ms, clip.id)) {
          Object.assign(clip, orig);
          this.ed.toast('Clips on the same track cannot overlap.');
          this.render();
          return;
        }
        this.ed.commit();
      };
      clipEl.addEventListener('pointermove', move);
      clipEl.addEventListener('pointerup', up);
    });
    this.lanes.addEventListener('dblclick', (e) => {
      if (!e.target.closest('[data-clip]')) return;
      this.ed.seek(this.pointerMs(e));
    });
    this.lanes.addEventListener('dragover', (e) => {
      if (e.dataTransfer.types.includes('application/x-viddeo-asset')) { e.preventDefault(); e.dataTransfer.dropEffect = 'copy'; }
    });
    this.lanes.addEventListener('drop', (e) => {
      const raw = e.dataTransfer.getData('application/x-viddeo-asset');
      if (!raw) return;
      e.preventDefault();
      const lane = e.target.closest('[data-track]');
      this.ed.addAssetClip(JSON.parse(raw), lane?.dataset.track || null, this.pointerMs(e));
    });
  }

  bindHeads() {
    this.heads.addEventListener('click', (e) => {
      const btn = e.target.closest('[data-act]');
      const head = e.target.closest('[data-head]');
      if (!btn || !head || btn.dataset.act === 'rename') return;
      this.ed.trackAction(head.dataset.head, btn.dataset.act);
    });
    this.heads.addEventListener('dblclick', (e) => {
      const head = e.target.closest('[data-head]');
      if (head && e.target.closest('[data-act="rename"]')) this.ed.trackAction(head.dataset.head, 'rename');
    });
  }
}
