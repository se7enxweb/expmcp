<?php
/**
 * Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 */

/**
 * Base of the expmcp database tests: the throwaway database of ezpDatabaseTestCase, run as an installation that has
 * expmcp active and its tables created.
 */
abstract class expMcpDatabaseTestCase extends ezpDatabaseTestCase
{
    protected function setUp(): void
    {
        // loading an extension re-reads the settings files, which parent::setUp() points to the throwaway database again
        ezpExtensionHelper::load( 'expmcp' );
        parent::setUp();
        expMcpSchema::ensure();
    }
}
