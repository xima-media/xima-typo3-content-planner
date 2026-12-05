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
    ->addPathsToScan([
        $rootPath.'/Classes',
        $rootPath.'/Configuration',
    ], false)
    ->addPathsToScan([
        $rootPath.'/Tests/Unit',
        $rootPath.'/Tests/Functional',
    ], true)
    ->addPathsToExclude([
        $rootPath.'/Tests/CGL',
    ])
    // The Fluid integration renders the templates in Resources/Private, no PHP file references the package
    ->ignoreErrorsOnPackage('typo3/cms-fluid', [ErrorType::UNUSED_DEPENDENCY])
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

// A freshly generated extension has no classes yet, so nothing in production code uses the core.
$hasClasses = is_dir($rootPath.'/Classes') && [] !== array_filter(
    iterator_to_array(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($rootPath.'/Classes', FilesystemIterator::SKIP_DOTS))),
    static fn (SplFileInfo $file): bool => 'php' === $file->getExtension(),
);
if (!$hasClasses) {
    $configuration
        ->ignoreErrorsOnPackage('typo3/cms-core', [ErrorType::UNUSED_DEPENDENCY, ErrorType::PROD_DEPENDENCY_ONLY_IN_DEV])
        ->disableReportingUnmatchedIgnores()
    ;
}

return $configuration;
