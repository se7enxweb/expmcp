<?php
/**
 * expAudit that records every event. Required by the tests only when the
 * class is not loaded yet.
 *
 * Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 */

class expAudit
{
    public static array $events = [];

    public static function event($name, $data = array())
    {
        self::$events[] = [$name, $data];
        return null;
    }
}
