# Agent Guidelines: Aristocrats Hotel Booking System (`arc-hotel-core`)

Welcome, AI Agent. This document outlines the fundamental architecture, operational rules, and project context for this repository. Read this completely before inspecting or modifying any code.

---

## 1. Project Context & Ecosystem

This project is a custom WordPress plugin (`arc-hotel-core`) integrating a WordPress/WooCommerce frontend with a multi-tenant ASP.NET Hotel ERP API (`Smart Hotel Management API - POS ERP Architecture`).

### 3-Tier Live Sync Architecture (100% Online Real-Time)
The system operates as a unified 3-tier ecosystem sharing a single central REST API & database:
1. **Super Admin Dashboard (ERP):** Admins configure room types, base rates, amenities, photos, and policies (`/api/Setup/roomtypes`, `/api/Rooms`, etc.).
2. **Receptionist Software (Frontdesk PMS):** Staff handle walk-ins, check-in, check-out, room changes, folios, and cashier shifts (`/api/Bookings/*`, `/api/Shifts/*`).
3. **Public Website Frontend (This Plugin):** Dynamically consumes Admin-configured data to render:
   - **Home Page:** Featured room cards (`room-categories`).
   - **Archive Page:** Complete room categories catalog.
   - **Single Room Page:** Detailed room type view (gallery, amenities, descriptions, live booking widget).
   - **Search & Checkout:** Live availability search (`available-rooms`) and WooCommerce checkout (`create-reservation-json`).

---

## 2. Mandatory Rules for All AI Agents

### CRITICAL: Live Reality vs. Pending Backend Requests
- **What is LIVE TODAY:** Documented in `.agents/skills/arc-hotel-ecosystem/SKILL.md` (Section 2) and `agent-instructions/hotel-all-Api-End-point.json`.
  - `GET /api/v1/public-booking/track/{referenceOrPhone}` is currently a **GET** request.
  - `WebBookingRequest` does **NOT** yet have `externalReference` or `expectedTotalAmount`.
  - Write endpoints do **NOT** yet require `X-Api-Key`.
  - All plugin PHP code MUST work against this live reality until the backend confirms deployment of updates.
- **What is PENDING BACKEND IMPLEMENTATION:** Documented in `agent-instructions/03-backend-api-requirements.md` (the list of requested changes sent to the backend developer). Do not assume these changes exist in the live API yet.

### Language Rules
- **Discussions with the User:** MUST be written in **Bangla using Bengali script (বাংলা)**. Never use Banglish (Latin script) when explaining or conversing with the user.
- **Code & Comments:** All code, comments, docstrings, and commit messages MUST be written strictly in **English**.

### Website Brand Colors

The official HOTEL ARISTOCRATS INN logo palette supersedes all previous blue/orange and green/gold palettes. Use the shared CSS properties in `assets/css/hotel-core.css` and the roles in [instructions.md](instructions.md#website-brand-colors).

| CSS property | Value | Required role |
| --- | --- | --- |
| `--arc-primary-red` | `#C81E24` | Primary CTAs and active pagination; white text/icons only |
| `--arc-primary-red-hover` | `#A3161B` | Primary CTA hover; white text/icons only |
| `--arc-brand-slate` | `#2F4F49` | Headings on white/sage; dark banners and totals with white text/icons |
| `--arc-brand-slate-dark` | `#1E3531` | Dark headers/hover surfaces; white text/icons only |
| `--arc-surface-tint` | `#FDF2F2` | Rose panels; foreground only `#101828` or `#A3161B` |
| `--arc-sage-tint` | `#F2F6F5` | Sage panels; foreground only `#101828` or `#2F4F49` |
| `--arc-text-dark` | `#101828` | Primary body text on white/light surfaces |
| `--arc-text-muted` | `#475467` | Muted labels/subtitles on white only |
| `--arc-border-light` | `#D5DBE3` | Decorative card/input borders; never the sole focus indicator |

**Strict WCAG AA+ project contrast policy:**

1. Require at least **4.5:1** for all text, meaningful icons, interactive labels, badges, pagination and focus indicators in every state. AA+ is this project's stricter policy, not a separate WCAG conformance level.
2. Never use `#101828` or `#475467` on red/slate brand backgrounds. Use `#FFFFFF` text/icons on red, red hover, slate and dark slate surfaces. Measured white contrast: **5.73:1**, **7.81:1**, **8.99:1**, **13.05:1**, respectively.
3. Never use white, bright red or muted foregrounds on rose/sage panels. Enforce the exact tint pairings in the table even when another pair would numerically pass. Prefer `--arc-text-dark` for body copy on both tints.
4. Focus rings must contrast by at least 4.5:1 with their adjacent surface: dark rings on light backgrounds, white rings on dark backgrounds. Use white inner separation and a dark outer ring for red buttons on light surfaces. Light decorative borders do not meet this requirement.
5. Verify hover, focus, active/current, visited, disabled, placeholder and validation states. Do not reduce foreground opacity or place text over image/gradient areas without verifying the rendered contrast. Preserve textual status labels and visible focus.
6. Legacy CSS token aliases exist only for compatibility; new UI must use the canonical properties above. Keep PHP/API/checkout logic and Elementor structure unchanged during palette updates. PHP/email color fallbacks must use these same approved pairs.

### Zero Third-Party Hotel Plugins
- Do NOT use or reference third-party WordPress hotel plugins (e.g., `WP Hotel Booking`, `hb_room`).
- All hotel room handling is 100% custom PHP talking directly to the ASP.NET REST API endpoints specified in `agent-instructions/hotel-all-Api-End-point.json`.

### Separation of Concerns
- **Cart Separation:** Hotel room bookings and Restaurant food orders must never coexist in the same WooCommerce cart.
- **Price Authority:** The website NEVER dictates room prices. Prices are governed by the API based on the Admin Dashboard configuration.
- **Checkout Guard:** Perform a pre-payment verification check (`available-rooms`) at `woocommerce_after_checkout_validation` to prevent double-booking before payment gateway redirection.

---

## 3. Key Documentation References

When working on specific areas, refer to these primary documents:
- **Skill Reference:** `.agents/skills/arc-hotel-ecosystem/SKILL.md` (Detailed 3-tier flow, live contracts vs pending requests).
- **Backend API Requirements:** `agent-instructions/03-backend-api-requirements.md` (Actionable list sent to backend developer).
- **API Swagger Schema:** `agent-instructions/hotel-all-Api-End-point.json` (Exact live Swagger definition).
- **Master Architecture Rules:** `agent-instructions/project_master_architecture_rules.md`.
- **Implementation Instructions:** `instructions.md`.
- **Plugin Gap Analysis:** `need.md`.
