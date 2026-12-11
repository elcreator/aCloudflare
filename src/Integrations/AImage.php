<?php

namespace Elcreator\aCloudflare\Integrations;

use Illuminate\Contracts\Events\Dispatcher;

/**
 * aIMage: purge image files it overwrote in place (same URL, new bytes).
 *
 * PROPOSAL, not a confirmed hook: `EVENT` is the upstream event the roadmap proposes to aIMage,
 * with `{files: [path|url, ...]}` (paths relative to the site URL). Polling aIMage's step table
 * for overwritten files is not done (see tmp/NOTES.md).
 */
final class AImage extends Integration
{
    public const CLASS_NAME = 'Elcreator\aIMage\aIMageServiceProvider';

    public const EVENT = 'aIMage.FilesWritten';

    protected function detectClass(): string
    {
        return self::CLASS_NAME;
    }

    public function register(Dispatcher $events): void
    {
        $this->on($events, self::EVENT, fn ($payload = []) => $this->filesWritten($payload));
    }

    public function filesWritten(mixed $payload): void
    {
        $files = self::strings(self::field($payload, 'files') ?? self::field($payload, 'urls'));

        if ($files !== []) {
            $this->collector()->add($files, 'aimage');
        }
    }
}
