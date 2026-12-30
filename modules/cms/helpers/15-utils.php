<?php

declare(strict_types=1);

/**
 * Serialize JSON for safe embedding in an HTML script element.
 */
function cmsJsonForScriptHtml(mixed $value): string
{
    $json = json_encode(
        $value,
        JSON_UNESCAPED_SLASHES
        | JSON_UNESCAPED_UNICODE
        | JSON_HEX_TAG
        | JSON_HEX_AMP
        | JSON_HEX_APOS
        | JSON_HEX_QUOT
    );

    return is_string($json) ? $json : '';
}

function cmsNormalizePublishAt(mixed $value): ?string
{
    if (!is_string($value)) {
        return null;
    }

    $value = trim($value);
    if ($value === '') {
        return null;
    }

    $value = str_replace('T', ' ', $value);
    if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $value) === 1) {
        $value .= ':00';
    }

    $ts = strtotime($value);
    if ($ts === false) {
        return null;
    }

    return date('Y-m-d H:i:s', $ts);
}

/**
 * Process post excerpts for public display.
 * - If no excerpt exists, falls back to body text (HTML stripped).
 * - Strips HTML tags and truncates to the configured excerpt_length setting.
 */
function cmsProcessPostExcerpts(array $posts, ?int $maxLen = null): array
{
    if ($maxLen === null) {
        $settings = readCmsSettings();
        $maxLen = max(20, (int)($settings['excerpt_length'] ?? 160));
    }

    foreach ($posts as &$post) {
        $text = '';
        if (!empty($post['excerpt'])) {
            $text = strip_tags((string)$post['excerpt']);
        } elseif (!empty($post['body'])) {
            $text = strip_tags((string)$post['body']);
        }

        // Normalise whitespace
        $text = trim(preg_replace('/\s+/', ' ', $text));

        if (mb_strlen($text) > $maxLen) {
            // Break on word boundary
            $text = mb_substr($text, 0, $maxLen);
            $lastSpace = mb_strrpos($text, ' ');
            if ($lastSpace !== false && $lastSpace > $maxLen * 0.6) {
                $text = mb_substr($text, 0, $lastSpace);
            }
            $text .= '…';
        }

        $post['excerpt'] = $text;
    }
    unset($post);

    return $posts;
}

/**
 * Build the SQL predicate for publicly visible content.
 */

function cmsPublicVisibilitySql(string $alias = 'c'): string
{
    $alias = trim($alias) !== '' ? trim($alias) : 'c';
    return "(({$alias}.status = 'published') OR ({$alias}.status = 'scheduled' AND {$alias}.published_at IS NOT NULL AND {$alias}.published_at <= NOW()))";
}

/**
 * Generate a URL-friendly slug from a string.
 */

function cmsSlugify(string $text): string
{
    $slug = strtolower(trim($text));
    $slug = preg_replace('/[^a-z0-9\s\-]/', '', $slug);
    $slug = preg_replace('/[\s\-]+/', '-', $slug);
    $slug = trim($slug, '-');
    return $slug !== '' ? $slug : ('item-' . substr(uniqid('', true), -6));
}

/**
 * Generate a UUID v4.
 */

function cmsUuid(): string
{
    $data = random_bytes(16);
    $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
    $data[8] = chr(ord($data[8]) & 0x3f | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
}

/**
 * Build a tenant-aware absolute base URL for outbound links.
 * Prefers request host/scheme, then falls back to app.url.
 */
function cmsExternalBaseUrl(): string
{
    return external_base_url((string)config('app.url', ''));
}

/**
 * Ensure a slug is unique within cms_content for the given type.
 * If the slug is already taken, appends -2, -3, etc. until unique.
 *
 * @param string   $slug      Desired slug
 * @param string   $type      Content type (post, page, etc.)
 * @param int|null $excludeId Exclude this content ID from the uniqueness check (for updates)
 */
function cmsEnsureUniqueSlug(string $slug, string $type, ?int $excludeId = null): string
{
    $db = cmsDb();
    $base = $slug;
    $counter = 1;

    while (true) {
        $sql = 'SELECT COUNT(*) FROM cms_content WHERE type = :type AND slug = :slug';
        $bind = [':type' => $type, ':slug' => $slug];
        if ($excludeId !== null) {
            $sql .= ' AND id != :eid';
            $bind[':eid'] = $excludeId;
        }
        $stmt = $db->prepare($sql);
        $stmt->execute($bind);
        if ((int)$stmt->fetchColumn() === 0) {
            return $slug;
        }
        $slug = $base . '-' . $counter;
        $counter++;
    }
}

/**
 * Get the CMS uploads directory path.
 */

function cmsUploadsPath(): string
{
    $basePath = BASE_PATH . '/modules/cms/assets/uploads';
    $tid = app()->tenant()->current();
    if ($tid !== null) {
        $basePath .= '/t' . $tid;
    }
    return $basePath;
}

/**
 * Get the public URL for a CMS upload.
 */

function cmsUploadsUrl(string $relativePath): string
{
    $prefix = '/assets/modules/cms/uploads';
    $tid = app()->tenant()->current();
    if ($tid !== null) {
        $prefix .= '/t' . $tid;
    }
    return $prefix . '/' . ltrim($relativePath, '/');
}

/**
 * Build a srcset value from the derivatives generated for a CMS image.
 *
 * @param array<string,int> $sizes derivative suffix => width.
 *
 * NOTE (2026-12-11): the default list deliberately omits `thumb`. That derivative
 * is a CENTRE CROP to an exact 150x150 square (helpers/99-misc.php: crop => true),
 * so it does not preserve the original aspect ratio. Advertising it with a `150w`
 * descriptor is a lie: a browser that selects it renders a 3:2 photo as a square
 * when the image is styled `width:100%;height:auto`. Use
 * cmsResponsiveImageAttributes() when you need the truthful candidate list, since
 * it measures each derivative on disk instead of trusting the nominal width.
 */
function cmsResponsiveImageSrcset(string $url, int $originalWidth, array $sizes = []): string
{
    if (trim($url) === '' || $originalWidth <= 0) {
        return '';
    }

    if ($sizes === []) {
        $sizes = ['medium' => 300, 'large' => 1024];
    }

    $candidates = [];
    foreach ($sizes as $name => $width) {
        $name = trim((string)$name);
        $width = (int)$width;
        if ($name === '' || $width <= 0 || $width >= $originalWidth || isset($candidates[$width])) {
            continue;
        }
        $candidates[$width] = $name;
    }
    ksort($candidates, SORT_NUMERIC);

    $queryPosition = strcspn($url, '?#');
    $path = substr($url, 0, $queryPosition);
    $suffix = substr($url, $queryPosition);
    $slashPosition = strrpos($path, '/');
    $dotPosition = strrpos($path, '.');
    $hasExtension = $dotPosition !== false && ($slashPosition === false || $dotPosition > $slashPosition);

    $srcset = [];
    foreach ($candidates as $width => $name) {
        $derivativeUrl = $hasExtension
            ? substr($path, 0, $dotPosition) . '-' . $name . substr($path, $dotPosition) . $suffix
            : $path . '-' . $name . $suffix;
        $srcset[] = $derivativeUrl . ' ' . $width . 'w';
    }
    $srcset[] = $url . ' ' . $originalWidth . 'w';

    return implode(', ', $srcset);
}

function cmsLegacyUploadsPath(): string
{
    return BASE_PATH . '/modules/cms/assets/uploads';
}

function cmsLegacyUploadsUrl(string $relativePath): string
{
    return '/assets/modules/cms/uploads/' . ltrim($relativePath, '/');
}

/**
 * Resolve the most accurate filesystem path for an uploaded file.
 *
 * Files may exist in either the current tenant-scoped storage or the legacy
 * shared uploads directory, depending on when they were created.
 */
function cmsResolveUploadAbsolutePath(string $relativePath): string
{
    $relativePath = ltrim(str_replace('\\', '/', $relativePath), '/');
    if ($relativePath === '') {
        return cmsUploadsPath();
    }

    $tenantPath = cmsUploadsPath() . '/' . $relativePath;
    if (is_file($tenantPath)) {
        return $tenantPath;
    }

    $legacyPath = cmsLegacyUploadsPath() . '/' . $relativePath;
    if (is_file($legacyPath)) {
        return $legacyPath;
    }

    return $tenantPath;
}

/**
 * Resolve the most accurate public URL for an uploaded file.
 *
 * Prefer the tenant-scoped asset URL when the file exists there; otherwise
 * fall back to the legacy shared upload URL so older media remains reachable.
 */
function cmsResolveUploadUrl(string $relativePath): string
{
    $relativePath = ltrim(str_replace('\\', '/', $relativePath), '/');
    if ($relativePath === '') {
        return cmsUploadsUrl('');
    }

    $tenantPath = cmsUploadsPath() . '/' . $relativePath;
    if (is_file($tenantPath)) {
        return cmsUploadsUrl($relativePath);
    }

    $legacyPath = cmsLegacyUploadsPath() . '/' . $relativePath;
    if (is_file($legacyPath)) {
        return cmsLegacyUploadsUrl($relativePath);
    }

    return cmsUploadsUrl($relativePath);
}

function cmsAllowedMediaMimeTypes(): array
{
    return [
        'image/jpeg',
        'image/png',
        'image/gif',
        'image/webp',
        'image/svg+xml',
        'application/pdf',
        'text/plain',
        'text/csv',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    ];
}

function cmsAllowedMediaExtensions(): array
{
    return ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'pdf', 'txt', 'csv', 'doc', 'docx', 'xls', 'xlsx'];
}

function cmsMediaMaxUploadMb(): int
{
    $settings = function_exists('readCmsSettings') ? readCmsSettings() : [];
    return max(1, min(64, (int)($settings['max_upload_mb'] ?? 2)));
}

function cmsMediaMaxUploadBytes(): int
{
    return cmsMediaMaxUploadMb() * 1024 * 1024;
}

function cmsSafeMediaExtension(string $originalName): string
{
    $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    if (!in_array($ext, cmsAllowedMediaExtensions(), true)) {
        return 'bin';
    }

    return $ext;
}

function cmsGenerateMediaFilename(string $originalName): string
{
    return date('Ymd_His') . '_' . substr(bin2hex(random_bytes(4)), 0, 8) . '.' . cmsSafeMediaExtension($originalName);
}

/**
 * Sanitize SVG content to remove XSS vectors.
 *
 * Strips:
 *  - <script> elements and their content
 *  - on* event handler attributes (onclick, onload, etc.)
 *  - <foreignObject> elements (can embed arbitrary HTML)
 *  - xlink:href / href pointing to data: URIs on <use> elements
 *  - Processing instructions (xml-stylesheet PIs, etc.)
 *
 * This is a defence-in-depth measure. For maximum safety, consider
 * serving SVGs with Content-Disposition: attachment or a separate
 * sandbox origin.
 *
 * @param string $svg Raw SVG content
 * @return string Sanitized SVG content
 */
function cmsSanitizeSvgContent(string $svg): string
{
    if (trim($svg) === '') {
        return $svg;
    }

    // Strip <script> blocks (with content)
    $svg = preg_replace('/<script\b[^>]*>.*?<\/script>/is', '', $svg) ?? $svg;

    // Strip <foreignObject> elements (can contain arbitrary HTML)
    $svg = preg_replace('/<foreignObject\b[^>]*>.*?<\/foreignObject>/is', '', $svg) ?? $svg;

    // Strip on* event attributes
    $svg = preg_replace('/\s+on\w+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]*)/i', '', $svg) ?? $svg;

    // Strip javascript: in href and xlink:href attributes
    $svg = preg_replace('/(\s+(?:xlink:)?href\s*=\s*["\'])\s*javascript:/i', '$1javascript:void(0)', $svg) ?? $svg;

    // Strip data: URIs in <use xlink:href="data:..."> or <use href="data:...">
    $svg = preg_replace('/(<use\b[^>]*\s+(?:xlink:)?href\s*=\s*["\'])data:[^"\']*(["\'])/i', '$1#removed$2', $svg) ?? $svg;

    // Strip XML processing instructions (e.g. xml-stylesheet PI, etc.)
    $svg = preg_replace('/<\?(?!xml\s)[^?]*\?>/i', '', $svg) ?? $svg;

    return $svg;
}

/**
 * Validate an uploadable media file using the shared CMS policy.
 * Returns ['ok' => true, 'mime_type' => ..., 'file_size' => ...] on success.
 */
function cmsValidateMediaUploadFile(string $filePath, string $originalName, int $declaredSize = 0): array
{
    if ($filePath === '' || !is_file($filePath)) {
        return ['ok' => false, 'error' => 'No file uploaded'];
    }

    $actualSize = (int)(@filesize($filePath) ?: 0);
    $effectiveSize = max($declaredSize, $actualSize);
    $maxMb = cmsMediaMaxUploadMb();
    $maxSize = cmsMediaMaxUploadBytes();
    if ($effectiveSize > $maxSize) {
        return ['ok' => false, 'error' => 'File exceeds ' . $maxMb . 'MB limit'];
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mimeType = (string)($finfo->file($filePath) ?: '');
    if ($mimeType === '' || !in_array($mimeType, cmsAllowedMediaMimeTypes(), true)) {
        return ['ok' => false, 'error' => 'File type not allowed: ' . ($mimeType !== '' ? $mimeType : 'unknown')];
    }

    if (function_exists('cmsCheckDangerousFileSignature')) {
        $dangerCheck = cmsCheckDangerousFileSignature($filePath);
        if ($dangerCheck !== null) {
            return ['ok' => false, 'error' => $dangerCheck];
        }
    }

    return [
        'ok' => true,
        'mime_type' => $mimeType,
        'file_size' => $effectiveSize,
        'extension' => cmsSafeMediaExtension($originalName),
        'filename' => cmsGenerateMediaFilename($originalName),
    ];
}

/**
 * Generate thumbnail(s) for an uploaded image using GD.
 * Returns array of generated thumbnail relative paths, keyed by size name.
 */

// ── Content stats helpers ────────────────────────────────────────────────

/**
 * Count words in mixed content (HTML body + optional blocks JSON).
 */
function cmsCalculateWordCount(?string $html, ?string $blocksJson): int
{
    $text = '';
    if ($html !== null && $html !== '') {
        $text .= ' ' . strip_tags($html);
    }
    if ($blocksJson !== null && $blocksJson !== '') {
        // Extract plain text values from the blocks JSON tree
        $decoded = json_decode($blocksJson, true);
        if (is_array($decoded)) {
            array_walk_recursive($decoded, function ($val) use (&$text) {
                if (is_string($val) && strlen($val) < 10000) {
                    $text .= ' ' . strip_tags($val);
                }
            });
        }
    }
    $text = trim($text);
    if ($text === '') {
        return 0;
    }
    return str_word_count($text);
}

/**
 * Calculate estimated reading time in minutes.
 * Falls back to CMS setting `reading_time_wpm` (default 200).
 */
function cmsCalculateReadingTime(int $wordCount): int
{
    $wpm = (int)(readCmsSettings()['reading_time_wpm'] ?? 200);
    $wpm = max(50, $wpm);
    return max(1, (int)ceil($wordCount / $wpm));
}

// ── Builder-type helpers ───────────────────────────────────────────────

/**
 * Return true if the given content type is builder-enabled according to settings.
 */
function cmsBuilderSupportedForType(string $type): bool
{
    $setting = trim((string)(readCmsSettings()['builder_enabled_types'] ?? 'page'));
    $types   = array_filter(array_map('trim', explode(',', $setting)));
    return in_array($type, $types, true);
}

/**
 * Return true if a builder-built content item is locked for classic editing.
 * Combines the `page_builder_enabled` meta flag with the global `builder_enforce_lock` setting.
 */
function cmsBuilderIsLocked(array $meta): bool
{
    if (!cmsPageBuilderEnabled($meta)) {
        return false;
    }
    $enforce = (string)(readCmsSettings()['builder_enforce_lock'] ?? '1');
    return ($enforce === '1');
}

/**
 * Return the public permalink for a content record.
 */
function cmsContentPermalink(array $content): string
{
    $base = rtrim((string)(defined('BASE_URL') ? BASE_URL : ''), '/');
    $slug = (string)($content['slug'] ?? '');
    $type = (string)($content['type'] ?? 'post');
    if ($type === 'page') {
        return $base . '/cms/page/' . $slug;
    }
    if ($type === 'post') {
        return $base . '/cms/blog/' . $slug;
    }
    return $base . '/cms/' . $type . '/' . $slug;
}

// ── Media-usage helpers (requires DB) ────────────────────────────────────

/**
 * Sync media-usage records for a content item after save.
 * Scans `featured_image_id` and `body` + `blocks_json` for embedded media references.
 */
function cmsSyncMediaUsage(int $contentId, array $contentRow, ?string $blocksJson): void
{
    $settings = readCmsSettings();
    if (($settings['media_usage_tracking'] ?? '1') !== '1') {
        return;
    }

    $db = cmsDb();

    // Delete old usage records for this content
    try {
        $db->prepare("DELETE FROM cms_media_usage WHERE content_id = :cid")->execute([':cid' => $contentId]);
    } catch (\Throwable) {
        return;
    }

    $usages = []; // [media_id => usage_type]

    // Featured image
    $fid = (int)($contentRow['featured_image_id'] ?? 0);
    if ($fid > 0) {
        $usages[$fid] = 'featured_image';
    }

    // Blocks JSON — look for media_id, image_id, or src referencing uploads
    if ($blocksJson !== null && $blocksJson !== '') {
        $decoded = json_decode($blocksJson, true);
        if (is_array($decoded)) {
            array_walk_recursive($decoded, function ($val, $key) use (&$usages) {
                if (in_array($key, ['media_id', 'image_id'], true) && is_int($val) && $val > 0) {
                    $usages[$val] = $usages[$val] ?? 'embedded';
                }
            });
        }
    }

    if (empty($usages)) {
        return;
    }

    $insertStmt = $db->prepare(
        "INSERT IGNORE INTO cms_media_usage (media_id, content_id, usage_type) VALUES (:mid, :cid, :utype)"
    );
    foreach ($usages as $mediaId => $usageType) {
        try {
            $insertStmt->execute([':mid' => $mediaId, ':cid' => $contentId, ':utype' => $usageType]);
        } catch (\Throwable) {}
    }
}

/**
 * Invert cmsResolveUploadUrl(): turn a public upload URL back into the relative
 * path the uploads directory understands.
 *
 * Returns '' for anything that is not a local CMS upload (a remote URL has no
 * derivatives, so nothing must be guessed about it).
 */
function cmsImageUploadRelativePath(string $url): string
{
    $url = trim(str_replace('\\', '/', $url));
    if ($url === '') {
        return '';
    }

    // Absolute URL → keep the path component only.
    $parsed = parse_url($url);
    if (is_array($parsed) && !empty($parsed['host'])) {
        $url = (string)($parsed['path'] ?? '');
    }

    // Drop query/fragment: derivatives are addressed by path.
    $cut = strcspn($url, '?#');
    $url = substr($url, 0, $cut);

    $marker = '/assets/modules/cms/uploads/';
    $position = strpos($url, $marker);
    if ($position === false) {
        return '';
    }

    $relative = substr($url, $position + strlen($marker));
    // The uploader scopes files per tenant: /t{tenantId}/2026/12/file.jpg
    if (preg_match('#^t\d+/#', $relative) === 1) {
        $relative = (string)preg_replace('#^t\d+/#', '', $relative);
    }

    return ltrim($relative, '/');
}

/**
 * Measure one file in the uploads directory (memoised per request).
 *
 * @return array{path:string,width:int,height:int}
 */
function cmsImageMediaInfo(string $relativePath): array
{
    static $cache = [];

    $relativePath = ltrim(str_replace('\\', '/', $relativePath), '/');
    if ($relativePath === '') {
        return ['path' => '', 'width' => 0, 'height' => 0];
    }
    if (isset($cache[$relativePath])) {
        return $cache[$relativePath];
    }

    $absolute = cmsResolveUploadAbsolutePath($relativePath);
    $info = ['path' => $absolute, 'width' => 0, 'height' => 0];
    if (is_file($absolute)) {
        $measured = @getimagesize($absolute);
        if (is_array($measured) && (int)$measured[0] > 0 && (int)$measured[1] > 0) {
            $info['width'] = (int)$measured[0];
            $info['height'] = (int)$measured[1];
        }
    }

    return $cache[$relativePath] = $info;
}

/**
 * Truthful responsive-image attributes for a local CMS upload.
 *
 * Everything here is measured from the files on disk rather than inferred from a
 * naming convention, because both inferences are wrong in this module:
 *
 *  - `medium`/`large` are FIT-BOX limits, not widths. A 200x3000 portrait gets a
 *    "medium" derivative only 20px wide, so advertising `-medium 300w` would be a
 *    lie the browser acts on.
 *  - `thumb` is a CENTRE CROP to 150x150 and therefore changes the aspect ratio.
 *    Selecting it for a non-square photo distorts the image.
 *
 * Candidates are dropped unless the derivative exists, is narrower than the
 * original, and keeps the original's aspect ratio (within 2%).
 *
 * @param array{derivatives?:string[],sizes?:string} $options
 * @return array{width?:int,height?:int,srcset?:string,sizes?:string}
 */
function cmsResponsiveImageAttributes(string $url, array $options = []): array
{
    $relative = cmsImageUploadRelativePath($url);
    if ($relative === '') {
        return [];
    }

    $original = cmsImageMediaInfo($relative);
    if ($original['width'] <= 0 || $original['height'] <= 0) {
        return [];
    }

    $attributes = ['width' => $original['width'], 'height' => $original['height']];

    $derivativeSuffixes = $options['derivatives'] ?? ['medium', 'large'];
    $originalRatio = $original['width'] / $original['height'];
    $directory = dirname($relative);
    $directory = ($directory === '.' || $directory === '/') ? '' : $directory . '/';
    $base = pathinfo($relative, PATHINFO_FILENAME);
    $extension = pathinfo($relative, PATHINFO_EXTENSION);
    $extensionSuffix = $extension !== '' ? '.' . $extension : '';

    $candidates = [];
    foreach ($derivativeSuffixes as $suffix) {
        $suffix = trim((string)$suffix);
        if ($suffix === '') {
            continue;
        }

        $derivativeRelative = $directory . $base . '-' . $suffix . $extensionSuffix;
        $derivative = cmsImageMediaInfo($derivativeRelative);
        if ($derivative['width'] <= 0 || $derivative['height'] <= 0) {
            continue;
        }
        if ($derivative['width'] >= $original['width']) {
            continue;
        }
        $derivativeRatio = $derivative['width'] / $derivative['height'];
        if (abs($derivativeRatio - $originalRatio) > 0.02) {
            continue;
        }

        $candidates[$derivative['width']] = cmsResolveUploadUrl($derivativeRelative);
    }

    if ($candidates === []) {
        return $attributes;
    }

    ksort($candidates, SORT_NUMERIC);

    $srcset = [];
    foreach ($candidates as $width => $derivativeUrl) {
        $srcset[] = $derivativeUrl . ' ' . $width . 'w';
    }
    $srcset[] = $url . ' ' . $original['width'] . 'w';

    $attributes['srcset'] = implode(', ', $srcset);
    $attributes['sizes'] = (string)($options['sizes']
        ?? '(max-width: ' . $original['width'] . 'px) 100vw, ' . $original['width'] . 'px');

    return $attributes;
}

/**
 * Give a cms_media row its intrinsic size, measuring the file when the stored
 * value is still 0 (rows that predate the dimensions columns).
 *
 * The write-back is best-effort: a read-only media row must not break a listing.
 *
 * @param array<string,mixed> $row
 * @return array<string,mixed>
 */
function cmsMediaFillDimensions(array $row): array
{
    $storedWidth = (int)($row['width'] ?? 0);
    $storedHeight = (int)($row['height'] ?? 0);

    if ($storedWidth > 0 && $storedHeight > 0) {
        return $row;
    }

    $filePath = (string)($row['file_path'] ?? '');
    if ($filePath === '') {
        return $row;
    }

    $measured = cmsImageMediaInfo($filePath);
    if ($measured['width'] <= 0 || $measured['height'] <= 0) {
        return $row;
    }

    $row['width'] = $measured['width'];
    $row['height'] = $measured['height'];

    $mediaId = (int)($row['id'] ?? 0);
    if ($mediaId > 0) {
        try {
            $stmt = cmsDb()->prepare('UPDATE cms_media SET width = :w, height = :h WHERE id = :id AND width = 0');
            $stmt->execute([':w' => $measured['width'], ':h' => $measured['height'], ':id' => $mediaId]);
        } catch (\Throwable) {
            // Read-only or mid-migration: the caller still gets the measured value.
        }
    }

    return $row;
}
