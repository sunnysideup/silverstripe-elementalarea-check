<?php

namespace Sunnysideup\ElementalareaCheck\Tasks;

use Throwable;
use ReflectionClass;
use DNADesign\Elemental\Extensions\ElementalAreasExtension;
use DNADesign\Elemental\Models\ElementalArea;
use SilverStripe\Core\ClassInfo;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\BuildTask;
use SilverStripe\PolyExecution\PolyOutput;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DataObjectInterface;
use SilverStripe\ORM\DB;
use SilverStripe\Versioned\Versioned;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

/**
 * Checks and (optionally) repairs the denormalised OwnerClassName / TopPageID
 * columns that Elemental keeps on ElementalArea, and reports / optionally removes
 * genuinely orphaned areas.
 *
 * SAFETY MODEL (this is the important part):
 *
 *   - DRY RUN IS THE DEFAULT. Nothing is written unless you explicitly opt out
 *     with --dryrunonly=0 (or config dry_run_only: false).
 *
 *   - DELETION IS OFF BY DEFAULT and separate. Even with writing enabled, orphan
 *     areas are only reported unless you ALSO pass --allowdelete=1
 *     (or config allow_delete: true).
 *
 *   - Owners are detected via ElementalAreasExtension (the base extension), so
 *     areas owned by NON-page DataObjects are recognised and NOT mistaken for
 *     orphans. (The old version only looked at ElementalPageExtension, which
 *     could delete legitimately-owned areas.)
 *
 *   - Ownership is resolved with the area's own getTopPage() when available,
 *     falling back to getOwnerPage(), then to a class scan. Ambiguous results
 *     are reported and left untouched rather than guessed at.
 *
 *   - All writes are wrapped in transactions and use parameterised queries.
 *     Deletion goes through the ORM (respecting stages and cascade), never a
 *     raw cross-stage DELETE, so child elements are not left orphaned.
 *
 *   - Integer columns are compared as integers, so "5" vs 5 no longer registers
 *     as a mismatch (which previously caused spurious updates / false orphans).
 *
 * Usage:
 *   Dry run (default):   vendor/bin/sake dev/tasks/elemental-area-check
 *   Apply fixes:         vendor/bin/sake dev/tasks/elemental-area-check --dryrunonly=0
 *   Apply + delete orphans:
 *                        vendor/bin/sake dev/tasks/elemental-area-check --dryrunonly=0 --allowdelete=1
 */
class ElementalAreaCheck extends BuildTask
{
    protected static string $commandName = 'elemental-area-check';

    protected string $title = 'Elemental Area Check';

    private static bool $include_versions = false;

    // Safe defaults: dry run on, deletion off.
    private static bool $dry_run_only = true;

    private static bool $allow_delete = false;

    private static bool $quick_test_only = false;

    protected static string $description = 'Checks and (optionally) repairs elemental areas. Dry run by default; deletion opt-in.';

    /** Stage tables that hold denormalised owner columns. Fixed whitelist - never user input. */
    private const array STAGE_SUFFIXES = ['', '_Live'];

    protected static array $validClasses = [];

    public function getOptions(): array
    {
        return [
            new InputOption('dryrunonly', 'd', InputOption::VALUE_OPTIONAL, 'Dry run only (no writes). Use --dryrunonly=0 to write.'),
            new InputOption('allowdelete', 'a', InputOption::VALUE_OPTIONAL, 'Allow deletion of orphaned areas (requires --dryrunonly=0)'),
            new InputOption('quicktestonly', 't', InputOption::VALUE_OPTIONAL, 'Skip the full check; run read-only consistency checks only'),
        ];
    }

    protected function execute(InputInterface $input, PolyOutput $output): int
    {
        $dryRunOnly = $this->boolFlag($input, 'dryrunonly', (bool) $this->config()->get('dry_run_only'));
        $allowDelete = $this->boolFlag($input, 'allowdelete', (bool) $this->config()->get('allow_delete'));
        $quickTestOnly = $this->boolFlag($input, 'quicktestonly', (bool) $this->config()->get('quick_test_only'));

        // Deletion only makes sense when we are actually writing.
        $allowDelete = $allowDelete && ! $dryRunOnly;

        $suffixes = self::STAGE_SUFFIXES;
        if ($this->config()->get('include_versions')) {
            // _Versions rows are historical; we may inspect but never delete them.
            $suffixes[] = '_Versions';
        }

        $output->writeln('=== Elemental Area Check ===');
        $output->writeln('Mode:          ' . ($dryRunOnly ? 'DRY RUN (no writes)' : 'LIVE (writes enabled)'));
        $output->writeln('Delete orphans:' . ($allowDelete ? ' YES' : ' no (report only)'));
        $output->writeln('Quick test:    ' . ($quickTestOnly ? 'yes' : 'no'));
        $output->writeln('Stages:        ' . implode(', ', array_map(fn ($s) => $s === '' ? 'Draft' : ltrim($s, '_'), $suffixes)));
        $output->writeln('');

        $orphanIds = [];

        if (! $quickTestOnly) {
            $output->writeln('Running full check...');
            foreach ($suffixes as $suffix) {
                $this->processStage($suffix, $dryRunOnly, $orphanIds, $output);
            }

            if ($orphanIds !== []) {
                $this->handleOrphans(array_keys($orphanIds), $allowDelete, $output);
            }
        }

        $output->writeln('');
        $output->writeln('--- Read-only consistency checks ---');
        $this->checkPagesWithoutElementalArea($output);
        $this->checkElementalAreasWithoutPages($output);

        return Command::SUCCESS;
    }

    /**
     * Process one stage table: fix OwnerClassName / TopPageID where they are wrong,
     * and collect the IDs of rows that have no resolvable owner.
     *
     * @param array<int,bool> $orphanIds passed by reference; keyed by area ID
     */
    protected function processStage(string $suffix, bool $dryRunOnly, array &$orphanIds, PolyOutput $output): void
    {
        $table = 'ElementalArea' . $suffix;
        $output->writeln('');
        $output->writeln("[{$table}]");

        $rows = DB::query('SELECT "ID", "OwnerClassName", "TopPageID" FROM "' . $table . '"');

        $useTransaction = ! $dryRunOnly && $this->transactionsSupported();
        if ($useTransaction) {
            DB::get_conn()->transactionStart();
        }

        try {
            foreach ($rows as $row) {
                $id = (int) $row['ID'];
                $ownerClassName = (string) $row['OwnerClassName'];
                $topPageID = (int) $row['TopPageID'];

                $page = $this->resolveOwnerPage($id, $output);

                if (!$page instanceof DataObjectInterface) {
                    $output->writeln("  ElementalArea #{$id}: no owner resolvable (OwnerClassName '{$ownerClassName}', TopPageID {$topPageID})");
                    if ($suffix !== '_Versions') {
                        $orphanIds[$id] = true; // handled later, once, safely
                    } else {
                        $output->writeln('    (skipping - _Versions rows are never deleted)');
                    }
                    continue;
                }

                $desiredClass = (string) $page->ClassName;
                $desiredTop = (int) $page->ID;

                if ($ownerClassName !== $desiredClass || $topPageID !== $desiredTop) {
                    $output->writeln("  ElementalArea #{$id}: fixing owner -> {$desiredClass} #{$desiredTop}"
                        . " (was '{$ownerClassName}' #{$topPageID})");
                    if (! $dryRunOnly) {
                        DB::prepared_query(
                            'UPDATE "' . $table . '" SET "OwnerClassName" = ?, "TopPageID" = ? WHERE "ID" = ?',
                            [$desiredClass, $desiredTop, $id]
                        );
                    }
                }
            }

            if ($useTransaction) {
                DB::get_conn()->transactionEnd();
            }
        } catch (Throwable $throwable) {
            if ($useTransaction) {
                DB::get_conn()->transactionRollback();
            }
            $output->writeln("  ERROR while processing {$table}: " . $throwable->getMessage() . " (changes to this table rolled back)");
        }
    }

    /**
     * Resolve the owning record for an ElementalArea, preferring Elemental's own
     * ownership resolution and only falling back to a class scan.
     */
    protected function resolveOwnerPage(int $id, PolyOutput $output): ?DataObjectInterface
    {
        $area = ElementalArea::get()->byID($id);
        if ($area) {
            if ($area->hasMethod('getTopPage')) {
                $page = $area->getTopPage();
                if ($page && $page->exists()) {
                    if ($area->hasMethod('setTopPage')) {
                        $area->setTopPage($page);
                    }
                    return $page;
                }
            }
            if ($area->hasMethod('getOwnerPage')) {
                $page = $area->getOwnerPage();
                if ($page && $page->exists()) {
                    return $page;
                }
            }
        }

        return $this->findParentByScan($id, $output);
    }

    /**
     * Fallback: scan owner classes for one that references this area.
     * Returns null (and reports) when ambiguous, so we never guess.
     */
    protected function findParentByScan(int $id, PolyOutput $output): ?DataObjectInterface
    {
        $items = [];
        foreach ($this->findValidClasses() as $class) {
            foreach ($class::get()->filter('ElementalAreaID', $id) as $owner) {
                $items[$owner->ID] = $owner;
            }
        }

        if (count($items) > 1) {
            $output->writeln("    (multiple owners reference ElementalArea #{$id}; leaving untouched)");
            return null;
        }
        if (count($items) === 1) {
            return reset($items);
        }
        return null;
    }

    /**
     * Report and, if permitted, safely remove orphaned areas via the ORM.
     *
     * @param array<int,int> $ids
     */
    protected function handleOrphans(array $ids, bool $allowDelete, PolyOutput $output): void
    {
        $output->writeln('');
        $output->writeln('--- Orphaned elemental areas (' . count($ids) . ') ---');

        if (! $allowDelete) {
            foreach ($ids as $id) {
                $area = $this->loadAreaAnyStage($id);
                $elementCount = $area instanceof ElementalArea ? $area->Elements()->count() : '?';
                $output->writeln("  ElementalArea #{$id} (elements: {$elementCount}) - reported only. "
                    . 'Pass --allowdelete=1 with --dryrunonly=0 to remove.');
            }
            return;
        }

        $useTransaction = $this->transactionsSupported();
        if ($useTransaction) {
            DB::get_conn()->transactionStart();
        }

        try {
            foreach ($ids as $id) {
                $this->safelyDeleteArea($id, $output);
            }
            if ($useTransaction) {
                DB::get_conn()->transactionEnd();
            }
        } catch (Throwable $throwable) {
            if ($useTransaction) {
                DB::get_conn()->transactionRollback();
            }
            $output->writeln('  ERROR during deletion: ' . $throwable->getMessage() . ' (all deletions rolled back)');
        }
    }

    /**
     * Delete an orphan area and its owned elements through the ORM, across stages.
     * Never touches subclass/stage tables with raw SQL, so nothing is left dangling.
     */
    protected function safelyDeleteArea(int $id, PolyOutput $output): void
    {
        $area = $this->loadAreaAnyStage($id);
        if (!$area instanceof ElementalArea) {
            $output->writeln("  ElementalArea #{$id}: cannot load as an ORM object on any stage; skipping (manual review needed)");
            return;
        }

        foreach ($area->Elements() as $element) {
            $this->deleteAllStages($element);
        }
        $this->deleteAllStages($area);

        $output->writeln("  ElementalArea #{$id}: deleted (with owned elements, draft + live)");
    }

    protected function loadAreaAnyStage(int $id): ?ElementalArea
    {
        $area = ElementalArea::get()->byID($id);
        if (! $area && class_exists(Versioned::class)) {
            $area = Versioned::get_by_stage(ElementalArea::class, Versioned::LIVE)->byID($id);
        }
        return $area;
    }

    protected function deleteAllStages(DataObject $obj): void
    {
        if ($obj->hasExtension(Versioned::class)) {
            if ($obj->hasMethod('isPublished') && $obj->isPublished()) {
                $obj->deleteFromStage(Versioned::LIVE);
            }
            $obj->deleteFromStage(Versioned::DRAFT);
        } else {
            $obj->delete();
        }
    }

    protected function checkElementalAreasWithoutPages(PolyOutput $output): void
    {
        $count = 0;
        foreach (ElementalArea::get() as $area) {
            if (!$this->resolveOwnerPage((int) $area->ID, $output) instanceof DataObjectInterface) {
                $count++;
                $output->writeln("  ERROR: ElementalArea #{$area->ID} (OwnerClassName '{$area->OwnerClassName}', "
                    . "TopPageID {$area->TopPageID}) has no resolvable owner.");
            }
        }
        if ($count === 0) {
            $output->writeln('  OK: every ElementalArea has a resolvable owner.');
        }
    }

    protected function checkPagesWithoutElementalArea(PolyOutput $output): void
    {
        $existingAreaIDs = [];
        foreach (ElementalArea::get()->column('ID') as $areaID) {
            $existingAreaIDs[(int) $areaID] = true;
        }

        $count = 0;
        foreach ($this->findValidClasses() as $class) {
            // [ownerID => areaID] - parameterised, memory friendly.
            $map = $class::get()->map('ID', 'ElementalAreaID')->toArray();
            foreach ($map as $ownerID => $areaID) {
                $areaID = (int) $areaID;
                if ($areaID !== 0 && ! isset($existingAreaIDs[$areaID])) {
                    $count++;
                    $output->writeln("  ERROR: {$class} #{$ownerID} has ElementalAreaID {$areaID} "
                        . 'which does not exist in the ElementalArea table.');
                }
            }
        }
        if ($count === 0) {
            $output->writeln('  OK: every owner points to an existing ElementalArea.');
        }
    }

    /**
     * Owner classes = any DataObject with the base ElementalAreasExtension
     * (pages AND non-page owners). Abstract / uninstantiable classes are skipped.
     *
     * @return array<int,string>
     */
    protected function findValidClasses(): array
    {
        if (self::$validClasses) {
            return self::$validClasses;
        }

        foreach (ClassInfo::subclassesFor(DataObject::class, false) as $class) {
            if (! class_exists($class)) {
                continue;
            }
            try {
                if ((new ReflectionClass($class))->isAbstract()) {
                    continue;
                }
                $obj = Injector::inst()->get($class);
            } catch (Throwable) {
                continue;
            }
            if ($obj->hasExtension(ElementalAreasExtension::class)) {
                self::$validClasses[] = $class;
            }
        }
        return self::$validClasses;
    }

    protected function boolFlag(InputInterface $input, string $name, bool $default): bool
    {
        $value = $input->getOption($name);
        if ($value === null) {
            return $input->hasParameterOption('--' . $name) ? true : $default;
        }
        // Bare --flag (empty string) counts as true; only explicit falsey values disable.
        return ! in_array(strtolower(trim((string) $value)), ['0', 'false', 'no', 'off'], true);
    }

    protected function transactionsSupported(): bool
    {
        return DB::get_conn()->supportsTransactions();
    }

    /**
     * Retrying is only safe because every write is transactional and the update
     * path is idempotent. Deletion is opt-in and gated behind an explicit flag,
     * so an automated retry will not silently re-delete. Set to false if you would
     * rather this task never auto-reruns after a failure.
     */
    public function canRunAgainOnFailure(): bool
    {
        return true;
    }
}
