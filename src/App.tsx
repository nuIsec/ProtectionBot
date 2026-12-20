/**
 * @license
 * SPDX-License-Identifier: Apache-2.0
 */

export default function App() {
  return (
    <main className="min-h-screen bg-slate-950 text-slate-100 flex items-center justify-center p-6">
      <div className="max-w-xl w-full border border-slate-800 bg-slate-900/70 rounded-lg p-8 space-y-5">
        <div className="space-y-1">
          <h1 className="text-2xl font-semibold tracking-tight text-white">
            Sentinel AI Guard
          </h1>
          <p className="text-sm text-slate-400">
            Pure PHP 8.2+ Telegram Group Management &amp; AI Protection Bot
          </p>
        </div>

        <p className="text-sm leading-relaxed text-slate-300">
          This project has no web dashboard or browser control panel. All
          administration, protection settings, language switching, and AI API
          key management operate exclusively inside private Telegram chats via
          native inline keyboards.
        </p>

        <div className="border-t border-slate-800 pt-4 space-y-2 text-xs font-mono text-slate-300">
          <div className="text-slate-400 font-sans font-medium mb-1">
            Server Setup (PHP 8.2+ &amp; MySQL/MariaDB)
          </div>
          <div className="bg-slate-950 border border-slate-800 rounded px-3 py-2">
            composer install --no-dev --optimize-autoloader
          </div>
          <div className="bg-slate-950 border border-slate-800 rounded px-3 py-2">
            php migrate.php
          </div>
          <div className="bg-slate-950 border border-slate-800 rounded px-3 py-2">
            php webhook.php
          </div>
        </div>
      </div>
    </main>
  );
}
