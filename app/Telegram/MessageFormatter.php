<?php

declare(strict_types=1);

namespace App\Telegram;

use App\Security\InputSanitizer;

/**
 * Formats messages safely for Telegram HTML mode with RTL support for Arabic.
 */
final class MessageFormatter
{
    public static function userMention(int $userId, string $name): string
    {
        $safeName = InputSanitizer::escapeHtml($name !== '' ? $name : (string) $userId);
        return "<a href=\"tg://user?id={$userId}\">{$safeName}</a>";
    }

    public static function toggleIcon(bool $enabled): string
    {
        return $enabled ? '✅' : '⛔';
    }

    public static function isRtl(string $lang): bool
    {
        return $lang === 'ar';
    }

    /**
     * Wrap message with Right-To-Left Mark when rendering Arabic so mixed tokens/numbers align cleanly.
     */
    public static function applyDirection(string $text, string $lang): string
    {
        if (!self::isRtl($lang)) {
            return $text;
        }
        return "\u{200F}" . $text;
    }

    /**
     * Interpolate welcome/goodbye template variables safely.
     *
     * @param array<string, string|int> $vars
     */
    public static function template(string $template, array $vars): string
    {
        $replacements = [];
        foreach ($vars as $key => $value) {
            $replacements['{' . $key . '}'] = (string) $value;
        }
        return strtr($template, $replacements);
    }

    public static function formatDuration(int $seconds, string $lang): string
    {
        if ($seconds <= 0) {
            return match ($lang) {
                'ar' => 'دائم',
                'es' => 'Permanente',
                'zh' => '永久',
                'ru' => 'Навсегда',
                default => 'Permanent',
            };
        }

        $days = intdiv($seconds, 86400);
        $hours = intdiv($seconds % 86400, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        $secs = $seconds % 60;

        $parts = [];
        if ($days > 0) {
            $parts[] = "{$days}" . match ($lang) {
                'ar' => ' يوم',
                'es' => 'd',
                'zh' => '天',
                'ru' => 'д',
                default => 'd',
            };
        }
        if ($hours > 0) {
            $parts[] = "{$hours}" . match ($lang) {
                'ar' => ' ساعة',
                'es' => 'h',
                'zh' => '小时',
                'ru' => 'ч',
                default => 'h',
            };
        }
        if ($minutes > 0) {
            $parts[] = "{$minutes}" . match ($lang) {
                'ar' => ' دقيقة',
                'es' => 'm',
                'zh' => '分钟',
                'ru' => 'м',
                default => 'm',
            };
        }
        if ($parts === [] && $secs > 0) {
            $parts[] = "{$secs}" . match ($lang) {
                'ar' => ' ثانية',
                'es' => 's',
                'zh' => '秒',
                'ru' => 'с',
                default => 's',
            };
        }

        return implode(' ', $parts);
    }

    /**
     * Generates a varied, natural, emoji-rich confirmation preserving the exact action & duration.
     */
    public static function variedModConfirmation(string $action, int $durationSeconds, string $lang): string
    {
        $dur = self::formatDuration($durationSeconds, $lang);
        $isTemp = $durationSeconds > 0;

        $pools = [
            'ar' => [
                'mute' => $isTemp ? [
                    "🔇 تم كتم العضو لمدة {dur}، وسيفك الكتم تلقائياً بعدها.",
                    "🤐 أبشر! تم تقييد العضو مؤقتاً ({dur}).",
                    "⏳ تمام، أصبح العضو مكتوماً الآن لمدة {dur}.",
                    "✅ تم تنفيذ الكتم بنجاح لمدة {dur} 🔇",
                ] : [
                    "🔇 تم كتم العضو بشكل دائم.",
                    "🤐 تم تقييد العضو عن الإرسال بنجاح.",
                    "✅ أبشر، تم تنفيذ الكتم على العضو 🔇",
                ],
                'unmute' => [
                    "🔊 تم فك الكتم عن العضو بنجاح!",
                    "✨ أبشر، يمكن للعضو المشاركة الآن.",
                    "✅ تم رفع التقييد عن العضو 🔓",
                ],
                'ban' => $isTemp ? [
                    "🚫 تم حظر العضو لمدة {dur}.",
                    "⛔ تم تنفيذ الحظر المؤقت لمدة {dur}.",
                    "✅ تم حظر العضو من المجموعة ({dur}) 🚫",
                ] : [
                    "🚫 تم حظر العضو نهائياً من المجموعة.",
                    "⛔ أبشر، تم حظر العضو بنجاح.",
                    "✅ تم إخراج العضو وحظره 🚫",
                ],
                'unban' => [
                    "🔓 تم فك الحظر عن العضو بنجاح.",
                    "✅ أصبح بإمكان العضو الانضمام مجدداً.",
                ],
                'kick' => [
                    "👢 تم طرد العضو من المجموعة بنجاح.",
                    "🚪 أبشر، تمت إزالة العضو من المجموعة.",
                    "✅ تم تنفيذ الطرد بنجاح 👢",
                ],
                'warn' => [
                    "⚠️ تم توجيه تحذير رسمي للعضو.",
                    "📝 سُجِّل تحذير جديد على العضو بنجاح.",
                    "✅ تم تحذير العضو، يرجى الالتزام بالقوانين ⚠️",
                ],
                'unwarn' => [
                    "🧹 تم مسح تحذير عن العضو بنجاح.",
                    "✅ تم تخفيض عدد تحذيرات العضو.",
                ],
                'delete' => [
                    "🗑 تم حذف الرسالة بنجاح.",
                    "✨ أبشر، تمت إزالة الرسالة.",
                    "✅ تم تنظيف الرسالة من المجموعة 🗑",
                ],
                'default' => [
                    "✅ تم تنفيذ الإجراء بنجاح.",
                    "👍 أبشر، تم التنفيذ!",
                    "✨ تم تطبيق القرار بنجاح.",
                ],
            ],
            'en' => [
                'mute' => $isTemp ? [
                    "🔇 Muted for {dur}. It will lift automatically afterwards.",
                    "🤐 Done! Member restricted for {dur}.",
                    "⏳ Got it — user is muted for {dur}.",
                    "✅ Temporary mute applied ({dur}) 🔇",
                ] : [
                    "🔇 Member muted permanently.",
                    "🤐 Done! User has been silenced.",
                    "✅ Mute applied successfully 🔇",
                ],
                'unmute' => [
                    "🔊 Unmuted! They can speak again.",
                    "✨ Done — restrictions lifted.",
                    "✅ User unmuted successfully 🔓",
                ],
                'ban' => $isTemp ? [
                    "🚫 Banned for {dur}.",
                    "⛔ Temporary ban applied ({dur}).",
                    "✅ User banned from the group for {dur} 🚫",
                ] : [
                    "🚫 Member banned permanently.",
                    "⛔ Done! User has been banned.",
                    "✅ Permanent ban applied 🚫",
                ],
                'unban' => [
                    "🔓 User unbanned successfully.",
                    "✅ Ban lifted — they may rejoin.",
                ],
                'kick' => [
                    "👢 Member removed from the group.",
                    "🚪 Done! User has been kicked.",
                    "✅ Kick executed successfully 👢",
                ],
                'warn' => [
                    "⚠️ Warning issued to the member.",
                    "📝 Official warning recorded.",
                    "✅ User warned — please follow the rules ⚠️",
                ],
                'unwarn' => [
                    "🧹 One warning cleared for this member.",
                    "✅ Warning removed successfully.",
                ],
                'delete' => [
                    "🗑 Message deleted.",
                    "✨ Got it — message removed.",
                    "✅ Cleaned up that message 🗑",
                ],
                'default' => [
                    "✅ Done! Action applied.",
                    "👍 Got it — executed successfully.",
                    "✨ Moderation action completed.",
                ],
            ],
            'es' => [
                'mute' => $isTemp ? [
                    "🔇 Silenciado por {dur}.",
                    "🤐 Listo, usuario restringido durante {dur}.",
                    "⏳ Mute temporal aplicado ({dur}) 🔇",
                ] : [
                    "🔇 Usuario silenciado permanentemente.",
                    "✅ Restricción aplicada 🔇",
                ],
                'unmute' => ["🔊 Silencio levantado con éxito.", "✅ El usuario ya puede escribir 🔓"],
                'ban' => $isTemp ? ["🚫 Baneado por {dur}.", "⛔ Baneo temporal aplicado ({dur})."] : ["🚫 Usuario baneado permanentemente.", "⛔ Baneo ejecutado."],
                'unban' => ["🔓 Baneo levantado.", "✅ Usuario desbaneado."],
                'kick' => ["👢 Usuario expulsado del grupo.", "🚪 Expulsión completada."],
                'warn' => ["⚠️ Advertencia registrada.", "📝 Usuario advertido."],
                'unwarn' => ["🧹 Advertencia eliminada.", "✅ Advertencia retirada."],
                'delete' => ["🗑 Mensaje eliminado.", "✨ Listo, mensaje borrado."],
                'default' => ["✅ Listo, acción ejecutada.", "👍 Hecho con éxito."],
            ],
            'zh' => [
                'mute' => $isTemp ? [
                    "🔇 已禁言 {dur}，到期后自动解除。",
                    "🤐 好的，已限制发言 {dur}。",
                    "⏳ 临时禁言已生效（{dur}）🔇",
                ] : [
                    "🔇 已永久禁言。",
                    "✅ 已限制该成员发言 🔇",
                ],
                'unmute' => ["🔊 已解除禁言！", "✅ 已恢复发言权限 🔓"],
                'ban' => $isTemp ? ["🚫 已封禁 {dur}。", "⛔ 临时封禁已执行（{dur}）。"] : ["🚫 已永久封禁。", "⛔ 封禁已执行。"],
                'unban' => ["🔓 已解除封禁。", "✅ 允许重新加入。"],
                'kick' => ["👢 已将成员移出群组。", "🚪 踢出操作已完成。"],
                'warn' => ["⚠️ 已发出警告。", "📝 警告已记录。"],
                'unwarn' => ["🧹 已撤销一次警告。", "✅ 警告已清除。"],
                'delete' => ["🗑 消息已删除。", "✨ 已清理该消息。"],
                'default' => ["✅ 已执行完毕。", "👍 操作成功。"],
            ],
            'ru' => [
                'mute' => $isTemp ? [
                    "🔇 Мут выдан на {dur}. Снимется автоматически.",
                    "🤐 Готово! Пользователь ограничен на {dur}.",
                    "⏳ Временный мут активен ({dur}) 🔇",
                ] : [
                    "🔇 Пользователь заглушён навсегда.",
                    "✅ Мут применён 🔇",
                ],
                'unmute' => ["🔊 Мут снят!", "✅ Пользователь снова может писать 🔓"],
                'ban' => $isTemp ? ["🚫 Бан выдан на {dur}.", "⛔ Временный бан применён ({dur})."] : ["🚫 Пользователь забанен навсегда.", "⛔ Бан выполнен."],
                'unban' => ["🔓 Бан снят.", "✅ Пользователь разбанен."],
                'kick' => ["👢 Пользователь кикнут из группы.", "🚪 Исключение выполнено."],
                'warn' => ["⚠️ Предупреждение выдано.", "📝 Варн записан."],
                'unwarn' => ["🧹 Одно предупреждение снято.", "✅ Варн удалён."],
                'delete' => ["🗑 Сообщение удалено.", "✨ Готово, сообщение убрано."],
                'default' => ["✅ Готово! Действие выполнено.", "👍 Успешно применено."],
            ],
        ];

        $langPool = $pools[$lang] ?? $pools['en'];
        $bucket = $action;
        if (str_starts_with($action, 'restrict_')) {
            $bucket = 'mute';
        }
        $choices = $langPool[$bucket] ?? $langPool['default'];
        $picked = $choices[random_int(0, count($choices) - 1)];
        return str_replace('{dur}', $dur, $picked);
    }
}
