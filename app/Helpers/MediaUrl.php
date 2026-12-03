<?php

namespace App\Helpers;

/**
 * Single place that knows how uploaded media is addressed.
 *
 * Everything lives on the "public" disk and is served through the public/storage symlink:
 *
 *   uploads/posts/{userCode}/{postUuid}/{file}        post images / videos
 *   uploads/announcements/{userCode}/{uuid}/{file}    announcement images / attachments
 *   uploads/comments/{userCode}/{file}                comment images
 *   uploads/{userCode}/cvphoto/{uuid}/{file}          profile photo
 *   uploads/{userCode}/coverphoto/{uuid}/{file}       cover photo
 *   uploads/{userCode}/JobPosting/{uuid}/{file}       job posting image
 *   uploads/business/logo/{uuid}/{file}               business logo
 *
 * The default avatar is NOT an upload: it ships with the code as public/images/default-profile.png
 * (see defaultAvatar()), so a new server needs no file copied into storage. Old references to
 * uploads/DEFAULTPROFILE/DEFAULTPROFILE.png are mapped to it.
 *
 * Older rows stored absolute URLs on other hosts (api.nexsuz.com, exploredition.com) and shapes
 * such as /storage/app/public/uploads/...  normalize() maps every historical shape to the correct
 * URL for the CURRENT host, so no stored data has to be rewritten.
 */
class MediaUrl
{
    private const PATTERNS = [
        '#uploads/posts/.+$#',
        '#uploads/announcements/.+$#',
        '#uploads/comments/.+$#',
        '#uploads/\d+/(?:cvphoto|coverphoto|cover_photo)/.+$#',
        '#uploads/\d+/JobPosting/.+$#',                 // job posting images (public job board)
        '#uploads/business/logo/.+$#',                  // NEXSUZ business logo
        // never here: uploads/{code}/resumes, uploads/{code}/AppliedJobsResume, contact-inquiry files.
        // Those live on the PRIVATE disk and are only served by authenticated download endpoints.
    ];

    /** the default avatar, shipped in public/ with the code (no upload in storage needed) */
    public const DEFAULT_AVATAR = 'images/default-profile.png';

    /** Browser-ready URL of the default avatar on THIS server. */
    public static function defaultAvatar(): string
    {
        return url(self::DEFAULT_AVATAR);
    }

    /** Path relative to the public disk (uploads/...), or null if the value is not one of our media files. */
    public static function relativePath(?string $stored): ?string
    {
        if (!$stored) {
            return null;
        }
        foreach (self::PATTERNS as $pattern) {
            if (preg_match($pattern, $stored, $m)) {
                return $m[0];
            }
        }

        return null;
    }

    /** Browser-ready absolute URL for any stored value (non-media values are returned unchanged). */
    public static function normalize(?string $stored): ?string
    {
        // the old stored default avatar (any host, any shape) -> the one shipped with the code
        if ($stored && preg_match('#uploads/DEFAULTPROFILE/[^/?\#]+$#', $stored)) {
            return self::defaultAvatar();
        }
        $relative = self::relativePath($stored);

        return $relative ? url('storage/' . $relative) : $stored;
    }

    /** Map the path_url of every item in a list of rows/models. */
    public static function normalizeAll($rows)
    {
        foreach ($rows as $row) {
            $row->path_url = self::normalize($row->path_url ?? null);
        }

        return $rows;
    }
}
