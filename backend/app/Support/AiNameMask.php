<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * NAMES NEVER LEAVE FOR THE AI (2026-12-04, Anthony: "how do we keep all this data that is being used private to
 * kiddietrac and not fed back into the AI world" -> chose "Mask names").
 *
 * Every Claude request (POST api.anthropic.com .../messages: every AI feature, because they all use Laravel's Http
 * client) has the names of KiddieTrac's people - children (first / last / preferred), parents and staff (users),
 * emergency contacts and authorised pickups - swapped for codes like Child_K7Q2X / Adult_P3K9M just before it leaves.
 * The codes are swapped back in the reply before any feature reads it.
 *
 *  - Lossless: a code always comes back as the exact word it replaced, so a word that is both a name and an ordinary
 *    word ("Hope", "Sage", "Brown") reads the same afterwards even when it was masked by mistake.
 *  - Stable: the same word always gets the same code, so tool loops (Ask KiddieTrac: the model asks for "Child_K7Q2X",
 *    PHP receives the real name) and AiFresh's "don't repeat yourself" comparisons keep working.
 *  - Ordinary words: a capitalised name word is masked anywhere except at the start of a sentence when it is also an
 *    everyday word ("Will you…", "Hope they…"); a lowercase word is masked only when it is NOT an everyday word
 *    (educators type "emma played…", but "brown" in "brown paper" stays). Everyday = lowercase in the system word list
 *    (/usr/share/dict/american-english) or StoryPrivacy's list.
 *  - Registered LAST in AiConfig::registerHttp, so it is the step nearest the wire: the other middleware (thinking,
 *    AiFresh) sees and gets back real names.
 *  - Not masked (cannot be): photos and scanned documents (image bytes), and anything outside text fields.
 *  - kt:ai-privacy-check fails any AI call that bypasses the Http client, and so this mask.
 */
final class AiNameMask
{
    private const CACHE = 'ai:namemask:v1';

    /** Names that are also everyday words even if the system list misses them (from StoryPrivacy::WORDS). */
    private const EVERYDAY = ['will', 'may', 'hope', 'joy', 'grace', 'faith', 'june', 'april', 'august', 'summer', 'autumn',
        'winter', 'sunny', 'star', 'sky', 'rain', 'river', 'story', 'bill', 'mark', 'pat', 'art', 'chase', 'dawn', 'eve',
        'angel', 'honey', 'bear', 'brook', 'rose', 'lily', 'ivy', 'ruby', 'amber', 'olive', 'hazel', 'pearl', 'jade', 'sage',
        'max', 'king', 'young', 'brown', 'green', 'white', 'black', 'gray', 'grey', 'long', 'hall', 'wood', 'hill', 'love'];

    /** Never masked: product and place words a person might share. */
    private const NEVER = ['kiddietrac', 'ilearn', 'claude', 'canada', 'ontario', 'toronto'];

    /** Switch for tests (tinker): masking off for this process. */
    public static bool $off = false;

    /** The word -> [code, everyday] list, rebuilt every 5 minutes so a newly added person is covered soon after. */
    public static function dictionary(): array
    {
        return Cache::remember(self::CACHE, 300, function () {
            $role = [];   // lowercase word => 'Child' | 'Adult' (Child wins)
            $add = function (?string $full, string $r) use (&$role) {
                foreach (preg_split('/[\s,;\/()"]+/u', (string) $full, -1, PREG_SPLIT_NO_EMPTY) as $w) {
                    $w = trim($w, ".'’-");
                    $parts = array_unique(array_merge([$w], preg_split("/['’-]/u", $w, -1, PREG_SPLIT_NO_EMPTY)));
                    foreach ($parts as $p) {
                        $k = mb_strtolower($p);
                        if (mb_strlen($k) < 2 || ! preg_match('/^\p{L}[\p{L}\p{M}]*$/u', $k) || in_array($k, self::NEVER, true)) {
                            continue;
                        }
                        if (($role[$k] ?? null) !== 'Child') {
                            $role[$k] = $r;
                        }
                    }
                }
            };
            foreach (DB::table('children')->get(['first_name', 'last_name', 'preferred_name']) as $c) {
                $add($c->first_name, 'Child'); $add($c->last_name, 'Child'); $add($c->preferred_name, 'Child');
            }
            foreach (DB::table('users')->get(['first_name', 'last_name', 'preferred_name']) as $u) {
                $add($u->first_name, 'Adult'); $add($u->last_name, 'Adult'); $add($u->preferred_name, 'Adult');
            }
            foreach (DB::table('emergency_contacts')->pluck('name') as $n) $add($n, 'Adult');
            foreach (DB::table('authorized_pickups')->pluck('full_name') as $n) $add($n, 'Adult');

            $everyday = array_fill_keys(self::EVERYDAY, true);
            $f = @fopen('/usr/share/dict/american-english', 'r');
            if ($f) {
                while (($line = fgets($f)) !== false) {
                    $w = rtrim($line, "\r\n");
                    if ($w !== '' && isset($role[$w])) {   // lowercase entries only: "Emma" (capitalised) is a name, "brown" a word
                        $everyday[$w] = true;
                    }
                }
                fclose($f);
            }
            $out = []; $used = [];
            foreach ($role as $k => $r) {
                $n = 0;
                do {
                    $code = $r . '_' . strtoupper(substr(base_convert((string) crc32($k . '#' . $n), 10, 36) . 'XXXXX', 0, 5));
                    $n++;
                } while (isset($used[$code]));
                $used[$code] = true;
                $out[$k] = [$code, isset($everyday[$k])];
            }

            return $out;
        });
    }

    /** Masks one text; adds each code it used to $used (code => original word). */
    public static function maskText(string $text, array &$used): string
    {
        $dict = self::dictionary();
        if (! $dict || $text === '') {
            return $text;
        }

        $masked = preg_replace_callback('/(?<![\p{L}\p{M}\p{N}_])\p{L}[\p{L}\p{M}]+(?![\p{L}\p{M}\p{N}_])/u',
            function ($m) use ($dict, &$used, $text) {
                $w = $m[0][0];
                $k = mb_strtolower($w);
                if (! isset($dict[$k])) {
                    return $w;
                }
                [$code, $everyday] = $dict[$k];
                $lower = $w === $k;
                if ($lower && $everyday) {
                    return $w;     // "brown paper", "we hope"
                }
                if (! $lower && $everyday) {
                    // Capitalised everyday word at the start of a sentence: "Will you…" is not a name.
                    $before = (string) preg_replace('/[\s"\'“‘(]+$/u', '', substr($text, 0, $m[0][1]));
                    if ($before === '' || preg_match('/[.!?:\n]$/u', $before)) {
                        return $w;
                    }
                }
                if (! isset($used[$code])) {
                    $used[$code] = $w;   // the exact word (case kept) comes back
                }

                return $code . self::caseTag($w, $code, $used);
            }, $text, -1, $count, PREG_OFFSET_CAPTURE) ?? $text;

        // A whole name is ONE person: "Elijah Hughes-Shaw" -> one code, not three (the model read three codes in a row as
        // three people). Runs of codes joined by a space or hyphen become one code for the whole span.
        $one = '(?:Child|Adult)_[A-Z0-9]{5}\d{0,2}';
        return preg_replace_callback('/' . $one . '(?:[ -]' . $one . ')+/', function ($m) use (&$used) {
            $orig = preg_replace_callback('/(?:Child|Adult)_[A-Z0-9]{5}\d{0,2}/', fn ($c) => $used[$c[0]] ?? $c[0], $m[0]);
            $role = str_contains($m[0], 'Child_') ? 'Child' : 'Adult';
            for ($n = 0; $n < 20; $n++) {
                $code = $role . '_' . strtoupper(substr(base_convert((string) crc32('full#' . $orig . '#' . $n), 10, 36) . 'XXXXX', 0, 5));
                if (! isset($used[$code]) || $used[$code] === $orig) {
                    $used[$code] = $orig;

                    return $code;
                }
            }

            return $m[0];
        }, $masked) ?? $masked;
    }

    /**
     * One word can be written several ways ("Emma", "EMMA", "emma") but a code maps back to one. Different spellings
     * get their own code (suffix 2, 3…) so each comes back exactly as written.
     */
    private static function caseTag(string $w, string $code, array &$used): string
    {
        if ($used[$code] === $w) {
            return '';
        }
        for ($i = 2; $i < 20; $i++) {
            if (! isset($used[$code . $i]) || $used[$code . $i] === $w) {
                $used[$code . $i] = $w;

                return (string) $i;
            }
        }

        return '';
    }

    /** Masks a Messages API body (array). Only text fields; images, ids, tool names and model stay as they are. */
    public static function maskBody(array $body, array &$used): array
    {
        if (isset($body['system'])) {
            $body['system'] = is_string($body['system']) ? self::maskText($body['system'], $used) : self::maskBlocks($body['system'], $used);
        }
        if (isset($body['messages']) && is_array($body['messages'])) {
            foreach ($body['messages'] as $i => $msg) {
                if (isset($msg['content'])) {
                    $body['messages'][$i]['content'] = is_string($msg['content'])
                        ? self::maskText($msg['content'], $used) : self::maskBlocks($msg['content'], $used);
                }
            }
        }
        if ($used) {
            $note = 'Names: in this conversation each person\'s name is written as a name code, such as Child_K7Q2X for a child or '
                . 'Adult_P3K9M for an adult. Each code IS that person\'s name and is turned back into the real name automatically '
                . 'after you reply. So write the code exactly as written wherever the name belongs (with \'s for possessives), '
                . 'unchanged in every language. Never mention codes, placeholders or privacy, never say a name is unknown, and never '
                . 'invent a name.';
            if (! isset($body['system'])) {
                $body['system'] = $note;
            } elseif (is_string($body['system'])) {
                $body['system'] = rtrim($body['system']) . "\n\n" . $note;
            } elseif (is_array($body['system'])) {
                $body['system'][] = ['type' => 'text', 'text' => $note];
            }
        }

        return $body;
    }

    /** Content blocks: text, tool_use input, tool_result content (string or blocks), documents' text sources. */
    private static function maskBlocks($blocks, array &$used)
    {
        if (! is_array($blocks)) {
            return $blocks;
        }
        foreach ($blocks as $i => $b) {
            if (! is_array($b)) {
                continue;
            }
            $type = $b['type'] ?? '';
            if (isset($b['text']) && is_string($b['text'])) {
                $blocks[$i]['text'] = self::maskText($b['text'], $used);
            }
            if ($type === 'tool_use' && isset($b['input'])) {
                $blocks[$i]['input'] = self::maskDeep($b['input'], $used);
            }
            if ($type === 'tool_result' && isset($b['content'])) {
                $blocks[$i]['content'] = is_string($b['content']) ? self::maskText($b['content'], $used) : self::maskBlocks($b['content'], $used);
            }
            if ($type === 'document' && ($b['source']['type'] ?? '') === 'text' && isset($b['source']['data'])) {
                $blocks[$i]['source']['data'] = self::maskText((string) $b['source']['data'], $used);
            }
        }

        return $blocks;
    }

    private static function maskDeep($v, array &$used)
    {
        if (is_string($v)) {
            return self::maskText($v, $used);
        }
        if (is_array($v)) {
            foreach ($v as $k => $x) {
                $v[$k] = self::maskDeep($x, $used);
            }
        }

        return $v;
    }

    /** Puts the real words back into a raw JSON reply body. Longest codes first ("Child_ABCDE2" before "Child_ABCDE"). */
    public static function unmaskJson(string $json, array $used): string
    {
        if (! $used) {
            return $json;
        }
        uksort($used, fn ($a, $b) => strlen($b) <=> strlen($a));
        $map = [];
        foreach ($used as $code => $word) {
            $map[$code] = substr(json_encode($word, JSON_UNESCAPED_UNICODE), 1, -1);
        }
        // A model that changed the code's case ("CHILD_K7Q2X") still gets the name back.
        return preg_replace_callback('/\b(?:Child|Adult)_[A-Z0-9]{5}\d{0,2}\b/i', function ($m) use ($map) {
            foreach ([$m[0], ucfirst(strtolower(substr($m[0], 0, 5))) . substr(strtoupper($m[0]), 5)] as $c) {
                if (isset($map[$c])) {
                    return $map[$c];
                }
            }

            return $m[0];
        }, $json) ?? $json;
    }

    /** Http global middleware: mask on the way out, unmask on the way back. Fails open to "no masking" never: if masking
     *  throws, the call is refused (a name must not leave because the mask broke). */
    public static function register(): void
    {
        try {
            \Illuminate\Support\Facades\Http::globalMiddleware(function (callable $handler) {
                return function ($request, array $options) use ($handler) {
                    if (self::$off) {
                        return $handler($request, $options);
                    }
                    try {
                        $uri = $request->getUri();
                        if (strtolower($uri->getHost()) !== 'api.anthropic.com' || ! str_ends_with($uri->getPath(), '/messages')
                            || strtoupper($request->getMethod()) !== 'POST') {
                            return $handler($request, $options);
                        }
                        $body = AiConfig::decodeBody((string) $request->getBody());
                        if (! is_array($body)) {
                            return $handler($request, $options);
                        }
                        $used = [];
                        $body = self::maskBody($body, $used);
                        if (! $used) {
                            return $handler($request, $options);
                        }
                        $masked = $request->withoutHeader('Content-Length')
                            ->withBody(\GuzzleHttp\Psr7\Utils::streamFor(json_encode($body, JSON_UNESCAPED_UNICODE)));
                    } catch (\Throwable $e) {
                        report($e);

                        return \GuzzleHttp\Promise\Create::rejectionFor(
                            new \GuzzleHttp\Exception\ConnectException('AI request held back: names could not be hidden.', $request));
                    }

                    return $handler($masked, $options)->then(function ($response) use ($used) {
                        try {
                            $raw = (string) $response->getBody();
                            $fixed = self::unmaskJson($raw, $used);
                            if ($fixed === $raw) {
                                return $response->withBody(\GuzzleHttp\Psr7\Utils::streamFor($raw));
                            }

                            return $response->withoutHeader('Content-Length')->withBody(\GuzzleHttp\Psr7\Utils::streamFor($fixed));
                        } catch (\Throwable $e) {
                            report($e);

                            return $response;
                        }
                    });
                };
            });
        } catch (\Throwable $e) {
        }
    }
}
