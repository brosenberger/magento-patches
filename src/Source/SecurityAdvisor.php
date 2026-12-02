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

namespace BroCode\MagentoPatches\Source;

use BroCode\MagentoPatches\Magento\InstalledMagentoInterface;
use BroCode\MagentoPatches\Magento\MagentoVersion;
use BroCode\MagentoPatches\Store\Label;
use BroCode\MagentoPatches\Store\PatchesFile;

/**
 * Decides whether a bulletin concerns the installed Magento, based on the versions Composer
 * actually installed (magento2-base / extension-b2b and their release dates) and on the
 * [SEC] entries already in patches.json. Without patches.json (a declared version) nothing
 * counts as applied.
 */
final class SecurityAdvisor
{
    public function __construct(
        private readonly InstalledMagentoInterface $info,
        private readonly ?PatchesFile $store = null,
    ) {
    }

    /** @return array{product: string, bound: MagentoVersion, solution: ?MagentoVersion, action: string, applied: bool, components: string[]}|null */
    public function evaluate(Bulletin $bulletin): ?array
    {
        $components = [];
        $core = $this->info->version();
        $product = $this->info->editionLabel();
        $bound = $bulletin->affectedBound($product, $core->line);
        if ($bound !== null && $core->isCoveredBy($bound, $this->info->releaseDate())) {
            $components[] = 'core';
        }

        $b2b = $this->info->b2bVersion();
        $b2bBound = $b2b ? $bulletin->affectedBound('Adobe Commerce B2B', $b2b->line) : null;
        if ($b2b !== null && $b2bBound !== null && $b2b->isCoveredBy($b2bBound, $this->info->b2bReleaseDate())) {
            $components[] = 'b2b';
        }
        if ($components === []) {
            return null;
        }

        if (!in_array('core', $components, true)) {
            $product = 'Adobe Commerce B2B';
            $bound = $b2bBound;
            $installed = $b2b;
        } else {
            $installed = $core;
        }
        $solution = $bulletin->solutionFor($product, $installed->line);
        $action = match (true) {
            $solution === null => 'hotfix',
            $solution->isDateBuild() => 'isolated',
            $solution->compareRank($installed) > 0 => 'upgrade',
            default => 'isolated',
        };

        return [
            'product' => $product,
            'bound' => $bound,
            'solution' => $solution,
            'action' => $action,
            'applied' => $this->store !== null
                && ($this->store->managed(Label::SECURITY, $bulletin->id) !== [] || $this->store->isCovered($bulletin->id)),
            'components' => $components,
        ];
    }

    /**
     * The newest of $bulletins whose affected list names this product and release line at all,
     * covered or not. When it is old, Adobe no longer lists the line.
     *
     * @param Bulletin[] $bulletins
     */
    public function newestNaming(array $bulletins): ?Bulletin
    {
        $newest = null;
        $line = $this->info->version()->line;
        foreach ($bulletins as $bulletin) {
            if ($bulletin->affectedBound($this->info->editionLabel(), $line) !== null
                && ($newest === null || $bulletin->number() > $newest->number())) {
                $newest = $bulletin;
            }
        }

        return $newest;
    }
}
