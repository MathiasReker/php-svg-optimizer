<?php

/**
 *     This file is part of the php-svg-optimizer package.
 *     (c) Mathias Reker <github@reker.dk>
 *     For the full copyright and license information, please view the LICENSE
 *     file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MathiasReker\PhpSvgOptimizer\Pass\Trait\Security;

/**
 * @internal
 *
 * @no-named-arguments
 */
trait DangerousStyleTrait
{
    use DangerousUrlTrait;

    private const string CSS_IMAGE_SET_REGEX = '/image-set\s*\((?:[^()]++|\([^()]*+\)?)*+/i';

    private const string CSS_QUOTED_STRING_REGEX = '/([\'"])(.*?)\1/s';

    private const string DANGEROUS_STYLE_REGEX = '/@import|expression|(?<![\w-])behavior\s*:|-o-link|-moz-binding|javascript:/i';

    /**
     * @param string $value the normalized style attribute value
     *
     * @return bool true if the value is dangerous, false otherwise
     */
    private function isStyleAttributeDangerous(string $value): bool
    {
        if (0 !== preg_match(self::DANGEROUS_STYLE_REGEX, $value)) {
            return true;
        }

        if ($this->containsDangerousUrlFunction($value)) {
            return true;
        }

        return false === preg_match_all(self::CSS_IMAGE_SET_REGEX, $value, $imageSets)
            || false === preg_match_all(self::CSS_QUOTED_STRING_REGEX, implode(' ', $imageSets[0]), $imageSetUrls)
            || $this->containsDangerousUrl($imageSetUrls[2]);
    }
}
