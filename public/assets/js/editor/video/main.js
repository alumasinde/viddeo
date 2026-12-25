import { api, toast, confirmDialog, promptDialog, escapeHtml } from '../../lib/api.js';
import { uploadFile } from '../../lib/uploader.js';
import { History } from '../design/history.js';
import { Autosave } from '../design/autosave.js';
import { MediaPool } from './media.js';
import { Preview } from './preview.js';
import { Timeline } from './timeline.js';
import { accepts, clipEnd, fmtTime, freeStart, newClip, overlaps, parseSrt, propAt, recomputeDuration, toSrt, uid } from './model.js';

const boot = JSON.parse(document.getElementById('editor-boot').textContent);
const project = boot.project;
const $ = (s, r = document) => r.querySelector(s);

const FILTER_PRESETS = {
  None: {}, Vivid: { saturation: 1.5, contrast: 1.15 }, Mono: { grayscale: 1, contrast: 1.1 }, Warm: { temperature: 0.5, saturation: 1.1 },
  Cool: { temperature: -0.5 }, Vintage: { sepia: 0.5, contrast: 0.9, vignette: 0.4 }, Fade: { contrast: 0.8, brightness: 0.08, saturation: 0.8 },
  Dramatic: { contrast: 1.4, saturation: 0.8, vignette: 0.6 }, Noir: { grayscale: 1, contrast: 1.5, brightness: -0.08 },
};
const TEXT_PRESETS = [
  { label: 'Title', text: { content: 'Your title', fontSize: 120, fontWeight: '800', color: '#ffffff', strokeWidth: 0 }, y: 0.45 },
  { label: 'Subtitle', text: { content: 'Add a subtitle', fontSize: 64, fontWeight: '500', color: '#ffffff' }, y: 0.58 },
  { label: 'Lower third', text: { content: 'Name Surname\nRole', fontSize: 52, fontWeight: '700', color: '#ffffff', background: '#6d55fb' }, y: 0.82 },
  { label: 'Outline', text: { content: 'BOLD', fontSize: 150, fontWeight: '900', color: '#ffde59', strokeColor: '#000000', strokeWidth: 6 }, y: 0.5 },
  { label: 'Call to action', text: { content: 'Book now →', fontSize: 72, fontWeight: '800', color: '#111111', background: '#ffffff' }, y: 0.75 },
];
const TEXT_ANIMS = ['none', 'fade', 'slide-left', 'slide-right', 'slide-up', 'slide-down', 'zoom-in', 'zoom-out', 'pop', 'typewriter', 'rise'];

class VideoEditor {
  constructor() {
    this.doc = boot.document;
    this.readOnly = project.access === 'viewer';
    this.selected = new Set();
    this.time = 0;
    this.playing = false;
    this.snap = true;
    this.tab = 'media';
    this.library = [];
    this.media = new MediaPool(() => this.drawFrame());
    this.preview = new Preview($('#preview'), this.media);
    this.timeline = new Timeline(this);
    this.history = new History(150);
    this.autosave = new Autosave({
      uuid: project.uuid, revision: project.revision, getDocument: () => this.doc,
      onStatus: (s) => { $('#save-status').textContent = s; },
    });
  }

  async init() {
    this.preview.resize(this.doc);
    this.syncAspectSelect();
    await Promise.all([this.loadLibrary(), this.media.ensure(this.doc.clips.map((c) => c.asset))]);
    this.history.reset(JSON.stringify(this.doc));
    this.bind();
    this.showTab('media');
    this.renderAll();
    const rec = this.autosave.recovery();
    if (rec && !this.readOnly && JSON.stringify(rec.document) !== JSON.stringify(this.doc)
      && await confirmDialog(`Unsaved changes from ${new Date(rec.at).toLocaleString()} were found. Restore them?`, { confirmText: 'Restore' })) {
      this.doc = rec.document;
      await this.media.ensure(this.doc.clips.map((c) => c.asset));
      this.commit();
    } else {
      this.autosave.clearRecovery();
    }
    if (this.readOnly) document.querySelectorAll('[data-cmd]:not([data-cmd="play"]):not([data-cmd="start"]):not([data-cmd="end"]):not([data-cmd$="frame"])').forEach((b) => { b.disabled = true; });
  }

  toast(m, k) { toast(m, k); }
  get fps() { return this.doc.canvas.fps || 30; }
  clip(id) { return this.doc.clips.find((c) => c.id === id); }
  track(id) { return this.doc.tracks.find((t) => t.id === id); }
  insertCues(items) {
    let track = this.doc.tracks.find((t) => t.kind === 'text' && t.name.startsWith('Captions'));
    if (!track) { track = this.addTrack('text', false); track.name = 'Captions'; }
    let added = 0;
    for (const s of items) {
      const c = newClip('text', track.id, Math.round(s.start), { name: 'Caption', duration_ms: Math.max(100, Math.round(s.end - s.start)), text: { content: s.text, fontFamily: 'Inter', fontSize: 48, fontWeight: '700', color: '#ffffff', align: 'center', strokeColor: '#000000', strokeWidth: 0, background: null, subtitle: true } });
      c.transform.y = 0.88;
      if (!overlaps(this.doc, track.id, c.start_ms, c.duration_ms)) { this.doc.clips.push(c); added++; }
    }
    recomputeDuration(this.doc);
    this.commit();
    return added;
  }

  async scriptToCaptions() {
    const script = await promptDialog('Paste the voiceover script. Captions are timed from the playhead.', '');
    if (!script || script.trim().length < 3) return;
    try {
      const { data } = await api('POST', '/api/v1/ai/generate', { task: 'subtitles', prompt: script.trim(), project: project.uuid });
      const at = this.time;
      const n = this.insertCues(data.output.cues.map((c) => ({ start: at + c.start_s * 1000, end: at + c.end_s * 1000, text: c.text })));
      toast(`Added ${n} captions.`);
      this.showTab('captions');
    } catch (err) { toast(err.message, 'error'); }
  }

  async autoCaptions() {
    const clip = this.selectedClips().find((c) => (c.kind === 'video' || c.kind === 'audio') && c.asset);
    if (!clip) return toast('Select a video or audio clip on the timeline first.', 'error');
    try {
      let { data } = await api('POST', '/api/v1/ai/media', { kind: 'captions', media: clip.asset, project: project.uuid });
      toast('Transcribing… this can take a minute.');
      while (data.status === 'pending') {
        await new Promise((r) => setTimeout(r, 2500));
        ({ data } = await api('GET', `/api/v1/ai/requests/${data.uuid}`));
      }
      if (data.status !== 'completed') return toast('Transcription failed. Please try again.', 'error');
      const speed = clip.speed || 1;
      const end = clip.start_ms + clip.duration_ms;
      const items = data.output.cues.map((c) => ({ start: clip.start_ms + (c.start_s * 1000 - clip.in_ms) / speed, end: clip.start_ms + (c.end_s * 1000 - clip.in_ms) / speed, text: c.text }))
        .filter((c) => c.end > clip.start_ms && c.start < end).map((c) => ({ ...c, start: Math.max(clip.start_ms, c.start), end: Math.min(end, c.end) }));
      toast(`Added ${this.insertCues(items)} captions.`);
      this.showTab('captions');
    } catch (err) { toast(err.message, 'error'); }
  }

  selectedClips() { return this.doc.clips.filter((c) => this.selected.has(c.id)); }

  // ---- state ----------------------------------------------------------
  commit() {
    recomputeDuration(this.doc);
    if (this.history.push(JSON.stringify(this.doc)) && !this.readOnly) this.autosave.touch();
    this.renderAll();
  }

  restore(snap) {
    if (!snap) return;
    this.doc = JSON.parse(snap);
    for (const id of [...this.selected]) if (!this.clip(id)) this.selected.delete(id);
    this.preview.resize(this.doc);
    this.syncAspectSelect();
    this.autosave.touch();
    this.renderAll();
  }

  renderAll() {
    this.timeline.render();
    this.renderProps();
    if (this.tab === 'captions') this.showTab('captions');
    this.drawFrame();
    this.updateTimecode();
    $('[data-cmd="undo"]').disabled = !this.history.canUndo();
    $('[data-cmd="redo"]').disabled = !this.history.canRedo();
  }

  drawFrame() {
    cancelAnimationFrame(this.frameReq);
    this.frameReq = requestAnimationFrame(() => this.preview.draw(this.doc, this.time, this.playing ? new Set() : this.selected));
  }

  updateTimecode() {
    $('#timecode').textContent = `${fmtTime(this.time, this.fps)} / ${fmtTime(this.doc.duration_ms, this.fps)}`;
  }

  select(id, additive = false) {
    if (!additive) this.selected.clear();
    if (id) {
      if (additive && this.selected.has(id)) this.selected.delete(id);
      else this.selected.add(id);
    }
    this.timeline.lanes.querySelectorAll('[data-clip]').forEach((el) => el.classList.toggle('selected', this.selected.has(el.dataset.clip)));
    this.renderProps();
    this.drawFrame();
  }

  seek(ms) {
    this.time = Math.max(0, Math.min(Math.round(ms), Math.max(this.doc.duration_ms, 0) + 60000));
    if (this.playing) this.media.sync(this.doc, this.time, true);
    this.timeline.updatePlayhead();
    this.updateTimecode();
    this.drawFrame();
  }

  // ---- playback ---------------------------------------------------------
  togglePlay() {
    if (this.playing) return this.pause();
    if (this.doc.duration_ms <= 0) return;
    if (this.time >= this.doc.duration_ms) this.time = 0;
    this.media.ensureAudio();
    this.playing = true;
    $('#play-btn').textContent = '❚❚';
    let last = performance.now();
    const tick = (now) => {
      if (!this.playing) return;
      this.time += now - last;
      last = now;
      if (this.time >= this.doc.duration_ms) { this.time = this.doc.duration_ms; this.pause(); this.seek(this.time); return; }
      this.media.sync(this.doc, this.time, true);
      this.preview.draw(this.doc, this.time);
      this.timeline.updatePlayhead();
      this.updateTimecode();
      this.raf = requestAnimationFrame(tick);
    };
    this.raf = requestAnimationFrame(tick);
  }

  pause() {
    this.playing = false;
    cancelAnimationFrame(this.raf);
    this.media.pauseAll();
    $('#play-btn').textContent = '▶';
    this.drawFrame();
  }

  // ---- library ----------------------------------------------------------
  async loadLibrary() {
    try {
      const { data } = await api('GET', '/api/v1/media?per_page=100');
      this.library = data;
      data.forEach((a) => this.media.register(a));
    } catch (e) { toast(e.message, 'error'); }
    this.pollProcessing();
  }

  pollProcessing() {
    clearTimeout(this.pollTimer);
    if (!this.library.some((a) => a.status === 'processing' || a.status === 'pending')) return;
    this.pollTimer = setTimeout(async () => {
      for (const a of this.library.filter((x) => x.status === 'processing' || x.status === 'pending')) {
        try {
          const { data } = await api('GET', `/api/v1/media/${a.uuid}`);
          Object.assign(a, data);
          this.media.register(a);
          if (data.status === 'ready') { this.timeline.render(); this.drawFrame(); }
        } catch { /* retry next tick */ }
      }
      if (['media', 'audio'].includes(this.tab)) this.showTab(this.tab);
      this.pollProcessing();
    }, 2500);
  }

  async upload(files, source = 'upload') {
    for (const file of files) {
      const t = toast(`Uploading ${file.name}…`);
      try {
        const asset = await uploadFile(file, { chunkSize: boot.chunkSize, source });
        this.library.unshift(asset);
        this.media.register(asset);
        if (['media', 'audio'].includes(this.tab)) this.showTab(this.tab);
        this.pollProcessing();
        if (source === 'recording') return asset;
      } catch (e) { toast(`${file.name}: ${e.message}`, 'error'); }
      t?.remove?.();
    }
    return null;
  }

  addAssetClip(asset, trackId = null, atMs = null) {
    if (this.readOnly) return;
    if (asset.status && asset.status !== 'ready') { toast('This file is still processing.'); return; }
    this.media.register(asset);
    const kind = asset.kind === 'audio' ? 'audio' : asset.kind === 'image' ? 'image' : 'video';
    let track = trackId ? this.track(trackId) : null;
    if (!track || !accepts(track, kind) || track.locked) {
      track = this.doc.tracks.find((t) => accepts(t, kind) && !t.locked && (kind !== 'image' || t.kind === 'video'))
        || this.addTrack(kind === 'audio' ? 'audio' : 'video', false);
    }
    const dur = kind === 'image' ? 3000 : Math.max(100, asset.duration_ms || 3000);
    const at = atMs ?? (trackId ? this.time : this.doc.clips.filter((c) => c.track_id === track.id).reduce((m, c) => Math.max(m, clipEnd(c)), 0));
    const start = freeStart(this.doc, track.id, at, dur);
    const c = newClip(kind, track.id, start, { asset: asset.uuid, name: asset.name, duration_ms: dur });
    if (kind === 'audio') delete c.transform;
    this.doc.clips.push(c);
    this.selected = new Set([c.id]);
    this.commit();
  }

  addTrack(kind, doCommit = true) {
    const names = { video: 'Video', audio: 'Audio', text: 'Text', overlay: 'Overlay', image: 'Image' };
    const n = this.doc.tracks.filter((t) => t.kind === kind).length + 1;
    const t = { id: uid('trk_'), kind, name: `${names[kind]} ${n}`, muted: false, locked: false, hidden: false, volume: 1 };
    // Text/overlay tracks go on top, audio at the bottom, video above existing video tracks.
    if (kind === 'audio') this.doc.tracks.push(t);
    else if (kind === 'text' || kind === 'overlay') this.doc.tracks.unshift(t);
    else {
      const i = this.doc.tracks.findIndex((x) => x.kind === 'video' || x.kind === 'audio');
      this.doc.tracks.splice(i < 0 ? this.doc.tracks.length : i, 0, t);
    }
    if (doCommit) this.commit();
    return t;
  }

  addTextClip(preset, subtitle = false) {
    let track = this.doc.tracks.find((t) => t.kind === 'text' && !t.locked) || this.addTrack('text', false);
    const dur = subtitle ? 2000 : 3000;
    let start = this.time;
    if (overlaps(this.doc, track.id, start, dur)) {
      track = this.doc.tracks.find((t) => t.kind === 'text' && !t.locked && !overlaps(this.doc, t.id, start, dur)) || this.addTrack('text', false);
    }
    start = freeStart(this.doc, track.id, start, dur);
    const c = newClip('text', track.id, start, {
      name: subtitle ? 'Caption' : preset.label, duration_ms: dur,
      text: { fontFamily: 'Inter', align: 'center', strokeColor: '#000000', strokeWidth: 0, background: null, subtitle, ...(preset?.text || { content: 'Caption text' }) },
    });
    c.transform.y = preset?.y ?? 0.88;
    if (!subtitle) c.animation = { in: { type: 'fade', duration_ms: 400 } };
    this.doc.clips.push(c);
    this.selected = new Set([c.id]);
    this.commit();
    return c;
  }

  addColorClip(color) {
    const track = this.doc.tracks.find((t) => t.kind === 'video' && !t.locked) || this.addTrack('video', false);
    const start = freeStart(this.doc, track.id, this.time, 3000);
    const c = newClip('color', track.id, start, { name: 'Colour', color });
    this.doc.clips.push(c);
    this.selected = new Set([c.id]);
    this.commit();
  }

  trackAction(id, act) {
    const i = this.doc.tracks.findIndex((t) => t.id === id);
    const t = this.doc.tracks[i];
    if (!t || this.readOnly) return;
    if (act === 'mute') t.muted = !t.muted;
    else if (act === 'hide') t.hidden = !t.hidden;
    else if (act === 'lock') t.locked = !t.locked;
    else if (act === 'up' && i > 0) [this.doc.tracks[i - 1], this.doc.tracks[i]] = [t, this.doc.tracks[i - 1]];
    else if (act === 'down' && i < this.doc.tracks.length - 1) [this.doc.tracks[i + 1], this.doc.tracks[i]] = [t, this.doc.tracks[i + 1]];
    else if (act === 'rename') {
      promptDialog('Track name', t.name).then((name) => { if (name) { t.name = name.slice(0, 60); this.commit(); } });
      return;
    } else if (act === 'remove') {
      const n = this.doc.clips.filter((c) => c.track_id === id).length;
      confirmDialog(n ? `Delete "${t.name}" and its ${n} clip(s)?` : `Delete "${t.name}"?`, { confirmText: 'Delete', danger: true }).then((ok) => {
        if (!ok) return;
        this.doc.tracks.splice(i, 1);
        this.doc.clips = this.doc.clips.filter((c) => c.track_id !== id);
        this.commit();
      });
      return;
    }
    this.commit();
  }

  // ---- clip commands ------------------------------------------------------
  editable() { return this.selectedClips().filter((c) => !this.track(c.track_id)?.locked); }

  split() {
    const targets = this.editable().filter((c) => this.time > c.start_ms + 40 && this.time < clipEnd(c) - 40);
    const list = targets.length ? targets : this.doc.clips.filter((c) => !this.track(c.track_id)?.locked && this.selected.size === 0 && this.time > c.start_ms + 40 && this.time < clipEnd(c) - 40);
    if (!list.length) return toast('Place the playhead inside a clip to split it.');
    const fresh = [];
    for (const c of list) {
      const left = this.time - c.start_ms;
      const b = JSON.parse(JSON.stringify(c));
      b.id = uid('cl_');
      b.start_ms = this.time;
      b.duration_ms = c.duration_ms - left;
      if (c.kind === 'video' || c.kind === 'audio') b.in_ms = Math.round(c.in_ms + left * c.speed);
      c.duration_ms = left;
      delete c.transition_out; c.fade_out_ms = 0;
      delete b.transition_in; b.fade_in_ms = 0;
      if (c.keyframes) {
        b.keyframes = Object.fromEntries(Object.entries(c.keyframes).map(([k, f]) => [k, f.filter((x) => x.t >= left).map((x) => ({ ...x, t: x.t - left }))]));
        c.keyframes = Object.fromEntries(Object.entries(c.keyframes).map(([k, f]) => [k, f.filter((x) => x.t <= left)]));
      }
      this.doc.clips.push(b);
      fresh.push(b.id);
    }
    this.selected = new Set(fresh);
    this.commit();
  }

  trim(side) {
    for (const c of this.editable()) {
      if (this.time <= c.start_ms || this.time >= clipEnd(c)) continue;
      if (side === 'start') {
        const d = this.time - c.start_ms;
        if (c.kind === 'video' || c.kind === 'audio') c.in_ms = Math.round(c.in_ms + d * c.speed);
        c.start_ms = this.time;
        c.duration_ms -= d;
      } else c.duration_ms = this.time - c.start_ms;
    }
    this.commit();
  }

  duplicate() {
    const fresh = [];
    for (const c of this.editable()) {
      const d = JSON.parse(JSON.stringify(c));
      d.id = uid('cl_');
      d.start_ms = freeStart(this.doc, c.track_id, clipEnd(c), c.duration_ms);
      this.doc.clips.push(d);
      fresh.push(d.id);
    }
    if (fresh.length) { this.selected = new Set(fresh); this.commit(); }
  }

  merge() {
    const list = this.editable().sort((a, b) => a.start_ms - b.start_ms);
    if (list.length < 2) return toast('Select two or more adjacent clips on the same track (Shift+click).');
    const [first] = list;
    for (let i = 1; i < list.length; i++) {
      const p = list[i - 1], c = list[i];
      const contiguousSource = c.asset === first.asset && c.speed === first.speed && Math.abs(c.in_ms - (p.in_ms + p.duration_ms * p.speed)) < 50;
      if (c.track_id !== first.track_id || Math.abs(c.start_ms - clipEnd(p)) > 50 || c.kind !== first.kind || (c.asset && !contiguousSource)) {
        return toast('Only adjacent clips cut from the same source can be merged.');
      }
    }
    const last = list[list.length - 1];
    first.duration_ms = clipEnd(last) - first.start_ms;
    first.fade_out_ms = last.fade_out_ms;
    if (last.transition_out) first.transition_out = last.transition_out;
    this.doc.clips = this.doc.clips.filter((c) => !list.slice(1).includes(c));
    this.selected = new Set([first.id]);
    this.commit();
  }

  remove(ripple = false) {
    const list = this.editable();
    if (!list.length) return;
    for (const c of list) {
      this.doc.clips = this.doc.clips.filter((x) => x !== c);
      if (ripple) for (const o of this.doc.clips) if (o.track_id === c.track_id && o.start_ms >= clipEnd(c)) o.start_ms -= c.duration_ms;
    }
    this.selected.clear();
    this.commit();
  }

  // ---- left panel -----------------------------------------------------------
  showTab(tab) {
    this.tab = tab;
    document.querySelectorAll('.ve-tab').forEach((b) => b.classList.toggle('active', b.dataset.tab === tab));
    const p = $('#left-panel');
    const assetCard = (a) => `<div class="ve-card group relative" draggable="${a.status === 'ready'}" data-asset="${a.uuid}">
        <div class="flex aspect-video items-center justify-center bg-black/40">${a.thumbnail_url ? `<img src="${escapeHtml(a.thumbnail_url)}" class="h-full w-full object-cover" loading="lazy" alt="">` : `<span class="text-2xl text-ink-500">${a.kind === 'audio' ? '♪' : '▣'}</span>`}</div>
        <div class="truncate px-1.5 py-1 text-[11px]">${escapeHtml(a.name)}</div>
        ${a.duration_ms ? `<span class="absolute right-1 top-1 rounded bg-black/70 px-1 text-[10px]">${fmtTime(a.duration_ms).slice(0, 5)}</span>` : ''}
        ${a.status !== 'ready' ? `<span class="absolute left-1 top-1 rounded bg-amber-500 px-1 text-[10px] text-black">${escapeHtml(a.status)}</span>` : '<button class="absolute bottom-7 right-1 hidden rounded bg-brand-600 px-1.5 text-xs group-hover:block" data-add>+ Add</button>'}
      </div>`;
    const uploadBtn = (accept, label) => `<label class="mb-3 flex cursor-pointer items-center justify-center rounded-lg border border-dashed border-white/20 py-3 text-xs text-ink-300 hover:border-brand-500">${label}<input type="file" multiple hidden accept="${accept}" data-upload></label>`;
    if (tab === 'media') {
      const items = this.library.filter((a) => a.kind === 'video' || a.kind === 'image');
      p.innerHTML = `<h3 class="mb-2 text-sm font-semibold">Media</h3>${uploadBtn('video/*,image/*', 'Upload video or images')}
        <p class="mb-2 text-[11px] text-ink-400">Drag onto the timeline, or hover and click Add to place at the end of a video track.</p>
        <div class="grid grid-cols-2 gap-2">${items.map(assetCard).join('') || '<p class="col-span-2 text-xs text-ink-500">No media yet.</p>'}</div>
        <h3 class="mb-2 mt-4 text-sm font-semibold">Solid colours</h3><div class="flex flex-wrap gap-2">${['#000000', '#ffffff', '#6d55fb', '#ef4444', '#f59e0b', '#10b981', '#0ea5e9', '#111827'].map((c) => `<button class="h-8 w-8 rounded border border-white/20" style="background:${c}" data-color="${c}"></button>`).join('')}</div>`;
    } else if (tab === 'audio') {
      const items = this.library.filter((a) => a.kind === 'audio');
      p.innerHTML = `<h3 class="mb-2 text-sm font-semibold">Audio</h3>${uploadBtn('audio/*', 'Upload music or sound effects')}
        <p class="mb-2 text-[11px] text-ink-400">Only use audio you own or have a licence for.</p>
        <div class="space-y-1">${items.map((a) => `<div class="ve-card group flex items-center gap-2 p-2" draggable="${a.status === 'ready'}" data-asset="${a.uuid}"><span class="text-ink-400">♪</span><span class="min-w-0 flex-1 truncate text-xs">${escapeHtml(a.name)}</span><span class="text-[10px] text-ink-400">${a.status === 'ready' ? fmtTime(a.duration_ms || 0).slice(0, 5) : escapeHtml(a.status)}</span>${a.status === 'ready' ? '<button class="rounded bg-brand-600 px-1.5 text-xs" data-add>+</button>' : ''}</div>`).join('') || '<p class="text-xs text-ink-500">No audio yet.</p>'}</div>
        <button class="mt-4 w-full rounded-lg bg-red-600/80 py-2 text-xs hover:bg-red-600" data-cmd="record">● Record voiceover at playhead</button>`;
    } else if (tab === 'text') {
      p.innerHTML = `<h3 class="mb-2 text-sm font-semibold">Text</h3><div class="space-y-2">${TEXT_PRESETS.map((t, i) => `<button class="ve-card block w-full px-3 py-3 text-left" data-text="${i}"><span style="font-weight:${t.text.fontWeight};${t.text.background ? `background:${t.text.background};padding:0 4px;` : ''}color:${t.text.color}" class="text-base">${escapeHtml(t.label)}</span></button>`).join('')}</div>
        <h3 class="mb-2 mt-4 text-sm font-semibold">Text animations</h3><p class="text-[11px] text-ink-400">Select a text clip, then pick its entrance animation in the properties panel.</p>`;
    } else if (tab === 'effects') {
      p.innerHTML = `<h3 class="mb-2 text-sm font-semibold">Filters</h3><p class="mb-2 text-[11px] text-ink-400">Applies to the selected clips.</p>
        <div class="grid grid-cols-3 gap-2">${Object.keys(FILTER_PRESETS).map((k) => `<button class="ve-card px-1 py-3 text-xs" data-preset="${k}">${k}</button>`).join('')}</div>
        <h3 class="mb-2 mt-4 text-sm font-semibold">Effects</h3><div class="space-y-2 text-xs">
        <button class="ve-card block w-full px-3 py-2 text-left" data-effect="pip">Picture-in-picture (move to overlay, 35% size)</button>
        <button class="ve-card block w-full px-3 py-2 text-left" data-effect="chroma">Green screen (chroma key)</button>
        <button class="ve-card block w-full px-3 py-2 text-left" data-effect="kenburns">Ken Burns zoom (keyframes)</button>
        <button class="ve-card block w-full px-3 py-2 text-left" data-effect="fade">Fade in + out (0.5 s)</button>
        <button class="ve-card block w-full px-3 py-2 text-left" data-effect="bgremove">Background removal</button></div>`;
    } else if (tab === 'transitions') {
      p.innerHTML = `<h3 class="mb-2 text-sm font-semibold">Transitions</h3><p class="mb-2 text-[11px] text-ink-400">Click to apply as the selected clip's entrance; Shift+click for its exit.</p>
        <div class="grid grid-cols-2 gap-2">${boot.transitions.map((t) => `<button class="ve-card px-2 py-3 text-xs" data-transition="${t}">${t}</button>`).join('')}</div>`;
    } else if (tab === 'captions') {
      const subs = this.doc.clips.filter((c) => c.kind === 'text' && c.text?.subtitle).sort((a, b) => a.start_ms - b.start_ms);
      p.innerHTML = `<h3 class="mb-2 text-sm font-semibold">Captions</h3>
        <div class="mb-3 grid grid-cols-2 gap-2 text-xs"><button class="ve-card py-2" data-caption="add">+ Caption at playhead</button><label class="ve-card cursor-pointer py-2 text-center">Import .srt<input type="file" accept=".srt,.vtt" hidden data-srt></label>
        <button class="ve-card py-2" data-caption="export" ${subs.length ? '' : 'disabled'}>Download .srt</button>${boot.ai ? '<button class="ve-card py-2" data-caption="auto" title="Transcribe the selected video or audio clip">Auto-captions</button><button class="ve-card col-span-2 py-2" data-caption="script">✦ Captions from a script (AI)</button>' : ''}</div>
        <div class="space-y-2">${subs.map((c) => `<div class="rounded-lg border border-white/10 p-2 ${this.selected.has(c.id) ? 'border-brand-500' : ''}" data-sub="${c.id}">
          <div class="mb-1 flex gap-1 text-[11px]"><input class="ve-input w-20" type="number" step="0.1" min="0" value="${(c.start_ms / 1000).toFixed(2)}" data-sf="start"><span class="py-1">→</span><input class="ve-input w-20" type="number" step="0.1" min="0" value="${(clipEnd(c) / 1000).toFixed(2)}" data-sf="end"><button class="ml-auto text-ink-500 hover:text-red-400" data-sf="del">✕</button></div>
          <textarea class="ve-input w-full" rows="2" data-sf="text">${escapeHtml(c.text.content)}</textarea></div>`).join('') || '<p class="text-xs text-ink-500">No captions yet.</p>'}</div>`;
    }
  }

  bindPanel() {
    const p = $('#left-panel');
    p.addEventListener('change', async (e) => {
      if (e.target.matches('[data-upload]')) { await this.upload([...e.target.files]); e.target.value = ''; }
      if (e.target.matches('[data-srt]')) {
        const items = parseSrt(await e.target.files[0].text());
        if (!items.length) return toast('No captions found in that file.', 'error');
        this.insertCues(items);
        toast(`Imported ${items.length} captions.`);
      }
      const sub = e.target.closest('[data-sub]');
      if (sub) {
        const c = this.clip(sub.dataset.sub);
        const f = e.target.dataset.sf;
        if (f === 'text') c.text.content = e.target.value;
        if (f === 'start') { const end = clipEnd(c); c.start_ms = Math.max(0, Math.min(end - 100, Math.round(e.target.value * 1000))); c.duration_ms = end - c.start_ms; }
        if (f === 'end') c.duration_ms = Math.max(100, Math.round(e.target.value * 1000) - c.start_ms);
        this.commit();
      }
    });
    p.addEventListener('click', async (e) => {
      const card = e.target.closest('[data-asset]');
      if (card && e.target.closest('[data-add]')) return this.addAssetClip(this.library.find((a) => a.uuid === card.dataset.asset));
      if (e.target.closest('[data-color]')) return this.addColorClip(e.target.closest('[data-color]').dataset.color);
      const tp = e.target.closest('[data-text]');
      if (tp) return this.addTextClip(TEXT_PRESETS[+tp.dataset.text]);
      const pr = e.target.closest('[data-preset]');
      if (pr) {
        const list = this.editable().filter((c) => c.kind !== 'audio');
        if (!list.length) return toast('Select a clip first.');
        list.forEach((c) => { c.filters = { ...FILTER_PRESETS[pr.dataset.preset], preset: pr.dataset.preset }; });
        return this.commit();
      }
      const tr = e.target.closest('[data-transition]');
      if (tr) {
        const list = this.editable().filter((c) => c.kind !== 'audio');
        if (!list.length) return toast('Select a clip first.');
        list.forEach((c) => { c[e.shiftKey ? 'transition_out' : 'transition_in'] = { type: tr.dataset.transition, duration_ms: Math.min(1000, Math.round(c.duration_ms / 3)) }; });
        toast(`${tr.dataset.transition} applied to ${e.shiftKey ? 'exit' : 'entrance'}.`);
        return this.commit();
      }
      const ef = e.target.closest('[data-effect]');
      if (ef) return this.applyEffect(ef.dataset.effect);
      const cap = e.target.closest('[data-caption]');
      if (cap?.dataset.caption === 'add') { this.addTextClip(null, true); return; }
      if (cap?.dataset.caption === 'export') {
        const subs = this.doc.clips.filter((c) => c.kind === 'text' && c.text?.subtitle).sort((a, b) => a.start_ms - b.start_ms);
        const a = document.createElement('a');
        a.href = URL.createObjectURL(new Blob([toSrt(subs)], { type: 'application/x-subrip' }));
        a.download = `${$('#project-title').value || 'captions'}.srt`;
        a.click();
        return;
      }
      if (cap?.dataset.caption === 'auto') return this.autoCaptions();
      if (cap?.dataset.caption === 'script') return this.scriptToCaptions();
      if (e.target.closest('[data-sf="del"]')) {
        const id = e.target.closest('[data-sub]').dataset.sub;
        this.doc.clips = this.doc.clips.filter((c) => c.id !== id);
        this.commit();
      }
      const sub = e.target.closest('[data-sub]');
      if (sub && !e.target.closest('[data-sf]')) { const c = this.clip(sub.dataset.sub); this.select(c.id); this.seek(c.start_ms); }
    });
    p.addEventListener('dragstart', (e) => {
      const card = e.target.closest('[data-asset]');
      if (!card) return;
      const a = this.library.find((x) => x.uuid === card.dataset.asset);
      e.dataTransfer.setData('application/x-viddeo-asset', JSON.stringify(a));
      e.dataTransfer.effectAllowed = 'copy';
    });
  }

  applyEffect(kind) {
    const list = this.editable().filter((c) => c.kind !== 'audio');
    if (kind === 'bgremove') return toast('Background removal needs an AI provider. An administrator can connect one under AI providers.');
    if (!list.length) return toast('Select a clip first.');
    for (const c of list) {
      if (kind === 'pip') {
        let ov = this.doc.tracks.find((t) => t.kind === 'overlay' && !overlaps(this.doc, t.id, c.start_ms, c.duration_ms, c.id));
        if (!ov) ov = this.addTrack('overlay', false);
        c.track_id = ov.id;
        Object.assign(c.transform, { scale: 0.35, x: 0.78, y: 0.22 });
      } else if (kind === 'chroma') c.chroma = { enabled: true, color: '#00ff00', similarity: 0.3, blend: 0.1 };
      else if (kind === 'kenburns') c.keyframes = { ...(c.keyframes || {}), scale: [{ t: 0, v: 1, ease: 'linear' }, { t: c.duration_ms, v: 1.2, ease: 'linear' }] };
      else if (kind === 'fade') { c.fade_in_ms = 500; c.fade_out_ms = 500; }
    }
    this.commit();
  }

  // ---- properties -----------------------------------------------------------
  renderProps() {
    const p = $('#props');
    const list = this.selectedClips();
    if (list.length !== 1) {
      p.innerHTML = list.length > 1
        ? `<p class="text-ink-300">${list.length} clips selected.</p><p class="mt-2 text-xs text-ink-500">Use Merge, Duplicate, Delete, or apply filters and transitions to all of them.</p>`
        : `<h3 class="font-semibold">Project</h3>
          <label class="ve-label">Canvas</label><p class="text-xs text-ink-300">${this.doc.canvas.width} × ${this.doc.canvas.height} · ${this.fps} fps</p>
          <label class="ve-label">Background</label><input type="color" class="h-8 w-full rounded bg-transparent" value="${escapeHtml(this.doc.canvas.background || '#000000')}" data-doc="background">
          <label class="ve-label">Frame rate</label><select class="ve-input w-full" data-doc="fps">${[24, 25, 30, 50, 60].map((f) => `<option ${f === +this.fps ? 'selected' : ''}>${f}</option>`).join('')}</select>
          <label class="ve-label">Duration</label><p class="text-xs text-ink-300">${fmtTime(this.doc.duration_ms, this.fps)}</p>
          <p class="mt-6 text-xs text-ink-500">Select a clip on the timeline to edit it. Shortcuts: Space play, S split, Del delete, Ctrl+D duplicate, ←/→ frame step, Ctrl+Z undo.</p>`;
      return;
    }
    const c = list[0];
    const local = Math.max(0, Math.min(c.duration_ms, this.time - c.start_ms));
    const num = (label, key, val, { min, max, step = 1, unit = '' } = {}) => `<label class="block"><span class="text-[11px] text-ink-400">${label}${unit ? ` (${unit})` : ''}</span><input type="number" class="ve-input w-full" data-k="${key}" value="${val}" ${min !== undefined ? `min="${min}"` : ''} ${max !== undefined ? `max="${max}"` : ''} step="${step}"></label>`;
    const range = (label, key, val, min, max, step) => `<label class="block"><span class="flex justify-between text-[11px] text-ink-400">${label}<span>${(+val).toFixed(2)}</span></span><input type="range" class="w-full" data-k="${key}" value="${val}" min="${min}" max="${max}" step="${step}"></label>`;
    const f = c.filters || {};
    const visual = c.kind !== 'audio';
    const hasAudio = c.kind === 'audio' || c.kind === 'video';
    const tf = c.transform || {};
    const kfProps = ['x', 'y', 'scale', 'rotation', 'opacity'];
    const trSel = (key) => `<select class="ve-input w-full" data-k="${key}.type">${boot.transitions.map((t) => `<option ${c[key]?.type === t ? 'selected' : ''}>${t}</option>`).join('')}</select>`;
    p.innerHTML = `
      <div class="flex items-center gap-2"><input class="ve-input flex-1 font-medium" data-k="name" value="${escapeHtml(c.name || '')}"><span class="rounded bg-white/10 px-1.5 text-[10px] uppercase">${c.kind}</span></div>
      <label class="ve-label">Timing</label>
      <div class="grid grid-cols-2 gap-2">${num('Start', 'start_s', (c.start_ms / 1000).toFixed(2), { min: 0, step: 0.01, unit: 's' })}${num('Duration', 'duration_s', (c.duration_ms / 1000).toFixed(2), { min: 0.1, step: 0.01, unit: 's' })}
      ${c.kind === 'video' || c.kind === 'audio' ? num('Source in', 'in_s', (c.in_ms / 1000).toFixed(2), { min: 0, step: 0.01, unit: 's' }) + num('Speed', 'speed', c.speed, { min: 0.25, max: 4, step: 0.05, unit: '×' }) : ''}</div>
      ${c.kind === 'text' ? `<label class="ve-label">Text</label><textarea class="ve-input w-full" rows="3" data-k="text.content">${escapeHtml(c.text.content)}</textarea>
        <div class="mt-2 grid grid-cols-2 gap-2">${num('Size', 'text.fontSize', c.text.fontSize, { min: 4, max: 1000 })}
        <label class="block"><span class="text-[11px] text-ink-400">Weight</span><select class="ve-input w-full" data-k="text.fontWeight">${[300, 400, 500, 600, 700, 800, 900].map((w) => `<option ${+c.text.fontWeight === w ? 'selected' : ''}>${w}</option>`).join('')}</select></label>
        <label class="block"><span class="text-[11px] text-ink-400">Colour</span><input type="color" class="h-7 w-full bg-transparent" data-k="text.color" value="${c.text.color}"></label>
        <label class="block"><span class="text-[11px] text-ink-400">Outline</span><input type="color" class="h-7 w-full bg-transparent" data-k="text.strokeColor" value="${c.text.strokeColor || '#000000'}"></label>
        ${num('Outline width', 'text.strokeWidth', c.text.strokeWidth || 0, { min: 0, max: 50 })}
        <label class="block"><span class="text-[11px] text-ink-400">Box</span><div class="flex gap-1"><input type="color" class="h-7 flex-1 bg-transparent" data-k="text.background" value="${c.text.background || '#000000'}"><button class="ve-btn" data-act="nobox">${c.text.background ? 'None' : '—'}</button></div></label></div>
        <label class="mt-2 flex items-center gap-2 text-xs"><input type="checkbox" data-k="text.subtitle" ${c.text.subtitle ? 'checked' : ''}> Subtitle (burned in at the bottom)</label>
        <label class="ve-label">Animation</label><div class="grid grid-cols-2 gap-2"><label class="block"><span class="text-[11px] text-ink-400">In</span><select class="ve-input w-full" data-k="animation.in.type">${TEXT_ANIMS.map((a) => `<option ${c.animation?.in?.type === a ? 'selected' : ''}>${a}</option>`).join('')}</select></label>
        <label class="block"><span class="text-[11px] text-ink-400">Out</span><select class="ve-input w-full" data-k="animation.out.type">${TEXT_ANIMS.filter((a) => a !== 'typewriter').map((a) => `<option ${c.animation?.out?.type === a ? 'selected' : ''}>${a}</option>`).join('')}</select></label></div>` : ''}
      ${c.kind === 'color' || c.kind === 'shape' ? `<label class="ve-label">Colour</label><input type="color" class="h-8 w-full bg-transparent" data-k="color" value="${c.color}">` : ''}
      ${visual ? `<label class="ve-label">Transform</label><div class="grid grid-cols-2 gap-2">
        ${num('X', 'transform.x', Math.round(propAt(c, 'x', local, tf.x) * 1000) / 10, { step: 0.5, unit: '%' })}${num('Y', 'transform.y', Math.round(propAt(c, 'y', local, tf.y) * 1000) / 10, { step: 0.5, unit: '%' })}
        ${num('Scale', 'transform.scale', Math.round(propAt(c, 'scale', local, tf.scale) * 100), { min: 1, max: 2000, unit: '%' })}${num('Rotation', 'transform.rotation', Math.round(propAt(c, 'rotation', local, tf.rotation)), { min: -360, max: 360, unit: '°' })}
        ${num('Opacity', 'transform.opacity', Math.round(propAt(c, 'opacity', local, tf.opacity) * 100), { min: 0, max: 100, unit: '%' })}
        <div class="flex items-end"><button class="ve-btn w-full border border-white/10" data-act="center">Centre</button></div></div>
        <label class="ve-label">Keyframes</label><div class="text-[11px] text-ink-400">Changing X/Y/Scale/Rotation/Opacity while a property has keyframes adds a keyframe at the playhead.</div>
        <div class="mt-1 flex flex-wrap gap-1">${kfProps.map((k) => `<button class="ve-btn border border-white/10 ${c.keyframes?.[k]?.length ? 'text-brand-300' : ''}" data-kf="${k}">◆ ${k}${c.keyframes?.[k]?.length ? ` (${c.keyframes[k].length})` : ''}</button>`).join('')}</div>
        ${c.keyframes && Object.keys(c.keyframes).length ? '<button class="ve-btn mt-1 text-red-400" data-act="clear-kf">Clear all keyframes</button>' : ''}` : ''}
      ${c.kind === 'video' || c.kind === 'image' ? `<label class="ve-label">Crop</label><div class="grid grid-cols-4 gap-1">${['left', 'top', 'right', 'bottom'].map((s) => num(s[0].toUpperCase() + s.slice(1), `crop.${s}`, Math.round((c.crop?.[s] || 0) * 100), { min: 0, max: 95, unit: '%' })).join('')}</div>` : ''}
      ${visual && c.kind !== 'text' ? `<label class="ve-label">Colour correction</label><div class="space-y-1">
        ${range('Brightness', 'filters.brightness', f.brightness ?? 0, -1, 1, 0.01)}${range('Contrast', 'filters.contrast', f.contrast ?? 1, 0, 3, 0.01)}
        ${range('Saturation', 'filters.saturation', f.saturation ?? 1, 0, 3, 0.01)}${range('Exposure', 'filters.exposure', f.exposure ?? 0, -3, 3, 0.05)}
        ${range('Temperature', 'filters.temperature', f.temperature ?? 0, -1, 1, 0.01)}${range('Hue', 'filters.hue', f.hue ?? 0, -180, 180, 1)}
        ${range('Blur', 'filters.blur', f.blur ?? 0, 0, 20, 0.5)}${range('Sharpen', 'filters.sharpen', f.sharpen ?? 0, 0, 5, 0.1)}${range('Vignette', 'filters.vignette', f.vignette ?? 0, 0, 1, 0.01)}
        <button class="ve-btn" data-act="reset-filters">Reset</button></div>
        <label class="ve-label">Chroma key</label><label class="flex items-center gap-2 text-xs"><input type="checkbox" data-k="chroma.enabled" ${c.chroma?.enabled ? 'checked' : ''}> Remove colour</label>
        ${c.chroma?.enabled ? `<div class="mt-1 grid grid-cols-3 gap-2"><input type="color" class="h-7 w-full bg-transparent" data-k="chroma.color" value="${c.chroma.color}">${num('Similarity', 'chroma.similarity', c.chroma.similarity, { min: 0.01, max: 1, step: 0.01 })}${num('Blend', 'chroma.blend', c.chroma.blend, { min: 0, max: 1, step: 0.01 })}</div>` : ''}` : ''}
      ${visual ? `<label class="ve-label">Transitions</label><div class="grid grid-cols-2 gap-2"><label class="block"><span class="text-[11px] text-ink-400">In</span>${trSel('transition_in')}</label><label class="block"><span class="text-[11px] text-ink-400">Out</span>${trSel('transition_out')}</label>
        ${num('In length', 'transition_in.duration_ms', c.transition_in?.duration_ms ?? 500, { min: 100, max: 5000, step: 50, unit: 'ms' })}${num('Out length', 'transition_out.duration_ms', c.transition_out?.duration_ms ?? 500, { min: 100, max: 5000, step: 50, unit: 'ms' })}</div>` : ''}
      ${hasAudio ? `<label class="ve-label">Audio</label>${range('Volume', 'volume', c.volume, 0, 2, 0.01)}<label class="mt-1 flex items-center gap-2 text-xs"><input type="checkbox" data-k="muted" ${c.muted ? 'checked' : ''}> Mute clip</label>` : ''}
      <label class="ve-label">Fades</label><div class="grid grid-cols-2 gap-2">${num('Fade in', 'fade_in_ms', c.fade_in_ms, { min: 0, max: 60000, step: 100, unit: 'ms' })}${num('Fade out', 'fade_out_ms', c.fade_out_ms, { min: 0, max: 60000, step: 100, unit: 'ms' })}</div>
      ${c.kind === 'video' || c.kind === 'image' ? '<button class="ve-btn mt-3 w-full border border-white/10" data-act="bgremove">Remove background…</button>' : ''}`;
  }

  bindProps() {
    const p = $('#props');
    const apply = (e, final) => {
      const el = e.target;
      if (el.dataset.doc) {
        if (el.dataset.doc === 'background') this.doc.canvas.background = el.value;
        if (el.dataset.doc === 'fps') this.doc.canvas.fps = +el.value;
        return final ? this.commit() : this.drawFrame();
      }
      const key = el.dataset.k;
      const c = this.selectedClips()[0];
      if (!key || !c || this.track(c.track_id)?.locked || this.readOnly) return;
      const v = el.type === 'checkbox' ? el.checked : el.type === 'number' || el.type === 'range' ? parseFloat(el.value) : el.value;
      if (el.type === 'number' && Number.isNaN(v)) return;
      const local = Math.max(0, Math.min(c.duration_ms, this.time - c.start_ms));
      if (key === 'start_s') {
        const s = Math.max(0, Math.round(v * 1000));
        if (overlaps(this.doc, c.track_id, s, c.duration_ms, c.id)) { toast('That would overlap another clip.'); return this.renderProps(); }
        c.start_ms = s;
      } else if (key === 'duration_s') {
        let d = Math.max(100, Math.round(v * 1000));
        const a = this.media.assets.get(c.asset);
        if ((c.kind === 'video' || c.kind === 'audio') && a?.duration_ms) d = Math.min(d, Math.floor((a.duration_ms - c.in_ms) / c.speed));
        if (overlaps(this.doc, c.track_id, c.start_ms, d, c.id)) { toast('That would overlap another clip.'); return this.renderProps(); }
        c.duration_ms = d;
      } else if (key === 'in_s') {
        const a = this.media.assets.get(c.asset);
        c.in_ms = Math.max(0, Math.min(Math.round(v * 1000), (a?.duration_ms || Infinity) - 100));
        if (a?.duration_ms) c.duration_ms = Math.max(100, Math.min(c.duration_ms, Math.floor((a.duration_ms - c.in_ms) / c.speed)));
      } else if (key === 'speed') {
        const s = Math.max(0.25, Math.min(4, v));
        const nd = Math.max(100, Math.round((c.duration_ms * c.speed) / s));
        if (overlaps(this.doc, c.track_id, c.start_ms, nd, c.id)) { toast('Not enough room after this clip for a slower speed.'); return this.renderProps(); }
        c.duration_ms = nd;
        c.speed = s;
      } else if (key.startsWith('transform.')) {
        const prop = key.split('.')[1];
        const val = prop === 'x' || prop === 'y' ? v / 100 : prop === 'scale' || prop === 'opacity' ? v / 100 : v;
        if (c.keyframes?.[prop]?.length) this.setKeyframe(c, prop, local, val);
        else c.transform[prop] = val;
      } else if (key.startsWith('crop.')) {
        c.crop = { left: 0, top: 0, right: 0, bottom: 0, ...(c.crop || {}), [key.split('.')[1]]: Math.min(0.95, Math.max(0, v / 100)) };
      } else if (key === 'text.fontWeight') c.text.fontWeight = String(v);
      else if (key.startsWith('animation.')) {
        const [, side] = key.split('.');
        c.animation = { ...(c.animation || {}), [side]: { type: v, duration_ms: c.animation?.[side]?.duration_ms || 500 } };
      } else if (key.startsWith('transition_')) {
        const [k, sub] = key.split('.');
        c[k] = { type: c[k]?.type || 'none', duration_ms: c[k]?.duration_ms || 500, [sub]: v };
      } else {
        const path = key.split('.');
        let o = c;
        for (const k of path.slice(0, -1)) o = o[k] ??= {};
        o[path.at(-1)] = v;
        if (key === 'chroma.enabled' && v) c.chroma = { color: '#00ff00', similarity: 0.3, blend: 0.1, ...c.chroma };
      }
      if (final) this.commit(); else { this.drawFrame(); this.timeline.render(); }
      if (final && (key === 'chroma.enabled' || key === 'text.subtitle')) this.renderProps();
    };
    p.addEventListener('input', (e) => { if (e.target.type === 'range' || e.target.type === 'color') apply(e, false); });
    p.addEventListener('change', (e) => apply(e, true));
    p.addEventListener('click', (e) => {
      const c = this.selectedClips()[0];
      if (!c || this.readOnly) return;
      const act = e.target.closest('[data-act]')?.dataset.act;
      const kf = e.target.closest('[data-kf]')?.dataset.kf;
      const local = Math.max(0, Math.min(c.duration_ms, this.time - c.start_ms));
      if (kf) {
        c.keyframes ??= {};
        const base = propAt(c, kf, local, c.transform[kf]);
        if (c.keyframes[kf]?.some((k) => Math.abs(k.t - local) < 20)) {
          c.keyframes[kf] = c.keyframes[kf].filter((k) => Math.abs(k.t - local) >= 20);
          toast(`Removed ${kf} keyframe.`);
        } else { this.setKeyframe(c, kf, local, base); toast(`Added ${kf} keyframe at ${fmtTime(local, this.fps)}.`); }
        if (!c.keyframes[kf].length) delete c.keyframes[kf];
      } else if (act === 'center') { c.transform.x = 0.5; c.transform.y = 0.5; delete c.keyframes?.x; delete c.keyframes?.y; }
      else if (act === 'clear-kf') delete c.keyframes;
      else if (act === 'reset-filters') c.filters = {};
      else if (act === 'nobox') c.text.background = null;
      else if (act === 'bgremove') return this.applyEffect('bgremove');
      else return;
      this.commit();
    });
  }

  setKeyframe(c, prop, t, v) {
    c.keyframes ??= {};
    const list = (c.keyframes[prop] ??= []).filter((k) => Math.abs(k.t - t) >= 20);
    list.push({ t: Math.round(t), v, ease: 'ease-in-out' });
    list.sort((a, b) => a.t - b.t);
    c.keyframes[prop] = list;
  }

  // ---- dialogs --------------------------------------------------------------
  modal(html) {
    const root = $('#ve-modal-root');
    root.innerHTML = `<div class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4" data-close><div class="ve w-full max-w-md rounded-xl border border-white/10 bg-ink-900 p-5 text-sm text-ink-100 shadow-2xl">${html}</div></div>`;
    root.firstElementChild.addEventListener('click', (e) => { if (e.target.dataset.close !== undefined || e.target.closest('[data-dismiss]')) this.closeModal(); });
    return root.firstElementChild;
  }

  closeModal() { clearTimeout(this.exportPoll); $('#ve-modal-root').innerHTML = ''; }

  async exportDialog() {
    if (!this.doc.clips.length) return toast('Add clips to the timeline before exporting.');
    const m = this.modal(`<h3 class="text-base font-semibold">Export video</h3>
      <div class="mt-4 grid grid-cols-2 gap-3">
        <label class="block"><span class="ve-label !mt-0">Format</span><select class="ve-input w-full" name="format"><option value="mp4">MP4 (H.264)</option><option value="webm">WebM (VP9)</option></select></label>
        <label class="block"><span class="ve-label !mt-0">Resolution</span><select class="ve-input w-full" name="resolution"><option value="480">480p</option><option value="720" selected>720p</option><option value="1080">1080p</option><option value="1440">1440p</option><option value="2160">4K</option></select></label>
        <label class="block"><span class="ve-label !mt-0">Frame rate</span><select class="ve-input w-full" name="fps">${[24, 25, 30, 50, 60].map((f) => `<option ${f === +this.fps ? 'selected' : ''}>${f}</option>`).join('')}</select></label>
        <label class="block"><span class="ve-label !mt-0">Quality</span><select class="ve-input w-full" name="quality"><option value="draft">Draft (fast)</option><option value="standard" selected>Standard</option><option value="high">High</option></select></label>
      </div>
      <p class="mt-3 text-xs text-ink-400">${this.doc.canvas.width}×${this.doc.canvas.height} · ${fmtTime(this.doc.duration_ms, this.fps)}. Rendering runs in the background; you can keep editing.</p>
      <div id="export-status" class="mt-3"></div>
      <div class="mt-5 flex justify-end gap-2"><button class="ve-btn" data-dismiss>Close</button><button class="rounded-md bg-brand-600 px-3 py-1.5 font-medium text-white" data-go>Start export</button></div>`);
    m.querySelector('[data-go]').addEventListener('click', async (e) => {
      e.target.disabled = true;
      const val = (n) => m.querySelector(`[name="${n}"]`).value;
      try {
        await this.autosave.flush(false, true);
        const { data } = await api('POST', `/api/v1/projects/${project.uuid}/exports`, { format: val('format'), resolution: +val('resolution'), fps: +val('fps'), quality: val('quality') });
        this.trackExport(m, data);
      } catch (err) {
        e.target.disabled = false;
        m.querySelector('#export-status').innerHTML = `<p class="text-xs text-red-400">${escapeHtml(err.message)}</p>`;
      }
    });
  }

  trackExport(m, x) {
    const box = m.querySelector('#export-status');
    if (!box) return;
    const label = x.status === 'completed' ? 'Done' : x.status === 'failed' ? 'Failed' : x.status === 'queued' ? 'Queued' : `${x.stage || 'Rendering'} ${x.progress}%`;
    box.innerHTML = `<div class="flex items-center justify-between text-xs"><span>${escapeHtml(label)}</span>${x.status === 'completed' ? `<a class="rounded bg-emerald-600 px-2 py-1 text-white" href="${x.download_url}">Download</a>` : ''}${['queued', 'processing'].includes(x.status) ? '<button class="ve-btn" data-cancel>Cancel</button>' : ''}</div>
      <div class="mt-2 h-1.5 overflow-hidden rounded-full bg-white/10"><div class="h-full bg-brand-500 transition-all" style="width:${x.status === 'completed' ? 100 : x.progress}%"></div></div>
      ${x.error ? `<p class="mt-1 text-xs text-red-400">${escapeHtml(x.error)}</p>` : ''}${x.status === 'completed' ? '<p class="mt-2 text-xs text-ink-400">Also available on the <a class="underline" href="/exports">Exports</a> page.</p>' : ''}`;
    box.querySelector('[data-cancel]')?.addEventListener('click', async () => { await api('POST', `/api/v1/exports/${x.uuid}/cancel`); this.closeModal(); toast('Export cancelled.'); });
    if (['queued', 'processing'].includes(x.status)) {
      this.exportPoll = setTimeout(async () => {
        try { const { data } = await api('GET', `/api/v1/exports/${x.uuid}`); this.trackExport(m, data); } catch { this.trackExport(m, x); }
      }, 1500);
    }
  }

  async historyDialog() {
    const m = this.modal('<h3 class="text-base font-semibold">Version history</h3><div class="mt-3 max-h-80 space-y-1 overflow-y-auto" data-list><p class="text-xs text-ink-400">Loading…</p></div><div class="mt-4 text-right"><button class="ve-btn" data-dismiss>Close</button></div>');
    try {
      const { data } = await api('GET', `/api/v1/projects/${project.uuid}/versions`);
      m.querySelector('[data-list]').innerHTML = data.map((v) => `<div class="flex items-center justify-between rounded-lg border border-white/10 px-3 py-2"><div><p class="text-xs font-medium">${escapeHtml(v.label || `Revision ${v.revision}`)}</p><p class="text-[11px] text-ink-400">${escapeHtml(v.created_at)} UTC</p></div><button class="ve-btn border border-white/10" data-v="${v.id}">Restore</button></div>`).join('') || '<p class="text-xs text-ink-400">No saved versions yet. Press Save to create one.</p>';
      m.querySelector('[data-list]').addEventListener('click', async (e) => {
        const id = e.target.closest('[data-v]')?.dataset.v;
        if (!id || !await confirmDialog('Restore this version? Your current state is kept as a new version.', { confirmText: 'Restore' })) return;
        await this.autosave.flush(false, true, 'Before restore');
        await api('POST', `/api/v1/projects/${project.uuid}/versions/${id}/restore`);
        this.autosave.dirty = false;
        this.autosave.clearRecovery();
        location.reload();
      });
    } catch (err) { m.querySelector('[data-list]').innerHTML = `<p class="text-xs text-red-400">${escapeHtml(err.message)}</p>`; }
  }

  // ---- voiceover --------------------------------------------------------------
  async toggleRecord() {
    if (this.recorder) { this.recorder.stop(); return; }
    if (!navigator.mediaDevices?.getUserMedia || !window.MediaRecorder) return toast('Recording is not supported in this browser.', 'error');
    let stream;
    try { stream = await navigator.mediaDevices.getUserMedia({ audio: true }); } catch { return toast('Microphone access was denied.', 'error'); }
    const chunks = [];
    const startAt = this.time;
    const startedAt = performance.now();
    this.recorder = new MediaRecorder(stream);
    this.recorder.ondataavailable = (e) => e.data.size && chunks.push(e.data);
    this.recorder.onstop = async () => {
      stream.getTracks().forEach((t) => t.stop());
      this.recorder = null;
      document.querySelectorAll('[data-cmd="record"]').forEach((b) => b.classList.remove('animate-pulse', 'text-red-400'));
      const dur = Math.round(performance.now() - startedAt);
      if (this.playing) this.pause();
      const file = new File(chunks, `Voiceover ${new Date().toLocaleTimeString()}.webm`, { type: this.recorder?.mimeType || 'audio/webm' });
      const asset = await this.upload([file], 'recording');
      if (!asset) return;
      let track = this.doc.tracks.find((t) => t.kind === 'audio' && t.name.startsWith('Voiceover') && !overlaps(this.doc, t.id, startAt, dur));
      if (!track) { track = this.addTrack('audio', false); track.name = 'Voiceover'; }
      const c = newClip('audio', track.id, freeStart(this.doc, track.id, startAt, dur), { asset: asset.uuid, name: 'Voiceover', duration_ms: dur });
      delete c.transform;
      this.doc.clips.push(c);
      this.commit();
      toast('Voiceover added. It will play once processing finishes.');
    };
    this.recorder.start();
    document.querySelectorAll('[data-cmd="record"]').forEach((b) => b.classList.add('animate-pulse', 'text-red-400'));
    toast('Recording… click Voiceover again to stop.');
    if (!this.playing && this.doc.duration_ms > this.time) this.togglePlay();
  }

  // ---- canvas aspect -----------------------------------------------------------
  syncAspectSelect() {
    const v = `${this.doc.canvas.width}x${this.doc.canvas.height}`;
    const sel = $('#aspect');
    if (![...sel.options].some((o) => o.value === v)) sel.insertAdjacentHTML('afterbegin', `<option value="${v}">${this.doc.canvas.width}×${this.doc.canvas.height}</option>`);
    sel.value = v;
  }

  async setAspect(value) {
    let [w, h] = value.split('x').map(Number);
    if (value === 'custom') {
      const r = await promptDialog('Custom size (width × height in px)', `${this.doc.canvas.width}x${this.doc.canvas.height}`);
      const m = r?.match(/^(\d{2,4})\s*[x×]\s*(\d{2,4})$/);
      if (!m) return this.syncAspectSelect();
      [w, h] = [+m[1], +m[2]];
    }
    this.doc.canvas.width = Math.min(8192, Math.max(16, w - (w % 2)));
    this.doc.canvas.height = Math.min(8192, Math.max(16, h - (h % 2)));
    this.preview.resize(this.doc);
    this.syncAspectSelect();
    this.commit();
  }

  // ---- wiring --------------------------------------------------------------------
  run(cmd, el) {
    const frame = 1000 / this.fps;
    switch (cmd) {
      case 'undo': this.restore(this.history.undo()); break;
      case 'redo': this.restore(this.history.redo()); break;
      case 'save': this.autosave.flush(false, true).then(() => toast('Saved.')); break;
      case 'export': this.exportDialog(); break;
      case 'history': this.historyDialog(); break;
      case 'play': this.togglePlay(); break;
      case 'start': this.pause(); this.seek(0); break;
      case 'end': this.pause(); this.seek(this.doc.duration_ms); break;
      case 'prev-frame': this.pause(); this.seek(Math.round((Math.round(this.time / frame) - 1) * frame)); break;
      case 'next-frame': this.pause(); this.seek(Math.round((Math.round(this.time / frame) + 1) * frame)); break;
      case 'split': this.split(); break;
      case 'trim-start': this.trim('start'); break;
      case 'trim-end': this.trim('end'); break;
      case 'duplicate': this.duplicate(); break;
      case 'merge': this.merge(); break;
      case 'delete': this.remove(false); break;
      case 'ripple-delete': this.remove(true); break;
      case 'add-track': this.addTrack(el.dataset.kind); break;
      case 'record': this.toggleRecord(); break;
      default:
    }
  }

  bind() {
    document.addEventListener('click', (e) => {
      const b = e.target.closest('[data-cmd]');
      if (b && !b.disabled) this.run(b.dataset.cmd, b);
      const tab = e.target.closest('[data-tab]');
      if (tab) this.showTab(tab.dataset.tab);
    });
    this.bindPanel();
    this.bindProps();
    $('#snap').addEventListener('change', (e) => { this.snap = e.target.checked; });
    $('#tl-zoom').addEventListener('input', (e) => this.timeline.setZoom(+e.target.value));
    $('#aspect').addEventListener('change', (e) => this.setAspect(e.target.value));
    $('#project-title').addEventListener('change', async (e) => {
      try { await api('PATCH', `/api/v1/projects/${project.uuid}`, { title: e.target.value.trim() || 'Untitled video' }); document.title = `${e.target.value} · Viddeo`; } catch (err) { toast(err.message, 'error'); }
    });
    this.timeline.scroll.addEventListener('wheel', (e) => {
      if (!e.ctrlKey && !e.metaKey) return;
      e.preventDefault();
      const z = Math.max(10, Math.min(400, this.timeline.pps * (e.deltaY < 0 ? 1.15 : 0.87)));
      $('#tl-zoom').value = z;
      this.timeline.setZoom(z);
    }, { passive: false });
    window.addEventListener('keydown', (e) => {
      if (e.target.closest('input, textarea, select, [contenteditable]')) return;
      const mod = e.ctrlKey || e.metaKey;
      const k = e.key.toLowerCase();
      const map = {
        ' ': 'play', s: mod ? 'save' : 'split', q: 'trim-start', w: 'trim-end', delete: e.shiftKey ? 'ripple-delete' : 'delete', backspace: e.shiftKey ? 'ripple-delete' : 'delete',
        arrowleft: 'prev-frame', arrowright: 'next-frame', home: 'start', end: 'end', d: mod ? 'duplicate' : null, z: mod ? (e.shiftKey ? 'redo' : 'undo') : null, y: mod ? 'redo' : null, m: mod ? null : 'merge',
      };
      if (k === 'a' && mod) { e.preventDefault(); this.selected = new Set(this.doc.clips.map((c) => c.id)); this.renderAll(); return; }
      if (k === 'escape') { this.select(null); return; }
      const cmd = map[k];
      if (!cmd || (this.readOnly && !['play', 'prev-frame', 'next-frame', 'start', 'end'].includes(cmd))) return;
      e.preventDefault();
      if (e.shiftKey && (k === 'arrowleft' || k === 'arrowright')) { this.pause(); this.seek(this.time + (k === 'arrowleft' ? -1000 : 1000)); return; }
      this.run(cmd);
    });
    new ResizeObserver(() => this.drawFrame()).observe($('#preview-wrap'));
  }
}

const editor = new VideoEditor();
window.viddeoEditorContext = () => ({ time_ms: Math.round(editor.time) });
window.viddeoEditorGoto = ({ time_ms }) => { if (time_ms !== undefined) editor.seek?.(time_ms); };
window.videoEditor = editor;
editor.init();
