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

namespace BroCode\MagentoPatches\Runtime;

use BroCode\MagentoPatches\Magento\MagentoInfo;
use BroCode\MagentoPatches\Patch\PackageLocator;
use BroCode\MagentoPatches\Patch\Pristine;
use BroCode\MagentoPatches\Patch\Validator;
use BroCode\MagentoPatches\Plan\Planner;
use BroCode\MagentoPatches\Store\Downloads;
use BroCode\MagentoPatches\Store\PatchesFile;
use Composer\Composer;
use Composer\Factory;
use Composer\IO\IOInterface;
use Composer\Util\Filesystem;
use Composer\Util\ProcessExecutor;

/** Wires the services for one command run against the current Composer state. */
final class Context
{
    public readonly MagentoInfo $info;
    public readonly PackageLocator $locator;
    public readonly PatchesFile $store;
    public readonly ProcessExecutor $process;
    public readonly ComposerRunner $runner;
    public readonly Applier $applier;
    public readonly Planner $planner;
    public readonly string $root;
    public readonly string $lockFile;
    public readonly Downloads $downloads;
    public readonly string $bulletinsFile;

    public function __construct(
        public readonly Composer $composer,
        public readonly IOInterface $io,
        public readonly string $workDir,
        bool $strict = false,
        bool $skipUnsupported = false,
    ) {
        $this->info = new MagentoInfo($composer);
        $this->root = $this->info->root();
        $this->locator = new PackageLocator($this->info);
        $patchesConfig = (array) ($composer->getPackage()->getExtra()['composer-patches'] ?? []);
        $this->store = new PatchesFile(
            $this->root . '/' . self::patchesFileName($composer),
            array_map('intval', (array) ($patchesConfig['package-depths'] ?? [])),
            (int) ($patchesConfig['default-patch-depth'] ?? 1),
        );
        $this->lockFile = self::patchesLockFile();
        $settings = (array) ($composer->getPackage()->getExtra()['brocode-magento-patches'] ?? []);
        $this->downloads = new Downloads($this->root . '/' . trim((string) ($settings['downloads-dir'] ?? 'patches/downloads'), '/'));
        $this->bulletinsFile = self::bulletinsFile($composer, $this->root);
        $this->process = new ProcessExecutor($io);
        $this->runner = new ComposerRunner($io, $this->root);
        $this->applier = new Applier($io, $this->runner, $this->store, $this->locator, $this->root, $this->lockFile);
        (new Filesystem())->ensureDirectoryExists($workDir);
        $this->planner = new Planner(
            $this->locator,
            new Validator($this->process, $workDir . '/validate', $strict),
            $this->store,
            $this->process,
            $workDir . '/stage',
            $this->root,
            'patches',
            $skipUnsupported,
            new Pristine($composer, $this->info, $this->process, $workDir . '/pristine'),
        );
    }

    /** Same setting composer-patches 2.x reads: extra.composer-patches.patches-file, default patches.json. */
    public static function patchesFileName(Composer $composer): string
    {
        $extra = $composer->getPackage()->getExtra();

        return (string) ($extra['composer-patches']['patches-file'] ?? 'patches.json');
    }

    /** extra.brocode-magento-patches.bulletins-file, default patches/security-bulletins.json — needs no Magento. */
    public static function bulletinsFile(Composer $composer, string $root): string
    {
        $settings = (array) ($composer->getPackage()->getExtra()['brocode-magento-patches'] ?? []);

        return $root . '/' . trim((string) ($settings['bulletins-file'] ?? 'patches/security-bulletins.json'), '/');
    }

    /** Same rule as composer-patches: composer.json → patches.lock.json, foo.json → foo-patches.lock.json. */
    public static function patchesLockFile(): string
    {
        $composerFile = Factory::getComposerFile();
        $dir = dirname((string) realpath($composerFile));
        $base = pathinfo($composerFile, PATHINFO_FILENAME);

        return $base === 'composer' ? "$dir/patches.lock.json" : "$dir/$base-patches.lock.json";
    }

    public function composerFiles(): array
    {
        $composerFile = (string) realpath(Factory::getComposerFile());

        return [$composerFile, Factory::getLockFile($composerFile)];
    }
}
