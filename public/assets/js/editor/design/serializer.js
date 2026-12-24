/* global fabric */
// Converts between the persisted viddeo.document element format and Fabric.js
// objects. The document format is the source of truth; Fabric is only the view.

export const uid = (p = 'el_') => p + Math.random().toString(36).slice(2, 10) + Date.now().toString(36).slice(-4);
export const mediaUrl = (asset, variant = 'file') => `/media/${asset}/${variant}`;

export const SHAPES = {
  triangle: 'M 50 0 L 100 100 L 0 100 Z',
  star: 'M50 0 L61 35 L98 35 L68 57 L79 91 L50 70 L21 91 L32 57 L2 35 L39 35 Z',
  heart: 'M50 90 C 20 70 0 50 0 28 C 0 10 14 0 28 0 C 40 0 47 8 50 16 C 53 8 60 0 72 0 C 86 0 100 10 100 28 C 100 50 80 70 50 90 Z',
  arrow: 'M0 35 L60 35 L60 10 L100 50 L60 90 L60 65 L0 65 Z',
  hexagon: 'M25 0 L75 0 L100 50 L75 100 L25 100 L0 50 Z',
  polygon: 'M50 0 L100 38 L81 100 L19 100 L0 38 Z',
};

export function toFabricFill(fill, w, h) {
  if (!fill || typeof fill === 'string') return fill ?? '#000000';
  const g = fill.gradient;
  const rad = ((g.angle ?? 90) - 90) * Math.PI / 180;
  const coords = g.type === 'radial'
    ? { x1: w / 2, y1: h / 2, r1: 0, x2: w / 2, y2: h / 2, r2: Math.max(w, h) / 2 }
    : { x1: w / 2 - Math.cos(rad) * w / 2, y1: h / 2 - Math.sin(rad) * h / 2, x2: w / 2 + Math.cos(rad) * w / 2, y2: h / 2 + Math.sin(rad) * h / 2 };
  return new fabric.Gradient({ type: g.type, coords, colorStops: g.stops.map((s) => ({ offset: s.offset, color: s.color })) });
}

function imageFilters(f = {}) {
  const out = [];
  const F = fabric.Image.filters;
  if (f.brightness) out.push(new F.Brightness({ brightness: f.brightness }));
  if (f.contrast !== undefined && f.contrast !== 1) out.push(new F.Contrast({ contrast: f.contrast - 1 }));
  if (f.saturation !== undefined && f.saturation !== 1) out.push(new F.Saturation({ saturation: f.saturation - 1 }));
  if (f.exposure) out.push(new F.Gamma({ gamma: [1 + f.exposure / 3, 1 + f.exposure / 3, 1 + f.exposure / 3] }));
  if (f.hue) out.push(new F.HueRotation({ rotation: f.hue / 180 }));
  if (f.blur) out.push(new F.Blur({ blur: Math.min(1, f.blur / 50) }));
  if (f.sharpen) out.push(new F.Convolute({ matrix: [0, -f.sharpen / 5, 0, -f.sharpen / 5, 1 + 4 * f.sharpen / 5, -f.sharpen / 5, 0, -f.sharpen / 5, 0] }));
  if (f.grayscale) out.push(new F.Grayscale());
  if (f.sepia) out.push(new F.Sepia());
  if (f.invert) out.push(new F.Invert());
  return out;
}

function maskClip(mask, w, h) {
  if (!mask || mask === 'none') return null;
  if (mask === 'circle') return new fabric.Ellipse({ rx: w / 2, ry: h / 2, originX: 'center', originY: 'center' });
  if (mask === 'rounded') return new fabric.Rect({ width: w, height: h, rx: Math.min(w, h) * 0.12, ry: Math.min(w, h) * 0.12, originX: 'center', originY: 'center' });
  const p = new fabric.Path(SHAPES[mask] || SHAPES.star);
  p.set({ scaleX: w / p.width, scaleY: h / p.height, originX: 'center', originY: 'center' });
  return p;
}

const common = (el) => ({
  left: el.x, top: el.y, angle: el.rotation || 0, scaleX: el.scaleX ?? 1, scaleY: el.scaleY ?? 1, flipX: !!el.flipX, flipY: !!el.flipY,
  opacity: el.opacity ?? 1, visible: !el.hidden, originX: 'left', originY: 'top',
  stroke: el.stroke?.width ? el.stroke.color : null, strokeWidth: el.stroke?.width || 0, strokeDashArray: el.stroke?.dash?.length ? el.stroke.dash : null,
  shadow: el.shadow ? new fabric.Shadow({ color: el.shadow.color, blur: el.shadow.blur, offsetX: el.shadow.offsetX, offsetY: el.shadow.offsetY }) : null,
  lockMovementX: !!el.locked, lockMovementY: !!el.locked, lockRotation: !!el.locked, lockScalingX: !!el.locked, lockScalingY: !!el.locked,
  hasControls: !el.locked, strokeUniform: true,
});

function attach(obj, el) {
  obj.data = { id: el.id || uid(), type: el.type, name: el.name || el.type, locked: !!el.locked, asset: el.asset, shape: el.shape, path: el.path, filters: el.filters, mask: el.mask, crop: el.crop, animation: el.animation, radius: el.radius, textTransform: el.text?.textTransform, fill: el.fill };
  return obj;
}

export async function elementToObject(el) {
  const c = common(el);
  switch (el.type) {
    case 'text': {
      const t = el.text || {};
      return attach(new fabric.Textbox(t.content ?? '', {
        ...c, width: el.width || 300, fontFamily: t.fontFamily || 'Inter', fontSize: t.fontSize || 48, fontWeight: t.fontWeight || '400',
        fontStyle: t.fontStyle || 'normal', underline: !!t.underline, linethrough: !!t.linethrough, textAlign: t.align || 'left',
        lineHeight: t.lineHeight || 1.2, charSpacing: (t.letterSpacing || 0) * 10, textBackgroundColor: t.background || '',
        fill: toFabricFill(el.fill ?? '#111111', el.width || 300, (t.fontSize || 48) * 1.2), splitByGrapheme: false,
      }), el);
    }
    case 'shape': {
      const w = el.width || 100, h = el.height || 100;
      let obj;
      if (el.shape === 'rect') obj = new fabric.Rect({ ...c, width: w, height: h, rx: el.radius || 0, ry: el.radius || 0 });
      else if (el.shape === 'circle' || el.shape === 'ellipse') obj = new fabric.Ellipse({ ...c, rx: w / 2, ry: h / 2 });
      else {
        obj = new fabric.Path(SHAPES[el.shape] || SHAPES.star, c);
        obj.set({ scaleX: (w / obj.width) * (el.scaleX ?? 1), scaleY: (h / obj.height) * (el.scaleY ?? 1) });
      }
      obj.set('fill', toFabricFill(el.fill ?? '#6d55fb', obj.width, obj.height));
      return attach(obj, el);
    }
    case 'line': {
      const [a = { x: 0, y: 0 }, b = { x: 200, y: 0 }] = el.points || [];
      return attach(new fabric.Line([a.x, a.y, b.x, b.y], { ...c, stroke: el.stroke?.color || '#111111', strokeWidth: el.stroke?.width || 4 }), el);
    }
    case 'icon': {
      const obj = new fabric.Path(el.path || SHAPES.star, { ...c, fill: typeof el.fill === 'string' ? el.fill : '#111111' });
      obj.set({ scaleX: ((el.width || 100) / obj.width) * (el.scaleX ?? 1), scaleY: ((el.height || 100) / obj.height) * (el.scaleY ?? 1) });
      return attach(obj, el);
    }
    case 'image':
    case 'svg':
    case 'video': {
      const url = mediaUrl(el.asset, el.type === 'video' ? 'thumbnail' : 'file');
      const img = await new Promise((resolve) => fabric.Image.fromURL(url, (i) => resolve(i), { crossOrigin: 'use-credentials' }));
      if (!img || !img.width) {
        const ph = new fabric.Rect({ ...c, width: el.width || 200, height: el.height || 200, fill: '#e5e7eb' });
        return attach(ph, { ...el, missing: true });
      }
      img.set(c);
      if (el.crop && el.crop.width) img.set({ cropX: el.crop.x, cropY: el.crop.y, width: el.crop.width, height: el.crop.height });
      else img.set({ width: el.width || img.width, height: el.height || img.height });
      img.filters = imageFilters(el.filters);
      if (img.filters.length) img.applyFilters();
      const clip = maskClip(el.mask, img.width, img.height);
      if (clip) img.clipPath = clip;
      return attach(img, el);
    }
    case 'group': {
      const children = await Promise.all((el.children || []).map(elementToObject));
      const g = new fabric.Group(children, { ...c });
      g.set({ left: el.x, top: el.y });
      return attach(g, el);
    }
    default:
      return null;
  }
}

function fillOut(obj) {
  const f = obj.fill;
  if (f && typeof f === 'object' && f.colorStops) return obj.data?.fill && typeof obj.data.fill === 'object' ? obj.data.fill : { gradient: { type: f.type, angle: 90, stops: f.colorStops.map((s) => ({ offset: s.offset, color: s.color })) } };
  return f || 'transparent';
}

export function objectToElement(obj) {
  const d = obj.data || {};
  const base = {
    id: d.id || uid(), type: d.type, name: d.name || d.type,
    x: round(obj.left), y: round(obj.top), width: round(obj.width), height: round(obj.height),
    rotation: round(obj.angle % 360), scaleX: round(obj.scaleX, 4), scaleY: round(obj.scaleY, 4), flipX: !!obj.flipX, flipY: !!obj.flipY,
    opacity: round(obj.opacity, 3), locked: !!d.locked, hidden: obj.visible === false,
  };
  if (obj.strokeWidth && obj.stroke && d.type !== 'line') base.stroke = { color: obj.stroke, width: obj.strokeWidth, dash: obj.strokeDashArray || [] };
  if (obj.shadow) base.shadow = { color: obj.shadow.color, blur: obj.shadow.blur, offsetX: obj.shadow.offsetX, offsetY: obj.shadow.offsetY };
  if (d.animation) base.animation = d.animation;
  switch (d.type) {
    case 'text':
      return { ...base, fill: fillOut(obj), text: {
        content: obj.text, fontFamily: obj.fontFamily, fontSize: obj.fontSize, fontWeight: String(obj.fontWeight), fontStyle: obj.fontStyle,
        underline: !!obj.underline, linethrough: !!obj.linethrough, align: obj.textAlign, lineHeight: obj.lineHeight,
        letterSpacing: (obj.charSpacing || 0) / 10, textTransform: d.textTransform || 'none', background: obj.textBackgroundColor || null,
      } };
    case 'shape': {
      const el = { ...base, shape: d.shape || 'rect', fill: fillOut(obj) };
      if (obj.type === 'rect') el.radius = obj.rx || 0;
      if (obj.type === 'ellipse') { el.width = obj.rx * 2; el.height = obj.ry * 2; }
      if (obj.type === 'path') { el.width = round(obj.width * obj.scaleX); el.height = round(obj.height * obj.scaleY); el.scaleX = 1; el.scaleY = 1; }
      return el;
    }
    case 'icon':
      return { ...base, path: d.path, fill: fillOut(obj), width: round(obj.width * obj.scaleX), height: round(obj.height * obj.scaleY), scaleX: 1, scaleY: 1 };
    case 'line':
      return { ...base, points: [{ x: obj.x1, y: obj.y1 }, { x: obj.x2, y: obj.y2 }], stroke: { color: obj.stroke, width: obj.strokeWidth, dash: obj.strokeDashArray || [] } };
    case 'image':
    case 'svg':
    case 'video': {
      const el = { ...base, asset: d.asset };
      if (obj.cropX || obj.cropY || (obj._element && (obj.width !== obj._element.naturalWidth || obj.height !== obj._element.naturalHeight))) el.crop = { x: round(obj.cropX || 0), y: round(obj.cropY || 0), width: round(obj.width), height: round(obj.height) };
      if (d.filters && Object.keys(d.filters).length) el.filters = d.filters;
      if (d.mask && d.mask !== 'none') el.mask = d.mask;
      return el;
    }
    case 'group': {
      const gs = fabric.util.qrDecompose(obj.calcTransformMatrix());
      const children = obj.getObjects().map((o) => {
        const m = o.calcTransformMatrix();
        const p = fabric.util.qrDecompose(m);
        const tl = fabric.util.transformPoint(new fabric.Point(-o.width / 2, -o.height / 2), m);
        const e = objectToElement(o);
        const sized = ['path', 'ellipse'].includes(o.type) && (e.type === 'shape' || e.type === 'icon');
        if (sized) { e.width = round(e.width * gs.scaleX); e.height = round(e.height * gs.scaleY); }
        return { ...e, x: round(tl.x), y: round(tl.y), rotation: round(p.angle % 360), scaleX: sized ? 1 : round(p.scaleX, 4), scaleY: sized ? 1 : round(p.scaleY, 4) };
      });
      return { ...base, children };
    }
    default:
      return null;
  }
}

export function round(n, p = 2) { const f = 10 ** p; return Math.round((n || 0) * f) / f; }

export function backgroundFill(bg, w, h) {
  if (!bg) return '#ffffff';
  if (bg.type === 'gradient' && bg.gradient) return toFabricFill({ gradient: bg.gradient }, w, h);
  return bg.color || '#ffffff';
}
