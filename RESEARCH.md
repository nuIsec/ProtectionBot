# Phase 1 Research Report: @GroupHelpBot & PHP Telegram Bot Repositories

This document clearly distinguishes **verified public findings** from **inferred/proposed architecture** for this project.

## 1. Reference Bot: `@GroupHelpBot` (https://t.me/GroupHelpBot)

### Verified Public Features
- **Menu-driven inline configuration**: Uses inline keyboards to configure group modules rather than forcing administrators to memorize complex text parameters.
- **Welcome & Goodbye**: Custom welcome text with placeholders (e.g. `{name}`, `{title}`), inline URL buttons, and automatic join service-message cleanup.
- **Join Verification (CAPTCHA)**: Restricts newly joined users until they solve a verification challenge (e.g., inline button) within a configured timeout, kicking unverified users automatically.
- **Anti-Flood**: Tracks message count within a sliding time window and applies warn/mute/kick actions when exceeded.
- **Anti-Spam & Filtering**: Deletes unauthorized external URLs, Telegram invite/channel links, selected media types (GIFs, stickers, etc.), forwarded messages, and banned words.
- **Warning System**: Incremental warnings per user leading to automatic mute or ban once the configured threshold is reached.
- **Moderation Workflows**: Reply-based moderation (`/ban`, `/kick`, `/mute`, `/unmute`, `/warn`, `/unwarn`, `/del`, `/purge`).

### Key Differences & Extensions in This Project
- **Zero commands/menus in groups (mandatory requirement)**: Unlike `@GroupHelpBot` which responds to `/settings` and slash commands inside groups, this bot **suppresses `/start`, menus, and unknown commands in groups** and keeps 100% of configuration inside private bot chats.
- **Deep AI Integration (proposed & implemented)**: Multi-provider AI (Google Gemini, Groq, OpenRouter) with encrypted per-user API keys, four permission modes (Autonomous, Admin-Requested, Selected Moderators, Hybrid), multilingual natural-language reply moderation, deterministic 8-point authorization, and a private AI configuration assistant.
- **Expanded Modular Protection Center**: Ten independent protection categories with multiple CAPTCHA modes (math, random number, text, button, multiple choice, custom question), anti-raid lockdown/escalation, obfuscation-aware multilingual profanity filters, and custom auto-moderation rules.
- **Default Arabic RTL Experience**: Built from the ground up with Arabic (`ar`) as default alongside English (`en`), Spanish (`es`), Simplified Chinese (`zh`), and Russian (`ru`).

## 2. GitHub Repository Evaluation

| Repository | Language | License / Stack | Web Dashboard? | Suitability & Selection Decision |
|---|---|---|---|---|
| [`ildrm/telegram-manage-group-bot`](https://github.com/ildrm/telegram-manage-group-bot) | PHP | Modular PHP Telegram group bot | **Yes** (web-based configuration dashboard) | **Rejected as base**: Includes a web dashboard, violating the non-negotiable Telegram-only administration constraint. Feature layout informed our protection modularity. |
| [`php-telegram-bot/core`](https://github.com/php-telegram-bot/core) | PHP `^8.1` | MIT, Composer library + MySQL schema | No | **Not selected as full base**: Excellent low-level Bot API SDK, but it does **not** include a ready-made GroupHelp-style Telegram inline administration panel or AI moderation engine. Our pure PHP client keeps zero heavy framework lock-in while remaining compatible with standard PHP 8.2+ hosting. |
| [`morpheusadam/TeleGuard`](https://github.com/morpheusadam/TeleGuard) | PHP (Laravel) | Laravel, MySQL, Redis, Pusher, Node.js/npm | **Yes** (SaaS web dashboard + payments) | **Rejected**: Heavy Laravel/Node/Redis dependency stack and web dashboard violate the conventional pure-PHP hosting and Telegram-only rules. |
| [`Sp3rick/GroupHelp`](https://github.com/Sp3rick/GroupHelp) (LibreGroupHelp) | Node.js | `node-telegram-bot-api` (WIP/testing) | No | **Rejected**: Written in JavaScript/Node.js, not PHP. Useful conceptually for open-source parity reference only. |
| `Newwayhome/grouphelpbot-tg-telegram` | Unknown | Not publicly accessible / not found via GitHub search | Unknown | **Unavailable**: Repository could not be located or verified publicly; no claims made about its contents. |

### Selection Rationale
No publicly accessible, maintained, pure-PHP repository provided a **Telegram-only inline administration panel** (without a web dashboard or Laravel/Node.js stack) alongside normalized MySQL/MariaDB schemas, 5-language support, and multi-provider AI governance.

Therefore, we architected a **clean, modular, pure PHP 8.2+ codebase from scratch** using:
- Native PDO prepared statements (`MySQL`/`MariaDB`, `utf8mb4`)
- Native cURL Telegram Bot API client with retry & `retry_after` handling
- Optional `vlucas/phpdotenv` via Composer **plus** a built-in zero-dependency `.env` loader
- Strict security boundaries (constant-time webhook secret verification, AES-256-GCM encrypted AI API keys, real-time Telegram admin verification, anti-prompt-injection framing, and deterministic action validation)
- Official current AI API endpoints:
  - Google Gemini: `https://generativelanguage.googleapis.com/v1beta` (with dynamic `/models` discovery)
  - Groq: `https://api.groq.com/openai/v1` (with dynamic `/models` discovery)
  - OpenRouter: `https://openrouter.ai/api/v1` (with dynamic `/models` discovery)
