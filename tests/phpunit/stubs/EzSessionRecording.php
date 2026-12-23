<?php
/**
 * eZSession that records whether start() was called. Required by the test
 * only when the class is not loaded yet.
 *
 * Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 */

class eZSession
{
    public static bool $started = false;

    public static function start()
    {
        self::$started = true;
        return true;
    }

    public static function hasStarted()
    {
        return self::$started;
    }
}
