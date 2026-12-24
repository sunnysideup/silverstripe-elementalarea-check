<?php

declare(strict_types=1);

namespace Sunnysideup\ElementalareaCheck\Tasks;

use DNADesign\Elemental\Models\BaseElement;
use DNADesign\Elemental\Models\ElementalArea;
use SilverStripe\Control\Director;
use SilverStripe\Core\Validation\ValidationException;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\PolyExecution\PolyOutput;
use SilverStripe\Versioned\Versioned;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

/**
 * Finds blocks that have been detached from their pages. Read-only unless --restore is used.
 *
 * It compares each block with its version history, so it also finds blocks that were
 * changed without a normal save (direct SQL, imports).
 *
 *   vendor/bin/sake tasks:elemental-lost-blocks
 *   vendor/bin/sake tasks:elemental-lost-blocks --all
 *   vendor/bin/sake tasks:elemental-lost-blocks --restore
 */
class LostElementsTask extends ElementalAreaVerify
{
    protected static string $commandName = 'elemental-lost-blocks';

    protected string $title = 'Find blocks detached from their pages';

    protected static string $description = 'Reports blocks with no elemental area, or a missing one. --restore puts blocks with no area back.';

    public function getOptions(): array
    {
        return [
            new InputOption('restore', null, InputOption::VALUE_NONE, 'Put blocks with no area back in their last area, if it still exists (command line only)'),
            new InputOption('all', null, InputOption::VALUE_NONE, 'Also list blocks with no page that still has blocks'),
        ];
    }

    protected function execute(InputInterface $input, PolyOutput $output): int
    {
        $restore = (bool) $input->getOption('restore');
        // a link could otherwise make a logged-in administrator change data
        if ($restore && ! Director::is_cli()) {
            $output->writeln('--restore can only be used on the command line.');

            return Command::FAILURE;
        }

        Versioned::withVersionedMode(function () use ($input, $output, $restore): void {
            Versioned::set_stage(Versioned::DRAFT);
            $this->reportBlocksWithNoArea($output, $restore);
            $this->reportBlocksWithMissingArea($output, (bool) $input->getOption('all'));
        });

        return Command::SUCCESS;
    }

    protected function reportBlocksWithNoArea(PolyOutput $output, bool $restore): void
    {
        $ids = [];
        foreach ([Versioned::DRAFT, Versioned::LIVE] as $stage) {
            $ids = array_merge($ids, Versioned::get_by_stage(BaseElement::class, $stage)->filter('ParentID', 0)->column('ID'));
        }

        $detached = [];
        $neverAttached = 0;
        foreach (array_unique($ids) as $id) {
            $last = $this->lastVersionWithArea((int) $id);
            if ($last === null) {
                ++$neverAttached;
                continue;
            }

            $detached[(int) $id] = $last;
        }

        $output->writeln('=== Blocks detached from their area: ' . count($detached) . ' ===');
        $pages = $this->findPagesByArea(array_column($detached, 'ParentID'));
        foreach ($detached as $id => $last) {
            $areaID = (int) $last['ParentID'];
            $save = $this->detachingVersion($id, (int) $last['Version']);
            $output->writeln(sprintf(
                '  - block #%d, was in area #%d, page: %s',
                $id,
                $areaID,
                implode(', ', $pages[$areaID] ?? []) ?: 'none found'
            ));
            $output->writeln($save === null
                ? sprintf('    changed outside a normal save; last saved %s by member #%d', $last['LastEdited'], $last['AuthorID'])
                : sprintf('    detached by a save on %s by member #%d', $save['LastEdited'], $save['AuthorID']));
            if ($restore) {
                $output->writeln('    ' . $this->restore($id, $areaID));
            }
        }

        $output->writeln('Blocks with no area that never had one: ' . $neverAttached);
        $output->writeln('');
    }

    protected function reportBlocksWithMissingArea(PolyOutput $output, bool $all): void
    {
        $blockTable = DataObject::getSchema()->tableName(BaseElement::class);
        $areaTable = DataObject::getSchema()->tableName(ElementalArea::class);
        $blocks = DB::query(
            "SELECT \"ID\", \"ParentID\" FROM \"{$blockTable}\" WHERE \"ParentID\" > 0"
            . " AND NOT EXISTS (SELECT 1 FROM \"{$areaTable}\" WHERE \"{$areaTable}\".\"ID\" = \"{$blockTable}\".\"ParentID\")"
        )->map();

        $output->writeln('=== Blocks whose area is missing: ' . count($blocks) . ' ===');
        $pages = $this->findPagesByArea(array_values($blocks));
        $withoutPage = 0;
        foreach ($blocks as $id => $areaID) {
            $found = implode(', ', $pages[(int) $areaID] ?? []);
            if ($found === '') {
                ++$withoutPage;
                if (! $all) {
                    continue;
                }
            }

            $output->writeln(sprintf('  - block #%d, area #%d, page: %s', $id, $areaID, $found ?: 'none found'));
        }

        $output->writeln('Of these, blocks with no page that still has blocks: ' . $withoutPage . ($all ? '' : ' (--all lists them)'));
    }

    protected function lastVersionWithArea(int $id): ?array
    {
        $table = DataObject::getSchema()->tableName(BaseElement::class);

        return DB::prepared_query(
            "SELECT \"Version\", \"ParentID\", \"LastEdited\", \"AuthorID\" FROM \"{$table}_Versions\""
            . ' WHERE "RecordID" = ? AND "ParentID" > 0 ORDER BY "Version" DESC LIMIT 1',
            [$id]
        )->record() ?: null;
    }

    protected function detachingVersion(int $id, int $afterVersion): ?array
    {
        $table = DataObject::getSchema()->tableName(BaseElement::class);

        return DB::prepared_query(
            "SELECT \"LastEdited\", \"AuthorID\" FROM \"{$table}_Versions\""
            . ' WHERE "RecordID" = ? AND "Version" > ? AND "ParentID" = 0 AND "WasDeleted" = 0 ORDER BY "Version" LIMIT 1',
            [$id, $afterVersion]
        )->record() ?: null;
    }

    /**
     * Pages (or other owners) that still exist and use, or used to use, the areas
     *
     * @return array<int, array<string>> area ID => page descriptions
     */
    protected function findPagesByArea(array $areaIDs): array
    {
        $areaIDs = array_values(array_unique(array_map('intval', $areaIDs)));
        if ($areaIDs === []) {
            return [];
        }

        $pages = [];
        foreach ($this->findOwnerRelations() as [$class, $field]) {
            $table = DataObject::getSchema()->tableForField($class, $field);
            $versioned = DataObject::singleton($class)->hasExtension(Versioned::class);
            $rows = DB::prepared_query(
                sprintf(
                    'SELECT DISTINCT "%s" AS "OwnerID", "%s" AS "AreaID" FROM "%s" WHERE "%s" IN (%s)',
                    $versioned ? 'RecordID' : 'ID',
                    $field,
                    $versioned ? $table . '_Versions' : $table,
                    $field,
                    DB::placeholders($areaIDs)
                ),
                $areaIDs
            );
            $areasByOwner = [];
            foreach ($rows as $row) {
                $areasByOwner[(int) $row['OwnerID']][] = (int) $row['AreaID'];
            }

            if ($areasByOwner === []) {
                continue;
            }

            foreach ($this->findOwners($class, array_keys($areasByOwner), $versioned) as $owner) {
                foreach ($areasByOwner[$owner->ID] as $areaID) {
                    $pages[$areaID][$owner->ID] = sprintf('#%d %s', $owner->ID, $owner->getTitle());
                }
            }
        }

        return $pages;
    }

    protected function findOwners(string $class, array $ids, bool $versioned): array
    {
        $lists = $versioned
            ? [Versioned::get_by_stage($class, Versioned::LIVE), Versioned::get_by_stage($class, Versioned::DRAFT)]
            : [DataObject::get($class)];
        $owners = [];
        foreach ($lists as $list) {
            // include pages from all subsites
            foreach ($list->setDataQueryParam('Subsite.filter', false)->filter('ID', $ids) as $owner) {
                $owners[$owner->ID] = $owner;
            }
        }

        return $owners;
    }

    protected function restore(int $id, int $areaID): string
    {
        $block = Versioned::get_by_stage(BaseElement::class, Versioned::DRAFT)->byID($id);
        if (! $block) {
            return 'NOT restored: it is only on the published site';
        }

        if ((int) $block->ParentID > 0) {
            return 'NOT restored: the draft has an area, so publish the block or its page';
        }

        if (! ElementalArea::get()->filter('ID', $areaID)->exists()) {
            return 'NOT restored: its old area no longer exists';
        }

        // only publish when that does not publish other draft changes
        $publish = $block->isPublished() && ! $block->stagesDiffer();
        try {
            $block->ParentID = $areaID;
            $block->write();
            if ($publish) {
                $block->publishSingle();
            }
        } catch (ValidationException $e) {
            return 'NOT restored: ' . $e->getMessage();
        }

        return $publish ? 'restored and published' : 'restored as a draft: publish it to show it';
    }
}
