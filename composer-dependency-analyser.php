<?php

/*
 * This file is part of Sulu.
 *
 * (c) Sulu GmbH
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;
use ShipMonk\ComposerDependencyAnalyser\Config\ErrorType;

require __DIR__ . '/vendor/symfony/dependency-injection/Loader/Configurator/ContainerConfigurator.php'; // see https://github.com/shipmonk-rnd/composer-dependency-analyser/issues/147#issuecomment-2202156380

$config = new Configuration();

$config->addPathRegexesToExclude([
    '#/var/(cache|log)/#',
    '#/vendor/sulu/sulu/#', // sulu/sulu test files are mapped via autoload-dev but are not our code
]);

// "symfony/ai-agent" is an optional require-dev dependency: the AI tool classes only carry its
// #[AsTool] attribute, which PHP never resolves unless something reflects on it, and the bundle
// does that behind ContainerBuilder::willBeAvailable(), so the package never has to be installed.
$config->ignoreErrorsOnPackageAndPaths(
    'symfony/ai-agent',
    [
        __DIR__ . '/src/UserInterface/Agent/Tool',
        __DIR__ . '/src/Infrastructure/Symfony/HttpKernel/SuluProductBundle.php',
    ],
    [ErrorType::DEV_DEPENDENCY_IN_PROD],
);

// Optional require-dev sulu/automation-bundle, used only by the automation classes. The bundle registers them
// behind ContainerBuilder::willBeAvailable(), so the package never has to be installed.
$config->ignoreErrorsOnPackageAndPaths(
    'sulu/automation-bundle',
    [
        __DIR__ . '/src/Infrastructure/Sulu/Automation',
        __DIR__ . '/src/Infrastructure/Sulu/Admin/ProductAutomationAdmin.php',
        __DIR__ . '/src/Infrastructure/Symfony/HttpKernel/SuluProductBundle.php',
    ],
    [ErrorType::DEV_DEPENDENCY_IN_PROD],
);

// The handlers implement configureOptionsResolver() of the automation bundle, which does not require symfony/options-resolver itself.
$config->ignoreErrorsOnPackageAndPaths(
    'symfony/options-resolver',
    [
        __DIR__ . '/src/Infrastructure/Sulu/Automation',
        __DIR__ . '/tests/Unit/Infrastructure/Sulu/Automation',
    ],
    [ErrorType::SHADOW_DEPENDENCY],
);

// The test kernel boots the task bundle that the automation bundle pulls in.
$config->ignoreErrorsOnPackageAndPaths(
    'php-task/task-bundle',
    [
        __DIR__ . '/tests/Application/Kernel.php',
    ],
    [ErrorType::SHADOW_DEPENDENCY],
);

// Optional require-dev mcp/sdk, used only by the MCP classes.
$config->ignoreErrorsOnPackageAndPaths(
    'mcp/sdk',
    [
        __DIR__ . '/src/Infrastructure/Symfony/Mcp',
    ],
    [ErrorType::DEV_DEPENDENCY_IN_PROD],
);

// MCP integration is registered only when the optional dev package is present.
$config->ignoreErrorsOnPackageAndPaths(
    'sulu/mcp-bundle',
    [
        __DIR__ . '/src/Infrastructure/Symfony/Mcp',
        __DIR__ . '/src/Infrastructure/Symfony/HttpKernel/SuluProductBundle.php',
    ],
    [ErrorType::DEV_DEPENDENCY_IN_PROD],
);

return $config;
