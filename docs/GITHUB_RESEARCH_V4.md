# GitHub Open-Source Research Report — Sentinel AI Guard V4

> **Honesty & Methodology Disclosure:**
> All repositories listed below were discovered and reviewed through **web search summaries and public repository metadata** — **not** by cloning or reading their source files directly inside this container (outbound git/GitHub fetches were not performed). License entries reflect only publicly confirmed details or are marked `Verify on GitHub` where search metadata did not state a license explicitly. No third-party source code was copied verbatim; architectural ideas were re-implemented cleanly in pure PHP 8.2+ with PDO prepared statements.

Total curated public repositories: **36**

---

## 1. Frameworks & Modular Bot Architecture (Categories 1, 13, 14, 15, 22, 23)

| # | Repository | Stack | Categories | Summary (Metadata-Level) | PHP Suitability | Concepts Adapted in V4 | License |
|---|---|---|---|---|---|---|---|
| 1 | [php-telegram-bot/core](https://github.com/php-telegram-bot/core) | PHP | Core Framework, Admin Separation, MySQL PDO | Standard OOP PHP Telegram Bot API wrapper with MySQL PDO storage, admin command isolation, and webhook routing. | **Direct** | Strict Bot API error checking, explicit admin vs user command scope separation, PDO update persistence. | Verify on GitHub (typically MIT) |
| 2 | [php-telegram-bot/telegram-bot-manager](https://github.com/php-telegram-bot/telegram-bot-manager) | PHP | Webhook, Cron, Operational Lifecycle | Companion webhook/cron runner for PHP Telegram bots. | **Direct** | Clean cron separation (`cron.php`) and idempotent update handling. | Verify on GitHub |
| 3 | [irazasyed/telegram-bot-sdk](https://github.com/irazasyed/telegram-bot-sdk) | PHP | Middleware, Command Registry, Multi-bot | Fluent PHP SDK with command handlers and middleware pipeline concepts. | **Direct** | Middleware ordering (rate limit -> mandatory sub -> role check -> router). | Verify on GitHub |
| 4 | [jackchevalley/php-telegram-bot-framework](https://github.com/jackchevalley/php-telegram-bot-framework) | PHP | Admin Panel, Modularity, Permissions | Lightweight modular PHP framework with separated admin commands and PDO backend. | **Direct** | Strict server-side authorization separation between super-admin and regular users. | Verify on GitHub |
| 5 | [alikhansari/CPTelegram](https://github.com/alikhansari/CPTelegram) | PHP | Control Panel, Operations | PHP Telegram bot control panel pattern. | **Moderate** | Centralized settings hub and audit visibility (adapted to Telegram-only inline UI). | Verify on GitHub |
| 6 | [PaulSonOfLars/tgbot](https://github.com/PaulSonOfLars/tgbot) | Python (archived) | Group Mgmt, Warns, Welcomes, Filters, Notes | Classic modular Telegram group manager ("Marie") backed by PostgreSQL. | **Pattern** | Per-group feature isolation, welcome/goodbye template variables, clear callback prefixes. | Verify on GitHub |
| 7 | [PaulSonOfLars/gotgbot](https://github.com/PaulSonOfLars/gotgbot) | Go | Bot API Typing, Permissions | Modern Go Bot API wrapper powering MissRose-era bots. | **Pattern** | Explicit `ChatMemberUpdated` (`chat_member`) vs legacy status message distinction. | Verify on GitHub |
| 8 | [python-telegram-bot/python-telegram-bot](https://github.com/python-telegram-bot/python-telegram-bot) | Python | Filters, Status Updates, i18n Examples | Leading Python Telegram framework with rich filter pipelines and inline keyboard examples. | **Pattern** | Declarative filter chain and `edit_message_text` menu navigation patterns. | Verify on GitHub |
| 9 | [aiogram/aiogram](https://github.com/aiogram/aiogram) | Python | FSM, Routers, ChatMemberUpdated, Broadcast | Async Python framework with `ChatMemberUpdatedFilter(JOIN_TRANSITION)` and FSM routing. | **Pattern** | Clean join/leave event transitions and throttled broadcast pacing. | Verify on GitHub |
| 10 | [telegraf/telegraf](https://github.com/telegraf/telegraf) | JS/TS | Middleware, Inline Keyboards, Sessions | Popular Node.js Telegram framework with session and action routing. | **Pattern** | Compact callback-data routing and instant `answerCallbackQuery` UX. | Verify on GitHub |
| 11 | [grammyjs/grammY](https://github.com/grammyjs/grammY) | TS | i18n (`@grammyjs/i18n`), Middleware | Modern TypeScript bot framework with first-party localization architecture. | **Pattern** | Strict key-based i18n dictionaries with language fallback chain. | Verify on GitHub |
| 12 | [teloxide/teloxide](https://github.com/teloxide/teloxide) | Rust | State Machines (`dptree`), Safety | High-safety Rust framework using explicit dialogue state machines. | **Pattern** | Explicit conversation state cleanup on menu switch / cancel to prevent stale states. | Verify on GitHub |
| 13 | [KaratekHD/Nemesis](https://github.com/KaratekHD/Nemesis) | Python | Modular Group Mgmt, Custom Filters | SQLAlchemy-backed modular group management bot for extensible plugins. | **Pattern** | Independent pluggable protection modules wired via `ProtectionManager`. | Verify on GitHub |

---

## 2. Anti-Spam, Anti-Flood, Anti-Raid & CAPTCHA (Categories 3, 4, 5, 6, 7)

| # | Repository | Stack | Categories | Summary (Metadata-Level) | PHP Suitability | Concepts Adapted in V4 | License |
|---|---|---|---|---|---|---|---|
| 14 | [1inch/shieldy](https://github.com/1inch/shieldy) | TS | CAPTCHA, Join Protection | Battle-tested Telegram CAPTCHA verification fork restricting new joiners until verified. | **Pattern** | Atomic join restriction, locked CAPTCHA button to target user ID, timeout cleanup. | Verify on GitHub |
| 15 | [backmeupplz/shieldy](https://github.com/backmeupplz/shieldy) | TS | CAPTCHA, Welcome Cleanup | Original Shieldy anti-spam CAPTCHA bot. | **Pattern** | Auto-deleting CAPTCHA/service prompts after pass or timeout. | Verify on GitHub |
| 16 | [teknologi-umum/captcha](https://github.com/teknologi-umum/captcha) | Go | Challenge Verification, Timeout | Multi-challenge anti-bot verification service for Telegram groups. | **Pattern** | Multiple CAPTCHA types and strict expiration handling. | Verify on GitHub |
| 17 | [shouvikkkk/tg-shield](https://github.com/shouvikkkk/tg-shield) | Python | Anti-Spam, Moderation | Lightweight Telegram group shield bot. | **Pattern** | Fast pre-filter before expensive checks. | Verify on GitHub |
| 18 | [devharborhq/telegram-guard](https://github.com/devharborhq/telegram-guard) | Python | Raid Protection, Flood, Link Scan | Anti-spam & safety bot with join verification, flood/raid guard, and URL inspection. | **Pattern** | Combined anti-raid window + link inspection layering. | Verify on GitHub |
| 19 | [neo-devnull/telegram-anti-raid](https://github.com/neo-devnull/telegram-anti-raid) | Python/TS | Anti-Raid | Dedicated Telegram anti-raid protection repository. | **Pattern** | Join-burst detection threshold & temporary lockdown recovery. | Verify on GitHub |
| 20 | [federicotorrielli/antibot-telegram-bot](https://github.com/federicotorrielli/antibot-telegram-bot) | Python | Anti-Bot Join Guard | Bot focused on stopping automated bot joins in groups. | **Pattern** | Immediate bot-account evaluation during join events. | Verify on GitHub |
| 21 | [umputun/tg-spam](https://github.com/umputun/tg-spam) | Go | Anti-Spam Classifier, Raids | Dedicated anti-spam engine combining heuristics and classification for Telegram groups. | **Pattern** | Multi-stage pipeline: fast local checks before LLM classifier. | Verify on GitHub |
| 22 | [nosial/SpamProtectionBot](https://github.com/nosial/SpamProtectionBot) | Java/Kotlin | Phishing, Abuse, Multi-Tier Actions | Spam/phishing protection bot with tiered responses (notify, delete, ban). | **Pattern** | Tiered per-group policy actions and structured logging. | Verify on GitHub |
| 23 | [TheHamkerCat/SpamProtectionRobot](https://github.com/TheHamkerCat/SpamProtectionRobot) | Python | Moderation, Anti-Spam, NSFW | Popular open-source Telegram anti-spam and moderation robot. | **Pattern** | Separating NSFW/scam/insult categories with per-group toggles. | Verify on GitHub |
| 24 | [yangsheng6810/simple-anti-spam-bot](https://github.com/yangsheng6810/simple-anti-spam-bot) | Rust | High-Speed Filter, Delete+Ban | Minimalist fast string-matching anti-spam bot using Teloxide. | **Pattern** | Fast-path deterministic deletion before AI escalation. | Verify on GitHub |
| 25 | [J-Rios/TLG_AntiJoin2SpamBot](https://github.com/J-Rios/TLG_AntiJoin2SpamBot) | Python | New Member Restrictions | Restricts new joiners from posting URLs/media during an initial probation window. | **Pattern** | Configurable new-member restriction window settings. | Verify on GitHub |

---

## 3. Profanity, Arabic Offensive Language & Unicode Obfuscation (Categories 8, 9, 10)

| # | Repository | Stack | Categories | Summary (Metadata-Level) | PHP Suitability | Concepts Adapted in V4 | License |
|---|---|---|---|---|---|---|---|
| 26 | [uxbertlabs/arabic_bad_dirty_word_filter_list](https://github.com/uxbertlabs/arabic_bad_dirty_word_filter_list) | Data | Arabic Profanity | Public Arabic offensive word filter dataset. | **Concept** | Dictionary normalization + exception allowlist to cut false positives. | Verify on GitHub |
| 27 | [ASammour/bad-words-AR](https://github.com/ASammour/bad-words-AR) | Data | Arabic Profanity | Arabic bad-words resource list. | **Concept** | Multi-dialect Arabic root/normalization awareness. | Verify on GitHub |
| 28 | [shammur/arabic_offensive_language_detection](https://github.com/shammur/arabic_offensive_language_detection) | Python/NLP | Arabic Offensive Detection | Research repository for Arabic offensive/hate language detection. | **Concept** | Context-aware AI classification to separate insults from quoted/educational text. | Verify on GitHub |
| 29 | [amirshnll/Persian-Swear-Words](https://github.com/amirshnll/Persian-Swear-Words) | Data | Persian/Arabic Script Folding | Regional swear-word list illustrating Arabic/Persian character variant overlap. | **Concept** | Folding Persian digits (`۰-۹`), `ي/ی`, `ك/ک`, `ة/ه` inside `InputSanitizer`. | Verify on GitHub |
| 30 | [opensecurity/confusables-inspector](https://github.com/opensecurity/confusables-inspector) | Python/Sec | Unicode Confusables, Homoglyphs | Utility analyzing Unicode homoglyphs and confusable characters. | **Pattern** | Confusable folding + stripping decorative symbols/combining marks/math alphanumerics. | Verify on GitHub |
| 31 | [snguyenthanh/better_profanity](https://github.com/snguyenthanh/better_profanity) | Python | Obfuscation & Leetspeak Filtering | Fast profanity detector handling leetspeak and character substitution. | **Pattern** | Two-pass normalized + compact obfuscated matching pipeline (`k*s*m*k` -> compact match). | Verify on GitHub |

---

## 4. Mandatory Subscription (Force-Sub) & Join Verification (Category 16)

| # | Repository | Stack | Categories | Summary (Metadata-Level) | PHP Suitability | Concepts Adapted in V4 | License |
|---|---|---|---|---|---|---|---|
| 32 | [xditya/ForceSub](https://github.com/xditya/ForceSub) | Python | Force-Sub, Bot Admin Check | Telegram force-subscribe bot verifying channel membership before bot use. | **Pattern** | `getChat` + `getChatMember` verification before activating a mandatory channel/group. | Verify on GitHub |
| 33 | [StarkBotsIndustries/ForceSubscribeBot](https://github.com/StarkBotsIndustries/ForceSubscribeBot) | Python | Force-Sub, Group/Channel Gate | Force-subscribe bot supporting inline "Check again" buttons. | **Pattern** | Safe multi-source check loop with explicit actionable errors instead of silent drops. | Verify on GitHub |
| 34 | [viperadnan-git/force-subscribe-telegram-bot](https://github.com/viperadnan-git/force-subscribe-telegram-bot) | Python | Force-Sub, Admin Setup | Force-subscribe bot handling channel IDs and admin verification. | **Pattern** | Accepting forwarded channel messages, numeric `-100...` IDs, usernames, and public URLs. | Verify on GitHub |

---

## 5. AI Moderation & Natural Social Interaction Bots (Categories 17, 18, 19, 20, 21, 24, 25)

| # | Repository | Stack | Categories | Summary (Metadata-Level) | PHP Suitability | Concepts Adapted in V4 | License |
|---|---|---|---|---|---|---|---|
| 35 | [kiselas/next_antibot](https://github.com/kiselas/next_antibot) | Python | AI/LLM Spam Classifier | Self-hosted Telegram anti-spam bot with pluggable LLM classifiers (OpenAI, OpenRouter, Anthropic, Ollama). | **Pattern** | Multi-provider LLM moderation with bounded error handling (never treat API error as clean decision). | Verify on GitHub |
| 36 | [ma2za/telegram-llm-bot](https://github.com/ma2za/telegram-llm-bot) | Python | LLM Group Interaction, Memory | Telegram bot connecting LLMs for contextual conversations. | **Pattern** | Cooldowns, frequency caps, quiet mode, and strict bot-loop prevention for `SocialInteractionService`. | Verify on GitHub |

*(Additional public references surfaced during research: `siakinnik/TelegramSubscriptionBot`, `sudoAlireza/AnyAIChat`, `PopAxe/Tgram`, `Viprasol-Tech/telegram-ai-bot`, `chrhaeusler/llm-telegram-bot`.)*

---

## 6. Key Architectural Takeaways Applied to Sentinel AI Guard V4

1. **Multi-method Mandatory Subscription resolution** (from #32–#34 & Bot API 7+ docs): Accept `@username`, `t.me/name`, `http(s)://t.me/name`, `https://t.me/name/123` (strip post ID), numeric IDs (`-100...`/`-...`), `forward_origin` + legacy `forward_from_chat`, and `/subadd` inside the target group. Explicitly refuse private invite links (`t.me/+CODE` / `joinchat/CODE`) with clear instructions instead of mangling them into `@+CODE`. Deduplicate by `chat_id` or normalized `url`.
2. **Staged Moderation Pipeline** (from #18, #21, #24, #28–#31, #35): Normalize (Arabic-Indic + Persian digits, decorative Unicode, combining marks, zero-width, leetspeak, homoglyphs) -> fast deterministic profanity/exception pass -> contextual AI evaluation (distinguishing insults vs quotes/education) -> bounded failure handling (log errors cleanly, never fake success).
3. **Independent Reply-Based Command Message Tracking** (from #1, #6, #9): Always keep `$targetMsgId` (replied message) and `$adminMsgId` (moderator instruction) strictly separate. Support deleting the offending target message by default (`delete_target_on_ai_command = 1`, configurable) alongside independent `delete_admin_ai_command`. Confirm actions only after Telegram confirms success.
4. **Controlled Social AI Interaction** (from #36): Per-group enable/disable, auto-greeting / greeting reply / question reply toggles, percentage frequency cap, per-user & per-group cooldowns, hourly cap via `flood_tracker`, allowed languages, exempt users, quiet mode, and configurable personality/tone — strictly after moderation so it never interferes with enforcement.
5. **Complete Welcome & Goodbye Lifecycle** (from #6, #9, #14–#15): Support `chat_member` + `left_chat_member` with 60s dedup, random message variations (`variations_json`), welcome stickers (`sendSticker`) + photos, auto-delete timer, inline buttons, and admin preview before saving.
6. **Strict Role-Gated Inline Admin UI** (from #1, #4, #10–#12): Never expose global `Bot Settings` or admin stats buttons on `/start` or main menu to ordinary users or delegated group admins; enforce server-side checks on every callback route (`m:bot`, `m:stats`, `m:groups`, `m:prot`, `m:users`). Balance `/start` with readable captions and tidy mobile-friendly 1- and 2-column button rows.
