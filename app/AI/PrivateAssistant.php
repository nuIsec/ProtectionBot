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
     *
     * @return array{understood: bool, target: string, field: string, value: int, summary: string, confidence: float}|null
     */
    private function fallbackIntentParser(string $text, string $lang): ?array
    {
        $l = mb_strtolower($text, 'UTF-8');
        $disable = (bool) preg_match('/(allow|enable photos|unblock|disable|turn off|اسمح|فعل|أوقف|ايقاف|عطل|permitir|desactivar|允许|关闭|разреши|отключи)/iu', $l);
        $isBlockRequest = (bool) preg_match('/(don\'t want|prevent|block|stop|no |ban |disable|امنع|لا اريد|منع|حظر|اقفل|evita|bloquea|prohibe|禁止|不允许|запрети|нельзя)/iu', $l);

        $map = [
            ['pattern' => '/(photo|image|pic|صور|صورة|foto|图片|фото)/iu', 'target' => 'protection', 'field' => 'media_block_photo', 'label_ar' => 'منع الصور', 'label_en' => 'Block Photos'],
            ['pattern' => '/(video|فيديو|فييديو|视频|видео)/iu', 'target' => 'protection', 'field' => 'media_block_video', 'label_ar' => 'منع الفيديو', 'label_en' => 'Block Videos'],
            ['pattern' => '/(sticker|ملصق|pegatina|贴纸|стикер)/iu', 'target' => 'protection', 'field' => 'media_block_sticker', 'label_ar' => 'منع الملصقات', 'label_en' => 'Block Stickers'],
            ['pattern' => '/(gif|animation|متحرك|动图|гиф)/iu', 'target' => 'protection', 'field' => 'media_block_gif', 'label_ar' => 'منع GIF', 'label_en' => 'Block GIFs'],
            ['pattern' => '/(link|url|روابط|رابط|enlace|链接|ссылк)/iu', 'target' => 'protection', 'field' => 'links_enabled', 'label_ar' => 'حماية الروابط', 'label_en' => 'Link Protection'],
            ['pattern' => '/(captcha|verify|تحقق|كابتشا|验证|капч)/iu', 'target' => 'captcha', 'field' => 'is_enabled', 'label_ar' => 'التحقق CAPTCHA', 'label_en' => 'CAPTCHA Verification'],
            ['pattern' => '/(flood|تكرار|فلوود|刷屏|флуд)/iu', 'target' => 'protection', 'field' => 'antiflood_enabled', 'label_ar' => 'مكافحة التكرار', 'label_en' => 'Anti-Flood'],
            ['pattern' => '/(spam|سبام|垃圾|спам)/iu', 'target' => 'protection', 'field' => 'antispam_enabled', 'label_ar' => 'مكافحة السبام', 'label_en' => 'Anti-Spam'],
            ['pattern' => '/(raid|هجوم|غارة|袭击|рейд)/iu', 'target' => 'protection', 'field' => 'antiraid_enabled', 'label_ar' => 'مكافحة الهجمات', 'label_en' => 'Anti-Raid'],
            ['pattern' => '/(media|وسائط|multimedia|媒体|медиа)/iu', 'target' => 'protection', 'field' => 'media_enabled', 'label_ar' => 'حماية الوسائط', 'label_en' => 'Media Protection'],
        ];

        foreach ($map as $entry) {
            if (preg_match($entry['pattern'], $l)) {
                $value = ($isBlockRequest || !$disable) ? 1 : 0;
                $summary = $lang === 'ar' ? $entry['label_ar'] : $entry['label_en'];
                return [
                    'understood' => true,
                    'target' => $entry['target'],
                    'field' => $entry['field'],
                    'value' => $value,
                    'summary' => $summary,
                    'confidence' => 0.85,
                ];
            }
        }
        return null;
    }
}
