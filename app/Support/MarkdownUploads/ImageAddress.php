<?php

namespace App\Support\MarkdownUploads;

use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Node\Inline\Newline;
use League\CommonMark\Node\NodeIterator;
use League\CommonMark\Node\StringContainerInterface;
use League\CommonMark\Util\Xml;

/**
 * An image in a text is an uploaded image or an image of an http(s) address (ADR 0013): the two image renderers
 * (`InlineImageRenderer`, `ImageGalleryRenderer`) show an image only when its address is http, https or a path. Any other
 * address (`data:`, `blob:`, `javascript:`, ...) shows the alternative text of the image. The uploads of the instance
 * are paths or http(s) addresses, and the Content Security Policy names the hosts of the images.
 */
final class ImageAddress
{
    /**
     * Whether the image of this address is shown: an http or an https address, or an address without a scheme (a path)
     */
    public static function isShown(string $address): bool
    {
        // The scheme of an address (RFC 3986): a letter, then letters, digits, "+", "-" or ".", then ":", before any "/",
        // "?" or "#". Without one, the address is a path of the instance
        if (preg_match('/^([a-z][a-z0-9+.\-]*):/i', $address, $matches) !== 1) {
            return true;
        }

        return in_array(strtolower($matches[1]), ['http', 'https'], true);
    }

    /**
     * The alternative text of an image, without formatting, as the image renderer of CommonMark writes it
     */
    public static function altText(Image $image): string
    {
        $text = '';
        foreach (new NodeIterator($image) as $node) {
            if ($node instanceof StringContainerInterface) {
                $text .= $node->getLiteral();
            } elseif ($node instanceof Newline) {
                $text .= "\n";
            }
        }

        return $text;
    }

    /**
     * The alternative text of an image that is not shown, escaped for the HTML of the text
     */
    public static function asText(Image $image): string
    {
        return Xml::escape(self::altText($image));
    }
}
