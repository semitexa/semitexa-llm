<?php

declare(strict_types=1);

namespace Semitexa\Llm\Application\Service;

use Semitexa\Core\Attribute\AsDoctorCheck;
use Semitexa\Core\Contract\DoctorCheckInterface;
use Semitexa\Core\Support\DoctorResult;

/** Whether every declared model provider can be asked under its name, and `LLM_BACKEND` names one of them. */
#[AsDoctorCheck(name: 'llm.providers', package: 'semitexa/llm')]
final class LlmProvidersDoctorCheck implements DoctorCheckInterface
{
    public function run(): DoctorResult
    {
        return self::verdict(new LlmProviderRegistry());
    }

    public static function verdict(LlmProviderRegistry $providers): DoctorResult
    {
        $faults = $providers->faults();
        if ($faults !== []) {
            return DoctorResult::fail(implode(' ', $faults), 'Whoever is asked under such a name fails, and nobody answers instead. The class with #[AsLlmProvider] is to be corrected, or one of the packages taken out.');
        }
        $names = implode(', ', $providers->names());
        $setting = LlmProviderRegistry::setting();

        return $setting === '' || $setting === $providers->ofSettings()
            ? DoctorResult::pass('The model providers there are: ' . $names . '.')
            : DoctorResult::warn(
                sprintf('LLM_BACKEND is "%s", and no installed package has a model provider of this name: %s is asked instead.', $setting, $providers->ofSettings()),
                'Put one of these there, or install the package that brings it: ' . $names . '.',
            );
    }
}
