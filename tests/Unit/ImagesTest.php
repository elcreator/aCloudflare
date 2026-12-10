<?php

use Elcreator\aCloudflare\Api\Client;
use Elcreator\aCloudflare\Doctor\ZoneDoctor;
use Elcreator\aCloudflare\Images\CfImage;
use Elcreator\aCloudflare\Images\ImageHooks;
use Elcreator\aCloudflare\Images\LatteExtension;
use Elcreator\aCloudflare\Images\Quota;
use Elcreator\aCloudflare\Support\State;
use Elcreator\aCloudflare\Zones\ZoneMap;

/** A helper with fixed decisions: no config lookup, no file reads. */
function acfImage(bool $transform, ?array $size = [1200, 800], ?Closure $thumb = null, string $base = '/nonexistent-site/'): CfImage
{
    return new CfImage($transform, static fn (string $file) => $size, $thumb ?? static fn () => null, $base, '/', 'example.com');
}

/** @return array<string, string> attributes of the first <img> */
function acfImgAttributes(string $html): array
{
    preg_match_all('/\s([a-z]+)="([^"]*)"/', $html, $m, PREG_SET_ORDER);
    $attributes = [];

    foreach ($m as [, $name, $value]) {
        $attributes[$name] = html_entity_decode($value, ENT_QUOTES);
    }

    return $attributes;
}

beforeEach(function () {
    $this->app = acfReset();
});

it('builds /cdn-cgi/image URLs with a srcset that never exceeds the file or twice the width', function () {
    $image = acfImage(true);

    expect($image->url('assets/images/a b.jpg', ['w' => 600]))
        ->toBe('/cdn-cgi/image/width=600,quality=85,format=auto,onerror=redirect/assets/images/a%20b.jpg');

    $a = acfImgAttributes($image->tag('/assets/images/card.png', ['w' => 600, 'alt' => 'A "card"', 'class' => 'thumb']));

    expect($a['src'])->toBe('/cdn-cgi/image/width=600,quality=85,format=auto,onerror=redirect/assets/images/card.png')
        ->and($a['srcset'])->toBe(implode(', ', array_map(
            static fn (int $w) => '/cdn-cgi/image/width=' . $w . ',quality=85,format=auto,onerror=redirect/assets/images/card.png ' . $w . 'w',
            [320, 600, 640, 960]
        )))
        ->and($a['sizes'])->toBe('(max-width: 600px) 100vw, 600px')
        ->and($a['width'])->toBe('600')
        ->and($a['height'])->toBe('400')
        ->and($a['alt'])->toBe('A "card"')
        ->and($a['class'])->toBe('thumb')
        ->and($a['loading'])->toBe('lazy')
        ->and($a['decoding'])->toBe('async');
});

it('fits a height-only or mismatched box inside the file ratio unless a transformed fit fills it', function () {
    $on = acfImage(true);
    $off = acfImage(false);

    $hOnly = acfImgAttributes($on->tag('assets/images/a.jpg', ['h' => 300]));
    $box = acfImgAttributes($on->tag('assets/images/a.jpg', ['w' => 600, 'h' => 600]));
    $cover = acfImgAttributes($on->tag('assets/images/a.jpg', ['w' => 600, 'h' => 600, 'fit' => 'cover']));
    $coverOff = acfImgAttributes($off->tag('assets/images/a.jpg', ['w' => 600, 'h' => 600, 'fit' => 'cover']));

    expect([$hOnly['width'], $hOnly['height']])->toBe(['450', '300'])
        ->and($hOnly['src'])->toStartWith('/cdn-cgi/image/width=450,quality=')
        ->and([$box['width'], $box['height']])->toBe(['600', '400'])
        ->and($box['src'])->not->toContain('height=')
        ->and([$cover['width'], $cover['height']])->toBe(['600', '600'])
        ->and($cover['src'])->toContain('width=600,height=600,fit=cover')
        // The original file cannot be cropped: the fallback keeps the file's ratio.
        ->and([$coverOff['width'], $coverOff['height']])->toBe(['600', '400']);
});

it('does not upscale, keeps the ratio with a height and honours quality, fit and sizes', function () {
    $image = acfImage(true, [1000, 500]);

    $a = acfImgAttributes($image->tag('assets/images/wide.jpg', ['w' => 2000, 'h' => 1000, 'q' => 60, 'fit' => 'cover', 'sizes' => '50vw', 'lazy' => '0']));

    expect($a['width'])->toBe('1000')
        ->and($a['height'])->toBe('500')
        ->and($a['src'])->toBe('/cdn-cgi/image/width=1000,height=500,fit=cover,quality=60,format=auto,onerror=redirect/assets/images/wide.jpg')
        ->and($a['sizes'])->toBe('50vw')
        ->and($a['loading'])->toBe('eager')
        ->and($image->url('assets/images/wide.jpg', ['fit' => 'evil";x']))->not->toContain('fit=');

    $plain = acfImgAttributes($image->tag('assets/images/wide.jpg'));
    expect($plain['width'])->toBe('1000')
        ->and($plain['height'])->toBe('500')
        ->and($plain['sizes'])->toBe('100vw')
        ->and($plain['src'])->toBe('/cdn-cgi/image/quality=85,format=auto,onerror=redirect/assets/images/wide.jpg');
});

it('leaves the template unchanged when Transformations are off: same tag, original URL', function () {
    config(['cms.settings.aCloudflare.images.transformations' => 'off']);
    $params = ['src' => 'assets/images/card.png', 'w' => '600', 'alt' => 'Card'];
    $this->app->instance(CfImage::class, new CfImage(null, static fn () => [1200, 800], null, '/nonexistent-site/', '/', 'example.com'));

    $off = acfImgAttributes(CfImage::snippet($params));

    config(['cms.settings.aCloudflare.images.transformations' => 'on']);
    $this->app->instance(CfImage::class, new CfImage(null, static fn () => [1200, 800], null, '/nonexistent-site/', '/', 'example.com'));
    $on = acfImgAttributes(CfImage::snippet($params));

    $shape = static fn (array $a) => array_diff_key($a, array_flip(['src', 'srcset', 'sizes']));

    expect($off['src'])->toBe('assets/images/card.png')
        ->and($off)->not->toHaveKey('srcset')
        ->and($on['src'])->toStartWith('/cdn-cgi/image/width=600,')
        ->and($shape($off))->toBe($shape($on))
        ->and($shape($off))->toBe(['width' => '600', 'height' => '400', 'alt' => 'Card', 'loading' => 'lazy', 'decoding' => 'async'])
        ->and(CfImage::render('assets/images/card.png', ['tag' => false]))->toStartWith('/cdn-cgi/image/');
});

it('falls back to a local WebP thumbnail when configured, else to the original', function () {
    config(['cms.settings.aCloudflare.images.fallback' => 'webp']);
    $base = acfTempDir() . '/';
    mkdir($base . 'assets/images', 0777, true);
    file_put_contents($base . 'assets/images/card.png', 'png');
    $calls = [];
    $thumb = static function (string $path, ?int $w, int $q) use (&$calls) {
        $calls[] = [$path, $w, $q];

        return 'assets/cache/images/card-600x-abc.webp';
    };

    expect(acfImage(false, [1200, 800], $thumb, $base)->url('assets/images/card.png', ['w' => 600]))->toBe('/assets/cache/images/card-600x-abc.webp')
        ->and($calls)->toBe([['assets/images/card.png', 600, 85]])
        // Missing file or a failing thumbnailer: the original URL.
        ->and(acfImage(false, [1200, 800], $thumb, $base)->url('assets/images/missing.png'))->toBe('assets/images/missing.png')
        ->and(acfImage(false, [1200, 800], static fn () => throw new RuntimeException('gd'), $base)->url('assets/images/card.png'))->toBe('assets/images/card.png');
});

it('passes through what it must not transform', function () {
    $image = acfImage(true);

    foreach ([
        'assets/images/logo.svg', 'assets/images/anim.gif', 'data:image/png;base64,AAAA', 'https://cdn.other.org/a.jpg',
        '//cdn.other.org/a.jpg', 'assets/../core/custom/.env.jpg', 'assets/images/a.jpg?v=2', 'mailto:x@example.com',
        '/cdn-cgi/image/width=10/a.jpg',
    ] as $src) {
        expect($image->url($src, ['w' => 300]))->toBe($src);
    }

    expect($image->url('https://www.example.com/assets/images/a.jpg', ['w' => 300]))
        ->toBe('/cdn-cgi/image/width=300,quality=85,format=auto,onerror=redirect/assets/images/a.jpg')
        ->and($image->tag(''))->toBe('')
        ->and(acfImgAttributes($image->tag('assets/images/logo.svg', ['w' => 120])))->toMatchArray(['src' => 'assets/images/logo.svg', 'width' => '120']);
});

it('decides from config, or for auto from the stored doctor state of the host zone', function () {
    $this->app->instance(ZoneMap::class, acfEdgeZones([ACF_EZ1]));

    expect(CfImage::decide('example.com'))->toBeFalse();

    State::put(ZoneDoctor::STATE, ['zones' => [ACF_EZ1 => ['items' => [], ZoneDoctor::IMAGES_SETTING => 'on']]]);
    expect(CfImage::decide('example.com'))->toBeTrue()
        ->and(CfImage::decide('localhost'))->toBeFalse();

    State::put(ZoneDoctor::STATE, ['zones' => [ACF_EZ1 => ['items' => [], ZoneDoctor::IMAGES_SETTING => 'off']]]);
    expect(CfImage::decide('example.com'))->toBeFalse();

    config(['cms.settings.aCloudflare.images.transformations' => 'on']);
    expect(CfImage::decide('localhost'))->toBeTrue();

    config(['cms.settings.aCloudflare.images.transformations' => 'off']);
    State::put(ZoneDoctor::STATE, ['zones' => [ACF_EZ1 => ['items' => [], ZoneDoctor::IMAGES_SETTING => 'on']]]);
    expect(CfImage::decide('example.com'))->toBeFalse();
});

it('records image_resizing from the settings list during a doctor run', function () {
    $list = [['id' => 'image_resizing', 'value' => 'on', 'editable' => true], ['id' => 'ssl', 'value' => 'strict', 'editable' => true]];
    $doctor = new ZoneDoctor(new Client('tok-img', acfMockHandler([acfCfOk($list), acfCfOk(['value' => 'on'])])), acfEdgeZones([ACF_EZ1]), acfEdgeTokens());

    $doctor->run();

    expect(ZoneDoctor::state()[ACF_EZ1][ZoneDoctor::IMAGES_SETTING])->toBe('on');
});

it('serves the snippet, the Blade directive, DocLister prepare, the sGallery helper and the Latte entry', function () {
    $this->app->instance(CfImage::class, acfImage(true));
    $compiler = new Illuminate\View\Compilers\BladeCompiler(new Illuminate\Filesystem\Filesystem(), acfTempDir());
    $this->app->instance('blade.compiler', $compiler);
    ImageHooks::register($this->app);

    $dl = new class {
        public function getCFGDef(string $key, $default)
        {
            return ['cfImageWidth' => '300', 'cfImageFields' => 'image,thumb'][$key] ?? $default;
        }
    };
    $data = CfImage::prepare(['image' => 'assets/images/a.jpg', 'thumb' => '', 'pagetitle' => 'Page <1>'], null, $dl);
    $named = call_user_func_array(CfImage::class . '::prepare', ['data' => ['image' => 'assets/images/a.jpg'], 'modx' => null, '_DocLister' => $dl, '_extDocLister' => null]);

    expect($compiler->compileString("@cfImage('a.jpg', ['w' => 300])"))->toBe('<?php echo \\' . CfImage::class . "::render('a.jpg', ['w' => 300]); ?>")
        ->and(is_callable(CfImage::class . '::snippet'))->toBeTrue()
        ->and(is_callable(CfImage::class . '::prepare'))->toBeTrue()
        ->and(CfImage::snippet(['src' => 'assets/images/a.jpg', 'w' => '300', 'tag' => '0']))->toBe('/cdn-cgi/image/width=300,quality=85,format=auto,onerror=redirect/assets/images/a.jpg')
        ->and($data['image.cfImageUrl'])->toBe('/cdn-cgi/image/width=300,quality=85,format=auto,onerror=redirect/assets/images/a.jpg')
        ->and($data['image.cfImage'])->toContain('alt="Page &lt;1&gt;"')->toContain('width="300"')
        ->and($data)->not->toHaveKey('thumb.cfImage')
        ->and($named['image.cfImageUrl'])->toBe($data['image.cfImageUrl'])
        ->and(CfImage::gallery((object) ['src' => 'assets/images/a.jpg', 'alt' => 'G'], ['w' => 300]))->toContain('alt="G"')->toContain('/cdn-cgi/image/width=300')
        ->and(CfImage::gallery(['src' => 'assets/images/a.jpg'], ['tag' => false, 'w' => 300]))->toStartWith('/cdn-cgi/image/width=300')
        ->and(CfImage::latte(['assets/images/a.jpg', 'w' => 300, 'tag' => false]))->toStartWith('/cdn-cgi/image/width=300')
        ->and(CfImage::latte(['assets/images/a.jpg', ['w' => 300, 'tag' => false]]))->toStartWith('/cdn-cgi/image/width=300')
        // Latte is aLatteX's dependency: without it the extension class does not exist.
        ->and(class_exists(LatteExtension::class))->toBeFalse()
        ->and(CfImage::render(['not', 'a', 'string']))->toBe('');
});

it('reads intrinsic sizes from the file once per request', function () {
    $dir = acfTempDir();
    $png = imagecreatetruecolor(40, 20);
    imagepng($png, $dir . '/a.png');
    $reads = 0;
    $image = new CfImage(true, static function (string $file) use (&$reads) {
        $reads++;

        return CfImage::readSize($file);
    }, null, $dir . '/', '/', 'example.com');

    $first = acfImgAttributes($image->tag('a.png'));
    $image->tag('a.png', ['w' => 10]);

    expect($first['width'])->toBe('40')
        ->and($first['height'])->toBe('20')
        ->and($reads)->toBe(1)
        ->and(CfImage::readSize($dir . '/missing.png'))->toBeNull();
});

it('estimates monthly transformations against the Free quota', function () {
    $base = acfTempDir() . '/';
    mkdir($base . 'assets/images/sub', 0777, true);

    foreach (['a.jpg', 'b.PNG', 'c.svg', 'sub/d.webp', 'sub/e.txt'] as $file) {
        file_put_contents($base . 'assets/images/' . $file, 'x');
    }

    config(['cms.settings.aCloudflare.images.free_quota' => 20]);
    $estimate = Quota::estimate(['assets/images', '../etc', 'missing'], $base);

    expect($estimate)->toMatchArray(['images' => 3, 'widths' => 6, 'estimate' => 18, 'quota' => 20, 'percent' => 90, 'status' => 'warn', 'capped' => false]);

    config(['cms.settings.aCloudflare.images.free_quota' => 10]);
    expect(Quota::estimate(['assets/images'], $base)['status'])->toBe('bad');

    config(['cms.settings.aCloudflare.images.free_quota' => 1000]);
    expect(Quota::estimate(['assets/images'], $base)['status'])->toBe('ok');
});
