<?php
namespace App\Tests\Controller;

use App\Entity\Chapter;
use App\Entity\ChapterGroup;
use App\Form\EditType;
use App\Form\UploadType;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Component\Security\Core\User\User;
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
        $client->loginUser(new User('neko', 'password', ['ROLE_AUTHOR']));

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
        $client->loginUser(new User('neko', 'password', ['ROLE_AUTHOR']));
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
        $this->assertSame('Prologue', $group->getName());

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
        $client->loginUser(new User('neko', 'password', ['ROLE_AUTHOR']));
        $group = (new ChapterGroup())->setName('Introduction');
        $chapter = $this->createChapter('chapter-folder', 'First chapter');
        $chapter->setChapterGroup($group);
        $entityManager->persist($group);
        $entityManager->persist($chapter);
        $entityManager->flush();

        $crawler = $client->request('GET', '/groups');
        $client->submit($crawler->filter('form')->form());

        $this->assertTrue($client->getResponse()->isRedirect('/groups'));
        $entityManager->clear();
        $this->assertNull($entityManager->getRepository(ChapterGroup::class)->find($group->getId()));
        $this->assertNull(
            $entityManager->getRepository(Chapter::class)->findOneBy(['folder' => 'chapter-folder'])->getChapterGroup()
        );
    }

    public function testMainShowsTenNewestChaptersPerGroupAndUngroupedChapters()
    {
        $client = static::createClient();
        $client->disableReboot();
        $entityManager = $this->createSchema();
        $client->loginUser(new User('neko', 'password', ['ROLE_AUTHOR']));
        $group = (new ChapterGroup())->setName('Introduction');
        $entityManager->persist($group);
        for ($i = 1; $i <= 11; $i++) {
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

        $this->assertContains('Introduction', $pageText);
        $this->assertContains('Grouped chapter 11', $pageText);
        $this->assertContains('Grouped chapter 02', $pageText);
        $this->assertNotContains('Grouped chapter 01', $pageText);
        $this->assertContains('Ungrouped chapter', $pageText);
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

        $this->assertContains('Public group', $pageText);
        $this->assertContains('Public chapter', $pageText);
        $this->assertNotContains('Private chapter', $pageText);
    }

    private function createSchema(): EntityManagerInterface
    {
        $entityManager = static::getContainer()->get('doctrine')->getManager();
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        (new SchemaTool($entityManager))->createSchema($metadata);

        return $entityManager;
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
