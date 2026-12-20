<?php

/**
 *     This file is part of the php-svg-optimizer package.
 *     (c) Mathias Reker <github@reker.dk>
 *     For the full copyright and license information, please view the LICENSE
 *     file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MathiasReker\PhpSvgOptimizer\Pass;

use MathiasReker\PhpSvgOptimizer\Pass\Trait\Dom\ElementTrait;
use MathiasReker\PhpSvgOptimizer\Pass\Trait\Dom\ScriptingTrait;
use MathiasReker\PhpSvgOptimizer\Pass\Trait\Security\DangerousAnimationTrait;
use MathiasReker\PhpSvgOptimizer\Pass\Trait\Security\DangerousStyleTrait;
use MathiasReker\PhpSvgOptimizer\Svg\Attribute;
use MathiasReker\PhpSvgOptimizer\Svg\ElementAttributeMap;
use MathiasReker\PhpSvgOptimizer\Svg\NamespaceUri;

/**
 * @internal
 *
 * @no-named-arguments
 */
final readonly class FixAttributeNames implements PassInterface
{
    use DangerousAnimationTrait;
    use DangerousStyleTrait;
    use ElementTrait;
    use ScriptingTrait;

    /**
     * @param \DOMDocument $domDocument the DOM document to optimize
     */
    #[\Override]
    public function apply(\DOMDocument $domDocument): void
    {
        $domNodeList = $domDocument->getElementsByTagName('*');

        $lookup = $this->canonicalNamesByLowercase();

        foreach ($domNodeList as $domElement) {
            if (!$this->isForeignContent($domElement)) {
                $this->normalizeAttributes($domElement, $lookup);
            }
        }
    }

    /**
     * @return array<string, string> a map of normalized names to canonical names
     */
    private function canonicalNamesByLowercase(): array
    {
        $names = Attribute::values();

        return array_combine(array_map($this->normalizeName(...), $names), $names);
    }

    /**
     * @param string $name the attribute name to normalize
     *
     * @return string the normalized name
     */
    private function normalizeName(string $name): string
    {
        return mb_strtolower(str_replace('-', '', $name));
    }

    /**
     * @param \DOMElement $domElement the element of the attribute
     * @param \DOMAttr    $domAttr    the attribute to check
     *
     * @return bool true if the attribute is in no namespace or the XLink namespace, and is not already a name that the
     *              element defines, such as `playbackorder` beside the SVG Tiny `playbackOrder`
     */
    private function mayRename(\DOMElement $domElement, \DOMAttr $domAttr): bool
    {
        return \in_array($domAttr->namespaceURI, [null, NamespaceUri::Xlink->value], true)
            && !\array_key_exists($domAttr->name, ElementAttributeMap::allowedAttributes((string) $domElement->localName));
    }

    /**
     * @param \DOMElement           $domElement the element of the attribute
     * @param \DOMAttr              $domAttr    the attribute to rename
     * @param array<string, string> $lookup     the normalization lookup table
     *
     * @return string the canonical name to rename the attribute to, or an empty string to keep it
     */
    private function canonicalName(\DOMElement $domElement, \DOMAttr $domAttr, array $lookup): string
    {
        $canonicalName = $lookup[$this->normalizeName($domAttr->name)] ?? $domAttr->name;

        if ($canonicalName === $domAttr->name
            || $this->isDangerousAttributeName($canonicalName)
            || $this->resurrectsDangerousValue($domAttr->name, $canonicalName, $domAttr->value)
            || !$this->mayRename($domElement, $domAttr)
        ) {
            return '';
        }

        $exists = null === $domAttr->namespaceURI
            ? $domElement->hasAttribute($canonicalName)
            : $domElement->hasAttributeNS($domAttr->namespaceURI, $canonicalName);

        return $exists ? '' : $canonicalName;
    }

    /**
     * @param string $name          the attribute name before canonicalization
     * @param string $canonicalName the canonical name the attribute would be renamed to
     * @param string $value         the value the attribute carries
     *
     * @return bool true if renaming the attribute would move a dangerous value onto a canonical name the sanitizers
     *              match by its literal name, which a name differing only in case would already have matched
     */
    private function resurrectsDangerousValue(string $name, string $canonicalName, string $value): bool
    {
        if (mb_strtolower($name) === $canonicalName) {
            return false;
        }

        if ($this->isDangerousUrl($value) || $this->containsDangerousUrlFunction($value)) {
            return true;
        }

        if (Attribute::AttributeName->value === $canonicalName) {
            return $this->isDangerousAnimatedName($value);
        }

        if (Attribute::Values->value === $canonicalName) {
            return $this->isSmilValuesDangerous($value);
        }

        return Attribute::Style->value === $canonicalName && $this->isStyleAttributeDangerous($this->decodeUrlForCheck($value));
    }

    /**
     * @param \DOMElement           $domElement the element to process
     * @param array<string, string> $lookup     the normalization lookup table
     */
    private function normalizeAttributes(\DOMElement $domElement, array $lookup): void
    {
        $attributes = iterator_to_array($domElement->attributes, false);

        foreach ($attributes as $attribute) {
            $canonicalName = $this->canonicalName($domElement, $attribute, $lookup);

            if ('' === $canonicalName) {
                continue;
            }

            $value = $attribute->value;
            $namespaceURI = $attribute->namespaceURI;
            $localName = $attribute->localName;

            if (null !== $namespaceURI && null !== $localName) {
                $domElement->removeAttributeNS($namespaceURI, $localName);
                $domElement->setAttributeNS($namespaceURI, $canonicalName, $value);
            } else {
                $domElement->removeAttribute($attribute->name);
                $domElement->setAttribute($canonicalName, $value);
            }
        }
    }
}
