<?php

namespace Elcreator\aCloudflare\Images;

// File-guarded: Latte is aLatteX's dependency, never ours. Without it this class does not exist.
if (!class_exists('Latte\Extension')) {
    return;
}

/**
 * aLatteX templates: `{cfImage 'assets/images/a.jpg', w: 600, alt: 'x'}` prints the `<img>`
 * (a tag, because a function's markup would be escaped), `{cfImageUrl('a.jpg', [w: 600])}` the URL.
 * Built against the Latte 3 compiler API as remembered (Tag::parser->parseArguments, AuxiliaryNode
 * with child nodes): UNVERIFIED without aLatteX installed.
 */
final class LatteExtension extends \Latte\Extension
{
    public function getTags(): array
    {
        return ['cfImage' => [self::class, 'parseTag']];
    }

    public function getFunctions(): array
    {
        return ['cfImageUrl' => static fn ($src, array $options = []): string => CfImage::render($src, ['tag' => false] + $options)];
    }

    public static function parseTag(\Latte\Compiler\Tag $tag): \Latte\Compiler\Nodes\AuxiliaryNode
    {
        $tag->expectArguments();
        $args = $tag->parser->parseArguments();

        return new \Latte\Compiler\Nodes\AuxiliaryNode(
            static fn (\Latte\Compiler\PrintContext $context, $args) => $context->format('echo \\' . CfImage::class . '::latte(%node);', $args),
            [$args],
        );
    }
}
