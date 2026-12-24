# Viddeo — Build Progress

Legend: ✅ built & tested · 🟡 partially built / integration point only · ⬜ not built yet

Last updated: Phase 1 built (push to GitHub blocked by 403); Phase 2 design editor built (Fabric.js); Phase 3 video editor next (`resources/views/editor/video.php` not yet created).

## Phase 0 — Architecture & foundations
| Item | Status | Notes |
|---|---|---|
| Architecture document | ⬜ | `docs/ARCHITECTURE.md` |
| Database schema (all modules) | ✅ | `database/migrations/0001…0007` |
| Editor document format v1 | ⬜ | `docs/DOCUMENT_FORMAT.md` |
| Rendering pipeline design | ⬜ | `docs/RENDERING_PIPELINE.md` |
| Core framework (router, DI, config, PDO, sessions, CSRF, views, errors, logging) | ✅ | `app/Core` |
| DB-backed job queue + workers with retry/backoff, stale recovery | ✅ | `app/Core/Queue`, `workers/` |
| Storage abstraction (local + S3-compatible SigV4) | ✅ | `app/Core/Storage` |
| Seed data (roles, permissions, plans, features, settings, flags, categories, fonts) | ✅ | `database/seeds/DatabaseSeeder.php` |

## Phase 1 — Core foundation
| Feature | Status |
|---|---|
| Registration / login / logout (Argon2id, session regeneration, lockout, rate limits) | ✅ |
| Personal workspace + free subscription on signup | ✅ |
| Dashboard (recent projects, designs, videos, assets, favourites, storage, plan, notifications, Create New) | ✅ |
| Projects: create from presets, rename, duplicate, favourite, trash/restore, delete | ✅ |
| Chunked + resumable media uploads with MIME verification | ✅ |
| Media processing worker (ffprobe metadata, thumbnails, proxies, waveforms) | ✅ |
| Storage quota + usage | ✅ |
| Secure media streaming with Range support | ✅ |
| Notifications | ✅ |
| Audit logging | ✅ |
| Automated tests | 🟡 | HTTP smoke test `tests/smoke/phase1.sh`; PHPUnit pending |

## Phase 2 — Graphic design editor  ⬜
## Phase 3 — Video editor  ⬜
## Phase 4 — Templates & branding  ⬜
## Phase 5 — AI assistant  ⬜
## Phase 6 — SaaS (subscriptions, payments, teams, collaboration, admin)  ⬜


## Phase 2 — Graphic design editor (built)

| Feature | Status | Notes |
|---|---|---|
| Fabric.js canvas, zoom (Ctrl+wheel, fit), canvas resize with presets | ✅ | `public/assets/js/editor/design/main.js` |
| Text (heading/sub/body, 20 Google fonts, weight, italic, underline, align, spacing, uppercase, highlight) | ✅ | |
| Shapes (rect, circle, triangle, star, heart, arrow, hexagon, polygon, line) + icons | ✅ | |
| Images from uploads, drag-upload in editor, crop, masks, filters (brightness, contrast, saturation, exposure, hue, blur, sharpen, grayscale, sepia, invert) | ✅ | |
| Backgrounds: colour, gradient, image | ✅ | |
| Fill gradients, opacity, borders (dashed), shadows, corner radius, rotation, flip | ✅ | |
| Layers panel (select, reorder, hide, lock) | ✅ | |
| Alignment guides + snapping to page and other elements; align-to-page | ✅ | |
| Group/ungroup, duplicate, copy/cut/paste, delete, nudge, select all | ✅ | keyboard shortcuts |
| Undo/redo (snapshot history, 100 steps) | ✅ | `history.js` |
| Multiple pages: add, duplicate, delete, drag-reorder, thumbnails | ✅ | |
| Debounced autosave, optimistic revision conflict detection, local recovery of interrupted sessions | ✅ | `autosave.js` |
| Version history + restore | ✅ | |
| PNG / JPG / WebP download (0.5×–2×, current or all pages) | ✅ | client-side render |
| Project thumbnails for dashboard | ✅ | `POST /api/v1/projects/{uuid}/thumbnail` |
| PDF / SVG export, server-side render queue | ⬜ | Phase 3 render pipeline |
| Text effects presets (outline, neon, curve) | ⬜ | |
| Background removal | ⬜ | integration point only (feature flag) |
