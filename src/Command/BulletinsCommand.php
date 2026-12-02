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

namespace BroCode\MagentoPatches\Command;

use BroCode\MagentoPatches\Magento\DeclaredMagento;
use BroCode\MagentoPatches\Magento\MagentoVersion;
use BroCode\MagentoPatches\Runtime\Context;
use BroCode\MagentoPatches\Source\Bulletin;
use BroCode\MagentoPatches\Source\BulletinStore;
use BroCode\MagentoPatches\Source\SecurityAdvisor;
use Composer\IO\ConsoleIO;
use Composer\IO\IOInterface;
use DateTimeImmutable;
use DateTimeInterface;
use RuntimeException;
use Symfony\Component\Console\Helper\HelperSet;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Which bulletins affect a given edition + version — for a version that is not installed here
 * (a monitoring project without Magento). Reads and refreshes only the bulletin data.
 */
final class BulletinsCommand extends AbstractPatchCommand
{
    /** Writes no patches.json and nothing in vendor/ — only the bulletin data file. */
    protected bool $mutates = false;

    protected function configure(): void
    {
        $this->setName('patches:bulletins')
            ->setDescription('List the Adobe security bulletins that affect a given edition and version — no Magento installation needed')
            ->addArgument('version', InputArgument::REQUIRED, 'Magento version to check, e.g. 2.4.4-p18')
            ->addOption('edition', null, InputOption::VALUE_REQUIRED, 'commerce or open-source')
            ->addOption('release-date', null, InputOption::VALUE_REQUIRED, 'Release date of that version (YYYY-MM-DD); decides bounds like "2.4.7-2026-sep and earlier" — without it they count as affecting')
            ->addOption('b2b', null, InputOption::VALUE_REQUIRED, 'Adobe Commerce B2B version, e.g. 1.3.3-p18')
            ->addOption('b2b-release-date', null, InputOption::VALUE_REQUIRED, 'Release date of the B2B version (YYYY-MM-DD)')
            ->addOption('since', null, InputOption::VALUE_REQUIRED, 'Check bulletins from this year on (default: year of --release-date, else two years back)')
            ->addOption('refresh', null, InputOption::VALUE_NONE, 'Re-read the index and all bulletins in range (Adobe sometimes revises bulletins)')
            ->addOption('offline', null, InputOption::VALUE_NONE, 'Fetch nothing; use the stored bulletin data only')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'text or json (json: only the result on stdout, progress on stderr)', 'text')
            ->setHelp(<<<'HELP'
<info>composer patches:bulletins 2.4.4-p18 --edition=commerce</info>
  Lists the bulletins whose affected versions cover Adobe Commerce 2.4.4-p18, without that Magento
  being installed. Uses the same bulletin data file as patches:security
  (extra.brocode-magento-patches.bulletins-file, default patches/security-bulletins.json):
  bulletins not stored yet are fetched, --refresh re-reads all of them, --offline fetches nothing.
  Writes nothing else. Exit code 0 when the check ran (also when bulletins were found), 1 on error.

<info>composer patches:bulletins 2.4.7-p6 --edition=open-source --release-date=2025-06-10 --format=json --refresh</info>
HELP);
    }

    protected function handle(InputInterface $input, OutputInterface $output): int
    {
        $format = (string) $input->getOption('format');
        if (!in_array($format, ['text', 'json'], true)) {
            throw new RuntimeException(sprintf('--format: "%s" is not one of text, json.', $format));
        }
        $edition = strtolower((string) $input->getOption('edition'));
        if (!isset(DeclaredMagento::EDITIONS[$edition])) {
            throw new RuntimeException(sprintf('--edition is required: one of %s.', implode(', ', array_keys(DeclaredMagento::EDITIONS))));
        }
        $b2b = $this->version($input->getOption('b2b'), '--b2b');
        $b2bDate = $this->date($input, 'b2b-release-date');
        if ($b2bDate !== null && $b2b === null) {
            throw new RuntimeException('--b2b-release-date needs --b2b.');
        }
        $magento = new DeclaredMagento(
            DeclaredMagento::EDITIONS[$edition],
            $this->version($input->getArgument('version'), 'version') ?? throw new RuntimeException('A version is required, e.g. 2.4.4-p18.'),
            $this->date($input, 'release-date'),
            $b2b,
            $b2bDate,
        );

        // JSON: stdout carries the result only, progress goes to stderr.
        $io = $format === 'json'
            ? new ConsoleIO($input, $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output, $this->getHelperSet() ?? new HelperSet())
            : $this->getIO();
        $composer = $this->composer();
        $file = Context::bulletinsFile($composer, rtrim(str_replace('\\', '/', (string) getcwd()), '/'));
        $offline = (bool) $input->getOption('offline');
        $since = (int) ($input->getOption('since') ?: ($magento->releaseDate()?->format('Y') ?? ((int) date('Y') - 2)));
        $catalog = $this->bulletinCatalog($composer, $file, $offline, $io);
        $bulletins = $catalog->bulletins([], $since, (bool) $input->getOption('refresh'));
        $checkedAt = (new BulletinStore($file))->indexCheckedAt();
        if ($checkedAt === null) {
            // No index: an empty list would be a false all-clear.
            throw new RuntimeException(sprintf('No bulletin index in %s — run once without --offline.', $file));
        }

        $advisor = new SecurityAdvisor($magento);
        $affecting = [];
        foreach ($bulletins as $bulletin) {
            $advice = $advisor->evaluate($bulletin);
            if ($advice !== null) {
                $affecting[] = [$bulletin, $advice];
            }
        }
        $naming = $advisor->newestNaming($bulletins);

        if ($format === 'json') {
            $output->writeln((string) json_encode([
                'edition' => $edition,
                'product' => $magento->editionLabel(),
                'version' => (string) $magento->version(),
                'checked_at' => $checkedAt->format(DateTimeInterface::ATOM),
                'bulletins' => array_map(fn (array $row): array => [
                    'id' => $row[0]->id,
                    'date' => $this->isoDate($row[0]->date),
                    'priority' => $row[0]->priority,
                    'cves' => $row[0]->cves,
                    'exploited' => $row[0]->exploited,
                    'action' => $row[1]['action'],
                    'solution' => $row[1]['solution'] !== null ? (string) $row[1]['solution'] : null,
                    'components' => $row[1]['components'],
                    'url' => $row[0]->url,
                ], $affecting),
                'newest_naming_line' => $naming !== null ? ['id' => $naming->id, 'date' => $this->isoDate($naming->date)] : null,
                'unknown' => $catalog->unknown,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);

            return 0;
        }

        $this->text($io, $magento, $since, $affecting, $naming, $catalog->unknown);

        return 0;
    }

    /**
     * @param list<array{0: Bulletin, 1: array<string, mixed>}> $affecting
     * @param string[] $unknown
     */
    private function text(IOInterface $io, DeclaredMagento $magento, int $since, array $affecting, ?Bulletin $naming, array $unknown): void
    {
        $line = $magento->editionLabel() . ' ' . $magento->version()->line;
        foreach ($affecting as [$bulletin, $advice]) {
            $io->write(sprintf(
                "\n<error> %s </error> %s, priority %s%s — affects %s (\"%s and earlier\")",
                $bulletin->id,
                $bulletin->date ?? 'date unknown',
                $bulletin->priority ?? '?',
                $bulletin->exploited ? ', <error>EXPLOITED IN THE WILD</error>' : '',
                $advice['product'] . ' ' . implode('+', $advice['components']),
                $advice['bound']
            ));
            $io->write('    bulletin: ' . $bulletin->url);
            $io->write('    fix:      ' . match ($advice['action']) {
                'upgrade' => 'upgrade to ' . $advice['solution'],
                'isolated' => 'isolated patch' . ($advice['solution'] !== null ? ' ' . $advice['solution'] : ''),
                default => 'hotfix: ' . $bulletin->solutionText($advice['product']),
            });
        }
        $io->write(sprintf(
            "\n%s",
            $affecting === []
                ? sprintf('<info>No bulletin since %d affects %s %s.</info>', $since, $magento->editionLabel(), $magento->version())
                : sprintf('<comment>%d bulletin(s) since %d affect %s %s.</comment>', count($affecting), $since, $magento->editionLabel(), $magento->version())
        ));
        $io->write($naming !== null
            ? sprintf('Newest bulletin naming %s: %s (%s)', $line, $naming->id, $naming->date ?? 'date unknown')
            : sprintf('<warning>No bulletin since %d names %s — Adobe no longer lists this line.</warning>', $since, $line));
        if ($unknown !== []) {
            $io->writeError(sprintf('<error>Could not check %s</error> — not stored and not fetchable, status unknown.', implode(', ', $unknown)));
        }
    }

    private function version(mixed $raw, string $name): ?MagentoVersion
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        $version = MagentoVersion::parse((string) $raw);
        if ($version === null) {
            throw new RuntimeException(sprintf('%s: "%s" is not a Magento version like 2.4.4-p18.', $name, $raw));
        }

        return $version;
    }

    private function date(InputInterface $input, string $option): ?DateTimeImmutable
    {
        $raw = (string) $input->getOption($option);
        if ($raw === '') {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $raw);
        if ($date === false || $date->format('Y-m-d') !== $raw) {
            throw new RuntimeException(sprintf('--%s: "%s" is not a date like 2026-09-08.', $option, $raw));
        }

        return $date;
    }

    /** Adobe writes "September 7, 2026"; the JSON gives 2026-09-07 (or Adobe's text when it does not parse). */
    private function isoDate(?string $date): ?string
    {
        if ($date === null) {
            return null;
        }
        $parsed = DateTimeImmutable::createFromFormat('!F j, Y', $date);

        return $parsed !== false ? $parsed->format('Y-m-d') : $date;
    }
}
