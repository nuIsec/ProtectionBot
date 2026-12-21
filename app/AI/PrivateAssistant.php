<?php

declare(strict_types=1);

namespace App\AI;

use App\Database\Repositories\GroupRepository;
use App\Languages\Translator;
use App\Security\Authorization;
use App\Security\CallbackGuard;
use App\Telegram\BotClient;
use App\Telegram\Keyboard;
use App\Telegram\MessageFormatter;

/**
 * Private AI Assistant for group configuration.
 * NEVER guesses which group to modify when multiple groups are available;
 * always responds with interactive group-selection and confirmation buttons.
 */
final class PrivateAssistant
{
    public function __construct(
        private readonly AIManager $aiManager,
        private readonly ContextManager $context,
        private readonly ActionParser $parser,
        private readonly GroupRepository $groupRepo,
        private readonly Authorization $auth,
        private readonly CallbackGuard $callbackGuard,
        private readonly BotClient $bot,
        private readonly Translator $translator
    ) {}

    public function handleMessage(int $userId, int $chatId, string $text, string $lang): void
    {
        $isSuper = $this->auth->isSuperAdmin($userId);
        $groups = $this->groupRepo->listAccessibleGroups($userId, $isSuper, 1, 20);
        if ($groups === []) {
            $this->bot->sendMessage($chatId, $this->translator->get('groups.empty', $lang));
            return;
        }

        // First try AI using the user's own personal keys; fallback to deterministic keyword parser
        $sysPrompt = $this->context->buildPrivateAssistantSystemPrompt($lang);
        $res = $this->aiManager->completeForOwner($userId, $sysPrompt, $text);
        $proposal = $res['ok'] ? $this->parser->parsePrivateAssistant($res['content']) : null;

        if ($proposal === null) {
            $proposal = $this->fallbackIntentParser($text, $lang);
        }

        if ($proposal === null) {
            $this->bot->sendMessage($chatId, $this->translator->get('ga.assistant_no_understand', $lang));
            return;
        }

        // Always ask user to confirm which group (if 1 group, go straight to confirm button — NEVER auto-apply!)
        if (count($groups) === 1) {
            $gid = (int) $groups[0]['chat_id'];
            $title = (string) $groups[0]['title'];
            $token = $this->callbackGuard->createToken($userId, 'assistant_apply', $gid, $proposal, 600);
            $kb = Keyboard::make()->row([
                Keyboard::btn($this->translator->get('common.confirm', $lang), "pa:{$token}:ok"),
                Keyboard::btn($this->translator->get('common.cancel', $lang), "pa:{$token}:no"),
            ]);
            $msg = $this->translator->get('ga.assistant_confirm', $lang, [
                'group' => $title,
                'summary' => $proposal['summary'],
            ]);
            $this->bot->sendMessage($chatId, MessageFormatter::applyDirection($msg, $lang), ['reply_markup' => $kb->toArray()]);
            return;
        }

        // Multiple groups: show interactive group picker buttons (never guess!)
        $token = $this->callbackGuard->createToken($userId, 'assistant_pick', null, $proposal, 600);
        $kb = Keyboard::make();
        foreach (array_slice($groups, 0, 12) as $g) {
            $gid = (int) $g['chat_id'];
            $title = mb_substr((string) $g['title'], 0, 32, 'UTF-8');
            $kb->row([Keyboard::btn("👥 {$title}", "pa:{$token}:g{$gid}")]);
        }
        $kb->row([Keyboard::btn($this->translator->get('common.cancel', $lang), "pa:{$token}:no")]);

        $msg = $this->translator->get('ga.assistant_pick_group', $lang, ['summary' => $proposal['summary']]);
        $this->bot->sendMessage($chatId, MessageFormatter::applyDirection($msg, $lang), ['reply_markup' => $kb->toArray()]);
    }

    /**
     * Deterministic fallback when the user hasn't configured an AI key yet.
     * Carefully separates polarity for `*_block_*` fields vs `*_enabled` toggles.
     *
     * @return array{understood: bool, target: string, field: string, value: int, summary: string, confidence: float}|null
     */
    public function fallbackIntentParser(string $text, string $lang): ?array
    {
        $l = mb_strtolower(trim($text), 'UTF-8');

        // Explicit negative phrases (disable protection / allow content / unblock)
        $isAllowContent = (bool) preg_match('/\b(allow|unblock|permit|enable\s+(photos|images|videos|stickers|gifs|links|media|voice|audio|docs?|files?)|let\s+.+\s+send)\b|(اسمح|السماح|افتح|فك\s+منع|فك\s+حظر|permitir|desbloquear|允许|开放|разреши|разблокируй)/iu', $l);
        $isDisableProtection = (bool) preg_match('/\b(disable|turn\s+off|stop\s+blocking|deactivate|remove\s+protection|off)\b|(عطل|عطّل|أوقف|ايقاف|إيقاف|اقفل\s+حماية|الغاء|إلغاء|ألغِ|desactivar|apagar|关闭|停用|禁用|отключи|выключи)/iu', $l);
        $isBlockContent = (bool) preg_match('/\b(don\'?t\s+want|don\'?t\s+allow|do\s+not\s+allow|prevent|block|forbid|ban|no\s+(photos|images|videos|stickers|gifs|links|media|voice|audio|docs?|files?))\b|(امنع|منع|لا\s*اريد|لا\s*أريد|لا\s*تسمح|حظر|احظر|bloquea|bloquear|prohibe|prohibir|evita|禁止|不允许|屏蔽|запрети|заблокируй|нельзя)/iu', $l);
        $isEnableProtection = (bool) preg_match('/\b(enable|turn\s+on|activate|start|protect|on)\b|(فعل|فعّل|تشغيل|شغل|شغّل|activar|encender|开启|启用|включи)/iu', $l);

        $map = [
            ['pattern' => '/(photo|image|pic|صور|صورة|foto|imagen|图片|照片|фото)/iu', 'target' => 'protection', 'field' => 'media_block_photo', 'is_block' => true, 'on_ar' => 'تفعيل منع الصور', 'off_ar' => 'تعطيل منع الصور (السماح بالصور)', 'on_en' => 'Enable Image Blocking', 'off_en' => 'Disable Image Blocking (Allow Photos)', 'on_es' => 'Bloquear Fotos', 'off_es' => 'Permitir Fotos', 'on_zh' => '开启屏蔽图片', 'off_zh' => '关闭屏蔽图片', 'on_ru' => 'Включить блок фото', 'off_ru' => 'Отключить блок фото'],
            ['pattern' => '/(video\s*note|round\s*video|فيديو\s*دائر)/iu', 'target' => 'protection', 'field' => 'media_block_video_note', 'is_block' => true, 'on_ar' => 'منع الفيديو الدائري', 'off_ar' => 'السماح بالفيديو الدائري', 'on_en' => 'Block Video Notes', 'off_en' => 'Allow Video Notes'],
            ['pattern' => '/(video|فيديو|vídeo|视频|видео)/iu', 'target' => 'protection', 'field' => 'media_block_video', 'is_block' => true, 'on_ar' => 'تفعيل منع الفيديو', 'off_ar' => 'تعطيل منع الفيديو', 'on_en' => 'Enable Video Blocking', 'off_en' => 'Disable Video Blocking'],
            ['pattern' => '/(sticker|ملصق|pegatina|贴纸|стикер)/iu', 'target' => 'protection', 'field' => 'media_block_sticker', 'is_block' => true, 'on_ar' => 'تفعيل منع الملصقات', 'off_ar' => 'تعطيل منع الملصقات', 'on_en' => 'Enable Sticker Blocking', 'off_en' => 'Disable Sticker Blocking'],
            ['pattern' => '/(gif|animation|متحرك|动图|гиф)/iu', 'target' => 'protection', 'field' => 'media_block_gif', 'is_block' => true, 'on_ar' => 'تفعيل منع GIF', 'off_ar' => 'تعطيل منع GIF', 'on_en' => 'Enable GIF Blocking', 'off_en' => 'Disable GIF Blocking'],
            ['pattern' => '/(voice|صوتي|فويس|voz|语音|голосов)/iu', 'target' => 'protection', 'field' => 'media_block_voice', 'is_block' => true, 'on_ar' => 'منع الرسائل الصوتية', 'off_ar' => 'السماح بالرسائل الصوتية', 'on_en' => 'Block Voice Messages', 'off_en' => 'Allow Voice Messages'],
            ['pattern' => '/(audio|صوت|موسيقى|аудио|音频)/iu', 'target' => 'protection', 'field' => 'media_block_audio', 'is_block' => true, 'on_ar' => 'منع الملفات الصوتية', 'off_ar' => 'السماح بالملفات الصوتية', 'on_en' => 'Block Audio Files', 'off_en' => 'Allow Audio Files'],
            ['pattern' => '/(document|file|ملف|مستند|documento|文件|документ)/iu', 'target' => 'protection', 'field' => 'media_block_document', 'is_block' => true, 'on_ar' => 'منع الملفات والمستندات', 'off_ar' => 'السماح بالملفات', 'on_en' => 'Block Documents', 'off_en' => 'Allow Documents'],
            ['pattern' => '/(link|url|روابط|رابط|enlace|链接|ссылк)/iu', 'target' => 'protection', 'field' => 'links_enabled', 'is_block' => false, 'on_ar' => 'تفعيل حماية الروابط', 'off_ar' => 'تعطيل حماية الروابط', 'on_en' => 'Enable Link Protection', 'off_en' => 'Disable Link Protection'],
            ['pattern' => '/(captcha|verify|تحقق|كابتشا|验证|капч)/iu', 'target' => 'captcha', 'field' => 'is_enabled', 'is_block' => false, 'on_ar' => 'تفعيل التحقق CAPTCHA', 'off_ar' => 'تعطيل التحقق CAPTCHA', 'on_en' => 'Enable CAPTCHA Verification', 'off_en' => 'Disable CAPTCHA Verification'],
            ['pattern' => '/(flood|تكرار|فلوود|刷屏|флуд)/iu', 'target' => 'protection', 'field' => 'antiflood_enabled', 'is_block' => false, 'on_ar' => 'تفعيل مكافحة التكرار', 'off_ar' => 'تعطيل مكافحة التكرار', 'on_en' => 'Enable Anti-Flood', 'off_en' => 'Disable Anti-Flood'],
            ['pattern' => '/(spam|سبام|垃圾|спам)/iu', 'target' => 'protection', 'field' => 'antispam_enabled', 'is_block' => false, 'on_ar' => 'تفعيل مكافحة السبام', 'off_ar' => 'تعطيل مكافحة السبام', 'on_en' => 'Enable Anti-Spam', 'off_en' => 'Disable Anti-Spam'],
            ['pattern' => '/(raid|هجوم|غارة|袭击|рейд)/iu', 'target' => 'protection', 'field' => 'antiraid_enabled', 'is_block' => false, 'on_ar' => 'تفعيل مكافحة الهجمات', 'off_ar' => 'تعطيل مكافحة الهجمات', 'on_en' => 'Enable Anti-Raid', 'off_en' => 'Disable Anti-Raid'],
            ['pattern' => '/(profanity|swear|bad\s*word|ألفاظ|الفاظ|شتائم|بذيئة|grosería|脏话|мат)/iu', 'target' => 'protection', 'field' => 'profanity_enabled', 'is_block' => false, 'on_ar' => 'تفعيل فلتر الألفاظ', 'off_ar' => 'تعطيل فلتر الألفاظ', 'on_en' => 'Enable Profanity Filter', 'off_en' => 'Disable Profanity Filter'],
            ['pattern' => '/(forward|تحويل|إعادة\s*توجيه|اعادة\s*توجيه|reenvío|转发|пересыл)/iu', 'target' => 'protection', 'field' => 'forward_enabled', 'is_block' => false, 'on_ar' => 'تفعيل منع التوجيه', 'off_ar' => 'تعطيل منع التوجيه', 'on_en' => 'Enable Forward Protection', 'off_en' => 'Disable Forward Protection'],
            ['pattern' => '/(media|وسائط|multimedia|媒体|медиа)/iu', 'target' => 'protection', 'field' => 'media_enabled', 'is_block' => false, 'on_ar' => 'تفعيل حماية الوسائط', 'off_ar' => 'تعطيل حماية الوسائط', 'on_en' => 'Enable Media Protection', 'off_en' => 'Disable Media Protection'],
            ['pattern' => '/(welcome|ترحيب|bienvenida|欢迎|приветств)/iu', 'target' => 'welcome', 'field' => 'is_enabled', 'is_block' => false, 'on_ar' => 'تفعيل الترحيب', 'off_ar' => 'تعطيل الترحيب', 'on_en' => 'Enable Welcome Messages', 'off_en' => 'Disable Welcome Messages'],
        ];

        foreach ($map as $entry) {
            if (!preg_match($entry['pattern'], $l)) {
                continue;
            }

            if ($entry['is_block']) {
                // For `media_block_*`: 1 = block/enable protection, 0 = allow/disable protection
                if ($isAllowContent) {
                    $value = 0;
                } elseif ($isBlockContent) {
                    $value = 1;
                } elseif ($isDisableProtection) {
                    $value = 0;
                } elseif ($isEnableProtection) {
                    $value = 1;
                } else {
                    $value = 1;
                }
            } else {
                // For `*_enabled`: 1 = enable, 0 = disable
                if ($isDisableProtection && !$isBlockContent) {
                    $value = 0;
                } elseif ($isAllowContent && !$isBlockContent) {
                    $value = 0;
                } elseif ($isEnableProtection || $isBlockContent) {
                    $value = 1;
                } else {
                    $value = 1;
                }
            }

            $prefix = $value === 1 ? 'on_' : 'off_';
            $summary = $entry[$prefix . $lang] ?? $entry[$prefix . 'en'] ?? $entry[$prefix . 'ar'];

            return [
                'understood' => true,
                'target' => $entry['target'],
                'field' => $entry['field'],
                'value' => $value,
                'summary' => $summary,
                'confidence' => 0.9,
            ];
        }
        return null;
    }
}
