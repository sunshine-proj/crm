<?php

namespace App\Service\Construction;

use App\Entity\Project;
use App\Entity\User;
use App\Repository\ProjectRepository;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

/**
 * Who may run a construction site: site managers (ROLE_SITE_MANAGER, inherited by administrators) on every project
 * and the project manager on their own projects. They keep the site diary and verify subcontractor claims.
 */
final class SiteAccess
{
    public function __construct(
        private readonly RoleHierarchyInterface $roleHierarchy,
        private readonly ProjectRepository $projects,
    ) {
    }

    public function isSiteManager(User $user): bool
    {
        return in_array('ROLE_SITE_MANAGER', $this->roleHierarchy->getReachableRoleNames($user->getRoles()), true);
    }

    public function isQuantitySurveyor(User $user): bool
    {
        return in_array('ROLE_QUANTITY_SURVEYOR', $this->roleHierarchy->getReachableRoleNames($user->getRoles()), true);
    }

    public function canManageSite(User $user, Project $project): bool
    {
        return $this->isSiteManager($user) || ($project->getManager() !== null && $project->getManager()->getId() === $user->getId());
    }

    /** @return list<int>|null ids of the projects whose site the user runs; null for every project */
    public function managedProjectIds(User $user): ?array
    {
        if ($this->isSiteManager($user)) {
            return null;
        }

        return array_map(static fn (Project $project): int => (int) $project->getId(), $this->projects->findBy(['manager' => $user]));
    }
}
