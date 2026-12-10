<?php

namespace Elcreator\aCloudflare\Security;

// File-guarded: Latte is aLatteX's dependency, never ours. Without it this class does not exist.
if (!class_exists('Latte\Extension')) {
    return;
}

/**
 * `{turnstile}` for aLatteX templates: prints the widget (empty while Turnstile is off).
 * Added to `Elcreator\aLatteX\LattexEngine` through the container's afterResolving.
 */
final class LatteExtension extends \Latte\Extension
{
    public function getTags(): array
    {
        return ['turnstile' => [self::class, 'parseTag']];
    }

    public static function parseTag(\Latte\Compiler\Tag $tag): \Latte\Compiler\Nodes\AuxiliaryNode
    {
        return new \Latte\Compiler\Nodes\AuxiliaryNode(
            static fn () => 'echo \\' . Turnstile::class . '::render();'
        );
    }
}
