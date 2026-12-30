-- ============================================================
-- Migration 030: CMS media intrinsic dimensions
--
-- WHY THIS EXISTS (measured 2026-12-11)
--
-- cms_media never stored an image's pixel size, and two surfaces were already
-- reading fields that could not exist:
--
--   builder/components/MediaLibrary.tsx  width: item.width as number
--   components/MediaPicker.tsx           item.width ? String(item.width) : ''
--
-- The media list returns `SELECT *` from cms_media, so both reads resolved to
-- undefined/'' on every row — the builder's image settings showed a width and
-- height it could never have. The upload pipeline also threw the numbers away:
-- cmsGenerateThumbnails() calls getimagesize() and discards the result, and the
-- INSERT stored only filename/mime/size/path.
--
-- Two consequences downstream:
--   1. cmsResponsiveImageSrcset($url, $originalWidth) bails out when the width is
--      <= 0, so the featured-image srcset added earlier had never actually
--      emitted anything in production — it was inert, not broken.
--   2. <img> tags had no intrinsic width/height, so every image shifted layout
--      as it loaded (CLS).
--
-- Storing the intrinsic size makes all three measurable and cheap: the library
-- grid can show real dimensions, the public renderer can activate the existing
-- srcset, and the builder can print width/height attributes.
--
-- Idempotent: guarded ADD COLUMN via SET @sql = IF(EXISTS ...) + PREPARE, the
-- same pattern as daily-ledger 051. MySQL 5.7 safe (Compatibility profile): no
-- window functions, no CTEs, no JSON_TABLE. InnoDB/utf8mb4 unchanged.
--
-- Existing rows keep 0 and are healed on demand by cmsMediaFillDimensions(),
-- which probes the file on disk once and writes the values back.
-- ============================================================

SET @cms_media_width = IF(
  EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cms_media' AND COLUMN_NAME = 'width'),
  'SELECT 1',
  'ALTER TABLE cms_media ADD COLUMN width INT UNSIGNED NOT NULL DEFAULT 0 AFTER file_size'
);
PREPARE cms_media_width_st FROM @cms_media_width;
EXECUTE cms_media_width_st;
DEALLOCATE PREPARE cms_media_width_st;

SET @cms_media_height = IF(
  EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cms_media' AND COLUMN_NAME = 'height'),
  'SELECT 1',
  'ALTER TABLE cms_media ADD COLUMN height INT UNSIGNED NOT NULL DEFAULT 0 AFTER width'
);
PREPARE cms_media_height_st FROM @cms_media_height;
EXECUTE cms_media_height_st;
DEALLOCATE PREPARE cms_media_height_st;
