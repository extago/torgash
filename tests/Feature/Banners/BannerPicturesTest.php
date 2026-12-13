<?php

namespace Tests\Feature\Banners;

use App\Core\Settings\SettingsManager;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Tests\TestCase;
use Torgash\Banners\Fields;
use Torgash\Banners\Models\Banner;
use Torgash\Banners\Models\Template;
use Torgash\Media\ImageProcessor;

/**
 * A banner's pictures get the banner's own copies (Torgash\Banners\Pictures),
 * not the product photos' square thumbnails: the token used to hand out the
 * 2400 px original, and `|small` a padded square of a wide picture.
 */
class BannerPicturesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');

        // The product photos' settings at their most hostile to a banner.
        $settings = app(SettingsManager::class);
        $settings->set('torgash.media', 'thumb_fit', 'pad');
        $settings->set('torgash.media', 'trim_borders', true);
        $settings->set('torgash.media', 'original_untouched', false);
    }

    public function test_a_picture_gets_webp_copies_at_its_own_shape_and_keeps_its_edges(): void
    {
        $media = $this->upload($banner = $this->banner(), $this->image(2000, 800));

        // Trimming is for product photos: a banner's white margin stays.
        $this->assertSame([2000, 800], [$media->getCustomProperty('width'), $media->getCustomProperty('height')]);

        foreach (['banner-480' => [480, 192], 'banner-960' => [960, 384], 'banner-1920' => [1920, 768]] as $name => $size) {
            $this->assertTrue($media->hasGeneratedConversion($name), $name);
            $path = Storage::disk('public')->path($media->getPathRelativeToRoot($name));
            $this->assertStringEndsWith('.webp', $path);
            $this->assertSame($size, array_slice(getimagesize($path), 0, 2), $name.' keeps the shape');
        }

        $this->assertFalse($media->hasGeneratedConversion('thumb-400x400'), 'no product thumbnails');

        $field = ['key' => 'image', 'type' => 'image', 'fallback' => ''];
        $this->assertStringContainsString('banner-1920.webp', Fields::render($field, [], $banner->fresh()));
        $this->assertStringContainsString('banner-960.webp', Fields::render($field, [], $banner->fresh(), 'small'));
        $this->assertStringContainsString('banner-480.webp', (string) $banner->fresh()->thumbUrl());
    }

    public function test_a_narrow_picture_is_never_enlarged(): void
    {
        $media = $this->upload($this->banner(), $this->image(600, 300));

        $path = Storage::disk('public')->path($media->getPathRelativeToRoot('banner-1920'));
        $this->assertSame([600, 300], array_slice(getimagesize($path), 0, 2));
    }

    public function test_switched_off_the_copies_keep_the_uploaded_format(): void
    {
        app(SettingsManager::class)->set('torgash.banners', 'webp', false);

        $media = $this->upload($this->banner(), $this->image(1200, 600, 'png'));

        $this->assertStringEndsWith('.png', $media->getPathRelativeToRoot('banner-960'));
    }

    public function test_a_gif_is_shown_as_uploaded(): void
    {
        $media = $this->upload($banner = $this->banner(), $this->image(800, 400, 'gif'));

        $this->assertSame([], array_filter($media->generated_conversions ?? []));
        $this->assertStringEndsWith('.gif', Fields::render(['key' => 'image', 'type' => 'image', 'fallback' => ''], [], $banner->fresh()));
    }

    protected function banner(): Banner
    {
        return Banner::query()->create([
            'name' => 'Pictures',
            'template_id' => Template::query()->where('key', 'hero')->firstOrFail()->id,
            'enabled' => true,
            'values' => [],
        ]);
    }

    protected function upload(Banner $banner, UploadedFile $file): Media
    {
        return app(ImageProcessor::class)->addUpload($banner, $file, Fields::collection('image'))->fresh();
    }

    /** A real picture with a white margin all round — what the trimmer would cut. */
    protected function image(int $width, int $height, string $format = 'jpg'): UploadedFile
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        imagefilledrectangle($image, (int) ($width / 5), (int) ($height / 5), (int) ($width * 4 / 5), (int) ($height * 4 / 5), imagecolorallocate($image, 20, 30, 50));

        $path = tempnam(sys_get_temp_dir(), 'tg').'.'.$format;

        match ($format) {
            'png' => imagepng($image, $path),
            'gif' => imagegif($image, $path),
            default => imagejpeg($image, $path, 88),
        };

        return new UploadedFile($path, 'banner.'.$format, null, null, true);
    }
}
