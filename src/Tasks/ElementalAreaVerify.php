<?php

namespace Sunnysideup\ElementalareaCheck\Tasks;

use ReflectionClass;
use DNADesign\Elemental\Extensions\ElementalAreasExtension;
use DNADesign\Elemental\Models\ElementalArea;
use SilverStripe\Core\ClassInfo;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\BuildTask;
use SilverStripe\ORM\DataObject;
use SilverStripe\PolyExecution\PolyOutput;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;

/**
 * READ-ONLY verification task. Makes NO changes to the database.
 *
 * Reports two kinds of inconsistency:
 *
 *   1. Owners without a (valid) elemental area:
 *        a. owner has ElementalAreaID = 0  (no area assigned at all)
 *        b. owner points to an ElementalArea ID that does not exist (dangling)
 *
 *   2. Elemental areas without an owner (orphans):
 *        an ElementalArea row that no owner record references.
 *
 * "Owner" = any DataObject with ElementalAreasExtension, which correctly
 * includes non-page owners (the original task only looked at pages via
 * ElementalPageExtension, so it treated non-page-owned areas as orphans).
 *
 * Run:
 *   vendor/bin/sake dev/tasks/elemental-area-verify
 *   or visit /dev/tasks/elemental-area-verify?flush=1 in the browser.
 */
class ElementalAreaVerify extends BuildTask
{
    protected static string $commandName = 'elemental-area-verify';

    protected string $title = 'Elemental Area Verify (read-only)';

    protected static string $description = 'Reports pages/owners without an elemental area, and elemental areas without an owner. Makes no changes.';

    protected function execute(InputInterface $input, PolyOutput $output): int
    {
        // 1. Discover every (ownerClass, relationField) that points to an ElementalArea.
        $relations = $this->findOwnerRelations();
        if ($relations === []) {
            $output->writeln('No classes with ElementalAreasExtension were found. Nothing to check.');
            return Command::SUCCESS;
        }

        $output->writeln('Owner relations being checked (stage: current reading stage):');
        foreach ($relations as [$class, $field]) {
            $output->writeln("  - {$class}.{$field}");
        }
        $output->writeln('');

        // 2. Build the set of ElementalArea IDs that actually exist.
        $existingAreaIDs = [];
        foreach (ElementalArea::get()->column('ID') as $id) {
            $existingAreaIDs[(int) $id] = true;
        }
        $output->writeln('Total ElementalArea records: ' . count($existingAreaIDs));
        $output->writeln('');

        // 3. Walk every owner. Collect problems and the set of referenced area IDs.
        $referencedAreaIDs = [];
        $missingArea = [];   // owner has ElementalAreaID = 0
        $danglingArea = [];  // owner points to a non-existent area

        foreach ($relations as [$class, $field]) {
            // map('ID', $field) => [ownerID => areaID], parameterised and memory-friendly.
            $map = $class::get()->map('ID', $field)->toArray();
            foreach ($map as $ownerID => $areaID) {
                $areaID = (int) $areaID;
                if ($areaID === 0) {
                    $missingArea[] = "{$class} #{$ownerID} ({$field} = 0)";
                    continue;
                }
                $referencedAreaIDs[$areaID] = true;
                if (! isset($existingAreaIDs[$areaID])) {
                    $danglingArea[] = "{$class} #{$ownerID} ({$field} = {$areaID}) -> area does not exist";
                }
            }
        }

        // 4. Orphans: areas that exist but that no owner references.
        $orphanAreaIDs = array_diff(array_keys($existingAreaIDs), array_keys($referencedAreaIDs));

        // ---- Report --------------------------------------------------------
        $output->writeln('=== Owners with NO elemental area (ID = 0) ===');
        $this->report($missingArea, $output);

        $output->writeln('');
        $output->writeln('=== Owners pointing to a MISSING elemental area (dangling reference) ===');
        $this->report($danglingArea, $output);

        $output->writeln('');
        $output->writeln('=== Elemental areas with NO owner (orphans) ===');
        if ($orphanAreaIDs === []) {
            $output->writeln('  None. Every elemental area is referenced by an owner.');
        } else {
            foreach ($orphanAreaIDs as $areaID) {
                $area = ElementalArea::get()->byID($areaID);
                $owner = $area ? ($area->OwnerClassName ?: '(blank)') : '?';
                $top = $area ? ($area->TopPageID ?: '(blank)') : '?';
                $elementCount = $area ? $area->Elements()->count() : 0;
                $output->writeln("  - ElementalArea #{$areaID} (OwnerClassName: {$owner}, TopPageID: {$top}, elements: {$elementCount})");
            }
        }

        // ---- Summary -------------------------------------------------------
        $output->writeln('');
        $output->writeln('=== Summary ===');
        $output->writeln('Owners with no area:       ' . count($missingArea));
        $output->writeln('Owners with dangling area: ' . count($danglingArea));
        $output->writeln('Orphan areas:              ' . count($orphanAreaIDs));

        $clean = $missingArea === [] && $danglingArea === [] && $orphanAreaIDs === [];
        $output->writeln('');
        $output->writeln($clean
            ? 'RESULT: All consistent. The previous task appears to have done its job.'
            : 'RESULT: Inconsistencies found (see above).');

        return Command::SUCCESS;
    }

    /**
     * Find every relation that points from an owner to an ElementalArea.
     *
     * @return array<int, array{0:string,1:string}> list of [ownerClass, relationField]
     */
    protected function findOwnerRelations(): array
    {
        $ownerFields = [];   // class => [field, ...]

        foreach (ClassInfo::subclassesFor(DataObject::class, false) as $class) {
            if (! class_exists($class)) {
                continue;
            }
            if ((new ReflectionClass($class))->isAbstract()) {
                continue;
            }
            $obj = Injector::inst()->get($class);
            if (! $obj->hasExtension(ElementalAreasExtension::class)) {
                continue;
            }
            $hasOne = Config::inst()->get($class, 'has_one') ?: [];
            foreach ($hasOne as $relName => $relSpec) {
                // Skip BaseElement's "Parent" relation: it points UP to the area that
                // contains the element, i.e. the element does not *own* that area.
                if ($relName === 'Parent') {
                    continue;
                }
                $target = is_array($relSpec) ? ($relSpec['class'] ?? null) : $relSpec;
                if (! $target) {
                    continue;
                }
                if ($target === ElementalArea::class || is_subclass_of($target, ElementalArea::class)) {
                    $ownerFields[$class][] = $relName . 'ID';
                }
            }
        }

        // Keep only the top-most class in each hierarchy. Querying it with ::get()
        // already returns all subclasses, so this avoids double-counting records.
        $relations = [];
        foreach ($ownerFields as $class => $fields) {
            foreach (array_unique($fields) as $field) {
                if (! $this->hasAncestorWithField($class, $field, $ownerFields)) {
                    $relations[] = [$class, $field];
                }
            }
        }
        return $relations;
    }

    protected function hasAncestorWithField(string $class, string $field, array $ownerFields): bool
    {
        $parent = get_parent_class($class);
        while ($parent) {
            if (isset($ownerFields[$parent]) && in_array($field, $ownerFields[$parent], true)) {
                return true;
            }
            $parent = get_parent_class($parent);
        }
        return false;
    }

    protected function report(array $items, PolyOutput $output): void
    {
        if ($items === []) {
            $output->writeln('  None.');
            return;
        }
        foreach ($items as $line) {
            $output->writeln("  - {$line}");
        }
    }
}
