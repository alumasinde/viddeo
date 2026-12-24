# Architecture

## Overview

```
Browser (ES modules, Fabric.js, Web Audio, <video>)
   │  JSON REST /api/v1  +  server-rendered pages
   ▼
public/index.php → Kernel → middleware → Router → Controller → Services → MySQL (PDO)
                                                         │                  ▲
                                                         ▼                  │
                                                     Storage disks      jobs table
                                              (local / S3-compatible)       │
                                                         ▲                  ▼
                                                 workers: queue:work (media, render, default)
                                                         └── FFmpeg / FFprobe (proc_open, argv arrays)
```

- **No heavy framework.** `app/Core` provides a DI container with autowiring, configuration, a router with groups and middleware, a request/response abstraction, database-backed sessions, PHP views with layouts, and centralized error handling.
- **Services own the business rules.** Controllers only validate input and call services. All permission and entitlement checks happen in the services.
- **Configurable business data.** Plans, features, limits, template categories, social formats, AI providers, settings and feature flags live in database tables, so admins can change them without touching code.
- **Long work runs in queues.** Media probing, thumbnails and proxies, waveforms, renders and cleanup all run as jobs in a database queue. The queue uses `SKIP LOCKED` and supports priority, exponential backoff, cancellation, heartbeats and stale-job recovery.

## Database

Seven migrations cover these areas:

| Migration | Tables |
|---|---|
| 0001 identity | roles, permissions, role_permissions, users, user_sessions, user_tokens, api_tokens, rate_limits |
| 0002 workspaces/billing | workspaces, workspace_members, workspace_invitations, subscription_plans, features, plan_features, subscriptions, payments |
| 0003 media | media_folders, media_assets, media_metadata, upload_sessions, fonts, audio_assets |
| 0004 templates/branding | template_categories, templates, template_versions, brand_kits, brand_assets |
| 0005 projects | projects, project_pages, project_versions, project_assets, project_collaborators, shared_links, project_comments, favourites, activities |
| 0006 jobs/exports | jobs, exports, rendering_jobs, rendering_logs |
| 0007 platform | ai_providers, ai_requests, usage_records, notifications, audit_logs, system_settings, feature_flags, support_tickets(+messages), abuse_reports, social_platforms, saved_captions, content_calendar_entries |

- Large files are never stored in MySQL. Rows point to storage disk paths.
- Editor documents are stored in JSON columns (`projects.document`, `project_versions.document`, `template_versions.document`).
- `projects.revision` provides optimistic concurrency for saves.

## Editor document format (`viddeo.document`, schema v1)

There is one format for both editors. `type` is `design` or `video`.

```jsonc
{
  "schema": "viddeo.document", "version": 1, "type": "design",
  "canvas": { "width": 1080, "height": 1080, "background": "#ffffff", "fps": 30 /* video only */ },
  "fonts": ["Inter"],
  "pages": [{
    "id": "pg_x", "name": "Page 1",
    "background": { "type": "color|gradient|image", "color": "#fff", "gradient": {...}, "asset": "<uuid>", "fit": "cover" },
    "elements": [{
      "id": "el_x", "type": "text|image|shape|line|icon|group|video|svg", "name": "Heading",
      "x": 0, "y": 0, "width": 300, "height": 100, "rotation": 0, "scaleX": 1, "scaleY": 1,
      "flipX": false, "flipY": false, "opacity": 1, "locked": false, "hidden": false,
      "fill": "#111" | { "gradient": { "type": "linear", "angle": 90, "stops": [{ "offset": 0, "color": "#f00" }] } },
      "stroke": { "color": "#000", "width": 2, "dash": [] }, "shadow": { "color": "...", "blur": 10, "offsetX": 0, "offsetY": 0 },
      "text": { "content": "...", "fontFamily": "Inter", "fontSize": 48, "fontWeight": "700", "align": "center", ... },
      "asset": "<media uuid>", "crop": { "x": 0, "y": 0, "width": 0, "height": 0 }, "mask": "circle",
      "filters": { "brightness": 0, "contrast": 1, "saturation": 1, ... },
      "animation": { "in": { "type": "fade", "duration_ms": 600 } },
      "children": [ /* group */ ]
    }]
  }],
  // video only (top-level, no "pages"):
  "duration_ms": 15000,
  "tracks": [{ "id": "trk_x", "kind": "video|audio|image|text|overlay", "name": "Video 1", "muted": false, "locked": false, "hidden": false, "volume": 1 }],
  "clips": [{
    "id": "cl_x", "track_id": "trk_x", "kind": "video|audio|image|text|shape|color", "asset": "<uuid>",
    "start_ms": 0, "duration_ms": 3000, "in_ms": 0, "speed": 1, "volume": 1, "muted": false, "fade_in_ms": 0, "fade_out_ms": 0,
    "transform": { "x": 0.5, "y": 0.5, "scale": 1, "rotation": 0, "opacity": 1, "fit": "contain" },
    "crop": { "left": 0, "top": 0, "right": 0, "bottom": 0 }, "filters": { "brightness": 0, "contrast": 1, "saturation": 1, "temperature": 0, ... },
    "chroma": { "enabled": false, "color": "#00ff00", "similarity": 0.3, "blend": 0.1 },
    "transition_in": { "type": "fade", "duration_ms": 500 }, "transition_out": { ... },
    "keyframes": { "opacity": [{ "t": 0, "v": 0, "ease": "linear" }] },
    "text": { "content": "...", "fontSize": 64, "color": "#fff", "strokeWidth": 0, "subtitle": false }  // text clips; subtitles are text clips with subtitle=true
  }],
  "export": { "format": "mp4", "height": 1080 }
}
```

**How documents are kept safe and compatible**

- The client sends the whole document on every save.
- `DocumentService::sanitize()` checks it against a whitelist: types, numeric ranges, colours, SVG paths and asset UUIDs. Unknown keys are dropped.
- Every referenced asset must belong to the project's workspace.
- `DocumentService::upgrade()` migrates older schema versions when a project is opened. Saved versions are never rewritten.

## Saving and recovery

- **Autosave.** The client debounces saves for 2 seconds and sends them to `PUT /api/v1/projects/{uuid}/document` with `revision`. A stale revision returns `409` and the client keeps its edits.
- **Snapshots.** The server stores a `project_versions` snapshot on manual saves and every `editor.version_snapshot_minutes`.
- **Crash recovery.** Each change is also mirrored to `localStorage`. After a crash or closed tab, the editor offers to restore the newer local copy.

## Media pipeline

1. **Upload.** Files up to the chunk size are uploaded directly. Larger files use resumable chunked uploads (`/api/v1/uploads`). Chunks are idempotent and the server tracks which ones it has received.
2. **Ingest.** The server checks MIME type with `finfo`, sanitizes SVGs, enforces size and quota limits, assigns a random storage path, and records a SHA-256 hash. It then queues `ProcessMediaJob`.
3. **Process.** `ProcessMediaJob` reads metadata with FFprobe and produces a thumbnail, an H.264 proxy (for large or incompatible files), waveform peaks JSON and, for fonts, a font-catalogue entry.
4. **Serve.** `GET /media/{uuid}/{file|thumbnail|proxy|waveform}` checks access, then streams the file with HTTP Range support.

## Rendering pipeline (video/graphic export)

1. The client calls `POST /api/v1/projects/{uuid}/exports` with format, resolution and fps.
2. The server checks entitlements (monthly exports, max height, formats, watermark). It freezes a copy of the current document into `rendering_jobs` and queues a render job on the `render` queue, with priority based on the plan.
3. The render worker (`app/Jobs/RenderVideoJob.php`) composites tracks bottom-up (the first track in the list is the top layer):
   1. resolves each asset UUID to a local file, copying S3 objects into `temporary/`;
   2. renders text and shape layers to PNGs;
   3. builds an FFmpeg `filter_complex` graph from the validated document (trim, setpts speed, scale/crop/position overlays, xfade transitions, colour filters, chromakey, amix with volume and fades);
   4. runs FFmpeg with an argv array, parsing `-progress` output into `rendering_jobs.progress`.
4. The output is moved to the `exports` disk. The worker records usage and notifies the user. Temporary files are always deleted.
5. On failure, jobs retry with backoff and log to `rendering_logs`. Stale jobs (missed heartbeats) are re-queued by `schedule:run`. Exports expire according to the retention setting and are removed by the cleanup job.
