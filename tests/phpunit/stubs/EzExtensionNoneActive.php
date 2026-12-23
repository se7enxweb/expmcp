<?php
/**
 * eZExtension with no active extension, for a test that runs in its own
 * process. Required by the test only when the class is not loaded yet.
 *
 * Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 */

class eZExtension
{
    public static function activeExtensions()
    {
        return array();
    }
}
