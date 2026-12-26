<?php
namespace App\Repository;

use App\Entity\Chapter;
use Doctrine\ORM\EntityManagerInterface;

class ChapterRepository
{
    private $repository;

    public function __construct(EntityManagerInterface $entityManager)
    {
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
     * Return the ten newest non-deleted chapters per group with the requested visibility.
     *
     * @return Chapter[][] Chapters indexed by group ID
     */
    public function findGroupedByIsPublic(bool $isPublic)
    {
        $newerChapters = $this->repository->createQueryBuilder('newer')
            ->select('COUNT(newer.id)')
            ->where('IDENTITY(newer.chapterGroup) = IDENTITY(c.chapterGroup)')
            ->andWhere('newer.isPublic = c.isPublic')
            ->andWhere('newer.isDeleted = false')
            ->andWhere('newer.id > c.id');

        $chapters = $this->repository->createQueryBuilder('c')
            ->andWhere('c.chapterGroup IS NOT NULL')
            ->andWhere('c.isPublic = :isPublic')
            ->andWhere('c.isDeleted = false')
            ->andWhere('(' . $newerChapters->getDQL() . ') < 10')
            ->setParameter('isPublic', $isPublic)
            ->orderBy('c.id', 'DESC')
            ->getQuery()
            ->getResult();

        $groupedChapters = [];
        foreach ($chapters as $chapter) {
            $groupedChapters[$chapter->getChapterGroup()->getId()][] = $chapter;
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
