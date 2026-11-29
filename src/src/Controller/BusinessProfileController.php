<?php

namespace App\Controller;

use App\Service\Module\BusinessProfileCatalog;
use App\Service\Module\BusinessProfileSwitch;
use App\Service\Module\ModuleCatalog;
use App\Service\Module\ModuleChangeRefused;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Business profiles: every user reads which are switched on (the frontend adapts to them); administrators preview
 * and switch them. Core routes (api_modules_ prefix), so they are never switched off themselves.
 */
#[Route('/api/settings/business-profiles', name: 'api_modules_profiles_')]
#[IsGranted('ROLE_USER')]
final class BusinessProfileController extends AbstractController
{
    public function __construct(private readonly BusinessProfileSwitch $profiles)
    {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    public function list(): JsonResponse
    {
        return $this->json(array_map($this->serialize(...), BusinessProfileCatalog::keys()));
    }

    /** What switching would change: ?active=true to switch on, false to switch off. */
    #[Route('/{key<[a-z_]+>}/preview', name: 'preview', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function preview(string $key, Request $request): JsonResponse
    {
        $raw = $request->query->get('active');
        $active = $raw === null ? null : filter_var($raw, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
        if ($active === null) {
            return $this->json(['error' => 'Give active=true or active=false.'], JsonResponse::HTTP_BAD_REQUEST);
        }
        try {
            return $this->json($this->labelled($this->profiles->plan($key, $active)));
        } catch (ModuleChangeRefused $refused) {
            return $this->json(['error' => $refused->getMessage(), 'blocking' => $refused->blocking()], $refused->status());
        }
    }

    #[Route('/{key<[a-z_]+>}', name: 'update', methods: ['PUT', 'PATCH'])]
    #[IsGranted('ROLE_ADMIN')]
    public function update(string $key, Request $request): JsonResponse
    {
        $body = json_decode($request->getContent() === '' ? '{}' : $request->getContent(), true);
        if (!is_array($body) || !is_bool($body['active'] ?? null)) {
            return $this->json(['error' => 'Give "active": true or false.'], JsonResponse::HTTP_BAD_REQUEST);
        }
        try {
            $plan = $this->profiles->switch($key, $body['active'], $this->getUser()?->getUserIdentifier() ?? 'unknown');
        } catch (ModuleChangeRefused $refused) {
            return $this->json(['error' => $refused->getMessage(), 'blocking' => $refused->blocking()], $refused->status());
        }

        return $this->json(['profile' => $this->serialize($key), 'changes' => $this->labelled($plan)]);
    }

    /** @return array<string, mixed> */
    private function serialize(string $key): array
    {
        $profile = BusinessProfileCatalog::PROFILES[$key];
        $stored = $this->profiles->stored($key);

        return [
            'key' => $key,
            'label' => $profile['label'],
            'description' => $profile['description'],
            'modules' => BusinessProfileCatalog::modulesWithDependencies($key),
            'settings' => $this->profileSettings($key),
            'active' => $stored?->isActive() ?? false,
            'added_modules' => $stored?->getAddedModules() ?? [],
            'updated_at' => $stored?->getUpdatedAt()->format(\DateTimeInterface::ATOM),
            'updated_by' => $stored?->getUpdatedBy(),
        ];
    }

    /** @return list<array{module: string, name: string, label: string, value: int|bool}> */
    private function profileSettings(string $key): array
    {
        $settings = [];
        foreach (BusinessProfileCatalog::PROFILES[$key]['settings'] ?? [] as $module => $values) {
            foreach ($values as $name => $value) {
                $settings[] = ['module' => $module, 'name' => $name, 'label' => ModuleCatalog::SETTINGS[$module][$name]['label'], 'value' => $value];
            }
        }

        return $settings;
    }

    /**
     * @param array<string, mixed> $plan
     * @return array<string, mixed> the plan with module labels and setting labels for display
     */
    private function labelled(array $plan): array
    {
        $label = static fn (string $module): array => ['key' => $module, 'label' => ModuleCatalog::MODULES[$module]['label']];
        foreach (['modules_on', 'modules_off', 'kept_on'] as $list) {
            $plan[$list] = array_map($label, $plan[$list]);
        }
        foreach (['settings', 'settings_kept'] as $list) {
            $plan[$list] = array_map(static fn (array $setting): array => $setting + ['label' => ModuleCatalog::SETTINGS[$setting['module']][$setting['name']]['label']], $plan[$list]);
        }

        return $plan;
    }
}
