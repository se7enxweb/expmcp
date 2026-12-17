<?php
/**
 * Loads the classes of the extension expworkflow on demand, by lower-cased
 * class name, for the tests of the workflow instance tools. They need the
 * definition, the instance and the in-memory repository, none of which
 * needs the kernel. A glob would load an implementation before its
 * interface, so nothing is loaded up front.
 *
 * Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 */

declare(strict_types=1);

if (!class_exists('ExpMcpExpWorkflowLoader', false)) {
    final class ExpMcpExpWorkflowLoader
    {
        public static function directory(): string
        {
            return dirname(__DIR__, 4) . '/expworkflow/classes';
        }

        /**
         * Skips the calling test when expworkflow does not sit next to this
         * extension (a checkout of expmcp on its own).
         */
        public static function requireExtension(\PHPUnit\Framework\TestCase $case): void
        {
            if (!is_dir(self::directory())) {
                $case->markTestSkipped('needs the extension expworkflow next to expmcp');
            }
        }

        public static function register(): void
        {
            static $done = false;
            if ($done) {
                return;
            }
            $done = true;
            spl_autoload_register(static function (string $class): void {
                if (!str_starts_with($class, 'expWorkflow')) {
                    return;
                }
                $file = self::directory() . '/' . strtolower($class) . '.php';
                if (is_file($file)) {
                    require_once $file;
                }
            });
        }
    }

    ExpMcpExpWorkflowLoader::register();
}
