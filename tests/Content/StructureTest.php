<?php

namespace Tests\Content;

use Bonfire\Content\Collection;
use Bonfire\Content\ContentException;
use Bonfire\Content\EntryStore;
use Bonfire\Content\Indexer;
use Bonfire\Content\Models\ContentEntryModel;
use Bonfire\Content\ReindexResult;
use Bonfire\Content\Structure;
use Bonfire\Users\User;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\Test\TestResponse;
use Config\Services;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\Content\ContentTestCase;
use Tests\Support\SubmitsForms;

/**
 * Structured collections: the tree file, the columns it gives the index, and the admin editor for it. Also the panel
 * of a collection's entries beside its list and forms, structured or not.
 *
 * @internal
 */
final class StructureTest extends ContentTestCase
{
    use SubmitsForms;

    private const HOME      = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaa1';
    private const ABOUT     = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaa2';
    private const TEAM      = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaa3';
    private const HISTORY   = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaa4';
    private const JOBS      = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaa5';
    private const CLASH     = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbb1';
    private const TREE_FILE = 'trees/collections/pages.yaml';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        setting('Site.siteOnline', true);

        foreach (['auth', 'bonfire', 'menus', 'widgets'] as $service) {
            Services::resetSingle($service);
        }

        $this->writePages();
        $this->writeTree([
            ['id' => self::HOME],
            ['id' => self::ABOUT, 'children' => [
                ['id' => self::TEAM, 'children' => [['id' => self::JOBS]]],
                ['id' => self::HISTORY],
            ]],
        ]);
        $this->reindex();

        $this->admin = $this->createUser();
        $this->admin->addGroup('superadmin');
    }

    protected function tearDown(): void
    {
        foreach (['auth', 'bonfire', 'menus', 'widgets'] as $service) {
            Services::resetSingle($service);
        }

        parent::tearDown();
    }

    // Indexing

    public function testReindexWritesParentSortAndUriFromTheTree(): void
    {
        $this->assertSame([null, 0, '/home'], $this->placement(self::HOME));
        $this->assertSame([null, 1, '/about'], $this->placement(self::ABOUT));
        $this->assertSame([self::ABOUT, 0, '/about/team'], $this->placement(self::TEAM));
        $this->assertSame([self::ABOUT, 1, '/about/history'], $this->placement(self::HISTORY));
        $this->assertSame([self::TEAM, 0, '/about/team/jobs'], $this->placement(self::JOBS));
    }

    public function testASecondReindexWithNoChangesIsAllUnchanged(): void
    {
        $result = $this->reindex();

        $this->assertSame(0, $result->added + $result->updated + $result->removed);
        $this->assertSame(9, $result->unchanged);
    }

    public function testEntriesMissingFromTheTreeFileAreIndexedAtTheRoot(): void
    {
        $this->writeTree([['id' => self::ABOUT, 'children' => [['id' => self::TEAM]]]]);

        $result = $this->reindex();

        $this->assertSame([], $result->errors);
        $this->assertSame([null, 0, '/about'], $this->placement(self::ABOUT));
        $this->assertSame([self::ABOUT, 0, '/about/team'], $this->placement(self::TEAM));

        $roots = array_filter(
            [self::HOME, self::HISTORY, self::JOBS],
            fn (string $id): bool => $this->placement($id)[0] === null,
        );
        $this->assertCount(3, $roots);
        $sorts = array_map(fn (string $id): int => (int) $this->placement($id)[1], [self::HOME, self::HISTORY, self::JOBS]);
        sort($sorts);
        $this->assertSame([1, 2, 3], $sorts);
        $this->assertSame('/history', $this->placement(self::HISTORY)[2]);
    }

    public function testWithoutATreeFileEveryEntryIsAtTheRoot(): void
    {
        unlink($this->site . self::TREE_FILE);

        $result = $this->reindex();

        $this->assertSame([], $result->errors);
        $this->seeNumRecords(5, 'content_entries', ['collection' => 'pages', 'parent_id' => null]);
        $this->assertSame('/team', $this->placement(self::TEAM)[2]);
    }

    public function testATreeNamingEntriesThatDontExistOrNamingOneTwiceIsTolerated(): void
    {
        $gone = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbb1';
        $this->writeTree([
            ['id' => self::ABOUT, 'children' => [['id' => $gone, 'children' => [['id' => self::TEAM]]]]],
            ['id' => self::TEAM],
        ]);

        $result = $this->reindex();

        $this->assertSame([], $result->errors);
        // The missing parent's child moves up to where the parent was, and the second mention of an entry is ignored.
        $this->assertSame([self::ABOUT, 0, '/about/team'], $this->placement(self::TEAM));
    }

    public function testAMalformedTreeIsReportedAndEntriesStillGoToTheRoot(): void
    {
        file_put_contents($this->site . self::TREE_FILE, "- id: [\n");

        $result = $this->reindex();

        $this->assertArrayHasKey(self::TREE_FILE, $result->errors);
        $this->seeNumRecords(5, 'content_entries', ['collection' => 'pages', 'parent_id' => null]);
    }

    public function testRenamingAParentsSlugUpdatesEveryDescendantUri(): void
    {
        rename($this->site . 'collections/pages/about.md', $this->site . 'collections/pages/company.md');

        $result = $this->reindex();

        $this->assertSame([], $result->errors);
        $this->assertSame('/company', $this->placement(self::ABOUT)[2]);
        $this->assertSame('/company/team', $this->placement(self::TEAM)[2]);
        $this->assertSame('/company/history', $this->placement(self::HISTORY)[2]);
        $this->assertSame('/company/team/jobs', $this->placement(self::JOBS)[2]);
    }

    public function testTheRouteGivesTheUriItsPrefix(): void
    {
        $this->writePages("route: /docs/{slug}\n");

        $this->reindex();

        $this->assertSame('/docs/about/team', $this->placement(self::TEAM)[2]);
    }

    public function testWithoutARouteTheEntriesStillGetTheirPlaceButNoUri(): void
    {
        $this->writePages('');

        $this->reindex();

        $this->assertSame([self::ABOUT, 0, null], $this->placement(self::TEAM));
    }

    // Collection config

    #[DataProvider('provideABadStructureConfigIsRefused')]
    public function testABadStructureConfigIsRefused(string $config): void
    {
        $this->writeFile('collections/pages.yaml', "title: Pages\n{$config}");

        $this->expectException(ContentException::class);
        Collection::load($this->site, 'pages');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideABadStructureConfigIsRefused(): iterable
    {
        yield 'structure is not a boolean' => ["structure: lots\n"];

        yield 'max_depth is zero' => ["structure: true\nmax_depth: 0\n"];

        yield 'max_depth is text' => ["structure: true\nmax_depth: deep\n"];
    }

    public function testTheConfigReadsStructureAndMaxDepth(): void
    {
        $this->writePages("max_depth: 3\n");

        $collection = Collection::load($this->site, 'pages');

        $this->assertTrue($collection->structure);
        $this->assertSame(3, $collection->maxDepth);
        $this->assertFalse(Collection::load($this->site, 'blog')->structure);
        $this->assertNull(Collection::load($this->site, 'blog')->maxDepth);
    }

    // Front end

    public function testANestedUriResolvesToItsEntry(): void
    {
        $this->assertSame(self::TEAM, content()->findByUri('/about/team')?->id);
        $this->assertSame(self::JOBS, content()->findByUri('about/team/jobs/')?->id);
        $this->assertNull(content()->findByUri('/team'));
    }

    // Moving pages in the panel

    public function testMovingNeedsContentStructure(): void
    {
        $user = $this->createUser();
        $user->addPermission('admin.access', 'content.access', 'content.edit', 'content.publish');
        $before = $this->treeFile();

        $this->actingAs($user)->post(route_to('content-structure-move', 'pages'), ['id' => self::TEAM, 'parent' => '', 'position' => '0', 'hash' => hash('sha256', $before)])
            ->assertRedirectTo(site_url(ADMIN_AREA));

        $this->assertSame($before, $this->treeFile());
    }

    public function testACollectionWithoutAStructureHasNoMoves(): void
    {
        $this->expectException(PageNotFoundException::class);

        $this->actingAs($this->admin)->post(route_to('content-structure-move', 'blog'), ['id' => self::TEAM, 'parent' => '', 'position' => '0', 'hash' => '']);
    }

    public function testTheOldStructureEditorUrlRedirectsToTheList(): void
    {
        $this->actingAs($this->admin)->get(ADMIN_AREA . '/content/pages/structure')->assertRedirectTo(site_url(route_to('content-list', 'pages')));
    }

    /**
     * @param list<string> $permissions
     */
    #[DataProvider('provideOnlyThoseWhoMayArrangeCanDragInThePanel')]
    public function testOnlyThoseWhoMayArrangeCanDragInThePanel(string $collection, array $permissions, bool $canDrag): void
    {
        $user = $this->createUser();
        $user->addPermission('admin.access', 'content.access', ...$permissions);

        $xpath = $this->xpath($this->actingAs($user)->get(route_to('content-list', $collection))->getBody());
        $tree  = $xpath->query('//*[@data-entry-panel]//ul[@data-panel-tree]')->item(0);

        $this->assertSame(0, $xpath->query('//a[@data-structure]')->length, 'the list has no editor to link to');
        $this->assertSame($canDrag ? url_to('content-structure-move', $collection) : '', $tree->getAttribute('data-move-url'));
        $this->assertSame($canDrag ? hash('sha256', $this->treeFile()) : '', $tree->getAttribute('data-hash'));
        // Each page has a list to drop pages into, even with none below it yet.
        $this->assertSame($canDrag ? 5 : 0, $xpath->query('.//*[@data-handle]', $tree)->length);
        $this->assertSame($canDrag ? 5 : 0, $xpath->query('.//li/ul[@data-children]', $tree)->length);
    }

    /**
     * @return iterable<string, array{string, list<string>, bool}>
     */
    public static function provideOnlyThoseWhoMayArrangeCanDragInThePanel(): iterable
    {
        yield 'content.structure' => ['pages', ['content.structure'], true];

        yield 'content.edit' => ['pages', ['content.edit', 'content.delete'], false];

        yield 'a collection without a structure' => ['blog', ['content.structure'], false];
    }

    public function testAMovePutsThePageUnderItsNewParentAtThePositionAndRecordsTheOldUris(): void
    {
        $response = $this->move(self::TEAM, self::HOME, 0);

        $response->assertOK();
        $this->assertSame([
            ['id' => self::HOME, 'children' => [['id' => self::TEAM, 'children' => [['id' => self::JOBS]]]]],
            ['id' => self::ABOUT, 'children' => [['id' => self::HISTORY]]],
        ], Yaml::parse($this->treeFile()));
        $this->assertSame(['hash' => hash('sha256', $this->treeFile())], json_decode($response->getJSON(), true));

        $this->assertSame([self::HOME, 0, '/home/team'], $this->placement(self::TEAM));
        $this->assertSame([self::TEAM, 0, '/home/team/jobs'], $this->placement(self::JOBS));
        $this->assertSame([self::ABOUT, 0, '/about/history'], $this->placement(self::HISTORY));
        $this->assertSame('/home/team', content()->redirectFor('/about/team'));
        $this->assertSame('/home/team/jobs', content()->redirectFor('/about/team/jobs'));
    }

    public function testAMoveToTheRootGoesAtThePositionAmongTheOthers(): void
    {
        $this->move(self::JOBS, '', 1)->assertOK();

        $this->assertSame([null, 0, '/home'], $this->placement(self::HOME));
        $this->assertSame([null, 1, '/jobs'], $this->placement(self::JOBS));
        $this->assertSame([null, 2, '/about'], $this->placement(self::ABOUT));
        $this->assertSame([self::ABOUT, 0, '/about/team'], $this->placement(self::TEAM));
    }

    public function testAMovedTreeIsWhatAReindexWouldBuild(): void
    {
        $this->move(self::JOBS, '', 0)->assertOK();
        $this->move(self::ABOUT, self::HOME, 0)->assertOK();
        $saved = (new ContentEntryModel())->where('collection', 'pages')->orderBy('id')->findAll();

        $result = $this->reindex();

        $this->assertSame(9, $result->unchanged);
        $this->assertSame($saved, (new ContentEntryModel())->where('collection', 'pages')->orderBy('id')->findAll());
    }

    public function testAMoveExactlyAsDeepAsMaxDepthIsSaved(): void
    {
        $this->useMaxDepth(3);

        $this->move(self::HISTORY, self::TEAM, 1)->assertOK();

        $this->assertSame([self::TEAM, 1, '/about/team/history'], $this->placement(self::HISTORY));
    }

    public function testAMoveOnATreeFileThatChangedSinceThePanelOpenedIsRefused(): void
    {
        $opened = $this->treeFile();
        $edited = $opened . "# edited by hand\n";
        file_put_contents($this->site . self::TREE_FILE, $edited);

        $response = $this->move(self::TEAM, '', 0, $opened);

        $response->assertStatus(409);
        $this->assertSame(['error' => lang('Content.structureConflict')], json_decode($response->getJSON(), true));
        $this->assertSame($edited, $this->treeFile());
        $this->assertSame([self::ABOUT, 0, '/about/team'], $this->placement(self::TEAM));
        // On a form the panel doesn't reload, so nothing is left for the next page to show.
        $this->assertNull(session('error'));

        // The list's panel reloads, and the page tells why.
        $this->actingAs($this->admin)->post(route_to('content-structure-move', 'pages'), ['id' => self::TEAM, 'parent' => '', 'position' => '0', 'hash' => hash('sha256', $opened), 'reload' => '1'])
            ->assertStatus(409);
        $this->assertSame(lang('Content.structureConflict'), session('error'));
    }

    public function testAStaleHashIsAConflictEvenWhenTheMoveWouldBeRefusedOnTheNewTree(): void
    {
        $opened = $this->treeFile();
        // Someone else put About under Home, so Home under About would now be refused as under itself.
        $this->writeTree([['id' => self::HOME, 'children' => [['id' => self::ABOUT, 'children' => [['id' => self::TEAM, 'children' => [['id' => self::JOBS]]], ['id' => self::HISTORY]]]]]]);
        $edited = $this->treeFile();

        $this->move(self::HOME, self::ABOUT, 0, $opened)->assertStatus(409);

        $this->assertSame($edited, $this->treeFile());
    }

    public function testAPositionThatIsAListIsRefused(): void
    {
        $before = $this->treeFile();

        $this->actingAs($this->admin)->post(route_to('content-structure-move', 'pages'), ['id' => self::HOME, 'parent' => '', 'position' => ['5'], 'hash' => hash('sha256', $before)])
            ->assertStatus(422);

        $this->assertSame($before, $this->treeFile());
    }

    public function testATreeFileThatDidntExistWhenOpenedCanBeCreatedButNotOverwrittenBehindThePanelsBack(): void
    {
        unlink($this->site . self::TREE_FILE);
        $this->reindex();

        $this->move(self::HOME, self::TEAM, 0, '')->assertOK();
        $this->assertFileExists($this->site . self::TREE_FILE);
        $this->assertSame('/team/home', $this->placement(self::HOME)[2]);

        $this->move(self::HOME, '', 0, '')->assertStatus(409);
        $this->assertSame('/team/home', $this->placement(self::HOME)[2]);
    }

    /**
     * @param array{string, string, string} $move    the id, the parent and the position
     * @param callable(self): void          $arrange
     */
    #[DataProvider('provideARefusedMoveChangesNothing')]
    public function testARefusedMoveChangesNothing(array $move, callable $arrange, string $error): void
    {
        $arrange($this);
        $before = $this->treeFile();
        $rows   = (new ContentEntryModel())->withDeleted()->orderBy('id')->findAll();

        $response = $this->move(...$move);

        $response->assertStatus(422);
        $this->assertStringContainsString($error, (string) json_decode($response->getJSON(), true)['error']);
        $this->assertSame($before, $this->treeFile());
        $this->assertSame($rows, (new ContentEntryModel())->withDeleted()->orderBy('id')->findAll());
    }

    /**
     * @return iterable<string, array{array{string, string, string}, callable(self): void, string}>
     */
    public static function provideARefusedMoveChangesNothing(): iterable
    {
        $none = static fn (self $test) => null;

        // The depth counts the root as 1: About > Team > Jobs > History is 4.
        yield 'deeper than max_depth' => [[self::HISTORY, self::JOBS, '0'], static fn (self $test) => $test->useMaxDepth(3), 'max_depth of 3'];

        yield 'a URI of another collection' => [[self::CLASH, self::ABOUT, '0'], static fn (self $test) => $test->clashWithTheBlog(), 'the same URI'];

        yield 'a live page under one in the trash' => [[self::HOME, self::HISTORY, '0'], static fn (self $test) => $test->trash(self::HISTORY), 'in the trash'];

        yield 'under itself' => [[self::ABOUT, self::ABOUT, '0'], $none, 'under itself'];

        yield 'under a page below it' => [[self::ABOUT, self::JOBS, '0'], $none, 'under itself'];

        yield 'a page of no entry' => [['11111111-1111-4111-8111-111111111111', '', '0'], $none, 'not in this collection'];

        yield 'under a page of no entry' => [[self::HOME, '11111111-1111-4111-8111-111111111111', '0'], $none, 'not in this collection'];

        yield 'a position that is not a number' => [[self::HOME, '', 'first'], $none, 'whole number'];

        yield 'a negative position' => [[self::HOME, '', '-1'], $none, 'whole number'];
    }

    public function testAMovePastTheLastSiblingGoesLast(): void
    {
        $this->move(self::HOME, self::ABOUT, 99)->assertOK();

        $this->assertSame([self::ABOUT, 2, '/about/home'], $this->placement(self::HOME));
    }

    public function testAMoveLeavesNoTemporaryFilesBehind(): void
    {
        $this->move(self::HOME, '', 1)->assertOK();

        $this->assertSame(['pages.yaml'], array_values(array_diff(scandir($this->site . 'trees/collections'), ['.', '..'])));
    }

    // New and edited entries

    public function testANewEntryIsAppendedToTheRootOfTheTree(): void
    {
        $response = $this->actingAs($this->admin)->post(route_to('content-new', 'pages'), [
            'blueprint' => 'page',
            'fields'    => ['title' => 'Contact', 'body' => 'Hi'],
            'status'    => 'published',
        ]);

        $row = (new ContentEntryModel())->where('slug', 'contact')->first();
        $this->assertNotNull($row);
        $response->assertRedirectTo(site_url(route_to('content-edit', 'pages', $row['id'])));

        $this->assertSame([null, 2, '/contact'], $this->placement($row['id']));

        $tree = Yaml::parse($this->treeFile());
        $this->assertSame(['id' => $row['id']], end($tree));
        $this->assertCount(3, $tree);
        $this->assertSame(10, $this->reindex()->unchanged);
    }

    public function testANewEntryOpenedUnderAParentGoesLastAmongItsChildren(): void
    {
        $form                      = $this->actingAs($this->admin)->get(route_to('content-new', 'pages') . '?parent=' . self::ABOUT);
        $fields                    = $this->formFields($form->getBody(), url_to('content-new', 'pages'));
        $fields['fields']['title'] = 'Contact';

        $this->actingAs($this->admin)->post(route_to('content-new', 'pages'), $fields)->assertRedirect();

        $row = (new ContentEntryModel())->where('slug', 'contact')->first();
        $this->assertSame([self::ABOUT, 2, '/about/contact'], $this->placement($row['id']));

        $tree = Yaml::parse($this->treeFile());
        $this->assertSame(['id' => $row['id']], end($tree[1]['children']));
        $this->assertSame(10, $this->reindex()->unchanged);
    }

    public function testANewEntryMayGoExactlyAsDeepAsMaxDepth(): void
    {
        $this->useMaxDepth(3);

        $this->actingAs($this->admin)->post(route_to('content-new', 'pages'), [
            'blueprint' => 'page',
            // An id is found whatever its case.
            'parent' => strtoupper(self::TEAM),
            'fields' => ['title' => 'Contact'],
        ])->assertRedirect();

        $row = (new ContentEntryModel())->where('slug', 'contact')->first();
        $this->assertSame([self::TEAM, 1, '/about/team/contact'], $this->placement($row['id']));
    }

    public function testATrashedPageAboveTheParentDoesntCountTowardsMaxDepth(): void
    {
        $this->useMaxDepth(3);
        $this->trash(self::HISTORY);

        // Only a tree edited by hand puts a live page under one in the trash.
        $this->writeTree([['id' => self::HOME], ['id' => self::ABOUT, 'children' => [['id' => self::HISTORY, 'children' => [['id' => self::JOBS]]], ['id' => self::TEAM]]]]);
        $this->reindex();

        $this->actingAs($this->admin)->post(route_to('content-new', 'pages'), [
            'blueprint' => 'page',
            'parent'    => self::JOBS,
            'fields'    => ['title' => 'Contact'],
        ])->assertRedirect();

        $row = (new ContentEntryModel())->where('slug', 'contact')->first();
        $this->assertSame([self::JOBS, 0, '/about/jobs/contact'], $this->placement($row['id']));
    }

    /**
     * @param callable(self): void $arrange
     */
    #[DataProvider('provideAParentTheNewEntryCantGoUnderIsRefused')]
    public function testAParentTheNewEntryCantGoUnderIsRefused(string $parent, callable $arrange, string $notice): void
    {
        $arrange($this);
        $before = $this->treeFile();

        $response = $this->actingAs($this->admin)->post(route_to('content-new', 'pages'), [
            'blueprint' => 'page',
            'parent'    => $parent,
            'fields'    => ['title' => 'Contact'],
        ]);

        $this->assertFalse($response->isRedirect());
        $this->assertStringContainsString($notice, $this->xpath($response->getBody())->query('//*[@data-notice]')->item(0)?->textContent ?? '');
        $this->assertSame($parent, $this->xpath($response->getBody())->query('//input[@name="parent"]/@value')->item(0)?->nodeValue);
        $this->assertFileDoesNotExist($this->site . 'collections/pages/contact.md');
        $this->assertNull((new ContentEntryModel())->where('slug', 'contact')->first());
        $this->assertSame($before, $this->treeFile());
    }

    /**
     * @return iterable<string, array{string, callable(self): void, string}>
     */
    public static function provideAParentTheNewEntryCantGoUnderIsRefused(): iterable
    {
        yield 'an entry of another collection' => ['22222222-2222-4222-8222-222222222222', static fn (self $test) => null, 'not an entry of this collection'];

        yield 'no entry at all' => ['11111111-1111-4111-8111-111111111111', static fn (self $test) => null, 'not an entry of this collection'];

        yield 'an entry in the trash' => [self::HISTORY, static fn (self $test) => $test->trash(self::HISTORY), 'in the trash'];

        yield 'one that would make it deeper than max_depth' => [self::JOBS, static fn (self $test) => $test->useMaxDepth(3), 'max_depth of 3'];
    }

    public function testANewEntryWhenThereIsNoTreeFileCreatesOneWithEveryEntry(): void
    {
        unlink($this->site . self::TREE_FILE);
        $this->reindex();

        $this->actingAs($this->admin)->post(route_to('content-new', 'pages'), [
            'blueprint' => 'page',
            'fields'    => ['title' => 'Contact'],
        ]);

        $tree = Yaml::parse($this->treeFile());
        $this->assertCount(6, $tree);
        $this->assertSame('/contact', (new ContentEntryModel())->where('slug', 'contact')->first()['uri']);
    }

    public function testEditingAnEntryKeepsItsPlaceInTheTree(): void
    {
        $edit                      = $this->actingAs($this->admin)->get(route_to('content-edit', 'pages', self::TEAM));
        $fields                    = $this->formFields($edit->getBody(), url_to('content-edit', 'pages', self::TEAM));
        $fields['fields']['title'] = 'The team';

        $this->actingAs($this->admin)->post(route_to('content-edit', 'pages', self::TEAM), $fields)->assertRedirect();

        $this->assertSame('The team', (new ContentEntryModel())->find(self::TEAM)['title']);
        $this->assertSame([self::ABOUT, 0, '/about/team'], $this->placement(self::TEAM));
    }

    // The collection panel

    public function testThePanelNestsAStructuredCollectionAndMarksTheEntryBeingEdited(): void
    {
        $xpath = $this->xpath($this->actingAs($this->admin)->get(route_to('content-edit', 'pages', self::TEAM))->getBody());
        $root  = '//*[@data-entry-panel]//ul[@data-panel-tree]';

        $this->assertSame([self::HOME, self::ABOUT], $this->ids($xpath, "{$root}/li"));
        $this->assertSame([self::TEAM, self::HISTORY], $this->ids($xpath, "{$root}/li[2]/ul/li"));
        $this->assertSame([self::JOBS], $this->ids($xpath, "{$root}/li[2]/ul/li[1]/ul/li"));
        $this->assertSame([self::TEAM], $this->ids($xpath, "{$root}//li[@data-current]"));
        $this->assertSame(url_to('content-edit', 'pages', self::JOBS), $xpath->query("{$root}//li[@data-id='" . self::JOBS . "']/div//a")->item(0)?->getAttribute('href'));
    }

    #[DataProvider('provideThePanelListsACollectionWithoutAStructureFlatInItsSortOrder')]
    public function testThePanelListsACollectionWithoutAStructureFlatInItsSortOrder(string $route): void
    {
        $xpath = $this->xpath($this->actingAs($this->admin)->get(route_to($route, 'blog'))->getBody());
        $root  = '//*[@data-entry-panel]//ul[@data-panel-tree]';

        // The blog sorts by published_at desc.
        $this->assertSame([
            '44444444-4444-4444-8444-444444444444',
            '33333333-3333-4333-8333-333333333333',
            '22222222-2222-4222-8222-222222222222',
            '11111111-1111-4111-8111-111111111111',
        ], $this->ids($xpath, "{$root}/li"));
        $this->assertSame(0, $xpath->query("{$root}//ul")->length);
        $this->assertSame([], $this->ids($xpath, "{$root}//li[@data-current]"));
        $this->assertSame(['33333333-3333-4333-8333-333333333333'], $this->ids($xpath, "{$root}/li[@data-status='draft']"));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideThePanelListsACollectionWithoutAStructureFlatInItsSortOrder(): iterable
    {
        return [
            'list'      => ['content-list'],
            'new entry' => ['content-new'],
        ];
    }

    public function testThePanelKeepsTrashedPagesInTheTreeButHidesThemUntilAsked(): void
    {
        $this->actingAs($this->admin)->post(route_to('content-delete', 'pages', self::TEAM), ['descendants' => 1])->assertRedirect();

        $xpath = $this->xpath($this->actingAs($this->admin)->get(route_to('content-list', 'pages'))->getBody());
        $panel = '//*[@data-entry-panel]';

        $this->assertSame([self::TEAM, self::HISTORY], $this->ids($xpath, "{$panel}//ul[@data-panel-tree]/li[2]/ul/li"));
        $this->assertSame([self::TEAM, self::JOBS], $this->ids($xpath, "{$panel}//li[@data-trashed]"));

        // Where pages would be dropped below a trashed page hides with it while empty, so Jobs' list hides and Team's,
        // which holds Jobs, stays.
        foreach ([self::TEAM, self::JOBS] as $id) {
            $this->assertSame('showTrashed || $el.children.length > 0', $xpath->query("{$panel}//li[@data-id='{$id}']/ul[@data-children]")->item(0)?->getAttribute('x-show'));
        }
        $this->assertSame(0, $xpath->query("{$panel}//li[not(@data-trashed)]/ul[@x-show]")->length);

        foreach ($xpath->query("{$panel}//li[@data-trashed]") as $row) {
            // Only the page's own line hides, so a live page below it, as a restore can leave one, stays in view.
            $line = $xpath->query('div', $row)->item(0);
            $this->assertTrue($line->hasAttribute('x-cloak'));
            $this->assertSame('showTrashed', $line->getAttribute('x-show'));
            $this->assertDoesNotMatchRegularExpression('/\bd-(flex|block|inline)/', $line->getAttribute('class'), "Bootstrap's !important display would beat x-show");
            $this->assertStringNotContainsString('showTrashed', (string) $row->getAttribute('x-show'));
            $this->assertSame(0, $xpath->query('.//a', $line)->length, 'a trashed page has no form to link to');
        }

        $this->assertSame(1, $xpath->query("{$panel}//button[@data-toggle-trashed]")->length);
    }

    public function testThePanelPutsPagesTheTreeDoesntNameLastInIdOrder(): void
    {
        $this->writeTree([['id' => self::ABOUT]]);
        $this->reindex();

        $panel = $this->ids($this->xpath($this->actingAs($this->admin)->get(route_to('content-list', 'pages'))->getBody()), '//*[@data-entry-panel]//ul[@data-panel-tree]/li');

        // Not the collection's title order (History, Home, Jobs, Team).
        $this->assertSame([self::ABOUT, self::HOME, self::TEAM, self::HISTORY, self::JOBS], $panel);
    }

    public function testAMoveCountsPositionsAsThePanelShowsThem(): void
    {
        $this->writeTree([['id' => self::ABOUT]]);
        $this->reindex();

        // Second among About, Home, Team, History and Jobs as the panel lists them.
        $this->move(self::JOBS, '', 1)->assertOK();

        $this->assertSame([self::ABOUT, self::JOBS, self::HOME, self::TEAM, self::HISTORY], array_column(Yaml::parse($this->treeFile()), 'id'));
    }

    public function testWithoutContentEditThePanelShowsTheEntriesButLinksToNone(): void
    {
        $user = $this->createUser();
        $user->addPermission('admin.access', 'content.access');

        $xpath = $this->xpath($this->actingAs($user)->get(route_to('content-list', 'pages'))->getBody());

        $this->assertCount(5, $this->ids($xpath, '//*[@data-entry-panel]//li'));
        $this->assertSame(0, $xpath->query('//*[@data-entry-panel]//a')->length);
    }

    public function testThePanelOpensANewEntryAtTheRootOrUnderEachLivePage(): void
    {
        $this->trash(self::JOBS);

        $xpath = $this->xpath($this->actingAs($this->admin)->get(route_to('content-list', 'pages'))->getBody());
        $panel = '//*[@data-entry-panel]';

        $this->assertSame(url_to('content-new', 'pages'), $xpath->query("{$panel}//a[@data-panel-new]")->item(0)?->getAttribute('href'));

        $children = [];

        foreach ($xpath->query("{$panel}//li//a[@data-panel-add-child]") as $link) {
            $children[] = $link->getAttribute('href');
        }

        // Not under Jobs, which is in the trash.
        $this->assertSame(array_map(static fn (string $id): string => url_to('content-new', 'pages') . '?parent=' . $id, [self::HOME, self::ABOUT, self::TEAM, self::HISTORY]), $children);
    }

    public function testThePanelOfACollectionWithoutAStructureOpensANewEntryButNotUnderOne(): void
    {
        $xpath = $this->xpath($this->actingAs($this->admin)->get(route_to('content-list', 'blog'))->getBody());

        $this->assertSame(url_to('content-new', 'blog'), $xpath->query('//*[@data-entry-panel]//a[@data-panel-new]')->item(0)?->getAttribute('href'));
        $this->assertSame(0, $xpath->query('//*[@data-entry-panel]//a[@data-panel-add-child]')->length);
    }

    public function testThePanelDeletesEachLivePageWithHowManyPagesBelowGoToo(): void
    {
        $this->trash(self::JOBS);

        $xpath = $this->xpath($this->actingAs($this->admin)->get(route_to('content-edit', 'pages', self::HOME))->getBody());
        $forms = [];

        foreach ($xpath->query('//*[@data-entry-panel]//li//form[button[@data-delete]]') as $form) {
            $forms[$form->getAttribute('action')] = $xpath->query('input[@name="descendants"]', $form)->item(0)?->getAttribute('value');
        }

        $this->assertSame([
            url_to('content-delete', 'pages', self::HOME)    => '0',
            url_to('content-delete', 'pages', self::ABOUT)   => '2',
            url_to('content-delete', 'pages', self::TEAM)    => '0',
            url_to('content-delete', 'pages', self::HISTORY) => '0',
        ], $forms);
    }

    /**
     * @param list<string> $permissions
     */
    #[DataProvider('provideThePanelShowsOnlyTheControlsTheUserMayUse')]
    public function testThePanelShowsOnlyTheControlsTheUserMayUse(array $permissions, bool $canAdd, bool $canDelete): void
    {
        $user = $this->createUser();
        $user->addPermission('admin.access', 'content.access', ...$permissions);

        $xpath = $this->xpath($this->actingAs($user)->get(route_to('content-list', 'pages'))->getBody());
        $panel = '//*[@data-entry-panel]';

        $this->assertSame($canAdd ? 1 : 0, $xpath->query("{$panel}//a[@data-panel-new]")->length);
        $this->assertSame($canAdd ? 5 : 0, $xpath->query("{$panel}//a[@data-panel-add-child]")->length);
        $this->assertSame($canDelete ? 5 : 0, $xpath->query("{$panel}//button[@data-delete]")->length);
    }

    /**
     * @return iterable<string, array{list<string>, bool, bool}>
     */
    public static function provideThePanelShowsOnlyTheControlsTheUserMayUse(): iterable
    {
        yield 'neither' => [[], false, false];

        yield 'content.edit' => [['content.edit'], true, false];

        yield 'content.delete' => [['content.delete'], false, true];

        yield 'both' => [['content.edit', 'content.delete'], true, true];
    }

    // Helpers

    /**
     * The `data-id` of each element the query finds.
     *
     * @return list<string>
     */
    private function ids(DOMXPath $xpath, string $query): array
    {
        $ids = [];

        foreach ($xpath->query($query) as $node) {
            $ids[] = $node->getAttribute('data-id');
        }

        return $ids;
    }

    /**
     * @param list<array<string, mixed>> $tree
     */
    private function writeTree(array $tree): void
    {
        if (! is_dir($this->site . 'trees/collections')) {
            mkdir($this->site . 'trees/collections', 0775, true);
        }

        file_put_contents($this->site . self::TREE_FILE, Yaml::dump($tree, 10, 2));
    }

    private function writePages(string $extra = "route: /{slug}\n"): void
    {
        $this->writeFile('collections/pages.yaml', "title: Pages\nstructure: true\nblueprints:\n  - page\n{$extra}");
        @mkdir($this->site . 'collections/pages');
        @mkdir($this->blueprints . 'collections/pages');
        file_put_contents($this->blueprints . 'collections/pages/page.yaml', "title: Page\nfields:\n  - handle: title\n    type: text\n    validate: required\n  - handle: slug\n    type: slug\n  - handle: body\n    type: markdown\n");

        foreach ([self::HOME => 'home', self::ABOUT => 'about', self::TEAM => 'team', self::HISTORY => 'history', self::JOBS => 'jobs'] as $id => $slug) {
            $this->writeFile("collections/pages/{$slug}.md", "---\nid: {$id}\ntitle: " . ucfirst($slug) . "\n---\nBody of {$slug}.\n");
        }
    }

    private function trash(string $id): void
    {
        (new EntryStore($this->site))->trash(Collection::load($this->site, 'pages'), $id, 0);
    }

    /**
     * Routes the blog's posts under /about, and adds a page with the slug of the first post, which moving it under
     * About would give the post's URI.
     */
    private function clashWithTheBlog(): void
    {
        $this->reindexBlogWith("route: /about/{slug}\n");
        $this->writeFile('collections/pages/first-post.md', "---\nid: " . self::CLASH . "\ntitle: Clash\n---\n");
        $this->reindex();
    }

    private function useMaxDepth(int $depth): void
    {
        $this->writePages("route: /{slug}\nmax_depth: {$depth}\n");
        $this->reindex();
    }

    private function reindex(): ReindexResult
    {
        return (new Indexer($this->site))->reindex();
    }

    /**
     * @return array{string|null, int|null, string|null} parent_id, sort and uri
     */
    private function placement(string $id): array
    {
        $row = (new ContentEntryModel())->find($id);

        return [$row['parent_id'], $row['sort'] === null ? null : (int) $row['sort'], $row['uri']];
    }

    private function treeFile(): string
    {
        return (string) file_get_contents($this->site . self::TREE_FILE);
    }

    /**
     * Posts one move the way the panel does, on the tree file as it is now unless told what it was opened on.
     */
    private function move(string $id, string $parent, int|string $position, ?string $openedOn = null): TestResponse
    {
        return $this->actingAs($this->admin)->post(route_to('content-structure-move', 'pages'), [
            'id'       => $id,
            'parent'   => $parent,
            'position' => (string) $position,
            'hash'     => Structure::hash($openedOn ?? $this->treeFile()),
        ]);
    }

    private function xpath(string $html): DOMXPath
    {
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?>' . $html);
        libxml_clear_errors();

        return new DOMXPath($dom);
    }
}
