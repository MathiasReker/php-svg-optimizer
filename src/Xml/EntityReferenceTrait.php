<?php

/**
 *     This file is part of the php-svg-optimizer package.
 *     (c) Mathias Reker <github@reker.dk>
 *     For the full copyright and license information, please view the LICENSE
 *     file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MathiasReker\PhpSvgOptimizer\Xml;

/**
 * @internal
 *
 * @no-named-arguments
 */
trait EntityReferenceTrait
{
    private const string XML_ENCODING = 'UTF-8';

    private const string INTERNAL_ENTITY_REGEX = '/<!--.*?-->(*SKIP)(*FAIL)|<\?.*?\?>(*SKIP)(*FAIL)|<!ENTITY\s+([^\s%"\'>]+)\s+(["\'])(.*?)\2\s*>/s';

    private const string ENTITY_REFERENCE_REGEX = '/&([^\s&;#]+);/';

    private const string CHARACTER_REFERENCE_REGEX = '/&#(?:x([0-9a-f]+)|(\d+));/i';

    private const string NAMESPACE_DECLARATION_REGEX = '/(\sxmlns(?::[^\s=]+)?=")([^"]*)(")/';

    private const int MAX_ENTITY_DEPTH = 8;

    /**
     * @param \DOMNode $domNode the node whose descendants and attributes to expand
     */
    private function expandEntityReferences(\DOMNode $domNode): void
    {
        $domDocument = $domNode instanceof \DOMDocument ? $domNode : $domNode->ownerDocument;

        if ($domDocument instanceof \DOMDocument && $domDocument->doctype instanceof \DOMDocumentType) {
            $this->expandEntityReferencesIn($domNode, $this->internalGeneralEntities($domDocument), new \ArrayObject());
        }
    }

    /**
     * @param \DOMNode                     $domNode  the node whose descendants and attributes to expand
     * @param array<string, string>        $entities the replacement text of each internal entity, by name
     * @param \ArrayObject<string, string> $resolved the resolved text of each entity resolved so far, by depth and name
     */
    private function expandEntityReferencesIn(\DOMNode $domNode, array $entities, \ArrayObject $resolved): void
    {
        $children = [...$domNode->childNodes];

        if ($domNode instanceof \DOMElement) {
            array_push($children, ...iterator_to_array($domNode->attributes, false));
        }

        foreach ($children as $child) {
            if ($child instanceof \DOMEntityReference) {
                $this->replaceEntityReference($domNode, $child, $entities, $resolved);
            } elseif (!$child instanceof \DOMDocumentType) {
                $this->expandEntityReferencesIn($child, $entities, $resolved);
            }
        }
    }

    /**
     * @param \DOMNode                     $domNode            the node containing the reference
     * @param \DOMEntityReference          $domEntityReference the reference to replace
     * @param array<string, string>        $entities           the replacement text of each internal entity, by name
     * @param \ArrayObject<string, string> $resolved           the resolved text of each entity resolved so far, by depth and name
     */
    private function replaceEntityReference(\DOMNode $domNode, \DOMEntityReference $domEntityReference, array $entities, \ArrayObject $resolved): void
    {
        $known = \array_key_exists($domEntityReference->nodeName, $entities);
        $markup = $known
            ? $this->resolveEntity($domEntityReference->nodeName, $entities, 0, $resolved)
            : '';
        $nodes = $domNode instanceof \DOMElement && $domNode->ownerDocument instanceof \DOMDocument && str_contains($markup, '<')
            ? $this->parseEntityMarkup($domNode->ownerDocument, $domNode, $markup)
            : [];

        if ([] === $nodes) {
            $decoded = html_entity_decode($markup, \ENT_QUOTES | \ENT_XML1, self::XML_ENCODING);
            $unparsed = $known && !str_contains($markup, '<') && !$this->hasParsedContent($domEntityReference);
            $text = $unparsed ? $decoded : $domEntityReference->textContent;
            $domNode->replaceChild(new \DOMText($text), $domEntityReference);

            return;
        }

        foreach ($nodes as $node) {
            $domNode->insertBefore($node, $domEntityReference);
        }

        $domNode->removeChild($domEntityReference);
    }

    /**
     * @param \DOMEntityReference $domEntityReference the reference to check
     *
     * @return bool true if libxml parsed the content of the referenced entity, which it skips when the entity is first
     *              used in a namespace declaration
     */
    private function hasParsedContent(\DOMEntityReference $domEntityReference): bool
    {
        $entity = $domEntityReference->firstChild;

        return !$entity instanceof \DOMEntity || $entity->hasChildNodes();
    }

    /**
     * @param \DOMElement $domElement the element the reference appears in
     * @param string      $markup     the replacement text of the entity
     *
     * @return list<\DOMNode> the parsed nodes, imported into the context document, or an empty list if the markup is
     *                        not well-formed
     */
    private function parseEntityMarkup(\DOMDocument $document, \DOMElement $domElement, string $markup): array
    {
        $domDocument = new \DOMDocument();
        $this->loadXmlSilently(
            $domDocument,
            '<fragment' . $this->namespaceDeclarationsInScope($document, $domElement) . '>' . $markup . '</fragment>',
            \LIBXML_NONET,
        );

        if (!$domDocument->documentElement instanceof \DOMElement) {
            return [];
        }

        $nodes = [];

        foreach ($domDocument->documentElement->childNodes as $node) {
            $nodes[] = $document->importNode($node, true);
        }

        return $nodes;
    }

    /**
     * @param \DOMDocument $domDocument the document the element belongs to
     * @param \DOMElement  $domElement  the element whose namespaces in scope to declare
     *
     * @return string the namespace declarations in scope, as attribute markup with resolved URIs
     */
    private function namespaceDeclarationsInScope(\DOMDocument $domDocument, \DOMElement $domElement): string
    {
        $namespaces = (new \DOMXPath($domDocument))->query('namespace::*', $domElement);
        $declarations = '';

        foreach (false === $namespaces ? [] : $namespaces as $namespace) {
            if ('xmlns:xml' !== $namespace->nodeName) {
                $value = htmlspecialchars((string) $namespace->nodeValue, \ENT_QUOTES | \ENT_XML1);
                $declarations .= ' ' . $namespace->nodeName . '="' . $value . '"';
            }
        }

        return $declarations;
    }

    /**
     * @param string                $xml      the serialized document element
     * @param array<string, string> $entities the replacement text of each internal entity, by name
     *
     * @return string the markup with entity references in namespace declarations resolved
     */
    private function resolveNamespaceEntities(string $xml, array $entities): string
    {
        $resolved = new \ArrayObject();

        return preg_replace_callback(
            self::NAMESPACE_DECLARATION_REGEX,
            fn (array $match): string => $match[1] . htmlspecialchars(
                html_entity_decode($this->resolveEntityText($match[2], $entities, 0, $resolved), \ENT_QUOTES | \ENT_XML1, 'UTF-8'),
                \ENT_QUOTES | \ENT_XML1,
            ) . $match[3],
            $xml,
        ) ?? $xml;
    }

    /**
     * @param \DOMDocument $domDocument the document to read
     *
     * @return array<string, string> the replacement text of each internal general entity, by name, from the
     *                               declarations outside comments and processing instructions
     */
    private function internalGeneralEntities(\DOMDocument $domDocument): array
    {
        $subset = (string) $domDocument->doctype?->internalSubset;
        preg_match_all(self::INTERNAL_ENTITY_REGEX, $subset, $matches, \PREG_SET_ORDER);

        $entities = [];

        foreach ($matches as $match) {
            $entities[$match[1]] = $match[3];
        }

        return $entities;
    }

    /**
     * @param string                       $name     the name of an internal entity
     * @param array<string, string>        $entities the replacement text of each internal entity
     * @param int                          $depth    the number of nested entities resolved so far
     * @param \ArrayObject<string, string> $resolved the resolved text of each entity resolved so far, by depth and name
     *
     * @return string the replacement text of the entity with every entity reference resolved, resolved once for each
     *                depth however often the entity is referenced
     */
    private function resolveEntity(string $name, array $entities, int $depth, \ArrayObject $resolved): string
    {
        return $resolved[implode(' ', [$depth, $name])] ??= $this->resolveEntityText($this->decodeCharacterReferences($entities[$name]), $entities, $depth, $resolved);
    }

    /**
     * @param string                       $text     text that may contain entity and character references
     * @param array<string, string>        $entities the replacement text of each internal entity
     * @param int                          $depth    the number of nested entities resolved so far
     * @param \ArrayObject<string, string> $resolved the resolved text of each entity resolved so far, by depth and name
     *
     * @return string the text with every entity reference resolved, keeping character references and predefined
     *                entities; unknown entities resolve to nothing
     */
    private function resolveEntityText(string $text, array $entities, int $depth, \ArrayObject $resolved): string
    {
        return preg_replace_callback(
            self::ENTITY_REFERENCE_REGEX,
            fn (array $match): string => $depth < self::MAX_ENTITY_DEPTH && \array_key_exists($match[1], $entities)
                ? $this->resolveEntity($match[1], $entities, $depth + 1, $resolved)
                : ($this->isPredefinedEntity($match[1]) ? $match[0] : ''),
            $text,
        ) ?? $text;
    }

    /**
     * @param string $literal the entity value as written in the declaration
     *
     * @return string the replacement text of the entity
     */
    private function decodeCharacterReferences(string $literal): string
    {
        return preg_replace_callback(
            self::CHARACTER_REFERENCE_REGEX,
            static fn (array $match): string => mb_chr(
                (int) ('' === $match[1] ? $match[2] : hexdec($match[1])),
                'UTF-8',
            ),
            $literal,
        ) ?? $literal;
    }

    /**
     * @param string $name the entity name
     */
    private function isPredefinedEntity(string $name): bool
    {
        return \in_array($name, ['amp', 'lt', 'gt', 'quot', 'apos'], true);
    }

    /**
     * @param \DOMDocument     $domDocument the document to load the XML into
     * @param non-empty-string $source      the XML to load
     * @param int              $options     the libxml options
     *
     * @return bool true if the XML was loaded
     */
    private function loadXmlSilently(\DOMDocument $domDocument, string $source, int $options = 0): bool
    {
        $previous = libxml_use_internal_errors(true);

        $loaded = $domDocument->loadXML($source, $options);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if ($loaded) {
            $domDocument->encoding ??= self::XML_ENCODING;
        }

        return $loaded;
    }
}
