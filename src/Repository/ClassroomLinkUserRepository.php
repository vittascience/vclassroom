<?php

namespace Classroom\Repository;

use Doctrine\ORM\EntityRepository;
use Classroom\Entity\ActivityLinkClassroom;
use Classroom\Entity\ActivityLinkUser;
use Classroom\Entity\Classroom;
use Classroom\Entity\ClassroomLinkUser;
use Classroom\Entity\CourseLinkUser;
use User\Entity\User;
use User\Entity\ClassroomUser;
use User\Gar\GarIagEligibility;

class ClassroomLinkUserRepository extends EntityRepository
{
    /**
     * Returns lightweight stats for a classroom: student count and pending corrections count.
     * Used by get_by_user to avoid loading full student data at initial page load.
     */
    public function getClassroomStats($classroomId, $demoStudent)
    {
        $em = $this->getEntityManager();

        $studentCount = (int) $em->createQueryBuilder()
            ->select('COUNT(clu.user)')
            ->from(ClassroomLinkUser::class, 'clu')
            ->join('clu.user', 'u')
            ->where('clu.classroom = :classroomId')
            ->andWhere('clu.rights = 0')
            ->andWhere('u.pseudo != :demoStudent')
            ->setParameter('classroomId', $classroomId)
            ->setParameter('demoStudent', $demoStudent)
            ->getQuery()
            ->getSingleScalarResult();

        $activitiesCount = (int) $em->createQueryBuilder()
            ->select('COUNT(alc.id)')
            ->from(ActivityLinkClassroom::class, 'alc')
            ->where('alc.classroom = :classroomId')
            ->setParameter('classroomId', $classroomId)
            ->getQuery()
            ->getSingleScalarResult();

        if ($studentCount === 0) {
            return ['studentCount' => 0, 'pendingCorrections' => 0, 'activitiesCount' => $activitiesCount];
        }

        $pendingCorrections = (int) $em->createQueryBuilder()
            ->select('COUNT(alu.id)')
            ->from(ActivityLinkUser::class, 'alu')
            ->join(ClassroomLinkUser::class, 'clu', 'ON', 'clu.user = alu.user')
            ->join('clu.user', 'u')
            ->where('clu.classroom = :classroomId')
            ->andWhere('clu.rights = 0')
            ->andWhere('alu.correction = 1')
            ->andWhere('u.pseudo != :demoStudent')
            ->setParameter('classroomId', $classroomId)
            ->setParameter('demoStudent', $demoStudent)
            ->getQuery()
            ->getSingleScalarResult();

        return [
            'studentCount'       => $studentCount,
            'pendingCorrections' => $pendingCorrections,
            'activitiesCount'    => $activitiesCount,
        ];
    }

    public function getAllStudentsInClassroom($classroom, $rights, $demoStudent=null)
    {
        $students = $this->getStudentsOrdered($classroom, $rights, $demoStudent);

        // Collect non-null student IDs in a single pass
        $studentIds = [];
        foreach ($students as $student) {
            if ($student !== null) {
                $studentIds[] = $student->getUser()->getId();
            }
        }

        if (empty($studentIds)) {
            return [];
        }

        // Batch query: fetch all activities for all students at once (replaces N individual queries).
        $allActivities = $this->getEntityManager()
            ->createQueryBuilder()
            ->select('alu')
            ->from(ActivityLinkUser::class, 'alu')
            ->where('alu.user IN (:userIds)')
            ->setParameter('userIds', $studentIds)
            ->getQuery()
            ->getResult();

        // Batch query: fetch all course links for all students at once (replaces N individual queries).
        $allCourses = $this->getEntityManager()
            ->createQueryBuilder()
            ->select('clu')
            ->from(CourseLinkUser::class, 'clu')
            ->where('clu.user IN (:userIds)')
            ->setParameter('userIds', $studentIds)
            ->getQuery()
            ->getResult();

        // Serialize and group by userId for fast O(1) distribution
        $activitiesByUser = [];
        foreach ($allActivities as $alu) {
            $activitiesByUser[$alu->getUser()->getId()][] = $alu->jsonSerialize();
        }
        $coursesByUser = [];
        foreach ($allCourses as $clu) {
            $coursesByUser[$clu->getUser()->getId()][] = $clu->jsonSerialize();
        }

        // Batch query: fetch the GAR classroom-user record (garMs4) for all students at once.
        $allGarUsers = $this->getEntityManager()
            ->getRepository(ClassroomUser::class)
            ->findBy(['id' => $studentIds]);

        $iagEligibleByUser = [];
        foreach ($allGarUsers as $garUser) {
            $iagEligibleByUser[$garUser->getId()->getId()] = GarIagEligibility::isEligible($garUser->getGarMs4());
        }

        // Build the final students array, preserving the order from getStudentsOrdered()
        $arrayStudents = [];
        foreach ($students as $student) {
            if ($student === null) {
                continue;
            }
            $userId = $student->getUser()->getId();
            $arrayStudents[] = [
                'user'        => $student->getUser()->jsonSerialize(),
                'activities'  => $activitiesByUser[$userId] ?? [],
                'courses'     => $coursesByUser[$userId] ?? [],
                'pwd'         => $student->getUser()->getPassword(),
                'iagEligible' => $iagEligibleByUser[$userId] ?? false,
            ];
        }

        return $arrayStudents;
    }

    /**
     * Count all students (excluding demoStudent) across all classrooms of a given teacher.
     * Single query, no entity hydration — returns a scalar int.
     */
    public function countStudentsForTeacher(int $teacherId, string $demoStudent): int
    {
        return (int) $this->getEntityManager()
            ->createQueryBuilder()
            ->select('COUNT(student_clu.user)')
            ->from(ClassroomLinkUser::class, 'teacher_clu')
            ->innerJoin(
                ClassroomLinkUser::class, 'student_clu', 'ON',
                'student_clu.classroom = teacher_clu.classroom AND student_clu.rights = 0'
            )
            ->innerJoin(User::class, 'u', 'ON', 'student_clu.user = u.id')
            ->where('teacher_clu.user = :teacherId')
            ->andWhere('teacher_clu.rights = 2')
            ->andWhere('u.pseudo != :demoStudent')
            ->setParameter('teacherId', $teacherId)
            ->setParameter('demoStudent', $demoStudent)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function getDemoStudentWithWrongPseudo($pseudo)
    {
       return $this->getEntityManager()
            ->createQueryBuilder()
            ->select('u')
            ->from(User::class,'u')
            ->where('u.firstname = :firstname')
            ->andWhere('u.surname = :surname')
            ->andWhere('u.pseudo != :name')
            ->setParameter('firstname', 'élève')
            ->setParameter('surname', 'modèl')
            ->setParameter('name', $pseudo)
            ->getQuery()
            ->getResult();
    }


    public function getStudentsOrdered($classroomId, $rights, $demoStudent)
    {
        // Single query replacing the original 2 queries: fetch all students with their User data
        // in one shot (fetch join on 'u' populates the Doctrine identity map, preventing N lazy loads later).
        $allStudents = $this->getEntityManager()
            ->createQueryBuilder()
            ->select('clu', 'u')
            ->from(ClassroomLinkUser::class, 'clu')
            ->join('clu.user', 'u')
            ->where('clu.rights = :rights')
            ->andWhere('clu.classroom = :classroom')
            ->setParameter('rights', $rights)
            ->setParameter('classroom', $classroomId)
            ->orderBy('u.pseudo', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        // Separate demoStudent from the rest in PHP (avoids a second SQL query)
        $demo   = null;
        $others = [];
        foreach ($allStudents as $student) {
            $user = $student->getUser();
            if (
                $user->getPseudo()    === $demoStudent &&
                $user->getFirstname() === 'élève' &&
                $user->getSurname()   === 'modèl'
            ) {
                $demo = $student;
            } else {
                $others[] = $student;
            }
        }

        // Prepend demoStudent (null if classroom has no demo student)
        array_unshift($others, $demo);

        return $others;
    }

    public function getTeacherClassrooms($teacherId,$uai){
        $classrooms = $this->getEntityManager()
                                ->createQueryBuilder()
                                ->select('c.name')
                                ->from(Classroom::class,'c')
                                ->leftJoin(ClassroomLinkUser::class,'clu','ON','c.id = clu.classroom')
                                ->where('clu.user = :teacherId')
                                ->andWhere('c.uai = :uai')
                                ->setParameter('teacherId', $teacherId)
                                ->setParameter('uai', $uai)
                                ->getQuery()
                                ->getResult();
        return  $classrooms;
    }

    public function getTeacherClassroomBy($teacherId,$classroomName,$uai,$classroomCode){
        $classroom = $this->getEntityManager()
                            ->createQueryBuilder()
                            ->select('c')
                            ->from(Classroom::class,'c')
                            ->leftJoin(ClassroomLinkUser::class,'clu','ON','c.id = clu.classroom')
                            ->where('clu.user = :teacherId')
                            ->andWhere('c.name = :classroomName')
                            ->andWhere('c.uai = :uai')
                            ->andWhere('c.garCode = :classroomCode')
                            ->setParameter('teacherId', $teacherId)
                            ->setParameter('classroomName', $classroomName)
                            ->setParameter('uai', $uai)
                            ->setParameter('classroomCode', $classroomCode)
                            ->getQuery()
                            ->getResult();
        return $classroom;
    }

    public function getStudentAndClassroomByIds($studentId,$classroomId){
        $studentClassrooms = $this->getEntityManager()
                                ->createQueryBuilder()
                                ->select('clu')
                                ->from(ClassroomLinkUser::class,'clu')
                                ->leftJoin(User::class,'u','ON','u.id = clu.user')
                                ->Join(Classroom::class,'c','ON','c.id = clu.classroom')
                                ->where('c.id = :classroomId')
                                ->andWhere('u.id = :studentId')
                                ->setParameter('classroomId', $classroomId)
                                ->setParameter('studentId', $studentId)
                                ->getQuery()
                                ->getOneOrNullResult();
        return $studentClassrooms;
    }

    public function getStudentClassroomsAndRelatedTeacher($classroomName,$uai){
        $studentClassroomsAndRelatedTeacher = $this->getEntityManager()
                                                    ->createQueryBuilder()
                                                    ->select('c.id,c.name,c.groupe,c.link,u.pseudo AS teacher,clu.rights')
                                                    ->from(Classroom::class,'c')
                                                    ->Join(ClassroomLinkUser::class,'clu','ON','c.id = clu.classroom')
                                                    ->join(User::class,'u','ON','u.id = clu.user')
                                                    ->where('c.name = :classroomName')
                                                    ->andWhere('c.uai = :uai')
                                                    ->andWhere('clu.rights = :rights')
                                                    ->setParameter('classroomName', $classroomName)
                                                    ->setParameter('uai', $uai)
                                                    ->setParameter('rights', 2)
                                                    ->getQuery()
                                                    ->getResult();
        return $studentClassroomsAndRelatedTeacher;
    }


    public function getAllDemoStudent($demoStudent) {
        return $this->getEntityManager()
            ->createQueryBuilder()
            ->select('u')
            ->from(User::class,'u')
            ->where('u.firstname = :firstname')
            ->andWhere('u.surname = :surname')
            ->andWhere('u.pseudo = :demoStudent')
            ->setParameter('demoStudent', $demoStudent)
            ->setParameter('firstname', 'élève')
            ->setParameter('surname', 'modèl')
            ->getQuery()
            ->getResult();
    }

    /** Élèves distincts inscrits dans au moins une classe (lien de droits 0). */
    public function countDistinctStudents(): int
    {
        return (int) $this->createQueryBuilder('l')
            ->select('COUNT(DISTINCT IDENTITY(l.user))')
            ->where('l.rights = 0')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /** @return int[] élèves sans compte classique des classes dont le compte est le seul enseignant */
    public function soleTeacherStudentIds(int $teacherId): array
    {
        return array_map('intval', $this->getEntityManager()->getConnection()->fetchFirstColumn(
            "SELECT DISTINCT s.id_user
                FROM classroom_users_link_classrooms t
                JOIN classroom_users_link_classrooms s ON s.id_classroom = t.id_classroom AND s.rights = 0
                WHERE t.id_user = ? AND t.rights = 2
                    AND NOT EXISTS (SELECT 1 FROM classroom_users_link_classrooms o WHERE o.id_classroom = t.id_classroom AND o.rights = 2 AND o.id_user <> t.id_user)
                    AND NOT EXISTS (SELECT 1 FROM user_regulars r WHERE r.id = s.id_user)",
            [$teacherId]
        ));
    }

    /** Supprime les classes dont le compte est le seul enseignant ; leurs liens suivent par cascade. */
    public function deleteClassroomsOfSoleTeacher(int $teacherId): int
    {
        return (int) $this->getEntityManager()->getConnection()->executeStatement(
            "DELETE c FROM classrooms c JOIN classroom_users_link_classrooms t ON t.id_classroom = c.id
                WHERE t.id_user = ? AND t.rights = 2
                    AND NOT EXISTS (SELECT 1 FROM classroom_users_link_classrooms o WHERE o.id_classroom = c.id AND o.rights = 2 AND o.id_user <> t.id_user)",
            [$teacherId]
        );
    }
}
