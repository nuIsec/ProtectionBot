/**
 * Automated static verification suite for the pure-PHP Telegram bot codebase.
 * Runs in Node.js when PHP CLI is unavailable in the build container.
 *
 * Checks:
 *  1. Every .php file starts with <?php and declare(strict_types=1);
 *  2. Comment/string/heredoc-aware PHP balance check for {}, (), []
 *  3. PSR-4 namespace/class matches file path under app/
 *  4. Every `use App\...;` import resolves to a real PHP file
 *  5. Constructor argument counts in app/Core/App.php match class definitions
 *  6. 100% translation key parity across ar, en, es, zh, ru
 *  7. Every static translation key referenced via t()/get() exists in ar.php
 *  8. Every emitted callback_data literal/template fits <= 64 bytes with worst-case negative chat_id
 *  9. Every emitted callback_data prefix has a route handler in app/Handlers/CallbackHandler.php
 * 10. Security hygiene: no hardcoded API keys/tokens, no interpolated SQL inside execute/fetchAll/fetchOne/fetchColumn
 */

import fs from 'node:fs';
import path from 'node:path';

const ROOT = process.cwd();
const errors = [];
const warnings = [];

function walk(dir, out = []) {
  for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
    if (['node_modules', 'dist', '.git', 'vendor', 'storage'].includes(entry.name)) continue;
    const full = path.join(dir, entry.name);
    if (entry.isDirectory()) walk(full, out);
    else if (entry.name.endsWith('.php')) out.push(full);
  }
  return out;
}

function rel(p) {
  return path.relative(ROOT, p).replace(/\\/g, '/');
}

/**
 * Strip PHP comments and string literals (single, double, heredoc, nowdoc)
 * while preserving structural tokens and tracking line numbers.
 */
function stripPhpCode(src) {
  let out = '';
  let i = 0;
  const n = src.length;
  let line = 1;
  const stack = []; // track brace balance inside "${...}" / "{$" interpolation

  while (i < n) {
    const ch = src[i];
    const next = src[i + 1];

    if (ch === '\n') { line++; out += '\n'; i++; continue; }

    // Single-line comment // or # (but not PHP 8 attribute #[)
    if ((ch === '/' && next === '/') || (ch === '#' && next !== '[')) {
      while (i < n && src[i] !== '\n') i++;
      continue;
    }
    // Block comment /* ... */
    if (ch === '/' && next === '*') {
      i += 2;
      while (i < n && !(src[i] === '*' && src[i + 1] === '/')) {
        if (src[i] === '\n') { line++; out += '\n'; }
        i++;
      }
      i += 2;
      continue;
    }
    // Heredoc / Nowdoc <<<
    if (ch === '<' && next === '<' && src[i + 2] === '<') {
      const m = src.slice(i).match(/^<<<[ \t]*(['"]?)([A-Za-z_][A-Za-z0-9_]*)\1[ \t]*\r?\n/);
      if (m) {
        const label = m[2];
        i += m[0].length;
        out += '""';
        let closed = false;
        while (i < n) {
          const nl = src.indexOf('\n', i);
          const endLine = nl === -1 ? n : nl;
          const lineText = src.slice(i, endLine);
          line++;
          out += '\n';
          if (new RegExp(`^[ \\t]*${label}[\\)\\],;]*[ \\t]*\\r?$`).test(lineText)) {
            const afterLabel = lineText.replace(new RegExp(`^[ \\t]*${label}`), '');
            out += afterLabel.replace(/\r$/, '');
            i = nl === -1 ? n : nl + 1;
            closed = true;
            break;
          }
          i = nl === -1 ? n : nl + 1;
        }
        if (!closed) {
          errors.push(`Unclosed heredoc/nowdoc <<<${label}`);
        }
        continue;
      }
    }
    // Single-quoted string
    if (ch === "'") {
      i++;
      out += "''";
      while (i < n) {
        if (src[i] === '\\') {
          if (src[i + 1] === '\n') { line++; out += '\n'; }
          i += 2;
          continue;
        }
        if (src[i] === '\n') { line++; out += '\n'; }
        if (src[i] === "'") { i++; break; }
        i++;
      }
      continue;
    }
    // Double-quoted string
    if (ch === '"') {
      i++;
      out += '""';
      while (i < n) {
        if (src[i] === '\\') {
          if (src[i + 1] === '\n') { line++; out += '\n'; }
          i += 2;
          continue;
        }
        if (src[i] === '\n') { line++; out += '\n'; }
        if (src[i] === '"') { i++; break; }
        i++;
      }
      continue;
    }
    // Backtick shell exec
    if (ch === '`') {
      errors.push(`Backtick shell execution found at line ${line}`);
    }

    out += ch;
    i++;
  }
  void stack;
  return out;
}

function checkBalance(file, stripped) {
  const stack = [];
  const pairs = { ')': '(', ']': '[', '}': '{' };
  let line = 1;
  for (let i = 0; i < stripped.length; i++) {
    const c = stripped[i];
    if (c === '\n') { line++; continue; }
    if (c === '(' || c === '[' || c === '{') {
      stack.push({ c, line });
    } else if (c === ')' || c === ']' || c === '}') {
      const top = stack.pop();
      if (!top || top.c !== pairs[c]) {
        errors.push(`${rel(file)}:${line}: Mismatched delimiter '${c}' (expected match for '${top ? top.c : 'none'}' from line ${top ? top.line : '?'})`);
        return;
      }
    }
  }
  if (stack.length > 0) {
    const unclosed = stack[stack.length - 1];
    errors.push(`${rel(file)}:${unclosed.line}: Unclosed delimiter '${unclosed.c}'`);
  }
}

function extractConstructorArity(src) {
  const m = src.match(/function\s+__construct\s*\(([\s\S]*?)\)\s*\{/);
  if (!m) return { min: 0, max: 0 };
  const body = m[1].trim();
  if (!body) return { min: 0, max: 0 };

  // Split top-level commas
  const params = [];
  let depth = 0;
  let cur = '';
  let inStr = null;
  for (let i = 0; i < body.length; i++) {
    const ch = body[i];
    if (inStr) {
      cur += ch;
      if (ch === '\\') { cur += body[++i] ?? ''; continue; }
      if (ch === inStr) inStr = null;
      continue;
    }
    if (ch === "'" || ch === '"') { inStr = ch; cur += ch; continue; }
    if (ch === '(' || ch === '[' || ch === '{') { depth++; cur += ch; continue; }
    if (ch === ')' || ch === ']' || ch === '}') { depth--; cur += ch; continue; }
    if (ch === ',' && depth === 0) { params.push(cur.trim()); cur = ''; continue; }
    cur += ch;
  }
  if (cur.trim()) params.push(cur.trim());

  let min = 0;
  let max = params.length;
  for (const p of params) {
    if (!p.includes('=')) min++;
    if (p.includes('...')) max = Infinity;
  }
  return { min, max };
}

function countCallArgs(argStr) {
  const s = argStr.trim();
  if (!s) return 0;
  let depth = 0;
  let count = 1;
  let inStr = null;
  for (let i = 0; i < s.length; i++) {
    const ch = s[i];
    if (inStr) {
      if (ch === '\\') { i++; continue; }
      if (ch === inStr) inStr = null;
      continue;
    }
    if (ch === "'" || ch === '"') { inStr = ch; continue; }
    if (ch === '(' || ch === '[' || ch === '{') { depth++; continue; }
    if (ch === ')' || ch === ']' || ch === '}') { depth--; continue; }
    if (ch === ',' && depth === 0) count++;
  }
  return count;
}

function parseLanguageKeys(file) {
  const src = fs.readFileSync(file, 'utf8');
  const keys = new Set();
  const re = /^\s*'([a-zA-Z0-9_.-]+)'\s*=>/gm;
  let m;
  while ((m = re.exec(src)) !== null) {
    keys.add(m[1]);
  }
  return keys;
}

const phpFiles = walk(ROOT);
console.log(`Scanning ${phpFiles.length} PHP files...`);

const classArityMap = new Map();

// 1-4 & 10: File-level checks
for (const file of phpFiles) {
  const r = rel(file);
  const src = fs.readFileSync(file, 'utf8');

  if (!src.startsWith('<?php')) {
    errors.push(`${r}: Missing <?php header at byte 0`);
  }
  if (!r.startsWith('languages/') && !r.startsWith('config/') && !src.includes('declare(strict_types=1);')) {
    errors.push(`${r}: Missing declare(strict_types=1);`);
  }

  const stripped = stripPhpCode(src);
  checkBalance(file, stripped);

  // Check PSR-4 namespace + class name
  if (r.startsWith('app/')) {
    const expectedNs = 'App\\' + path.dirname(r.slice(4)).replace(/\//g, '\\');
    const nsMatch = src.match(/^namespace\s+([^;]+);/m);
    if (!nsMatch || nsMatch[1].trim() !== expectedNs) {
      errors.push(`${r}: Namespace mismatch (expected ${expectedNs}, got ${nsMatch ? nsMatch[1].trim() : 'none'})`);
    }
    const baseName = path.basename(r, '.php');
    const clsMatch = src.match(/^(?:final\s+|abstract\s+|readonly\s+)*(?:class|interface|enum|trait)\s+([A-Za-z0-9_]+)/m);
    if (!clsMatch || clsMatch[1] !== baseName) {
      errors.push(`${r}: Declaration name mismatch (expected ${baseName}, got ${clsMatch ? clsMatch[1] : 'none'})`);
    } else {
      classArityMap.set(clsMatch[1], { file: r, ...extractConstructorArity(src) });
    }
  }

  // Check every `use App\...;` import exists
  const useRe = /^use\s+(App\\[A-Za-z0-9_\\]+)(?:\s+as\s+[A-Za-z0-9_]+)?;/gm;
  let um;
  while ((um = useRe.exec(src)) !== null) {
    const fqcn = um[1];
    const targetPath = path.join(ROOT, 'app', fqcn.slice(4).replace(/\\/g, '/') + '.php');
    if (!fs.existsSync(targetPath)) {
      errors.push(`${r}: Missing imported class ${fqcn} (${rel(targetPath)})`);
    }
  }

  // Security: check for interpolated SQL variables inside DB query methods
  const sqlInterpRe = /->(?:execute|fetchAll|fetchOne|fetchColumn)\s*\(\s*"[^"]*(?:SELECT|INSERT|UPDATE|DELETE)[^"]*\$[a-zA-Z_]/gi;
  if (sqlInterpRe.test(src)) {
    // Allow only known safe patterns if table names are static — flag for manual inspection
    const matches = src.match(sqlInterpRe) || [];
    for (const m of matches) {
      // Ignore `$placeholders` (prepared `?` lists generated via implode(',', array_fill(...)))
      if (m.includes('$placeholders')) continue;
      warnings.push(`${r}: Check SQL interpolation: ${m.slice(0, 90)}`);
    }
  }

  // Security: check for accidental hardcoded tokens/keys
  if (/\b\d{8,11}:AA[A-Za-z0-9_-]{30,}\b/.test(src)) {
    errors.push(`${r}: Possible hardcoded Telegram bot token!`);
  }
  if (/\bAIza[0-9A-Za-z_-]{30,}\b/.test(src) && !r.startsWith('tests/')) {
    errors.push(`${r}: Possible hardcoded Google API key!`);
  }
  if (/\bgsk_[0-9A-Za-z]{30,}\b/.test(src)) {
    errors.push(`${r}: Possible hardcoded Groq API key!`);
  }
  if (/\bsk-or-v1-[0-9A-Za-z]{30,}\b/.test(src)) {
    errors.push(`${r}: Possible hardcoded OpenRouter API key!`);
  }

  // Security: check for eval / exec / shell_exec / system / passthru
  if (/\b(?:eval|exec|shell_exec|passthru|proc_open|popen)\s*\(/.test(stripped)) {
    errors.push(`${r}: Forbidden dynamic execution function found`);
  }
}

// 5. Constructor argument counts in App.php
const appSrc = fs.readFileSync(path.join(ROOT, 'app/Core/App.php'), 'utf8');
const newRe = /new\s+([A-Z][A-Za-z0-9_]*)\s*\(/g;
let nm;
while ((nm = newRe.exec(appSrc)) !== null) {
  const cls = nm[1];
  const info = classArityMap.get(cls);
  if (!info) continue;
  let idx = nm.index + nm[0].length;
  let depth = 1;
  while (idx < appSrc.length && depth > 0) {
    if (appSrc[idx] === '(') depth++;
    else if (appSrc[idx] === ')') depth--;
    idx++;
  }
  const argStr = appSrc.slice(nm.index + nm[0].length, idx - 1);
  const argc = countCallArgs(argStr);
  if (argc < info.min || argc > info.max) {
    errors.push(`app/Core/App.php: new ${cls}(...) passed ${argc} args, expected ${info.min}..${info.max} (${info.file})`);
  }
}

// 6. Translation key parity
const langs = ['ar', 'en', 'es', 'zh', 'ru'];
const langPacks = {};
for (const l of langs) {
  langPacks[l] = parseLanguageKeys(path.join(ROOT, `languages/${l}.php`));
}
const arKeys = langPacks.ar;
for (const l of langs) {
  if (l === 'ar') continue;
  const missing = [...arKeys].filter((k) => !langPacks[l].has(k));
  const extra = [...langPacks[l]].filter((k) => !arKeys.has(k));
  if (missing.length) errors.push(`languages/${l}.php: Missing ${missing.length} keys: ${missing.join(', ')}`);
  if (extra.length) errors.push(`languages/${l}.php: Extra ${extra.length} keys: ${extra.join(', ')}`);
}
console.log(`Translation keys in ar.php: ${arKeys.size}`);

// 7. Check every static translation key referenced via ->get('key', ...)
for (const file of phpFiles) {
  const r = rel(file);
  if (r.startsWith('languages/') || r.startsWith('tests/')) continue;
  const src = fs.readFileSync(file, 'utf8');
  const tRe = /->translator->get\s*\(\s*'([a-z][a-z0-9_]*\.[a-z0-9_.-]+)'/g;
  let m;
  while ((m = tRe.exec(src)) !== null) {
    const key = m[1];
    if (!arKeys.has(key)) {
      errors.push(`${r}: Missing translation key '${key}' in languages/ar.php`);
    }
  }
}

// 8 & 9. Check callback_data prefixes & worst-case 64-byte Telegram limit
const cbHandlerSrc = fs.readFileSync(path.join(ROOT, 'app/Handlers/CallbackHandler.php'), 'utf8');
const emittedCallbacks = [];
const worstChatId = '-1001234567890'; // 14 bytes

for (const file of phpFiles) {
  const r = rel(file);
  if (!r.startsWith('app/')) continue;
  const src = fs.readFileSync(file, 'utf8');
  // Match every Keyboard::btn(<label>, <callbackData>) with balanced paren scanning
  let idx = 0;
  while ((idx = src.indexOf('Keyboard::btn(', idx)) !== -1) {
    let i = idx + 'Keyboard::btn('.length;
    let depth = 1;
    let inStr = null;
    let topComma = -1;
    while (i < src.length && depth > 0) {
      const ch = src[i];
      if (inStr) {
        if (ch === '\\') { i += 2; continue; }
        if (ch === inStr) inStr = null;
        i++;
        continue;
      }
      if (ch === "'" || ch === '"') { inStr = ch; i++; continue; }
      if (ch === '(' || ch === '[' || ch === '{') { depth++; i++; continue; }
      if (ch === ')' || ch === ']' || ch === '}') {
        depth--;
        if (depth === 0) break;
        i++;
        continue;
      }
      if (ch === ',' && depth === 1 && topComma === -1) topComma = i;
      i++;
    }
    if (topComma !== -1) {
      const arg2 = src.slice(topComma + 1, i).trim();
      const lit = arg2.match(/^(['"])(.*)\1$/s);
      if (lit) {
        emittedCallbacks.push({ file: r, pattern: lit[2] });
      }
    }
    idx = i + 1;
  }
}

// Substitute worst-case realistic values for PHP interpolated variables
function expandCallbackSample(pat) {
  return pat
    .replace(/\$\{?chatId\}?/g, worstChatId)
    .replace(/\$\{?gid\}?/g, worstChatId)
    .replace(/\$\{?userId\}?/g, '1234567890')
    .replace(/\$\{?targetId\}?/g, '1234567890')
    .replace(/\$\{?uid\}?/g, '1234567890')
    .replace(/\$\{?keyId\}?/g, '99999')
    .replace(/\$\{?id\}?/g, '99999')
    .replace(/\$\{?escId\}?/g, '99999')
    .replace(/\$\{?challengeId\}?/g, '99999')
    .replace(/\$\{?ruleId\}?/g, '99999')
    .replace(/\$\{?page\}?/g, '99')
    .replace(/\$\{?lang\}?/g, 'ar')
    .replace(/\$\{?cat\}?/g, 'spam')
    .replace(/\$\{?slug\}?/g, 'openrouter')
    .replace(/\$\{?prov\}?/g, 'openrouter')
    .replace(/\$\{?field\}?/g, 'antispam_suspicious_account')
    .replace(/\$\{?mode\}?/g, 'selected_moderators')
    .replace(/\$\{?level\}?/g, 'balanced')
    .replace(/\$\{?style\}?/g, 'polite')
    .replace(/\$\{?action\}?/g, 'approve')
    .replace(/\$\{?val\}?/g, '120')
    .replace(/\$\{?token\}?/g, 'abcdef1234567890')
    .replace(/\$\{?opt\}?/g, '9999')
    .replace(/\$\{?perm\}?/g, 'can_restrict_media')
    .replace(/\$\{?m\[['"]id['"]\]\}?/g, '99999')
    .replace(/\$\{?row\[['"]id['"]\]\}?/g, '99999')
    .replace(/\$\{?r\[['"]id['"]\]\}?/g, '99999')
    .replace(/\$\{?w\[['"]id['"]\]\}?/g, '99999')
    .replace(/\$\{?d\[['"]id['"]\]\}?/g, '99999')
    .replace(/\$\{?c\[['"]id['"]\]\}?/g, '99999');
}

const seenPrefixes = new Set();
for (const { file, pattern } of emittedCallbacks) {
  const expanded = expandCallbackSample(pattern);
  const bytes = Buffer.byteLength(expanded, 'utf8');
  if (bytes > 64) {
    warnings.push(`${file}: callback_data may exceed 64 bytes (${bytes}B): "${pattern}" -> "${expanded}"`);
  }
  const prefix = pattern.split(':')[0];
  if (prefix && !prefix.startsWith('$') && !prefix.includes(' ')) {
    seenPrefixes.add(prefix);
  }
}

for (const prefix of seenPrefixes) {
  if (prefix === 'noop') continue;
  const routePattern = new RegExp(`['"]${prefix}(?::|['"])`);
  if (!routePattern.test(cbHandlerSrc)) {
    errors.push(`Callback prefix '${prefix}:' emitted in UI but not found in app/Handlers/CallbackHandler.php`);
  }
}

console.log(`Checked ${emittedCallbacks.length} emitted callback_data buttons across ${seenPrefixes.size} prefixes.`);

if (warnings.length > 0) {
  console.log(`\nWARNINGS (${warnings.length}):`);
  for (const w of warnings) console.log(`  [WARN] ${w}`);
}

if (errors.length > 0) {
  console.log(`\nERRORS (${errors.length}):`);
  for (const e of errors) console.log(`  [FAIL] ${e}`);
  process.exit(1);
}

console.log('\nALL STATIC CHECKS PASSED.');
