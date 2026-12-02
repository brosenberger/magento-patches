<?php
/**
 * Copyright (C) 2026 Benjamin Rosenberger <bensch.rosenberger@gmail.com>
 *
 * Permission is hereby granted, free of charge, to any person obtaining a copy
 * of this software and associated documentation files (the "Software"), to deal
 * in the Software without restriction, including without limitation the rights
 * to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
 * copies of the Software, and to permit persons to whom the Software is
 * furnished to do so, subject to the following conditions:
 *
 * The above copyright notice and this permission notice shall be included in all
 * copies or substantial portions of the Software.
 *
 * THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
 * IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
 * FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
 * AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
 * LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
 * OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
 * SOFTWARE.
 *
 * @copyright 2026 Benjamin Rosenberger
 * @author bensch.rosenberger@gmail.com
 * @license MIT
 * @link https://brocode.at
 */

declare(strict_types=1);

namespace BroCode\MagentoPatches\Magento;

use DateTimeInterface;
use InvalidArgumentException;

/**
 * A Magento version given by hand instead of read from vendor/ — for checking bulletins against
 * a version without having that Magento installed (patches:bulletins).
 */
final class DeclaredMagento implements InstalledMagentoInterface
{
    /** --edition value => product name in the bulletins */
    public const EDITIONS = ['commerce' => 'Adobe Commerce', 'open-source' => 'Magento Open Source'];

    public function __construct(
        private readonly string $editionLabel,
        private readonly MagentoVersion $version,
        private readonly ?DateTimeInterface $releaseDate = null,
        private readonly ?MagentoVersion $b2bVersion = null,
        private readonly ?DateTimeInterface $b2bReleaseDate = null,
    ) {
        if (!in_array($editionLabel, self::EDITIONS, true)) {
            throw new InvalidArgumentException(sprintf('Unknown edition "%s" — one of: %s.', $editionLabel, implode(', ', self::EDITIONS)));
        }
    }

    public function editionLabel(): string
    {
        return $this->editionLabel;
    }

    public function version(): MagentoVersion
    {
        return $this->version;
    }

    public function releaseDate(): ?DateTimeInterface
    {
        return $this->releaseDate;
    }

    public function b2bVersion(): ?MagentoVersion
    {
        return $this->b2bVersion;
    }

    public function b2bReleaseDate(): ?DateTimeInterface
    {
        return $this->b2bReleaseDate;
    }
}
