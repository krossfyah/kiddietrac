<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * ADP, PHASE B (2026-12-04, Anthony: "go ahead with phase b with adp"): the direct connection to ADP Workforce Now
 * (US and Canada) through ADP API Central. HR add-on, agency admins. RUN Powered by ADP stays file-only (Phase A):
 * its pay data API is for ADP partners only.
 *
 * Built WITHOUT ADP credentials or a sandbox. Tested against a local mock ADP server written from ADP's published
 * request/response shapes (tools/adp-mock/). Every detail below is marked:
 *   [DOC]    from ADP's public material: the developer guides and the sample payloads ADP publishes
 *            (github.com/adpllc/marketplace-sample-payloads, wfn/hr/Worker-read and wfn/payroll/pay-data-input).
 *   [ASSUME] our best reading, TO VERIFY against a real ADP sandbox before the first live send.
 *
 * Connection
 *  - [DOC] Every ADP API call needs mutual TLS: an X.509 client certificate ADP signs, presented on the TLS
 *    connection, plus an OAuth 2.0 access token from the client-credentials grant. Certificates last two years and
 *    are renewed with a new CSR, not extended.
 *  - [DOC] Token: POST https://accounts.adp.com/auth/oauth/v2/token, grant_type=client_credentials, client ID + secret;
 *    the answer is {access_token, token_type "Bearer", expires_in 3600, scope}.
 *  - [ASSUME] The same token and API hosts serve Canadian and US Workforce Now clients, and an API Central sandbox
 *    ("development") project uses the same hosts with its own credentials. Both host sets are in HOSTS, one line each.
 *  - [ASSUME] Client ID + secret go as HTTP Basic auth (ADP also documents them as form fields; the mock takes both).
 *
 * Keys and secrets: we generate the private key and the CSR here (openssl in PHP, no shell), so the key never leaves
 * the server; the admin gives ADP the CSR and uploads the certificate ADP signs. Uploading a certificate + key pair
 * made elsewhere is the fallback. Client ID, secret, key and certificate are stored ENCRYPTED per agency (Crypt, the
 * agency_xero pattern), never logged, never sent back to the browser (the client ID is shown masked).
 *
 * OFF until a connection test passes with the credentials and certificate that are stored now: any change to them
 * drops the connection back to "setup" until the next passing test (tested_fingerprint).
 *
 * TEST AGENCIES (TestAgency) never call ADP: they may only talk to the local mock (test_base, set from a test script,
 * never from a screen); a test agency without test_base fails closed.
 */
class HrAdpApi
{
    public const ENVIRONMENTS = ['sandbox' => 'Sandbox (ADP test project)', 'production' => 'Production'];
    public const REGIONS = ['ca' => 'Canada', 'us' => 'United States'];

    /** [ASSUME] hosts per environment. Production token host [DOC]; API host [DOC] (api.adp.com). */
    public const HOSTS = [
        'production' => ['token' => 'https://accounts.adp.com/auth/oauth/v2/token', 'api' => 'https://api.adp.com'],
        'sandbox' => ['token' => 'https://accounts.adp.com/auth/oauth/v2/token', 'api' => 'https://api.adp.com'],
    ];

    /** [DOC] worker list (Worker Management API, hr/v2/workers) and the pay data input event. */
    public const WORKERS_PATH = '/hr/v2/workers';
    public const PAYDATA_PATH = '/events/payroll/v1/pay-data-input.modify';
    public const PAGE = 100;            // [ASSUME] $top page size ADP allows on hr/v2/workers
    public const MAX_WORKERS = 5000;    // stop paging after this many (a childcare agency is far smaller)
    public const CACHE_HOURS = 24;      // the worker list is fresh for a day; a send pulls again if older than an hour
    public const CODE_RX = '/^[A-Za-z0-9]{1,10}$/';

    public static function ready(): bool
    {
        static $r = null;

        return $r ??= Schema::hasTable('agency_adp_api') && Schema::hasTable('hr_adp_workers') && Schema::hasTable('hr_adp_sends');
    }

    public static function row(int $aid): ?object
    {
        return DB::table('agency_adp_api')->where('agency_id', $aid)->first();
    }

    public static function enc(?string $v): ?string
    {
        return ($v === null || $v === '') ? null : Crypt::encryptString($v);
    }

    public static function dec(?string $v): ?string
    {
        if ($v === null || $v === '') return null;
        try { return Crypt::decryptString($v); } catch (\Throwable $e) { return null; }
    }

    // ── state ───────────────────────────────────────────────────────────────

    /** What changes when credentials or the certificate change (a passing test is tied to this). */
    public static function fingerprint(object $r): string
    {
        return hash('sha256', implode('|', [(string) $r->environment, (string) $r->region, (string) self::dec($r->client_id), (string) self::dec($r->client_secret),
            (string) $r->cert_fingerprint, hash('sha256', (string) self::dec($r->private_key)), (string) $r->test_base]));
    }

    public static function complete(?object $r): bool
    {
        return $r && $r->client_id && $r->client_secret && $r->private_key && $r->certificate && $r->cert_not_after;
    }

    /** May hours be sent right now? (connected, the passing test used today's settings, certificate in date) */
    public static function canSend(?object $r): bool
    {
        return $r && self::complete($r) && $r->status === 'connected' && (bool) $r->last_test_ok
            && hash_equals((string) $r->tested_fingerprint, self::fingerprint($r)) && strtotime((string) $r->cert_not_after) > time();
    }

    public static function connected(int $aid): bool
    {
        return self::ready() && self::canSend(self::row($aid));
    }

    /** For the screen: never a secret, the client ID masked. */
    public static function state(int $aid, bool $admin = true): array
    {
        $r = self::row($aid);
        $days = $r && $r->cert_not_after ? (int) floor((strtotime((string) $r->cert_not_after) - time()) / 86400) : null;
        $base = ['connected' => self::canSend($r), 'status' => $r->status ?? 'off', 'environment' => $r->environment ?? 'production', 'region' => $r->region ?? 'ca',
            'cert_days_left' => $days, 'cert_not_after' => $r->cert_not_after ?? null];
        if (! $admin) return $base;
        $cid = $r ? (string) self::dec($r->client_id) : '';

        return $base + [
            'client_id_masked' => $cid !== '' ? '••••' . mb_substr($cid, -4) : null,
            'has_secret' => (bool) ($r->client_secret ?? null), 'has_key' => (bool) ($r->private_key ?? null), 'has_csr' => (bool) ($r->csr ?? null),
            'has_certificate' => (bool) ($r->certificate ?? null), 'cert_source' => $r->cert_source ?? null, 'cert_subject' => $r->cert_subject ?? null,
            'cert_serial' => $r->cert_serial ?? null, 'cert_fingerprint' => $r->cert_fingerprint ?? null,
            'last_test_at' => $r->last_test_at ?? null, 'last_test_ok' => (bool) ($r->last_test_ok ?? false), 'last_test_message' => $r->last_test_message ?? null,
            'tested_now' => $r && $r->tested_fingerprint && hash_equals((string) $r->tested_fingerprint, self::fingerprint($r)),
            'connected_at' => $r->connected_at ?? null, 'auto_send' => (bool) ($r->auto_send ?? false),
            'reg_code' => $r->reg_code ?? 'R', 'ot_code' => $r->ot_code ?? 'O', 'complete' => self::complete($r),
            'environments' => self::ENVIRONMENTS, 'regions' => self::REGIONS,
        ];
    }

    private static function ensure(int $aid): object
    {
        if (! self::row($aid)) {
            DB::table('agency_adp_api')->insertOrIgnore(['agency_id' => $aid, 'status' => 'off', 'created_at' => now(), 'updated_at' => now()]);
        }

        return self::row($aid);
    }

    /** Re-derive the status after any change: a change to what the passing test used drops back to "setup". */
    private static function settle(int $aid): object
    {
        $r = self::row($aid);
        $status = ! self::complete($r) ? ($r->client_id || $r->private_key || $r->certificate ? 'setup' : 'off')
            : (self::canSendIgnoringStatus($r) ? 'connected' : ($r->last_test_at && ! $r->last_test_ok && $r->tested_fingerprint === null ? 'failed' : 'setup'));
        if ($status !== $r->status) DB::table('agency_adp_api')->where('id', $r->id)->update(['status' => $status, 'updated_at' => now()]);

        return self::row($aid);
    }

    private static function canSendIgnoringStatus(object $r): bool
    {
        return (bool) $r->last_test_ok && $r->tested_fingerprint && hash_equals((string) $r->tested_fingerprint, self::fingerprint($r))
            && strtotime((string) $r->cert_not_after) > time();
    }

    /** @return array{0: array, 1: array} [before, after] for the audit log (no secrets: only "changed"). */
    public static function saveSettings(int $aid, array $in, int $actor): array
    {
        $r = self::ensure($aid);
        $before = ['environment' => $r->environment, 'region' => $r->region, 'reg_code' => $r->reg_code, 'ot_code' => $r->ot_code, 'auto_send' => (bool) $r->auto_send];
        $u = ['updated_by_id' => $actor, 'updated_at' => now()];
        if (isset($in['environment'])) $u['environment'] = $in['environment'];
        if (isset($in['region'])) $u['region'] = $in['region'];
        if (isset($in['reg_code'])) $u['reg_code'] = strtoupper($in['reg_code']);
        if (isset($in['ot_code'])) $u['ot_code'] = strtoupper($in['ot_code']);
        if (array_key_exists('auto_send', $in)) $u['auto_send'] = (bool) $in['auto_send'];
        $changed = [];
        if (isset($in['client_id']) && trim((string) $in['client_id']) !== '') { $u['client_id'] = self::enc(trim((string) $in['client_id'])); $changed[] = 'client ID'; }
        if (isset($in['client_secret']) && (string) $in['client_secret'] !== '') { $u['client_secret'] = self::enc((string) $in['client_secret']); $changed[] = 'client secret'; }
        DB::table('agency_adp_api')->where('id', $r->id)->update($u);
        self::forgetToken($aid);
        $r = self::settle($aid);

        return [$before, ['environment' => $r->environment, 'region' => $r->region, 'reg_code' => $r->reg_code, 'ot_code' => $r->ot_code,
            'auto_send' => (bool) $r->auto_send, 'changed' => $changed, 'status' => $r->status]];
    }

    // ── key, CSR, certificate ───────────────────────────────────────────────

    /**
     * A new 2048-bit RSA key and a CSR for it (SHA-256). The key is stored encrypted and never leaves the server.
     * [ASSUME] ADP API Central accepts any subject; we use C = the region, O = the agency, CN = kiddietrac-adp-<agency>.
     * A new key makes any stored certificate useless, so the certificate is cleared (the caller asked first).
     */
    public static function makeCsr(int $aid, int $actor): string
    {
        $r = self::ensure($aid);
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if ($key === false) throw new \RuntimeException('The server could not make a key just now. Please try again.');
        $org = preg_replace('/[^A-Za-z0-9 .,&()-]/', '', (string) DB::table('agencies')->where('id', $aid)->value('name')) ?: 'KiddieTrac agency';
        $dn = ['countryName' => strtoupper((string) $r->region) === 'US' ? 'US' : 'CA', 'organizationName' => mb_substr(trim($org), 0, 64), 'commonName' => 'kiddietrac-adp-' . $aid];
        $csr = openssl_csr_new($dn, $key, ['digest_alg' => 'sha256']);
        if ($csr === false || ! openssl_csr_export($csr, $csrPem) || ! openssl_pkey_export($key, $keyPem)) {
            throw new \RuntimeException('The server could not make the request file just now. Please try again.');
        }
        DB::table('agency_adp_api')->where('id', $r->id)->update(['private_key' => self::enc($keyPem), 'csr' => $csrPem, 'certificate' => null, 'cert_source' => null,
            'cert_subject' => null, 'cert_serial' => null, 'cert_fingerprint' => null, 'cert_not_after' => null, 'expiry_warned_30_at' => null, 'expiry_warned_7_at' => null,
            'updated_by_id' => $actor, 'updated_at' => now()]);
        self::forgetToken($aid);
        self::settle($aid);

        return $csrPem;
    }

    /** Only the CERTIFICATE blocks of a PEM text (a chain is kept in order). */
    public static function pemCerts(string $text): string
    {
        preg_match_all('/-----BEGIN CERTIFICATE-----[A-Za-z0-9+\/=\s]+-----END CERTIFICATE-----/', $text, $m);

        return implode("\n", array_map('trim', $m[0] ?? []));
    }

    /**
     * Store the certificate ADP signed. With $keyPem null it must match the key made with our CSR; with a key, it is
     * the fallback (a pair made elsewhere). Refused when it does not match, is not yet valid, or has expired.
     * @return array the certificate facts shown on screen
     */
    public static function saveCertificate(int $aid, string $certText, ?string $keyText, int $actor): array
    {
        $r = self::ensure($aid);
        $pem = self::pemCerts($certText);
        if ($pem === '') throw new \RuntimeException('That is not a certificate file. Upload the .pem or .crt file ADP gave you (it starts with "-----BEGIN CERTIFICATE-----").');
        $x = @openssl_x509_read($pem);
        if ($x === false) throw new \RuntimeException('That certificate could not be read. Upload the file exactly as ADP gave it.');
        if ($keyText !== null) {
            if (preg_match('/ENCRYPTED/', $keyText)) throw new \RuntimeException('That private key is protected with a password. Export it without a password, or use "Make a request file" instead.');
            $k = @openssl_pkey_get_private($keyText);
            if ($k === false) throw new \RuntimeException('That private key could not be read. Upload the .key file that belongs to this certificate.');
            openssl_pkey_export($k, $keyPem);
            $source = 'upload';
        } else {
            $keyPem = self::dec($r->private_key);
            if (! $keyPem) throw new \RuntimeException('Make a request file (CSR) first, give it to ADP, then upload the certificate ADP sends back.');
            $source = 'csr';
        }
        if (! openssl_x509_check_private_key($x, $keyPem)) {
            throw new \RuntimeException($keyText !== null ? 'This certificate does not belong to that private key.'
                : 'This certificate was not made from KiddieTrac\'s request file. Give ADP the request file from this screen (made on this server) and upload the certificate ADP returns for it.');
        }
        $info = openssl_x509_parse($x) ?: [];
        $from = (int) ($info['validFrom_time_t'] ?? 0);
        $to = (int) ($info['validTo_time_t'] ?? 0);
        if ($to <= time()) throw new \RuntimeException('This certificate has expired. Ask ADP for a new one (make a new request file first).');
        if ($from > time() + 300) throw new \RuntimeException('This certificate is not valid yet. Try again after ' . date('M j, Y', $from) . '.');
        $fp = (string) openssl_x509_fingerprint($x, 'sha256');
        $subj = (string) ($info['subject']['CN'] ?? ($info['name'] ?? ''));
        DB::table('agency_adp_api')->where('id', $r->id)->update(['certificate' => self::enc($pem), 'private_key' => self::enc($keyPem), 'cert_source' => $source,
            'csr' => $source === 'upload' ? null : $r->csr, 'cert_subject' => mb_substr($subj, 0, 190), 'cert_serial' => mb_substr((string) ($info['serialNumberHex'] ?? $info['serialNumber'] ?? ''), 0, 80),
            'cert_fingerprint' => $fp, 'cert_not_after' => date('Y-m-d H:i:s', $to), 'expiry_warned_30_at' => null, 'expiry_warned_7_at' => null,
            'updated_by_id' => $actor, 'updated_at' => now()]);
        self::forgetToken($aid);
        self::settle($aid);

        return ['subject' => $subj, 'not_after' => date('Y-m-d H:i:s', $to), 'fingerprint' => $fp, 'source' => $source];
    }

    /** Disconnect: every secret wiped (client ID, secret, key, CSR, certificate), the worker cache emptied. History kept. */
    public static function disconnect(int $aid, int $actor): void
    {
        DB::table('agency_adp_api')->where('agency_id', $aid)->update(['client_id' => null, 'client_secret' => null, 'private_key' => null, 'csr' => null, 'certificate' => null,
            'cert_source' => null, 'cert_subject' => null, 'cert_serial' => null, 'cert_fingerprint' => null, 'cert_not_after' => null, 'status' => 'off', 'last_test_ok' => false,
            'tested_fingerprint' => null, 'last_test_message' => null, 'connected_at' => null, 'connected_by_id' => null, 'auto_send' => false,
            'expiry_warned_30_at' => null, 'expiry_warned_7_at' => null, 'updated_by_id' => $actor, 'updated_at' => now()]);
        DB::table('hr_adp_workers')->where('agency_id', $aid)->delete();
        DB::table('hr_adp_worker_pulls')->where('agency_id', $aid)->delete();
        self::forgetToken($aid);
    }

    // ── HTTP over mutual TLS ────────────────────────────────────────────────

    /** Where this agency's calls go. A test agency only ever reaches the local mock (fails closed without one). */
    public static function hosts(object $r): array
    {
        $test = TestAgency::isAgency((int) $r->agency_id);
        if ($r->test_base) {
            if (! $test || ! preg_match('#^https://127\.0\.0\.1:\d{2,5}$#', (string) $r->test_base)) {
                throw new AdpFriendly('This connection is set up for testing only and cannot send anything.', 'config');
            }
            return ['token' => $r->test_base . '/auth/oauth/v2/token', 'api' => $r->test_base, 'verify' => storage_path('app/adp-mock/ca.pem')];
        }
        if ($test) throw new AdpFriendly('Test agencies never connect to ADP.', 'config');
        $h = self::HOSTS[$r->environment] ?? self::HOSTS['production'];

        return $h + ['verify' => true];
    }

    /** A request with the certificate and key handed to curl from memory (never written to disk). */
    public static function http(object $r, int $timeout = 30): PendingRequest
    {
        $cert = self::dec($r->certificate);
        $key = self::dec($r->private_key);
        if (! $cert || ! $key) throw new AdpFriendly('Upload the ADP certificate first.', 'config');
        $h = self::hosts($r);

        return Http::withOptions([
            'verify' => $h['verify'],
            'curl' => [CURLOPT_SSLCERT_BLOB => $cert, CURLOPT_SSLCERTTYPE => 'PEM', CURLOPT_SSLKEY_BLOB => $key, CURLOPT_SSLKEYTYPE => 'PEM'],
        ])->connectTimeout(10)->timeout($timeout)->acceptJson();
    }

    private static function tokenKey(int $aid): string
    {
        return 'hradp:tok:' . $aid;
    }

    public static function forgetToken(int $aid): void
    {
        Cache::forget(self::tokenKey($aid));
    }

    /** An access token (cached, encrypted, until a minute before it ends; tied to today's credentials). */
    public static function token(object $r, bool $fresh = false): string
    {
        $fp = self::fingerprint($r);
        if (! $fresh) {
            $c = Cache::get(self::tokenKey((int) $r->agency_id));
            if (is_array($c) && ($c['fp'] ?? '') === $fp && ($c['until'] ?? 0) > time() && ($t = self::dec($c['t'] ?? null))) return $t;
        }
        $id = self::dec($r->client_id);
        $secret = self::dec($r->client_secret);
        if (! $id || ! $secret) throw new AdpFriendly('Enter the client ID and client secret from ADP API Central first.', 'config');
        $h = self::hosts($r);
        try {
            $res = self::http($r, 20)->asForm()->withBasicAuth($id, $secret)->post($h['token'], ['grant_type' => 'client_credentials']);
        } catch (ConnectionException $e) {
            throw self::fromConnection($e, 'token');
        }
        if (! $res->ok() || ! is_string($res->json('access_token'))) throw self::fromResponse($res, 'token');
        $ttl = max(60, min(3600, (int) ($res->json('expires_in') ?: 3600)));
        Cache::put(self::tokenKey((int) $r->agency_id), ['fp' => $fp, 'until' => time() + $ttl - 60, 't' => self::enc((string) $res->json('access_token'))], $ttl);

        return (string) $res->json('access_token');
    }

    /** An authenticated GET to the ADP API (one retry with a fresh token on 401). */
    public static function get(object $r, string $path, array $query = []): Response
    {
        $h = self::hosts($r);
        for ($i = 0; $i < 2; $i++) {
            $tok = self::token($r, $i > 0);
            try {
                $res = self::http($r)->withToken($tok)->get($h['api'] . $path, $query);
            } catch (ConnectionException $e) {
                throw self::fromConnection($e, 'api');
            }
            if ($res->status() !== 401) return $res;
        }

        return $res;
    }

    // ── friendly errors (house rule: no raw errors) ─────────────────────────

    /** curl's error number from a connection failure ("cURL error 28: ..."), 0 if none. */
    public static function curlErrno(\Throwable $e): int
    {
        return preg_match('/cURL error (\d+)/', $e->getMessage(), $m) ? (int) $m[1] : 0;
    }

    public static function fromConnection(\Throwable $e, string $stage): AdpFriendly
    {
        $n = self::curlErrno($e);
        Log::warning('ADP connection failure', ['stage' => $stage, 'curl' => $n]);   // never the message (it can echo a host or a path only, but stay safe)
        if (in_array($n, [58, 59, 66], true)) return new AdpFriendly('The certificate or its key could not be used. Upload the certificate ADP issued for KiddieTrac\'s request file again.', 'certificate', $n);
        if (in_array($n, [35, 53, 54, 80], true)) return new AdpFriendly('ADP refused the secure connection. This usually means ADP does not recognise the certificate: check it is the one ADP issued for this project and that it has not been revoked.', 'certificate', $n);
        if (in_array($n, [51, 60, 77, 83], true)) return new AdpFriendly('KiddieTrac could not confirm it was talking to ADP, so nothing was sent. Please try again later; if it keeps happening, raise a ticket.', 'network', $n);
        if (in_array($n, [6, 7], true)) return new AdpFriendly('KiddieTrac could not reach ADP just now. Please try again in a few minutes.', 'network', $n);
        if ($n === 28) return new AdpFriendly('ADP did not answer in time.', 'timeout', $n);
        // TLS 1.3: a server that refuses the client certificate says so only AFTER the handshake, so curl sees the
        // connection drop (56) on the first read. Seen against the mock with a certificate its CA never issued. [ASSUME] ADP alike.
        if ($stage === 'token' && in_array($n, [55, 56], true)) return new AdpFriendly('ADP closed the connection as KiddieTrac signed in. This usually means ADP does not recognise the certificate: check it is the one ADP issued for this project. If it is, try again in a few minutes.', 'network', $n);

        return new AdpFriendly('The connection to ADP was interrupted.', 'network', $n);
    }

    /** ADP's own message from an error body, in plain words (both documented shapes). */
    public static function adpText(?array $j): string
    {
        if (! $j) return '';
        $out = [];
        // [DOC] Workforce Now pay data errors: resourceMessageInfoList[].processMessageInfoList[].messageText
        foreach ((array) ($j['resourceMessageInfoList'] ?? []) as $rm) {
            foreach ((array) ($rm['processMessageInfoList'] ?? []) as $pm) if (! empty($pm['messageText'])) $out[] = (string) $pm['messageText'];
        }
        // [DOC] ADP's general error shape: confirmMessage.processMessages[].userMessage.messageTxt
        foreach ((array) (($j['confirmMessage'] ?? [])['processMessages'] ?? []) as $pm) {
            $t = $pm['userMessage']['messageTxt'] ?? ($pm['developerMessage']['messageTxt'] ?? null);
            if ($t) $out[] = (string) $t;
        }
        if (! $out && ! empty($j['error_description'])) $out[] = (string) $j['error_description'];
        $out = array_values(array_unique(array_map(fn ($t) => trim(preg_replace('/\s+/', ' ', $t)), $out)));

        return mb_substr(implode(' · ', $out), 0, 580);
    }

    /** Turn ADP's wording into plain words where we know the pattern [ASSUME: message texts from the published samples]. */
    public static function plain(string $t): string
    {
        $map = [
            '/payrollFileNumber:?\s*(\S+) is invalid/i' => 'ADP does not know File # $1 in this company.',
            '/associateOID.*invalid|Invalid.*AOID/i' => 'ADP does not know this worker (associate ID).',
            '/codedHoursEarning:?\s*(\S+) is invalid/i' => 'ADP does not have the hours or earnings code "$1".',
            '/earningCode.*?is invalid\.?\s*\S*\s*(\S+)?/i' => 'ADP does not have that earnings code.',
            '/payrollGroupCode.*invalid/i' => 'ADP does not have that company code.',
            '/payrollProcessingJobID.*invalid/i' => 'ADP does not have that batch (it may have been processed or deleted in ADP).',
            '/payNumber.*invalid/i' => 'ADP refused the pay number.',
        ];
        foreach ($map as $rx => $say) {
            if (preg_match($rx, $t, $m)) return preg_replace('/\$1/', $m[1] ?? '', $say) . ' (ADP: ' . mb_substr($t, 0, 200) . ')';
        }

        return $t;
    }

    public static function fromResponse(Response $res, string $stage): AdpFriendly
    {
        $s = $res->status();
        $j = $res->json();
        $adp = self::adpText(is_array($j) ? $j : null);
        Log::warning('ADP refused a request', ['stage' => $stage, 'status' => $s]);
        if ($stage === 'token' && in_array($s, [400, 401], true)) {
            return new AdpFriendly('ADP did not accept the client ID and secret. Copy them again from your ADP API Central project (they are different for the sandbox and production).', 'credentials', $s);
        }
        if ($s === 401) return new AdpFriendly('ADP did not accept KiddieTrac\'s sign-in. Test the connection again.', 'credentials', $s);
        if ($s === 403) return new AdpFriendly('ADP signed KiddieTrac in but this project is not allowed to read workers or send pay data. In ADP API Central, add the Workers (read) and Pay Data Input APIs to the project.', 'permission', $s);
        if ($s === 404) return new AdpFriendly('ADP did not find that service for this account. Check the environment (sandbox or production) and that your ADP product is Workforce Now.', 'permission', $s);
        if ($s === 429) return new AdpFriendly('ADP asked KiddieTrac to slow down. It will try again shortly.', 'rate', $s);
        if ($s >= 500) return new AdpFriendly('ADP had a problem on its side' . ($adp ? ' (' . $adp . ')' : '') . '. Please try again later.', 'server', $s);

        return new AdpFriendly($adp ? self::plain($adp) : 'ADP refused the request (status ' . $s . ').', 'refused', $s);
    }

    // ── test ────────────────────────────────────────────────────────────────

    /** Token over mTLS, then one worker read (proves the project may read workers). Saves the outcome. */
    public static function test(int $aid, int $actor): array
    {
        $r = self::row($aid);
        if (! self::complete($r)) return ['ok' => false, 'message' => 'Fill in the client ID, the client secret and the certificate first.'];
        $fp = self::fingerprint($r);
        $ok = false;
        try {
            self::token($r, true);
            $res = self::get($r, self::WORKERS_PATH, ['$top' => 1]);
            if (! in_array($res->status(), [200, 204], true)) throw self::fromResponse($res, 'workers');
            $ok = true;
            $msg = 'Connected to ADP' . ($r->environment === 'sandbox' ? ' (sandbox)' : '') . '. KiddieTrac can read your workers.';
        } catch (AdpFriendly $e) {
            $msg = $e->getMessage();
        } catch (\Throwable $e) {
            report($e);
            $msg = 'The test could not finish. Please try again in a few minutes.';
        }
        DB::table('agency_adp_api')->where('id', $r->id)->update(['last_test_at' => now(), 'last_test_ok' => $ok, 'last_test_message' => mb_substr($msg, 0, 300),
            'tested_fingerprint' => $ok ? $fp : null, 'status' => $ok ? 'connected' : 'failed',
            'connected_at' => $ok ? ($r->status === 'connected' && $r->connected_at ? $r->connected_at : now()) : null, 'connected_by_id' => $ok ? $actor : null, 'updated_at' => now()]);

        return ['ok' => $ok, 'message' => $msg];
    }

    // ── workers ─────────────────────────────────────────────────────────────

    /** Lower-case trimmed e-mail -> SHA-256 (we keep the hash only: enough for an exact match, nothing to leak). */
    public static function emailHash(?string $email): ?string
    {
        $e = strtolower(trim((string) $email));

        return filter_var($e, FILTER_VALIDATE_EMAIL) ? hash('sha256', $e) : null;
    }

    /**
     * [DOC] worker shape (wfn/hr/Worker-read sample): associateOID, workerID.idValue, person.legalName.givenName /
     * familyName1, businessCommunication.emails[].emailUri, person.communication.emails[].emailUri,
     * workerStatus.statusCode.codeValue, workAssignments[].payrollFileNumber / payrollGroupCode / primaryIndicator /
     * assignmentStatus.statusCode.codeValue. Everything else ADP sends (birth date, government IDs, address, pay) is
     * dropped here and never stored. One row per work assignment (a worker can be paid under two company codes).
     */
    public static function parseWorker(array $w): array
    {
        $aoid = (string) ($w['associateOID'] ?? '');
        if ($aoid === '') return [];
        $p = $w['person'] ?? [];
        $name = $p['legalName'] ?? ($p['preferredName'] ?? []);
        $hashes = [];
        foreach (array_merge((array) (($w['businessCommunication'] ?? [])['emails'] ?? []), (array) (($p['communication'] ?? [])['emails'] ?? [])) as $em) {
            if ($h = self::emailHash($em['emailUri'] ?? null)) $hashes[$h] = true;
        }
        $base = ['associate_oid' => mb_substr($aoid, 0, 40), 'worker_id' => mb_substr((string) (($w['workerID'] ?? [])['idValue'] ?? ''), 0, 40) ?: null,
            'given_name' => mb_substr((string) ($name['givenName'] ?? ''), 0, 80) ?: null, 'family_name' => mb_substr((string) ($name['familyName1'] ?? ($name['familyName'] ?? '')), 0, 80) ?: null,
            'email_hashes' => json_encode(array_keys($hashes)), 'worker_status' => mb_substr((string) ((($w['workerStatus'] ?? [])['statusCode'] ?? [])['codeValue'] ?? ''), 0, 20) ?: null];
        $rows = [];
        foreach ((array) ($w['workAssignments'] ?? []) as $wa) {
            $co = $wa['payrollGroupCode'] ?? null;
            if (is_array($co)) $co = $co['codeValue'] ?? null;   // [ASSUME] some tenants send it as a code object
            $rows[] = $base + ['file_number' => mb_substr((string) ($wa['payrollFileNumber'] ?? ''), 0, 20) ?: null, 'company_code' => mb_substr(strtoupper((string) $co), 0, 10) ?: null,
                'assignment_status' => mb_substr((string) ((($wa['assignmentStatus'] ?? [])['statusCode'] ?? [])['codeValue'] ?? ''), 0, 20) ?: null,
                'primary_assignment' => ! empty($wa['primaryIndicator'])];
        }

        return $rows ?: [$base + ['file_number' => null, 'company_code' => null, 'assignment_status' => null, 'primary_assignment' => false]];
    }

    /**
     * Pull every worker, page by page ([ASSUME] $top / $skip paging; an empty page or HTTP 204 ends it), and replace
     * this agency's cache in one transaction. Returns the number of workers.
     */
    public static function pullWorkers(int $aid): int
    {
        $r = self::row($aid);
        if (! self::canSend($r)) throw new AdpFriendly('Connect to ADP and pass the connection test first.', 'config');
        $rows = [];
        $seen = 0;
        for ($skip = 0; $skip < self::MAX_WORKERS; $skip += self::PAGE) {
            $res = self::get($r, self::WORKERS_PATH, ['$top' => self::PAGE, '$skip' => $skip]);
            if ($res->status() === 204) break;
            if (! $res->ok()) throw self::fromResponse($res, 'workers');
            $list = (array) ($res->json('workers') ?? []);
            foreach ($list as $w) {
                if (! is_array($w)) continue;
                $seen++;
                foreach (self::parseWorker($w) as $x) $rows[] = $x + ['agency_id' => $aid, 'fetched_at' => now()];
            }
            if (count($list) < self::PAGE) break;
        }
        DB::transaction(function () use ($aid, $rows) {
            DB::table('hr_adp_workers')->where('agency_id', $aid)->delete();
            foreach (array_chunk($rows, 200) as $c) DB::table('hr_adp_workers')->insert($c);
        });

        return $seen;
    }

    public static function workersAge(int $aid): ?int
    {
        $t = DB::table('hr_adp_workers')->where('agency_id', $aid)->max('fetched_at');

        return $t ? max(0, time() - strtotime((string) $t)) : null;
    }

    public static function workersFresh(int $aid, int $maxAgeSecs = self::CACHE_HOURS * 3600): bool
    {
        $a = self::workersAge($aid);

        return $a !== null && $a <= $maxAgeSecs;
    }

    /** Worker rows of this agency (fresh within a day; older ones are treated as missing). */
    public static function workers(int $aid)
    {
        return DB::table('hr_adp_workers')->where('agency_id', $aid)->where('fetched_at', '>=', now()->subHours(self::CACHE_HOURS))->get();
    }

    public static function active(object $w): bool
    {
        // [DOC] statuses seen in ADP samples: workerStatus "Active" / "Terminated"; assignmentStatus code "A" / "T" (and "L" = leave).
        $ws = strtolower((string) $w->worker_status);
        $as = strtoupper((string) $w->assignment_status);

        return ($ws === '' || $ws === 'active') && ! in_array($as, ['T', 'TERMINATED', 'I', 'INACTIVE'], true);
    }

    /**
     * Matching. For each KiddieTrac staff member: the confirmed ADP worker (associate ID), else the File # (+ company
     * code) from Phase A; never a guess. Suggestions (exact first + last name AND one e-mail in common) are shown for
     * an admin to confirm. Mismatch lists: in ADP not KiddieTrac, in KiddieTrac not ADP, terminated in ADP but active here.
     */
    public static function match(int $aid, array $staffIds): array
    {
        $workers = self::workers($aid);
        $nums = DB::table('hr_adp_numbers')->where('agency_id', $aid)->whereIn('user_id', $staffIds ?: [0])->get()->keyBy(fn ($n) => (int) $n->user_id);
        $users = DB::table('users')->whereIn('id', $staffIds ?: [0])->get(['id', 'first_name', 'last_name', 'email'])->keyBy(fn ($u) => (int) $u->id);
        $s = HrAdp::settings($aid);
        $byFile = [];
        $byAoid = [];
        foreach ($workers as $w) {
            if ($w->file_number) $byFile[strtoupper($w->file_number)][] = $w;
            $byAoid[$w->associate_oid][] = $w;
        }
        $linkedAoid = [];
        $out = [];
        foreach ($users as $uid => $u) {
            $n = $nums[$uid] ?? null;
            $co = HrAdp::code($n->company_code ?? '') ?: $s['company_code'];
            $how = null;
            $w = null;
            if ($n && $n->associate_oid && isset($byAoid[$n->associate_oid])) {
                $cands = $byAoid[$n->associate_oid];
                $w = collect($cands)->first(fn ($x) => $n->file_number && strtoupper((string) $x->file_number) === strtoupper((string) $n->file_number))
                    ?? collect($cands)->first(fn ($x) => $x->primary_assignment) ?? $cands[0];
                $how = 'confirmed';
            } elseif ($n && $n->file_number && isset($byFile[strtoupper($n->file_number)])) {
                $cands = $byFile[strtoupper($n->file_number)];
                $same = array_values(array_filter($cands, fn ($x) => ! $co || ! $x->company_code || $x->company_code === $co));
                if (count($same) === 1) { $w = $same[0]; $how = 'file_number'; }
                elseif (count($cands) === 1) { $w = $cands[0]; $how = 'file_number'; }
            }
            $row = ['user_id' => $uid, 'name' => trim($u->first_name . ' ' . $u->last_name), 'file_number' => $n->file_number ?? null, 'company_code' => $co ?: null,
                'how' => $how, 'worker' => $w ? self::workerOut($w) : null, 'problems' => [], 'suggestion' => null];
            if ($w) {
                $linkedAoid[$w->associate_oid] = true;
                if (! self::active($w)) $row['problems'][] = ['kind' => 'terminated', 'text' => 'Terminated or inactive in ADP, but still on staff in KiddieTrac.'];
                if ($co && $w->company_code && $w->company_code !== $co) $row['problems'][] = ['kind' => 'company', 'text' => 'ADP pays this person under company ' . $w->company_code . '; KiddieTrac would send company ' . $co . '.'];
                if ($n && $n->file_number && $w->file_number && strtoupper($w->file_number) !== strtoupper($n->file_number)) $row['problems'][] = ['kind' => 'file', 'text' => 'ADP has File # ' . $w->file_number . '; KiddieTrac has ' . $n->file_number . '.'];
            } else {
                $first = mb_strtolower(trim((string) $u->first_name));
                $last = mb_strtolower(trim((string) $u->last_name));
                $eh = self::emailHash($u->email);
                $sug = $workers->filter(fn ($x) => $first !== '' && $last !== '' && mb_strtolower(trim((string) $x->given_name)) === $first && mb_strtolower(trim((string) $x->family_name)) === $last
                    && $eh && in_array($eh, (array) (json_decode((string) $x->email_hashes, true) ?: []), true))->values();
                if ($sug->count() === 1) $row['suggestion'] = self::workerOut($sug[0]);
                if ($n && $n->file_number && ! isset($byFile[strtoupper($n->file_number)])) {
                    $loose = collect($workers)->first(fn ($x) => $x->file_number && ltrim($x->file_number, '0') === ltrim($n->file_number, '0'));
                    $row['problems'][] = ['kind' => 'nofile', 'text' => 'No ADP worker has File # ' . $n->file_number . ($loose ? ' (ADP has ' . $loose->file_number . ': check the leading zeros)' : '') . '.'];
                }
            }
            $out[] = $row;
        }
        usort($out, fn ($a, $b) => strcmp($a['name'], $b['name']));
        $adpOnly = [];
        foreach ($byAoid as $aoid => $list) {
            if (isset($linkedAoid[$aoid])) continue;
            $w = collect($list)->first(fn ($x) => $x->primary_assignment) ?? $list[0];
            if (! self::active($w)) continue;
            $adpOnly[] = self::workerOut($w);
        }
        usort($adpOnly, fn ($a, $b) => strcmp($a['name'], $b['name']));

        return ['rows' => $out, 'adp_only' => $adpOnly,
            'kt_only' => array_values(array_filter($out, fn ($r) => ! $r['worker'])),
            'terminated' => array_values(array_filter($out, fn ($r) => $r['worker'] && ! $r['worker']['active'])),
            'age_secs' => self::workersAge($aid), 'workers' => $workers->pluck('associate_oid')->unique()->count()];
    }

    public static function workerOut(object $w): array
    {
        return ['associate_oid' => $w->associate_oid, 'worker_id' => $w->worker_id, 'file_number' => $w->file_number, 'company_code' => $w->company_code,
            'name' => trim($w->given_name . ' ' . $w->family_name), 'status' => $w->worker_status, 'active' => self::active($w)];
    }

    /** The ADP worker assignment for one person (used by the send). */
    public static function workerFor(array $match, int $uid): ?array
    {
        foreach ($match['rows'] as $r) if ($r['user_id'] === $uid) return $r;

        return null;
    }

    // ── certificate expiry (hr:adp-certs) ───────────────────────────────────

    /** The agency's admins (never a platform admin working in the agency). */
    public static function adminIds(int $aid): array
    {
        $ids = DB::table('role_assignments')->where('agency_id', $aid)->where('role', 'agency_admin')->where('active', 1)->distinct()->pluck('user_id')->map(fn ($v) => (int) $v)->all();
        $live = DB::table('users')->whereIn('id', $ids ?: [0])->whereNull('deleted_at')->pluck('id')->map(fn ($v) => (int) $v)->all();

        return array_values(array_diff($live, AgencySignatories::outsiderIds()));
    }

    /** Bell + e-mail to the agency's admins. Test agencies: nothing. @return array{0:int,1:int} */
    public static function tellAdmins(int $aid, string $title, string $body, array $mail): array
    {
        if (TestAgency::isAgency($aid)) { TestAgency::note('hr_adp', ['agency' => $aid, 'title' => $title]); return [0, 0]; }
        $ids = self::adminIds($aid);
        $people = DB::table('users')->whereIn('id', $ids ?: [0])->get(['id', 'first_name', 'email'])->keyBy('id');
        $agency = (string) DB::table('agencies')->where('id', $aid)->value('name');
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $b = 0;
        $m = 0;
        foreach ($ids as $uid) {
            Notify::write(['agency_id' => $aid, 'user_id' => $uid, 'type' => 'hr_adp', 'title' => mb_substr($title, 0, 180), 'body' => mb_substr($body, 0, 500),
                'data' => json_encode(['hash' => 'hr-payroll?tab=adp']), 'created_at' => now()]);
            $b++;
            $u = $people[$uid] ?? null;
            if (! $u || ! filter_var((string) $u->email, FILTER_VALIDATE_EMAIL) || TestAgency::blocks($aid, $uid)) continue;
            $html = '<p style="margin:0 0 12px;font-size:15px;">Hi ' . $e($u->first_name ?: 'there') . ',</p>';
            foreach ($mail['lines'] as $l) $html .= '<p style="margin:0 0 12px;font-size:15px;">' . $l . '</p>';
            $html .= '<p style="margin:0;font-size:14px;">Open KiddieTrac &rarr; Human resources &rarr; Payroll &rarr; ADP export &rarr; ADP connection.</p>';
            try {
                \App\Services\AgencyMailer::forAgency($aid)->html(\App\Services\EmailTemplate::wrap($aid, $html, ['eyebrow' => 'WORKS WITH ADP', 'title' => $mail['heading'], 'subtitle' => $agency]),
                    fn ($msg) => $msg->to((string) $u->email)->subject($mail['subject']));
                $m++;
            } catch (\Throwable $ex) {
                report($ex);
            }
        }

        return [$b, $m];
    }

    /** Certificate warnings 30 and 7 days before it ends (once each per certificate). @return array [agency => step] */
    public static function warnExpiring(?int $only = null, bool $dry = false): array
    {
        $out = [];
        $rows = DB::table('agency_adp_api')->whereNotNull('certificate')->whereNotNull('cert_not_after')->when($only, fn ($q) => $q->where('agency_id', $only))->get();
        foreach ($rows as $r) {
            $aid = (int) $r->agency_id;
            if (! Features::on($aid, HrLeave::FEATURE)) continue;   // the HR add-on (kt:addon-coverage)
            $days = (int) floor((strtotime((string) $r->cert_not_after) - time()) / 86400);
            $step = null;
            if ($days <= 7 && ! $r->expiry_warned_7_at) $step = 7;
            elseif ($days <= 30 && $days > 7 && ! $r->expiry_warned_30_at) $step = 30;
            if ($step === null) continue;
            $out[$aid] = $step . ' (' . $days . ' days left)';
            if ($dry || TestAgency::isAgency($aid)) continue;
            $tz = AgencyTime::tz($aid);
            $date = AgencyTime::fmt($r->cert_not_after, $tz, 'l, F j, Y');
            $when = $days < 0 ? 'has expired' : ($days === 0 ? 'ends today' : 'ends in ' . $days . ' day' . ($days === 1 ? '' : 's'));
            self::tellAdmins($aid, 'Your ADP certificate ' . $when, 'KiddieTrac cannot send hours to ADP after ' . $date . ' until a new certificate is uploaded.', [
                'subject' => 'Your ADP certificate ' . $when, 'heading' => 'Renew your ADP certificate',
                'lines' => ['The certificate KiddieTrac uses to connect to ADP Workforce Now&reg; ' . htmlspecialchars($when) . ' (<b>' . htmlspecialchars($date) . '</b>).',
                    'To renew it: open ADP connection, choose <b>Make a new request file</b>, give it to ADP in API Central, then upload the certificate ADP returns and test the connection. Until then you can still make ADP files to import.']]);
            DB::table('agency_adp_api')->where('id', $r->id)->update([$step === 7 ? 'expiry_warned_7_at' : 'expiry_warned_30_at' => now()] + ($step === 7 && ! $r->expiry_warned_30_at ? ['expiry_warned_30_at' => now()] : []));
            Audit::write(['user_id' => null, 'agency_id' => $aid, 'action' => 'hr.adp.cert_warning', 'entity_type' => 'agency', 'entity_id' => $aid,
                'payload' => json_encode(['days_left' => $days, 'not_after' => $r->cert_not_after, 'step' => $step])]);
        }

        return $out;
    }
}
