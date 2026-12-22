# Sentinel AI Guard — Telegram Group Management & AI Protection Bot

A production-ready, modular **Telegram Group Management & AI Protection Bot** built in **pure PHP 8.2+** with **MySQL / MariaDB** (`PDO` prepared statements), native **Telegram Webhooks**, and a **100% Telegram-only inline administration panel**.

> **Important Architectural Rule:** This project intentionally has **no web dashboard, no React/browser control panel, and no external admin website**. Every configuration, protection toggle, AI API key, user management screen, and statistic lives strictly inside private Telegram chats with the bot via native `InlineKeyboardMarkup`. Groups stay clean — `/start` and admin menus never respond inside groups.

---

## Key Features

### Core Group Management
- **Strict Telegram-only administration** in private chats (`@YourBot` → `/start`, or `/admin` for authorized admins only).
- **Automatic Telegram Command Registration (`setMyCommands`)**: running `php webhook.php` automatically clears group menus (`all_group_chats` & `all_chat_administrators`), registers public commands (`/start`, `/help`) in all 5 languages for `all_private_chats`, and registers `/admin` strictly in per-user private `chat` scope for authorized administrators. Registering commands never grants execution permission — `/admin` always verifies permissions server-side.
- **Customizable Private `/start` Welcome Screen & Image** (Super Admin only via **Bot Settings → Welcome Screen & Image**): displays **Welcome Image → Title & Description → Inline Buttons** strictly after private `/start` (never inside groups or other menus), with Telegram `photo` `file_id` validation, safe fallback to text-only if disabled or `sendPhoto` fails, per-language title/description editing (`ar`/`en`/`es`/`zh`/`ru`), configurable callback/URL buttons, and restore-defaults confirmation.
- **Silent group behavior**: recognized commands inside groups are deleted when configured & permitted; unknown slash commands are ignored silently.
- **Role & permission verification** synced against real Telegram `getChatMember` / `getChatAdministrators` API responses: Global Owner, Global Admin, Group Creator, Group Admin, Bot-Level Moderator, Trusted/Exempted Member.
- **Strictly persistent multilingual interface** — **Arabic (`ar`, default & RTL-friendly)**, **English (`en`)**, **Spanish (`es`)**, **Chinese Simplified (`zh`)**, and **Russian (`ru`)** with full key parity across all 5 languages. Saved user and group language preferences are never overwritten by device language, migrations, webhook re-registration, or AI replies, and changing a user's language immediately syncs their personal Telegram command menu.
- **Welcome & Goodbye engine** with placeholders, media, custom inline buttons, previous-message cleanup, auto-delete timers, and CAPTCHA integration.
- **Warnings, Mutes, Bans, Kicks, User Notes/Lookup, Exemptions, Audit Logs, Statistics, and Log Channel Forwarding**.
- **Emergency Lockdown** toggle for active incidents.

### Modular Protection Center
Every module has its own independent toggle, configuration screen, and real backend enforcement:
1. **CAPTCHA** — 6 types: `math`, `random_number`, `text`, `button`, `multiple_choice`, `custom_question`, with timeouts, attempt limits, unverified restrictions, fail action (`kick`/`mute`/`ban`), and trusted exemptions.
2. **Anti-Spam** — duplicates, ads, promotions, links, repeated forwards, suspicious accounts, configurable threshold & action.
3. **Anti-Flood** — sliding-window message bursts, repeated characters, excessive emoji, repeated media, progressive mute duration, message cleanup.
4. **Anti-Raid** — mass-join threshold/window detection, suspicious join patterns, automatic escalation (`captcha_escalate`, `restrict_joins`, `lockdown`, `kick_new`), and timed recovery.
5. **Link Protection** — external URLs, Telegram invites/channels/groups, URL shorteners, optional **SSRF-safe** redirect inspection, per-group allowlist & blocklist domains.
6. **Media Protection** — independent toggles for 11 types (photo, video, GIF, sticker, document, audio, voice, video note, contact, location, poll) plus *block media from newly joined members*.
7. **Profanity Protection** — built-in multilingual lists (`ar`/`en`/`es`/`ru`/`zh`), custom DB banned words (plain or ReDoS-guarded regex), **advanced obfuscation normalization** (homoglyphs/confusables, Arabic diacritics/tatweel, zero-width chars, inserted symbols like `k*smk` / `ك*سمك`, spaced letters, repeated chars), and **per-group allowed-word exceptions whitelist**.
8. **Account Protection** — require username, block bots, block unauthorized invites, RTL override characters, suspicious names, impersonation guard.
9. **Advanced / Forwards / Mentions / Service Cleanup** — granular forwarding filters, mass-mention limits, service message cleanup (join/leave/pin/title/photo), poll protection, and custom auto-moderation rules.
10. **Atomic CAPTCHA Deduplication** — DB transaction + `UNIQUE KEY uq_captcha_active_key` prevents duplicate CAPTCHA challenges on simultaneous `chat_member` and `new_chat_members` updates.

### V3 Super Admin Panel & Automation
- **Verified AI Setting Changes**: Private AI Assistant couples parent enable flags (`media_enabled`, `links_enabled`, `forward_enabled`), fixes enable/disable polarity, and re-reads the database to verify persistence before confirming.
- **Disabled Modules Stay Disabled**: Strict DB-backed enabled checks guarantee disabled protections never moderate users.
- **Advanced Reply-Based AI Moderation**: Natural-language reply parser with multilingual fallback (including Arabic word durations), clarification prompts, and varied emoji confirmations.
- **Mandatory Subscription Manager**: Channels, groups, and websites; verifies real Telegram bot-admin status before activating; blocks private commands/callbacks/AI until verified (super-admin exempt).
- **Broadcast Center**: Text, photo, video, document, and forwarded broadcasts to all users, selected users, groups, or all; resumable batches, cancel button, and UTC scheduling via `cron.php`.
- **Global Admins, Bot User Bans/Lookup, Activity Logs & Secret-Scrubbed Error Logs**.
- **Multilingual Auto-Replies**: Language detection (`ar`/`en`/`es`/`zh`/`ru`), random response selection, global/group triggers, loop prevention, starter polite seeds, and JSON import/export.
- **Updates / Development Channel Manager**: DB-backed button with per-language labels, `/start` & `/help` placement toggles, and live preview (never hardcoded).

### V4 Upgrades & Fixes
- **Mandatory Subscription Identification & Verification**: Accepts `@username`, public URLs (including `/s/` and post links), private post links (`t.me/c/ID/MSG`), numeric IDs (`-100...` including Arabic-Indic/Persian digits), forwarded messages (Bot API 7+ `forward_origin` and legacy `forward_from_chat`), and super-admin-only `/subadd` inside target groups (deleted immediately, confirmed privately). Explicitly rejects private invite links (`t.me/+...`, `joinchat/...`), prevents duplicates via `UNIQUE KEY uq_msub_chat_id`, and returns rich summary cards with real Telegram API error details.
- **Advanced Obfuscation & Colloquial AI Reply Moderation**: Normalizes Arabic-Indic/Persian digits, combining marks, math alphanumeric lookalikes, and decorative Unicode symbols; evaluates short insults (≥2 chars); strictly separates `$targetMsgId` vs `$adminMsgId` on reply commands (default `delete_target_on_ai_command = 1`); never reports failed deletions as successful; expands colloquial AR/EN commands and word durations.
- **Controlled Social AI Interaction (`social_ai_settings`)**: Per-group opt-in social greeting/question responder with frequency %, user/group cooldowns, hourly cap, quiet mode, allowed languages, exempt users, and custom personality.
- **Upgraded Welcome & Goodbye Engine**: Multiple random variations (`variations_json`), sticker support (`sendSticker`), private admin preview, and `left_chat_member` handling with 60-second deduplication (`leave_dedup`).
- **Role-Gated Private `/start` & Mobile-Balanced Menus**: Hides `Bot Settings`, `Global Stats`, and group-admin controls from ordinary users (and global controls from delegated group admins); enforces server-side authorization on every menu route; keeps welcome image strictly on private `/start`.
- **Open-Source Research**: See [`docs/GITHUB_RESEARCH_V4.md`](docs/GITHUB_RESEARCH_V4.md) (36 search-verified public repositories, honestly disclosing metadata-only inspection).

### First-Class AI Integration (Gemini, Groq, OpenRouter)
- **Official Provider APIs** with **dynamic model discovery** via each provider's live `/models` endpoint (no obsolete hardcoded model IDs):
  - Google Gemini: `https://generativelanguage.googleapis.com/v1beta`
  - Groq: `https://api.groq.com/openai/v1`
  - OpenRouter: `https://openrouter.ai/api/v1`
- **User-Owned Encrypted Multi-Key Management**:
  - Keys are encrypted at rest with **AES-256-GCM** using `APP_KEY`.
  - Raw key messages sent in private chat are **immediately deleted**.
  - Keys are always masked in Telegram UI, scoped strictly to `owner_user_id`, never logged, and never shared between users.
  - Supports multiple keys per provider: Add, Test, Enable/Disable, Set Default, Mark Fallback + Priority, Select Preferred Model, and Delete.
- **Per-Group AI Assignment & Operating Modes**:
  - **Mode A (`autonomous`)**: evaluates group messages automatically against group rules & strictness.
  - **Mode B (`admin_requested`)**: runs when a real Telegram admin replies to a message with a natural-language instruction (Arabic, English, Spanish, Chinese, or Russian).
  - **Mode C (`selected_moderators`)**: restricts AI commands to explicitly authorized users in `ai_permissions`.
  - **Mode D (`hybrid`)**: combines autonomous monitoring with authorized reply commands.
- **Safety & Governance**:
  - Untrusted message content is wrapped inside `<<<UNTRUSTED_DATA>>>` fences to reduce prompt injection risk.
  - Strict JSON allowlist parsing (`ActionParser`) clamps confidence to `0.0–1.0` and rejects unknown actions.
  - Deterministic 8-point `PermissionValidator` checks mode, actor authorization, target immunity (owner/admins/bot), bot Telegram permissions, and action policy before every AI action.
  - Low-confidence decisions escalate to admins with inline **Approve / Dismiss** buttons.
  - Accurate duration parsing (`DurationParser`) across AR/EN/ES/ZH/RU anchored to the **issue timestamp**.
- **Private AI Configuration Assistant**: configure a specific group via natural language inside private chat with mandatory confirmation tokens (never guesses a group when you manage multiple).

---

## Requirements

- **PHP 8.2+** with extensions: `curl`, `json`, `mbstring`, `openssl`, `pdo`, `pdo_mysql`
- **Composer 2+**
- **MySQL 8.0+** or **MariaDB 10.6+** (`utf8mb4`)
- **HTTPS domain** with a valid TLS certificate (required by Telegram Webhooks)
- **Apache** (bundled `.htaccess` rules) or **Nginx**
- **Cron** access (recommended: every 1 minute for `cron.php`)

---

## Installation

### 1. Create the Bot with BotFather
1. Open [@BotFather](https://t.me/BotFather) on Telegram.
2. Send `/newbot`, choose a name and username, and copy the **Bot Token**.
3. (Optional) Send `/setprivacy` → `Disable` if you want autonomous protection and AI moderation to inspect all regular group messages (recommended).
4. Add the bot to your group(s) and grant **Administrator** permissions:
   - Delete messages
   - Restrict / ban users
   - Invite users via link (optional, for invite cleanup/features)
   - Pin messages (optional)

### 2. Install Dependencies
```bash
composer install --no-dev --optimize-autoloader
```

### 3. Configure Environment Variables
```bash
cp .env.example .env
```
Generate a secure 32-byte encryption key and a webhook secret:
```bash
php -r "echo 'APP_KEY=base64:' . base64_encode(random_bytes(32)) . PHP_EOL;"
php -r "echo 'TELEGRAM_WEBHOOK_SECRET=' . bin2hex(random_bytes(24)) . PHP_EOL;"
```
Fill in `.env`:
- `APP_KEY` — AES-256-GCM encryption key for user AI API keys (**do not lose or rotate without re-encrypting stored keys**).
- `APP_URL` — Public HTTPS base URL of your deployment (e.g., `https://bot.example.com`).
- `TELEGRAM_BOT_TOKEN` — Token from `@BotFather`.
- `TELEGRAM_WEBHOOK_SECRET` — Secret sent in `X-Telegram-Bot-Api-Secret-Token`.
- `TELEGRAM_WEBHOOK_URL` — Full HTTPS webhook URL (`https://bot.example.com/webhook.php`).
- `SUPER_ADMIN_IDS` — Comma-separated numeric Telegram user IDs of global bot owners.
- `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` — MySQL/MariaDB credentials.
- `DEFAULT_LANGUAGE` — Defaults to `ar` (Arabic).

### 4. Create Database & Run Migrations
Create an empty UTF-8 database:
```sql
CREATE DATABASE sentinel_bot CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```
Run the idempotent migration runner:
```bash
php migrate.php
```
This applies all 7 migration files (`001`–`007`), creates the normalized InnoDB tables (including V3 `profanity_exceptions`, `mandatory_subscriptions`, `broadcast_jobs`, `broadcast_logs`, `auto_replies`, `auto_reply_responses`, `dev_channel_settings`, `captcha_challenges.active_key` unique lock, and V4 `social_ai_settings`, `delete_target_on_ai_command`, `uq_msub_chat_id`, `variations_json`, and `sticker` media support) + `schema_migrations`, and seeds default `bot_settings`, `ai_providers`, localized start-screen defaults, and starter polite multilingual auto-replies without overwriting existing user/group languages.

*(A consolidated reference file is also available at `database/schema/schema.sql`.)*

### 5. Register the Telegram Webhook & Bot Commands
Run `webhook.php` from the **CLI**:
```bash
php webhook.php
```
This idempotently calls Telegram's `setWebhook` API with your `TELEGRAM_WEBHOOK_URL` and `TELEGRAM_WEBHOOK_SECRET`, verifies status via `getWebhookInfo` without printing secrets, and synchronizes scoped, localized bot commands via `setMyCommands` (clearing group menus, setting `/start` and `/help` for ordinary private users in all 5 languages, and adding `/admin` strictly for authorized admins' private chats).

> Over HTTP, `webhook.php` only accepts authenticated `POST` updates from Telegram matching `X-Telegram-Bot-Api-Secret-Token`. It never allows modifying webhook settings over HTTP.

### 6. Configure Cron Job
Add this entry to your crontab (`crontab -e`) to handle temporary mute/ban expirations, CAPTCHA timeouts, anti-raid recovery, auto-deleted notices, and record retention cleanup:
```cron
* * * * * php /path/to/bot/cron.php >> /path/to/bot/storage/logs/cron.log 2>&1
```

### 7. Web Server Hardening

**Apache:** The bundled `.htaccess` and `storage/.htaccess` automatically block web access to `.env`, `composer.*`, `app/`, `config/`, `database/`, `languages/`, `storage/`, `tests/`, `migrate.php`, and `cron.php`.

**Nginx:** Add explicit deny rules in your server block:
```nginx
location ~ /\.(?!well-known) { deny all; }
location ~ ^/(app|config|database|languages|storage|tests|vendor)/ { deny all; }
location ~ ^/(migrate|cron)\.php$ { deny all; }
location ~ \.(env|sql|json|lock|md)$ { deny all; }
```

---

## Using the Bot & AI Providers

1. Open your bot in a **private chat** and send `/start`.
2. Choose your preferred language (**Arabic**, **English**, **Spanish**, **Chinese**, **Russian**).
3. Open **AI Settings → My API Keys** to add your personal **Google Gemini**, **Groq**, or **OpenRouter** API key. The bot deletes your raw key message immediately, encrypts the key with AES-256-GCM, and lets you test it and browse live available models.
4. Open **My Groups**, pick a group where you are a real Telegram Admin/Creator, and configure:
   - Protection Center modules independently (CAPTCHA, Anti-Spam, Anti-Flood, Anti-Raid, Links, Media, Profanity, Accounts, Advanced).
   - Welcome/Goodbye messages and media.
   - AI Group Assignment (provider, model, mode A/B/C/D, strictness, confidence threshold, personality, custom rules).
   - Moderators, Exemptions, Warnings, and Audit Logs.

### Example Natural-Language Admin Reply Commands (Modes B, C, D)
Reply to a violating message in a group with:
- Arabic: `اكتم هذا المستخدم لمدة ساعتين بسبب الإساءة`
- English: `mute this user for 30 minutes for spamming`
- Spanish: `silencia a este usuario por 15 minutos`
- Chinese: `禁言该用户3小时`
- Russian: `замьють этого пользователя на 45 минут`

---

## Verification

Run the standalone PHP 8.2+ verification suite on your server:
```bash
php tests/run_checks.php
```
And syntax-lint all PHP files:
```bash
find app config database languages tests *.php -name '*.php' -exec php -l {} \;
```
You can also run the static cross-file verifier (Node.js):
```bash
node tests/static_verify.mjs
```

---

## Troubleshooting

- **Bot does not respond to `/start` in private chat:** Run `php webhook.php` to verify `getWebhookInfo` shows no `last_error_message`. Confirm `TELEGRAM_WEBHOOK_SECRET` matches and HTTPS uses a valid public certificate.
- **Bot ignores regular messages in groups:** Ensure BotFather `/setprivacy` is set to `Disable` or the bot is promoted to Administrator in the group.
- **AI actions rejected (`rejected_auth` / `rejected_policy`):** Verify the group has an enabled AI assignment, the key owner has an active valid key, the bot holds the required Telegram admin permission (e.g., `can_restrict_members`), and the target is not a group creator/admin.
- **Temporary mutes/CAPTCHAs do not expire automatically:** Ensure `cron.php` is scheduled via cron every minute and check `storage/logs/`.
- **Database decryption failure after moving servers:** Copy the exact `APP_KEY` value from the original `.env`; AES-256-GCM decryption strictly requires the same key.

---

## Security Notes

- Zero secrets in source code; all credentials come from `.env`.
- Prepared statements (`PDO` with `ATTR_EMULATE_PREPARES => false`) used across all repositories.
- Constant-time `hash_equals` validation on `X-Telegram-Bot-Api-Secret-Token` plus `webhook_logs.update_id` unique idempotency.
- AES-256-GCM authenticated encryption for user-owned AI API keys, with strict owner isolation.
- SSRF guard (`InputSanitizer::isSafePublicHost`) blocks private, loopback, link-local, and metadata IPs during optional redirect resolution.
- ReDoS guard (`InputSanitizer::isSafeRegex`) protects custom banned words and rules.
- Automatic secret redaction in `Logger`.
- Apache `.htaccess` blocks direct web access to configuration, source, database, and log directories.

---

## License

MIT License — see [LICENSE](LICENSE).
