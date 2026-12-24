import { api } from './api.js';

// Uploads a File. Small files go in one request; large files use resumable
// chunked uploads (progress persisted server-side, retried per chunk).
export async function uploadFile(file, { folder = null, chunkSize = 5 * 1024 * 1024, onProgress = () => {}, source = 'upload' } = {}) {
  if (file.size <= chunkSize) {
    const fd = new FormData();
    fd.append('file', file);
    fd.append('source', source);
    if (folder) fd.append('folder', folder);
    return new Promise((resolve, reject) => {
      const xhr = new XMLHttpRequest();
      xhr.open('POST', '/api/v1/media');
      xhr.setRequestHeader('Accept', 'application/json');
      xhr.setRequestHeader('X-CSRF-Token', document.querySelector('meta[name="csrf-token"]').content);
      xhr.upload.onprogress = (e) => e.lengthComputable && onProgress(e.loaded / e.total);
      xhr.onload = () => {
        let body = null;
        try { body = JSON.parse(xhr.responseText); } catch {}
        if (xhr.status >= 200 && xhr.status < 300) resolve(body.data);
        else reject(new Error(body?.error?.message || 'Upload failed'));
      };
      xhr.onerror = () => reject(new Error('Network error during upload'));
      xhr.send(fd);
    });
  }
  const key = `upload:${file.name}:${file.size}:${file.lastModified}`;
  let session = null;
  const saved = localStorage.getItem(key);
  if (saved) {
    try { session = (await api('GET', `/api/v1/uploads/${saved}`)).data; } catch { session = null; }
    if (session && session.status !== 'uploading') session = null;
  }
  if (!session) {
    session = (await api('POST', '/api/v1/uploads', { name: file.name, size: file.size, folder })).data;
    localStorage.setItem(key, session.upload_id);
  }
  const done = new Set(session.received_chunks);
  for (let i = 0; i < session.total_chunks; i++) {
    if (done.has(i)) continue;
    const blob = file.slice(i * session.chunk_size, Math.min(file.size, (i + 1) * session.chunk_size));
    let attempt = 0;
    for (;;) {
      try {
        await api('PUT', `/api/v1/uploads/${session.upload_id}/chunks/${i}`, blob, { headers: { 'Content-Type': 'application/octet-stream' } });
        break;
      } catch (e) {
        if (++attempt >= 4 || (e.status && e.status < 500 && e.status !== 429)) throw e;
        await new Promise((r) => setTimeout(r, 1000 * 2 ** attempt));
      }
    }
    done.add(i);
    onProgress(done.size / session.total_chunks);
  }
  const res = await api('POST', `/api/v1/uploads/${session.upload_id}/complete`);
  localStorage.removeItem(key);
  return res.data;
}
