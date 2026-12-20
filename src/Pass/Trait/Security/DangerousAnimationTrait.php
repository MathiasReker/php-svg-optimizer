<?php

/**
 *     This file is part of the php-svg-optimizer package.
 *     (c) Mathias Reker <github@reker.dk>
 *     For the full copyright and license information, please view the LICENSE
 *     file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MathiasReker\PhpSvgOptimizer\Pass\Trait\Security;

use MathiasReker\PhpSvgOptimizer\Pass\Trait\Dom\ScriptingTrait;
use MathiasReker\PhpSvgOptimizer\Svg\Attribute;

/**
 * @internal
 *
 * @no-named-arguments
 */
trait DangerousAnimationTrait
{
    use DangerousUrlTrait;
    use ScriptingTrait;

    private const string CLOBBERING_ATTRIBUTE = 'name';

    /**
     * @param string $attributeName the value of an attributeName attribute
     *
     * @return bool true if animating the attribute could rewrite a link or an event handler
     */
    private function isDangerousAnimatedName(string $attributeName): bool
    {
        $attributeName = $this->decodeUrlForCheck($attributeName);
        $separator = mb_strrpos($attributeName, ':');
        $localName = false === $separator ? $attributeName : mb_substr($attributeName, $separator + 1);

        return str_contains($attributeName, Attribute::Href->value) || $this->isDangerousAttributeName($localName);
    }

    /**
     * @param string $name the lowercase local name of an attribute
     *
     * @return bool true if the attribute is an event handler or can clobber the DOM of the host page
     */
    private function isDangerousAttributeName(string $name): bool
    {
        return self::CLOBBERING_ATTRIBUTE === $name || $this->isEventHandlerName($name);
    }
}
