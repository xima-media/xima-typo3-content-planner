<?php

declare(strict_types=1);

/*
 * This file is part of the "xima_typo3_content_planner" TYPO3 CMS extension.
 *
 * (c) 2024-2026 Konrad Michalik <hej@konradmichalik.dev>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Composer\Autoload;
use ShipMonk\ComposerDependencyAnalyser;
use ShipMonk\ComposerDependencyAnalyser\Config\ErrorType;

$rootPath = dirname(__DIR__, 2);

/** @var Autoload\ClassLoader $loader */
$loader = require $rootPath.'/vendor/autoload.php';
$loader->register();

$configuration = new ComposerDependencyAnalyser\Config\Configuration();
$configuration
    ->addPathToScan($rootPath.'/Configuration', false)
    ->addPathsToExclude([
        $rootPath.'/Tests/CGL',
    ])
    // The Fluid integration renders the templates in Resources/Private, no PHP file references the package
    ->ignoreErrorsOnPackage('typo3/cms-fluid', [ErrorType::UNUSED_DEPENDENCY])
    // Used for the DI configuration in Configuration/Services.php, provided by TYPO3 core
    ->ignoreErrorsOnPackage('symfony/dependency-injection', [ErrorType::SHADOW_DEPENDENCY])
    // Optional integration, only active when the pagetree_facets extension is installed
    ->ignoreUnknownClassesRegex('~^KonradMichalik\\\\PagetreeFacets\\\\~')
    // TYPO3 v14 classes behind version checks, while the lock file pins v13.4
    ->ignoreUnknownClasses([
        'TYPO3\\CMS\\Backend\\Context\\PageContext',
        'TYPO3\\CMS\\Backend\\Context\\PageContextFactory',
        'TYPO3\\CMS\\Backend\\Controller\\Event\\AfterFileStorageTreeItemsPreparedEvent',
        'TYPO3\\CMS\\Backend\\Template\\Components\\ComponentGroup',
        'TYPO3\\CMS\\Backend\\Template\\Components\\ComponentInterface',
        'TYPO3\\CMS\\Dashboard\\Widgets\\WidgetContext',
        'TYPO3\\CMS\\Dashboard\\Widgets\\WidgetRendererInterface',
        'TYPO3\\CMS\\Dashboard\\Widgets\\WidgetResult',
    ])
    // A newer lock file makes the ignored classes known, which is no reason to fail
    ->disableReportingUnmatchedIgnores()
;

return $configuration;
