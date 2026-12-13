<?php

namespace Torgash\Banners;

use Spatie\Image\Enums\Fit;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Torgash\Media\Gallery;
use Torgash\Media\ImageSettings;

/**
 * A banner's own copies of its pictures — not the product photos' thumbnails.
 *
 * Those are squares made for a catalogue card (120/400/800, padded or cut to
 * a box if the media settings say so), so a banner used to get either its
 * ORIGINAL (the default token asks for 1200 px, wider than any thumbnail: a
 * 2400 px JPEG or PNG, the heaviest file on the home page) or, with `|small`,
 * a padded or cropped square of a 1200 × 700 picture. Here a picture keeps
 * its own shape, is never wider than the copy's width (never enlarged), and
 * is WebP unless the shop switched that off in the module's settings.
 *
 * The names must not look like a thumbnail's (`thumb-WxH`): rebuilding the
 * thumbnails deletes every such file the media settings no longer list.
 */
final class Pictures
{
    public const MODULE = 'torgash.banners';

    /** Copy name => its greatest width, px, narrowest first. */
    public const SIZES = [
        'banner-480' => 480,
        'banner-960' => 960,
        'banner-1920' => 1920,
    ];

    /** How much taller than wide a copy may be — an upright card, never a ribbon. */
    protected const TALLEST = 3;

    public static function conversions(HasMedia $model, ?Media $media = null): void
    {
        // A copy of an animated GIF keeps its first frame and throws the
        // animation away: such a picture is served as it was uploaded.
        if ($media && $media->mime_type === 'image/gif') {
            return;
        }

        $webp = self::webp();
        $quality = $webp ? self::webpQuality() : ImageSettings::thumbQuality();

        foreach (self::SIZES as $name => $width) {
            $conversion = $model->addMediaConversion($name)
                ->fit(Fit::Max, $width, $width * self::TALLEST)
                ->quality($quality)
                ->nonQueued();

            // A webp written by the encoder is final: the optimiser's cwebp
            // pass re-encodes it lossy again (see Gallery::conversions()).
            $webp ? $conversion->format('webp')->nonOptimized() : $conversion->keepOriginalImageFormat();
        }
    }

    /**
     * The narrowest copy at least $minWidth wide. A picture uploaded before
     * the copies existed (until "Rebuild thumbnails" is run) or a GIF gets
     * what it always got.
     */
    public static function url(Media $media, int $minWidth): string
    {
        foreach (self::SIZES as $name => $width) {
            if ($width >= $minWidth && $media->hasGeneratedConversion($name)) {
                return $media->getUrl($name);
            }
        }

        return Gallery::thumbUrl($media, $minWidth);
    }

    public static function webp(): bool
    {
        return (bool) setting(self::MODULE, 'webp', true);
    }

    /** The module's own, or the media settings' WebP quality when left empty. */
    public static function webpQuality(): int
    {
        $quality = (int) setting(self::MODULE, 'webp_quality');

        return $quality >= 1 && $quality <= 100 ? $quality : ImageSettings::webpQuality();
    }
}
