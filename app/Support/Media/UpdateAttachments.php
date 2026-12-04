<?php

namespace App\Support\Media;

use Illuminate\Support\Str;

/**
 * Limits for the photos of a work order update, whether added in EMS or sent by email, and for the photos that go out
 * again in the update email. Only photos are accepted; they are resized before they are stored (ImageOptimizer), so
 * what is emailed is usually a few hundred KB each.
 */
final class UpdateAttachments
{
    /** Largest photo, in kilobytes (Filament's maxSize unit): 5 MB. */
    public const MAX_FILE_KB = 5 * 1024;

    public const MAX_FILE_BYTES = self::MAX_FILE_KB * 1024;

    /** Photos per update. */
    public const MAX_FILES = 5;

    /**
     * Photos attached to one email, together. Attachments grow by about a third when encoded for email, and most mail
     * servers refuse messages over 25 MB, so 15 MB stays safely under that. Photos past it stay in EMS.
     */
    public const MAX_EMAIL_BYTES = 15 * 1024 * 1024;

    /**
     * The photo types accepted: the extension and what the content must really be.
     *
     * @var array<string, string>
     */
    private const ACCEPTED = [
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp',
        'gif' => 'image/gif',
    ];

    /**
     * For the upload field: the MIME types accepted.
     *
     * @return list<string>
     */
    public static function mimeTypes(): array
    {
        return array_values(array_unique(self::ACCEPTED));
    }

    /**
     * Whether a file may be kept and emailed: a photo whose content matches its extension, so a video, document or
     * program renamed to .jpg is still refused.
     */
    public static function isAccepted(string $fileName, string $contentMimeType): bool
    {
        $extension = Str::lower(pathinfo($fileName, PATHINFO_EXTENSION));
        $mimeType = Str::lower(trim(Str::before($contentMimeType, ';')));

        return (self::ACCEPTED[$extension] ?? null) === $mimeType;
    }

    /** "5 photos, 5 MB each", for help texts. */
    public static function description(): string
    {
        return self::MAX_FILES.' photos, '.(self::MAX_FILE_KB / 1024).' MB each';
    }
}
