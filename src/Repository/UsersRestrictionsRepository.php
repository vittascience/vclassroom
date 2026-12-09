<?php

namespace Classroom\Repository;

use Doctrine\ORM\EntityRepository;


class UsersRestrictionsRepository extends EntityRepository
{
    /** Fin la plus tardive des droits Premium individuels du compte, « AAAA-MM-JJ HH:MM:SS ». */
    public function latestEndOfUser(int $userId): ?string
    {
        $end = $this->createQueryBuilder('r')
            ->select('MAX(r.dateEnd)')
            ->where('r.user = :user')
            ->setParameter('user', $userId)
            ->getQuery()
            ->getSingleScalarResult();
        return $end === null || $end === '' ? null : (string) $end;
    }
}
