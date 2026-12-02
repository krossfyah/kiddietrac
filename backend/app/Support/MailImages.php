<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;

/**
 * PICTURES IN AN AUTOMATIC REPLY (2026-12-02, Anthony: "copy and paste into the out of office messages with images just
 * like how i did this with the signature"). A sent message carries a pasted picture as an inline attachment (MailSend),
 * but Microsoft 365's automatic reply is one HTML string with no attachments, and most mail apps will not show a
 * data: picture. So each pasted picture is written once to the API's public web root (public/mail-img) and the reply
 * points at it, the same way the logo in our own emails is fetched.
 *
 * Only real pictures are written (the bytes must decode as PNG, JPEG, GIF or WebP), each at most 2 MB, and the file is
 * named by its own SHA-256, so pasting the same signature twice reuses one file. Anyone who gets the auto-reply sees
 * the picture anyway, so the name only has to be stable, not secret.
 */
final class MailImages
{
    public const DIR = 'mail-img';
    private const MAX_BYTES = 2 * 1024 * 1024;
    private const TYPES = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp'];

    /** $html with every data:image picture replaced by its public https address. Throws when a picture cannot be kept. */
    public static function host(string $html): string
    {
        if (stripos($html, 'data:image/') === false) return $html;
        return preg_replace_callback('#(["\'])data:image/(?:png|jpe?g|gif|webp);base64,([A-Za-z0-9+/=\s]+)\1#i', function ($m) {
            return $m[1] . self::store($m[2]) . $m[1];
        }, $html);
    }

    private static function store(string $b64): string
    {
        $bytes = base64_decode(preg_replace('/\s+/', '', $b64), true);
        if ($bytes === false || $bytes === '') throw new \InvalidArgumentException('A picture in the message could not be read. Paste it again.');
        if (strlen($bytes) > self::MAX_BYTES) throw new \InvalidArgumentException('A picture in the message is over 2 MB. Use a smaller one.');
        $info = @getimagesizefromstring($bytes);
        $ext = $info ? (self::TYPES[$info[2]] ?? null) : null;
        if (! $ext) throw new \InvalidArgumentException('A picture in the message is not a PNG, JPEG, GIF or WebP image.');
        $name = hash('sha256', $bytes) . '.' . $ext;
        $dir = public_path(self::DIR);
        if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
            Log::warning('mail-img dir not writable', ['dir' => $dir]);
            throw new \InvalidArgumentException('The pictures could not be saved right now. Please try again.');
        }
        $path = $dir . DIRECTORY_SEPARATOR . $name;
        if (! is_file($path)) {
            $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.part';
            if (@file_put_contents($tmp, $bytes) === false || ! @rename($tmp, $path)) {
                @unlink($tmp);
                throw new \InvalidArgumentException('The pictures could not be saved right now. Please try again.');
            }
            @chmod($path, 0644);
        }
        return rtrim((string) config('app.url'), '/') . '/' . self::DIR . '/' . $name;
    }
}
