<?php

declare(strict_types=1);

/**
 * Standalone PHP 8.2+ verification suite for Sentinel AI Guard.
 *
 * Usage:
 *   php tests/run_checks.php
 *
 * Tests pure components without requiring live Telegram or AI API calls.
 * If .env has valid DB credentials, also runs a non-destructive DB connectivity check.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

$basePath = dirname(__DIR__);
$composerAutoload = $basePath . '/vendor/autoload.php';
if (is_file($composerAutoload)) {
    require $composerAutoload;
} else {
    require $basePath . '/app/Core/Autoloader.php';
    \App\Core\Autoloader::register($basePath . '/app');
}

use App\AI\ActionParser;
use App\AI\ModerationEngine;
use App\AI\PrivateAssistant;
use App\Core\Config;
use App\Core\Env;
use App\Database\Connection;
use App\Languages\Translator;
use App\Moderation\DurationParser;
use App\Security\Crypto;
use App\Security\InputSanitizer;
use App\Services\AutoReplyService;
use App\Services\MandatorySubMiddleware;
use App\Services\SocialInteractionService;
use App\Services\WelcomeService;
use App\Telegram\BotClient;
use App\Telegram\CommandRegistry;
use App\Telegram\Keyboard;
use App\Telegram\MessageFormatter;

$passed = 0;
$failed = 0;

$check = static function (string $name, bool $condition, string $detail = '') use (&$passed, &$failed): void {
    if ($condition) {
        $passed++;
        echo "[PASS] {$name}\n";
    } else {
        $failed++;
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
};

// 1. PHP Version & Extensions
$check('PHP version >= 8.2', version_compare(PHP_VERSION, '8.2.0', '>='));
foreach (['curl', 'json', 'mbstring', 'openssl', 'pdo', 'pdo_mysql'] as $ext) {
    $check("Extension loaded: {$ext}", extension_loaded($ext));
}

// 2. Crypto (AES-256-GCM roundtrip & tamper rejection)
$appKey = 'base64:' . base64_encode(random_bytes(32));
$crypto = new Crypto($appKey);
$secret = 'sk-test-sensitive-api-key-123456';
$ciphertext = $crypto->encrypt($secret);
$check('Crypto encrypts non-plaintext', $ciphertext !== $secret && !str_contains($ciphertext, 'sensitive'));
$check('Crypto decrypt roundtrip', $crypto->decrypt($ciphertext) === $secret);

$tampered = substr($ciphertext, 0, -4) . 'AAAA';
$tamperRejected = false;
try {
    $crypto->decrypt($tampered);
} catch (\Throwable) {
    $tamperRejected = true;
}
$check('Crypto rejects tampered ciphertext', $tamperRejected);

// 3. DurationParser across Arabic, English, Spanish, Chinese, Russian
$check('DurationParser Arabic 2 hours', DurationParser::parseToSeconds('لمدة ساعتين') === 7200);
$check('DurationParser Arabic 1 day', DurationParser::parseToSeconds('يوم واحد') === 86400);
$check('DurationParser English 30m', DurationParser::parseToSeconds('mute 30m') === 1800);
$check('DurationParser English 2 days', DurationParser::parseToSeconds('ban for 2 days') === 172800);
$check('DurationParser Spanish 15 minutos', DurationParser::parseToSeconds('15 minutos') === 900);
$check('DurationParser Chinese 3 hours', DurationParser::parseToSeconds('3小时') === 10800);
$check('DurationParser Russian 45 минут', DurationParser::parseToSeconds('45 минут') === 2700);
$check('DurationParser unspecified returns 0', DurationParser::parseToSeconds('forever') === 0);

// 4. InputSanitizer (normalization, redaction, SSRF, ReDoS)
$obf = InputSanitizer::normalizeForMatching('كـــلـمـةَ تـجـربـة');
$check('InputSanitizer strips Arabic diacritics & tatweel', $obf === 'كلمه تجربه', "got: {$obf}");

$redacted = InputSanitizer::redactSecrets('Authorization: Bearer AIzaSyABCDEF12345678901234567890123456');
$check('InputSanitizer redacts secrets', !str_contains($redacted, 'AIzaSyABCDEF'));

$check('InputSanitizer blocks localhost SSRF', !InputSanitizer::isSafePublicHost('127.0.0.1'));
$check('InputSanitizer blocks private 10.x SSRF', !InputSanitizer::isSafePublicHost('10.0.0.5'));
$check('InputSanitizer blocks metadata IP SSRF', !InputSanitizer::isSafePublicHost('169.254.169.254'));
$check('InputSanitizer blocks .local SSRF', !InputSanitizer::isSafePublicHost('internal.local'));
$check('InputSanitizer rejects nested quantifier regex', !InputSanitizer::isSafeRegex('(a+)+$'));
$check('InputSanitizer accepts simple regex', InputSanitizer::isSafeRegex('\bspam\b'));

// 5. ActionParser (strict JSON allowlist & prompt injection clamping)
$parser = new ActionParser();
$validJson = '{"action":"mute","category":"insults","confidence":0.92,"reason":"Direct insult","language":"en"}';
$parsed = $parser->parseAutoModeration($validJson, 'ar');
$check('ActionParser parses valid auto moderation', $parsed['action'] === 'mute' && $parsed['category'] === 'insults' && $parsed['confidence'] === 0.92);

$fenced = "```json\n{\"action\":\"drop_all_tables\",\"confidence\":9.5,\"reason\":\"injected\"}\n```";
$clamped = $parser->parseAutoModeration($fenced, 'ar');
$check('ActionParser rejects unknown action', $clamped['action'] === 'none', "got: {$clamped['action']}");
$check('ActionParser clamps confidence <= 1.0', $clamped['confidence'] <= 1.0);

$adminCmd = $parser->parseAdminCommand('{"action":"mute","duration_seconds":0,"delete_target":true,"reason":"spam"}', 'mute 30m', 'en');
$check('ActionParser falls back to DurationParser', $adminCmd['action'] === 'mute' && $adminCmd['duration_seconds'] === 1800);

$configParsed = $parser->parsePrivateAssistant('{"understood":true,"target":"protection","field":"links_block_external","value":1,"summary":"Block external links"}');
$check('ActionParser parses private assistant action', $configParsed !== null && $configParsed['target'] === 'protection' && $configParsed['field'] === 'links_block_external');

$badConfig = $parser->parsePrivateAssistant('{"understood":true,"target":"database","field":"drop","value":1}');
$check('ActionParser rejects unauthorized assistant target', $badConfig === null);

// 6. Translator (all 5 languages & Arabic default parity)
$translator = new Translator($basePath . '/languages', 'ar', null);
$langs = ['ar', 'en', 'es', 'zh', 'ru'];
$basePack = require $basePath . '/languages/ar.php';
$baseKeys = array_keys($basePack);
$check('Arabic default language pack non-empty', count($baseKeys) > 100, 'count=' . count($baseKeys));

foreach ($langs as $lang) {
    $pack = require $basePath . "/languages/{$lang}.php";
    $missing = array_diff($baseKeys, array_keys($pack));
    $extra = array_diff(array_keys($pack), $baseKeys);
    $check(
        "Language pack parity: {$lang}",
        count($missing) === 0 && count($extra) === 0,
        'missing=' . implode(',', array_slice($missing, 0, 5)) . ' extra=' . implode(',', array_slice($extra, 0, 5))
    );
}
$check('Translator normalizes unknown lang to Arabic default', $translator->normalizeLang('xx') === 'ar');

// 7. Keyboard (64-byte callback_data safety)
$btn = Keyboard::btn('Test', 'm:home');
$check('Keyboard creates valid inline button', ($btn['text'] ?? '') === 'Test' && ($btn['callback_data'] ?? '') === 'm:home');
$truncated = Keyboard::btn('Overflow', str_repeat('x', 80));
$check('Keyboard enforces <=64-byte callback_data', strlen($truncated['callback_data'] ?? '') === 64);
$badUrl = Keyboard::url('Bad', 'javascript:alert(1)');
$check('Keyboard rejects non-HTTP URL button', isset($badUrl['callback_data']) && !isset($badUrl['url']));

// 7b. CommandRegistry (scoped & localized Telegram command menus)
$dummyBot = new BotClient('123456:TEST_TOKEN_DO_NOT_USE');
$registry = new CommandRegistry($dummyBot, $translator, null, []);
foreach ($langs as $lang) {
    $pub = $registry->buildCommands($lang, false);
    $adm = $registry->buildCommands($lang, true);
    $pubNames = array_column($pub, 'command');
    $admNames = array_column($adm, 'command');
    $check("CommandRegistry public excludes admin ({$lang})", in_array('start', $pubNames, true) && in_array('help', $pubNames, true) && !in_array('admin', $pubNames, true));
    $check("CommandRegistry admin includes admin ({$lang})", in_array('start', $admNames, true) && in_array('admin', $admNames, true) && in_array('help', $admNames, true));
    $allNonEmpty = true;
    foreach (array_merge($pub, $adm) as $c) {
        if (trim($c['description']) === '' || strlen($c['description']) > 256) {
            $allNonEmpty = false;
        }
    }
    $check("CommandRegistry descriptions valid ({$lang})", $allNonEmpty);
}

// 7c. V3 Checks: PrivateAssistant polarity, obfuscated profanity, Arabic word durations, AutoReply language detection
$assistantRef = new \ReflectionClass(PrivateAssistant::class);
$assistant = $assistantRef->newInstanceWithoutConstructor();
$paDis = $assistant->fallbackIntentParser('disable image protection', 'en');
$check('PrivateAssistant disable image protection -> 0', $paDis !== null && $paDis['field'] === 'media_block_photo' && $paDis['value'] === 0);
$paAllow = $assistant->fallbackIntentParser('allow photos', 'en');
$check('PrivateAssistant allow photos -> 0', $paAllow !== null && $paAllow['field'] === 'media_block_photo' && $paAllow['value'] === 0);
$paBlock = $assistant->fallbackIntentParser('block photos', 'en');
$check('PrivateAssistant block photos -> 1', $paBlock !== null && $paBlock['field'] === 'media_block_photo' && $paBlock['value'] === 1);
$paArDis = $assistant->fallbackIntentParser('عطل منع الصور', 'ar');
$check('PrivateAssistant Arabic disable photo block -> 0', $paArDis !== null && $paArDis['field'] === 'media_block_photo' && $paArDis['value'] === 0);

$check('InputSanitizer strips symbol obfuscation k*smk', InputSanitizer::normalizeForMatching('k*smk') === 'ksmk');
$check('InputSanitizer strips Arabic symbol obfuscation', InputSanitizer::normalizeForMatching('ك*سمك') === 'كسمك');
$check('InputSanitizer strips Arabic tatweel obfuscation', InputSanitizer::normalizeForMatching('كسمـك') === 'كسمك');
$check('InputSanitizer collapses spaced letters', InputSanitizer::normalizeAggressive('f u c k') === 'fuck');
$check('InputSanitizer folds Cyrillic homoglyph', str_contains(InputSanitizer::normalizeForMatching('аbc'), 'abc'));

$check('DurationParser Arabic reply mute 3 hours', DurationParser::parseToSeconds('مكتومه وافتح الكتم بعد 3 ساعات') === 10800);
$check('DurationParser Arabic quarter hour', DurationParser::parseToSeconds('ربع ساعة') === 900);
$check('AutoReplyService detects Arabic', AutoReplyService::detectLanguage('السلام عليكم') === 'ar');
$check('AutoReplyService detects Chinese', AutoReplyService::detectLanguage('你好') === 'zh');
$check('AutoReplyService detects Russian', AutoReplyService::detectLanguage('привет') === 'ru');
$check('AutoReplyService detects Spanish', AutoReplyService::detectLanguage('hola amigo') === 'es');
$check('AutoReplyService detects English', AutoReplyService::detectLanguage('hello there') === 'en');
$check('MessageFormatter varied confirmation non-empty', trim(MessageFormatter::variedModConfirmation('mute', 10800, 'ar')) !== '');

// 7d. V4 Checks: MandatorySub parsing, obfuscation, Persian digits, colloquial commands, Social AI, Welcome templates
$msPublic = MandatorySubMiddleware::parseIdentifierInput('https://t.me/my_channel/42?single');
$check('MandatorySub parses public post URL', $msPublic['ok'] === true && $msPublic['target'] === '@my_channel');
$msPrivPost = MandatorySubMiddleware::parseIdentifierInput('https://t.me/c/1234567890/15');
$check('MandatorySub parses private post URL to -100 ID', $msPrivPost['ok'] === true && $msPrivPost['target'] === -1001234567890);
$msInvite = MandatorySubMiddleware::parseIdentifierInput('https://t.me/+AbCdEfGhIjK123');
$check('MandatorySub rejects private invite link explicitly', $msInvite['ok'] === false && $msInvite['reason'] === 'private_invite_link');
$msJoinchat = MandatorySubMiddleware::parseIdentifierInput('https://t.me/joinchat/AbCdEfGhIjK');
$check('MandatorySub rejects joinchat link explicitly', $msJoinchat['ok'] === false && $msJoinchat['reason'] === 'private_invite_link');
$msArId = MandatorySubMiddleware::parseIdentifierInput('-١٠٠١٢٣٤٥٦٧٨٩٠');
$check('MandatorySub parses Arabic-Indic numeric chat ID', $msArId['ok'] === true && $msArId['target'] === -1001234567890);

$check('InputSanitizer strips decorative stars & bullets', InputSanitizer::normalizeForMatching('ك★س•م⚡ك') === 'كسمك');
$check('InputSanitizer folds Arabic-Indic digits', InputSanitizer::normalizeForMatching('١٢٣') === '123');
$check('InputSanitizer folds Persian digits', InputSanitizer::normalizeForMatching('۴۵۶') === '456');

$check('DurationParser English three hours', DurationParser::parseToSeconds('mute this user for three hours') === 10800);
$check('DurationParser Arabic ساعة', DurationParser::parseToSeconds('اكتمه ساعة') === 3600);
$check('DurationParser Persian digits 2 hours', DurationParser::parseToSeconds('۲ ساعة') === 7200);

$cmdKick = ModerationEngine::parseAdminCommandText('طلعه برا الجروب', 'ar');
$check('ModerationEngine parses colloquial Arabic kick', $cmdKick !== null && $cmdKick['action'] === 'kick');
$cmdMute = ModerationEngine::parseAdminCommandText('Mute this user for three hours', 'en');
$check('ModerationEngine parses English 3h mute', $cmdMute !== null && $cmdMute['action'] === 'mute' && $cmdMute['duration_seconds'] === 10800);
$cmdDel = ModerationEngine::parseAdminCommandText('حذفه', 'ar');
$check('ModerationEngine parses Arabic delete', $cmdDel !== null && $cmdDel['action'] === 'delete' && $cmdDel['delete_target'] === true);

$socGreet = SocialInteractionService::classifyMessage('السلام عليكم شباب', 'en');
$check('SocialInteractionService classifies Arabic greeting', $socGreet !== null && $socGreet['kind'] === 'greeting' && $socGreet['lang'] === 'ar');
$socQ = SocialInteractionService::classifyMessage('How does this group work?', 'ar');
$check('SocialInteractionService classifies English question', $socQ !== null && $socQ['kind'] === 'question' && $socQ['lang'] === 'en');
$socCmd = SocialInteractionService::classifyMessage('/start', 'ar');
$check('SocialInteractionService ignores slash commands', $socCmd === null);

$rendered = WelcomeService::renderTemplateString('Hi {first_name} in {group} ({count})!', ['title' => 'Devs', 'member_count' => 42], ['id' => 99, 'first_name' => 'Ali', 'last_name' => '']);
$check('WelcomeService renders template placeholders', str_contains($rendered, 'Ali') && str_contains($rendered, 'Devs') && str_contains($rendered, '42'));
$vars = WelcomeService::decodeVariations('["Hello!","Welcome!"]');
$check('WelcomeService decodes variations JSON', count($vars) === 2 && $vars[0] === 'Hello!');

// 8. Optional DB connectivity check when .env exists
if (is_file($basePath . '/.env')) {
    Env::load($basePath);
    $cfg = new Config(require $basePath . '/config/app.php');
    $dbName = (string) $cfg->get('db.database', '');
    if ($dbName !== '') {
        try {
            $db = Connection::fromConfig($cfg);
            $db->fetchColumn('SELECT 1');
            $check('MySQL/MariaDB connection', true);
        } catch (\Throwable $e) {
            $check('MySQL/MariaDB connection', false, $e->getMessage());
        }
    }
}

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
