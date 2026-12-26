<?php
namespace App\Controller;

use App\Entity\Chapter;
use App\Entity\ChapterGroup;
use App\Form\ChapterGroupType;
use App\Form\EditType;
use App\Form\UploadType;
use App\Repository\ChapterRepository;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Routing\Annotation\Route;
use Twig\Markup;
use ZipArchive;

class ComicsController extends AbstractController
{
    /**
     * @Route("/", name="main")
     */
    public function main(ChapterRepository $chapterRepository, EntityManagerInterface $entityManager)
    {
        $groups = $entityManager->getRepository(ChapterGroup::class)->findBy([], ['position' => 'ASC', 'id' => 'ASC']);
        $publicChapterGroups = $this->getGroupedChapters($groups, $chapterRepository, true);
        $publicChapters = $chapterRepository->findUngroupedByIsPublic(true);
        $privateChapters = [];
        $privateChapterGroups = [];
        $recycleBinCount = null;
        if ($this->isGranted('ROLE_AUTHOR')) {
            $privateChapterGroups = $this->getGroupedChapters($groups, $chapterRepository, false);
            $privateChapters = $chapterRepository->findUngroupedByIsPublic(false);
            $recycleBinCount = $chapterRepository->getCountIsDeleted();
        }
        return $this->render(
            'comics/main.html.twig',
            [
                'publicChapters' => $publicChapters,
                'publicChapterGroups' => $publicChapterGroups,
                'privateChapters' => $privateChapters,
                'privateChapterGroups' => $privateChapterGroups,
                'recycleBinCount' => $recycleBinCount,
            ]
        );
    }

    /**
     * @Route("/groups/new", name="group_create")
     */
    public function createGroup(EntityManagerInterface $entityManager, Request $request)
    {
        $this->denyAccessUnlessGranted(
            'ROLE_AUTHOR',
            null,
            'Creating a chapter group is only available for authors'
        );
        $group = new ChapterGroup();
        $form = $this->createForm(ChapterGroupType::class, $group);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $lastPosition = $entityManager->getRepository(ChapterGroup::class)->createQueryBuilder('g')
                ->select('MAX(g.position)')
                ->getQuery()
                ->getSingleScalarResult();
            $group->setPosition((int) $lastPosition + 1);
            $entityManager->persist($group);
            $entityManager->flush();
            $this->addFlash('info', 'Your chapter group was created.');

            return $this->redirect($this->generateUrl('main'));
        }

        return $this->render('comics/group.html.twig', [
            'form' => $form->createView(),
            'title' => 'Create a chapter group',
        ]);
    }

    /**
     * @Route("/groups", name="group_index")
     */
    public function listGroups(EntityManagerInterface $entityManager)
    {
        $this->denyAccessUnlessGranted(
            'ROLE_AUTHOR',
            null,
            'Managing chapter groups is only available for authors'
        );

        return $this->render('comics/groups.html.twig', [
            'groups' => $entityManager->getRepository(ChapterGroup::class)->findBy(
                [],
                ['position' => 'ASC', 'id' => 'ASC']
            ),
        ]);
    }

    /**
     * @Route("/groups/{id}/move/{direction}", name="group_move", methods={"POST"},
     *     requirements={"id"="\d+", "direction"="up|down"})
     */
    public function moveGroup($id, $direction, EntityManagerInterface $entityManager, Request $request)
    {
        $this->denyAccessUnlessGranted('ROLE_AUTHOR');
        $connection = $entityManager->getConnection();
        $connection->beginTransaction();
        try {
            // Acquire the same write lock for every move before reading the order.
            $connection->executeStatement('UPDATE chapter_group SET position = position');
            $groups = $entityManager->getRepository(ChapterGroup::class)->findBy(
                [],
                ['position' => 'ASC', 'id' => 'ASC']
            );
            $index = null;
            foreach ($groups as $i => $group) {
                if ($group->getId() === (int) $id) {
                    $index = $i;
                    break;
                }
            }
            if ($index === null) {
                throw $this->createNotFoundException('Unknown chapter group');
            }
            if (!$this->isCsrfTokenValid('move-group' . $id, $request->request->get('_token'))) {
                throw $this->createAccessDeniedException('Invalid CSRF token');
            }
            $otherIndex = $index + ($direction === 'up' ? -1 : 1);
            if (isset($groups[$otherIndex])) {
                $group = $groups[$index];
                $groups[$index] = $groups[$otherIndex];
                $groups[$otherIndex] = $group;
                foreach ($groups as $i => $group) {
                    $group->setPosition($i + 1);
                }
                $entityManager->flush();
            }
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }

        return $this->redirect($this->generateUrl('group_index'));
    }

    /**
     * @Route("/groups/{id}/edit", name="group_edit", requirements={"id"="\d+"})
     */
    public function editGroup($id, EntityManagerInterface $entityManager, Request $request)
    {
        $this->denyAccessUnlessGranted(
            'ROLE_AUTHOR',
            null,
            'Managing chapter groups is only available for authors'
        );
        $group = $entityManager->getRepository(ChapterGroup::class)->find($id);
        if (!$group) {
            throw $this->createNotFoundException('Unknown chapter group');
        }

        $form = $this->createForm(ChapterGroupType::class, $group);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $entityManager->flush();
            $this->addFlash('info', 'Your chapter group was updated.');

            return $this->redirect($this->generateUrl('group_index'));
        }

        return $this->render('comics/group.html.twig', [
            'form' => $form->createView(),
            'title' => 'Edit chapter group',
        ]);
    }

    /**
     * @Route("/groups/{id}/delete", name="group_delete", methods={"POST"}, requirements={"id"="\d+"})
     */
    public function deleteGroup($id, EntityManagerInterface $entityManager, Request $request)
    {
        $this->denyAccessUnlessGranted(
            'ROLE_AUTHOR',
            null,
            'Managing chapter groups is only available for authors'
        );
        $group = $entityManager->getRepository(ChapterGroup::class)->find($id);
        if (!$group) {
            throw $this->createNotFoundException('Unknown chapter group');
        }
        if (!$this->isCsrfTokenValid('delete-group' . $group->getId(), $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token');
        }

        $entityManager->remove($group);
        $entityManager->flush();
        $this->addFlash('info', 'Your chapter group was deleted.');

        return $this->redirect($this->generateUrl('group_index'));
    }

    /**
     * @Route("/upload", name="upload")
     */
    public function upload(EntityManagerInterface $entityManager, Request $request)
    {
        $this->denyAccessUnlessGranted(
            'ROLE_AUTHOR',
            null,
            'Uploading a chapter is only available for authors'
        );
        $form = $this->createForm(UploadType::class);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();

            /** @var UploadedFile[] $files */
            $files = $data['files'];
            $folderName = $this->generateUniqueFileName();
            $chapterFolderAbsolutePath = $this->getChapterFolderAbsolutePath($folderName);
            foreach ($files as $file) {
                $this->unzip($file, $chapterFolderAbsolutePath);
            }

            $chapter = new Chapter();
            $chapter->setCreateDate(new DateTime());
            $chapter->setDisplayName($data['displayName'] ?: $folderName);
            $chapter->setFolder($folderName);
            $chapter->setIsDeleted(false);
            $chapter->setIsHorizontal($data['isHorizontal']);
            $chapter->setIsPublic($data['isPublic']);
            $chapter->setChapterGroup($data['chapterGroup']);

            $entityManager->persist($chapter);
            $entityManager->flush();
            return $this->redirect($this->generateUrl('read', [
                'folder' => $folderName,
            ]));
        }

        return $this->render('comics/upload.html.twig', [
            'form' => $form->createView(),
        ]);
    }

    /**
     * @Route("/read/{folder}", name="read")
     */
    public function read($folder, ChapterRepository $chapterRepository)
    {
        $chapter = $chapterRepository->findOneByFolder($folder);
        if (!$chapter || $chapter->getIsDeleted()) {
            return $this->renderUnknownChapterError($folder);
        }
        if (!$chapter->getIsPublic()) {
            $this->denyAccessUnlessGranted(
                'ROLE_AUTHOR',
                null,
                'You are not allowed to read this chapter'
            );
        }
        $files = $this->getFolderFiles($folder);
        if (!$files) {
            return $this->render('comics/error.html.twig', [
                'message' => 'Folder not found for chapter ' . $folder,
            ]);
        }
        return $this->render('comics/read.html.twig', [
            'chapter' => $chapter,
            'folder' => $folder,
            'files' => $files,
        ]);
    }

    /**
     * @Route("/edit/{folder}", name="edit")
     */
    public function edit(
        $folder,
        EntityManagerInterface $entityManager,
        Request $request,
        SessionInterface $session,
        ChapterRepository $chapterRepository
    ) {
        $this->denyAccessUnlessGranted(
            'ROLE_AUTHOR',
            null,
            'Editing a chapter is only available for authors'
        );
        $chapter = $chapterRepository->findOneByFolder($folder);
        if (!$chapter) {
            return $this->renderUnknownChapterError($folder);
        }
        $form = $this->createForm(EditType::class, $chapter);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $action = $form->getClickedButton()->getName();

            switch ($action) {
                case 'save':
                    $entityManager->persist($chapter);
                    $entityManager->flush();
                    $this->addFlash('info', 'Your changes were saved.');
                    break;
                case 'delete':
                    $this->performDeleteAction($session, $entityManager, $chapter);
                    break;
                case 'restore':
                    $this->performRestoreAction($entityManager, $chapter);
                    break;
                default:
                    break;
            }

            return $this->redirect($this->generateUrl('edit', [
                'folder' => $folder,
            ]));
        }

        if (!$chapter->getIsDeleted()) {
            $files = $this->getFolderFiles($folder);
            if (!$files) {
                return $this->render('comics/error.html.twig', [
                    'message' => 'Folder not found for chapter ' . $folder,
                ]);
            }
            $file = reset($files);
        } else {
            $file = null;
        }

        return $this->render('comics/edit.html.twig', [
            'chapter' => $chapter,
            'file' => $file,
            'folder' => $folder,
            'form' => $form->createView(),
        ]);
    }

    /**
     * @Route("/recycle-bin", name="recycle-bin")
     * @param ChapterRepository $chapterRepository
     * @return Response
     */
    public function recycleBin(ChapterRepository $chapterRepository)
    {
        $this->denyAccessUnlessGranted(
            'ROLE_AUTHOR',
            null,
            'The recycle bin is only available for authors'
        );
        $deletedChapters = $chapterRepository->findByIsDeleted();
        return $this->render(
            'comics/recycleBin.html.twig',
            [
                'deletedChapters' => $deletedChapters,
            ]
        );
    }

    /**
     * @Route("/restore/{folder}", name="restore")
     */
    public function restore($folder, EntityManagerInterface $entityManager, ChapterRepository $chapterRepository)
    {
        $this->denyAccessUnlessGranted(
            'ROLE_AUTHOR',
            null,
            'Restoring a chapter is only available for authors'
        );
        $chapter = $chapterRepository->findOneByFolder($folder);
        if (!$chapter) {
            return $this->renderUnknownChapterError($folder);
        }
        $this->performRestoreAction($entityManager, $chapter);
        return $this->redirect($this->generateUrl('edit', [
            'folder' => $folder,
        ]));
    }

    /**
     * @Route("/purge/{folder}", name="purge")
     */
    public function purge($folder, EntityManagerInterface $entityManager, ChapterRepository $chapterRepository)
    {
        $this->denyAccessUnlessGranted(
            'ROLE_AUTHOR',
            null,
            'Purging a chapter is only available for authors'
        );
        $chapter = $chapterRepository->findOneByFolder($folder);
        if (!$chapter) {
            return $this->renderUnknownChapterError($folder);
        }
        if (!$chapter->getIsDeleted()) {
            return $this->render('comics/error.html.twig', [
                'message' => 'Cannot purge a chapter that is not deleted!',
            ]);
        }
        $chapterName = $chapter->getDisplayName();
        $entityManager->remove($chapter);
        $entityManager->flush();
        $filesystem = new Filesystem();
        $filesystem->remove($this->getChapterFolderAbsolutePath($folder));
        $this->addFlash('info', 'You have purged the chapter "' . $chapterName . '".');
        return $this->redirect($this->generateUrl('main'));
    }

    private function generateUniqueFileName()
    {
        return date('Ymd-His-') . preg_replace('/\W/', '', base64_encode(random_bytes(6)));
    }

    /**
     * @param ChapterGroup[] $groups
     * @return array
     */
    private function getGroupedChapters(array $groups, ChapterRepository $chapterRepository, bool $isPublic): array
    {
        $groupedChapters = [];
        if (!$groups) {
            return $groupedChapters;
        }
        $chaptersByGroup = $chapterRepository->findGroupedByIsPublic($isPublic, $groups);
        foreach ($groups as $group) {
            $chapters = $chaptersByGroup[$group->getId()] ?? [];
            if ($chapters) {
                $groupedChapters[] = [
                    'group' => $group,
                    'chapters' => $chapters,
                ];
            }
        }

        return $groupedChapters;
    }

    /**
     * @param UploadedFile $file Zip archive or an image file.
     * @param string $destination
     * @return void
     */
    private function unzip(UploadedFile $file, string $destination)
    {
        $zip = new ZipArchive();
        $fileRealPath = $file->getRealPath();
        $openResult = $zip->open($fileRealPath);
        if ($openResult === ZipArchive::ER_NOZIP) {
            $subfile = new File($fileRealPath);
            $subfile->move($destination, $file->getClientOriginalName());
            return;
        }
        $zip->extractTo($destination);
        $zip->close();
        // Move files from subfolders to the top.
        $subfiles = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(
                $destination,
                FilesystemIterator::SKIP_DOTS | FilesystemIterator::CURRENT_AS_PATHNAME
            ),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($subfiles as $absPath) {
            if (is_dir($absPath)) {
                // Should be safe, as directories are walked last.
                rmdir($absPath);
                continue;
            }
            $subfile = new File($absPath);
            $subfile->move($destination);
        }
    }

    private function renderUnknownChapterError($folder)
    {
        return $this->render('comics/error.html.twig', [
            'message' => 'Unknown chapter ' . $folder,
        ]);
    }

    /**
     * @param string $folder
     * @return string[]|null
     */
    private function getFolderFiles(string $folder): ?array
    {
        $fullFolderPath = "{$this->getParameter('chapter_directory')}/{$folder}";
        if (!is_dir($fullFolderPath)) {
            return null;
        }
        $fileNames = array_filter(
            scandir($fullFolderPath),
            function ($fileName) use ($fullFolderPath) {
                return is_file("$fullFolderPath/$fileName");
            }
        );
        natsort($fileNames);
        return $fileNames;
    }

    private function getChapterFolderAbsolutePath(string $folderName): string
    {
        return $this->getParameter('chapter_directory') . '/' . $folderName;
    }

    /**
     * @param SessionInterface $session
     * @param EntityManagerInterface $entityManager
     * @param Chapter $chapter
     */
    private function performDeleteAction(
        SessionInterface $session,
        EntityManagerInterface $entityManager,
        Chapter $chapter
    ): void {
        $chapter->setIsDeleted(true);
        $entityManager->persist($chapter);
        $entityManager->flush();

        $message = new Markup(
            $this->renderView('comics/flash/delete.html.twig', ['chapter' => $chapter]),
            'UTF-8'
        );

        $session->getFlashBag()->add('info', $message);
    }

    /**
     * @param EntityManagerInterface $entityManager
     * @param Chapter $chapter
     */
    private function performRestoreAction(EntityManagerInterface $entityManager, Chapter $chapter): void
    {
        $chapter->setIsDeleted(false);
        $entityManager->persist($chapter);
        $entityManager->flush();
        $this->addFlash('info', 'You have restored the chapter "' . $chapter->getDisplayName() . '".');
    }
}
