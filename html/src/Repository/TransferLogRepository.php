<?php

namespace App\Repository;

use App\Entity\EdiConnection;
use App\Entity\TransferLog;
use App\Enum\Direction;
use App\Enum\TransferStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<TransferLog>
 */
class TransferLogRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TransferLog::class);
    }

    /** @return TransferLog[] */
    public function findLatest(?EdiConnection $connection = null, int $limit = 100, ?TransferStatus $status = null, ?Direction $direction = null, ?string $search = null, ?\DateTimeImmutable $from = null, ?\DateTimeImmutable $until = null): array
    {
        $qb = $this->createQueryBuilder('l')
            ->addSelect('c')
            ->join('l.connection', 'c')
            ->orderBy('l.createdAt', 'DESC')
            ->addOrderBy('l.id', 'DESC')
            ->setMaxResults($limit);
        $this->applyFilter($qb, $connection, $status, $direction, $search, $from, $until);

        return $qb->getQuery()->getResult();
    }

    /** Anzahl der Einträge, die zum Filter passen (ohne Limit). */
    public function countMatching(?EdiConnection $connection = null, ?TransferStatus $status = null, ?Direction $direction = null, ?string $search = null, ?\DateTimeImmutable $from = null, ?\DateTimeImmutable $until = null): int
    {
        $qb = $this->createQueryBuilder('l')->select('COUNT(l.id)');
        $this->applyFilter($qb, $connection, $status, $direction, $search, $from, $until);

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /** Löscht alle Einträge, die zum Filter passen (ohne Filter: alle). Gibt die Anzahl zurück. */
    public function deleteMatching(?EdiConnection $connection = null, ?TransferStatus $status = null, ?Direction $direction = null, ?string $search = null, ?\DateTimeImmutable $from = null, ?\DateTimeImmutable $until = null): int
    {
        // DQL-DELETE kann keine Joins – daher über die IDs
        $qb = $this->createQueryBuilder('l')->select('l.id');
        $this->applyFilter($qb, $connection, $status, $direction, $search, $from, $until);
        $ids = array_column($qb->getQuery()->getScalarResult(), 'id');

        $deleted = 0;
        foreach (array_chunk($ids, 1000) as $chunk) {
            $deleted += $this->createQueryBuilder('l')
                ->delete()
                ->where('l.id IN (:ids)')
                ->setParameter('ids', $chunk)
                ->getQuery()
                ->execute();
        }

        return $deleted;
    }

    /**
     * @param ?\DateTimeImmutable $from  ab diesem Zeitpunkt (einschließlich)
     * @param ?\DateTimeImmutable $until bis vor diesen Zeitpunkt (ausschließlich)
     */
    private function applyFilter(QueryBuilder $qb, ?EdiConnection $connection, ?TransferStatus $status, ?Direction $direction, ?string $search, ?\DateTimeImmutable $from = null, ?\DateTimeImmutable $until = null): void
    {
        if (null !== $from) {
            $qb->andWhere('l.createdAt >= :from')->setParameter('from', $from);
        }
        if (null !== $until) {
            $qb->andWhere('l.createdAt < :until')->setParameter('until', $until);
        }
        if (null !== $connection) {
            $qb->andWhere('l.connection = :c')->setParameter('c', $connection);
        }
        if (null !== $status) {
            $qb->andWhere('l.status = :s')->setParameter('s', $status);
        }
        if (null !== $direction) {
            $qb->andWhere('l.direction = :d')->setParameter('d', $direction);
        }
        if (null !== $search && '' !== trim($search)) {
            $qb->andWhere('l.fileName LIKE :q OR l.message LIKE :q')
                ->setParameter('q', '%'.addcslashes(trim($search), '%_').'%');
        }
    }

    /**
     * Kennzahlen seit einem Zeitpunkt (nur Einträge mit Datei bzw. Fehler).
     *
     * @return array{inbound: int, outbound: int, errors: int}
     */
    public function statsSince(\DateTimeImmutable $since): array
    {
        $stats = ['inbound' => 0, 'outbound' => 0, 'errors' => 0];
        $stats['errors'] = (int) $this->createQueryBuilder('l')
            ->select('COUNT(l.id)')
            ->where('l.createdAt >= :since')
            ->andWhere('l.status = :err')
            ->setParameter('since', $since)
            ->setParameter('err', TransferStatus::Error)
            ->getQuery()
            ->getSingleScalarResult();

        // Übertragene Dateien separat zählen (ohne Hinweise wie "Verzeichnis angelegt")
        $files = $this->createQueryBuilder('l')
            ->select('l.direction AS direction', 'COUNT(l.id) AS n')
            ->where('l.createdAt >= :since')
            ->andWhere('l.status = :ok')
            ->andWhere('l.fileName IS NOT NULL')
            ->setParameter('since', $since)
            ->setParameter('ok', TransferStatus::Success)
            ->groupBy('l.direction')
            ->getQuery()
            ->getArrayResult();
        foreach ($files as $row) {
            $direction = $row['direction'] instanceof Direction ? $row['direction'] : Direction::tryFrom((string) $row['direction']);
            if (null !== $direction) {
                $stats[$direction->value] += (int) $row['n'];
            }
        }

        return $stats;
    }

    public function purgeOlderThan(\DateTimeImmutable $before): int
    {
        return $this->createQueryBuilder('l')
            ->delete()
            ->where('l.createdAt < :before')
            ->setParameter('before', $before)
            ->getQuery()
            ->execute();
    }
}
