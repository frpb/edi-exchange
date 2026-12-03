<?php

namespace App\Repository;

use App\Entity\EdiConnection;
use App\Entity\TransferLog;
use App\Enum\Direction;
use App\Enum\TransferStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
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
    public function findLatest(?EdiConnection $connection = null, int $limit = 100, ?TransferStatus $status = null, ?Direction $direction = null, ?string $search = null): array
    {
        $qb = $this->createQueryBuilder('l')
            ->addSelect('c')
            ->join('l.connection', 'c')
            ->orderBy('l.createdAt', 'DESC')
            ->addOrderBy('l.id', 'DESC')
            ->setMaxResults($limit);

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

        return $qb->getQuery()->getResult();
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
