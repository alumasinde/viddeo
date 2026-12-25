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
## Phase 5 — AI assistant  🟡 (core built)

| Feature | Status | Notes |
|---|---|---|
| Provider abstraction (mock / OpenAI / Anthropic / OpenAI-compatible), priority + fallback | ✅ | `app/Services/Ai`, keys encrypted in `ai_providers` |
| Tasks: campaign, headlines, copy, CTAs, captions + hashtags, script, storyboard, product description, palettes, layouts, subtitles | ✅ | output normalised, always editable |
| Entitlements (`ai.enabled`, `ai.monthly_requests`), rate limit, `ai_requests` log, usage records | ✅ | |
| AI assistant page with editable results; create video / design from result (+ brand kit) | ✅ | |
| Image generation, text-to-speech, auto-captions (queued `AiMediaJob`, saved to Uploads) | ✅ | needs an OpenAI key |
| Provider admin API + `ai:providers` / `ai:provider` console commands | ✅ | admin UI in Phase 6 |
| AI panel in the design editor (headlines, copy, CTAs, palettes → canvas) | ✅ | |
| Video editor: captions from a script (AI) and auto-captions of the selected clip | ✅ | auto-captions need a speech-to-text provider |
| Offline speech engines: auto-captions (whisper.cpp) and voiceovers (Piper), no API key | ✅ | `scripts/install-local-ai.sh`, driver `local` |
| AI on/off switch (platform flag `ai_assistant` + per-workspace setting; hides AI buttons when off) | ✅ | toggle on the AI page for owners/admins |
| Image / video generation via additional vendors | ⬜ | add a driver |
## Phase 6 — SaaS (subscriptions, payments, teams, collaboration, admin)  🚧

| Feature | Status | Notes |
|---|---|---|
| Billing page: current plan, usage meters, plan comparison (monthly/yearly), payment history | ✅ | `/billing` |
| Payment gateway architecture (`PaymentGateway`, `GatewayRegistry`, enabled via `billing.providers` setting) | ✅ | `app/Services/Payments` |
| M-Pesa Express (Daraja STK push, secret-token callback, status query reconciliation, phone normalisation) | ✅ | `MPESA_*` env; `MPESA_SIMULATE=true` for local dev |
| Manual / bank-transfer payments confirmed by an administrator | ✅ | `BillingService::confirmManually` |
| Subscription lifecycle: activate, renew/extend, cancel at period end, resume, past-due grace, expiry | ✅ | `schedule:run` |
| Raw payment callbacks stored (`payment_events`) | ✅ | migration 0008 |
| Card payments (Stripe/Flutterwave/Paystack) | ⬜ | add a gateway class |
| Team page: members, role changes (admin/editor/viewer), remove, leave | ✅ | `/team` |
| Invitations: 7-day email-bound link, in-app notification, sign-in/register returns to the invite, revoke | ✅ | seats limited by `team.max_members` |
| Team workspaces (create, switch) limited by `workspaces.max` | ✅ | |
| Invitation emails (SMTP) | ⬜ | links are shared manually for now |
| Share drawer in both editors: visibility, per-project collaborators (viewer/commenter/editor) | ✅ | `public/assets/js/editor/collab.js` |
| Share links: view / comment / copy-as-template, optional password + expiry, view counts, turn off | ✅ | public page `/s/{token}` with preview or latest video export |
| Comments: threaded replies, resolve/reopen, delete, pinned to design page or video timecode (click to jump) | ✅ | gated by `collaboration.comments` |
| Project activity feed | ✅ | |
| Real-time co-editing (live cursors) | ⬜ | permission model is ready for it |
| Admin panel | ⬜ | |
| Support tickets + abuse reports | ⬜ | |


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

## Phase 3 — Video editor and rendering (built, first pass)

| Feature | Status | Notes |
|---|---|---|
| Professional layout: tools left, preview centre, properties right, multi-track timeline bottom, top toolbar | ✅ | `resources/views/editor/video.php` |
| Video, overlay, image, text and audio tracks; add/rename/reorder/mute/hide/lock/delete | ✅ | `public/assets/js/editor/video/timeline.js` |
| Drag media from library to timeline; move clips between tracks; snapping | ✅ | |
| Trim (handles + Q/W), split (S), merge, duplicate, delete, ripple delete | ✅ | |
| Speed 0.25×–4× (audio pitch kept with atempo on render) | ✅ | |
| Playback, frame stepping, scrubbing, timeline zoom | ✅ | canvas compositor `preview.js` |
| Transform (position, scale, rotation, opacity), crop, picture-in-picture | ✅ | |
| Keyframes (x, y, scale, rotation, opacity) with easing | ✅ | renderer: x/y keyframes (linear); scale/rotation/opacity keyframes ⬜ |
| Transitions and text animations | ✅ | renderer: fades + slides; wipe/zoom render as fade ⬜ |
| Colour correction, filter presets, chroma key | ✅ | |
| Volume, mute, audio fades, waveforms (Web Audio gain) | ✅ | |
| Voiceover recording (MediaRecorder → upload → audio clip) | ✅ | |
| Captions: add/edit, SRT import/export, burn-in on render | ✅ | |
| Auto-captions, background removal | ⬜ | integration points; need AI provider (Phase 5) |
| Export dialog: MP4/WebM, 480p–4K, fps, quality; plan limits enforced | ✅ | `ExportService` |
| Background FFmpeg render worker with progress, cancel, retry, logs, notifications | ✅ | `RenderVideoJob`, queue `render` |
| Export history page with live progress + secure downloads | ✅ | `/exports` |
| Render smoke test | ✅ | `php tests/smoke/render.php` |
| Server-side PNG/PDF export for designs | ⬜ | |

## Phase 4 — Templates and branding (built, first pass)

| Feature | Status | Notes |
|---|---|---|
| Template marketplace: categories, search, type/price filters, featured/popular/recent sort, pagination | ✅ | `/templates`, `TemplateService::browse` |
| Free vs premium templates (plan entitlement `templates.premium`) | ✅ | |
| Favourite templates | ✅ | |
| Use template → new editable project (designs and videos) | ✅ | |
| Apply brand kit on use: `{{brand.*}}` placeholders, fonts, accent colours → palette | ✅ | `BrandKitService::apply` |
| Apply brand kit to an existing project (saved as a revision) | ✅ | API `POST /projects/{uuid}/apply-brand` + design editor Brand panel |
| Save project as template (workspace template, or marketplace draft for managers) | ✅ | API only; editor menu ⬜ |
| Template versioning: new version from project, rollback, history | ✅ | API |
| Admin template management (publish, archive, feature, premium, categorise) | ✅ | API with `templates.manage`; admin UI is Phase 6 ⬜ |
| Starter templates (car hire, real estate, restaurant, product, event, YouTube, video promos, slides) | ✅ | `database/seeds/TemplateSeeder.php` |
| Brand kits: multiple per workspace, colours, fonts, logos, contact, website, socials, guidelines, default kit | ✅ | `/brand-kits`, limited by `brand_kits.max` |
| Template previews | ✅ | rendered live from the template document on the marketplace cards |
| Brand panel in the design editor (kit colours, fonts, logos, business name, apply to whole design) | ✅ | video editor brand panel ⬜ |
