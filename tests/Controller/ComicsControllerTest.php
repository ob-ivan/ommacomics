<?php
namespace App\Tests\Controller;

use App\Entity\Chapter;
use App\Entity\ChapterGroup;
use App\Form\EditType;
use App\Form\UploadType;
use App\Repository\ChapterRepository;
use DateTime;
use Doctrine\DBAL\Logging\DebugStack;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class ComicsControllerTest extends WebTestCase
{
    public function testMain()
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->createSchema();
        $client->request('GET', '/');
        $this->assertEquals(200, $client->getResponse()->getStatusCode());
    }

    public function testAuthorCanCreateAndAssignAChapterGroup()
    {
        $client = static::createClient();
        $client->disableReboot();
        $entityManager = $this->createSchema();
        $client->loginUser($this->getAuthor());

        $crawler = $client->request('GET', '/groups/new');
        $form = $crawler->selectButton('Save')->form();
        $form['chapter_group[name]'] = 'Introduction';
        $client->submit($form);

        $group = $entityManager->getRepository(ChapterGroup::class)->findOneBy(['name' => 'Introduction']);
        $this->assertNotNull($group);

        $chapter = $this->createChapter('chapter-folder', 'First chapter');
        $form = static::getContainer()->get('form.factory')->create(EditType::class, $chapter, [
            'csrf_protection' => false,
        ]);
        $form->submit([
            'chapterGroup' => (string) $group->getId(),
            'save' => '',
            'delete' => '',
        ]);

        $this->assertTrue($form->isSynchronized());
        $this->assertSame($group, $chapter->getChapterGroup());
    }

    public function testAuthorCanManageGroupsAndChooseOneWhenUploading()
    {
        $client = static::createClient();
        $client->disableReboot();
        $entityManager = $this->createSchema();
        $client->loginUser($this->getAuthor());
        $group = (new ChapterGroup())->setName('Introduction');
        $entityManager->persist($group);
        $entityManager->flush();

        $crawler = $client->request('GET', '/groups');
        $this->assertSame(200, $client->getResponse()->getStatusCode());
        $this->assertSame(1, $crawler->filter('a:contains("Rename")')->count());
        $this->assertSame(1, $crawler->filter('button:contains("Delete")')->count());

        $crawler = $client->request('GET', '/groups/' . $group->getId() . '/edit');
        $form = $crawler->selectButton('Save')->form();
        $form['chapter_group[name]'] = 'Prologue';
        $client->submit($form);
        $this->assertSame(
            'Prologue',
            $entityManager->getRepository(ChapterGroup::class)->find($group->getId())->getName()
        );

        $crawler = $client->request('GET', '/upload');
        $this->assertSame(200, $client->getResponse()->getStatusCode());
        $this->assertSame(
            1,
            $crawler->filter('select[name="upload[chapterGroup]"] option:contains("Prologue")')->count()
        );

        $form = static::getContainer()->get('form.factory')->create(UploadType::class);
        $this->assertTrue($form->has('chapterGroup'));
    }

    public function testDeletingGroupLeavesItsChaptersUngrouped()
    {
        $client = static::createClient();
        $client->disableReboot();
        $entityManager = $this->createSchema();
        $client->loginUser($this->getAuthor());
        $group = (new ChapterGroup())->setName('Introduction');
        $chapter = $this->createChapter('chapter-folder', 'First chapter');
        $chapter->setChapterGroup($group);
        $entityManager->persist($group);
        $entityManager->persist($chapter);
        $entityManager->flush();

        $crawler = $client->request('GET', '/groups');
        $client->submit($crawler->filter('form[action="/groups/' . $group->getId() . '/delete"]')->form());

        $this->assertTrue($client->getResponse()->isRedirect('/groups'));
        $entityManager->clear();
        $this->assertNull($entityManager->getRepository(ChapterGroup::class)->find($group->getId()));
        $this->assertNull(
            $entityManager->getRepository(Chapter::class)->findOneBy(['folder' => 'chapter-folder'])->getChapterGroup()
        );
    }

    public function testMainShowsFifteenNewestChaptersPerGroupAndUngroupedChapters()
    {
        $client = static::createClient();
        $client->disableReboot();
        $entityManager = $this->createSchema();
        $client->loginUser($this->getAuthor());
        $group = (new ChapterGroup())->setName('Introduction');
        $entityManager->persist($group);
        for ($i = 1; $i <= 16; $i++) {
            $chapter = $this->createChapter(
                'grouped-' . $i,
                sprintf('Grouped chapter %02d', $i)
            );
            $chapter->setChapterGroup($group);
            $entityManager->persist($chapter);
        }
        $entityManager->persist($this->createChapter('ungrouped', 'Ungrouped chapter'));
        $entityManager->flush();

        $crawler = $client->request('GET', '/');
        $pageText = $crawler->filter('body')->text();

        $this->assertStringContainsString('Introduction', $pageText);
        $this->assertStringContainsString('Grouped chapter 16', $pageText);
        $this->assertStringContainsString('Grouped chapter 02', $pageText);
        $this->assertStringNotContainsString('Grouped chapter 01', $pageText);
        $this->assertStringContainsString('Ungrouped chapter', $pageText);
        $headings = $crawler->filter('h3')->each(function ($node) {
            return $node->text();
        });
        $this->assertSame(['Introduction', 'Other chapters'], $headings);
    }

    public function testUngroupedChaptersRetainTheFifteenChapterLimit()
    {
        static::createClient();
        $entityManager = $this->createSchema();
        $group = (new ChapterGroup())->setName('Group');
        $entityManager->persist($group);
        foreach ([true, false] as $isPublic) {
            $prefix = $isPublic ? 'Public ' : 'Private ';
            for ($i = 1; $i <= 16; $i++) {
                $name = $prefix . sprintf('%02d', $i);
                $entityManager->persist($this->createChapter($name, $name)->setIsPublic($isPublic));
            }
            $entityManager->persist(
                $this->createChapter($prefix . 'deleted', 'Deleted')->setIsPublic($isPublic)->setIsDeleted(true)
            );
            $entityManager->persist(
                $this->createChapter($prefix . 'grouped', 'Grouped')->setIsPublic($isPublic)->setChapterGroup($group)
            );
        }
        $entityManager->flush();

        $repository = static::getContainer()->get(ChapterRepository::class);
        foreach ([true, false] as $isPublic) {
            $names = array_map(function (Chapter $chapter) {
                return $chapter->getDisplayName();
            }, $repository->findUngroupedByIsPublic($isPublic));
            $expected = [];
            for ($i = 16; $i >= 2; $i--) {
                $expected[] = ($isPublic ? 'Public ' : 'Private ') . sprintf('%02d', $i);
            }
            $this->assertSame($expected, $names);
        }
    }

    public function testGroupedChaptersAreFetchedInBoundedBatchesPerVisibility()
    {
        static::createClient();
        $entityManager = $this->createSchema();
        $first = (new ChapterGroup())->setName('First');
        $second = (new ChapterGroup())->setName('Second');
        $empty = (new ChapterGroup())->setName('Empty');
        foreach ([$first, $second, $empty] as $group) {
            $entityManager->persist($group);
        }
        for ($i = 1; $i <= 17; $i++) {
            foreach ([true, false] as $isPublic) {
                $name = ($isPublic ? 'Public ' : 'Private ') . sprintf('%02d', $i);
                $chapter = $this->createChapter($name, $name)->setChapterGroup($first)->setIsPublic($isPublic);
                $entityManager->persist($chapter);
            }
        }
        foreach ([true, false] as $isPublic) {
            $name = $isPublic ? 'Second public' : 'Second private';
            $entityManager->persist(
                $this->createChapter($name, $name)->setChapterGroup($second)->setIsPublic($isPublic)
            );
            $entityManager->persist(
                $this->createChapter('deleted ' . $name, 'Deleted')
                    ->setChapterGroup($first)->setIsPublic($isPublic)->setIsDeleted(true)
            );
            $entityManager->persist($this->createChapter('ungrouped ' . $name, 'Ungrouped')->setIsPublic($isPublic));
        }
        $entityManager->flush();

        $repository = static::getContainer()->get(ChapterRepository::class);
        $logger = new DebugStack();
        $entityManager->getConnection()->getConfiguration()->setSQLLogger($logger);
        foreach ([true, false] as $isPublic) {
            $logger->queries = [];
            $groups = $repository->findGroupedByIsPublic($isPublic, [$first, $second, $empty]);
            $this->assertCount(2, $logger->queries);
            $query = reset($logger->queries);
            $plan = $entityManager->getConnection()->executeQuery(
                'EXPLAIN QUERY PLAN ' . $query['sql'],
                $query['params']
            )->fetchAllAssociative();
            $this->assertStringContainsString('IDX_CHAPTER_GROUP_VISIBILITY', json_encode($plan));
            $this->assertCount(2, $groups);
            $names = array_map(function (Chapter $chapter) {
                return $chapter->getDisplayName();
            }, $groups[$first->getId()]);
            $expected = [];
            for ($i = 17; $i >= 3; $i--) {
                $expected[] = ($isPublic ? 'Public ' : 'Private ') . sprintf('%02d', $i);
            }
            $this->assertSame($expected, $names);
            $this->assertCount(1, $groups[$second->getId()]);
            $this->assertSame(
                $isPublic ? 'Second public' : 'Second private',
                $groups[$second->getId()][0]->getDisplayName()
            );
        }
        $entityManager->getConnection()->getConfiguration()->setSQLLogger(null);
    }

    public function testGroupedChapterQueriesAreChunked()
    {
        static::createClient();
        $entityManager = $this->createSchema();
        $groups = [];
        for ($i = 0; $i < 81; $i++) {
            $group = (new ChapterGroup())->setName('Group ' . $i);
            $groups[] = $group;
            $entityManager->persist($group);
            for ($j = 0; $j < 10; $j++) {
                $entityManager->persist(
                    $this->createChapter('chapter-' . $i . '-' . $j, 'Chapter ' . $j)
                        ->setChapterGroup($group)->setIsPublic(true)
                );
            }
        }
        $entityManager->flush();

        $repository = static::getContainer()->get(ChapterRepository::class);
        $logger = new DebugStack();
        $entityManager->getConnection()->getConfiguration()->setSQLLogger($logger);
        $result = $repository->findGroupedByIsPublic(true, $groups);
        $this->assertCount(4, $logger->queries);
        $this->assertCount(81, $result);
        foreach ($groups as $group) {
            $this->assertCount(10, $result[$group->getId()]);
        }
        $logger->queries = [];
        $this->assertSame([], $repository->findGroupedByIsPublic(true, []));
        $this->assertCount(0, $logger->queries);
        $entityManager->getConnection()->getConfiguration()->setSQLLogger(null);
    }

    public function testGroupedChapterHydrationRechecksVisibility()
    {
        static::createClient();
        $entityManager = $this->createSchema();
        $group = (new ChapterGroup())->setName('Group');
        $chapter = $this->createChapter('chapter', 'Chapter')->setChapterGroup($group)->setIsPublic(true);
        $entityManager->persist($group);
        $entityManager->persist($chapter);
        $entityManager->flush();

        $connection = $entityManager->getConnection();
        $repository = static::getContainer()->get(ChapterRepository::class);
        $logger = new class($connection, $chapter->getId()) extends DebugStack {
            private $connection;
            private $chapterId;
            private $selected = false;
            public $changed = false;

            public function __construct($connection, $chapterId)
            {
                $this->connection = $connection;
                $this->chapterId = $chapterId;
            }

            public function startQuery($sql, ?array $params = null, ?array $types = null)
            {
                if (!$this->selected && strpos($sql, 'SELECT id FROM (SELECT id FROM chapter') === 0) {
                    $this->selected = true;
                } elseif ($this->selected && !$this->changed && stripos($sql, 'SELECT ') === 0) {
                    $this->changed = true;
                    $this->connection->getConfiguration()->setSQLLogger(null);
                    $this->connection->executeStatement(
                        'UPDATE chapter SET is_public = 0 WHERE id = ?',
                        [$this->chapterId]
                    );
                    $this->connection->getConfiguration()->setSQLLogger($this);
                }
                parent::startQuery($sql, $params, $types);
            }
        };
        $connection->getConfiguration()->setSQLLogger($logger);
        $this->assertSame([], $repository->findGroupedByIsPublic(true, [$group]));
        $this->assertTrue($logger->changed);
        $connection->getConfiguration()->setSQLLogger(null);
    }

    public function testGroupOrderCanBeChangedAndPersistsOnTheHomepage()
    {
        $client = static::createClient();
        $client->disableReboot();
        $entityManager = $this->createSchema();
        $client->loginUser($this->getAuthor());
        $first = (new ChapterGroup())->setName('First')->setPosition(1);
        $second = (new ChapterGroup())->setName('Second')->setPosition(2);
        foreach ([$first, $second] as $group) {
            $entityManager->persist($group);
            $chapter = $this->createChapter(strtolower($group->getName()), $group->getName() . ' chapter');
            $chapter->setChapterGroup($group);
            $entityManager->persist($chapter);
        }
        $entityManager->flush();
        $secondId = $second->getId();
        $crawler = $client->request('GET', '/groups');
        $this->assertSame(1, $crawler->filter('form[action$="/move/up"] button[disabled]')->count());
        $this->assertSame(1, $crawler->filter('form[action$="/move/down"] button[disabled]')->count());
        $connection = $entityManager->getConnection();
        $logger = new class($connection) extends DebugStack {
            private $connection;
            public $transactionLevels = [];

            public function __construct($connection)
            {
                $this->connection = $connection;
            }

            public function startQuery($sql, ?array $params = null, ?array $types = null)
            {
                parent::startQuery($sql, $params, $types);
                $this->transactionLevels[$this->currentQuery] = $this->connection->getTransactionNestingLevel();
            }
        };
        $connection->getConfiguration()->setSQLLogger($logger);
        $client->submit($crawler->filter('form[action="/groups/' . $secondId . '/move/up"]')->form());
        $this->assertTrue($client->getResponse()->isRedirect('/groups'));
        $orderingQueries = [];
        foreach ($logger->queries as $number => $query) {
            if (preg_match('/^(UPDATE chapter_group SET position|SELECT .* FROM chapter_group )/i', $query['sql'])) {
                $orderingQueries[] = [$query['sql'], $logger->transactionLevels[$number]];
            }
        }
        $this->assertGreaterThanOrEqual(3, count($orderingQueries));
        $this->assertSame('UPDATE chapter_group SET position = position', $orderingQueries[0][0]);
        $this->assertStringStartsWith('SELECT ', $orderingQueries[1][0]);
        foreach ($orderingQueries as $query) {
            $this->assertGreaterThan(0, $query[1]);
        }
        $this->assertSame(0, $connection->getTransactionNestingLevel());
        $connection->getConfiguration()->setSQLLogger(null);
        $entityManager->clear();

        $crawler = $client->request('GET', '/');
        $this->assertSame(['Second', 'First'], $crawler->filter('h3')->each(function ($node) {
            return $node->text();
        }));

        $crawler = $client->request('GET', '/groups');
        $client->submit($crawler->filter('form[action="/groups/' . $secondId . '/move/down"]')->form());
        $crawler = $client->request('GET', '/groups');
        $this->assertSame(['First', 'Second'], $crawler->filter('.chapter-groups__name')->each(function ($node) {
            return $node->text();
        }));
    }

    public function testGroupReorderingRequiresAuthenticationAndCsrfToken()
    {
        $client = static::createClient();
        $client->disableReboot();
        $entityManager = $this->createSchema();
        $group = (new ChapterGroup())->setName('First')->setPosition(1);
        $entityManager->persist($group);
        $entityManager->flush();

        $client->request('POST', '/groups/' . $group->getId() . '/move/down');
        $this->assertNotSame(200, $client->getResponse()->getStatusCode());
        $client->loginUser($this->getAuthor());
        $client->request('POST', '/groups/' . $group->getId() . '/move/down', ['_token' => 'invalid']);
        $this->assertSame(403, $client->getResponse()->getStatusCode());
        $this->assertSame(0, $entityManager->getConnection()->getTransactionNestingLevel());
    }

    public function testMainDoesNotExposePrivateGroupedChapters()
    {
        $client = static::createClient();
        $client->disableReboot();
        $entityManager = $this->createSchema();
        $group = (new ChapterGroup())->setName('Public group');
        $entityManager->persist($group);
        $publicChapter = $this->createChapter('public', 'Public chapter');
        $publicChapter->setChapterGroup($group)->setIsPublic(true);
        $privateChapter = $this->createChapter('private', 'Private chapter');
        $privateChapter->setChapterGroup($group);
        $entityManager->persist($publicChapter);
        $entityManager->persist($privateChapter);
        $entityManager->flush();

        $crawler = $client->request('GET', '/');
        $pageText = $crawler->filter('body')->text();

        $this->assertStringContainsString('Public group', $pageText);
        $this->assertStringContainsString('Public chapter', $pageText);
        $this->assertStringNotContainsString('Private chapter', $pageText);
    }

    private function createSchema(): EntityManagerInterface
    {
        $entityManager = static::getContainer()->get('doctrine')->getManager();
        $entityManager->getConnection()->executeStatement('PRAGMA foreign_keys = ON');
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        (new SchemaTool($entityManager))->createSchema($metadata);

        return $entityManager;
    }

    private function getAuthor()
    {
        return static::getContainer()->get('security.user.provider.concrete.in_memory')->loadUserByIdentifier('neko');
    }

    private function createChapter(string $folder, string $displayName): Chapter
    {
        return (new Chapter())
            ->setFolder($folder)
            ->setCreateDate(new DateTime())
            ->setDisplayName($displayName)
            ->setIsDeleted(false)
            ->setIsHorizontal(false)
            ->setIsPublic(false);
    }
}
