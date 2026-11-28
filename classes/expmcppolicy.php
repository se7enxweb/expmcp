<?php
/**
 * Value lists of the expmcp policy limitations for the role editor. The
 * kernel instantiates the class named in module.php with an empty array and
 * calls the function on that instance, which expMcpPrincipal, an immutable
 * value with required arguments, cannot serve.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */
class expMcpPolicy
{
    /** @param array $parameters ignored, the kernel passes array() */
    public function __construct(array $parameters = array())
    {
    }

    /**
     * The limitation Profile of mcp/use.
     *
     * @return array[] array( 'id' => <name>, 'name' => <name> ) per [ToolProfile_<name>] block
     */
    public function profileLimitationValues(): array
    {
        return expMcpPrincipal::profileLimitationValues();
    }
}
