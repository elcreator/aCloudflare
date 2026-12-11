# Images (cfImage)

## Images (cfImage)

`cfImage` prints an `<img>` that loads through Cloudflare Image Transformations
(`/cdn-cgi/image/width=…,quality=…,format=auto,onerror=redirect/<path>`). It adds a `srcset` for `images.widths`
(never wider than the file), `width`/`height` read once from the file, `loading="lazy"` and `decoding="async"`.

- Snippet: ``[[cfImage? &src=`assets/images/card.png` &w=`600` &alt=`Card`]]`` (`&tag=`0`` prints only the URL).
- Blade: `@cfImage('assets/images/card.png', ['w' => 600, 'alt' => $title])`.
- aLatteX: `{cfImage 'assets/images/card.png', w: 600}`, or `{cfImageUrl('…', [w: 600])}` for the URL alone.
- PHP: `\Elcreator\aCloudflare\Images\CfImage::render($src, ['w' => 600])`, or `CfImage::make()->url()` / `->attributes()`.
- DocLister: `&prepare=`\Elcreator\aCloudflare\Images\CfImage::prepare`` `&cfImageFields=`image`` `&cfImageWidth=`600``
  adds `[+image.cfImage+]` and `[+image.cfImageUrl+]`.
- sGallery: `CfImage::gallery($item, ['w' => 600])` wraps `$item->src`.

With `images.transformations = auto`, URLs are transformed only for a host whose zone the settings doctor saw with
Transformations on. Otherwise the helper prints the original URL, or with `images.fallback = webp` a local WebP
thumbnail made once by the core's phpThumb. The template stays the same either way. The doctor estimates monthly
unique transformations (images × widths) against the Free quota (`images.free_quota`).
