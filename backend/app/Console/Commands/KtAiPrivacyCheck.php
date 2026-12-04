<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\ProblemReport;
use App\Support\TicketAlerts;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * NO AI CALL SHIPS UNLISTED (2026-12-04, Anthony: "with the AI being used for kiddietrac how do we keep all this data that
 * is being used private to kiddietrac and not fed back into the AI world - full sweep"; approved: a new-feature guard).
 *
 * resources/ai-data-register.txt lists every PHP file that talks to an AI service and what it sends. This check fails
 * (exit 1; scheduled runs also file a high-priority ticket and bell + email the platform admins, like the leak guard)
 * when:
 *   1. UNLISTED - a file under app/ names an AI host or sends the Anthropic version header but has no register line;
 *   2. STALE    - a register line's file no longer calls AI (or is gone);
 *   3. BYPASS   - a file that calls AI also uses curl / stream contexts / file_get_contents('https://...') / its own
 *                 Guzzle client: the agency off-switch, the test-agency block and name masking live in Laravel Http's
 *                 global middleware (AiConfig::registerHttp), so a call around it would leave unmasked;
 *   4. BROWSER  - an AI host appears in front-end code (portal JS/HTML, marketing site): browser-side AI is not allowed;
 *   5. REGISTER - a line is malformed, repeated, uses a data category outside the list, or names the wrong provider;
 *   6. MASKING  - AiConfig::registerHttp() stops calling AiNameMask::register(), or boot stops calling registerHttp().
 *
 * --path / --register / --js point the check at a fixture (to prove the failure branches without writing into app/);
 * any of them, or --no-alert, means no ticket or alert.
 */
final class KtAiPrivacyCheck extends Command
{
    protected $signature = 'kt:ai-privacy-check
        {--quiet-ok : print nothing when everything is listed and safe}
        {--no-alert : never file a ticket or alert (manual runs)}
        {--path= : the app directory to scan (default: app/); register paths are relative to its parent}
        {--register= : the register file (default: resources/ai-data-register.txt)}
        {--js=* : front-end directories or files to scan (default: the portal and the marketing site)}';

    protected $description = 'Fail when code calls an AI service without being in the AI data register, bypasses the Http middleware, or calls AI from the browser';

    public const REGISTER = 'resources/ai-data-register.txt';

    private const TICKET_SUBJECT = 'AI privacy check: unlisted or unsafe AI call';

    /** Hosts (and one header) that mean "this talks to an AI service", and who the provider is. */
    private const HOSTS = [
        'api\.anthropic\.com' => 'Anthropic',
        'anthropic[-]version' => 'Anthropic',   // the header; written [-] so this file does not match itself
        'telnyx\.com/v2/ai' => 'Telnyx',
        'api\.openai\.com' => 'OpenAI',
        'openai\.azure\.com' => 'Azure OpenAI',
        'generativelanguage\.googleapis\.com' => 'Google Gemini',
        'aiplatform\.googleapis\.com' => 'Google Vertex AI',
        'api\.deepgram\.com' => 'Deepgram',
        'api\.assemblyai\.com' => 'AssemblyAI',
        'api\.elevenlabs\.io' => 'ElevenLabs',
        'api\.x\.ai' => 'xAI',
        'bedrock-runtime\.[a-z0-9-]+\.amazonaws\.com' => 'AWS Bedrock',
        'api\.mistral\.ai' => 'Mistral',
        'api\.cohere\.(?:ai|com)' => 'Cohere',
        'api\.replicate\.com' => 'Replicate',
        'api-inference\.huggingface\.co|router\.huggingface\.co' => 'Hugging Face',
        'openrouter\.ai' => 'OpenRouter',
        'api\.groq\.com' => 'Groq',
        'api\.together\.xyz' => 'Together',
        'api\.deepseek\.com' => 'DeepSeek',
        'api\.perplexity\.ai' => 'Perplexity',
    ];

    /** Ways to send a request around Laravel's Http client (and so around its global middleware). */
    private const BYPASS = '/curl_init\s*\(|curl_exec\s*\(|curl_multi_exec\s*\(|stream_context_create\s*\(|fsockopen\s*\(|file_get_contents\s*\(\s*[\'"]https?:\/\/|new\s+\\\\?GuzzleHttp\\\\Client\b|new\s+Client\s*\(/';

    public const CATEGORIES = ['names', 'birth date', 'health/incident', 'child photos', 'documents/ID', 'emails/messages',
        'observations', 'call audio', 'billing', 'staff records', 'business contacts', 'aggregate only', 'public text',
        'nothing (infrastructure)'];

    /** @var string[] */
    private array $fail = [];

    public function handle(): int
    {
        $fixture = $this->option('path') || $this->option('register') || $this->option('js');
        $appDir = rtrim((string) ($this->option('path') ?: base_path('app')), '/');
        $root = dirname($appDir);
        $regFile = (string) ($this->option('register') ?: base_path(self::REGISTER));
        if (! is_dir($appDir)) {
            $this->error("No such directory: $appDir");
            return self::FAILURE;
        }

        $hostRe = '#' . implode('|', array_map(fn ($h) => '(?:' . $h . ')', array_keys(self::HOSTS))) . '#i';
        $register = $this->readRegister($regFile);

        // 1 + 3: every PHP file under app/ that talks to AI.
        $callers = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($appDir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $path = $f->getPathname();
            if (! str_ends_with($path, '.php') || preg_match('/\.bak|\.orig|\.old/i', $f->getFilename())) continue;
            $src = (string) @file_get_contents($path);
            $providers = $this->providers($src);
            if (! $providers) continue;
            $rel = ltrim(substr($path, strlen($root)), '/');
            $callers[$rel] = $providers;
            if (! isset($register[$rel])) {
                $this->fail[] = "UNLISTED $rel calls " . implode(' + ', $providers) . ': add a line to ' . self::REGISTER . ' with the feature and the data it sends';
            } elseif (! in_array($register[$rel]['provider'], $providers, true)) {
                $this->fail[] = "REGISTER $rel is listed as {$register[$rel]['provider']} but calls " . implode(' + ', $providers);
            }
            if (preg_match_all(self::BYPASS, $src, $m, PREG_OFFSET_CAPTURE)) {
                foreach ($m[0] as [$hit, $off]) {
                    $line = substr_count(substr($src, 0, $off), "\n") + 1;
                    $this->fail[] = "BYPASS $rel:$line uses " . trim($hit) . ' in a file that calls AI: use Illuminate\Support\Facades\Http so AiConfig::registerHttp (off-switch, test block, name masking) applies';
                }
            }
        }

        // 2: stale register lines.
        foreach ($register as $rel => $r) {
            if (! isset($callers[$rel])) {
                $this->fail[] = "STALE register line {$r['line']}: $rel " . (is_file($root . '/' . $rel) ? 'no longer calls AI' : 'does not exist') . ': remove the line';
            }
        }

        // 4: AI hosts in front-end code.
        $jsTargets = $this->option('js') ?: [base_path('../parent-portal'), base_path('../../public_html')];
        $scanned = 0;
        foreach ($jsTargets as $t) {
            foreach ($this->frontFiles((string) $t) as $file) {
                $scanned++;
                $src = (string) @file_get_contents($file);
                if (preg_match($hostRe, $src, $m)) {
                    $this->fail[] = "BROWSER $file names {$m[0]}: AI must be called from the server, never the browser";
                }
            }
        }

        // 6: the protection itself is still wired. Every call site's name masking depends on AiConfig::registerHttp()
        // calling AiNameMask::register(), and on the app calling registerHttp() at boot. Checked on the real app only
        // (a fixture --path has no AiConfig of its own unless it brings one).
        $cfg = $appDir . '/Support/AiConfig.php';
        if (is_file($cfg) || ! $fixture) {
            $src = (string) @file_get_contents($cfg);
            $body = preg_match('/function\s+registerHttp\s*\([^)]*\)[^{]*\{(.*?)\n    \}/s', $src, $m) ? $m[1] : '';
            if ($body === '') {
                $this->fail[] = 'MASKING AiConfig::registerHttp() not found: the Http middleware (off-switch, name masking) has no home';
            } elseif (! preg_match('/\bAiNameMask::register\s*\(/', preg_replace('#//[^\n]*|/\*.*?\*/#s', '', $body))) {
                $this->fail[] = 'MASKING AiConfig::registerHttp() no longer calls AiNameMask::register(): names would reach the AI unmasked';
            }
            $prov = $appDir . '/Providers/AppServiceProvider.php';
            if (! $fixture || is_file($prov)) {
                $p = preg_replace('#//[^\n]*|/\*.*?\*/#s', '', (string) @file_get_contents($prov));
                if (! preg_match('/AiConfig::registerHttp\s*\(/', $p)) {
                    $this->fail[] = 'MASKING AppServiceProvider no longer calls AiConfig::registerHttp() at boot: no off-switch and no name masking';
                }
            }
        }

        if ($this->output->isVerbose() || (! $this->fail && ! $this->option('quiet-ok'))) {
            $rows = [];
            foreach ($register as $rel => $r) {
                $rows[] = [basename($rel, '.php'), mb_strimwidth($r['feature'], 0, 60, '…'), implode(', ', $r['data']), $r['provider']];
            }
            if ($this->output->isVerbose()) $this->table(['File', 'Feature', 'Data sent', 'Provider'], $rows);
        }

        if (! $this->fail) {
            if (! $this->option('quiet-ok')) {
                $this->info(sprintf('AI privacy check OK: %d AI-calling files, all listed with what they send; no bypass of the Http middleware; %d front-end files with no AI host.',
                    count($callers), $scanned));
            }
            return self::SUCCESS;
        }

        foreach ($this->fail as $f) $this->error('  ' . $f);
        $this->line(count($this->fail) . ' failure(s).');
        if (! $fixture && ! $this->option('no-alert')) $this->alertAdmins();

        return self::FAILURE;
    }

    /** @return string[] the providers this source calls */
    private function providers(string $src): array
    {
        $out = [];
        foreach (self::HOSTS as $re => $provider) {
            if (preg_match('#' . $re . '#i', $src)) $out[$provider] = true;
        }
        return array_keys($out);
    }

    /** @return array<string, array{feature:string, data:string[], provider:string, line:int}> */
    private function readRegister(string $file): array
    {
        $out = [];
        if (! is_file($file)) {
            $this->fail[] = "REGISTER missing: $file";
            return $out;
        }
        foreach (file($file, FILE_IGNORE_NEW_LINES) as $i => $line) {
            $n = $i + 1;
            $line = trim($line);
            if ($line === '' || $line[0] === '#') continue;
            $p = array_map('trim', explode('|', $line));
            if (count($p) !== 4 || in_array('', $p, true)) {
                $this->fail[] = "REGISTER line $n is not 'path | feature | data sent | provider': $line";
                continue;
            }
            [$path, $feature, $data, $provider] = $p;
            if (isset($out[$path])) {
                $this->fail[] = "REGISTER line $n repeats $path (first on line {$out[$path]['line']})";
                continue;
            }
            $cats = array_values(array_filter(array_map('trim', explode(',', $data)), fn ($c) => $c !== ''));
            foreach ($cats as $c) {
                if (! in_array($c, self::CATEGORIES, true)) {
                    $this->fail[] = "REGISTER line $n: unknown data category '$c' (use: " . implode(', ', self::CATEGORIES) . ')';
                }
            }
            if (! in_array($provider, array_values(self::HOSTS), true)) {
                $this->fail[] = "REGISTER line $n: unknown provider '$provider'";
            }
            $out[$path] = ['feature' => $feature, 'data' => $cats, 'provider' => $provider, 'line' => $n];
        }
        return $out;
    }

    /** Front-end files: .js / .html / .htm, no backups, no generated per-page copies of the marketing site. */
    private function frontFiles(string $target): \Generator
    {
        if (is_file($target)) {
            yield $target;
            return;
        }
        if (! is_dir($target)) return;
        $skip = '#/(?:p|blog|i18n|images|img|fonts|node_modules|vendor|backend|backups|site-archive|kiddietrac)(?:/|$)#';
        $it = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($target, \FilesystemIterator::SKIP_DOTS),
            fn ($cur) => ! ($cur->isDir() && preg_match($skip, '/' . $cur->getFilename() . '/'))
        ));
        foreach ($it as $f) {
            $name = $f->getFilename();
            if (preg_match('/\.(?:js|html?)$/i', $name) && ! preg_match('/\.bak|\.orig|\.old/i', $name)) yield $f->getPathname();
        }
    }

    /** A ticket + bell + email to the platform admins, once per distinct set of findings a day (like LeakGuard). */
    private function alertAdmins(): void
    {
        try {
            $sig = md5(implode("\n", $this->fail));
            if (Cache::get('kt-ai-privacy-check:sig') === $sig) return;
            Cache::put('kt-ai-privacy-check:sig', $sig, 86400);
            $body = "kt:ai-privacy-check found AI calls that are not listed in " . self::REGISTER . " with the data they send, or that are unsafe.\n\n"
                . implode("\n", array_slice($this->fail, 0, 80))
                . "\n\nRepro: php8.3 artisan kt:ai-privacy-check -v --no-alert";
            $ticket = ProblemReport::fileTicket(self::TICKET_SUBJECT, $body, null, null, 'high');
            $e = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
            $html = '<div style="font-family:Arial,sans-serif;max-width:760px;"><h2 style="font-size:18px;margin:0 0 8px;">' . $e(self::TICKET_SUBJECT) . '</h2>'
                . '<p style="font-size:14px;">Every AI call must be listed with the data it sends and go through the Http middleware (off-switch, name masking).</p><ul style="font-size:13px;padding-left:18px;">';
            foreach (array_slice($this->fail, 0, 60) as $l) $html .= '<li>' . $e($l) . '</li>';
            $html .= '</ul><p style="font-size:12px;color:#64748B;">Automated guard (kt:ai-privacy-check). Platform admins only.'
                . ($ticket ? ' Support ticket #' . (int) $ticket . '.' : '') . '</p></div>';
            TicketAlerts::bell((int) ($ticket ?: 0), 'AI privacy check: ' . count($this->fail) . ' finding(s)', mb_substr($this->fail[0], 0, 190));
            TicketAlerts::email('[KiddieTrac] ' . self::TICKET_SUBJECT, $html);
        } catch (Throwable $ex) {
            Log::error('[AI PRIVACY CHECK] alert failed: ' . $ex->getMessage());
        }
    }
}
