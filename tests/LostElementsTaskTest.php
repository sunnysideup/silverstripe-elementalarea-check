<?php

declare(strict_types=1);

namespace Sunnysideup\ElementalareaCheck\Tests;

use DNADesign\Elemental\Extensions\ElementalPageExtension;
use DNADesign\Elemental\Models\BaseElement;
use DNADesign\Elemental\Models\ElementalArea;
use DNADesign\Elemental\Models\ElementContent;
use Page;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\ORM\DB;
use SilverStripe\PolyExecution\PolyOutput;
use SilverStripe\Versioned\Versioned;
use Sunnysideup\ElementalareaCheck\Tasks\LostElementsTask;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Output\BufferedOutput;

class LostElementsTaskTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected static $required_extensions = [
        Page::class => [ElementalPageExtension::class],
    ];

    public function testReportsAndRestoresDetachedBlock(): void
    {
        $this->logInWithPermission('ADMIN');
        // created here, as a project may stop plain pages from getting an area by themselves
        $area = ElementalArea::create();
        $area->OwnerClassName = Page::class;
        $area->write();

        $page = Page::create();
        $page->Title = 'Lost block page';
        $page->ElementalAreaID = $area->ID;
        $page->write();

        $block = ElementContent::create();
        $block->ParentID = $page->ElementalAreaID;
        $block->write();
        $block->publishSingle();

        // detach the way an import would: no new version
        DB::query('UPDATE "Element" SET "ParentID" = 0 WHERE "ID" = ' . (int) $block->ID);
        DB::query('UPDATE "Element_Live" SET "ParentID" = 0 WHERE "ID" = ' . (int) $block->ID);
        BaseElement::reset();

        $report = $this->runTask([]);
        $this->assertStringContainsString('Blocks detached from their area: 1', $report);
        $this->assertStringContainsString('Lost block page', $report);
        $this->assertStringContainsString('changed outside a normal save', $report);
        $this->assertSame(0, $this->storedAreaID($block->ID, Versioned::DRAFT), 'A report changes nothing');

        $this->assertStringContainsString('restored and published', $this->runTask(['--restore' => true]));
        $this->assertSame((int) $page->ElementalAreaID, $this->storedAreaID($block->ID, Versioned::DRAFT));
        $this->assertSame((int) $page->ElementalAreaID, $this->storedAreaID($block->ID, Versioned::LIVE));
    }

    private function runTask(array $options): string
    {
        $task = LostElementsTask::create();
        $buffer = new BufferedOutput();
        $task->run(
            new ArrayInput($options, new InputDefinition($task->getOptions())),
            new PolyOutput(PolyOutput::FORMAT_ANSI, wrappedOutput: $buffer)
        );

        return $buffer->fetch();
    }

    private function storedAreaID(int $id, string $stage): int
    {
        return (int) Versioned::get_by_stage(BaseElement::class, $stage)->setUseCache(false)->byID($id)->ParentID;
    }
}
