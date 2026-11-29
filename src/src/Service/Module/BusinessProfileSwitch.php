<?php

namespace App\Service\Module;

use App\Entity\BusinessProfile;
use App\Repository\BusinessProfileRepository;
use App\Repository\OrganizationModuleChangeRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Response;

/**
 * Switches business profiles on and off. Switching on turns on the profile's modules with their dependencies and
 * applies the profile's settings only where an administrator never changed that setting (judged from the module
 * history). Switching off turns off only the modules this profile turned on, unless another active profile needs
 * them or a module that stays on depends on them; settings are left as they are and no data is touched. Module
 * changes go through ModuleConfigurator, so they appear in the module history with the profile in the actor.
 */
final class BusinessProfileSwitch
{
    public function __construct(
        private readonly ModuleGate $gate,
        private readonly ModuleConfigurator $configurator,
        private readonly BusinessProfileRepository $profiles,
        private readonly OrganizationModuleChangeRepository $moduleChanges,
        private readonly EntityManagerInterface $entityManager,
        #[Autowire(service: 'monolog.logger.audit')] private readonly LoggerInterface $auditLogger,
    ) {
    }

    /** @return list<string> keys of the profiles that are switched on */
    public function activeKeys(): array
    {
        $rows = $this->profiles->byKey();

        return array_values(array_filter(BusinessProfileCatalog::keys(), static fn (string $key): bool => ($rows[$key] ?? null)?->isActive() ?? false));
    }

    public function stored(string $key): ?BusinessProfile
    {
        return $this->profiles->find($key);
    }

    /**
     * What switching the profile on or off would change, without changing anything.
     *
     * @return array{active: bool, modules_on: list<string>, modules_off: list<string>, kept_on: list<string>, settings: list<array{module: string, name: string, from: int|bool, to: int|bool}>, settings_kept: list<array{module: string, name: string, value: int|bool, profile_value: int|bool}>}
     * @throws ModuleChangeRefused
     */
    public function plan(string $key, bool $active): array
    {
        if (!BusinessProfileCatalog::exists($key)) {
            throw new ModuleChangeRefused('Business profile not found.', Response::HTTP_NOT_FOUND);
        }
        $isActive = $this->stored($key)?->isActive() ?? false;
        $plan = ['active' => $active, 'modules_on' => [], 'modules_off' => [], 'kept_on' => [], 'settings' => [], 'settings_kept' => []];
        if ($active === $isActive) {
            return $plan;
        }
        if ($active) {
            $plan['modules_on'] = array_values(array_filter(BusinessProfileCatalog::modulesWithDependencies($key), fn (string $module): bool => !$this->gate->isEnabled($module)));
            $changed = $this->settingsChangedByHand();
            foreach (BusinessProfileCatalog::PROFILES[$key]['settings'] ?? [] as $module => $values) {
                foreach ($values as $name => $value) {
                    $current = $this->gate->setting($module, $name);
                    if ($current === $value) {
                        continue;
                    }
                    if (isset($changed[$module][$name])) {
                        $plan['settings_kept'][] = ['module' => $module, 'name' => $name, 'value' => $current, 'profile_value' => $value];
                    } else {
                        $plan['settings'][] = ['module' => $module, 'name' => $name, 'from' => $current, 'to' => $value];
                    }
                }
            }

            return $plan;
        }

        $neededByOthers = [];
        foreach ($this->activeKeys() as $other) {
            if ($other !== $key) {
                foreach (BusinessProfileCatalog::modulesWithDependencies($other) as $module) {
                    $neededByOthers[$module] = true;
                }
            }
        }
        $added = array_values(array_filter($this->stored($key)?->getAddedModules() ?? [], fn (string $module): bool => ModuleCatalog::exists($module) && $this->gate->isEnabled($module)));
        $off = array_values(array_filter($added, static fn (string $module): bool => !isset($neededByOthers[$module])));
        // Keep any candidate that a module staying on still needs, until nothing changes.
        do {
            $stable = true;
            foreach ($off as $index => $module) {
                foreach (ModuleCatalog::dependents($module) as $dependent) {
                    if ($this->gate->isEnabled($dependent) && !in_array($dependent, $off, true)) {
                        unset($off[$index]);
                        $stable = false;
                        continue 2;
                    }
                }
            }
            $off = array_values($off);
        } while (!$stable);
        $plan['modules_off'] = array_values(array_filter(ModuleCatalog::keys(), static fn (string $module): bool => in_array($module, $off, true)));
        $plan['kept_on'] = array_values(array_filter(BusinessProfileCatalog::modulesWithDependencies($key), fn (string $module): bool => $this->gate->isEnabled($module) && !in_array($module, $off, true)));

        return $plan;
    }

    /**
     * Switches the profile and returns the plan that was carried out (nothing changes when it is already in that state).
     *
     * @return array{active: bool, modules_on: list<string>, modules_off: list<string>, kept_on: list<string>, settings: list<array{module: string, name: string, from: int|bool, to: int|bool}>, settings_kept: list<array{module: string, name: string, value: int|bool, profile_value: int|bool}>}
     * @throws ModuleChangeRefused
     */
    public function switch(string $key, bool $active, string $actor): array
    {
        $plan = $this->plan($key, $active);
        $profile = $this->stored($key);
        if ($active === ($profile?->isActive() ?? false)) {
            return $plan;
        }
        $label = BusinessProfileCatalog::PROFILES[$key]['label'];
        $via = mb_substr(sprintf('%s (profile %s %s)', $actor, $label, $active ? 'on' : 'off'), 0, 180);
        $this->entityManager->wrapInTransaction(function () use ($key, $active, $actor, $via, $plan, $profile): void {
            $enabled = array_values(array_filter(ModuleCatalog::keys(), fn (string $module): bool => $this->gate->isEnabled($module)));
            $target = $active ? [...$enabled, ...$plan['modules_on']] : array_values(array_diff($enabled, $plan['modules_off']));
            $this->configurator->applyEnabledSet(array_values(array_unique($target)), $via);
            $byModule = [];
            foreach ($plan['settings'] as $setting) {
                $byModule[$setting['module']][$setting['name']] = $setting['to'];
            }
            foreach ($byModule as $module => $values) {
                $this->configurator->configure($module, null, null, $values, $via);
            }
            $profile ??= new BusinessProfile($key, $actor);
            if (!$active) {
                $this->handOver($key, $profile, $plan['modules_off'], $actor);
            }
            $active ? $profile->switchOn($plan['modules_on'], $actor) : $profile->switchOff($actor);
            $this->entityManager->persist($profile);
            $this->entityManager->flush();
        });
        $this->gate->reset();
        $this->auditLogger->info('Business profile switched.', ['profile' => $key, 'active' => $active, 'actor' => $actor, 'modules_on' => $plan['modules_on'], 'modules_off' => $plan['modules_off'], 'settings' => array_map(static fn (array $setting): string => $setting['module'].'.'.$setting['name'], $plan['settings'])]);

        return $plan;
    }

    /**
     * Applies a preset: exactly its profiles' modules on (every other module off), its profiles on and every other
     * profile off. Each module is credited to the first of the preset's profiles that needs it, so switching a profile
     * off later behaves as if it had been switched on by hand from nothing.
     *
     * @return list<string> modules whose state changed
     * @throws ModuleChangeRefused
     */
    public function applyPreset(string $preset, string $actor): array
    {
        if (!isset(BusinessProfileCatalog::PRESETS[$preset])) {
            throw new ModuleChangeRefused('Preset not found.', Response::HTTP_NOT_FOUND);
        }
        $profiles = BusinessProfileCatalog::PRESETS[$preset]['profiles'];
        $changed = [];
        $this->entityManager->wrapInTransaction(function () use ($preset, $profiles, $actor, &$changed): void {
            $changed = $this->configurator->applyEnabledSet(BusinessProfileCatalog::presetModules($preset), $actor);
            $credited = [];
            $rows = $this->profiles->byKey();
            foreach (BusinessProfileCatalog::keys() as $key) {
                $row = $rows[$key] ?? null;
                if (!in_array($key, $profiles, true)) {
                    if ($row?->isActive()) {
                        $row->switchOff($actor);
                    }
                    continue;
                }
                $own = array_values(array_diff(BusinessProfileCatalog::modulesWithDependencies($key), $credited));
                array_push($credited, ...$own);
                $row ??= new BusinessProfile($key, $actor);
                $row->switchOn($own, $actor);
                $this->entityManager->persist($row);
            }
            $this->entityManager->flush();
        });
        $this->gate->reset();
        $this->auditLogger->info('Module preset applied.', ['preset' => $preset, 'profiles' => $profiles, 'actor' => $actor, 'changed' => $changed]);

        return $changed;
    }

    /**
     * Modules this profile turned on that stay on because another active profile needs them now belong to that
     * profile, so switching it off later turns them off too.
     *
     * @param list<string> $turnedOff
     */
    private function handOver(string $key, BusinessProfile $profile, array $turnedOff, string $actor): void
    {
        $remaining = array_values(array_diff($profile->getAddedModules(), $turnedOff));
        foreach ($this->activeKeys() as $other) {
            if ($other === $key || $remaining === []) {
                continue;
            }
            $taken = array_values(array_intersect($remaining, BusinessProfileCatalog::modulesWithDependencies($other)));
            if ($taken === []) {
                continue;
            }
            $row = $this->stored($other);
            $row?->switchOn(array_values(array_unique([...$row->getAddedModules(), ...$taken])), $actor);
            $remaining = array_values(array_diff($remaining, $taken));
        }
    }

    /** @return array<string, array<string, true>> settings that some recorded module change altered */
    private function settingsChangedByHand(): array
    {
        $changed = [];
        foreach ($this->moduleChanges->findAll() as $change) {
            $before = $change->getPrevious()['settings'] ?? [];
            foreach ($change->getNew()['settings'] ?? [] as $name => $value) {
                if (array_key_exists($name, $before) && $before[$name] !== $value) {
                    $changed[$change->getModuleKey()][$name] = true;
                }
            }
        }

        return $changed;
    }
}
