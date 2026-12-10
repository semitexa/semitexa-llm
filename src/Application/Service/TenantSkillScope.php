<?php

declare(strict_types=1);

namespace Semitexa\Llm\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Core\ModuleRegistry;
use Semitexa\Core\Support\TenantModuleScopeResolver;
use Semitexa\Core\Tool\AsApp;
use Semitexa\Core\Tool\AsTool;
use Semitexa\Llm\Attribute\AsAiSkill;
use Semitexa\Llm\Domain\Model\ScopedSkillManifest;
use Semitexa\Llm\Domain\Model\SkillManifest;
use Semitexa\Llm\Domain\Model\SkillScope;

/**
 * Builds the skill manifest one scope is allowed to see.
 *
 * A skill belongs to whichever module declares it, and modules are mapped to
 * tenants by TENANT_*_MODULES in the environment. That gives three cases, and
 * the third is the one worth stating plainly:
 *
 *  - the module is mapped to tenants → only those tenants' admins get it;
 *  - the module ships with the framework (a vendor/composer package: the OS
 *    shell's own notes, calendar, theme and locale skills) → everyone gets it,
 *    because those act on the console and the session, not on site content;
 *  - the module is a PROJECT module mapped to no tenant → the operator only.
 *
 * Whatever its module, a skill marked `operatorOnly` is the operator's only.
 *
 * That last rule is the important one. Left as "unmapped means shared" — which
 * reads as the generous, obvious default — a project's own cross-site tooling
 * (server commands, the client registry, anything under src/modules that was
 * never listed for a tenant) lands in every site admin's manifest. It is
 * precisely the module nobody scoped that is most likely to be dangerous.
 */
#[AsService]
final class TenantSkillScope
{
    /** Module types that ship as packages rather than as this project's own code. */
    private const PACKAGED = ['vendor', 'composer'];

    /**
     * The skills this scope owns that are exposed on at least one of $channels.
     *
     * $channels is required on purpose. Every caller of the old single-argument
     * form was left to remember the filter, and they did not agree: the OS runner
     * narrowed to web+ui, the terminal re-implemented a console filter inline, the
     * dialog handler leaned on isUi(), and the shell filtered nothing at all — so
     * it listed console-only skills as things the admin could run while the runner
     * refused to execute them. A surface is not an afterthought to a manifest; it
     * decides what the manifest MEANS.
     *
     * Genuinely want everything? Say so with {@see manifestForEveryChannel()}.
     *
     * @param list<string> $channels
     */
    public function manifestFor(SkillScope $scope, array $channels): ScopedSkillManifest
    {
        return $this->buildFor($scope)->forChannels($channels);
    }

    /**
     * Every skill this scope owns, on every channel, unscoped.
     *
     * For tooling that inspects the whole surface — manifest dumps, docs, audits.
     * Never for planning or listing: see {@see manifestFor()}.
     */
    public function manifestForEveryChannel(SkillScope $scope): SkillManifest
    {
        return $this->buildFor($scope);
    }

    private function buildFor(SkillScope $scope): SkillManifest
    {
        $discovery = new ClassDiscovery();

        return (new SkillRegistry($discovery))->buildManifestFromClasses(
            $this->classesFor($scope, $discovery),
        );
    }

    /**
     * @return list<class-string>
     */
    public function classesFor(SkillScope $scope, ?ClassDiscovery $discovery = null): array
    {
        $discovery ??= new ClassDiscovery();

        $all = SkillRegistry::skillClasses($discovery);

        if ($scope->unrestricted) {
            return $all;
        }

        $tenantId = (string) $scope->tenantId;
        $registry = new ModuleRegistry();
        $packaged = $this->packagedModuleNames($registry);

        $kept = [];
        foreach ($all as $class) {
            if ($this->isVisible($class, $tenantId, $registry, $packaged)) {
                $kept[] = $class;
            }
        }

        return $kept;
    }

    /**
     * @param class-string $class
     * @param array<string, true> $packaged
     */
    private function isVisible(string $class, string $tenantId, ModuleRegistry $registry, array $packaged): bool
    {
        if (self::isOperatorOnly($class)) {
            return false;
        }

        $module = $registry->getModuleNameForClass($class);

        // A skill outside every module is project code with no module to scope
        // it by; treat it the way an unmapped project module is treated.
        if ($module === null || $module === '' || $module === 'project') {
            return false;
        }

        $tenants = TenantModuleScopeResolver::scopesForModule($module);

        if ($tenants !== []) {
            return in_array($tenantId, $tenants, true);
        }

        return isset($packaged[$module]);
    }

    /**
     * Whether $class is marked `operatorOnly`. Read from the attribute's named
     * arguments without building it (that resolves its env-driven fields);
     * only an attribute written with positional arguments is built, and one
     * that cannot be is hidden: SkillRegistry drops it anyway.
     *
     * @param class-string $class
     */
    public static function isOperatorOnly(string $class): bool
    {
        if (!class_exists($class)) {
            return false;
        }

        $ref = new \ReflectionClass($class);
        foreach ([...$ref->getAttributes(AsTool::class), ...$ref->getAttributes(AsApp::class), ...$ref->getAttributes(AsAiSkill::class)] as $attribute) {
            $arguments = $attribute->getArguments();
            if (array_key_exists('operatorOnly', $arguments)) {
                if ((bool) $arguments['operatorOnly']) {
                    return true;
                }
                continue;
            }
            if (array_filter(array_keys($arguments), 'is_int') === []) {
                continue;
            }
            try {
                if ($attribute->newInstance()->operatorOnly) {
                    return true;
                }
            } catch (\Throwable) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, true>
     */
    private function packagedModuleNames(ModuleRegistry $registry): array
    {
        $names = [];

        foreach (self::PACKAGED as $type) {
            foreach ($registry->getModulesByType($type) as $module) {
                $names[(string) $module['name']] = true;

                foreach ($module['aliases'] as $alias) {
                    $names[(string) $alias] = true;
                }
            }
        }

        return $names;
    }
}
