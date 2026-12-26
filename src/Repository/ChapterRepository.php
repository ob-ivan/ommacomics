<?php
namespace App\Repository;

use App\Entity\Chapter;
use App\Entity\ChapterGroup;
use Doctrine\ORM\EntityManagerInterface;

class ChapterRepository
{
    private $repository;
    private $entityManager;

    public function __construct(EntityManagerInterface $entityManager)
    {
        $this->entityManager = $entityManager;
        $this->repository = $entityManager->getRepository(Chapter::class);
    }

    /**
     * Return all soft-deleted chapters.
     *
     * @return Chapter[] Returns an array of Chapter objects
     */
    public function findByIsDeleted()
    {
        return $this->repository->createQueryBuilder('c')
            ->andWhere('c.isDeleted = true')
            ->orderBy('c.id', 'DESC')
            ->setMaxResults(10)
            ->getQuery()
            ->getResult()
        ;
    }

    /**
     * Return the number of soft-deleted chapters.
     *
     * @return int Returns the count of soft-deleted chapters
     */
    public function getCountIsDeleted()
    {
        $queryBuilder = $this->repository->createQueryBuilder('c');
        return $queryBuilder
            ->select($queryBuilder->expr()->count('c.id'))
            ->andWhere('c.isDeleted = true')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Return all public chapters or all private chapters.
     *
     * @param bool $isPublic Whether to return public chapters or private
     * @return Chapter[] Returns an array of Chapter objects
     */
    public function findByIsPublic(bool $isPublic)
    {
        return $this->repository->createQueryBuilder('c')
            ->andWhere('c.isPublic = :isPublic')
            ->andWhere('c.isDeleted = false')
            ->setParameter('isPublic', $isPublic)
            ->orderBy('c.id', 'DESC')
            ->setMaxResults(15)
            ->getQuery()
            ->getResult()
        ;
    }

    /**
     * Return the fifteen newest non-deleted chapters per group with the requested visibility.
     *
     * @param ChapterGroup[] $groups
     * @return Chapter[][] Chapters indexed by group ID
     */
    public function findGroupedByIsPublic(bool $isPublic, array $groups)
    {
        $groupedChapters = [];
        foreach (array_chunk($groups, 80) as $batch) {
            $queries = [];
            $parameters = [];
            foreach ($batch as $i => $group) {
                $queries[] = 'SELECT id FROM (SELECT id FROM chapter ' .
                    'WHERE group_id = ? AND is_public = ? AND is_deleted = 0 ORDER BY id DESC LIMIT 15) AS group_' . $i;
                $parameters[] = $group->getId();
                $parameters[] = (int) $isPublic;
            }
            $ids = $this->entityManager->getConnection()->executeQuery(
                implode(' UNION ALL ', $queries),
                $parameters
            )->fetchFirstColumn();
            if (!$ids) {
                continue;
            }
            $chapters = $this->repository->createQueryBuilder('c')
                ->where('c.id IN (:ids)')
                ->andWhere('c.chapterGroup IN (:groups)')
                ->andWhere('c.isPublic = :isPublic')
                ->andWhere('c.isDeleted = false')
                ->setParameter('ids', $ids)
                ->setParameter('groups', $batch)
                ->setParameter('isPublic', $isPublic)
                ->orderBy('c.id', 'DESC')
                ->getQuery()
                ->getResult();
            foreach ($chapters as $chapter) {
                $groupedChapters[$chapter->getChapterGroup()->getId()][] = $chapter;
            }
        }

        return $groupedChapters;
    }

    /**
     * Return the newest non-deleted chapters that do not belong to a group.
     *
     * @return Chapter[]
     */
    public function findUngroupedByIsPublic(bool $isPublic)
    {
        return $this->repository->createQueryBuilder('c')
            ->andWhere('c.chapterGroup IS NULL')
            ->andWhere('c.isPublic = :isPublic')
            ->andWhere('c.isDeleted = false')
            ->setParameter('isPublic', $isPublic)
            ->orderBy('c.id', 'DESC')
            ->setMaxResults(15)
            ->getQuery()
            ->getResult()
        ;
    }

    public function findOneByFolder($folder): ?Chapter
    {
        return $this->repository->createQueryBuilder('c')
            ->andWhere('c.folder = :folder')
            ->setParameter('folder', $folder)
            ->getQuery()
            ->getOneOrNullResult()
        ;
    }
}
